<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Tests\Extension\Core\Type;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;

class TextareaTypeTest extends BaseTypeTestCase
{
    public const TESTED_TYPE = TextareaType::class;

    public function testSubmitNull($expected = null, $norm = null, $view = null)
    {
        parent::testSubmitNull($expected, $norm, '');
    }

    #[DataProvider('provideSubmittedLineBreaks')]
    public function testSubmittedLineBreaks(string $submitted, string $expected)
    {
        $form = $this->factory->create(static::TESTED_TYPE);
        $form->submit($submitted);

        $this->assertSame($expected, $form->getData());
    }

    public static function provideSubmittedLineBreaks(): iterable
    {
        yield 'CRLF' => ["Line 1\r\nLine 2\r\nLine 3", "Line 1\nLine 2\nLine 3"];
        yield 'CR' => ["Line 1\rLine 2\rLine 3", "Line 1\nLine 2\nLine 3"];
        yield 'mixed' => ["Line 1\r\nLine 2\rLine 3\nLine 4", "Line 1\nLine 2\nLine 3\nLine 4"];
        yield 'LF' => ["Line 1\nLine 2\nLine 3", "Line 1\nLine 2\nLine 3"];
        yield 'single line' => ['Single line text', 'Single line text'];
    }

    public function testBuildViewDoesNotHavePattern()
    {
        $form = $this->factory->create(static::TESTED_TYPE);
        $view = $form->createView();

        $this->assertNull($view->vars['pattern']);
        $this->assertArrayNotHasKey('pattern', $view->vars['attr']);
    }

    public function testWithTrimDisabled()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, ['trim' => false]);
        $form->submit("  Line 1\r\nLine 2  ");

        $this->assertSame("  Line 1\nLine 2  ", $form->getData());
    }

    public function testWithTrimEnabled()
    {
        $form = $this->factory->create(static::TESTED_TYPE, null, ['trim' => true]);
        $form->submit("  Line 1\r\nLine 2  ");

        $this->assertSame("Line 1\nLine 2", $form->getData());
    }

    public function testCustomViewTransformerTakesPrecedence()
    {
        $form = $this->factory->createBuilder(static::TESTED_TYPE)
            ->addViewTransformer(new CallbackTransformer(
                static function (?string $value) {
                    if (null === $value) {
                        return null;
                    }

                    return str_replace(';', "\r\n", $value);
                },
                static function (?string $value) {
                    if (null === $value) {
                        return null;
                    }

                    return str_replace("\r\n", ';', $value);
                }
            ))
            ->getForm();
        $form->setData('foo;bar');

        $this->assertSame("foo\r\nbar", $form->getViewData());

        $form->submit("bar\r\nbaz");

        $this->assertSame('bar;baz', $form->getData());
    }
}
