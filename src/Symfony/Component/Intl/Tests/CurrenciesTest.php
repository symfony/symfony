<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Intl\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Intl\Exception\MissingResourceException;
use Symfony\Component\Intl\Util\IntlTestHelper;

#[Group('intl-data')]
class CurrenciesTest extends ResourceBundleTestCase
{
    // The below arrays document the state of the ICU data bundled with this package.

    private const CURRENCIES = [
        'ADP',
        'AED',
        'AFA',
        'AFN',
        'ALK',
        'ALL',
        'AMD',
        'ANG',
        'AOA',
        'AOK',
        'AON',
        'AOR',
        'ARA',
        'ARL',
        'ARM',
        'ARP',
        'ARS',
        'ATS',
        'AUD',
        'AWG',
        'AZM',
        'AZN',
        'BAD',
        'BAM',
        'BAN',
        'BBD',
        'BDT',
        'BEC',
        'BEF',
        'BEL',
        'BGL',
        'BGM',
        'BGN',
        'BGO',
        'BHD',
        'BIF',
        'BMD',
        'BND',
        'BOB',
        'BOL',
        'BOP',
        'BOV',
        'BRB',
        'BRC',
        'BRE',
        'BRL',
        'BRN',
        'BRR',
        'BRZ',
        'BSD',
        'BTN',
        'BUK',
        'BWP',
        'BYB',
        'BYN',
        'BYR',
        'BZD',
        'CAD',
        'CDF',
        'CHE',
        'CHF',
        'CHW',
        'CLE',
        'CLF',
        'CLP',
        'CNH',
        'CNY',
        'COP',
        'COU',
        'CRC',
        'CSD',
        'CSK',
        'CUC',
        'CUP',
        'CVE',
        'CYP',
        'CZK',
        'DDM',
        'DEM',
        'DJF',
        'DKK',
        'DOP',
        'DZD',
        'ECS',
        'ECV',
        'EEK',
        'EGP',
        'ERN',
        'ESA',
        'ESB',
        'ESP',
        'ETB',
        'EUR',
        'FIM',
        'FJD',
        'FKP',
        'FRF',
        'GBP',
        'GEK',
        'GEL',
        'GHC',
        'GHS',
        'GIP',
        'GMD',
        'GNF',
        'GNS',
        'GQE',
        'GRD',
        'GTQ',
        'GWE',
        'GWP',
        'GYD',
        'HKD',
        'HNL',
        'HRD',
        'HRK',
        'HTG',
        'HUF',
        'IDR',
        'IEP',
        'ILP',
        'ILR',
        'ILS',
        'INR',
        'IQD',
        'IRR',
        'ISJ',
        'ISK',
        'ITL',
        'JMD',
        'JOD',
        'JPY',
        'KES',
        'KGS',
        'KHR',
        'KMF',
        'KPW',
        'KRH',
        'KRO',
        'KRW',
        'KWD',
        'KYD',
        'KZT',
        'LAK',
        'LBP',
        'LKR',
        'LRD',
        'LSL',
        'LTL',
        'LTT',
        'LUC',
        'LUF',
        'LUL',
        'LVL',
        'LVR',
        'LYD',
        'MAD',
        'MAF',
        'MCF',
        'MDC',
        'MDL',
        'MGA',
        'MGF',
        'MKD',
        'MKN',
        'MLF',
        'MMK',
        'MNT',
        'MOP',
        'MRO',
        'MRU',
        'MTL',
        'MTP',
        'MUR',
        'MVP',
        'MVR',
        'MWK',
        'MXN',
        'MXP',
        'MXV',
        'MYR',
        'MZE',
        'MZM',
        'MZN',
        'NAD',
        'NGN',
        'NIC',
        'NIO',
        'NLG',
        'NOK',
        'NPR',
        'NZD',
        'OMR',
        'PAB',
        'PEI',
        'PEN',
        'PES',
        'PGK',
        'PHP',
        'PKR',
        'PLN',
        'PLZ',
        'PTE',
        'PYG',
        'QAR',
        'RHD',
        'ROL',
        'RON',
        'RSD',
        'RUB',
        'RUR',
        'RWF',
        'SAR',
        'SBD',
        'SCR',
        'SDD',
        'SDG',
        'SDP',
        'SEK',
        'SGD',
        'SHP',
        'SIT',
        'SKK',
        'SLE',
        'SLL',
        'SOS',
        'SRD',
        'SRG',
        'SSP',
        'STD',
        'STN',
        'SUR',
        'SVC',
        'SYP',
        'SZL',
        'THB',
        'TJR',
        'TJS',
        'TMM',
        'TMT',
        'TND',
        'TOP',
        'TPE',
        'TRL',
        'TRY',
        'TTD',
        'TWD',
        'TZS',
        'UAH',
        'UAK',
        'UGS',
        'UGX',
        'USD',
        'USN',
        'USS',
        'UYI',
        'UYP',
        'UYU',
        'UYW',
        'UZS',
        'VEB',
        'VED',
        'VEF',
        'VES',
        'VND',
        'VNN',
        'VUV',
        'WST',
        'XAF',
        'XCD',
        'XCG',
        'XEU',
        'XFO',
        'XFU',
        'XOF',
        'XPF',
        'XRE',
        'YDD',
        'YER',
        'YUD',
        'YUM',
        'YUN',
        'YUR',
        'ZAL',
        'ZAR',
        'ZMK',
        'ZMW',
        'ZRN',
        'ZRZ',
        'ZWD',
        'ZWG',
        'ZWL',
        'ZWR',
    ];

