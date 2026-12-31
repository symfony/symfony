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

final class EnglishInflector implements InflectorInterface
{
    /**
     * Map English plural to singular suffixes.
     *
     * @see http://english-zone.com/spelling/plurals.html
     */
    private const PLURAL_MAP = [
        // First entry: plural suffix, reversed
        // Second entry: length of plural suffix
        // Third entry: Whether the suffix may succeed a vowel
        // Fourth entry: Whether the suffix may succeed a consonant
        // Fifth entry: singular suffix, normal

        // insignias (insigne), insignia (insigne)
        ['saingisni', 9, true, true, 'insigne'],
        ['aingisni', 8, true, true, 'insigne'],

        // passersby (passerby)
        ['ybsressap', 9, true, true, 'passerby'],

        // nodes (node)
        ['sedon', 5, true, true, 'node'],

        // bacteria (bacterium)
        ['airetcab', 8, true, true, 'bacterium'],

        // issues (issue)
        ['seussi', 6, true, true, 'issue'],

        // corpora (corpus)
        ['aroproc', 7, true, true, 'corpus'],

        // criteria (criterion)
        ['airetirc', 8, true, true, 'criterion'],

        // curricula (curriculum)
        ['alucirruc', 9, true, true, 'curriculum'],

        // quora (quorum)
        ['arouq', 5, true, true, 'quorum'],

        // genera (genus)
        ['areneg', 6, true, true, 'genus'],

        // media (medium)
        ['aidem', 5, true, true, 'medium'],

        // memoranda (memorandum)
        ['adnaromem', 9, true, true, 'memorandum'],

        // phenomena (phenomenon)
        ['anemonehp', 9, true, true, 'phenomenon'],

        // strata (stratum)
        ['atarts', 6, true, true, 'stratum'],

        // nebulae (nebula)
        ['ea', 2, true, true, 'a'],

        // services (service)
        ['secivres', 8, true, true, 'service'],

        // dice (die)
        ['ecid', 4, false, false, 'die'],

        // mice (mouse), lice (louse)
        ['eci', 3, false, true, 'ouse'],

        // geese (goose)
        ['esee', 4, false, true, 'oose'],

        // fungi (fungus), alumni (alumnus), syllabi (syllabus), radii (radius)
        ['i', 1, true, true, 'us'],

        // men (man), women (woman)
        ['nem', 3, true, true, 'man'],

        // children (child)
        ['nerdlihc', 8, true, true, 'child'],

        // oxen (ox)
        ['nexo', 4, false, false, 'ox'],

        // indices (index), appendices (appendix), prices (price)
        ['seci', 4, false, true, ['ex', 'ix', 'ice']],

        // codes (code)
        ['sedoc', 5, false, true, 'code'],

        // bookies (bookie), cookies (cookie), rookies (rookie)
        ['seikoo', 6, true, true, 'ookie'],

        // selfies (selfie)
        ['seifles', 7, true, true, 'selfie'],

        // zombies (zombie)
        ['seibmoz', 7, true, true, 'zombie'],

        // movies (movie)
        ['seivom', 6, true, true, 'movie'],

        // names (name)
        ['seman', 5, true, false, 'name'],

        // conspectuses (conspectus), prospectuses (prospectus)
        ['sesutcep', 8, true, true, 'pectus'],

        // feet (foot)
        ['teef', 4, true, true, 'foot'],

        // geese (goose)
        ['eseeg', 5, true, true, 'goose'],

        // teeth (tooth)
        ['hteet', 5, true, true, 'tooth'],

        // news (news)
        ['swen', 4, true, true, 'news'],

        // nurseries (nursery)
        ['seiresrun', 9, true, true, 'nursery'],

        // miseries (misery), but not bmiSeries (bmiSeries)
        ['seiresim', 8, false, false, 'misery'],

        // brasseries (brasserie), patisseries (patisserie), rotisseries (rotisserie)
        ['seiressarb', 10, true, true, 'brasserie'],
        ['seiressitap', 11, true, true, 'patisserie'],
        ['seiressitor', 11, true, true, 'rotisserie'],

        // series (series)
        ['seires', 6, true, true, 'series'],

        // dies (die), lies (lie), pies (pie), ties (tie)
        ['seid', 4, false, false, 'die'],
        ['seil', 4, false, false, 'lie'],
        ['seip', 4, false, false, 'pie'],
        ['seit', 4, false, false, 'tie'],

        // colloquies (colloquy), soliloquies (soliloquy)
        ['seiuq', 5, true, true, 'quy'],

        // babies (baby), hoodies (hoodie)
        ['sei', 3, false, true, ['y', 'ie']],

        // accesses (access), addresses (address), kisses (kiss)
        ['sess', 4, true, false, 'ss'],

        // statuses (status)
        ['sesutats', 8, true, true, 'status'],

        // article (articles), ancle (ancles)
        ['sel', 3, true, true, 'le'],

        // analyses (analysis), ellipses (ellipsis), fungi (fungus),
        // neuroses (neurosis), theses (thesis), emphases (emphasis),
        // oases (oasis), crises (crisis), houses (house), bases (base),
        // atlases (atlas)
        ['ses', 3, true, true, ['s', 'se', 'sis']],

        // objectives (objective), alternative (alternatives)
        ['sevit', 5, true, true, 'tive'],

        // drives (drive)
        ['sevird', 6, false, true, 'drive'],

        // knives (knife), jackknives (jackknife)
        ['sevink', 6, true, true, 'knife'],

        // wives (wife), midwives (midwife)
        ['seviw', 5, true, true, 'wife'],

        // lives (life)
        ['sevil', 5, false, true, 'life'],

        // archives (archive), explosives (explosive), hives (hive), olives (olive)
        ['sevi', 4, true, true, 'ive'],

        // moves (move)
        ['sevom', 5, true, true, 'move'],

        // hooves (hoof), dwarves (dwarf), elves (elf), leaves (leaf), caves (cave), staves (staff)
        ['sev', 3, true, true, ['f', 've', 'ff']],

        // axes (axis), axes (ax), axes (axe)
        ['sexa', 4, false, false, ['ax', 'axe', 'axis']],

        // indexes (index), matrixes (matrix), lynxes (lynx), sphinxes (sphinx)
        ['sex', 3, true, true, 'x'],

        // quizzes (quiz)
        ['sezz', 4, true, false, 'z'],

        // bureaus (bureau)
        ['suae', 4, false, true, 'eau'],

        // fees (fee), trees (tree), employees (employee)
        ['see', 3, true, true, 'ee'],

        // edges (edge)
        ['segd', 4, true, true, 'dge'],

        // outages (outage) - specific fix to avoid 'outag'
        ['segatuo', 7, true, true, 'outage'],

        // traces (trace), faces (face), places (place), pieces (piece)
        ['sec', 3, true, true, 'ce'],

        // roses (rose), garages (garage), cassettes (cassette),
        // waltzes (waltz), heroes (hero), bushes (bush), arches (arch),
        // shoes (shoe)
        ['se', 2, true, true, ['', 'e']],

        // status (status)
        ['sutats', 6, true, true, 'status'],

        // tags (tag)
        ['s', 1, true, true, ''],

        // chateaux (chateau)
        ['xuae', 4, false, true, 'eau'],

        // people (person)
        ['elpoep', 6, true, true, 'person'],
    ];

