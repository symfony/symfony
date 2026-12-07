<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Tests\Util;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\Util\FormUtil;

/**
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
class FormUtilTest extends TestCase
{
    public function testTranslationLocaleIsNullByDefault()
    {
        $form = Forms::createFormFactory()->createBuilder()
            ->add('name', TextType::class)
            ->getForm();

        $this->assertNull(FormUtil::getTranslationLocale($form));
        $this->assertNull(FormUtil::getTranslationLocale($form['name']));
    }

    public function testTranslationLocaleIsInheritedFromTheClosestForm()
    {
        $form = Forms::createFormFactory()->createBuilder(FormType::class, null, ['translation_locale' => 'de'])
            ->add('name', TextType::class)
            ->add(
                Forms::createFormFactory()->createNamedBuilder('address', FormType::class, null, ['translation_locale' => 'fr'])
                    ->add('street', TextType::class)
                    ->add('city', TextType::class, ['translation_locale' => 'pl'])
            )
            ->getForm();

        $this->assertSame('de', FormUtil::getTranslationLocale($form));
        $this->assertSame('de', FormUtil::getTranslationLocale($form['name']));
        $this->assertSame('fr', FormUtil::getTranslationLocale($form['address']));
        $this->assertSame('fr', FormUtil::getTranslationLocale($form['address']['street']));
        $this->assertSame('pl', FormUtil::getTranslationLocale($form['address']['city']));
    }

    public function testTranslationLocaleOfAButtonIsTheOneOfItsForm()
    {
        $form = Forms::createFormFactory()->createBuilder(FormType::class, null, ['translation_locale' => 'de'])
            ->add('send', SubmitType::class)
            ->getForm();

        $this->assertSame('de', FormUtil::getTranslationLocale($form['send']));
    }
}