    private const ALPHA3_TO_NUMERIC = [
        'AFA' => 4,
        'ALK' => 8,
        'ALL' => 8,
        'DZD' => 12,
        'ADP' => 20,
        'AON' => 24,
        'AOK' => 24,
        'AZM' => 31,
        'ARA' => 32,
        'ARP' => 32,
        'ARS' => 32,
        'AUD' => 36,
        'ATS' => 40,
        'BSD' => 44,
        'BHD' => 48,
        'BDT' => 50,
        'AMD' => 51,
        'BBD' => 52,
        'BEF' => 56,
        'BMD' => 60,
        'BTN' => 64,
        'BOB' => 68,
        'BOP' => 68,
        'BAD' => 70,
        'BWP' => 72,
        'BRN' => 76,
        'BRE' => 76,
        'BRC' => 76,
        'BRB' => 76,
        'BZD' => 84,
        'SBD' => 90,
        'BND' => 96,
        'BGL' => 100,
        'MMK' => 104,
        'BUK' => 104,
        'BIF' => 108,
        'BYB' => 112,
        'KHR' => 116,
        'CAD' => 124,
        'CVE' => 132,
        'KYD' => 136,
        'LKR' => 144,
        'CLP' => 152,
        'CNY' => 156,
        'COP' => 170,
        'KMF' => 174,
        'ZRZ' => 180,
        'ZRN' => 180,
        'CRC' => 188,
        'HRK' => 191,
        'HRD' => 191,
        'CUP' => 192,
        'CYP' => 196,
        'CSK' => 200,
        'CZK' => 203,
        'DKK' => 208,
        'DOP' => 214,
        'ECS' => 218,
        'SVC' => 222,
        'GQE' => 226,
        'ETB' => 230,
        'ERN' => 232,
        'EEK' => 233,
        'FKP' => 238,
        'FJD' => 242,
        'FIM' => 246,
        'FRF' => 250,
        'DJF' => 262,
        'GEK' => 268,
        'GMD' => 270,
        'DEM' => 276,
        'DDM' => 278,
        'GHC' => 288,
        'GIP' => 292,
        'GRD' => 300,
        'GTQ' => 320,
        'GNS' => 324,
        'GNF' => 324,
        'GYD' => 328,
        'HTG' => 332,
        'HNL' => 340,
        'HKD' => 344,
        'HUF' => 348,
        'ISJ' => 352,
        'ISK' => 352,
        'INR' => 356,
        'IDR' => 360,
        'IRR' => 364,
        'IQD' => 368,
        'IEP' => 372,
        'ILP' => 376,
        'ILR' => 376,
        'ILS' => 376,
        'ITL' => 380,
        'JMD' => 388,
        'JPY' => 392,
        'KZT' => 398,
        'JOD' => 400,
        'KES' => 404,
        'KPW' => 408,
        'KRW' => 410,
        'KWD' => 414,
        'KGS' => 417,
        'LAK' => 418,
        'LBP' => 422,
        'LSL' => 426,
        'LVR' => 428,
        'LVL' => 428,
        'LRD' => 430,
        'LYD' => 434,
        'LTL' => 440,
        'LTT' => 440,
        'LUF' => 442,
        'MOP' => 446,
        'MGF' => 450,
        'MWK' => 454,
        'MYR' => 458,
        'MVR' => 462,
        'MLF' => 466,
        'MTL' => 470,
        'MTP' => 470,
        'MRO' => 478,
        'MUR' => 480,
        'MXP' => 484,
        'MXN' => 484,
        'MNT' => 496,
        'MDL' => 498,
        'MAD' => 504,
        'MZE' => 508,
        'MZM' => 508,
        'OMR' => 512,
        'NAD' => 516,
        'NPR' => 524,
        'NLG' => 528,
        'ANG' => 532,
        'XCG' => 532,
        'AWG' => 533,
        'VUV' => 548,
        'NZD' => 554,
        'NIC' => 558,
        'NIO' => 558,
        'NGN' => 566,
        'NOK' => 578,
        'PKR' => 586,
        'PAB' => 590,
        'PGK' => 598,
        'PYG' => 600,
        'PEI' => 604,
        'PES' => 604,
        'PEN' => 604,
        'PHP' => 608,
        'PLZ' => 616,
        'PTE' => 620,
        'GWP' => 624,
        'GWE' => 624,
        'TPE' => 626,
        'QAR' => 634,
        'ROL' => 642,
        'RUB' => 643,
        'RWF' => 646,
        'SHP' => 654,
        'STD' => 678,
        'SAR' => 682,
        'SCR' => 690,
        'SLL' => 694,
        'SGD' => 702,
        'SKK' => 703,
        'VND' => 704,
        'SIT' => 705,
        'SOS' => 706,
        'ZAR' => 710,
        'ZWD' => 716,
        'RHD' => 716,
        'YDD' => 720,
        'ESP' => 724,
        'SSP' => 728,
        'SDD' => 736,
        'SDP' => 736,
        'SRG' => 740,
        'SZL' => 748,
        'SEK' => 752,
        'CHF' => 756,
        'SYP' => 760,
        'TJR' => 762,
        'THB' => 764,
        'TOP' => 776,
        'TTD' => 780,
        'AED' => 784,
        'TND' => 788,
        'TRL' => 792,
        'TMM' => 795,
        'UGX' => 800,
        'UGS' => 800,
        'UAK' => 804,
        'MKD' => 807,
        'RUR' => 810,
        'SUR' => 810,
        'EGP' => 818,
        'GBP' => 826,
        'TZS' => 834,
        'USD' => 840,
        'UYP' => 858,
        'UYU' => 858,
        'UZS' => 860,
        'VEB' => 862,
        'WST' => 882,
        'YER' => 886,
        'YUN' => 890,
        'YUD' => 890,
        'YUM' => 891,
        'CSD' => 891,
        'ZMK' => 894,
        'TWD' => 901,
        'ZWG' => 924,
        'SLE' => 925,
        'VED' => 926,
        'UYW' => 927,
        'VES' => 928,
        'MRU' => 929,
        'STN' => 930,
        'CUC' => 931,
        'ZWL' => 932,
        'BYN' => 933,
        'TMT' => 934,
        'ZWR' => 935,
        'GHS' => 936,
        'VEF' => 937,
        'SDG' => 938,
        'UYI' => 940,
        'RSD' => 941,
        'MZN' => 943,
        'AZN' => 944,
        'RON' => 946,
        'CHE' => 947,
        'CHW' => 948,
        'TRY' => 949,
        'XAF' => 950,
        'XCD' => 951,
        'XOF' => 952,
        'XPF' => 953,
        'XEU' => 954,
        'ZMW' => 967,
        'SRD' => 968,
        'MGA' => 969,
        'COU' => 970,
        'AFN' => 971,
        'TJS' => 972,
        'AOA' => 973,
        'BYR' => 974,
        'BGN' => 975,
        'CDF' => 976,
        'BAM' => 977,
        'EUR' => 978,
        'MXV' => 979,
        'UAH' => 980,
        'GEL' => 981,
        'AOR' => 982,
        'ECV' => 983,
        'BOV' => 984,
        'PLN' => 985,
        'BRL' => 986,
        'BRR' => 987,
        'LUL' => 988,
        'LUC' => 989,
        'CLF' => 990,
        'ZAL' => 991,
        'BEL' => 992,
        'BEC' => 993,
        'ESB' => 995,
        'ESA' => 996,
        'USN' => 997,
        'USS' => 998,
    ];

