<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\OutOfBoundsException;

class ConstraintViolationListTest extends TestCase
{
    protected ConstraintViolationList $list;

    protected function setUp(): void
    {
        $this->list = new ConstraintViolationList();
    }

    public function testInit()
    {
        $this->assertCount(0, $this->list);
    }

    public function testConstructorReindexesViolations()
    {
        $first = $this->getViolation('Error 1');
        $second = $this->getViolation('Error 2');
        $list = new ConstraintViolationList(new \ArrayIterator([10 => $first, 20 => $second]));

        $this->assertCount(2, $list);
        $this->assertSame([$first, $second], iterator_to_array($list));
    }

    public function testAdd()
    {
        $violation = $this->getViolation('Error');
        $this->list->add($violation);

        $this->assertCount(1, $this->list);
        $this->assertSame($violation, $this->list[0]);
    }

    public function testAddAll()
    {
        $first = $this->getViolation('Error 1');
        $second = $this->getViolation('Error 2');
        $third = $this->getViolation('Error 3');
        $this->list->add($first);
        $other = new ConstraintViolationList([$second, $third]);

        $this->list->addAll($other);

        $this->assertCount(3, $this->list);
        $this->assertSame([$first, $second, $third], iterator_to_array($this->list));
        $this->assertSame([$second, $third], iterator_to_array($other));
    }

    public function testArrayAccess()
    {
        $violation = $this->getViolation('Error');
        $this->list[] = $violation;

        $this->assertSame($violation, $this->list[0]);
        $this->assertArrayHasKey(0, $this->list);

        $second = $this->getViolation('Second error');
        $this->list[10] = $second;
        unset($this->list[0]);

        $this->assertArrayNotHasKey(0, $this->list);
        $this->assertArrayHasKey(10, $this->list);
        $this->assertSame($second, $this->list[10]);

        $this->expectException(OutOfBoundsException::class);
        $this->expectExceptionMessage('The offset "0" does not exist.');
        $this->list->get(0);
    }

    public function testToString()
    {
        $this->list = new ConstraintViolationList([
            $this->getViolation('Error 1', 'Root'),
            $this->getViolation('Error 2', 'Root', 'foo.bar'),
            $this->getViolation('Error 3', 'Root', '[baz]'),
            $this->getViolation('Error 4', '', 'foo.bar'),
            $this->getViolation('Error 5', '', '[baz]'),
        ]);

        $expected = <<<'EOF'
            Root:
                Error 1
            Root.foo.bar:
                Error 2
            Root[baz]:
                Error 3
            foo.bar:
                Error 4
            [baz]:
                Error 5

            EOF;

        $this->assertSame($expected, (string) $this->list);
    }

    public function testFindByCodes()
    {
        $first = $this->getViolation('Error 1', null, null, '01');
        $second = $this->getViolation('Error 2', null, null, '1');
        $third = $this->getViolation('Error 3', null, null, '01');
        $uncoded = $this->getViolation('Error without a code');
        $violations = [$first, $uncoded, $second, $third];
        $list = new ConstraintViolationList($violations);

        $matches = $list->findByCodes('01');

        $this->assertNotSame($list, $matches);
        $this->assertSame([$first, $third], iterator_to_array($matches));
        $this->assertSame($violations, iterator_to_array($list));
        $this->assertSame([$first, $second, $third], iterator_to_array($list->findByCodes(['1', '01'])));
        $this->assertCount(0, $list->findByCodes('unknown'));
        $this->assertCount(0, $list->findByCodes([]));
    }

    public function testCreateFromMessage()
    {
        $list = ConstraintViolationList::createFromMessage('my message');

        $this->assertCount(1, $list);
        $this->assertInstanceOf(ConstraintViolation::class, $list[0]);
        $this->assertSame('my message', $list[0]->getMessage());
    }

    protected function getViolation($message, $root = null, $propertyPath = null, $code = null)
    {
        return new ConstraintViolation($message, $message, [], $root, $propertyPath, null, null, $code);
    }
}
