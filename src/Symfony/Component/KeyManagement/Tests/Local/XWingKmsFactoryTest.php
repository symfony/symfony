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
use Symfony\Component\KeyManagement\Base64UrlSafe;
use Symfony\Component\KeyManagement\Dsn;
use Symfony\Component\KeyManagement\Exception\InvalidArgumentException;
use Symfony\Component\KeyManagement\Exception\LogicException;
use Symfony\Component\KeyManagement\Exception\UnsupportedSchemeException;
use Symfony\Component\KeyManagement\Local\XWingKms;
use Symfony\Component\KeyManagement\Local\XWingKmsFactory;

class XWingKmsFactoryTest extends TestCase
{
    public static function provideSupportedSchemes(): iterable
    {
        yield 'memory' => ['sodium-xwing://?keys[a]=AAAA'];
        yield 'filesystem' => ['sodium-xwing+dir:///tmp'];
    }

    #[DataProvider('provideSupportedSchemes')]
    public function testSupportsBuiltInSchemes(string $dsn)
    {
        $this->assertTrue((new XWingKmsFactory())->supports(Dsn::fromString($dsn)));
    }

    public function testRejectsForeignSchemes()
    {
        $this->assertFalse((new XWingKmsFactory())->supports(Dsn::fromString('sodium-sealed-box://?keys[a]=AAAA')));
    }

    public function testFlysystemSchemeIsNotHandledByThisFactory()
    {
        $this->assertFalse((new XWingKmsFactory())->supports(Dsn::fromString('sodium-xwing+fly://service/path')));
    }

    public function testCreateOnUnsupportedSchemeThrows()
    {
        $this->expectException(UnsupportedSchemeException::class);
        (new XWingKmsFactory())->create(Dsn::fromString('sodium://?keys[a]=AAAA'));
    }

    #[RequiresFunction('sodium_crypto_kem_enc')]
    public function testInMemoryDsnRoundTripsWithSecretKey()
    {
        $kms = (new XWingKmsFactory())->create(Dsn::fromString('sodium-xwing://?keys[app]='.Base64UrlSafe::encode(sodium_crypto_kem_secretkey(sodium_crypto_kem_keypair()))));

        $this->assertInstanceOf(XWingKms::class, $kms);
        $this->assertSame('hello', $kms->decrypt($kms->encrypt('app', 'hello')));
    }

    #[RequiresFunction('sodium_crypto_kem_enc')]
    public function testInMemoryDsnSupportsPublicKeyOnlyEntries()
    {
        $keypair = sodium_crypto_kem_keypair();

        $writer = (new XWingKmsFactory())->create(Dsn::fromString('sodium-xwing://?keys[app]='.Base64UrlSafe::encode(sodium_crypto_kem_publickey($keypair))));
        $reader = (new XWingKmsFactory())->create(Dsn::fromString('sodium-xwing://?keys[app]='.Base64UrlSafe::encode(sodium_crypto_kem_secretkey($keypair))));

        $this->assertSame('hello', $reader->decrypt($writer->encrypt('app', 'hello')));
    }

    public function testInMemoryDsnRejectsAKeyWhosePlusBecameASpace()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Key "app" in the DSN contains whitespace: inline keys must be base64url-encoded or percent-encoded ("+" as "%2B").');
        (new XWingKmsFactory())->create(Dsn::fromString('sodium-xwing://?keys[app]='.base64_encode(str_repeat("\xfb\xef\xbe", 11))));
    }

    public function testInMemoryDsnRequiresAtLeastOneKey()
    {
        $this->expectException(InvalidArgumentException::class);
        (new XWingKmsFactory())->create(Dsn::fromString('sodium-xwing://'));
    }

    public function testCreateWithoutKemSupportThrowsALogicException()
    {
        if (\function_exists('sodium_crypto_kem_enc')) {
            $this->markTestSkipped('This test needs a PHP without the sodium KEM functions.');
        }

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The XWingKms backend requires PHP 8.6 with libsodium 1.0.22 or later. Alternatively, try running "composer require paragonie/sodium_compat" if you cannot upgrade.');
        (new XWingKmsFactory())->create(Dsn::fromString('sodium-xwing://?keys[app]=AAAA'));
    }

    public function testFilesystemDsnRequiresPath()
    {
        $this->expectException(InvalidArgumentException::class);
        (new XWingKmsFactory())->create(Dsn::fromString('sodium-xwing+dir://'));
    }
}
