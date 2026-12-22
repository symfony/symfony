<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\KeyManagement\Bridge\GoogleCloudKms;

use Symfony\Component\KeyManagement\Ciphertext;
use Symfony\Component\KeyManagement\DataKey;
use Symfony\Component\KeyManagement\DataKeyGeneratorInterface;
use Symfony\Component\KeyManagement\DecrypterInterface;
use Symfony\Component\KeyManagement\EncrypterInterface;
use Symfony\Component\KeyManagement\Exception\DecryptionFailedException;
use Symfony\Component\KeyManagement\Exception\InvalidArgumentException;
use Symfony\Component\KeyManagement\Exception\KeyNotFoundException;
use Symfony\Component\KeyManagement\Exception\RuntimeException;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * KMS backend powered by Google Cloud KMS over its REST API.
 *
 * Crypto operations stay server-side: the master key never leaves Google
 * Cloud. The caller passes a {@see HttpClientInterface} (typically scoped to
 * `https://cloudkms.googleapis.com/v1/`) and a {@see TokenProviderInterface}
 * that yields OAuth2 access tokens for the
 * `https://www.googleapis.com/auth/cloudkms` scope.
 *
 * Cloud KMS does not expose a `GenerateDataKey` primitive. The bridge mirrors
 * the Azure Key Vault pattern: a fresh DEK is drawn locally with
 * `random_bytes()` and wrapped via the regular `:encrypt` endpoint.
 *
 * Key identifier format: `$keyId` is the Cloud KMS resource name
 * (`projects/<p>/locations/<l>/keyRings/<r>/cryptoKeys/<k>`). To pin to a
 * specific key version, append the version as a sub-path
 * (`.../cryptoKeyVersions/<v>`); without a version, Cloud KMS uses the
 * primary version of the key.
 *
 * AAD maps to Cloud KMS's `additionalAuthenticatedData`, integrity-protected
 * but not encrypted.
 *
 * On the decrypt path, HTTP 400 and 404 are masked as
 * {@see DecryptionFailedException} so an unknown key id cannot be
 * distinguished from a tampered ciphertext.
 * A 401 invalidates the token and is retried once with a new token.
 * Other authentication failures are reported as {@see RuntimeException}.
 *
 * @author Florent Morselli <florent.morselli@spomky-labs.com>
 *
 * @experimental
 */
final class GoogleCloudKms implements DecrypterInterface, EncrypterInterface, DataKeyGeneratorInterface
{
    private const int MAX_INTEGRITY_ATTEMPTS = 3;
    private const string STATUS_INVALID_ARGUMENT = 'INVALID_ARGUMENT';

