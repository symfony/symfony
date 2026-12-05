<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\KeyManagement\Test;

use Psr\Clock\ClockInterface;
use Symfony\Component\KeyManagement\DataKey;
use Symfony\Component\KeyManagement\DataKeyGeneratorInterface;
use Symfony\Component\KeyManagement\DataKeyHandle;
use Symfony\Component\KeyManagement\Exception\DataKeyNotFoundException;
use Symfony\Component\KeyManagement\Exception\DecryptionFailedException;
use Symfony\Component\KeyManagement\Exception\InvalidArgumentException;
use Symfony\Component\KeyManagement\Exception\LogicException;
use Symfony\Component\KeyManagement\RewrappableDataKeyStoreInterface;
use Symfony\Component\KeyManagement\StoredDataKey;
use Symfony\Component\Uid\TimeBasedUidInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Array-backed {@see RewrappableDataKeyStoreInterface} for tests.
 *
 * Behaves like a persistent store in every respect that matters to a test: data keys are wrapped
 * through a real KMS client, references are UUIDv7 so they order chronologically the way a database
 * would order them, and rewrapping only touches the wrapping. It merely forgets everything when the
 * process ends, which is why it lives here rather than in the component's public surface.
 *
 * @author Florent Morselli <florent.morselli@spomky-labs.com>
 *
 * @experimental
 */
final class InMemoryDataKeyStore implements RewrappableDataKeyStoreInterface
{
    /**
     * @var array<string, StoredDataKey> Keyed by reference, in creation order
     */
    private array $rows = [];

    /**
     * @var array<string, DataKeyHandle> Keyed by reference
     */
    private array $handles = [];

    /**
     * @var array<string, DataKeyGeneratorInterface>
     */
    private readonly array $clients;

    /**
     * @var non-empty-list<string>
     */
    private readonly array $secrets;

    /**
     * @param array<string, DataKeyGeneratorInterface> $clients             KMS clients indexed by name; defaults to a single {@see InMemoryKms} under `$client`
     * @param positive-int                             $keyBytes            Length of the data keys to generate
     * @param int<0, max>|null                         $maxAgeSeconds       Age past which {@see current()} rotates; `0` rotates on every call, `null` never
     * @param bool                                     $bindWrappingContext Whether the wrapping of a data key is authenticated by the backend, {@see StoredDataKey::wrappingContextFor()}
     * @param string|non-empty-list<string>|null       $secret              Secret authenticating the stored keys, or a list of secrets to rotate it: the first one signs, all of them verify; random unless given
     *
     * @throws InvalidArgumentException If a secret is empty
     */
    public function __construct(
        array $clients = [],
        private readonly string $client = 'default',
        private readonly string $masterKeyId = 'app',
        private readonly int $keyBytes = 32,
        private readonly ?int $maxAgeSeconds = null,
        private readonly ?ClockInterface $clock = null,
        private readonly bool $bindWrappingContext = false,
        #[\SensitiveParameter] string|array|null $secret = null,
    ) {
        $this->clients = $clients ?: [$this->client => new InMemoryKms()];
        $this->secrets = \is_array($secret) ? array_values($secret) : [$secret ?? random_bytes(32)];

        if (!$this->secrets || \in_array('', $this->secrets, true)) {
            throw new InvalidArgumentException('A data key store needs a secret, and none of its secrets can be empty.');
        }
    }

    public function current(string $scope): DataKeyHandle
    {
        $row = $this->newest($scope);

        return null !== $row && !$this->isRetired($row) ? $this->handleFor($row) : $this->rotate($scope);
    }

    public function get(string $reference): DataKeyHandle
    {
        return $this->handleFor($this->rows[$reference] ?? throw new DataKeyNotFoundException($reference));
    }

    public function all(?string $client = null): iterable
    {
        foreach ($this->rows as $row) {
            if (null === $client || $client === $row->client) {
                yield $row;
            }
        }
    }

    /**
     * The cached handle survives a rewrap on purpose.
     *
     * Rewrapping changes how the data key is protected, not the key itself, so anything already
     * encrypted with it stays valid.
     */
    public function rewrap(StoredDataKey $row, DataKey $rewrapped, string $client, bool $acceptV1Binding = false): void
    {
        $this->clientFor($client);
        $stored = $this->rows[$row->reference] ?? null;

        if (null === $stored || $stored->scope !== $row->scope || $stored->binding !== $row->binding) {
            throw new DataKeyNotFoundException($row->reference);
        }

        $secrets = $this->secrets;
        $binding = $rewrapped->use(static function (#[\SensitiveParameter] string $plaintext) use ($row, $secrets, $acceptV1Binding): string {
            if (!self::isBound($row, $plaintext, $secrets, $acceptV1Binding)) {
                throw new DecryptionFailedException();
            }

            return StoredDataKey::bindingFor($row->reference, $row->scope, $plaintext, $secrets[0]);
        });

        $this->rows[$row->reference] = new StoredDataKey($row->reference, $row->scope, $rewrapped->wrapped, $client, $binding);
    }

