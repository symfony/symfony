<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\KeyManagement\Tests\Local;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\TestCase;
use Symfony\Component\KeyManagement\Ciphertext;
use Symfony\Component\KeyManagement\Exception\DecryptionFailedException;
use Symfony\Component\KeyManagement\Exception\InvalidArgumentException;
use Symfony\Component\KeyManagement\Exception\KeyNotFoundException;
use Symfony\Component\KeyManagement\KeyLoader\InMemoryKeyLoader;
use Symfony\Component\KeyManagement\Local\XWingKms;

#[RequiresFunction('sodium_crypto_kem_enc')]
class XWingKmsTest extends TestCase
{
    private string $keypair;
    private string $publicKey;

    protected function setUp(): void
    {
        $this->keypair = sodium_crypto_kem_keypair();
        $this->publicKey = sodium_crypto_kem_publickey($this->keypair);
    }

    public function testRoundTripWithKeypair()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->keypair]));

        $ciphertext = $kms->encrypt('app', 'hello');

        $this->assertSame('app', $ciphertext->keyId);
        $this->assertSame('hello', $kms->decrypt($ciphertext));
    }

    public function testEncryptOnlyDeploymentCanEncryptWithPublicKeyOnly()
    {
        $writer = new XWingKms(new InMemoryKeyLoader(['app' => $this->publicKey]));
        $reader = new XWingKms(new InMemoryKeyLoader(['app' => $this->keypair]));

        $this->assertSame('committed-secret', $reader->decrypt($writer->encrypt('app', 'committed-secret')));
    }

    public function testDecryptingWithPublicKeyOnlyFailsWithoutLeakingTheReason()
    {
        $reader = new XWingKms(new InMemoryKeyLoader(['app' => $this->keypair]));
        $writer = new XWingKms(new InMemoryKeyLoader(['app' => $this->publicKey]));

        $this->expectException(DecryptionFailedException::class);
        $writer->decrypt($reader->encrypt('app', 'hello'));
    }

    public function testDecryptingWithAnotherKeypairFails()
    {
        $writer = new XWingKms(new InMemoryKeyLoader(['app' => $this->publicKey]));
        $other = new XWingKms(new InMemoryKeyLoader(['app' => sodium_crypto_kem_keypair()]));

        $this->expectException(DecryptionFailedException::class);
        $other->decrypt($writer->encrypt('app', 'hello'));
    }

    public function testCiphertextsAreNotDeterministic()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->keypair]));

        $this->assertNotSame($kms->encrypt('app', 'hello')->blob, $kms->encrypt('app', 'hello')->blob);
    }

    public function testRoundTripWithAad()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->keypair]));

        $this->assertSame('hello', $kms->decrypt($kms->encrypt('app', 'hello', 'tenant=acme'), 'tenant=acme'));
    }

    public function testDecryptWithAnotherAadFails()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->keypair]));
        $ciphertext = $kms->encrypt('app', 'hello', 'tenant=acme');

        $this->expectException(DecryptionFailedException::class);
        $kms->decrypt($ciphertext, 'tenant=other');
    }

    public function testCiphertextIsBoundToItsKeyId()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->keypair, 'other' => $this->keypair]));
        $ciphertext = $kms->encrypt('app', 'hello');

        $this->expectException(DecryptionFailedException::class);
        $kms->decrypt(new Ciphertext($ciphertext->blob, 'other'));
    }

    public function testTamperedPayloadFails()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->keypair]));
        $blob = $kms->encrypt('app', 'hello')->blob;

        $this->expectException(DecryptionFailedException::class);
        $kms->decrypt(new Ciphertext(substr_replace($blob, $blob[-1] ^ "\x01", -1, 1), 'app'));
    }

    public function testTamperedEncapsulationFails()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->keypair]));
        $blob = $kms->encrypt('app', 'hello')->blob;

        $this->expectException(DecryptionFailedException::class);
        $kms->decrypt(new Ciphertext(substr_replace($blob, $blob[1] ^ "\x01", 1, 1), 'app'));
    }

    public function testUnknownVersionFails()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->keypair]));
        $blob = $kms->encrypt('app', 'hello')->blob;

        $this->expectException(DecryptionFailedException::class);
        $kms->decrypt(new Ciphertext("\x02".substr($blob, 1), 'app'));
    }

    public function testTruncatedCiphertextFails()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->keypair]));

        $this->expectException(DecryptionFailedException::class);
        $kms->decrypt(new Ciphertext("\x01short", 'app'));
    }

    public function testInvalidKeyMaterialIsRejectedAtFirstUse()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => 'too-short']));

        $this->expectException(InvalidArgumentException::class);
        $kms->encrypt('app', 'hello');
    }

    public static function provideInvalidPublicKeys(): iterable
    {
        // an X-Wing public key is the ML-KEM-768 key (1184 bytes) followed by the X25519 key (32 bytes)
        yield 'small-order X25519 key' => [static fn (string $publicKey) => substr($publicKey, 0, 1184).str_repeat("\0", 32)];
        yield 'non-canonical ML-KEM-768 key' => [static fn (string $publicKey) => str_repeat("\xff", 1184).substr($publicKey, 1184)];
    }

    #[DataProvider('provideInvalidPublicKeys')]
    public function testAnInvalidPublicKeyIsRejected(\Closure $corrupt)
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $corrupt($this->publicKey)]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Key "app" is not a valid X-Wing public key.');
        $kms->encrypt('app', 'hello');
    }

    public function testASmallOrderX25519ShareFailsAsDecryptionFailure()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->keypair]));
        $ciphertext = $kms->encrypt('app', 'hello');

        // the encapsulation is the ML-KEM-768 ciphertext (1088 bytes) followed by the X25519 share (32 bytes)
        $blob = substr_replace($ciphertext->blob, str_repeat("\0", 32), 1 + 1088, 32);

        $this->expectException(DecryptionFailedException::class);
        $kms->decrypt(new Ciphertext($blob, 'app'));
    }

    public function testEncryptOnUnknownKeyThrows()
    {
        $kms = new XWingKms(new InMemoryKeyLoader([]));

        $this->expectException(KeyNotFoundException::class);
        $kms->encrypt('missing', 'hello');
    }

    public function testDecryptOnUnknownKeyMasksAsDecryptionFailure()
    {
        $kms = new XWingKms(new InMemoryKeyLoader([]));

        $this->expectException(DecryptionFailedException::class);
        $kms->decrypt(new Ciphertext('whatever', 'missing'));
    }

    public function testDataKeyRoundTrip()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->keypair]));

        $dataKey = $kms->generateDataKey('app', 32);
        $captured = $dataKey->use(static fn (string $p): string => $p);

        $this->assertSame(32, \strlen($captured));
        $this->assertSame($captured, $kms->unwrapDataKey($dataKey->wrapped)->use(static fn (string $p): string => $p));
    }

    public function testADataKeyWrappedWithThePublicKeyOnlyIsUnwrappedWithTheKeypair()
    {
        $writer = new XWingKms(new InMemoryKeyLoader(['app' => $this->publicKey]));
        $reader = new XWingKms(new InMemoryKeyLoader(['app' => $this->keypair]));

        $wrapped = $writer->wrapDataKey('app', str_repeat("\xAA", 32), 'column=email');

        $this->assertSame(str_repeat("\xAA", 32), $reader->unwrapDataKey($wrapped, 'column=email')->use(static fn (string $p): string => $p));
    }

    public function testDataKeyGenerationOnEncryptOnlyDeploymentWorks()
    {
        $writer = new XWingKms(new InMemoryKeyLoader(['app' => $this->publicKey]));

        $this->assertSame(32, \strlen($writer->generateDataKey('app', 32)->use(static fn (string $p): string => $p)));
    }

    public function testShortDataKeyIsRejected()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->keypair]));

        $this->expectException(InvalidArgumentException::class);
        $kms->generateDataKey('app', 8);
    }
}
