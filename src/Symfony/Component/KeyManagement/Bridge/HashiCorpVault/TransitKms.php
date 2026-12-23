<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\KeyManagement\Bridge\HashiCorpVault;

use Symfony\Component\KeyManagement\Ciphertext;
use Symfony\Component\KeyManagement\DataKey;
use Symfony\Component\KeyManagement\DataKeyGeneratorInterface;
use Symfony\Component\KeyManagement\DecrypterInterface;
use Symfony\Component\KeyManagement\EncrypterInterface;
use Symfony\Component\KeyManagement\Exception\DecryptionFailedException;
use Symfony\Component\KeyManagement\Exception\InvalidArgumentException;
use Symfony\Component\KeyManagement\Exception\KeyNotFoundException;
use Symfony\Component\KeyManagement\Exception\RuntimeException;
use Symfony\Component\KeyManagement\Exception\UnsupportedOperationException;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * KMS backend powered by HashiCorp Vault's Transit secret engine.
 *
 * Crypto operations stay server-side: the master key never leaves Vault. The
 * caller passes a pre-configured {@see HttpClientInterface} (typically scoped
 * to the Vault base URL via `framework.http_client.scoped_clients`) plus a
 * {@see TokenProviderInterface}; this class adds the auth headers on every request.
 *
 * Vault answers an expired or revoked token with a 403 whose errors contain "invalid token".
 * The token is then invalidated and the request is retried once with a new one.
 * Other 403s, like a policy that lacks a capability, are not retried since a new token would not fix them.
 *
 * AAD is passed as Vault's `associated_data` parameter, which needs Vault 1.13 or later.
 * Vault 1.11 and 1.12 ignore it with a warning, and the AAD is then refused with an {@see UnsupportedOperationException}.
 * Vault 1.10 and older ignore it without any warning, so the AAD is not enforced there: see {@see self::aadParameters()}.
 * No `context` is sent, so keys created with `derived=true` need the `$derivedKeys` argument.
 *
 * With `$derivedKeys`, AAD is prefixed with {@see self::CONTEXT_PREFIX} and passed as Vault's `context` parameter (HKDF input) instead.
 * Nonempty AAD is then refused for keys not created with `derived=true`, since Vault silently ignores the context on those.
 * Every request has a nonempty context, as required by derived keys, and different AAD bytes always produce different contexts.
 * With `convergent_encryption=true`, equal plaintexts with the same AAD produce equal ciphertexts.
 * See the bridge README for migration guidance and the security differences from AEAD AAD.
 *
 * On the decrypt path, only HTTP 400 is masked as {@see DecryptionFailedException}
 * (key-enumeration oracle hardening); auth (401/403), rate limits (429) and
 * server errors (5xx) bubble up as {@see RuntimeException} so operators see
 * the real issue. 404 is also masked on the decrypt path for the same reason.
 *
 * @author Florent Morselli <florent.morselli@spomky-labs.com>
 *
 * @experimental
 */
final class TransitKms implements DecrypterInterface, EncrypterInterface, DataKeyGeneratorInterface
{
    /**
     * Vault `datakey` only accepts 128, 256 or 512 bits.
     *
     * @see https://developer.hashicorp.com/vault/api-docs/secret/transit#bits-1
     */
    private const array SUPPORTED_DATA_KEY_BITS = [128, 256, 512];

    private const string CONTEXT_PREFIX = "symfony/key-management/hashicorp-vault/transit/v1\0";

    /**
     * @var array<string, bool> Whether each key was created with `derived=true`, cached per key name
     */
    private array $keyIsDerived = [];