    public function wrappingContextOf(StoredDataKey $row): string
    {
        return $this->wrappingContext($row->reference, $row->scope);
    }

    /**
     * The plaintext is deliberately taken out of the {@see DataKey} and retained.
     *
     * A store exists to unwrap once and encrypt many payloads. The handle takes a buffer of its own
     * as it does so, so the DataKey still wipes what it held.
     */
    public function rotate(string $scope): DataKeyHandle
    {
        $reference = (new UuidV7(UuidV7::generate($this->clock?->now())))->toBinary();
        $dataKey = $this->clientFor($this->client)->generateDataKey($this->masterKeyId, $this->keyBytes, $this->wrappingContext($reference, $scope));
        $handle = new DataKeyHandle($reference, $dataKey);
        $secret = $this->secrets[0];
        $binding = $handle->use(static fn (#[\SensitiveParameter] string $plaintext): string => StoredDataKey::bindingFor($reference, $scope, $plaintext, $secret));

        $this->rows[$reference] = new StoredDataKey($reference, $scope, $dataKey->wrapped, $this->client, $binding);

        return $this->handles[$reference] = $handle;
    }

    /**
     * Drops the retained plaintexts.
     *
     * The next resolution then goes back through the KMS the way a fresh process would.
     */
    public function forget(): void
    {
        foreach ($this->handles as $handle) {
            $handle->release();
        }

        $this->handles = [];
    }

    private function handleFor(StoredDataKey $row): DataKeyHandle
    {
        $client = $this->clientFor($row->client);
        $handle = $this->handles[$row->reference] ?? null;
        if (null === $handle || $handle->isReleased()) {
            $handle = new DataKeyHandle($row->reference, $client->unwrapDataKey($row->wrapped, $this->wrappingContext($row->reference, $row->scope)));
        }

        $secrets = $this->secrets;
        if (!$handle->use(static fn (#[\SensitiveParameter] string $plaintext): bool => self::isBound($row, $plaintext, $secrets))) {
            $handle->release();

            throw new DecryptionFailedException();
        }

        return $this->handles[$row->reference] = $handle;
    }

    /**
     * @param non-empty-list<string> $secrets
     */
    private static function isBound(StoredDataKey $row, #[\SensitiveParameter] string $plaintext, #[\SensitiveParameter] array $secrets, bool $acceptV1Binding = false): bool
    {
        return array_any($secrets, static fn (#[\SensitiveParameter] string $secret): bool => hash_equals($row->binding, StoredDataKey::bindingFor($row->reference, $row->scope, $plaintext, $secret))
            || ($acceptV1Binding && hash_equals($row->binding, StoredDataKey::v1BindingFor($row->reference, $row->scope, $plaintext, $secret))));
    }

    private function newest(string $scope): ?StoredDataKey
    {
        $newest = null;
        foreach ($this->rows as $row) {
            if ($scope === $row->scope) {
                $newest = $row;
            }
        }

        return $newest;
    }

    /**
     * The creation instant is read back from the UUIDv7 reference.
     *
     * That is why the store needs no timestamp of its own.
     */
    private function isRetired(StoredDataKey $row): bool
    {
        if (null === $this->maxAgeSeconds) {
            return false;
        }

        $uid = Uuid::fromBinary($row->reference);

        if (!$uid instanceof TimeBasedUidInterface) {
            return false;
        }

        // A UUIDv7 minted while others share its millisecond carries an instant pushed forward to
        // keep the ordering, which can land ahead of the clock read here. Clamping the age at zero
        // keeps such a key from counting as not yet born, so a max age of zero still rotates.
        return max(0, ($this->clock?->now()->getTimestamp() ?? time()) - $uid->getDateTime()->getTimestamp()) >= $this->maxAgeSeconds;
    }

    private function wrappingContext(string $reference, string $scope): string
    {
        return $this->bindWrappingContext ? StoredDataKey::wrappingContextFor($reference, $scope) : '';
    }

    private function clientFor(string $name): DataKeyGeneratorInterface
    {
        return $this->clients[$name] ?? throw new LogicException(\sprintf('No KMS client named "%s" was given to the store; available: "%s".', $name, implode('", "', array_keys($this->clients))));
    }
}
