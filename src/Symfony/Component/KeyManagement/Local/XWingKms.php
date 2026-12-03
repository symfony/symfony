<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\KeyManagement\Local;

use Symfony\Component\KeyManagement\Ciphertext;
use Symfony\Component\KeyManagement\DataKey;
use Symfony\Component\KeyManagement\DataKeyGeneratorInterface;
use Symfony\Component\KeyManagement\DecrypterInterface;
use Symfony\Component\KeyManagement\EncrypterInterface;
use Symfony\Component\KeyManagement\Exception\DecryptionFailedException;
use Symfony\Component\KeyManagement\Exception\InvalidArgumentException;
use Symfony\Component\KeyManagement\Exception\KeyNotFoundException;
use Symfony\Component\KeyManagement\Exception\LogicException;
use Symfony\Component\KeyManagement\KeyLoader\KeyLoaderInterface;

/**
 * Local libsodium-backed asymmetric KMS resistant to quantum attacks.
 *
 * The primitive is the X-Wing hybrid KEM (X25519 + ML-KEM-768), via `sodium_crypto_kem_enc()`.
 * A ciphertext stays confidential as long as either X25519 or ML-KEM-768 holds.
 * Each payload gets a fresh shared secret, which keys XChaCha20-Poly1305-IETF.
 *
 * Like {@see SealedBoxKms}, deployments that load only the public key can encrypt
 * but cannot decrypt, and deployments that load the keypair can do both.
 * Unlike it, additional authenticated data is supported.
 *
 * Anyone with the public key can produce valid ciphertext, so decryption doesn't authenticate the writer.
 *
 * Each entry returned by the {@see KeyLoaderInterface} must be either:
 *   - a 1216-byte public key (encrypt-only mode), or
 *   - a 1248-byte keypair (sk || pk, the libsodium convention) for full mode.
 *
 * Generate keypairs with:
 *
 *     $keypair = sodium_crypto_kem_keypair();              // 1248 bytes
 *     $publicKey = sodium_crypto_kem_publickey($keypair);  // 1216 bytes
 *
 * Requires PHP 8.6 built against libsodium 1.0.22 or later, or paragonie/sodium_compat 2.6 or later.
 *
 * On the decrypt path, both `KeyNotFoundException` and the public-key-only
 * case are masked as {@see DecryptionFailedException} (key-enumeration
 * oracle hardening, and consistency with the rest of the component).
 *
 * A ciphertext is laid out as `version || encapsulation || nonce || sealed`.
 * The AEAD authenticates the version, the encapsulation, the key id and the caller's AAD.
 *
 * @author Joppe De Cuyper <hello@joppe.dev>
 *
 * @experimental
 */
final class XWingKms implements DecrypterInterface, EncrypterInterface, DataKeyGeneratorInterface
{
    private const int VERSION = 1;
    // sizes fixed by the X-Wing spec, so the class loads where ext-sodium lacks its constants
    private const int PUBLIC_KEY_BYTES = 1216;
    private const int KEYPAIR_BYTES = 32 + 1216;
    // version byte + X-Wing encapsulation
    private const int HEADER_BYTES = 1 + 1120;

    public function __construct(private readonly KeyLoaderInterface $keys)
    {
        if (!\function_exists('sodium_crypto_kem_enc')) {
            throw new LogicException('The XWingKms backend requires PHP 8.6 with libsodium 1.0.22 or later. Alternatively, try running "composer require paragonie/sodium_compat" if you cannot upgrade.');
        }
    }

    public function encrypt(string $keyId, #[\SensitiveParameter] string $plaintext, string $aad = ''): Ciphertext
    {
        $publicKey = $this->loadPublicKey($keyId);

        try {
            [$encapsulated, $sharedSecret] = sodium_crypto_kem_enc($publicKey);
        } catch (\SodiumException $e) {
            throw new InvalidArgumentException(\sprintf('Key "%s" is not a valid X-Wing public key.', $keyId), 0, $e);
        }

        $header = \chr(self::VERSION).$encapsulated;
        $nonce = random_bytes(\SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $sealed = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, self::bind($header, $keyId, $aad), $nonce, $sharedSecret);
        sodium_memzero($sharedSecret);

        return new Ciphertext($header.$nonce.$sealed, $keyId);
    }

    public function decrypt(Ciphertext $ciphertext, string $aad = ''): string
    {
        try {
            $material = $this->keys->load($ciphertext->keyId);
        } catch (KeyNotFoundException $e) {
            throw new DecryptionFailedException($e);
        }

        if (self::KEYPAIR_BYTES !== \strlen($material)) {
            throw new DecryptionFailedException();
        }

        $blob = $ciphertext->blob;
        if (\strlen($blob) < self::HEADER_BYTES + \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES + \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES || self::VERSION !== \ord($blob[0])) {
            throw new DecryptionFailedException();
        }

        $header = substr($blob, 0, self::HEADER_BYTES);
        $nonce = substr($blob, self::HEADER_BYTES, \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $sealed = substr($blob, self::HEADER_BYTES + \SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        // a tampered encapsulation yields an unrelated secret (implicit rejection), which the AEAD then refuses
        $secretKey = sodium_crypto_kem_secretkey($material);
        try {
            $sharedSecret = sodium_crypto_kem_dec(substr($header, 1), $secretKey);
        } catch (\SodiumException $e) {
            // libsodium refuses a small-order X25519 share instead of rejecting it implicitly
            throw new DecryptionFailedException($e);
        } finally {
            sodium_memzero($secretKey);
        }
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($sealed, self::bind($header, $ciphertext->keyId, $aad), $nonce, $sharedSecret);
        sodium_memzero($sharedSecret);

        if (false === $plaintext) {
            throw new DecryptionFailedException();
        }

        return $plaintext;
    }

    public function generateDataKey(string $keyId, int $length = 32, string $aad = ''): DataKey
    {
        if ($length < 16) {
            throw new InvalidArgumentException(\sprintf('Data key length must be at least 16 bytes, %d given.', $length));
        }

        $plaintext = random_bytes($length);

        return new DataKey($plaintext, $this->encrypt($keyId, $plaintext, $aad));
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
     * Length prefixes keep the key id and the caller's AAD apart.
     */
    private static function bind(string $header, string $keyId, string $aad): string
    {
        return $header.pack('N', \strlen($keyId)).$keyId.$aad;
    }

    private function loadPublicKey(string $keyId): string
    {
        $material = $this->keys->load($keyId);

        return match (\strlen($material)) {
            self::PUBLIC_KEY_BYTES => $material,
            self::KEYPAIR_BYTES => sodium_crypto_kem_publickey($material),
            default => throw new InvalidArgumentException(\sprintf('Key "%s" must be either a %d-byte public key or a %d-byte keypair, %d bytes given.', $keyId, self::PUBLIC_KEY_BYTES, self::KEYPAIR_BYTES, \strlen($material))),
        };
    }
}