    /**
     * The key id is spliced into the request path, so only the resource-name shape may go through.
     */
    private const string RESOURCE_NAME_PATTERN = '{^projects/[\w-]+/locations/[\w-]+/keyRings/[\w-]+/cryptoKeys/[\w-]+(?:/cryptoKeyVersions/[\w-]+)?$}D';

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly TokenProviderInterface $tokens,
    ) {
    }

    public function encrypt(string $keyId, #[\SensitiveParameter] string $plaintext, string $aad = ''): Ciphertext
    {
        if (!self::isResourceName($keyId)) {
            throw new InvalidArgumentException(\sprintf('Google Cloud KMS key id "%s" must be a resource name of the form "projects/<project>/locations/<location>/keyRings/<ring>/cryptoKeys/<key>", optionally followed by "/cryptoKeyVersions/<version>".', $keyId));
        }

        $body = ['plaintext' => base64_encode($plaintext), 'plaintextCrc32c' => self::crc32c($plaintext)];
        if ('' !== $aad) {
            $body['additionalAuthenticatedData'] = base64_encode($aad);
            $body['additionalAuthenticatedDataCrc32c'] = self::crc32c($aad);
        }

        for ($attempt = 0; $attempt < self::MAX_INTEGRITY_ATTEMPTS; ++$attempt) {
            if (null === $data = $this->request('POST', $keyId.':encrypt', $body, $keyId)) {
                continue;
            }

            $name = $data['name'] ?? null;
            $key = self::stripVersion($keyId);
            if (!\is_string($name) || !preg_match('{^'.preg_quote($key, '{').'/cryptoKeyVersions/[1-9][0-9]*$}D', $name) || $key !== $keyId && $name !== $keyId) {
                throw new RuntimeException('Google Cloud KMS returned an unexpected key version.');
            }

            if (!isset($data['ciphertext']) || !\is_string($data['ciphertext'])) {
                throw new RuntimeException('Google Cloud KMS returned a malformed response (missing "ciphertext").');
            }

            $encrypted = base64_decode($data['ciphertext'], true);
            if (false === $encrypted) {
                throw new RuntimeException('Google Cloud KMS returned a non-base64 ciphertext.');
            }

            if (true === ($data['verifiedPlaintextCrc32c'] ?? null)
                && ('' === $aad || true === ($data['verifiedAdditionalAuthenticatedDataCrc32c'] ?? null))
                && self::matchesChecksum($encrypted, $data['ciphertextCrc32c'] ?? null)
            ) {
                return new Ciphertext($data['ciphertext'], $keyId);
            }
        }

        throw new RuntimeException('Google Cloud KMS encryption integrity verification failed.');
    }

    public function decrypt(Ciphertext $ciphertext, string $aad = ''): string
    {
        if (!self::isResourceName($ciphertext->keyId)) {
            throw new DecryptionFailedException();
        }

        $encrypted = base64_decode($ciphertext->blob, true);
        if (false === $encrypted) {
            throw new DecryptionFailedException();
        }

        $body = ['ciphertext' => $ciphertext->blob, 'ciphertextCrc32c' => self::crc32c($encrypted)];
        if ('' !== $aad) {
            $body['additionalAuthenticatedData'] = base64_encode($aad);
            $body['additionalAuthenticatedDataCrc32c'] = self::crc32c($aad);
        }

        for ($attempt = 0; $attempt < self::MAX_INTEGRITY_ATTEMPTS; ++$attempt) {
            if (null === $data = $this->request('POST', self::stripVersion($ciphertext->keyId).':decrypt', $body, $ciphertext->keyId, true)) {
                continue;
            }

            // proto3 JSON omits an empty bytes field; its checksum still has to match.
            $encoded = $data['plaintext'] ?? '';
            if (!\is_string($encoded)) {
                throw new RuntimeException('Google Cloud KMS returned a malformed response (invalid "plaintext").');
            }

            $plaintext = base64_decode($encoded, true);
            if (false === $plaintext) {
                throw new RuntimeException('Google Cloud KMS returned a non-base64 plaintext.');
            }

            if (self::matchesChecksum($plaintext, $data['plaintextCrc32c'] ?? null)) {
                return $plaintext;
            }
        }

        throw new RuntimeException('Google Cloud KMS decryption integrity verification failed.');
    }

    public function generateDataKey(string $keyId, int $length = 32, string $aad = ''): DataKey
    {
        if ($length < 16) {
            throw new InvalidArgumentException(\sprintf('Data key length must be at least 16 bytes, %d given.', $length));
        }
        if (!self::isResourceName($keyId)) {
            throw new InvalidArgumentException(\sprintf('Google Cloud KMS key id "%s" must be a resource name of the form "projects/<project>/locations/<location>/keyRings/<ring>/cryptoKeys/<key>", optionally followed by "/cryptoKeyVersions/<version>".', $keyId));
        }

        $plaintext = random_bytes($length);
        $wrapped = $this->encrypt($keyId, $plaintext, $aad);

        return new DataKey($plaintext, $wrapped);
    }

    public function wrapDataKey(string $keyId, #[\SensitiveParameter] string $dataKey, string $aad = ''): Ciphertext
    {
        return $this->encrypt($keyId, $dataKey, $aad);
    }

    public function unwrapDataKey(Ciphertext $wrapped, string $aad = ''): DataKey
    {
        if (!self::isResourceName($wrapped->keyId)) {
            throw new DecryptionFailedException();
        }

        return new DataKey($this->decrypt($wrapped, $aad), $wrapped);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>|null Null when the server reports a checksum mismatch
     */
    private function request(string $method, string $path, array $body, string $keyId, bool $treatClientErrorAsDecryptionFailure = false): ?array
    {
        $token = $this->getToken();
        $response = $this->send($method, $path, $body, $token);

        if (401 === $response->getStatusCode()) {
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

                if (401 === $response->getStatusCode()) {
                    $this->tokens->invalidateToken($newToken);
                }
            }
        }

        $status = $response->getStatusCode();
        $payload = 400 === $status ? self::clientErrorPayload($response) : null;

        if (self::isChecksumError($payload)) {
            foreach (['plaintext', 'ciphertext', 'additionalAuthenticatedData'] as $field) {
                if (!isset($body[$field])) {
                    continue;
                }
                $bytes = base64_decode($body[$field], true);
                if (false === $bytes || !self::matchesChecksum($bytes, $body[$field.'Crc32c'] ?? null)) {
                    throw new RuntimeException('Google Cloud KMS request integrity verification failed.');
                }
            }

            return null;
        }

        if ($treatClientErrorAsDecryptionFailure && (400 === $status || 404 === $status)) {
            throw new DecryptionFailedException();
        }

        if (404 === $status) {
            throw new KeyNotFoundException($keyId);
        }

        if ($status >= 300) {
            try {
                $payload ??= $response->toArray(false);
            } catch (DecodingExceptionInterface|TransportExceptionInterface $e) {
                throw new RuntimeException(\sprintf('Google Cloud KMS request failed (HTTP %d) for "%s".', $status, $response->getInfo('url')), 0, $e);
            }
            $message = $payload['error']['message'] ?? $payload['error']['status'] ?? null;
            $message = \is_string($message) ? $message : 'unknown error';

            throw new RuntimeException(\sprintf('Google Cloud KMS request failed (HTTP %d): "%s".', $status, $message));
        }

        try {
            return $response->toArray();
        } catch (DecodingExceptionInterface $e) {
            throw new RuntimeException(\sprintf('Google Cloud KMS returned a non-JSON response (HTTP %d) for "%s".', $status, $response->getInfo('url')), 0, $e);
        } catch (TransportExceptionInterface $e) {
            throw new RuntimeException(\sprintf('Failed to read the Google Cloud KMS response (HTTP %d) for "%s".', $status, $response->getInfo('url')), 0, $e);
        }
    }

    private function getToken(): string
    {
        try {
            return $this->tokens->getToken();
        } catch (TransportExceptionInterface $e) {
            throw new RuntimeException('Failed to reach Google Cloud KMS.', 0, $e);
        }
    }

    private function send(string $method, string $path, array $body, #[\SensitiveParameter] string $token): ResponseInterface
    {
        try {
            $response = $this->client->request($method, $path, [
                'headers' => [
                    'Authorization' => 'Bearer '.$token,
                    'Content-Type' => 'application/json',
                ],
                'json' => $body,
                'max_redirects' => 0,
            ]);
            $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            throw new RuntimeException('Failed to reach Google Cloud KMS.', 0, $e);
        }

        return $response;
    }

    private static function isResourceName(string $keyId): bool
    {
        return preg_match(self::RESOURCE_NAME_PATTERN, $keyId);
    }

    private static function stripVersion(string $keyId): string
    {
        $position = strpos($keyId, '/cryptoKeyVersions/');

        return false === $position ? $keyId : substr($keyId, 0, $position);
    }

    private static function crc32c(#[\SensitiveParameter] string $bytes): string
    {
        return base_convert(hash('crc32c', $bytes), 16, 10);
    }

    private static function matchesChecksum(#[\SensitiveParameter] string $bytes, mixed $checksum): bool
    {
        return (\is_string($checksum) || \is_int($checksum)) && hash_equals(self::crc32c($bytes), (string) $checksum);
    }

    /**
     * Reads the body of a 400 once, since it tells whether a checksum failed and an unbuffered response cannot be read twice.
     *
     * @return array<mixed>|null
     */
    private static function clientErrorPayload(ResponseInterface $response): ?array
    {
        try {
            return $response->toArray(false);
        } catch (DecodingExceptionInterface|TransportExceptionInterface) {
            return null;
        }
    }

    /**
     * @param array<mixed>|null $payload
     */
    private static function isChecksumError(?array $payload): bool
    {
        $error = $payload['error'] ?? null;

        return \is_array($error) && self::STATUS_INVALID_ARGUMENT === ($error['status'] ?? null)
            && \is_string($error['message'] ?? null)
            && str_contains($error['message'], 'checksum')
            && preg_match('/\b(?:plaintext|ciphertext|additional_authenticated_data)_crc32c\b/', $error['message']);
    }
}
