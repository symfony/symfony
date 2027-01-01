<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Tests\Session\Storage\Handler;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\AbstractSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\ClearableSessionHandlerInterface;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\SigningSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\StrictSessionHandler;
use Symfony\Component\HttpFoundation\Tests\Fixtures\BareSessionHandler;

class SigningSessionHandlerTest extends TestCase
{
    private const KEY = '0123456789abcdef0123456789abcdef';
    private const OLD_KEY = 'fedcba9876543210fedcba9876543210';

    public function testWriteAppendsTheHmacOfTheSessionIdAndData()
    {
        $store = new ArraySessionHandler();
        $handler = new SigningSessionHandler($store, self::KEY);

        $this->assertTrue($handler->write('id', 'data'));
        $this->assertSame('data'.hash_hmac('sha256', "\0\0\0\2iddata", self::KEY, true), $store->data['id']);
    }

    public function testReadReturnsTheDataWrittenForTheSameSessionId()
    {
        $handler = new SigningSessionHandler(new ArraySessionHandler(), self::KEY);
        $handler->write('id', 'foo|s:3:"bar";');

        $this->assertSame('foo|s:3:"bar";', $handler->read('id'));
    }

    public function testReadRejectsDataSignedForAnotherSessionId()
    {
        $store = new ArraySessionHandler();
        $handler = new SigningSessionHandler($store, self::KEY);
        $handler->write('victim', 'foo|s:3:"bar";');
        $store->data['attacker'] = $store->data['victim'];

        $this->assertSame('', $handler->read('attacker'));
    }

    public function testSessionIdAndDataCannotBeShifted()
    {
        $store = new ArraySessionHandler();
        $handler = new SigningSessionHandler($store, self::KEY);
        $handler->write('ab', 'cdata');
        $store->data['abc'] = substr($store->data['ab'], 1);

        $this->assertSame('', $handler->read('abc'));
    }

    #[DataProvider('provideForgedData')]
    public function testReadRejectsForgedData(\Closure $forge)
    {
        $store = new ArraySessionHandler();
        $handler = new SigningSessionHandler($store, self::KEY);
        $handler->write('id', 'foo|s:3:"bar";');
        $store->data['id'] = $forge($store->data['id']);

        $this->assertSame('', $handler->read('id'));
    }

    public static function provideForgedData(): iterable
    {
        yield 'tampered data' => [static fn (string $v) => 'g'.substr($v, 1)];
        yield 'tampered hmac' => [static fn (string $v) => substr($v, 0, -1).(substr($v, -1) ^ "\1")];
        yield 'truncated' => [static fn (string $v) => substr($v, 0, -1)];
        yield 'hmac only' => [static fn (string $v) => substr($v, -32)];
        yield 'unsigned' => [static fn () => 'foo|s:3:"bar";'];
        yield 'unsigned long' => [static fn () => 'foo|s:40:"'.str_repeat('x', 40).'";'];
        yield 'signed with another key' => [static fn () => 'foo|s:3:"bar";'.hash_hmac('sha256', "\0\0\0\2idfoo|s:3:\"bar\";", self::OLD_KEY, true)];
    }

    public function testReadReturnsEmptyStringWhenThereIsNoSession()
    {
        $this->assertSame('', (new SigningSessionHandler(new ArraySessionHandler(), self::KEY))->read('id'));
    }

    public function testReadForwardsFailures()
    {
        $inner = $this->createMock(AbstractSessionHandler::class);
        $inner->expects($this->once())->method('read')->with('id')->willReturn(false);

        $this->assertFalse((new SigningSessionHandler($inner, self::KEY))->read('id'));
    }

    public function testKeysCanBeRotated()
    {
        $store = new ArraySessionHandler();
        (new SigningSessionHandler($store, self::OLD_KEY))->write('id', 'old');

        $handler = new SigningSessionHandler($store, [self::KEY, self::OLD_KEY]);
        $this->assertSame('old', $handler->read('id'));

        $handler->write('id', 'new');
        $this->assertSame('new', (new SigningSessionHandler($store, self::KEY))->read('id'));
        $this->assertSame('', (new SigningSessionHandler($store, self::OLD_KEY))->read('id'));
    }

