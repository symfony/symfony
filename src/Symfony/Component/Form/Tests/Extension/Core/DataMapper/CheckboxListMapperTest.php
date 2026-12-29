<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Tests\Extension\Core\DataMapper;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\Exception\UnexpectedTypeException;
use Symfony\Component\Form\Extension\Core\DataMapper\CheckboxListMapper;
use Symfony\Component\Form\Extension\Core\DataTransformer\BooleanToStringTransformer;
use Symfony\Component\Form\Form;
use Symfony\Component\Form\FormConfigBuilder;
use Symfony\Component\Form\FormInterface;

class CheckboxListMapperTest extends TestCase
{
    private CheckboxListMapper $mapper;
    private EventDispatcher $dispatcher;

    protected function setUp(): void
    {
        $this->mapper = new CheckboxListMapper();
        $this->dispatcher = new EventDispatcher();
    }

    #[DataProvider('provideStrictMatchingCases')]
    public function testMapDataToFormsMatchesStrictly(?array $choices, array $checkboxValues, array $expectedStates)
    {
        $checkboxes = [];
        foreach ($checkboxValues as $i => $value) {
            $checkboxes[] = $this->createCheckbox("c_$i", $value);
        }

        $this->mapper->mapDataToForms($choices, new \ArrayIterator($checkboxes));

        $actual = array_map(static fn (FormInterface $checkbox) => $checkbox->getData(), $checkboxes);
        $this->assertSame($expectedStates, $actual);
    }

    public static function provideStrictMatchingCases(): iterable
    {
        $objA = new \stdClass();
        $objB = new \stdClass();

        yield 'null choices' => [null, ['a', 'b'], [false, false]];
        yield 'empty choices' => [[], ['a', 'b'], [false, false]];
        yield 'strings and numeric strings' => [['0', 'a'], ['0', '00', 0, 'a', 'b'], [true, false, false, true, false]];
        yield 'ints do not match numeric strings or floats' => [[0, 1], [0, '0', 0.0, 1, '1', true], [true, false, false, true, false, false]];
        yield 'non-string non-int scalars and objects' => [[false, null, 0.0, $objA], [false, '', null, 0.0, 0, $objA, $objB], [true, false, true, true, false, true, false]];
    }

    public function testMapDataToFormsThrowsOnNonArray()
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->mapper->mapDataToForms('invalid', new \ArrayIterator([]));
    }

    public function testMapFormsToData()
    {
        $c1 = $this->createCheckbox('c_1', 'a');
        $c1->setData(true);
        $c2 = $this->createCheckbox('c_2', 'b');
        $c2->setData(false);
        $c3 = $this->createCheckbox('c_3', 'c');
        $c3->setData(true);

        $data = [];
        $this->mapper->mapFormsToData(new \ArrayIterator([$c1, $c2, $c3]), $data);

        $this->assertSame(['a', 'c'], $data);
    }

    private function createCheckbox(string $name, mixed $value): Form
    {
        $config = new FormConfigBuilder($name, null, $this->dispatcher, ['value' => $value]);
        $config->setCompound(false);
        $config->addViewTransformer(new BooleanToStringTransformer('1'));

        return new Form($config);
    }
}
