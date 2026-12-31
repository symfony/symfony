<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\String\Tests\Inflector;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\String\Inflector\SpanishInflector;

class SpanishInflectorTest extends TestCase
{
    public static function singularizeProvider(): array
    {
        return [
            // vowels (RAE 3.2a, 3.2c)
            ['peras', 'pera'],
            ['especies', 'especie'],
            ['álcalis', 'álcali'],
            ['códigos', 'código'],
            ['espíritus', 'espíritu'],
            ['manos', 'mano'],
            ['teléfonos', 'teléfono'],

            // accented (RAE 3.2a, 3.2c)
            ['papás', 'papá'],
            ['cafés', 'café'],
            ['isrealís', 'isrealí'],
            ['burós', 'buró'],
            ['tisús', 'tisú'],
            ['carmesíes', 'carmesí'],
            ['tabúes', 'tabú'],

            // ending in -ión
            ['aviones', 'avión'],
            ['camiones', 'camión'],

            // ending in -n with an accented last vowel
            ['alemanes', 'alemán'],
            ['almacenes', 'almacén'],
            ['jardines', 'jardín'],
            ['botones', 'botón'],
            ['leones', 'león'],
            ['atunes', 'atún'],
            ['mohínes', 'mohín'],

            // ending in -n, accented in the plural only
            ['imágenes', 'imagen'],
            ['Órdenes', 'Orden'],
            ['ordenes', 'orden'],

            // one syllable
            ['planes', 'plan'],
            ['bienes', 'bien'],
            ['fines', 'fin'],
            ['gases', 'gas'],
            ['meses', 'mes'],
            ['dioses', 'dios'],

            // ending in -e after a consonant that needs it
            ['nombres', 'nombre'],
            ['detalles', 'detalle'],
            ['noches', 'noche'],
            ['romances', 'romance'],
            ['estadounidenses', 'estadounidense'],
            ['mensajes', 'mensaje'],
            ['aires', 'aire'],
            ['bailes', 'baile'],
            ['clases', 'clase'],
            ['asteroides', 'asteroide'],
            ['pirámides', 'pirámide'],
            ['índices', 'índice'],
            ['enlaces', 'enlace'],
            ['lápices', 'lápiz'],

            // loanwords
            ['clubes', 'club'],
            ['robots', 'robot'],

            // ending in some letters (RAE 3.2k)
            ['amores', 'amor'],
            ['antifaces', 'antifaz'],
            ['atriles', 'atril'],
            ['fácsimiles', 'fácsimil'],
            ['vides', 'vid'],
            ['reyes', 'rey'],
            ['relojes', 'reloj'],
            ['faxes', 'fax'],
            ['sándwiches', 'sándwich'],
            ['cánones', 'cánon'],

            // (RAE 3.2n)
            ['adioses', 'adiós'],
            ['aguarrases', 'aguarrás'],
            ['arneses', 'arnés'],
            ['autobuses', 'autobús'],
            ['kermeses', 'kermés'],
            ['palmareses', 'palmarés'],
            ['compases', 'compás'],
            ['países', 'país'],
            ['toses', 'tos'],

            // Special
            ['síes', 'sí'],
            ['noes', 'no'],
        ];
    }

    public static function pluralizeProvider(): array
    {
        return [
            // vowels (RAE 3.2a, 3.2c)
            ['pera', 'peras'],
            ['especie', 'especies'],
            ['álcali', 'álcalis'],
            ['código', 'códigos'],
            ['espíritu', 'espíritus'],
            ['mano', 'manos'],
            ['teléfono', 'teléfonos'],
            ['camino', 'caminos'],

            // accented (RAE 3.2a, 3.2c)
            ['papá', 'papás'],
            ['café', 'cafés'],
            ['isrealí', 'isrealís'],
            ['buró', 'burós'],
            ['tisú', 'tisús'],
            ['carmesí', 'carmesíes'],

            // ending in -ión
            ['avión', 'aviones'],
            ['camión', 'camiones'],

            // ending in -n with an accented last vowel
            ['alemán', 'alemanes'],
            ['andén', 'andenes'],
            ['jardín', 'jardines'],
            ['corazón', 'corazones'],
            ['atún', 'atunes'],

            // the accent marks a hiatus and must be kept
            ['mohín', 'mohínes'],
            ['saín', 'saínes'],

            // ending in -n, accented in the plural only
            ['imagen', 'imágenes'],
            ['Orden', 'Órdenes'],
            ['almacen', 'almacenes'],

            // ending in some letters (RAE 3.2k)
            ['amor', 'amores'],
            ['antifaz', 'antifaces'],
            ['atril', 'atriles'],
            ['fácsimil', 'fácsimiles'],
            ['vid', 'vides'],
            ['rey', 'reyes'],
            ['reloj', 'relojes'],
            ['fax', 'faxes'],
            ['sándwich', 'sándwiches'],
            ['cánon', 'cánones'],

            // (RAE 3.2n)
            ['adiós', 'adioses'],
            ['aguarrás', 'aguarrases'],
            ['arnés', 'arneses'],
            ['autobús', 'autobuses'],
            ['kermés', 'kermeses'],
            ['palmarés', 'palmareses'],
            ['país', 'países'],
            ['tos', 'toses'],

            // Specials
            ['sí', 'síes'],
            ['no', 'noes'],
        ];
    }

    public static function uninflectedProvider(): array
    {
        return [
            ['lunes'],
            ['rodapiés'],
            ['reposapiés'],
            ['miércoles'],
            ['tórax'],
            ['pies'],
            ['crisis'],
            ['virus'],
        ];
    }

    #[DataProvider('singularizeProvider')]
    public function testSingularize(string $plural, $singular)
    {
        $this->assertSame(
            \is_array($singular) ? $singular : [$singular],
            (new SpanishInflector())->singularize($plural)
        );
    }

    #[DataProvider('pluralizeProvider')]
    public function testPluralize(string $singular, $plural)
    {
        $this->assertSame(
            \is_array($plural) ? $plural : [$plural],
            (new SpanishInflector())->pluralize($singular)
        );
    }

    #[DataProvider('uninflectedProvider')]
    public function testUninflected(string $word)
    {
        $this->assertSame(
            [$word],
            (new SpanishInflector())->pluralize($word)
        );
        $this->assertSame(
            [$word],
            (new SpanishInflector())->singularize($word)
        );
    }
}