    /**
     * Map English singular to plural suffixes.
     *
     * @see http://english-zone.com/spelling/plurals.html
     */
    private const SINGULAR_MAP = [
        // First entry: singular suffix, reversed
        // Second entry: length of singular suffix
        // Third entry: Whether the suffix may succeed a vowel
        // Fourth entry: Whether the suffix may succeed a consonant
        // Fifth entry: plural suffix, normal

        // passerby (passersby)
        ['ybressap', 8, true, true, 'passersby'],

        // insigne (insignia, insignias)
        ['engisni', 7, true, true, ['insignia', 'insignias']],

        // nodes (node)
        ['edon', 4, true, true, 'nodes'],

        // axes (axis)
        ['sixa', 4, false, false, 'axes'],

        // criterion (criteria)
        ['airetirc', 8, false, false, 'criterion'],

        // nebulae (nebula)
        ['aluben', 6, false, false, 'nebulae'],

        // children (child)
        ['dlihc', 5, true, true, 'children'],

        // prices (price)
        ['eci', 3, false, true, 'ices'],

        // services (service)
        ['ecivres', 7, true, true, 'services'],

        // lives (life), wives (wife)
        ['efi', 3, false, true, 'ives'],

        // selfies (selfie)
        ['eifles', 6, true, true, 'selfies'],

        // movies (movie)
        ['eivom', 5, true, true, 'movies'],

        // blouses (blouse), but not lice (louse)
        ['esuolb', 6, true, true, 'blouses'],

        // lice (louse)
        ['esuol', 5, false, true, 'lice'],

        // mice (mouse)
        ['esuom', 5, false, true, 'mice'],

        // geese (goose), but not nooses (noose)
        ['esoog', 5, true, true, 'geese'],

        // houses (house), bases (base)
        ['es', 2, true, true, 'ses'],

        // caves (cave)
        ['ev', 2, true, true, 'ves'],

        // drives (drive)
        ['evird', 5, false, true, 'drives'],

        // objectives (objective), alternative (alternatives)
        ['evit', 4, true, true, 'tives'],

        // moves (move)
        ['evom', 4, true, true, 'moves'],

        // staves (staff)
        ['ffats', 5, true, true, 'staves'],

        // leaves (leaf), loaves (loaf), halves (half), elves (elf), wolves (wolf), dwarves (dwarf)
        ['fae', 3, true, true, ['eafs', 'eaves']],
        ['fao', 3, true, true, ['oafs', 'oaves']],
        ['fla', 3, true, true, ['alfs', 'alves']],
        ['fle', 3, true, true, ['elfs', 'elves']],
        ['flow', 4, true, true, ['wolfs', 'wolves']],
        ['fra', 3, true, true, ['arfs', 'arves']],

        // thieves (thief), but not chiefs (chief)
        ['feiht', 5, true, true, ['thiefs', 'thieves']],

        // hooves (hoof), rooves (roof), but not proofs (proof)
        ['fooh', 4, true, true, ['hoofs', 'hooves']],
        ['foor', 4, false, false, ['roofs', 'rooves']],

        // epochs (epoch), stomachs (stomach), monarchs (monarch), matriarchs (matriarch), patriarchs (patriarch)
        ['hcope', 5, true, true, 'epochs'],
        ['hcamots', 7, true, true, 'stomachs'],
        ['hcranom', 7, true, true, 'monarchs'],
        ['hcrairt', 7, true, true, 'triarchs'],

        // techs (tech)
        ['hcet', 4, true, true, 'techs'],

        // arches (arch)
        ['hc', 2, true, true, 'ches'],

        // bushes (bush)
        ['hs', 2, true, true, 'shes'],

        // teeth (tooth)
        ['htoot', 5, true, true, 'teeth'],

        // quorums (quorum)
        ['murouq', 6, true, true, ['quora', 'quorums']],

        // premiums (premium)
        ['muimerp', 7, true, true, 'premiums'],

        // bacteria (bacterium), media (medium), memoranda (memorandum), strata (stratum), continua (continuum)
        ['mui', 3, true, true, 'ia'],
        ['mud', 3, true, true, 'da'],
        ['mut', 3, true, true, 'ta'],
        ['muu', 3, true, true, 'ua'],

        // curricula (curriculum), cerebella (cerebellum), phyla (phylum), maxima (maximum), spectra (spectrum), ova (ovum)
        ['mulu', 4, true, true, 'ula'],
        ['mulle', 5, true, true, 'ella'],
        ['mulyhp', 6, true, true, 'phyla'],
        ['mumi', 4, true, true, 'ima'],
        ['murtceps', 8, true, true, 'spectra'],
        ['muvo', 4, true, true, 'ova'],

        // Germans (German), but not edgermen (edgerman)
        ['namreg', 6, false, false, 'germans'],

        // humans (human), ottomans (ottoman), Romans (Roman), shamans (shaman), talismans (talisman)
        ['namuh', 5, true, true, 'humans'],
        ['namotto', 7, true, true, 'ottomans'],
        ['namor', 5, true, true, 'romans'],
        ['namahs', 6, true, true, 'shamans'],
        ['namsilat', 8, true, true, 'talismans'],

        // men (man), women (woman)
        ['nam', 3, true, true, 'men'],

        // people (person)
        ['nosrep', 6, true, true, ['persons', 'people']],

        // criteria (criterion)
        ['noiretirc', 9, true, true, 'criteria'],

        // phenomena (phenomenon)
        ['nonemonehp', 10, true, true, 'phenomena'],

        // echoes (echo)
        ['ohce', 4, true, true, 'echoes'],

        // heroes (hero)
        ['oreh', 4, true, true, 'heroes'],

        // potatoes (potato), tomatoes (tomato)
        ['otatop', 6, true, true, 'potatoes'],
        ['otamot', 6, true, true, 'tomatoes'],

        // vetoes (veto)
        ['otev', 4, true, true, 'vetoes'],

        // torpedoes (torpedo)
        ['odeprot', 7, true, true, 'torpedoes'],

        // embargoes (embargo)
        ['ograbme', 7, true, true, 'embargoes'],

        // atlases (atlas)
        ['salta', 5, true, true, 'atlases'],

        // aliases (alias)
        ['saila', 5, true, true, 'aliases'],

        // irises (iris)
        ['siri', 4, true, true, 'irises'],

        // analyses (analysis), ellipses (ellipsis), neuroses (neurosis)
        // theses (thesis), emphases (emphasis), oases (oasis),
        // crises (crisis)
        ['sis', 3, true, true, 'ses'],

        // accesses (access), addresses (address), kisses (kiss)
        ['ss', 2, true, false, 'sses'],

        // syllabi (syllabus)
        ['suballys', 8, true, true, 'syllabi'],

        // hippocampi (hippocampus)
        ['supmacoppih', 11, false, false, 'hippocampi'],

        // hippopotami (hippopotamus)
        ['sumatopoppih', 12, false, false, 'hippopotami'],

        // status (status)
        ['sutats', 6, true, true, ['status', 'statuses']],

        // genera, genuses (genus)
        ['suneg', 5, true, true, ['genera', 'genuses']],

        // geniuses (genius), pluses (plus), surpluses (surplus)
        ['suineg', 6, true, true, 'geniuses'],
        ['sulp', 4, true, true, 'pluses'],

        // minuses (minus), but not termini (terminus)
        ['sunim', 5, false, false, 'minuses'],

        // tori (torus), termini (terminus), alumni (alumnus), cacti (cactus)
        ['surot', 5, false, false, 'tori'],
        ['sunim', 5, true, true, 'mini'],
        ['sunmula', 7, true, true, 'alumni'],
        ['sutcac', 6, true, true, 'cacti'],

        // stimuli (stimulus), nuclei (nucleus), radii (radius), fungi (fungus)
        ['sul', 3, true, true, 'li'],
        ['sue', 3, true, true, 'ei'],
        ['sui', 3, true, true, 'ii'],
        ['sug', 3, true, true, 'gi'],

        // news (news)
        ['swen', 4, true, true, 'news'],

        // biases (bias), gases (gas), lenses (lens), viruses (virus)
        ['s', 1, true, true, 'ses'],

        // feet (foot)
        ['toof', 4, true, true, 'feet'],

        // chateaux (chateau), bureaus (bureau)
        ['uae', 3, false, true, ['eaus', 'eaux']],

        // oxen (ox)
        ['xo', 2, false, false, 'oxen'],

        // hoaxes (hoax)
        ['xaoh', 4, true, false, 'hoaxes'],

        // indices (index)
        ['xedni', 5, false, true, ['indices', 'indexes']],

        // fax (faxes, faxxes)
        ['xaf', 3, true, true, ['faxes', 'faxxes']],

        // boxes (box)
        ['xo', 2, false, true, 'oxes'],

        // vertices (vertex), vortices (vortex)
        ['xetr', 4, true, true, ['rtices', 'rtexes']],

        // prefixes (prefix), suffixes (suffix)
        ['xif', 3, true, true, 'fixes'],

        // mixes (mix)
        ['xim', 3, true, true, 'mixes'],

        // matrices (matrix), appendices (appendix)
        ['xi', 2, true, true, ['ices', 'ixes']],

        // taxes (tax), complexes (complex), lynxes (lynx), sphinxes (sphinx)
        ['x', 1, true, true, 'xes'],

        // colloquies (colloquy), soliloquies (soliloquy)
        ['yuq', 3, true, true, 'quies'],

        // babies (baby)
        ['y', 1, false, true, 'ies'],

        // quizzes (quiz)
        ['ziuq', 4, true, false, 'quizzes'],

        // waltzes (waltz)
        ['z', 1, true, true, 'zes'],
    ];