    public function testGetCurrencyCodes()
    {
        $this->assertSame(self::CURRENCIES, Currencies::getCurrencyCodes());
    }

    #[DataProvider('provideLocales')]
    public function testGetNames($displayLocale)
    {
        if ('en' !== $displayLocale) {
            IntlTestHelper::requireFullIntl($this);
        }

        $names = Currencies::getNames($displayLocale);

        $keys = array_keys($names);

        sort($keys);

        $this->assertSame(self::CURRENCIES, $keys);

        // Names should be sorted
        $sortedNames = $names;
        $collator = new \Collator($displayLocale);
        $collator->asort($names);

        $this->assertSame($sortedNames, $names);
    }

    public function testGetNamesDefaultLocale()
    {
        IntlTestHelper::requireFullIntl($this);

        \Locale::setDefault('de_AT');

        $this->assertSame(Currencies::getNames('de_AT'), Currencies::getNames());
    }

    #[DataProvider('provideLocaleAliases')]
    public function testGetNamesSupportsAliases($alias, $ofLocale)
    {
        if ('en' !== $ofLocale) {
            IntlTestHelper::requireFullIntl($this);
        }

        // Can't use assertSame(), because some aliases contain scripts with
        // different collation (=order of output) than their aliased locale
        // e.g. sr_Latn_ME => sr_ME
        $this->assertEquals(Currencies::getNames($ofLocale), Currencies::getNames($alias));
    }

