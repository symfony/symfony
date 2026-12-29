<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\Completion;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Input\InputOption;

class CompletionSuggestionsTest extends TestCase
{
    public function testHiddenOptionIsSkipped()
    {
        $suggestions = new CompletionSuggestions();
        $suggestions->suggestOption(new InputOption('hidden', null, InputOption::HIDDEN));

        $this->assertSame([], $suggestions->getOptionSuggestions());
    }

    public function testHiddenOptionWithRequiredValueIsSkippedInAList()
    {
        $suggestions = new CompletionSuggestions();
        $first = new InputOption('first');
        $last = new InputOption('last');
        $suggestions->suggestOptions([$first, new InputOption('hidden', null, InputOption::HIDDEN | InputOption::VALUE_REQUIRED), $last]);

        $this->assertSame([$first, $last], $suggestions->getOptionSuggestions());
    }

    public function testAddingOnlyHiddenOptionsPreservesEarlierSuggestions()
    {
        $suggestions = new CompletionSuggestions();
        $suggestions->suggestOption($visible = new InputOption('visible'));
        $suggestions->suggestOptions([new InputOption('hidden', null, InputOption::HIDDEN)]);

        $this->assertSame([$visible], $suggestions->getOptionSuggestions());
    }

    public function testNoPathSuggestionByDefault()
    {
        $this->assertNull((new CompletionSuggestions())->getPathSuggestion());
    }

    public function testSuggestPaths()
    {
        $suggestions = new CompletionSuggestions();

        $this->assertSame($suggestions, $suggestions->suggestPaths());
        $this->assertSame('paths', $suggestions->getPathSuggestion());
    }

    public function testSuggestDirectories()
    {
        $suggestions = new CompletionSuggestions();

        $this->assertSame($suggestions, $suggestions->suggestDirectories());
        $this->assertSame('directories', $suggestions->getPathSuggestion());
    }

    public function testPathsIncludeDirectories()
    {
        $this->assertSame('paths', (new CompletionSuggestions())->suggestDirectories()->suggestPaths()->getPathSuggestion());
        $this->assertSame('paths', (new CompletionSuggestions())->suggestPaths()->suggestDirectories()->getPathSuggestion());
    }

    public function testPathExtensions()
    {
        $suggestions = new CompletionSuggestions();
        $suggestions->suggestDirectories()->suggestPaths('html.twig')->suggestPaths('tpl', 'html.twig');

        $this->assertSame('paths', $suggestions->getPathSuggestion());
        $this->assertSame(['html.twig', 'tpl'], $suggestions->getPathExtensions());
        $this->assertSame([], $suggestions->suggestPaths()->suggestPaths('txt')->getPathExtensions());
    }

    #[DataProvider('provideInvalidExtensions')]
    public function testInvalidExtension(string $extension)
    {
        $this->expectException(InvalidArgumentException::class);

        (new CompletionSuggestions())->suggestPaths('twig', $extension);
    }

    public static function provideInvalidExtensions(): iterable
    {
        yield [''];
        yield ['*.twig'];
        yield ['.twig'];
        yield ['twig|yaml'];
        yield ["twig\n"];
    }
}
