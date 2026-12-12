<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap;

use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\TargetClass;

#[Map(BankAccountView::class)]
class BankAccount
{
    #[Map(null, null, null, [self::class, 'mask'])]
    public string $iban = '';

    #[Map(null, 'bic', null, 'strtoupper')]
    public string $bic = '';

    #[Map(null, null, new TargetClass(BankAccountView::class), 'strtoupper')]
    public string $holder = '';

    public static function mask(string $iban): string
    {
        return str_repeat('*', max(0, \strlen($iban) - 4)).substr($iban, -4);
    }
}