    public function testNullKeyAcceptsUnsignedData()
    {
        $store = new ArraySessionHandler();
        $store->write('id', 'unsigned');

        $handler = new SigningSessionHandler($store, [self::KEY, null]);
        $this->assertTrue($handler->validateId('id'));
        $this->assertSame('unsigned', $handler->read('id'));

        $handler->write('id', 'signed');
        $this->assertSame('signed', (new SigningSessionHandler($store, self::KEY))->read('id'));
        $this->assertSame('signed', $handler->read('id'));
    }

    public function testFirstNullKeyDoesNotSign()
    {
        $store = new ArraySessionHandler();
        (new SigningSessionHandler($store, self::KEY))->write('signed', 'signed');

        $handler = new SigningSessionHandler($store, static fn () => [null, self::KEY]);
        $this->assertSame('signed', $handler->read('signed'));

        $handler->write('id', 'unsigned');
        $this->assertSame('unsigned', $store->data['id']);
        $this->assertSame('unsigned', $handler->read('id'));
    }

    public function testEmptyDataIsNotSigned()
    {
        $inner = $this->createMock(AbstractSessionHandler::class);
        $inner->expects($this->once())->method('write')->with('id', '')->willReturn(true);
        $inner->expects($this->once())->method('updateTimestamp')->with('id', '')->willReturn(true);

        $handler = new SigningSessionHandler($inner, self::KEY);

        $this->assertTrue($handler->write('id', ''));
        $this->assertTrue($handler->updateTimestamp('id', ''));
    }

    #[RequiresPhpExtension('igbinary')]
    public function testIgbinaryEmptyDataIsNotSigned()
    {
        $inner = $this->createMock(AbstractSessionHandler::class);
        $inner->expects($this->once())->method('write')->with('id', igbinary_serialize([]))->willReturn(true);
        $inner->expects($this->once())->method('updateTimestamp')->with('id', igbinary_serialize([]))->willReturn(true);

        $handler = new SigningSessionHandler($inner, self::KEY);

        $this->assertTrue($handler->write('id', igbinary_serialize([])));
        $this->assertTrue($handler->updateTimestamp('id', igbinary_serialize([])));
    }

    public function testEmptyDataDestroysTheSessionOfAStrictHandler()
    {
        $store = new ArraySessionHandler();
        $handler = new SigningSessionHandler(new StrictSessionHandler($store), self::KEY);
        $handler->write('id', 'data');
        $this->assertArrayHasKey('id', $store->data);

        $handler->write('id', '');
        $this->assertArrayNotHasKey('id', $store->data);
    }

    public function testUpdateTimestampSignsTheData()
    {
        $inner = $this->createMock(AbstractSessionHandler::class);
        $inner->expects($this->once())->method('updateTimestamp')
            ->with('id', 'data'.hash_hmac('sha256', "\0\0\0\2iddata", self::KEY, true))
            ->willReturn(true);

        $this->assertTrue((new SigningSessionHandler($inner, self::KEY))->updateTimestamp('id', 'data'));
    }

    #[DataProvider('provideDataToSignAgain')]
    public function testUpdateTimestampWritesDataThatTheFirstKeyDidNotSign(string $stored, array $signingKeys)
    {
        $inner = $this->createMock(AbstractSessionHandler::class);
        $inner->expects($this->once())->method('read')->with('id')->willReturn($stored);
        $inner->expects($this->never())->method('updateTimestamp');
        $inner->expects($this->once())->method('write')
            ->with('id', 'data'.hash_hmac('sha256', "\0\0\0\2iddata", self::KEY, true))
            ->willReturn(true);

        $handler = new SigningSessionHandler($inner, $signingKeys);

        $this->assertSame('data', $handler->read('id'));
        $this->assertTrue($handler->updateTimestamp('id', 'data'));
    }

