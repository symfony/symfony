<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */
namespace Symfony\Component\Console\Tests\Fixtures;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

class MethodBasedParentTestCommand extends MethodBasedTestCommand
{
    public function parentCmd(OutputInterface $o): int
    {
        return Command::SUCCESS;
    }
}

class InheritedMethodBasedTestCommand extends MethodBasedParentTestCommand
{
    use MethodBasedTestCommandTrait;
}
