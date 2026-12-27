<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\String\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\String\Slugger\AsciiSlugger;

class SluggerTest extends TestCase
{
    #[RequiresPhpExtension('intl')]
    #[DataProvider('provideSlug')]
    public function testSlug(string $string, string $locale, string $expectedSlug)
    {
        $slugger = new AsciiSlugger($locale);

        $this->assertSame($expectedSlug, (string) $slugger->slug($string));
    }

    public static function provideSlug(): array
    {
        return [
            ['Стойността трябва да бъде лъжа', 'bg', 'Stoinostta-tryabva-da-bude-luzha'],
            ['You & I', 'en', 'You-and-I'],
            ['symfony@symfony.com', 'en', 'symfony-at-symfony-com'],
            ['Dieser Wert sollte größer oder gleich', 'de', 'Dieser-Wert-sollte-groesser-oder-gleich'],
            ['Dieser Wert sollte größer oder gleich', 'de_AT', 'Dieser-Wert-sollte-groesser-oder-gleich'],
            ['Αυτή η τιμή πρέπει να είναι ψευδής', 'el', 'Avti-i-timi-prepi-na-inai-psevdhis'],
            ['该变量的值应为', 'zh', 'gai-bian-liang-de-zhi-ying-wei'],
            ['該變數的值應為', 'zh_TW', 'gai-bian-shu-de-zhi-ying-wei'],
            ['Wôrķšƥáçè ~~sèťtïñğš~~', 'C', 'Workspace-settings'],
        ];
    }

    public function testSeparatorWithoutLocale()
    {
        $slugger = new AsciiSlugger();

        $this->assertSame('hello-world', (string) $slugger->slug('hello world'));
        $this->assertSame('hello_world', (string) $slugger->slug('hello world', '_'));
    }

    public function testSlugCharReplacementLocaleConstruct()
    {
        $slugger = new AsciiSlugger('fr', ['fr' => ['&' => 'et', '@' => 'chez']]);
        $slug = (string) $slugger->slug('toi & moi avec cette adresse slug@test.fr', '_');

        $this->assertSame('toi_et_moi_avec_cette_adresse_slug_chez_test_fr', $slug);
    }

    public function testSlugCharReplacementLocaleMethod()
    {
        $slugger = new AsciiSlugger(null, ['es' => ['&' => 'y', '@' => 'en senal']]);
        $slug = (string) $slugger->slug('yo & tu a esta dirección slug@test.es', '_', 'es');
        $this->assertSame('yo_y_tu_a_esta_direccion_slug_en_senal_test_es', $slug);
    }

    public function testSlugCharReplacementLocaleConstructWithoutSymbolsMap()
    {
        $slugger = new AsciiSlugger('en');
        $slug = (string) $slugger->slug('you & me with this address slug@test.uk', '_');

        $this->assertSame('you_and_me_with_this_address_slug_at_test_uk', $slug);
    }

    public function testSlugCharReplacementParentLocaleConstructWithoutSymbolsMap()
    {
        $slugger = new AsciiSlugger('en_GB');
        $slug = (string) $slugger->slug('you & me with this address slug@test.uk', '_');

        $this->assertSame('you_and_me_with_this_address_slug_at_test_uk', $slug);
    }

    public function testSlugCharReplacementParentLocaleConstruct()
    {
        $slugger = new AsciiSlugger('fr_FR', ['fr' => ['&' => 'et', '@' => 'chez']]);
        $slug = (string) $slugger->slug('toi & moi avec cette adresse slug@test.fr', '_');

        $this->assertSame('toi_et_moi_avec_cette_adresse_slug_chez_test_fr', $slug);
    }

    public function testSlugCharReplacementParentLocaleMethod()
    {
        $slugger = new AsciiSlugger(null, ['es' => ['&' => 'y', '@' => 'en senal']]);
        $slug = (string) $slugger->slug('yo & tu a esta dirección slug@test.es', '_', 'es_ES');
        $this->assertSame('yo_y_tu_a_esta_direccion_slug_en_senal_test_es', $slug);
    }

    public function testSlugCharReplacementWithNonAsciiSymbols()
    {
        $slugger = new AsciiSlugger('en', ['en' => ['%' => 'percent', '€' => 'euro', '™' => 'trademark', '❤️' => 'love']]);

        $this->assertSame('10-percent-or-5-euro', (string) $slugger->slug('10% or 5€'));
        $this->assertSame('10-percent-or-5-euro', (string) $slugger->slug('10% or 5€', '-', 'en_GB'));
        $this->assertSame('I-love-Symfony-trademark', (string) $slugger->slug('I ❤️ Symfony™'));
    }

    public function testSlugCharReplacementLeavesNonAsciiLettersToTheTransliterator()
    {
        $slugger = new AsciiSlugger('de', ['de' => ['ä' => 'ae', 'ß' => 'ss', '€' => 'Euro', 'n°' => 'Nummer']]);

        $this->assertSame('Weisser-Kaese-Nummer-7-fuer-5-Euro', (string) $slugger->slug('Weißer Käse n°7 für 5€'));
    }

    public function testSlugClosure()
    {
        $slugger = new AsciiSlugger(null, function ($s, $locale) {
            $this->assertSame('foo', $locale);

            return str_replace(['❤️', '@'], ['love', ' àt '], $s);
        });

        $this->assertSame('love', (string) $slugger->slug('❤️', '-', 'foo'));
        $this->assertSame('foo-at-bar', (string) $slugger->slug('foo@bar', '-', 'foo'));
        $this->assertSame('foo-at-bar-e', (string) $slugger->slug('foo@bar é', '-', 'foo'));
        $this->assertSame('e-foo-at-bar', (string) $slugger->slug('é foo@bar', '-', 'foo'));
    }
}
