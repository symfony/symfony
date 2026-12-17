<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\Tests\Secrets;

use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Secrets\SodiumVault;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\String\LazyString;

#[RequiresPhpExtension('sodium')]
class SodiumVaultTest extends TestCase
{
    private string $secretsDir;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->secretsDir = sys_get_temp_dir().'/sf_framework-bundle_'.hash('xxh32', __FILE__).'/test/';
        $this->filesystem->remove($this->secretsDir);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove(\dirname($this->secretsDir));
    }

    public function testGenerateKeys()
    {
        $vault = new SodiumVault($this->secretsDir);

        $this->assertTrue($vault->generateKeys());
        $this->assertFileExists($this->secretsDir.'/test.encrypt.public.php');
        $this->assertFileExists($this->secretsDir.'/test.decrypt.private.php');
        $this->assertSame(\SODIUM_CRYPTO_BOX_KEYPAIRBYTES, \strlen(include $this->secretsDir.'/test.decrypt.private.php'));

        $encKey = $this->filesystem->readFile($this->secretsDir.'/test.encrypt.public.php');
        $decKey = $this->filesystem->readFile($this->secretsDir.'/test.decrypt.private.php');

        $this->assertFalse($vault->generateKeys());
        $this->assertStringEqualsFile($this->secretsDir.'/test.encrypt.public.php', $encKey);
        $this->assertStringEqualsFile($this->secretsDir.'/test.decrypt.private.php', $decKey);

        $this->assertTrue($vault->generateKeys(true));
        $this->assertStringNotEqualsFile($this->secretsDir.'/test.encrypt.public.php', $encKey);
        $this->assertStringNotEqualsFile($this->secretsDir.'/test.decrypt.private.php', $decKey);
    }

    public function testEncryptAndDecrypt()
    {
        $vault = new SodiumVault($this->secretsDir);
        $vault->generateKeys();

        $plain = "plain\ntext";

        $vault->seal('foo', $plain);

        $decrypted = $vault->reveal('foo');
        $this->assertSame($plain, $decrypted);

        $this->assertSame(['foo' => null], $vault->list());
        $this->assertSame(['foo' => $plain], $vault->list(true));

        $this->assertTrue($vault->remove('foo'));
        $this->assertFalse($vault->remove('foo'));

        $this->assertSame([], $vault->list());
    }

    public function testDerivedSecretEnvVar()
    {
        $vault = new SodiumVault($this->secretsDir, null, 'MY_SECRET');
        $vault->generateKeys();
        $vault->seal('FOO', 'bar');

        $this->assertSame(['FOO', 'MY_SECRET'], array_keys($vault->loadEnvVars()));
    }

    public function testEmptySecretEnvVar()
    {
        $vault = new SodiumVault($this->secretsDir, '', 'MY_SECRET');
        $envVars = $vault->loadEnvVars();
        $envVars['MY_SECRET'] = (string) $envVars['MY_SECRET'];
        $this->assertSame(['MY_SECRET' => ''], $envVars);

        $vault = new SodiumVault($this->secretsDir, LazyString::fromCallable(static fn (): string => ''), 'MY_SECRET');
        $envVars = $vault->loadEnvVars();
        $envVars['MY_SECRET'] = (string) $envVars['MY_SECRET'];
        $this->assertSame(['MY_SECRET' => ''], $envVars);
    }

    public function testRotateWithoutPlaintextDoesNotReplaceKeys()
    {
        $vault = new SodiumVault($this->secretsDir);
        $vault->generateKeys();
        $vault->seal('FOO', 'foo');

        $privateKey = file_get_contents($this->secretsDir.'/test.decrypt.private.php');

        $this->assertFalse($vault->rotate([]));
        $this->assertStringContainsString('could not be decrypted', (string) $vault->getLastMessage());
        $this->assertStringEqualsFile($this->secretsDir.'/test.decrypt.private.php', $privateKey);
        $this->assertSame('foo', $vault->reveal('FOO'));
        $this->assertFileDoesNotExist($this->secretsDir.'/test.decrypt.private.old.php');
    }

    public function testRevealFallsBackToTheOldKeyOfAnInterruptedRotation()
    {
        $newKey = $this->interruptRotation();
        $files = $this->readFiles();

        $this->assertSame(['BAR' => 'bar', 'FOO' => 'foo'], (new SodiumVault($this->secretsDir))->list(true));
        $this->assertSame(['BAR' => 'bar', 'FOO' => 'foo'], (new SodiumVault($this->secretsDir, $newKey))->list(true));
        $this->assertSame($files, $this->readFiles());
    }

    public function testRotateResumesAnInterruptedRotationWithItsNewKey()
    {
        $newKey = $this->interruptRotation();

        $this->assertTrue((new SodiumVault($this->secretsDir))->rotate(['BAR' => 'bar', 'FOO' => 'foo']));
        $this->assertSame($newKey, include $this->secretsDir.'/test.decrypt.private.php');
        $this->assertFileDoesNotExist($this->secretsDir.'/test.decrypt.private.old.php');
        $this->assertSame(['BAR' => 'bar', 'FOO' => 'foo'], (new SodiumVault($this->secretsDir, $newKey))->list(true));
    }

    public function testRotateGeneratesNewKeysWhenTheInterruptedRotationDidNotWriteThem()
    {
        $vault = new SodiumVault($this->secretsDir);
        $vault->generateKeys();
        $vault->seal('FOO', 'foo');

        $privateKey = file_get_contents($this->secretsDir.'/test.decrypt.private.php');
        copy($this->secretsDir.'/test.decrypt.private.php', $this->secretsDir.'/test.decrypt.private.old.php');

        $this->assertTrue((new SodiumVault($this->secretsDir))->rotate(['FOO' => 'foo']));
        $this->assertStringNotEqualsFile($this->secretsDir.'/test.decrypt.private.php', $privateKey);
        $this->assertFileDoesNotExist($this->secretsDir.'/test.decrypt.private.old.php');
        $this->assertSame('foo', (new SodiumVault($this->secretsDir))->reveal('FOO'));
    }

    public function testRotateIgnoresAnIncompleteOldKey()
    {
        $vault = new SodiumVault($this->secretsDir);
        $vault->generateKeys();
        $vault->seal('FOO', 'foo');

        $privateKey = file_get_contents($this->secretsDir.'/test.decrypt.private.php');
        touch($this->secretsDir.'/test.decrypt.private.old.php');

        $this->assertSame('foo', (new SodiumVault($this->secretsDir))->reveal('FOO'));
        $this->assertTrue((new SodiumVault($this->secretsDir))->rotate(['FOO' => 'foo']));
        $this->assertStringNotEqualsFile($this->secretsDir.'/test.decrypt.private.php', $privateKey);
        $this->assertFileDoesNotExist($this->secretsDir.'/test.decrypt.private.old.php');
        $this->assertSame('foo', (new SodiumVault($this->secretsDir))->reveal('FOO'));
    }

    public function testProvidedDecryptionKeyStaysInUseWhenARotationIsInterrupted()
    {
        (new SodiumVault($this->secretsDir))->generateKeys();
        $oldKey = include $this->secretsDir.'/test.decrypt.private.php';
        $this->interruptRotation();

        $locked = new SodiumVault($this->secretsDir, $oldKey);

        $this->assertSame('bar', $locked->reveal('BAR'));
        $this->assertNull($locked->reveal('FOO'));
        $this->assertStringContainsString('wrong decryption key', (string) $locked->getLastMessage());
    }

    public function testGenerateKeysLeavesNoPublicKeyWhenThePrivateKeyCannotBeWritten()
    {
        // A directory in place of the private key makes writing it fail
        mkdir($this->secretsDir.'/test.decrypt.private.php', 0o777, true);

        try {
            @(new SodiumVault($this->secretsDir))->generateKeys();
            $this->fail('Writing the private key should have failed.');
        } catch (\ErrorException) {
        }

        rmdir($this->secretsDir.'/test.decrypt.private.php');

        $vault = new SodiumVault($this->secretsDir);
        $this->assertTrue($vault->generateKeys());
        $vault->seal('FOO', 'foo');
        $this->assertSame('foo', (new SodiumVault($this->secretsDir))->reveal('FOO'));
    }

    public function testOverridingKeysKeepsAMatchingPairWhenThePrivateKeyCannotBeWritten()
    {
        $vault = new SodiumVault($this->secretsDir);
        $vault->generateKeys();
        $vault->seal('FOO', 'foo');

        // A directory in place of the private key makes writing it fail
        rename($this->secretsDir.'/test.decrypt.private.php', $this->secretsDir.'/private.php');
        mkdir($this->secretsDir.'/test.decrypt.private.php');

        try {
            @$vault->generateKeys(true);
            $this->fail('Writing the private key should have failed.');
        } catch (\ErrorException) {
        }

        rmdir($this->secretsDir.'/test.decrypt.private.php');
        rename($this->secretsDir.'/private.php', $this->secretsDir.'/test.decrypt.private.php');

        (new SodiumVault($this->secretsDir))->seal('BAR', 'bar');
        $this->assertSame(['BAR' => 'bar', 'FOO' => 'foo'], (new SodiumVault($this->secretsDir))->list(true));
    }

    public function testListIsReplacedInsteadOfRewritten()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('Windows cannot replace a file that is open.');
        }

        $vault = new SodiumVault($this->secretsDir);
        $vault->generateKeys();
        $vault->seal('FOO', 'foo');

        $list = file_get_contents($file = $this->secretsDir.'/test.list.php');
        $handle = fopen($file, 'r');
        $vault->seal('BAR', 'bar');
        $this->assertSame($list, stream_get_contents($handle));
        fclose($handle);

        $list = file_get_contents($file);
        $handle = fopen($file, 'r');
        $vault->remove('FOO');
        $this->assertSame($list, stream_get_contents($handle));
        fclose($handle);

        $this->assertSame(['BAR' => null], $vault->list());
    }

    public function testSodiumBoxKeysKeepWorking()
    {
        $this->writeSodiumBoxKeys();

        (new SodiumVault($this->secretsDir))->seal('FOO', 'foo');

        $this->assertSame(\SODIUM_CRYPTO_BOX_SEALBYTES + 3, \strlen(include $this->secretPath('FOO')));
        $this->assertSame('foo', (new SodiumVault($this->secretsDir))->reveal('FOO'));
    }

    #[RequiresFunction('sodium_crypto_kem_keypair')]
    public function testGenerateKeysCreatesXWingKeysWhenConfigured()
    {
        $vault = new SodiumVault($this->secretsDir, null, null, 'xwing');

        $this->assertTrue($vault->generateKeys());
        $this->assertSame(\SODIUM_CRYPTO_KEM_SECRETKEYBYTES, \strlen(include $this->secretsDir.'/test.decrypt.private.php'));
        $this->assertSame(\SODIUM_CRYPTO_KEM_PUBLICKEYBYTES, \strlen(include $this->secretsDir.'/test.encrypt.public.php'));

        $vault->seal('FOO', 'foo');
        $this->assertSame('foo', (new SodiumVault($this->secretsDir))->reveal('FOO'));
    }

    #[RequiresFunction('sodium_crypto_kem_keypair')]
    public function testRotateMovesSodiumBoxKeysToXWingWhenConfigured()
    {
        $this->writeSodiumBoxKeys();
        (new SodiumVault($this->secretsDir, null, null, 'xwing'))->seal('FOO', 'foo');

        $this->assertSame(\SODIUM_CRYPTO_BOX_SEALBYTES + 3, \strlen(include $this->secretPath('FOO')));

        $this->assertTrue((new SodiumVault($this->secretsDir, null, null, 'xwing'))->rotate(['FOO' => 'foo']));
        $this->assertSame(\SODIUM_CRYPTO_KEM_SECRETKEYBYTES, \strlen(include $this->secretsDir.'/test.decrypt.private.php'));
        $this->assertFileDoesNotExist($this->secretsDir.'/test.decrypt.private.old.php');
        $this->assertSame('foo', (new SodiumVault($this->secretsDir))->reveal('FOO'));
    }

    public function testInvalidAlgorithm()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported algorithm "rsa", use "x25519" or "xwing".');

        new SodiumVault($this->secretsDir, null, null, 'rsa');
    }

    #[RequiresFunction('sodium_crypto_kem_keypair')]
    public function testXWingKeys()
    {
        $key = $this->writeXWingKeys();

        (new SodiumVault($this->secretsDir))->seal('FOO', 'foo');

        $this->assertSame(\SODIUM_CRYPTO_KEM_CIPHERTEXTBYTES + \SODIUM_CRYPTO_AEAD_CHACHA20POLY1305_IETF_ABYTES + 3, \strlen(include $this->secretPath('FOO')));
        $this->assertSame('foo', (new SodiumVault($this->secretsDir))->reveal('FOO'));
        $this->assertSame('foo', (new SodiumVault($this->secretsDir, $key))->reveal('FOO'));

        unlink($this->secretsDir.'/test.encrypt.public.php');
        (new SodiumVault($this->secretsDir))->seal('BAR', 'bar');

        $this->assertSame(['BAR' => 'bar', 'FOO' => 'foo'], (new SodiumVault($this->secretsDir, $key))->list(true));
    }

    #[RequiresFunction('sodium_crypto_kem_keypair')]
    public function testXWingSecretsAreSealedWithHpke()
    {
        // The key and the encapsulation come from the X-Wing test vector of Go's crypto/hpke
        // "foo" is sealed with RFC 9180 HPKE in base mode, with HKDF-SHA256, ChaCha20-Poly1305 and an empty info
        $key = hex2bin('b3f98b03126a431ccecc62ae0f68e102c2d8e1cc7b21ba85d821d8e31761e0f8');
        $this->filesystem->mkdir($this->secretsDir);
        $this->writeEncodedFile($this->secretPath('FOO'), hex2bin('b440cb006466e8ee9d161b371b6fa1ec419d6a7589492378dc678fedbcf9e7debfb47f7e0b5368b0e77ef5b5866686b65231dbd1c1a42e0af9b0abb06c795a1af0734b450dbb60fe0486b1497d7b09d0c46617a40c5f8c8ab51c2e8e1f48023f73b7c4716bba2e905d5fb42c3dedff166553ecf033305a57bf436317e6513deea2f65537065bb5d82dc4b8a965c3e939b910dc6b027e01673a6e1399b93976292ef9fd81120ef2f6c47d94a1c77d9fe16ba7107a8a6a4ce9ce0d302847d602167de077e17dbb7e0154202f76c381c4b6d8bca51680dab4dbf373da8f09aa23d2174fb36681ce42108f7baadcb35626baf30a416bd79b3e249585079c277b79b7b31108ef061f25b5d4e548f6f5cc3d4c24fa0f1716843bb63ad00a78f37d2e2b81517810abe9853829bed7b3ba309ad697d8a5f66af4dd237c25725e9c6263744bf8641d475d4792ab0535d2b4fdfcf0c5d95118f5779521023016d49751794a1ce66f2a652436843978937562a4a5e8628d2b720890d7f3b21c151399ba7db03cd15516c6a94b84f6d01a37ba92cc7ac6c480dc9f67c3a066378180bcd2922d3f5c65d69fd0b96aadc055d6b05ebb1105acc609f200e0c945a10e4e11371e23369de2069ccd7175a652c3cd09eb7f17c9b65b4aa79b26468f9b21f8c0aa8f7471d5cfbf3697d3eedea9351597ce981e7cf745c2950070c1f82f132b48584d03ba1262cb856ff6b5ae25992df8612d24f068b4325d3360673ed3ef6e2a57de297d5482c5cc355bc07f1d975fc6d60cd7109bf5a77a0ff7b2c5d9f4a276d30cb49da48b8b90b644b15a5b68fcc67c25f09a8e567cbe4fa2e2ba11c02993e9e9b4116a7c60da64a71932800aec2fb4d2eceef57c6fc2308f3adcd9b46a28748516284bdb4b3a36851512c5e0e6ed37ef5f00b07dc3c42667cf95cad764e47f48a994d17c103f8225755c76008013897c03c31043df0eb39a603e09caeaa41ae24488fe96e4d83b4ae5481045f4a7cfd7c80b31ce9eeb8fdecd34be1245f368ab5a3215cbcdfbe0529e1fbc4ba0041cfaba09836c25dd6219e75fbc6f143e74d686ecd9e1a416881bc21a9129fb865e82332985798f701f7952c4e69e7b4e6bd03bffdc0c65e2a2fde89f73b8659fd2cc7dfb070d3e95581d1bc587a2d9c4bf142fdc1f20856d3cfb64d35744ee279b829184723221e9fb19f012ab99c4bb1a904a116727b667c5a11a0e11f3e31682b0c114345ecc3ee153bccd884654bd5a8a023aa3db878148736f6a090f92785423a9ba2b037b3b90ee91657ba48a125360dae75a6fddfea406ca823a5e4fbb54aa8909fbd85d95d2ed256ed5d6a9194fad0d81a44d3172abf6b90cecd1ed2080762d670db4d3437ef8e9e7d39db4b4215c33f8d19240ed4bf2de8b1076b345707043a735bf9e96e16c8b670cf2df0ce8db638c7d84a13ee7b35266c7f0e60d2cb2e5734e9d646a871d0dfd8b4ee5f825bf799a1251ed21e54510e9c605bc83a0bd9673aee80e8d064a95c3c3151ffd27608173637fb9de30b3c02d96eecac05dbf7c2fbc98b4a1f6972ce928322a22e2b75c2004874e89871494cd1d385c4a3bffddabbe1f'));

        $this->assertSame('foo', (new SodiumVault($this->secretsDir, $key))->reveal('FOO'));
    }

    #[RequiresFunction('sodium_crypto_kem_keypair')]
    public function testRevealFailsWithTheWrongXWingKeyOrACorruptedSecret()
    {
        $this->writeXWingKeys();
        $vault = new SodiumVault($this->secretsDir);
        $vault->seal('FOO', 'foo');

        $wrong = new SodiumVault($this->secretsDir, sodium_crypto_kem_secretkey(sodium_crypto_kem_keypair()));
        $this->assertNull($wrong->reveal('FOO'));
        $this->assertStringContainsString('wrong decryption key', (string) $wrong->getLastMessage());

        $this->writeEncodedFile($this->secretPath('FOO'), 'corrupted');
        $this->assertNull($vault->reveal('FOO'));
        $this->assertStringContainsString('wrong decryption key', (string) $vault->getLastMessage());

        $this->writeEncodedFile($this->secretPath('FOO'), str_repeat("\0", \SODIUM_CRYPTO_KEM_CIPHERTEXTBYTES + \SODIUM_CRYPTO_AEAD_CHACHA20POLY1305_IETF_ABYTES));
        $this->assertNull($vault->reveal('FOO'));
        $this->assertStringContainsString('wrong decryption key', (string) $vault->getLastMessage());
    }

    #[RequiresFunction('sodium_crypto_kem_keypair')]
    public function testInterruptedMoveFromSodiumBoxKeysToXWingCanBeResumed()
    {
        $this->writeSodiumBoxKeys();
        $vault = new SodiumVault($this->secretsDir);
        $vault->seal('FOO', 'foo');
        $vault->seal('BAR', 'bar');

        copy($this->secretsDir.'/test.decrypt.private.php', $this->secretsDir.'/test.decrypt.private.old.php');
        $newKey = $this->writeXWingKeys();
        (new SodiumVault($this->secretsDir))->seal('FOO', 'foo');

        $this->assertSame(['BAR' => 'bar', 'FOO' => 'foo'], (new SodiumVault($this->secretsDir))->list(true));

        $this->assertTrue((new SodiumVault($this->secretsDir))->rotate(['BAR' => 'bar', 'FOO' => 'foo']));
        $this->assertSame($newKey, include $this->secretsDir.'/test.decrypt.private.php');
        $this->assertFileDoesNotExist($this->secretsDir.'/test.decrypt.private.old.php');
        $this->assertSame(['BAR' => 'bar', 'FOO' => 'foo'], (new SodiumVault($this->secretsDir, $newKey))->list(true));
    }

    private function writeSodiumBoxKeys(): void
    {
        $keyPair = sodium_crypto_box_keypair();

        $this->filesystem->mkdir($this->secretsDir);
        $this->writeEncodedFile($this->secretsDir.'/test.decrypt.private.php', $keyPair);
        $this->writeEncodedFile($this->secretsDir.'/test.encrypt.public.php', sodium_crypto_box_publickey($keyPair));
    }

    private function writeXWingKeys(): string
    {
        $keyPair = sodium_crypto_kem_keypair();
        $key = sodium_crypto_kem_secretkey($keyPair);

        $this->filesystem->mkdir($this->secretsDir);
        $this->writeEncodedFile($this->secretsDir.'/test.decrypt.private.php', $key);
        $this->writeEncodedFile($this->secretsDir.'/test.encrypt.public.php', sodium_crypto_kem_publickey($keyPair));

        return $key;
    }

    private function interruptRotation(): string
    {
        if (!is_file($this->secretsDir.'/test.decrypt.private.php')) {
            (new SodiumVault($this->secretsDir))->generateKeys();
        }

        $vault = new SodiumVault($this->secretsDir);
        $vault->seal('FOO', 'foo');
        $vault->seal('BAR', 'bar');

        $newKey = sodium_crypto_box_keypair();
        $newPublicKey = sodium_crypto_box_publickey($newKey);
        copy($this->secretsDir.'/test.decrypt.private.php', $this->secretsDir.'/test.decrypt.private.old.php');
        $this->writeEncodedFile($this->secretsDir.'/test.decrypt.private.php', $newKey);
        $this->writeEncodedFile($this->secretsDir.'/test.encrypt.public.php', $newPublicKey);
        $this->writeEncodedFile($this->secretPath('FOO'), sodium_crypto_box_seal('foo', $newPublicKey));

        return $newKey;
    }

    private function readFiles(): array
    {
        $files = [];
        foreach (glob($this->secretsDir.'/*') as $file) {
            $files[basename($file)] = file_get_contents($file);
        }

        return $files;
    }

    private function secretPath(string $name): string
    {
        return $this->secretsDir.'/test.'.$name.'.'.substr(md5($name), 0, 6).'.php';
    }

    private function writeEncodedFile(string $path, string $raw): void
    {
        file_put_contents($path, "<?php\n\nreturn \"".str_replace('%', '\x', rawurlencode($raw))."\";\n");
    }
}
