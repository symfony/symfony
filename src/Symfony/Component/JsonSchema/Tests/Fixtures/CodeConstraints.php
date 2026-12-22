<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonSchema\Tests\Fixtures;

use Symfony\Component\Validator\Constraints as Assert;

class CodeConstraints
{
    #[Assert\Country]
    public string $country;

    #[Assert\Country(alpha3: true)]
    public ?string $country3 = null;

    #[Assert\Language]
    public string $language;

    #[Assert\Language(alpha3: true)]
    public string $language3;

    #[Assert\Currency]
    public string $currency;

    #[Assert\Cidr(version: Assert\Ip::V4)]
    public string $ipv4Network;

    #[Assert\Cidr]
    public string $network;

    #[Assert\Cidr(normalizer: 'trim')]
    public string $normalizedNetwork;

    #[Assert\Week]
    public string $week;
}
