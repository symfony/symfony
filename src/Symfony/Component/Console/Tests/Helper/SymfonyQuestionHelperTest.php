<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\Helper;

use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Helper\FormatterHelper;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\SymfonyQuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;

#[Group('tty')]
class SymfonyQuestionHelperTest extends AbstractQuestionHelperTestCase
{
    public function testAskChoice()
    {
        $questionHelper = new SymfonyQuestionHelper();

        $helperSet = new HelperSet([new FormatterHelper()]);
        $questionHelper->setHelperSet($helperSet);

        $heroes = ['Superman', 'Batman', 'Spiderman'];

        $inputStream = $this->getInputStream("\n1\n  1  \nFabien\n1\nFabien\n1\n0,2\n 0 , 2  \n\n\n");

        $question = new ChoiceQuestion('What is your favorite superhero?', $heroes, '2');
        $question->setMaxAttempts(1);
        // first answer is an empty answer, we're supposed to receive the default value
        $this->assertEquals('Spiderman', $questionHelper->ask($this->createStreamableInputInterfaceMock($inputStream), $output = $this->createOutputInterface(), $question));
        $this->assertOutputContains('What is your favorite superhero? [Spiderman]', $output);

        $question = new ChoiceQuestion('What is your favorite superhero?', $heroes);
        $question->setMaxAttempts(1);
        $this->assertEquals('Batman', $questionHelper->ask($this->createStreamableInputInterfaceMock($inputStream), $this->createOutputInterface(), $question));
        $this->assertEquals('Batman', $questionHelper->ask($this->createStreamableInputInterfaceMock($inputStream), $this->createOutputInterface(), $question));

        $question = new ChoiceQuestion('What is your favorite superhero?', $heroes);
        $question->setErrorMessage('Input "%s" is not a superhero!');
        $question->setMaxAttempts(2);
        $this->assertEquals('Batman', $questionHelper->ask($this->createStreamableInputInterfaceMock($inputStream), $output = $this->createOutputInterface(), $question));
        $this->assertOutputContains('Input "Fabien" is not a superhero!', $output);

        try {
            $question = new ChoiceQuestion('What is your favorite superhero?', $heroes, '1');
            $question->setMaxAttempts(1);
            $questionHelper->ask($this->createStreamableInputInterfaceMock($inputStream), $output = $this->createOutputInterface(), $question);
            $this->fail();
        } catch (\InvalidArgumentException $e) {
            $this->assertEquals('Value "Fabien" is invalid', $e->getMessage());
        }

        $question = new ChoiceQuestion('What is your favorite superhero?', $heroes, null);
        $question->setMaxAttempts(1);
        $question->setMultiselect(true);

        $this->assertEquals(['Batman'], $questionHelper->ask($this->createStreamableInputInterfaceMock($inputStream), $this->createOutputInterface(), $question));
        $this->assertEquals(['Superman', 'Spiderman'], $questionHelper->ask($this->createStreamableInputInterfaceMock($inputStream), $this->createOutputInterface(), $question));
        $this->assertEquals(['Superman', 'Spiderman'], $questionHelper->ask($this->createStreamableInputInterfaceMock($inputStream), $this->createOutputInterface(), $question));

        $question = new ChoiceQuestion('What is your favorite superhero?', $heroes, '0,1');
        $question->setMaxAttempts(1);
        $question->setMultiselect(true);

        $this->assertEquals(['Superman', 'Batman'], $questionHelper->ask($this->createStreamableInputInterfaceMock($inputStream), $output = $this->createOutputInterface(), $question));
        $this->assertOutputContains('What is your favorite superhero? [Superman, Batman]', $output);

        $question = new ChoiceQuestion('What is your favorite superhero?', $heroes, ' 0 , 1 ');
        $question->setMaxAttempts(1);
        $question->setMultiselect(true);

        $this->assertEquals(['Superman', 'Batman'], $questionHelper->ask($this->createStreamableInputInterfaceMock($inputStream), $output = $this->createOutputInterface(), $question));
        $this->assertOutputContains('What is your favorite superhero? [Superman, Batman]', $output);
    }

    public function testAskChoiceWithChoiceValueAsDefault()
    {
        $questionHelper = new SymfonyQuestionHelper();
        $helperSet = new HelperSet([new FormatterHelper()]);
        $questionHelper->setHelperSet($helperSet);
        $question = new ChoiceQuestion('What is your favorite superhero?', ['Superman', 'Batman', 'Spiderman'], 'Batman');
        $question->setMaxAttempts(1);

        $this->assertSame('Batman', $questionHelper->ask($this->createStreamableInputInterfaceMock($this->getInputStream("Batman\n")), $output = $this->createOutputInterface(), $question));
        $this->assertOutputContains('What is your favorite superhero? [Batman]', $output);
    }