    #[DataProvider('provideLocales')]
    public function testGetName($displayLocale)
    {
        if ('en' !== $displayLocale) {
            IntlTestHelper::requireFullIntl($this);
        }

        $expected = Currencies::getNames($displayLocale);
        $actual = [];

        foreach ($expected as $currency => $name) {
            $actual[$currency] = Currencies::getName($currency, $displayLocale);
        }

        $this->assertSame($expected, $actual);
    }

    public function testGetNameDefaultLocale()
    {
        IntlTestHelper::requireFullIntl($this);

        \Locale::setDefault('de_AT');

        $expected = Currencies::getNames('de_AT');
        $actual = [];

        foreach ($expected as $currency => $name) {
            $actual[$currency] = Currencies::getName($currency);
        }

        $this->assertSame($expected, $actual);
    }

    #[DataProvider('provideLocales')]
    public function testGetSymbol($displayLocale)
    {
        $currencies = Currencies::getCurrencyCodes();

        foreach ($currencies as $currency) {
            $this->assertGreaterThan(0, mb_strlen(Currencies::getSymbol($currency, $displayLocale)));
        }
    }

    public static function provideCurrencies()
    {
        return \array_map(
            static fn ($currency) => [$currency],
            self::CURRENCIES
        );
    }

    #[DataProvider('provideCurrencyRoundingMetadata')]
    public function testCurrencyRoundingMetadata(string $currency, int $digits, int $increment, int $cashDigits, int $cashIncrement)
    {
        $this->assertSame($digits, Currencies::getFractionDigits($currency));
        $this->assertSame($increment, Currencies::getRoundingIncrement($currency));
        $this->assertSame($cashDigits, Currencies::getCashFractionDigits($currency));
        $this->assertSame($cashIncrement, Currencies::getCashRoundingIncrement($currency));
    }

