<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Jira\Tests;

use Psr\Log\AbstractLogger;

/**
 * @author https://github.com/kevinonthebit
 */
final class TestLogger extends AbstractLogger
{
    public array $logs = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->logs[] = [$level, $message];
    }
}
