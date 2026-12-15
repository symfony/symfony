<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Idempotency\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Idempotency\IdempotencyKey;

class IdempotencyKeyTest extends TestCase
{
    public function testScopeAndValueHaveUnambiguousBoundaries()
    {
        $key = new IdempotencyKey('tenant:orders', '123');
        $this->assertSame($key->id, (new IdempotencyKey('tenant:orders', '123'))->id);
        $this->assertNotSame($key->id, (new IdempotencyKey('tenant', 'orders:123'))->id);
        $this->assertNotSame($key->id, (new IdempotencyKey('tenant:orders1', '23'))->id);
    }

    #[DataProvider('invalidKeys')]
    public function testInvalidKey(string $scope, string $key)
    {
        $this->expectException(\InvalidArgumentException::class);
        new IdempotencyKey($scope, $key);
    }

    public static function invalidKeys(): iterable
    {
        yield ['', 'key'];
        yield ['scope', ''];
        yield ['scope', str_repeat('a', 256)];
        yield [str_repeat('a', 256), 'key'];
    }
}
