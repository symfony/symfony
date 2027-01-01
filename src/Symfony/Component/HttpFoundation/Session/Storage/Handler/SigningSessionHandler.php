<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage\Handler;

/**
 * Signs session data with HMAC-SHA256 for its session ID and rejects data that fails verification before PHP decodes it.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
class SigningSessionHandler implements \SessionHandlerInterface, \SessionUpdateTimestampHandlerInterface, ClearableSessionHandlerInterface
{
    private \Closure|array $signingKeys;
    private string $igbinaryEmptyData;
    private string $prefetchId;
    private string|false|\Throwable $prefetchData;
    private ?string $outdatedSessionId = null;

    /**
     * @param string|non-empty-list<string|null>|(\Closure(): (string|non-empty-list<string|null>)) $signingKey A key of at least 32 bytes, a list of keys where the first one signs and all of them verify (null meaning no signature), or a closure that returns them on first use
     */
    public function __construct(
        private \SessionHandlerInterface $handler,
        #[\SensitiveParameter] \Closure|string|array $signingKey,
    ) {
        $this->signingKeys = $signingKey instanceof \Closure ? $signingKey : self::checkSigningKeys($signingKey);
    }

    public function __serialize(): array
    {
        throw new \BadMethodCallException('Cannot serialize '.__CLASS__);
    }

    public function __unserialize(array $data): void
    {
        throw new \BadMethodCallException('Cannot unserialize '.__CLASS__);
    }

    /**
     * Returns true if this handler wraps an internal PHP session save handler using \SessionHandler.
     *
     * @internal
     */
    public function isWrapper(): bool
    {
        return $this->handler instanceof \SessionHandler || ($this->handler instanceof StrictSessionHandler && $this->handler->isWrapper());
    }

    public function open(string $savePath, string $name): bool
    {
        return $this->handler->open($savePath, $name);
    }

    public function close(): bool
    {
        return $this->handler->close();
    }

    public function create_sid(): string
    {
        return session_create_id() ?: throw new \RuntimeException('Unable to create a session ID.');
    }

    public function validateId(#[\SensitiveParameter] string $sessionId): bool
    {
        if ($this->handler instanceof \SessionUpdateTimestampHandlerInterface && !$this->handler->validateId($sessionId)) {
            return false;
        }

        // An ID is valid only if its data verifies, so that PHP issues a new one for data written by someone else.
        try {
            $this->prefetchData = $this->read($sessionId);
        } catch (\Throwable $e) {
            $this->prefetchData = $e;
        }
        $this->prefetchId = $sessionId;

        return '' !== $this->prefetchData;
    }

    public function read(#[\SensitiveParameter] string $sessionId): string|false
    {
        if (isset($this->prefetchId)) {
            $prefetchId = $this->prefetchId;
            $prefetchData = $this->prefetchData;
            unset($this->prefetchId, $this->prefetchData);

            if ($prefetchId === $sessionId) {
                return $prefetchData instanceof \Throwable ? throw $prefetchData : $prefetchData;
            }
        }

        $this->outdatedSessionId = null;

        if (\in_array($data = $this->handler->read($sessionId), ['', false], true)) {
            return $data;
        }

        $signingKeys = $this->getSigningKeys();

        if (32 < \strlen($data)) {
            $payload = substr($data, 0, -32);
            $signature = substr($data, -32);

            foreach ($signingKeys as $i => $signingKey) {
                if (null !== $signingKey && hash_equals(self::hmac($sessionId, $payload, $signingKey), $signature)) {
                    $this->outdatedSessionId = 0 !== $i && null !== $signingKeys[0] ? $sessionId : null;

                    return $payload;
                }
            }
        }

        if (!\in_array(null, $signingKeys, true)) {
            return '';
        }

        $this->outdatedSessionId = null !== $signingKeys[0] ? $sessionId : null;

        return $data;
    }

    public function write(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        return $this->handler->write($sessionId, $this->sign($sessionId, $data));
    }

    public function updateTimestamp(#[\SensitiveParameter] string $sessionId, string $data): bool
    {
        if ($this->outdatedSessionId === $sessionId) {
            // most handlers only refresh the expiration here, which would keep the old signature
            return $this->write($sessionId, $data);
        }

        $data = $this->sign($sessionId, $data);

        return $this->handler instanceof \SessionUpdateTimestampHandlerInterface ? $this->handler->updateTimestamp($sessionId, $data) : $this->handler->write($sessionId, $data);
    }

    public function destroy(#[\SensitiveParameter] string $sessionId): bool
    {
        return $this->handler->destroy($sessionId);
    }

    public function gc(int $maxlifetime): int|false
    {
        return $this->handler->gc($maxlifetime);
    }

    public function clear(): void
    {
        if ($this->handler instanceof ClearableSessionHandlerInterface) {
            $this->handler->clear();

            return;
        }

        throw new \LogicException(\sprintf('The session handler "%s" does not support clearing all sessions.', get_debug_type($this->handler)));
    }

    private function sign(#[\SensitiveParameter] string $sessionId, string $data): string
    {
        // empty data must reach the inner handler unchanged so that it destroys the session
        $this->igbinaryEmptyData ??= \function_exists('igbinary_serialize') ? igbinary_serialize([]) : '';
        if ('' === $data || $this->igbinaryEmptyData === $data || null === $signingKey = $this->getSigningKeys()[0]) {
            return $data;
        }

        return $data.self::hmac($sessionId, $data, $signingKey);
    }

    private function getSigningKeys(): array
    {
        if ($this->signingKeys instanceof \Closure) {
            $this->signingKeys = self::checkSigningKeys(($this->signingKeys)());
        }

        return $this->signingKeys;
    }

    private static function checkSigningKeys(#[\SensitiveParameter] string|array $signingKeys): array
    {
        if (!$signingKeys = \is_array($signingKeys) ? array_values($signingKeys) : [$signingKeys]) {
            throw new \InvalidArgumentException('At least one session signing key is required.');
        }

        foreach ($signingKeys as $signingKey) {
            if (null !== $signingKey && (!\is_string($signingKey) || 32 > \strlen($signingKey))) {
                throw new \InvalidArgumentException('Session signing keys must be null or strings of at least 32 bytes.');
            }
        }

        return $signingKeys;
    }

    private static function hmac(#[\SensitiveParameter] string $sessionId, string $data, #[\SensitiveParameter] string $signingKey): string
    {
        // the length prefix prevents moving bytes between the session ID and its data
        return hash_hmac('sha256', pack('N', \strlen($sessionId)).$sessionId.$data, $signingKey, true);
    }
}
