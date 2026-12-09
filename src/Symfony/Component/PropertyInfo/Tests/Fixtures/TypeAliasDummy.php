<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\PropertyInfo\Tests\Fixtures;

class TypeAliasDummy
{
    /**
     * @var Email
     */
    public $email;

    /**
     * @var list<Email>
     */
    public $emails;

    /**
     * @param Email $email
     */
    public function __construct($email)
    {
        $this->email = $email;
    }
}