    public function testAskChoiceWithChoiceValueThatIsAlsoAKeyAsDefault()
    {
        $questionHelper = new SymfonyQuestionHelper();
        $question = new ChoiceQuestion('How many workers?', [1, 2, 4, 8], 2);
        $question->setMaxAttempts(1);

        $this->assertSame(2, $questionHelper->ask($this->createStreamableInputInterfaceMock($this->getInputStream("\n")), $output = $this->createOutputInterface(), $question));
        $this->assertOutputContains('How many workers? [2]', $output);
    }

    public function testAskMultiselectChoiceWithChoiceValuesAsDefault()
    {
        $questionHelper = new SymfonyQuestionHelper();
        $helperSet = new HelperSet([new FormatterHelper()]);
        $questionHelper->setHelperSet($helperSet);
        $question = new ChoiceQuestion('What is your favorite superhero?', ['Superman', 'Batman', 'Spiderman'], 'Superman, Spiderman');
        $question->setMaxAttempts(1);
        $question->setMultiselect(true);

        $this->assertSame(['Superman', 'Spiderman'], $questionHelper->ask($this->createStreamableInputInterfaceMock($this->getInputStream("\n")), $output = $this->createOutputInterface(), $question));
        $this->assertOutputContains('What is your favorite superhero? [Superman, Spiderman]', $output);
    }

    public function testAskChoiceDefaultRendersFormatterTagsInsteadOfEscapingThem()
    {
        $questionHelper = new SymfonyQuestionHelper();
        $helperSet = new HelperSet([new FormatterHelper()]);
        $questionHelper->setHelperSet($helperSet);

        $choices = ['<comment>Add new tag</comment>', 'hello', 'world'];
        $question = new ChoiceQuestion('Select a tag', $choices, 0);
        $question->setMaxAttempts(1);

        $this->assertSame($choices[0], $questionHelper->ask(
            $this->createStreamableInputInterfaceMock($this->getInputStream("\n")),
            $output = $this->createOutputInterface(),
            $question
        ));
        // The default value in the brackets must match how the same choice is rendered
        // in the choices list below, instead of leaking its raw formatter markup.
        $this->assertOutputContains('Select a tag [Add new tag]:', $output);
        $this->assertOutputNotContains('[<comment>Add new tag</comment>]', $output);
    }

    public function testAskMultiselectChoiceDefaultRendersFormatterTagsInsteadOfEscapingThem()
    {
        $questionHelper = new SymfonyQuestionHelper();
        $helperSet = new HelperSet([new FormatterHelper()]);
        $questionHelper->setHelperSet($helperSet);

        $choices = ['<comment>Add new tag</comment>', 'hello', 'world'];
        $question = new ChoiceQuestion('Select tags', $choices, '0,1');
        $question->setMultiselect(true);
        $question->setMaxAttempts(1);

        $questionHelper->ask(
            $this->createStreamableInputInterfaceMock($this->getInputStream("\n")),
            $output = $this->createOutputInterface(),
            $question
        );
        $this->assertOutputContains('Select tags [Add new tag, hello]:', $output);
        $this->assertOutputNotContains('[<comment>Add new tag</comment>, hello]', $output);
    }

    public function testAskChoiceDefaultWithATrailingBackslash()
    {
        $question = new ChoiceQuestion('Which drive?', ['C:\\', 'D:\\'], 0);
        (new SymfonyQuestionHelper())->ask($this->createStreamableInputInterfaceMock($this->getInputStream("\n")), $output = $this->createOutputInterface(), $question);

        $this->assertOutputContains('Which drive? [C:\]:', $output);
    }

    public function testAskMultiselectChoiceDefaultWithATrailingBackslash()
    {
        $question = new ChoiceQuestion('Which drives?', ['C:\\', 'D:\\'], '0,1');
        $question->setMultiselect(true);
        (new SymfonyQuestionHelper())->ask($this->createStreamableInputInterfaceMock($this->getInputStream("\n")), $output = $this->createOutputInterface(), $question);

        $this->assertOutputContains('Which drives? [C:\, D:\]:', $output);
    }

    public function testAskReturnsNullIfValidatorAllowsIt()
    {
        $questionHelper = new SymfonyQuestionHelper();
        $question = new Question('What is your favorite superhero?');
        $question->setValidator(static fn ($value) => $value);
        $input = $this->createStreamableInputInterfaceMock($this->getInputStream("\n"));
        $this->assertNull($questionHelper->ask($input, $this->createOutputInterface(), $question));
    }

    public function testAskEscapeDefaultValue()
    {
        $helper = new SymfonyQuestionHelper();
        $input = $this->createStreamableInputInterfaceMock($this->getInputStream('\\'));
        $helper->ask($input, $output = $this->createOutputInterface(), new Question('Can I have a backslash?', '\\'));

        $this->assertOutputContains('Can I have a backslash? [\]', $output);
    }

