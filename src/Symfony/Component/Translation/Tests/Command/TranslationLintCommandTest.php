<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Tests\Command;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Translation\Command\TranslationLintCommand;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

final class TranslationLintCommandTest extends TestCase
{
    public function testJsonValidTranslations()
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['hello' => 'Hello!'], 'en');
        $tester = new CommandTester($this->createCommand($translator, ['en']));

        $this->assertSame(0, $tester->execute(['--format' => 'json'], ['decorated' => true]));
        $this->assertSame([], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
    }

    #[RequiresPhpExtension('intl')]
    public function testJsonInvalidTranslations()
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['hello<error>name</error>' => 'Hello {name !'], 'en', 'messages+intl-icu');
        $translator->addResource('array', ['hello' => 'Bonjour {name !'], 'fr', 'messages+intl-icu');
        $tester = new CommandTester($this->createCommand($translator, ['en', 'fr']));

        $this->assertSame(1, $tester->execute(['--format' => 'json'], ['decorated' => true]));
        $errors = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertCount(2, $errors);
        $this->assertSame('en', $errors[0]['locale']);
        $this->assertSame('messages', $errors[0]['domain']);
        $this->assertSame('hello<error>name</error>', $errors[0]['id']);
        $this->assertStringContainsString('Invalid message format', $errors[0]['message']);
        $this->assertSame('fr', $errors[1]['locale']);
        $this->assertSame('hello', $errors[1]['id']);

        $this->assertSame(1, $tester->execute(['--format' => 'json', '--locale' => ['fr']]));
        $errors = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertCount(1, $errors);
        $this->assertSame('fr', $errors[0]['locale']);
    }

    public function testJsonWithoutTranslations()
    {
        $tester = new CommandTester($this->createCommand(new Translator('en'), []));

        $this->assertSame(0, $tester->execute(['--format' => 'json']));
        $this->assertSame([], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testUnsupportedFormat()
    {
        $tester = new CommandTester($this->createCommand(new Translator('en'), []));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Supported formats are "txt" and "json".');
        $tester->execute(['--format' => 'xml']);
    }

    public function testCompleteFormat()
    {
        $tester = new CommandCompletionTester($this->createCommand(new Translator('en'), []));

        $this->assertSame(['txt', 'json'], $tester->complete(['--format', '']));
    }

    #[RequiresPhpExtension('intl')]
    public function testLintCorrectTranslations()
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['hello' => 'Hello!'], 'en', 'messages');
        $translator->addResource('array', [
            'hello_name' => 'Hello {name}!',
            'num_of_apples' => <<<ICU
                    {apples, plural,
                        =0    {There are no apples}
                        =1    {There is one apple...}
                        other {There are # apples!}
                    }
                ICU,
        ], 'en', 'messages+intl-icu');
        $translator->addResource('array', ['hello' => 'Bonjour !'], 'fr', 'messages');
        $translator->addResource('array', [
            'hello_name' => 'Bonjour {name} !',
            'num_of_apples' => <<<ICU
                    {apples, plural,
                        =0    {Il n'y a pas de pommes}
                        =1    {Il y a une pomme}
                        other {Il y a # pommes !}
                    }
                ICU,
        ], 'fr', 'messages+intl-icu');

        $command = $this->createCommand($translator, ['en', 'fr']);
        $commandTester = new CommandTester($command);

        $commandTester->execute([], ['decorated' => false]);

        $commandTester->assertCommandIsSuccessful();

        $display = $this->getNormalizedDisplay($commandTester);
        $this->assertStringContainsString('[OK] All translations are valid.', $display);
    }

    #[RequiresPhpExtension('intl')]
    public function testLintMalformedIcuTranslations()
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['hello' => 'Hello!'], 'en', 'messages');
        $translator->addResource('array', [
            'hello_name' => 'Hello {name}!',
            // Missing "other" case
            'num_of_apples' => <<<ICU
                    {apples, plural,
                        =0    {There are no apples}
                        =1    {There is one apple...}
                    }
                ICU,
        ], 'en', 'messages+intl-icu');
        $translator->addResource('array', ['hello' => 'Bonjour !'], 'fr', 'messages');
        $translator->addResource('array', [
            // Missing "}"
            'hello_name' => 'Bonjour {name !',
            // "other" is translated
            'num_of_apples' => <<<ICU
                    {apples, plural,
                        =0    {Il n'y a pas de pommes}
                        =1    {Il y a une pomme}
                        autre {Il y a # pommes !}
                    }
                ICU,
        ], 'fr', 'messages+intl-icu');

        $command = $this->createCommand($translator, ['en', 'fr']);
        $commandTester = new CommandTester($command);

        $this->assertSame(1, $commandTester->execute([], ['decorated' => false]));

        $display = $this->getNormalizedDisplay($commandTester);
        $this->assertStringContainsString(<<<EOF
             -------- ---------- --------
              Locale   Domains    Valid?
             -------- ---------- --------
              en       messages   No
              fr       messages   No
             -------- ---------- --------
            EOF,
            $display
        );
        $this->assertStringContainsString(\sprintf(<<<EOF
            Errors for locale "en" and domain "messages"
            --------------------------------------------

             Translation key "num_of_apples" is invalid:

             [ERROR] Invalid message format (error #65807): %s: message formatter creation failed:
                     U_DEFAULT_KEYWORD_MISSING
            EOF,
            \PHP_VERSION_ID >= 80500 ? 'MessageFormatter::__construct()' : 'msgfmt_create'
        ), $display);

        if (\PHP_VERSION_ID >= 80500) {
            $this->assertStringContainsString(<<<EOF
                Errors for locale "fr" and domain "messages"
                --------------------------------------------

                 Translation key "hello_name" is invalid:

                 [ERROR] Invalid message format (error #65799): MessageFormatter::__construct(): pattern syntax error (parse error at
                         offset 9, after "Bonjour {", before or at "name !"): U_PATTERN_SYNTAX_ERROR

                 Translation key "num_of_apples" is invalid:

                 [ERROR] Invalid message format (error #65807): MessageFormatter::__construct(): message formatter creation failed:
                         U_DEFAULT_KEYWORD_MISSING
                EOF,
                $display
            );
        } else {
            $this->assertStringContainsString(<<<EOF
                Errors for locale "fr" and domain "messages"
                --------------------------------------------

                 Translation key "hello_name" is invalid:

                 [ERROR] Invalid message format (error #65799): pattern syntax error (parse error at offset 9, after "Bonjour {", before
                         or at "name !"): U_PATTERN_SYNTAX_ERROR

                 Translation key "num_of_apples" is invalid:

                 [ERROR] Invalid message format (error #65807): msgfmt_create: message formatter creation failed:
                         U_DEFAULT_KEYWORD_MISSING
                EOF,
                $display
            );
        }
    }

    #[RequiresPhpExtension('intl')]
    public function testLintMalformedTranslationsWithMarkupInKey()
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', [
            '<comment>invalid_key</comment>' => '{unclosed',
        ], 'en', 'messages+intl-icu');

        $command = $this->createCommand($translator, ['en']);
        $commandTester = new CommandTester($command);

        $this->assertSame(1, $commandTester->execute([], ['decorated' => false]));

        $display = $this->getNormalizedDisplay($commandTester);
        $this->assertStringContainsString('Translation key "<comment>invalid_key</comment>" is invalid:', $display);
    }

    private function createCommand(Translator $translator, array $enabledLocales): Command
    {
        $command = new TranslationLintCommand($translator, $enabledLocales);

        $application = new Application();
        $application->addCommand($command);

        return $command;
    }

    /**
     * Normalize the CommandTester display, by removing trailing spaces for each line.
     */
    private function getNormalizedDisplay(CommandTester $commandTester): string
    {
        return implode("\n", array_map(rtrim(...), explode("\n", $commandTester->getDisplay(true))));
    }
}
