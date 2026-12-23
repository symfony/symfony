<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Command\SecretsSetCommand;
use Symfony\Bundle\FrameworkBundle\Secrets\AbstractVault;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;

class SecretsSetCommandTest extends TestCase
{
    public function testExecuteWhenLocalVaultIsDisabled()
    {
        $vault = $this->createMock(AbstractVault::class);
        $vault->expects($this->once())->method('seal')->with('SECRET');

        $tester = new CommandTester(new SecretsSetCommand($vault));

        $this->assertSame(0, $tester->execute(['name' => 'SECRET', '--random' => '16']));
    }

    #[DataProvider('provideCompletionSuggestions')]
    public function testComplete(array $input, array $expectedSuggestions)
    {
        $vault = $this->createStub(AbstractVault::class);
        $vault->method('list')->willReturn(['SECRET' => null, 'OTHER_SECRET' => null]);
        $localVault = $this->createStub(AbstractVault::class);
        $command = new SecretsSetCommand($vault, $localVault);
        $tester = new CommandCompletionTester($command);
        $suggestions = $tester->complete($input);
        $this->assertSame($expectedSuggestions, $suggestions);
    }

    public static function provideCompletionSuggestions(): iterable
    {
        yield 'name' => [[''], ['SECRET', 'OTHER_SECRET']];
        yield '--local name (with local vault)' => [['--local', ''], ['SECRET', 'OTHER_SECRET']];
    }

    #[RequiresMethod(CompletionSuggestions::class, 'suggestPaths')]
    public function testCompleteFile()
    {
        $command = new SecretsSetCommand($this->createStub(AbstractVault::class), $this->createStub(AbstractVault::class));
        $input = CompletionInput::fromTokens(['secrets:set', 'SECRET'], 2);
        $input->bind($command->getDefinition());
        $command->complete($input, $suggestions = new CompletionSuggestions());

        $this->assertSame('paths', $suggestions->getPathSuggestion());
    }
}