    public static function provideCurrencyRoundingMetadata(): iterable
    {
        yield 'default metadata' => ['USD', 2, 0, 2, 0];
        yield 'unknown currency' => ['ZZZ', 2, 0, 2, 0];
        yield 'no fractional digits' => ['JPY', 0, 0, 0, 0];
        yield 'three fractional digits' => ['KWD', 3, 0, 3, 0];
        yield 'cash rounding' => ['CHF', 2, 0, 2, 5];
        yield 'different cash precision' => ['TWD', 2, 0, 0, 0];
    }

    #[DataProvider('provideCurrencies')]
    public function testGetFractionDigits($currency)
    {
        // ensure each currency code has a corresponding fraction digit
        Currencies::getFractionDigits($currency);

        $this->addToAssertionCount(1);
    }

    #[DataProvider('provideCurrencies')]
    public function testGetRoundingIncrement($currency)
    {
        $this->assertIsNumeric(Currencies::getRoundingIncrement($currency));
    }

    public static function provideCurrenciesWithNumericEquivalent()
    {
        return \array_map(
            static fn ($value) => [$value],
            array_keys(self::ALPHA3_TO_NUMERIC)
        );
    }

    #[DataProvider('provideCurrenciesWithNumericEquivalent')]
    public function testGetNumericCode($currency)
    {
        $this->assertSame(self::ALPHA3_TO_NUMERIC[$currency], Currencies::getNumericCode($currency));
    }

    public static function provideCurrenciesWithoutNumericEquivalent()
    {
        return \array_map(
            static fn ($value) => [$value],
            array_diff(self::CURRENCIES, array_keys(self::ALPHA3_TO_NUMERIC))
        );
    }

    #[DataProvider('provideCurrenciesWithoutNumericEquivalent')]
    public function testGetNumericCodeFailsIfNoNumericEquivalent($currency)
    {
        $this->expectException(MissingResourceException::class);
        Currencies::getNumericCode($currency);
    }

    public static function provideValidNumericCodes()
    {
        $numericToAlpha3 = self::getNumericToAlpha3Mapping();

        return \array_map(
            static fn ($numeric, $alpha3) => [$numeric, $alpha3],
            array_keys($numericToAlpha3),
            $numericToAlpha3
        );
    }

    #[DataProvider('provideValidNumericCodes')]
    public function testForNumericCode($numeric, $expected)
    {
        $actual = Currencies::forNumericCode($numeric);

        // Make sure that a different array order doesn't break the test
        sort($actual);
        sort($expected);

        $this->assertSame($expected, $actual);
    }

    public static function provideInvalidNumericCodes()
    {
        $validNumericCodes = array_keys(self::getNumericToAlpha3Mapping());
        $invalidNumericCodes = array_diff(range(0, 1000), $validNumericCodes);

        return \array_map(
            static fn ($value) => [$value],
            $invalidNumericCodes
        );
    }

    #[DataProvider('provideInvalidNumericCodes')]
    public function testForNumericCodeFailsIfInvalidNumericCode($currency)
    {
        $this->expectException(MissingResourceException::class);
        Currencies::forNumericCode($currency);
    }

    public function testGetNameWithInvalidCurrencyCode()
    {
        $this->expectException(MissingResourceException::class);
        Currencies::getName('foo');
    }

