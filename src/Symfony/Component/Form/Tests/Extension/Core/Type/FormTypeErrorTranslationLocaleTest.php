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

use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\Extension\Core\CoreExtension;
use Symfony\Component\Form\Extension\Core\Type\BoundsType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\ColorType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\NativeRequestHandler;
use Symfony\Component\Form\Test\TypeTestCase;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/**
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
class FormTypeErrorTranslationLocaleTest extends TypeTestCase
{
    protected function setUp(): void
    {
        $this->dispatcher = new EventDispatcher();

        parent::setUp();
    }

    protected function getExtensions(): array
    {
        // the locale of the translator stands for the locale of the request
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', [
            'This value is not a valid HTML5 color.' => 'Dieser Wert ist keine gültige HTML5-Farbe.',
            'The lower bound must not be greater than the upper bound.' => 'Die Untergrenze muss kleiner oder gleich der Obergrenze sein.',
            'The choice {{ value }} does not exist.' => 'Die Auswahl {{ value }} existiert nicht.',
            'The file could not be uploaded.' => 'Die Datei konnte nicht hochgeladen werden.',
        ], 'de', 'validators');
        $translator->addResource('array', [
            'The number {{ value }} is not an integer.' => 'Die Zahl {{ value }} ist keine ganze Zahl.',
        ], 'de', 'messages');

        return array_merge(parent::getExtensions(), [new CoreExtension(null, null, $translator)]);
    }

    public function testErrorTranslationLocaleIsNullByDefault()
    {
        $this->assertNull($this->factory->create(FormType::class)->getConfig()->getOption('error_translation_locale'));
    }

    public function testErrorTranslationLocaleMustBeAString()
    {
        $this->expectException(InvalidOptionsException::class);

        $this->factory->create(FormType::class, null, ['error_translation_locale' => true]);
    }

    public function testErrorIsTranslatedInTheLocaleOfTheTranslatorByDefault()
    {
        $form = $this->factory->create(ColorType::class, null, ['html5' => true]);
        $form->submit('red');

        $this->assertSame('This value is not a valid HTML5 color.', $form->getErrors()[0]->getMessage());
    }

    public function testColorTypeTranslatesItsErrorInTheErrorTranslationLocale()
    {
        $form = $this->factory->create(ColorType::class, null, ['html5' => true, 'error_translation_locale' => 'de']);
        $form->submit('red');

        $this->assertSame('Dieser Wert ist keine gültige HTML5-Farbe.', $form->getErrors()[0]->getMessage());
        $this->assertSame('This value is not a valid HTML5 color.', $form->getErrors()[0]->getMessageTemplate());
    }

    public function testChildUsesTheErrorTranslationLocaleOfTheRootForm()
    {
        $form = $this->factory->createBuilder(FormType::class, null, ['error_translation_locale' => 'de'])
            ->add('color', ColorType::class, ['html5' => true])
            ->getForm();
        $form->submit(['color' => 'red']);

        $this->assertSame('Dieser Wert ist keine gültige HTML5-Farbe.', $form['color']->getErrors()[0]->getMessage());
    }

    public function testErrorTranslationLocaleOfAChildIsIgnored()
    {
        $form = $this->factory->createBuilder(FormType::class, null, ['error_translation_locale' => 'de'])
            ->add('color', ColorType::class, ['html5' => true, 'error_translation_locale' => 'en'])
            ->getForm();
        $form->submit(['color' => 'red']);

        $this->assertSame('Dieser Wert ist keine gültige HTML5-Farbe.', $form['color']->getErrors()[0]->getMessage());
    }

    public function testBoundsTypeTranslatesItsErrorInTheErrorTranslationLocale()
    {
        $form = $this->factory->create(BoundsType::class, null, [
            'type' => IntegerType::class,
            'compare' => true,
            'error_translation_locale' => 'de',
        ]);
        $form->submit(['from' => '120', 'to' => '18']);

        $this->assertSame('Die Untergrenze muss kleiner oder gleich der Obergrenze sein.', $form['from']->getErrors()[0]->getMessage());
    }

    public function testChoiceTypeTranslatesItsErrorInTheErrorTranslationLocale()
    {
        $form = $this->factory->create(ChoiceType::class, null, [
            'multiple' => true,
            'choices' => ['Yes' => 'yes', 'No' => 'no'],
            'invalid_message' => 'The choice {{ value }} does not exist.',
            'error_translation_locale' => 'de',
        ]);
        $form->submit(['maybe']);

        $this->assertSame('Die Auswahl maybe existiert nicht.', $form->getErrors()[0]->getMessage());
    }

    public function testFileTypeTranslatesItsErrorInTheErrorTranslationLocale()
    {
        $form = $this->factory->createBuilder(FileType::class, null, ['error_translation_locale' => 'de'])
            ->setRequestHandler(new NativeRequestHandler())
            ->getForm();
        $form->submit([
            'name' => 'invoice.pdf',
            'type' => 'application/pdf',
            'tmp_name' => '',
            'error' => \UPLOAD_ERR_PARTIAL,
            'size' => 0,
        ]);

        $this->assertSame('Die Datei konnte nicht hochgeladen werden.', $form->getErrors()[0]->getMessage());
    }

    public function testMultipleFileTypeTranslatesItsErrorsInTheErrorTranslationLocale()
    {
        $form = $this->factory->createBuilder(FileType::class, null, ['multiple' => true, 'error_translation_locale' => 'de'])
            ->setRequestHandler(new NativeRequestHandler())
            ->getForm();
        $form->submit([[
            'name' => 'invoice.pdf',
            'type' => 'application/pdf',
            'tmp_name' => '',
            'error' => \UPLOAD_ERR_PARTIAL,
            'size' => 0,
        ]]);

        $this->assertSame('Die Datei konnte nicht hochgeladen werden.', $form->getErrors()[0]->getMessage());
    }

    public function testTransformationFailureIsTranslatedInTheErrorTranslationLocale()
    {
        $form = $this->factory->createBuilder(FormType::class, null, ['error_translation_locale' => 'de'])
            ->add('quantity', IntegerType::class, ['invalid_message' => 'The number {{ value }} is not an integer.'])
            ->getForm();
        $form->submit(['quantity' => 'many']);

        $this->assertSame('Die Zahl many ist keine ganze Zahl.', $form['quantity']->getErrors()[0]->getMessage());
    }
}
