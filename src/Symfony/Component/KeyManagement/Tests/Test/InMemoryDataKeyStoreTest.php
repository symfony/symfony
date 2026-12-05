<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\KeyManagement\Tests\Test;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\KeyManagement\DataKey;
use Symfony\Component\KeyManagement\DataKeyHandle;
use Symfony\Component\KeyManagement\Exception\DataKeyNotFoundException;
use Symfony\Component\KeyManagement\Exception\DecryptionFailedException;
use Symfony\Component\KeyManagement\Exception\LogicException;
use Symfony\Component\KeyManagement\Exception\RuntimeException;
use Symfony\Component\KeyManagement\KeyLoader\InMemoryKeyLoader;
use Symfony\Component\KeyManagement\Local\OpenSslKms;
use Symfony\Component\KeyManagement\StoredDataKey;
use Symfony\Component\KeyManagement\Test\InMemoryDataKeyStore;
use Symfony\Component\KeyManagement\Test\InMemoryKms;
use Symfony\Component\KeyManagement\Tests\Fixtures\DerivedKeyKms;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

class InMemoryDataKeyStoreTest extends TestCase
{
    public function testTheFirstCallCreatesTheKeyOfTheScope()
    {
        $store = new InMemoryDataKeyStore();

        $this->assertInstanceOf(DataKeyHandle::class, $store->current('user.email'));
        $this->assertCount(1, iterator_to_array($store->all()));
    }

    public function testTheSameScopeKeepsTheSameKey()
    {
        $store = new InMemoryDataKeyStore();

        $this->assertSame($store->current('user.email')->reference, $store->current('user.email')->reference);
        $this->assertCount(1, iterator_to_array($store->all()), 'a scope must not accumulate keys.');
    }

    public function testTwoScopesGetTwoKeys()
    {
        $store = new InMemoryDataKeyStore();

        $this->assertNotSame($store->current('user.email')->reference, $store->current('user.phone')->reference);
        $this->assertCount(2, iterator_to_array($store->all()));
    }

    public function testTheReferenceIsATimeOrderedUuidOf16Bytes()
    {
        $reference = (new InMemoryDataKeyStore())->current('user.email')->reference;

        $this->assertSame(16, \strlen($reference), 'the reference travels inside envelopes, so it stays compact.');
        $this->assertInstanceOf(UuidV7::class, Uuid::fromBinary($reference), 'a v7 carries its creation instant, which is why the store needs no timestamp column.');
    }

    public function testGetResolvesTheKeyThatWasStored()
    {
        $store = new InMemoryDataKeyStore();
        $handle = $store->current('user.email');
        $plaintext = self::plaintextOf($handle);
        $store->forget();

        $this->assertSame($plaintext, self::plaintextOf($store->get($handle->reference)));
    }

    public function testGetOnAnUnknownReferenceThrows()
    {
        $store = new InMemoryDataKeyStore();

        $this->expectException(DataKeyNotFoundException::class);
        $this->expectExceptionMessage('Data key "6e6f7065" was not found in the store.');
        $store->get('nope');
    }

    public function testRotationRetiresTheCurrentKeyWithoutLosingIt()
    {
        $store = new InMemoryDataKeyStore();
        $retired = $store->current('user.email');
        $retiredPlaintext = self::plaintextOf($retired);

        $fresh = $store->rotate('user.email');

        $this->assertNotSame($retired->reference, $fresh->reference);
        $this->assertSame($fresh->reference, $store->current('user.email')->reference, 'the fresh key becomes current.');
        $this->assertSame($retiredPlaintext, self::plaintextOf($store->get($retired->reference)), 'payloads written before the rotation must still resolve.');
    }

    public function testAZeroMaxAgeRotatesOnEveryCall()
    {
        $store = new InMemoryDataKeyStore(maxAgeSeconds: 0);

        $this->assertNotSame($store->current('user.email')->reference, $store->current('user.email')->reference);
    }

    public function testAnUnreachedMaxAgeDoesNotRotate()
    {
        $store = new InMemoryDataKeyStore(maxAgeSeconds: 3600);

        $this->assertSame($store->current('user.email')->reference, $store->current('user.email')->reference);
    }

