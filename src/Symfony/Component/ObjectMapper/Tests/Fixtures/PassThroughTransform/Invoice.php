<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\PassThroughTransform;

class Invoice
{
    public string $number = '';
    public bool $paid = false;

    private function __construct()
    {
    }

    public static function prepare(self $invoice): self
    {
        return $invoice;
    }
}
