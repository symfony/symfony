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
 *
 * Like {@see SealedBoxKms}, deployments that load only the public key can encrypt
 * but cannot decrypt, and deployments that load the secret key can do both.
 * Unlike it, additional authenticated data is supported.
 *
 * Anyone with the public key can produce valid ciphertext, so decryption doesn't authenticate the writer.
 *
 * Each entry returned by the {@see KeyLoaderInterface} must be either:
 *   - a 1216-byte public key (encrypt-only mode), or
 *   - a 32-byte secret key for full mode.
 *
 * Encrypting with a secret key derives the public key again on each call,
 * so deployments that mostly encrypt should load the public key.
 *
 * Generate keys with:
 *
 *     $keypair = sodium_crypto_kem_keypair();
 *     $secretKey = sodium_crypto_kem_secretkey($keypair);  // 32 bytes
 *     $publicKey = sodium_crypto_kem_publickey($keypair);  // 1216 bytes
 *
 * Requires PHP 8.6 built against libsodium 1.0.22 or later, or paragonie/sodium_compat 2.6 or later.
 *
 * On the decrypt path, both `KeyNotFoundException` and the public-key-only
 * case are masked as {@see DecryptionFailedException} (key-enumeration
 * oracle hardening, and consistency with the rest of the component).
 *
 * A ciphertext is laid out as `version || encapsulation || sealed`.
 * Each payload is sealed with single-shot HPKE (RFC 9180) in base mode,
 * with X-Wing, HKDF-SHA256 and ChaCha20-Poly1305, so that any HPKE library can open it.
 * The HPKE info is the version byte followed by the key id, and the HPKE AAD is the caller's AAD.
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
    private const int SECRET_KEY_BYTES = 32;
    private const int ENCAPSULATION_BYTES = 1120;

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
            [$encapsulation, $sharedSecret] = sodium_crypto_kem_enc($publicKey);
        } catch (\SodiumException $e) {
            throw new InvalidArgumentException(\sprintf('Key "%s" is not a valid X-Wing public key.', $keyId), 0, $e);
        }

        [$key, $nonce] = self::getHpkeKeyAndNonce($sharedSecret, $keyId);
        sodium_memzero($sharedSecret);
        $sealed = sodium_crypto_aead_chacha20poly1305_ietf_encrypt($plaintext, $aad, $nonce, $key);
        sodium_memzero($key);

        return new Ciphertext(\chr(self::VERSION).$encapsulation.$sealed, $keyId);
    }

    public function decrypt(Ciphertext $ciphertext, string $aad = ''): string
    {
        try {
            $secretKey = $this->keys->load($ciphertext->keyId);
        } catch (KeyNotFoundException $e) {
            throw new DecryptionFailedException($e);
        }

        if (self::SECRET_KEY_BYTES !== \strlen($secretKey)) {
            throw new DecryptionFailedException();
        }

        $blob = $ciphertext->blob;
        if (\strlen($blob) < 1 + self::ENCAPSULATION_BYTES + \SODIUM_CRYPTO_AEAD_CHACHA20POLY1305_IETF_ABYTES || self::VERSION !== \ord($blob[0])) {
            throw new DecryptionFailedException();
        }

        // a tampered encapsulation yields an unrelated secret (implicit rejection), which the AEAD then refuses
        try {
            $sharedSecret = sodium_crypto_kem_dec(substr($blob, 1, self::ENCAPSULATION_BYTES), $secretKey);
        } catch (\SodiumException $e) {
            // libsodium refuses a small-order X25519 share instead of rejecting it implicitly
            throw new DecryptionFailedException($e);
        }

        [$key, $nonce] = self::getHpkeKeyAndNonce($sharedSecret, $ciphertext->keyId);
        sodium_memzero($sharedSecret);
        $plaintext = sodium_crypto_aead_chacha20poly1305_ietf_decrypt(substr($blob, 1 + self::ENCAPSULATION_BYTES), $aad, $nonce, $key);
        sodium_memzero($key);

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
     * Derives the key and the nonce of single-shot HPKE.
     *
     * This follows the key schedule of RFC 9180 in base mode, with X-Wing, HKDF-SHA256 and ChaCha20-Poly1305.
     *
     * @return array{string, string}
     */
    private static function getHpkeKeyAndNonce(#[\SensitiveParameter] string $sharedSecret, string $keyId): array
    {
        $prefix = "HPKE-v1HPKE\x64\x7a\x00\x01\x00\x03";
        $info = \chr(self::VERSION).$keyId;
        $context = "\0".hash_hmac('sha256', $prefix.'psk_id_hash', '', true).hash_hmac('sha256', $prefix.'info_hash'.$info, '', true);
        $secret = hash_hmac('sha256', $prefix.'secret', $sharedSecret, true);

        return [
            hash_hmac('sha256', "\0\x20".$prefix.'key'.$context."\x01", $secret, true),
            substr(hash_hmac('sha256', "\0\x0c".$prefix.'base_nonce'.$context."\x01", $secret, true), 0, \SODIUM_CRYPTO_AEAD_CHACHA20POLY1305_IETF_NPUBBYTES),
        ];
    }

    private function loadPublicKey(string $keyId): string
    {
        $material = $this->keys->load($keyId);

        return match (\strlen($material)) {
            self::PUBLIC_KEY_BYTES => $material,
            self::SECRET_KEY_BYTES => sodium_crypto_kem_publickey(sodium_crypto_kem_seed_keypair($material)),
            default => throw new InvalidArgumentException(\sprintf('Key "%s" must be either a %d-byte public key or a %d-byte secret key, %d bytes given.', $keyId, self::PUBLIC_KEY_BYTES, self::SECRET_KEY_BYTES, \strlen($material))),
        };
    }
}
