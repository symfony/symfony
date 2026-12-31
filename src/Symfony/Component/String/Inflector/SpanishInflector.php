<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\String\Inflector;

final class SpanishInflector implements InflectorInterface
{
    /**
     * A list of all rules for pluralise.
     *
     * @see https://www.spanishdict.com/guide/spanish-plural-noun-forms
     * @see https://www.rae.es/gram%C3%A1tica/morfolog%C3%ADa/la-formaci%C3%B3n-del-plural-plurales-en-s-y-plurales-en-es-reglas-generales
     */
    // First entry: regex
    // Second entry: replacement
    private const PLURALIZE_REGEXP = [
        // Specials sí, no
        ['/(sí|^no)$/i', '\1es'],

        // Words ending with vowel must use -s (RAE 3.2a, 3.2c)
        ['/(a|e|i|o|u|á|é|í|ó|ú)$/i', '\1s'],

        // Word ending in s or x and the previous letter is accented (RAE 3.2n)
        ['/ás$/i', 'ases'],
        ['/és$/i', 'eses'],
        ['/(?<=[aeo])ís$/i', 'íses'],
        ['/ís$/i', 'ises'],
        ['/ós$/i', 'oses'],
        ['/ús$/i', 'uses'],

        // Words ending in n lose the accent of the last vowel, unless it marks a hiatus (e.g. mohín)
        ['/án$/i', 'anes'],
        ['/én$/i', 'enes'],
        ['/(?<![aeo]|[aeo]h)ín$/i', 'ines'],
        ['/ón$/i', 'ones'],
        ['/ún$/i', 'unes'],

        // Words ending in some consonants must use -es (RAE 3.2k)
        ['/(l|r|n|d|j|s|x|ch|y)$/i', '\1es'],

        // Word ending in z, must changed to ces
        ['/(z)$/i', 'ces'],
    ];

    /**
     * A list of all rules for singularize.
     */
    private const SINGULARIZE_REGEXP = [
        // Words ending in a stressed í or ú (e.g. rubíes, tabúes), special no
        ['/(í|ú|^no)es$/i', '\1'],

        // Words ending in -ión must changed to -iones
        ['/iones$/i', '\1ión'],

        // Most of these words end in -ase (e.g. clases, frases), a few in -ás or -as (compás, aguarrás, gas)
        ['/(comp|aguarr)ases$/i', '\1ás'],
        ['/(?<!^|^g)(ase)s$/i', '\1'],

        // Words of one syllable have no accent (e.g. planes, bienes, meses, dioses)
        ['/^([^aeiou]*[iu]*[aeiou][ns])es$/i', '\1'],

        // Longer words get back the accent of the last vowel, except the ones of ACCENTED_EN when they lack the accent of the plural (e.g. imagenes)
        ['/anes$/i', 'án'],
        ['/(?<![gmv]|rd)enes$/i', 'én'],
        ['/ines$/i', 'ín'],
        ['/ones$/i', 'ón'],
        ['/unes$/i', 'ún'],
        ['/eses$/i', 'és'],
        ['/ises$/i', 'ís'],
        ['/oses$/i', 'ós'],
        ['/uses$/i', 'ús'],

        // Loanwords
        ['/(wich|tch|club|álbum)es$/i', '\1'],

        // Words don't end in these letters, so they must keep the e (e.g. nombres, noches, dulces, mensajes, aires, asteroides)
        ['/([^aeiouáéíóú]{2}e)s$/iu', '\1'],
        ['/((?<!o)j|ai[lr]|oid)es$/i', '\1e'],

        // Words ending in -ice or -ide after an accent (e.g. índices, pirámides), except lápiz and cáliz
        ['/(láp|cál)ices$/i', '\1iz'],
        ['/([áéíóú][^aeiouáéíóú]+i[cd]e)s$/iu', '\1'],
        ['/(enlace)s$/i', '\1'],

        // Word ending in z, must changed to ces
        ['/ces$/i', 'z'],

        // Words ending in some consonants and -es, must be the consonants
        ['/(l|r|n|d|j|s|x|y)e?s$/i', '\1'],

        // Words ending in other consonants only get -s (e.g. robots)
        ['/([bcfghkmptw])s$/i', '\1'],

        // Words ended with vowel and s, must be vowel
        ['/(a|e|i|o|u|á|é|ó|í|ú)s$/i', '\1'],
    ];

    private const UNINFLECTED_RULES = [
        // Words ending with pies (RAE 3.2n)
        '/.*(piés)$/i',

        // Words that are not stressed on the last syllable (e.g. crisis, artritis, virus, bíceps), but grafitis is a plural
        '/(sis|(?<!f)itis|virus|ceps)$/i',
    ];

    /**
     * End of the words that are stressed on the vowel before -en, which is accented in the plural only (e.g. joven, jóvenes).
     *
     * Other endings are left out because they are found in words that lack their accent (e.g. almacen).
     */
    private const ACCENTED_EN = '(?:[^aeiouáéíóú]*[gmv]|rd)en';

    private const ACCENTS = ['a' => 'á', 'e' => 'é', 'i' => 'í', 'o' => 'ó', 'u' => 'ú', 'A' => 'Á', 'E' => 'É', 'I' => 'Í', 'O' => 'Ó', 'U' => 'Ú'];

    private const UNINFLECTED = '/^(lunes|martes|miércoles|jueves|viernes|análisis|tórax|yo|pies)$/i';

    public function singularize(string $plural): array
    {
        if ($this->isInflectedWord($plural)) {
            return [$plural];
        }

        if (preg_match('/^(.*)([áéíóú])('.self::ACCENTED_EN.')es$/iu', $plural, $m)) {
            return [$m[1].array_search($m[2], self::ACCENTS, true).$m[3]];
        }

        foreach (self::SINGULARIZE_REGEXP as $rule) {
            [$regexp, $replace] = $rule;

            if (1 === preg_match($regexp, $plural)) {
                return [preg_replace($regexp, $replace, $plural)];
            }
        }

        return [$plural];
    }

    public function pluralize(string $singular): array
    {
        if ($this->isInflectedWord($singular)) {
            return [$singular];
        }

        if (preg_match('/^([^áéíóú]*)([aeiou])('.self::ACCENTED_EN.')$/iu', $singular, $m)) {
            return [$m[1].self::ACCENTS[$m[2]].$m[3].'es'];
        }

        foreach (self::PLURALIZE_REGEXP as $rule) {
            [$regexp, $replace] = $rule;

            if (1 === preg_match($regexp, $singular)) {
                return [preg_replace($regexp, $replace, $singular)];
            }
        }

        return [$singular.'s'];
    }

    private function isInflectedWord(string $word): bool
    {
        foreach (self::UNINFLECTED_RULES as $rule) {
            if (1 === preg_match($rule, $word)) {
                return true;
            }
        }

        return 1 === preg_match(self::UNINFLECTED, $word);
    }
}