    public function testTheClockDatesTheReferenceAndTellsWhenItRetires()
    {
        $clock = new MockClock('2020-01-01 00:00:00');
        $store = new InMemoryDataKeyStore([], 'default', 'app', 32, 3600, $clock);
        $first = $store->current('user.email')->reference;

        $this->assertSame($clock->now()->getTimestamp(), Uuid::fromBinary($first)->getDateTime()->getTimestamp());

        $clock->sleep(3599);
        $this->assertSame($first, $store->current('user.email')->reference);

        $clock->sleep(1);
        $this->assertNotSame($first, $store->current('user.email')->reference);
    }

    public function testAllListsInCreationOrder()
    {
        $store = new InMemoryDataKeyStore();
        $first = $store->current('a')->reference;
        $second = $store->current('b')->reference;

        $this->assertSame([$first, $second], array_map(static fn (StoredDataKey $row): string => $row->reference, iterator_to_array($store->all())));
    }

    public function testAllFiltersByClient()
    {
        $store = new InMemoryDataKeyStore(client: 'aws');
        $store->current('user.email');

        $this->assertCount(1, iterator_to_array($store->all('aws')));
        $this->assertCount(0, iterator_to_array($store->all('azure')));
    }

    public function testRewrapKeepsTheReferenceAndTheScope()
    {
        $store = new InMemoryDataKeyStore(['default' => new InMemoryKms(), 'azure' => new InMemoryKms()]);
        $handle = $store->current('user.email');
        $reference = $handle->reference;
        $row = self::rowOf($store);

        $store->rewrap($row, new DataKey(self::plaintextOf($handle), $row->wrapped), 'azure');

        $rewrapped = self::rowOf($store);
        $this->assertSame($reference, $rewrapped->reference);
        $this->assertSame('user.email', $rewrapped->scope);
        $this->assertSame('azure', $rewrapped->client);
    }

    public function testRewrapOnAnUnknownReferenceThrows()
    {
        $store = new InMemoryDataKeyStore();
        $plaintext = self::plaintextOf($store->current('user.email'));
        $row = self::rowOf($store);

        $this->expectException(DataKeyNotFoundException::class);
        $store->rewrap(new StoredDataKey('nope', $row->scope, $row->wrapped, $row->client, $row->binding), new DataKey($plaintext, $row->wrapped), 'default');
    }

    public function testRewrappingAKeyThatDoesNotMatchItsRowIsRefused()
    {
        $kms = new InMemoryKms();
        $store = new InMemoryDataKeyStore(['default' => $kms]);
        $store->current('user.email');
        $row = self::rowOf($store);
        $planted = str_repeat('A', 32);

        try {
            $store->rewrap($row, new DataKey($planted, $kms->encrypt('app', $planted)), 'default');
            $this->fail('A key that does not match the binding of its row must be refused.');
        } catch (DecryptionFailedException) {
        }

        $this->assertEquals($row, self::rowOf($store));
    }

    public function testAKeyIsBoundUnderTheFirstSecret()
    {
        $store = new InMemoryDataKeyStore([], 'default', 'app', 32, null, null, false, ['new', 'old']);
        $plaintext = self::plaintextOf($store->current('user.email'));
        $row = self::rowOf($store);

        $this->assertSame(StoredDataKey::bindingFor($row->reference, 'user.email', $plaintext, 'new'), $row->binding);
    }

    public function testAKeyBoundBy820IsOnlyBoundAgainWhenTheRewrapAcceptsIt()
    {
        $store = new InMemoryDataKeyStore([], 'default', 'app', 32, null, null, false, 'secret');
        $plaintext = self::plaintextOf($store->current('user.email'));
        $row = self::rowOf($store);
        $row = new StoredDataKey($row->reference, $row->scope, $row->wrapped, $row->client, StoredDataKey::v1BindingFor($row->reference, $row->scope, $plaintext, 'secret'));
        (new \ReflectionProperty($store, 'rows'))->setValue($store, [$row->reference => $row]);
        $store->forget();

        try {
            $store->get($row->reference);
            $this->fail('A key bound by 8.2.0 must not be read.');
        } catch (DecryptionFailedException) {
        }

        try {
            $store->rewrap($row, new DataKey($plaintext, $row->wrapped), 'default');
            $this->fail('A key bound by 8.2.0 must not be rewrapped unless the rewrap accepts it.');
        } catch (DecryptionFailedException) {
        }

        $store->rewrap($row, new DataKey($plaintext, $row->wrapped), 'default', true);

        $this->assertSame(StoredDataKey::bindingFor($row->reference, 'user.email', $plaintext, 'secret'), self::rowOf($store)->binding);
        $this->assertSame($plaintext, self::plaintextOf($store->get($row->reference)));
    }

