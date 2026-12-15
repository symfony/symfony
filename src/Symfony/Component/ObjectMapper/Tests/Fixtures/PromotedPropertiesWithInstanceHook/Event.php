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

class Event
{
    public \DateTimeImmutable $startsAt;
    public string $title = '';

    public function __construct(string $startsAt)
    {
        $this->startsAt = new \DateTimeImmutable($startsAt);
    }

    public static function create(): self
    {
        return new self('2026-01-01');
    }
}
