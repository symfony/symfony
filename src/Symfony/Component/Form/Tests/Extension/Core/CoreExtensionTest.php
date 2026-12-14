<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Tests\Extension\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\ChoiceList\View\ChoiceView;
use Symfony\Component\Form\Extension\Core\CoreExtension;
use Symfony\Component\Form\Extension\Core\Type\CountryType;
use Symfony\Component\Form\Extension\Core\Type\CurrencyType;
use Symfony\Component\Form\Extension\Core\Type\LanguageType;
use Symfony\Component\Form\Extension\Core\Type\LocaleType;
use Symfony\Component\Form\Extension\Core\Type\TimezoneType;
use Symfony\Component\Form\FormFactoryBuilder;
use Symfony\Component\Form\Forms;

class CoreExtensionTest extends TestCase
{
    #[RequiresPhpExtension('intl')]
    #[DataProvider('provideLocalizedChoices')]
    public function testChoiceLabelsFollowTheDefaultLocale(string $type, string $code, string $label, array $options = [])
    {
        $factory = Forms::createFormFactory();
        $locale = \Locale::getDefault();

        try {
            \Locale::setDefault('en');
            $factory->create($type, null, $options)->createView();

            \Locale::setDefault('fr');
            $choices = $factory->create($type, null, $options)->createView()->vars['choices'];

            $this->assertContainsEquals(new ChoiceView($code, $code, $label), $choices);
        } finally {
            \Locale::setDefault($locale);
        }
    }

    public static function provideLocalizedChoices(): iterable
    {
        yield [CountryType::class, 'DE', 'Allemagne'];
        yield [CurrencyType::class, 'EUR', 'euro'];
        yield [LanguageType::class, 'de', 'allemand'];
        yield [LocaleType::class, 'de', 'allemand'];
        yield [TimezoneType::class, 'Asia/Tokyo', 'heure du Japon (Tokyo)', ['intl' => true]];
    }

    public function testTransformationFailuresAreConvertedIntoFormErrors()
    {
        $formFactoryBuilder = new FormFactoryBuilder();
        $formFactory = $formFactoryBuilder->addExtension(new CoreExtension())
            ->getFormFactory();

        $form = $formFactory->createBuilder()
            ->add('foo', 'Symfony\Component\Form\Extension\Core\Type\DateType', ['widget' => 'choice'])
            ->getForm();
        $form->submit('foo');

        $this->assertFalse($form->isValid());
    }
}