    public function testAskEscapeAndFormatLabel()
    {
        $helper = new SymfonyQuestionHelper();
        $input = $this->createStreamableInputInterfaceMock($this->getInputStream('Foo\\Bar'));
        $helper->ask($input, $output = $this->createOutputInterface(), new Question('Do you want to use Foo\\Bar <comment>or</comment> Foo\\Baz\\?', 'Foo\\Baz'));

        $this->assertOutputContains('Do you want to use Foo\\Bar or Foo\\Baz\\? [Foo\\Baz]:', $output);
    }

    public function testLabelTrailingBackslash()
    {
        $helper = new SymfonyQuestionHelper();
        $input = $this->createStreamableInputInterfaceMock($this->getInputStream('sure'));
        $helper->ask($input, $output = $this->createOutputInterface(), new Question('Question with a trailing \\'));

        $this->assertOutputContains('Question with a trailing \\', $output);
    }

    public function testAskLocalizedConfirmation()
    {
        $helper = new SymfonyQuestionHelper();
        $question = new ConfirmationQuestion('هل تريد المتابعة؟', false, '/^نعم$/u', 'نعم', 'لا');

        $this->assertTrue($helper->ask($this->createStreamableInputInterfaceMock($this->getInputStream("نعم\n")), $output = $this->createOutputInterface(), $question));

        $this->assertOutputContains('هل تريد المتابعة؟ (نعم/لا) [لا]:', $output);
    }

    public function testConfirmationLabelsAreEscaped()
    {
        $helper = new SymfonyQuestionHelper();
        $question = new ConfirmationQuestion('Proceed?', true, '/^y/i', '<info>yes</info>', '<comment>no</comment>');

        $this->assertTrue($helper->ask($this->createStreamableInputInterfaceMock($this->getInputStream("\n")), $output = $this->createOutputInterface(), $question));

        $this->assertOutputContains('Proceed? (<info>yes</info>/<comment>no</comment>) [<info>yes</info>]:', $output);
    }

    public function testAskThrowsExceptionOnMissingInput()
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Aborted.');
        (new SymfonyQuestionHelper())->ask($this->createStreamableInputInterfaceMock($this->getInputStream('')), $this->createOutputInterface(), new Question('What\'s your name?'));
    }

    public function testChoiceQuestionPadding()
    {
        $choiceQuestion = new ChoiceQuestion('qqq', [
            'foo' => 'foo',
            'żółw' => 'bar',
            'łabądź' => 'baz',
        ]);

        (new SymfonyQuestionHelper())->ask(
            $this->createStreamableInputInterfaceMock($this->getInputStream("foo\n")),
            $output = $this->createOutputInterface(),
            $choiceQuestion
        );

        $this->assertOutputContains(<<<EOT
             qqq:
              [foo   ] foo
              [żółw  ] bar
              [łabądź] baz
             >
            EOT,
            $output,
            true
        );
    }

    public function testChoiceQuestionCustomPrompt()
    {
        $choiceQuestion = new ChoiceQuestion('qqq', ['foo']);
        $choiceQuestion->setPrompt(' >ccc> ');

        (new SymfonyQuestionHelper())->ask(
            $this->createStreamableInputInterfaceMock($this->getInputStream("foo\n")),
            $output = $this->createOutputInterface(),
            $choiceQuestion
        );

        $this->assertOutputContains(<<<EOT
             qqq:
              [0] foo
             >ccc>
            EOT,
            $output,
            true
        );
    }

    protected function getInputStream($input)
    {
        $stream = fopen('php://memory', 'r+', false);
        fwrite($stream, $input);
        rewind($stream);

        return $stream;
    }

    protected function createOutputInterface()
    {
        $output = new StreamOutput(fopen('php://memory', 'r+', false));
        $output->setDecorated(false);

        return $output;
    }

    protected function createInputInterfaceMock($interactive = true)
    {
        $mock = $this->createStub(InputInterface::class);
        $mock
            ->method('isInteractive')
            ->willReturn($interactive);

        return $mock;
    }

    private function assertOutputContains($expected, StreamOutput $output, $normalize = false)
    {
        rewind($output->getStream());
        $stream = stream_get_contents($output->getStream());

        if ($normalize) {
            $stream = str_replace(\PHP_EOL, "\n", $stream);
        }

        $this->assertStringContainsString($expected, $stream);
    }

    private function assertOutputNotContains(string $unexpected, StreamOutput $output): void
    {
        rewind($output->getStream());
        $this->assertStringNotContainsString($unexpected, stream_get_contents($output->getStream()));
    }

    public function testAskMultilineQuestionIncludesHelpText()
    {
        $expected = 'Write an essay (press Ctrl+D to continue)';

        if ('Windows' === \PHP_OS_FAMILY) {
            $expected = 'Write an essay (press Ctrl+Z then Enter to continue)';
        }

        $question = new Question('Write an essay');
        $question->setMultiline(true);

        $helper = new SymfonyQuestionHelper();
        $input = $this->createStreamableInputInterfaceMock($this->getInputStream('\\'));
        $helper->ask($input, $output = $this->createOutputInterface(), $question);

        $this->assertOutputContains($expected, $output);
    }
}
