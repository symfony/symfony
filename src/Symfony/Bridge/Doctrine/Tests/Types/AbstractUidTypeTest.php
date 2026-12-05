<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Doctrine\Tests\Types;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Type;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\Types\AbstractUidType;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV4;
use Symfony\Component\Uid\UuidV7;

final class AbstractUidTypeTest extends TestCase
{
    private AbstractUidType $type;

    protected function setUp(): void
    {
        if (method_exists(Type::class, 'getName')) {
            $this->markTestSkipped('Doctrine DBAL 3 requires types to implement getName().');
        }

        $this->type = new class extends AbstractUidType {
            protected function getUidClass(): string
            {
                return Uuid::class;
            }
        };
    }

    public function testInvalidTypeConversionWithoutGetName()
    {
        $this->expectException(ConversionException::class);

        $this->type->convertToDatabaseValue(new \stdClass(), new PostgreSQLPlatform());
    }

    public function testInvalidValueConversionWithoutGetName()
    {
        $this->expectException(ConversionException::class);

        $this->type->convertToPHPValue('abcdefg', new PostgreSQLPlatform());
    }

    public function testConvertToDatabaseValueRejectsUidObjectThatCannotBeReadBack()
    {
        $type = new class extends AbstractUidType {
            protected function getUidClass(): string
            {
                return TestUuidV7::class;
            }
        };

        $this->expectException(ConversionException::class);

        $type->convertToDatabaseValue(new UuidV4('826653e7-538c-427e-9fcd-7d95089068d7'), new PostgreSQLPlatform());
    }
}

class TestUuidV7 extends UuidV7
{
}