    /**
     * A list of words which should not be inflected, reversed.
     */
    private const UNINFLECTED = [
        '',

        // data
        'atad',

        // deer
        'reed',

        // equipment
        'tnempiuqe',

        // feedback
        'kcabdeef',

        // fish
        'hsif',

        // health
        'htlaeh',

        // history
        'yrotsih',

        // info
        'ofni',

        // information
        'noitamrofni',

        // money
        'yenom',

        // moose
        'esoom',

        // series
        'seires',

        // sheep
        'peehs',

        // species
        'seiceps',

        // traffic
        'ciffart',

        // aircraft
        'tfarcria',

        // hardware
        'erawdrah',
    ];

    public function singularize(string $plural): array
    {
        $pluralRev = strrev($plural);
        $lowerPluralRev = strtolower($pluralRev);
        $pluralLength = \strlen($lowerPluralRev);

        // Check if the word is one which is not inflected, return early if so
        if (\in_array($lowerPluralRev, self::UNINFLECTED, true)) {
            return [$plural];
        }

        // The outer loop iterates over the entries of the plural table
        // The inner loop $j iterates over the characters of the plural suffix
        // in the plural table to compare them with the characters of the actual
        // given plural suffix
        foreach (self::PLURAL_MAP as $map) {
            $suffix = $map[0];
            $suffixLength = $map[1];
            $j = 0;

            // Compare characters in the plural table and of the suffix of the
            // given plural one by one
            while ($suffix[$j] === $lowerPluralRev[$j]) {
                // Let $j point to the next character
                ++$j;

                // Successfully compared the last character
                // Add an entry with the singular suffix to the singular array
                if ($j === $suffixLength) {
                    // Is there any character preceding the suffix in the plural string?
                    if ($j < $pluralLength) {
                        $nextIsVowel = str_contains('aeiou', $lowerPluralRev[$j]);

                        if (!$map[2] && $nextIsVowel) {
                            // suffix may not succeed a vowel but next char is one
                            break;
                        }

                        if (!$map[3] && !$nextIsVowel) {
                            // suffix may not succeed a consonant but next char is one
                            break;
                        }
                    }

                    $newBase = substr($plural, 0, $pluralLength - $suffixLength);
                    $newSuffix = $map[4];

                    // Check whether the first character in the plural suffix
                    // is uppercased. If yes, uppercase the first character in
                    // the singular suffix too
                    $firstUpper = ctype_upper($pluralRev[$j - 1]);

                    if (\is_array($newSuffix)) {
                        $singulars = [];

                        foreach ($newSuffix as $newSuffixEntry) {
                            $singulars[] = $newBase.($firstUpper ? ucfirst($newSuffixEntry) : $newSuffixEntry);
                        }

                        return $singulars;
                    }

                    return [$newBase.($firstUpper ? ucfirst($newSuffix) : $newSuffix)];
                }

                // Suffix is longer than word
                if ($j === $pluralLength) {
                    break;
                }
            }
        }

        // Assume that plural and singular is identical
        return [$plural];
    }