    /**
     * @param bool $derivedKeys Whether the keys were created with `derived=true`
     */
    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly TokenProviderInterface $tokens,
        private readonly string $mountPoint = 'transit',
        private readonly ?string $namespace = null,
        private readonly bool $derivedKeys = false,
    ) {
    }

    public function encrypt(string $keyId, #[\SensitiveParameter] string $plaintext, string $aad = ''): Ciphertext
    {
        $body = ['plaintext' => base64_encode($plaintext)] + $this->aadParameters($keyId, $aad, false);

        $data = $this->request('POST', \sprintf('%s/encrypt/%s', self::encodePath($this->mountPoint), rawurlencode($keyId)), $body, $keyId, false, isset($body['associated_data']));

        if (!isset($data['ciphertext']) || !\is_string($data['ciphertext'])) {
            throw new RuntimeException('Vault returned a malformed response (missing "ciphertext").');
        }

        return new Ciphertext($data['ciphertext'], $keyId);
    }

    public function decrypt(Ciphertext $ciphertext, string $aad = ''): string
    {
        $body = ['ciphertext' => $ciphertext->blob] + $this->aadParameters($ciphertext->keyId, $aad, true);

        $data = $this->request('POST', \sprintf('%s/decrypt/%s', self::encodePath($this->mountPoint), rawurlencode($ciphertext->keyId)), $body, $ciphertext->keyId, true, isset($body['associated_data']));

        if (!isset($data['plaintext']) || !\is_string($data['plaintext'])) {
            throw new RuntimeException('Vault returned a malformed response (missing "plaintext").');
        }

        $plaintext = base64_decode($data['plaintext'], true);
        if (false === $plaintext) {
            throw new RuntimeException('Vault returned a non-base64 plaintext.');
        }

        return $plaintext;
    }

    public function generateDataKey(string $keyId, int $length = 32, string $aad = ''): DataKey
    {
        $bits = $length * 8;
        if (!\in_array($bits, self::SUPPORTED_DATA_KEY_BITS, true)) {
            throw new InvalidArgumentException(\sprintf('Vault Transit can only generate data keys of 16, 32 or 64 bytes, %d given.', $length));
        }

        if (!$this->derivedKeys && '' !== $aad) {
            // Vault ignores `associated_data` on its `datakey` endpoints
            $dataKey = random_bytes($length);

            return new DataKey($dataKey, $this->encrypt($keyId, $dataKey, $aad));
        }

        $body = ['bits' => $bits] + $this->aadParameters($keyId, $aad, false);

        $data = $this->request('POST', \sprintf('%s/datakey/plaintext/%s', self::encodePath($this->mountPoint), rawurlencode($keyId)), $body, $keyId);

        if (!isset($data['plaintext'], $data['ciphertext']) || !\is_string($data['plaintext']) || !\is_string($data['ciphertext'])) {
            throw new RuntimeException('Vault returned a malformed datakey response.');
        }

        $plaintext = base64_decode($data['plaintext'], true);
        if (false === $plaintext) {
            throw new RuntimeException('Vault returned a non-base64 plaintext.');
        }

        return new DataKey($plaintext, new Ciphertext($data['ciphertext'], $keyId));
    }

    public function wrapDataKey(string $keyId, #[\SensitiveParameter] string $dataKey, string $aad = ''): Ciphertext
    {
        return $this->encrypt($keyId, $dataKey, $aad);
    }

    public function unwrapDataKey(Ciphertext $wrapped, string $aad = ''): DataKey
    {
        return new DataKey($this->decrypt($wrapped, $aad), $wrapped);
    }

    /**
     * AAD is sent as `associated_data`. A derived key requires a `context` on every request, so AAD is sent there instead:
     * a convergent key derives its nonce from the context, so two AADs under one context would share a nonce.
     *
     * @return array{context?: string, associated_data?: string}
     */
    private function aadParameters(string $keyId, string $aad, bool $treatClientErrorAsDecryptionFailure): array
    {
        if ($this->derivedKeys) {
            return ['context' => base64_encode($this->contextFor($keyId, $aad, $treatClientErrorAsDecryptionFailure))];
        }

        // Vault 1.10 and older ignore `associated_data` without any warning: the ciphertext is then not bound to
        // the AAD and decrypts with any AAD, while EncrypterInterface requires refusing an AAD that cannot be enforced.
        // Telling these versions apart would take one more request per process, and Vault-compatible services do
        // not all expose the version (Clever Cloud's KMS refuses `sys/health`, OpenBao numbers its versions from 2.0).
        // These versions are end of life since 2023, so the requirement on Vault 1.13 or later is documented instead.
        return '' === $aad ? [] : ['associated_data' => base64_encode($aad)];
    }

    private function contextFor(string $keyId, string $aad, bool $treatClientErrorAsDecryptionFailure): string
    {
        if ('' !== $aad) {
            $this->assertAadIsEnforceable($keyId, $treatClientErrorAsDecryptionFailure);
        }

        return self::CONTEXT_PREFIX.$aad;
    }

    /**
     * Checks that a key honours the `context` parameter before AAD is relied on.
     *
     * Vault only honours it on keys created with `derived=true`; on any other key it silently
     * ignores it, so an AAD mismatch would decrypt fine. The key configuration is read once per
     * key name and cached for the process.
     */
    private function assertAadIsEnforceable(string $keyId, bool $treatClientErrorAsDecryptionFailure): void
    {
        $this->keyIsDerived[$keyId] ??= true === ($this->request('GET', \sprintf('%s/keys/%s', self::encodePath($this->mountPoint), rawurlencode($keyId)), [], $keyId, $treatClientErrorAsDecryptionFailure)['derived'] ?? false);

        if (!$this->keyIsDerived[$keyId]) {
            throw new UnsupportedOperationException(\sprintf('Vault Transit silently ignores the context parameter on non-derived keys, so AAD cannot be enforced for key "%s"; recreate the key with "derived=true" or pass an empty AAD.', $keyId));
        }
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed> The `data` field of the Vault response
     */
    private function request(string $method, string $path, array $body, string $keyId, bool $treatClientErrorAsDecryptionFailure = false, bool $associatedDataSent = false): array
    {
        $token = $this->getToken();
        $response = $this->send($method, $path, $body, $token);
        $forbiddenErrors = self::forbiddenErrors($response);

        if (self::isInvalidToken($forbiddenErrors)) {
            $this->tokens->invalidateToken($token);

            try {
                $newToken = $this->getToken();
            } catch (\Throwable $e) {
                $response->cancel();

                throw $e;
            }

            if ($newToken === $token) {
                // retrying with the same token cannot succeed, and it must not stay cached for the next call
                $this->tokens->invalidateToken($newToken);
            } else {
                $response->cancel();
                $response = $this->send($method, $path, $body, $newToken);
                $forbiddenErrors = self::forbiddenErrors($response);

                if (self::isInvalidToken($forbiddenErrors)) {
                    $this->tokens->invalidateToken($newToken);
                }
            }
        }

        $status = $response->getStatusCode();

        if (404 === $status) {
            if ($treatClientErrorAsDecryptionFailure) {
                throw new DecryptionFailedException();
            }

            throw new KeyNotFoundException($keyId);
        }

        if ($status >= 300) {
            // the body is read once, since an unbuffered response cannot be read again
            try {
                $errors = $forbiddenErrors ?? self::errors($response);
                $unreadableErrors = null;
            } catch (RuntimeException $unreadableErrors) {
                $errors = [];
            }

            if ($associatedDataSent && 400 === $status) {
                self::assertAssociatedDataIsSupported($errors, $keyId);
            }

            if ($treatClientErrorAsDecryptionFailure && 400 === $status) {
                throw new DecryptionFailedException();
            }

            if (null !== $unreadableErrors) {
                throw $unreadableErrors;
            }

            $message = implode('; ', $errors);

            throw new RuntimeException(\sprintf('Vault request failed (HTTP %d): "%s".', $status, $message ?: 'unknown error'));
        }

        try {
            $payload = $response->toArray();
        } catch (DecodingExceptionInterface $e) {
            throw new RuntimeException(\sprintf('Vault returned a non-JSON response (HTTP %d) for "%s".', $status, $response->getInfo('url')), 0, $e);
        } catch (TransportExceptionInterface $e) {
            throw new RuntimeException(\sprintf('Failed to read the Vault response (HTTP %d) for "%s".', $status, $response->getInfo('url')), 0, $e);
        }

        if ($associatedDataSent && \is_array($payload['warnings'] ?? null) && str_contains($warnings = implode('; ', array_filter($payload['warnings'], \is_string(...))), 'associated_data')) {
            // Vault 1.11 and 1.12 ignore `associated_data` and report it in a warning
            throw new UnsupportedOperationException(\sprintf('Vault ignored the "associated_data" parameter, so AAD cannot be enforced for key "%s": "%s".', $keyId, $warnings));
        }

        if (!\is_array($payload['data'] ?? null)) {
            throw new RuntimeException('Vault returned a malformed response (missing "data" object).');
        }

        return $payload['data'];
    }

    /**
     * Vault refuses `associated_data` with HTTP 400 on keys of a non-AEAD type, like RSA keys.
     *
     * @param list<string> $errors
     */
    private static function assertAssociatedDataIsSupported(array $errors, string $keyId): void
    {
        foreach ($errors as $error) {
            if (str_contains($error, "associated_data' provided for non-AEAD")) {
                throw new UnsupportedOperationException(\sprintf('Vault Transit key "%s" is not of an AEAD type, so AAD cannot be enforced: "%s".', $keyId, $error));
            }
        }
    }

    private function getToken(): string
    {
        try {
            return $this->tokens->getToken();
        } catch (TransportExceptionInterface $e) {
            throw new RuntimeException('Failed to reach Vault.', 0, $e);
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private function send(string $method, string $path, array $body, #[\SensitiveParameter] string $token): ResponseInterface
    {
        $headers = ['X-Vault-Token' => $token];
        if (null !== $this->namespace) {
            $headers['X-Vault-Namespace'] = $this->namespace;
        }

        $options = ['headers' => $headers, 'max_redirects' => 0];
        if ($body) {
            $options['json'] = $body;
        }

        try {
            $response = $this->client->request($method, $path, $options);
            $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            throw new RuntimeException('Failed to reach Vault.', 0, $e);
        }

        return $response;
    }

    /**
     * Reads the errors of a 403 once, since they tell whether the token is invalid and an unbuffered response cannot be read twice.
     *
     * @return list<string>|null
     */
    private static function forbiddenErrors(ResponseInterface $response): ?array
    {
        return 403 === $response->getStatusCode() ? self::errors($response) : null;
    }

    /**
     * @param list<string>|null $errors
     */
    private static function isInvalidToken(?array $errors): bool
    {
        return array_any($errors ?? [], static fn (string $error): bool => str_contains($error, 'invalid token'));
    }

    /**
     * @return list<string>
     */
    private static function errors(ResponseInterface $response): array
    {
        try {
            $errors = $response->toArray(false)['errors'] ?? [];
        } catch (DecodingExceptionInterface|TransportExceptionInterface $e) {
            throw new RuntimeException(\sprintf('Vault request failed (HTTP %d) for "%s".', $response->getStatusCode(), $response->getInfo('url')), 0, $e);
        }

        return \is_array($errors) ? array_values(array_filter($errors, \is_string(...))) : [];
    }

    /**
     * Encodes each path segment individually.
     *
     * Nested mount points (`transit/v2`, `kms/transit`, ...) keep their `/`
     * separators while any special characters inside a segment are properly
     * percent-encoded.
     */
    private static function encodePath(string $path): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $path)));
    }
}
