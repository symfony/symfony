<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\KeyManagement;

use Symfony\Component\KeyManagement\Exception\DecryptionFailedException;
use Symfony\Component\KeyManagement\Exception\KeyNotFoundException;
use Symfony\Component\KeyManagement\Exception\RuntimeException;
use Symfony\Component\KeyManagement\Exception\UnsupportedOperationException;

/**
 * Capability interface for KMS backends that produce envelope-encryption data keys (DEKs).
 *
 * The DEK is returned both in plaintext (for local symmetric encryption of
 * large payloads) and wrapped by the master key (for persistence). The master
 * key never leaves the KMS.
 *
 * Backends expose this primitive in different ways. Concrete bridges may:
 *   - call a native one-shot endpoint (AWS KMS `GenerateDataKey`, Vault
 *     `transit/datakey/plaintext`);
 *   - generate the DEK locally with `random_bytes()` and round-trip it through
 *     the KMS using `wrapKey/unwrapKey` (Azure Key Vault) or
 *     plain `encrypt` (this is what {@see Local\SodiumKms}, {@see Bridge\GoogleCloudKms\GoogleCloudKms}, {@see Bridge\Kmip\KmipKms} and {@see Bridge\Scaleway\ScalewayKms} do);
 *   - decline support and not implement this interface, in which case callers
 *     detect the capability with `instanceof`.
 *
 * Every shipped backend but Azure Key Vault unwraps through the operation that decrypts, and so does a {@see CompositeKms} for its members after the first.
 * {@see DecrypterInterface::decrypt()} then returns a wrapped data key, and {@see unwrapDataKey()} accepts a value that {@see EncrypterInterface::encrypt()} wrote.
 * Pass an AAD to direct encryption, or use a separate master key that the caller names when decrypting.
 * A {@see CompositeKms} decrypts under the key ids stored in its ciphertexts and ignores the key that the caller names.
 * So only an AAD works there.
 * {@see Local\SealedBoxKms} accepts no AAD, so only a separate master key works there.
 *
 * Supported `$length` values vary by bridge.
 * HashiCorp Vault Transit accepts only 16, 32 or 64 bytes.
 * AWS KMS, Azure Key Vault, Google Cloud KMS, KMIP, Scaleway Key Manager and the local backends accept lengths of at least 16 bytes, subject to their payload limits.
 * The lengths supported by every shipped bridge are `{16, 32, 64}`.
 * {@see EnvelopeEncrypter} sticks to the `SelfContainedFormat` defaults (32 bytes
 * for V1) so users only hit bridge-specific limits when they call
 * `generateDataKey()` themselves with a custom length.
 *
 * @author Florent Morselli <florent.morselli@spomky-labs.com>
 *
 * @experimental
 */
interface DataKeyGeneratorInterface
{
    /**
     * @param positive-int $length Length of the data key in bytes; backend-specific minimum (e.g. 16 for AES-128). Each implementation throws `InvalidArgumentException` if the requested length is outside its accepted range. See the class-level docblock for the cross-backend `{16, 32, 64}` intersection.
     * @param string       $aad    Bound to the wrapped form, must match on unwrap
     *
     * @throws KeyNotFoundException          If `$keyId` is unknown to the backend
     * @throws UnsupportedOperationException If the backend cannot generate data keys
     * @throws RuntimeException              On any other backend failure
     */
    public function generateDataKey(string $keyId, int $length = 32, string $aad = ''): DataKey;

    /**
     * Wraps a DEK the caller already holds, the way {@see generateDataKey()} wraps the one it mints.
     *
     * {@see EncrypterInterface::encrypt()} is no substitute: Azure Key Vault encrypts and wraps
     * through two operations, each under its own algorithm, and {@see unwrapDataKey()} reads the second.
     *
     * @param string $aad Bound to the wrapped form, must match on unwrap
     *
     * @throws KeyNotFoundException          If `$keyId` is unknown to the backend
     * @throws UnsupportedOperationException If `$aad` is non-empty and the backend cannot enforce it
     * @throws RuntimeException              On any other backend failure
     */
    public function wrapDataKey(string $keyId, #[\SensitiveParameter] string $dataKey, string $aad = ''): Ciphertext;

    /**
     * Unwraps a previously-wrapped DEK and returns it as a {@see DataKey}.
     *
     * This is the inverse of {@see generateDataKey()} and {@see wrapDataKey()}: the recovered
     * plaintext is subject to the same auto-wipe semantics as a freshly generated one.
     *
     * @param string $aad Must match the AAD supplied at wrap time
     *
     * @throws KeyNotFoundException          If the wrapped ciphertext's key is unknown
     * @throws DecryptionFailedException     If the backend identifies tampering, a wrong key, or an AAD mismatch
     * @throws RuntimeException              If the backend reports an operational or ambiguous failure that it cannot identify as a ciphertext failure
     * @throws UnsupportedOperationException If `$aad` is non-empty and the backend cannot enforce it
     */
    public function unwrapDataKey(Ciphertext $wrapped, string $aad = ''): DataKey;
}