    public function pluralize(string $singular): array
    {
        $singularRev = strrev($singular);
        $lowerSingularRev = strtolower($singularRev);
        $singularLength = \strlen($lowerSingularRev);

        // Check if the word is one which is not inflected, return early if so
        if (\in_array($lowerSingularRev, self::UNINFLECTED, true)) {
            return [$singular];
        }

        // The outer loop iterates over the entries of the singular table
        // The inner loop $j iterates over the characters of the singular suffix
        // in the singular table to compare them with the characters of the actual
        // given singular suffix
        foreach (self::SINGULAR_MAP as $map) {
            $suffix = $map[0];
            $suffixLength = $map[1];
            $j = 0;

            // Compare characters in the singular table and of the suffix of the
            // given plural one by one

            while ($suffix[$j] === $lowerSingularRev[$j]) {
                // Let $j point to the next character
                ++$j;

                // Successfully compared the last character
                // Add an entry with the plural suffix to the plural array
                if ($j === $suffixLength) {
                    // Is there any character preceding the suffix in the plural string?
                    if ($j < $singularLength) {
                        $nextIsVowel = str_contains('aeiou', $lowerSingularRev[$j]);

                        if (!$map[2] && $nextIsVowel) {
                            // suffix may not succeed a vowel but next char is one
                            break;
                        }

                        if (!$map[3] && !$nextIsVowel) {
                            // suffix may not succeed a consonant but next char is one
                            break;
                        }
                    }

                    $newBase = substr($singular, 0, $singularLength - $suffixLength);
                    $newSuffix = $map[4];

                    // Check whether the first character in the singular suffix
                    // is uppercased. If yes, uppercase the first character in
                    // the singular suffix too
                    $firstUpper = ctype_upper($singularRev[$j - 1]);

                    if (\is_array($newSuffix)) {
                        $plurals = [];

                        foreach ($newSuffix as $newSuffixEntry) {
                            $plurals[] = $newBase.($firstUpper ? ucfirst($newSuffixEntry) : $newSuffixEntry);
                        }

                        return $plurals;
                    }

                    return [$newBase.($firstUpper ? ucfirst($newSuffix) : $newSuffix)];
                }

                // Suffix is longer than word
                if ($j === $singularLength) {
                    break;
                }
            }
        }

        // Assume that plural is singular with a trailing `s`
        return [$singular.'s'];
    }
}