    public static function provideDataToSignAgain(): iterable
    {
        yield 'signed with an old key' => ['data'.hash_hmac('sha256', "\0\0\0\2iddata", self::OLD_KEY, true), [self::KEY, self::OLD_KEY]];
        yield 'unsigned' => ['data', [self::KEY, null]];
    }

    #[DataProvider('provideDataToKeep')]
    public function testUpdateTimestampDoesNotWriteDataThatDoesNotNeedANewSignature(string $stored, array $signingKeys)
    {
        $inner = $this->createMock(AbstractSessionHandler::class);
        $inner->expects($this->once())->method('read')->with('id')->willReturn($stored);
        $inner->expects($this->never())->method('write');
        $inner->expects($this->once())->method('updateTimestamp')->with('id')->willReturn(true);

        $handler = new SigningSessionHandler($inner, $signingKeys);

        $this->assertSame('data', $handler->read('id'));
        $this->assertTrue($handler->updateTimestamp('id', 'data'));
    }

    public static function provideDataToKeep(): iterable
    {
        $signed = 'data'.hash_hmac('sha256', "\0\0\0\2iddata", self::KEY, true);

        yield 'signed with the first key' => [$signed, [self::KEY, self::OLD_KEY]];
        yield 'unsigned while null is first' => ['data', [null, self::KEY]];
        yield 'signed while null is first' => [$signed, [null, self::KEY]];
    }

    public function testUpdateTimestampWritesSignedDataWhenTheInnerHandlerCannotUpdateTimestamps()
    {
        $store = new ArraySessionHandler();
        $handler = new SigningSessionHandler($store, self::KEY);

        $this->assertTrue($handler->updateTimestamp('id', 'data'));
        $this->assertSame('data'.hash_hmac('sha256', "\0\0\0\2iddata", self::KEY, true), $store->data['id']);
    }

    public function testValidateIdRejectsDataNotSignedForTheSessionId()
    {
        $store = new ArraySessionHandler();
        $handler = new SigningSessionHandler(new StrictSessionHandler($store), self::KEY);
        $handler->write('victim', 'data');
        $store->data['attacker'] = $store->data['victim'];
        $store->data['unsigned'] = 'data';

        $this->assertTrue($handler->validateId('victim'));
        $this->assertFalse($handler->validateId('attacker'));
        $this->assertFalse($handler->validateId('unsigned'));
        $this->assertFalse($handler->validateId('missing'));
    }

    public function testReadAfterValidateIdReusesTheVerifiedData()
    {
        $store = new ArraySessionHandler();
        $handler = new SigningSessionHandler(new StrictSessionHandler($store), self::KEY);
        $handler->write('id', 'data');
        $store->reads = 0;

        $this->assertTrue($handler->validateId('id'));
        $this->assertSame('data', $handler->read('id'));
        $this->assertSame(1, $store->reads);
    }

    public function testReadOfANewIdAfterARejectedOneReadsTheNewId()
    {
        $store = new ArraySessionHandler();
        $handler = new SigningSessionHandler(new StrictSessionHandler($store), self::KEY);
        $handler->write('new', 'data');
        $store->data['forged'] = 'data';

        $this->assertFalse($handler->validateId('forged'));
        $this->assertSame('data', $handler->read('new'));
    }

