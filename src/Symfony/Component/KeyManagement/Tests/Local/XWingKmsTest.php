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
    private string $secretKey;
    private string $publicKey;

    protected function setUp(): void
    {
        $keypair = sodium_crypto_kem_keypair();
        $this->secretKey = sodium_crypto_kem_secretkey($keypair);
        $this->publicKey = sodium_crypto_kem_publickey($keypair);
    }

    public function testRoundTripWithSecretKey()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->secretKey]));

        $ciphertext = $kms->encrypt('app', 'hello');

        $this->assertSame('app', $ciphertext->keyId);
        $this->assertSame('hello', $kms->decrypt($ciphertext));
    }

    public function testEncryptOnlyDeploymentCanEncryptWithPublicKeyOnly()
    {
        $writer = new XWingKms(new InMemoryKeyLoader(['app' => $this->publicKey]));
        $reader = new XWingKms(new InMemoryKeyLoader(['app' => $this->secretKey]));

        $this->assertSame('committed-secret', $reader->decrypt($writer->encrypt('app', 'committed-secret')));
    }

    public function testDecryptingWithPublicKeyOnlyFailsWithoutLeakingTheReason()
    {
        $reader = new XWingKms(new InMemoryKeyLoader(['app' => $this->secretKey]));
        $writer = new XWingKms(new InMemoryKeyLoader(['app' => $this->publicKey]));

        $this->expectException(DecryptionFailedException::class);
        $writer->decrypt($reader->encrypt('app', 'hello'));
    }

    public function testDecryptingWithAnotherSecretKeyFails()
    {
        $writer = new XWingKms(new InMemoryKeyLoader(['app' => $this->publicKey]));
        $other = new XWingKms(new InMemoryKeyLoader(['app' => sodium_crypto_kem_secretkey(sodium_crypto_kem_keypair())]));

        $this->expectException(DecryptionFailedException::class);
        $other->decrypt($writer->encrypt('app', 'hello'));
    }

    public function testCiphertextsAreNotDeterministic()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->secretKey]));

        $this->assertNotSame($kms->encrypt('app', 'hello')->blob, $kms->encrypt('app', 'hello')->blob);
    }

    public function testRoundTripWithAad()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->secretKey]));

        $this->assertSame('hello', $kms->decrypt($kms->encrypt('app', 'hello', 'tenant=acme'), 'tenant=acme'));
    }

    public function testDecryptWithAnotherAadFails()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->secretKey]));
        $ciphertext = $kms->encrypt('app', 'hello', 'tenant=acme');

        $this->expectException(DecryptionFailedException::class);
        $kms->decrypt($ciphertext, 'tenant=other');
    }

    public function testCiphertextIsBoundToItsKeyId()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->secretKey, 'other' => $this->secretKey]));
        $ciphertext = $kms->encrypt('app', 'hello');

        $this->expectException(DecryptionFailedException::class);
        $kms->decrypt(new Ciphertext($ciphertext->blob, 'other'));
    }

    public function testCiphertextsAreSealedWithHpke()
    {
        // The secret key and the ciphertext come from Go's crypto/hpke
        // "hello" is sealed with RFC 9180 HPKE in base mode, with X-Wing, HKDF-SHA256, ChaCha20-Poly1305, "\x01app" as info and "column=email" as AAD
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => hex2bin('5fda32840ec03608dcda4bec5eaf3c26f0ab233f0b6d45600827cee63852a7eb')]));
        $blob = "\x01".hex2bin('87b8a3314037b8bcba95e1cd6f80bb921d8614557ada0155f4cd3810797a342acd4560352e99deb3dcb336bdf753e7bd7ee3b3a6c8d6c7d1d4a23cb7b8c370d92f3e79c540dc2c09001fa9e01818e3f6b35f2b4b4fae0156e49e7d2dd8433e75c50a6ad158a1f83f44ee1a4a1e6acbc97a4d562928643ea5d049bf9000a5a40d3bf3c16fc90dc70ac23a8f57aaab1fa13ba57216d2387aa09c6bf5de92dc116e0a82ea1c2f1fa3872fae25b650e102bffd863ca50c653146d50ec99ae797185eac78ee47b88e3cba6650ad285c1ea926fa725dab9ab133e95ca78f4768da55623777e76af8d1b9a55dbb908e3f7ce9607b4186efcb3daabec53dbb909d7c0b5b2f3ff7451d4f8da255514f7af041e086e87b42bc0a56d209de2600fe122a9c0df6e18e2093019e5bab81cbf488295a9d2a9fd5a42d952a1c15c080ff42917f3b80620d06e9666d37b6bf49b40ca253c3b92249a16eec0ae2d0cc0f32b960e382d3460c129cd1741a9a18feebc1657c2c2067905ee8fba49c9dac41ab7cfc344d8e3fd3b98425c2fd9be8f7a39ff37c372625fe406bdaf78a199971f57d7d24852738e13da997ec9718c19e68366d34acfb8d6ca386d986822ef871e9108bc85fa06d015262d90521d88609aee2a5775b980f6d2a600ae980a2ae5adb33e41e8b19ba3d923bea646df182499da16d3df4191f6ed610d249d5a4c9fe54302d11d89636e7af3b5dfe938a3f164848a453f1e3d2e63a042d6d0b5bec0b9b97ee213d9e186e91bf948e40d87b0543fefcfa452306895135433f43d9457b54d0f1a39bd6d65440e1a8d6c0ee28b9aafa8e6dc01accbe3ed48ce850d170d8fba78fb15754cd831cc3cf5d4f64299aaa4dabd1560b1edeb4644d44df2ac9352bafc270527297f2f2da7911de11eb6baec71839d000b176cb1d84727c53bdb295cd992c6a9ae119641eda9a8ad04b385aa09aa1377de9b24dd0505824aaf12edb3b2f77f91a33773649e3bcf84375d912f547a4f53a8034fcd0c660e9ca5cd1140710935396423e6f20084d63d2c8b8b522fd9e9f0cff19bde8707d77c6cf69c27bfdfb9e6203088519cff29b5e00b1e7595a86a697bd66a4cad06ebb75c7693b1e73b18582ee90ee3c0337d8158b3960ef0207f7d2c14015e136379ce7c53822fcbd6f9fd871aaa3929c7ad824f745e3072f6726a68e1802058a28c3a1940ec302ce34b309cf68647866d4d54a4e0af54e5f672d139ac3344c7e314be5eac41b2b7d159d5f0404b5311576f4ea61a52583502ec9e1ee7ec7e8b351f8482872753693940aaae79d8a6a83765f1b1020a08683bb0e8566390643e64463e3cec11d1d1c0f120c41c205cfc75dd17e533852ad274927dcae9bffd095f4b2b2baa83e747b93c3334faa2b8ee6ff62dc2012bd22b855dd215661149a1f9b9cae778017e58d1e9c2ee193a2b8222a615b36d6b9cdb8c6d0e66f61db0073418f30ef2fd4428406b846547c8a041485f2e16e221e87212b1ddbda61e73a064e573ba6952b49c2d008ee8bf9085e717a6a06e6a98eb22475e2e0ddca8cfa4222e671aa1eb60bde4d0f82969a8b043d8a6a19d1bd8c44029f80256e7fc0a0');

        $this->assertSame('hello', $kms->decrypt(new Ciphertext($blob, 'app'), 'column=email'));
    }

    public function testCiphertextOverheadIsTheVersionTheEncapsulationAndTheTag()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->publicKey]));

        $this->assertSame(1 + 1120 + 16 + 5, \strlen($kms->encrypt('app', 'hello')->blob));
    }

    public function testTamperedPayloadFails()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->secretKey]));
        $blob = $kms->encrypt('app', 'hello')->blob;

        $this->expectException(DecryptionFailedException::class);
        $kms->decrypt(new Ciphertext(substr_replace($blob, $blob[-1] ^ "\x01", -1, 1), 'app'));
    }

    public function testTamperedEncapsulationFails()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->secretKey]));
        $blob = $kms->encrypt('app', 'hello')->blob;

        $this->expectException(DecryptionFailedException::class);
        $kms->decrypt(new Ciphertext(substr_replace($blob, $blob[1] ^ "\x01", 1, 1), 'app'));
    }

    public function testUnknownVersionFails()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->secretKey]));
        $blob = $kms->encrypt('app', 'hello')->blob;

        $this->expectException(DecryptionFailedException::class);
        $kms->decrypt(new Ciphertext("\x02".substr($blob, 1), 'app'));
    }

    public function testTruncatedCiphertextFails()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->secretKey]));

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
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->secretKey]));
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
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->secretKey]));

        $dataKey = $kms->generateDataKey('app', 32);
        $captured = $dataKey->use(static fn (string $p): string => $p);

        $this->assertSame(32, \strlen($captured));
        $this->assertSame($captured, $kms->unwrapDataKey($dataKey->wrapped)->use(static fn (string $p): string => $p));
    }

    public function testAGeneratedDataKeyIsBoundToItsAad()
    {
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->secretKey]));
        $dataKey = $kms->generateDataKey('app', 32, 'column=email');

        $this->assertSame($dataKey->use(static fn (string $p): string => $p), $kms->unwrapDataKey($dataKey->wrapped, 'column=email')->use(static fn (string $p): string => $p));

        $this->expectException(DecryptionFailedException::class);
        $kms->unwrapDataKey($dataKey->wrapped, 'column=name');
    }

    public function testADataKeyWrappedWithThePublicKeyOnlyIsUnwrappedWithTheSecretKey()
    {
        $writer = new XWingKms(new InMemoryKeyLoader(['app' => $this->publicKey]));
        $reader = new XWingKms(new InMemoryKeyLoader(['app' => $this->secretKey]));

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
        $kms = new XWingKms(new InMemoryKeyLoader(['app' => $this->secretKey]));

        $this->expectException(InvalidArgumentException::class);
        $kms->generateDataKey('app', 8);
    }
}