    public function testGetSymbolAndNameOfLocalizedSymbols()
    {
        $this->assertSame('ARS', Currencies::getSymbol('ARS', 'en'));
        $this->assertSame('$AR', Currencies::getSymbol('ARS', 'fr'));
        $this->assertSame('peso argentin', Currencies::getName('ARS', 'fr'));
        $this->assertSame('A$', Currencies::getSymbol('AUD', 'en'));
        $this->assertSame('$AU', Currencies::getSymbol('AUD', 'fr'));
        $this->assertSame("\$\u{A0}AU", Currencies::getSymbol('AUD', 'fr_CA'));
        $this->assertSame('dollar australien', Currencies::getName('AUD', 'fr_CA'));
    }

    public function testExists()
    {
        $this->assertTrue(Currencies::exists('EUR'));
        $this->assertFalse(Currencies::exists('XXX'));
    }

    private static function getNumericToAlpha3Mapping()
    {
        $numericToAlpha3 = [];

        foreach (self::ALPHA3_TO_NUMERIC as $alpha3 => $numeric) {
            if (!isset($numericToAlpha3[$numeric])) {
                $numericToAlpha3[$numeric] = [];
            }

            $numericToAlpha3[$numeric][] = $alpha3;
        }

        return $numericToAlpha3;
    }

    public function testBefCurrencyNoLongerExistIn2025()
    {
        $this->assertFalse(Currencies::isValidInAnyCountry('BEF', true, true, new \DateTimeImmutable('2025-01-01', new \DateTimeZone('Etc/UTC'))));
    }

    public function testUsdCurrencyExistsInAtLeastOneCountryIn2025()
    {
        $this->assertTrue(Currencies::isValidInAnyCountry('USD', true, true, new \DateTimeImmutable('2025-01-01', new \DateTimeZone('Etc/UTC'))));
    }

    public function testCheCurrencyIsNotRecognizedLegallyAnywhere()
    {
        $this->assertTrue(Currencies::isValidInAnyCountry('CHE', null, null));
    }

    public function testEsbCurrencyIsNotLegalTenderSomewhere()
    {
        $this->assertFalse(Currencies::isValidInAnyCountry('ESB', true, null));
    }

    /**
     * USS is only described by an expiry date: it has a "to" but no "from".
     * Such a currency is not undated, so its expiry must still be honored.
     */
    public function testUssCurrencyIsExpiredAfterItsEndDate()
    {
        $this->assertFalse(Currencies::isValidInAnyCountry('USS', null, true, new \DateTimeImmutable('2025-01-01', new \DateTimeZone('Etc/UTC'))));
    }

    public function testUssCurrencyIsActiveBeforeItsEndDate()
    {
        $this->assertTrue(Currencies::isValidInAnyCountry('USS', null, true, new \DateTimeImmutable('2010-01-01', new \DateTimeZone('Etc/UTC'))));
    }

    public function testUssCurrencyIsReportedAsInactiveAfterItsEndDate()
    {
        $this->assertTrue(Currencies::isValidInAnyCountry('USS', null, false, new \DateTimeImmutable('2025-01-01', new \DateTimeZone('Etc/UTC'))));
    }

    public function testExpiredUndatedStartCurrenciesAreExcludedFromTheirCountry()
    {
        $this->assertNotContains('USS', Currencies::forCountry('US', null, true, new \DateTimeImmutable('2025-01-01', new \DateTimeZone('Etc/UTC'))));
    }

    public function testCurrenciesOfSwitzerlandIn2025()
    {
        $this->assertSame(['CHF'], Currencies::forCountry('CH', true, true, new \DateTimeImmutable('2025-01-01', new \DateTimeZone('Etc/UTC'))));
    }

    public function testBefCurrencyExistedLegallyInTheHistory()
    {
        $this->assertContains('BEF', Currencies::forCountry('BE', true, null));
    }

