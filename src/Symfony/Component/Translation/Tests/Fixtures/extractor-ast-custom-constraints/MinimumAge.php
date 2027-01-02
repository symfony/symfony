<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Regex;

class MinimumAge extends Constraint
{
    public string $message = 'default message of a property';
    public string $futureDateMessage = 'default message of another property';
    public ?string $nullMessage = null;
    public string $mode = 'not a message';

    public function __construct(
        public string $limitMessage = 'default message of a promoted property',
        ?string $customMessage = 'default message of an argument',
        public string $unit = 'not a message',
    ) {
    }

    public function format(string $message = 'not a default message'): void
    {
    }
}

class Nickname extends Regex
{
    public ?string $message = 'default message that replaces the one of the parent constraint';
}

class Reminder
{
    public string $message = 'message of a class that is not a constraint';
}
