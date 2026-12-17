<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\PromotedPropertiesWithInstanceHook;

class Profile
{
    public string $fullName = '';
    public string $nickname = 'none';

    public function __construct(string $fullName = '', ?string $nickname = null)
    {
        $this->fullName = $fullName;
        $this->nickname = $nickname ?? 'none';
    }

    public static function create(): self
    {
        return new self('unknown');
    }
}