    public function testBefCurrencyWasValidIn2001InBelgium()
    {
        $this->assertTrue(Currencies::isValidInCountry('BE', 'BEF', true, true, new \DateTimeImmutable('2001-01-01', new \DateTimeZone('Etc/UTC'))));
    }

    public function testEurCurrencyIsValidIn2025InFrance()
    {
        $this->assertTrue(Currencies::isValidInCountry('FR', 'EUR', true, true, new \DateTimeImmutable('2025-01-01', new \DateTimeZone('Etc/UTC'))));
    }

    public function testCheCurrencyIsValidInSwitzerland()
    {
        $this->assertTrue(Currencies::isValidInCountry('CH', 'CHE', false, null));
    }

    public function testInactiveCurrenciesOfFranceIn2025()
    {
        $this->assertSame(['FRF'], Currencies::forCountry('FR', null, false, new \DateTimeImmutable('2025-01-01', new \DateTimeZone('Etc/UTC'))));
    }

    public function testCurrencyUsedInACountryDuringSeveralPeriods()
    {
        $utc = new \DateTimeZone('Etc/UTC');

        $this->assertSame(['XOF'], Currencies::forCountry('ML', true, true, new \DateTimeImmutable('2025-01-01', $utc)));
        $this->assertSame(['MLF'], Currencies::forCountry('ML', true, true, new \DateTimeImmutable('1970-01-01', $utc)));
        $this->assertSame(['XOF'], Currencies::forCountry('ML', true, true, new \DateTimeImmutable('1960-01-01', $utc)));

        $this->assertTrue(Currencies::isValidInCountry('PS', 'JOD', true, true, new \DateTimeImmutable('2025-01-01', $utc)));
        $this->assertFalse(Currencies::isValidInCountry('PS', 'JOD', true, true, new \DateTimeImmutable('1980-01-01', $utc)));
        $this->assertTrue(Currencies::isValidInCountry('PS', 'JOD', true, true, new \DateTimeImmutable('1960-01-01', $utc)));
    }

    public function testUsdCurrencyDoesNotExistInFranceIn2025()
    {
        $this->assertFalse(Currencies::isValidInCountry('FR', 'USD', true, null, new \DateTimeImmutable('2025-01-01', new \DateTimeZone('Etc/UTC'))));
    }

    public function testChfCurrencyNotConsideredLegalTender()
    {
        $this->assertFalse(Currencies::isValidInCountry('CH', 'CHF', false, null));
    }

    public function testCheCurrencyIncluded()
    {
        $this->assertTrue(Currencies::isValidInCountry('CH', 'CHE', false, true, new \DateTimeImmutable('today', new \DateTimeZone('Etc/UTC')), true));
    }

    public function testCheCurrencyExcluded()
    {
        $this->assertFalse(Currencies::isValidInCountry('CH', 'CHE', false, true, new \DateTimeImmutable('today', new \DateTimeZone('Etc/UTC')), false));
    }

    /**
     * Special case because the official dataset contains XXX to indicate that Antartica has no currency, but it is
     * excluded from the generated data on purpose.
     */
    public function testAntarticaHasNoCurrenciesIn2025()
    {
        $this->assertSame([], Currencies::forCountry('AQ', null, true, new \DateTimeImmutable('2025-01-01', new \DateTimeZone('Etc/UTC'))));
    }

    public function testIsValidInCountryWithUnknownCurrencyThrowsException()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The currency UNKNOWN-CURRENCY-FROM-ISO-4217 does not exist.');

        Currencies::isValidInCountry('CH', 'UNKNOWN-CURRENCY-FROM-ISO-4217');
    }

    public function testIsValidInAnyCountryWithUnknownCurrencyThrowsException()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The currency UNKNOWN-CURRENCY-FROM-ISO-4217 does not exist.');

        Currencies::isValidInAnyCountry('UNKNOWN-CURRENCY-FROM-ISO-4217');
    }
}
