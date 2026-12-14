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

#[Map(target: BankAccount::class)]
class BankAccountInput
{
    public function __construct(
        public string $iban = '',
        public string $bic = '',
        public string $holder = '',
    ) {
    }
}
