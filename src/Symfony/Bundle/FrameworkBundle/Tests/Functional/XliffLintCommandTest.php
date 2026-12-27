<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

#[Group('functional')]
class XliffLintCommandTest extends AbstractWebTestCase
{
    public function testLintFilesOfABundle()
    {
        $application = new Application(static::createKernel(['test_case' => 'TransDebug', 'root_config' => 'config.yml']));
        $tester = new CommandTester($application->find('lint:xliff'));

        $this->assertSame(0, $tester->execute(['filename' => ['@FrameworkBundle/Tests/DependencyInjection/translations']], ['decorated' => false]));
        $this->assertStringContainsString('[OK] All 1 XLIFF files contain valid syntax.', $tester->getDisplay());
    }
}
