KeyManagement Component
=======================

The KeyManagement component provides a unified abstraction over Key Management
Systems such as AWS KMS, Azure Key Vault, Google Cloud KMS, HashiCorp Vault
Transit, Scaleway Key Manager and KMIP servers. It exposes a small high-level API for
encrypting/decrypting payloads, generating data keys for envelope encryption,
and keeps master keys in the underlying KMS.
Envelope encryption obtains plaintext data keys to encrypt payloads locally.
A client made of several providers keeps every ciphertext readable when one of them is lost.

**This Component is experimental**.
[Experimental features](https://symfony.com/doc/current/contributing/code/experimental.html)
are not covered by Symfony's
[Backward Compatibility Promise](https://symfony.com/doc/current/contributing/code/bc.html).

Getting Started
---------------

```bash
composer require symfony/key-management
```

```php
use Symfony\Component\KeyManagement\KeyLoader\InMemoryKeyLoader;
use Symfony\Component\KeyManagement\Local\SodiumKms;
use Symfony\Component\KeyManagement\Envelope;
use Symfony\Component\KeyManagement\EnvelopeEncrypter;

// Local libsodium-backed provider, suitable for tests and development.
// The component also ships `OpenSslKms` (AES-256-GCM, no ext-sodium
// requirement, at most 2^32 encryptions per key because its IVs are
// random), `SealedBoxKms` and `XWingKms` (asymmetric). Cloud and Flysystem
// backends ship as separate bridges (symfony/aws-key-management,
// symfony/hashicorp-vault-key-management, symfony/kmip-key-management,
// symfony/flysystem-key-management, ...).
$kms = new SodiumKms(new InMemoryKeyLoader([
    'app-key' => sodium_crypto_aead_xchacha20poly1305_ietf_keygen(),
]));

// Direct mode: short payloads (config secrets, tokens, ...).
$ciphertext = $kms->encrypt('app-key', 'hello world');
$plaintext  = $kms->decrypt($ciphertext);

// Envelope mode: arbitrary-size payloads (files, DB rows, ...). The KMS only
// sees the wrapped data key, never the bulk plaintext. The Envelope is
// self-contained (it carries the wrapped DEK, IV, tag and ciphertext);
// persist it as-is. Same flow regardless of which KMS backend is used.
$envelopeEncrypter = new EnvelopeEncrypter($kms);

$envelope = $envelopeEncrypter->encrypt('app-key', $payload);
file_put_contents($path, $envelope);

$payload = $envelopeEncrypter->decrypt(Envelope::fromBytes(file_get_contents($path)));
```

`EnvelopeEncrypter` authenticates the AAD locally and doesn't pass the AAD to the KMS.
The local authentication also covers the envelope format, key ID and wrapped data key.
Stored envelopes derive a separate AES key per payload with HKDF-SHA-256 and a fresh random 32-byte salt.
They authenticate their format, data key reference and salt, so rewrapping preserves existing payloads.
Earlier experimental implementations used different authenticated data.
Migrate those envelopes with the previous implementation and the trusted original AAD, then encrypt the plaintext with the current implementation.
Derived Vault keys also need migration for the new [derivation context framing](Bridge/HashiCorpVault/README.md#migrating-derived-keys).
The self-contained fallback of `StoredEnvelopeEncrypter` has the same restriction.

Each bridge under `Symfony\Component\KeyManagement\Bridge\` is published as its
own Composer package and documents the DSN schemes it supports in its own
README. `symfony/doctrine-dbal-key-management` ships a Doctrine DBAL Type that
decorates any parent Type with column-level envelope encryption, and
`symfony/doctrine-orm-key-management` the attribute filling a blind index on
flush.

Encryption doesn't prove which row or tenant a value belongs to.
Supply the expected context as AAD and verify ownership before using decrypted values.
A valid older ciphertext can still decrypt.
Replay protection needs trusted state that an attacker can't roll back.

Anyone holding a public encryption key can create valid ciphertext.
`SealedBoxKms` and `XWingKms` therefore don't authenticate the writer, including when used for envelope encryption.
The same is true of a `CompositeKms` that has such a member, because one member is enough to read a ciphertext.
Use a separate secret MAC or trusted-writer signature over the value and expected context when writes must be authenticated.

A self-contained envelope contains the ID of the master key that wrapped its data key.
The KMS client decrypts with that key.
A database writer can create such an envelope under any master key that your KMS credentials can use.
On AWS, this includes keys of other accounts when your IAM policy allows `kms:Decrypt` on `"Resource": "*"`.
List your own key ARNs instead.
On Google Cloud, the owner of a key can allow your service account to use it without any change on your side.
Authenticate the value separately, as described above, when this matters.
Envelopes that refer to a data key store don't have this problem, because the store checks every stored key with a secret.

Most backends wrap a data key the way they encrypt a value.
`decrypt()` then returns a wrapped data key, and `unwrapDataKey()` accepts a value that `encrypt()` wrote.
This is the case of `OpenSslKms`, `SodiumKms`, `SealedBoxKms`, `XWingKms`, AWS KMS, Google Cloud KMS, HashiCorp Vault Transit, KMIP and Scaleway Key Manager, and of the members of a `CompositeKms` after the first.
To keep direct mode apart, pass an AAD to each direct `encrypt()` and `decrypt()`.
Or use a separate master key, and name it when decrypting instead of reading it from the database.
A `CompositeKms` decrypts under the key ids stored in its ciphertexts and ignores the key that you name.
So only an AAD works there.
`SealedBoxKms` accepts no AAD, so only a separate master key works there.
`bind_wrapping_context` does the same for the keys of a data key store, where the backend accepts an AAD.
Self-contained envelopes wrap their data key without one.

Protecting keys against quantum computers
-----------------------------------------

`XWingKms` wraps keys with X-Wing, a hybrid of X25519 and ML-KEM-768 (FIPS 203).
Data it encrypts stays confidential as long as either algorithm holds.
Use it instead of `SealedBoxKms` when ciphertext must stay secret for years, since a recorded ciphertext could be decrypted later.
It needs PHP 8.6 with the `sodium` extension built against libsodium 1.0.22 or later, or `paragonie/sodium_compat` 2.6 or later.

```php
$keypair = sodium_crypto_kem_keypair();
$secretKey = sodium_crypto_kem_secretkey($keypair); // 32 bytes, keep secret, needed to decrypt
$publicKey = sodium_crypto_kem_publickey($keypair); // 1216 bytes, enough to encrypt
```

Configure it with the `sodium-xwing://?keys[<id>]=<base64url>` or `sodium-xwing+dir:///path/to/keys` DSN.
Inline keys must be base64url-encoded, or percent-encoded (`+` as `%2B`), since the query string reads `+` as a space.
Unlike `SealedBoxKms`, it supports additional authenticated data.

Searching an encrypted column
-----------------------------

Encryption is randomized, so two encryptions of the same value differ and
`WHERE email = ?` never matches. A blind index keeps a searchable trace in a
sibling column: a keyed digest of the value, equal for equal values. It takes a
data key of its own, a name, and what of the value to index.

```php
use Symfony\Component\KeyManagement\BlindIndex;
use Symfony\Component\KeyManagement\BlindIndex\Projection\Email;

$index = new BlindIndex($kms, $wrappedIndexKey, 'user-email', new Email());

$user->setEmailIndex($index->of($email));                      // on the way in
$repository->findOneBy(['emailIndex' => $index->of($email)]);  // and on the way out
```

The key is minted once with `key-management:generate-data-key` and kept wrapped
in the configuration, a `Ciphertext` of the `key_id` and `wrapped` values that
command prints, unwrapped once per process rather than reached for per value.
It must never rotate: every tag already written was derived under it.
`StoredKeyBlindIndex` names a key a store holds instead. Tags are derived under
a subkey named by the index, so one key serves several indexes and no two of
them tag a value alike.

The projection says what of the value is indexed: `Projection\Verbatim` folds
nothing, `Projection\Email` and `Projection\EmailDomain` ship as well, and
anything else implements `ProjectionInterface`. A `CoveringProjectionInterface`
covers several forms of one value, every bucket a number falls in or every
prefix of a name, and `allOf()` then gives a tag per form for a column that
holds them all. It leaks more than the note below: the number of tags is the
number of forms, and rows sharing a form share a tag.

Equal values give equal tags, so the column tells anyone reading it which rows
share a value and how often each occurs. Index what is high-entropy and looked
up by equality, and leave the rest to a decrypted scan.

A tag isn't authenticated. A database writer can copy it to another row together
with the encrypted value. Finding a row by its tag doesn't prove that the row
owns the value.

On a Doctrine entity, `symfony/doctrine-orm-key-management` writes the tag
itself on every flush:

```php
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Attribute\BlindIndexed;

#[ORM\Column(type: 'encrypted_string', length: 180)]
private string $email = '';

#[ORM\Column(length: 64)]
#[BlindIndexed('email', 'user-email')]
private string $emailIndex = '';
```

Resources
---------

 * [Documentation](https://symfony.com/doc/current/components/key-management.html)
 * [Contributing](https://symfony.com/doc/current/contributing/index.html)
 * [Report issues](https://github.com/symfony/symfony/issues) and
   [send Pull Requests](https://github.com/symfony/symfony/pulls)
   in the [main Symfony repository](https://github.com/symfony/symfony)