    public function testAMissingClientIsReportedLoudly()
    {
        $store = new InMemoryDataKeyStore(['aws' => new OpenSslKms(new InMemoryKeyLoader(['app' => str_repeat('k', 32)]))], 'typo');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('No KMS client named "typo" was given to the store; available: "aws".');
        $store->current('user.email');
    }

    #[RequiresPhpExtension('openssl')]
    public function testARewrappedRowUnwrapsThroughItsNewClient()
    {
        $azure = new OpenSslKms(new InMemoryKeyLoader(['app' => random_bytes(32)]));
        $store = self::migratingStore($azure);
        $plaintext = self::plaintextOf($store->current('user.email'));
        $row = self::rowOf($store);

        $store->rewrap($row, new DataKey($plaintext, $azure->encrypt('app', $plaintext)), 'azure');
        $store->forget();

        $this->assertSame($plaintext, self::plaintextOf($store->get($row->reference)));
    }

    #[RequiresPhpExtension('openssl')]
    public function testARowClaimingTheWrongClientFailsToUnwrap()
    {
        $store = self::migratingStore(new OpenSslKms(new InMemoryKeyLoader(['app' => random_bytes(32)])));
        $plaintext = self::plaintextOf($store->current('user.email'));
        $row = self::rowOf($store);

        $store->rewrap($row, new DataKey($plaintext, $row->wrapped), 'azure');
        $store->forget();

        $this->expectException(DecryptionFailedException::class);
        $store->get($row->reference);
    }

    #[RequiresPhpExtension('openssl')]
    public function testARowWhoseKeyMaterialWasSwappedIsRefused()
    {
        $azure = new OpenSslKms(new InMemoryKeyLoader(['app' => random_bytes(32)]));
        $store = self::migratingStore($azure);
        $plaintext = self::plaintextOf($store->current('user.email'));
        $row = self::rowOf($store);

        $store->rewrap($row, new DataKey($plaintext, $azure->encrypt('app', random_bytes(32))), 'azure');
        $store->forget();

        $this->expectException(DecryptionFailedException::class);
        $store->get($row->reference);
    }

    public function testAKeyThatDerivesCannotBackAStoreBindingNoContext()
    {
        $store = new InMemoryDataKeyStore(['vault' => new DerivedKeyKms()], 'vault');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("missing 'context' for key derivation");
        $store->current('user.email');
    }

    public function testAKeyThatDerivesBacksAStoreBindingItsWrappingContext()
    {
        $store = new InMemoryDataKeyStore(['vault' => new DerivedKeyKms()], 'vault', 'app', 32, null, null, true);
        $handle = $store->current('user.email');
        $plaintext = self::plaintextOf($handle);
        $store->forget();

        $this->assertSame($plaintext, self::plaintextOf($store->get($handle->reference)));
    }

    public function testTheContextAStoreWrapsWithIsWhatItStates()
    {
        $bound = new InMemoryDataKeyStore([], 'default', 'app', 32, null, null, true);
        $reference = $bound->current('user.email')->reference;
        $row = self::rowOf($bound);

        $this->assertSame(StoredDataKey::wrappingContextFor($reference, 'user.email'), $bound->wrappingContextOf($row));
        $this->assertSame('', (new InMemoryDataKeyStore())->wrappingContextOf($row));
    }

    private static function migratingStore(OpenSslKms $azure): InMemoryDataKeyStore
    {
        return new InMemoryDataKeyStore([
            'aws' => new OpenSslKms(new InMemoryKeyLoader(['app' => random_bytes(32)])),
            'azure' => $azure,
        ], 'aws');
    }

    private static function rowOf(InMemoryDataKeyStore $store): StoredDataKey
    {
        return iterator_to_array($store->all())[0];
    }

    private static function plaintextOf(DataKeyHandle $handle): string
    {
        return $handle->use(static fn (string $key): string => $key);
    }
}