    public function testValidateIdDefersReadFailuresToRead()
    {
        $inner = $this->createMock(AbstractSessionHandler::class);
        $inner->expects($this->once())->method('validateId')->with('id')->willReturn(true);
        $inner->expects($this->once())->method('read')->with('id')->willThrowException(new \RuntimeException('Storage unavailable.'));

        $handler = new SigningSessionHandler($inner, self::KEY);

        $this->assertTrue($handler->validateId('id'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Storage unavailable.');

        $handler->read('id');
    }

    public function testValidateIdReadsHandlersThatDoNotValidateIds()
    {
        $store = $this->createMock(BareSessionHandler::class);
        $store->expects($this->never())->method('validateId');
        $store->expects($this->exactly(2))->method('read')->willReturnMap([
            ['id', 'data'.hash_hmac('sha256', "\0\0\0\2iddata", self::KEY, true)],
            ['missing', ''],
        ]);

        $handler = new SigningSessionHandler($store, self::KEY);

        $this->assertTrue($handler->validateId('id'));
        $this->assertFalse($handler->validateId('missing'));
    }

    public function testSigningKeyClosureIsCalledOnceOnFirstUse()
    {
        $calls = 0;
        $handler = new SigningSessionHandler(new ArraySessionHandler(), static function () use (&$calls) {
            ++$calls;

            return [self::KEY];
        });

        $this->assertSame(0, $calls);

        $handler->write('id', 'data');
        $this->assertSame('data', $handler->read('id'));
        $this->assertSame(1, $calls);
    }

    #[DataProvider('provideInvalidSigningKeys')]
    public function testInvalidSigningKeys(string|array $signingKey, string $message)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new SigningSessionHandler(new ArraySessionHandler(), $signingKey);
    }

    #[DataProvider('provideInvalidSigningKeys')]
    public function testInvalidSigningKeysReturnedByAClosure(string|array $signingKey, string $message)
    {
        $handler = new SigningSessionHandler(new ArraySessionHandler(), static fn () => $signingKey);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $handler->write('id', 'data');
    }

    public static function provideInvalidSigningKeys(): iterable
    {
        yield 'empty key' => ['', 'Session signing keys must be null or strings of at least 32 bytes.'];
        yield 'short key' => [substr(self::KEY, 1), 'Session signing keys must be null or strings of at least 32 bytes.'];
        yield 'empty list' => [[], 'At least one session signing key is required.'];
        yield 'short key in list' => [[null, 'short'], 'Session signing keys must be null or strings of at least 32 bytes.'];
    }

    public function testOtherMethodsAreForwarded()
    {
        $inner = $this->createMock(ClearableSigningInnerHandler::class);
        $inner->expects($this->once())->method('open')->with('path', 'name')->willReturn(true);
        $inner->expects($this->once())->method('close')->willReturn(true);
        $inner->expects($this->once())->method('destroy')->with('id')->willReturn(true);
        $inner->expects($this->once())->method('gc')->with(123)->willReturn(4);
        $inner->expects($this->once())->method('clear');

        $handler = new SigningSessionHandler($inner, self::KEY);

        $this->assertTrue($handler->open('path', 'name'));
        $this->assertTrue($handler->close());
        $this->assertTrue($handler->destroy('id'));
        $this->assertSame(4, $handler->gc(123));
        $handler->clear();
    }

    public function testClearThrowsWhenTheInnerHandlerIsNotClearable()
    {
        $handler = new SigningSessionHandler(new ArraySessionHandler(), self::KEY);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('does not support clearing all sessions.');

        $handler->clear();
    }

    public function testCannotBeSerialized()
    {
        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('Cannot serialize '.SigningSessionHandler::class);

        serialize(new SigningSessionHandler(new ArraySessionHandler(), self::KEY));
    }
}

abstract class ClearableSigningInnerHandler extends AbstractSessionHandler implements ClearableSessionHandlerInterface
{
}

class ArraySessionHandler implements \SessionHandlerInterface
{
    public array $data = [];
    public int $reads = 0;

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function create_sid(): string
    {
        return session_create_id();
    }

    public function validateId(string $id): bool
    {
        return isset($this->data[$id]);
    }

    public function read(string $id): string|false
    {
        ++$this->reads;

        return $this->data[$id] ?? '';
    }

    public function write(string $id, string $data): bool
    {
        $this->data[$id] = $data;

        return true;
    }

    public function destroy(string $id): bool
    {
        unset($this->data[$id]);

        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        return 0;
    }
}
