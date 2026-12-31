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
use PHPUnit\Framework\Attributes\TestWith;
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
    private string|false $colSize;

    protected function setUp(): void
    {
        $this->colSize = getenv('COLUMNS');
        putenv('COLUMNS='.(119 + \strlen(\PHP_EOL)));
    }

    protected function tearDown(): void
    {
        putenv($this->colSize ? 'COLUMNS='.$this->colSize : 'COLUMNS');
    }

    public function testJsonValidTranslations()
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['hello' => 'Hello!'], 'en');
        $tester = new CommandTester($this->createCommand($translator, ['en']));

        $this->assertSame(0, $tester->execute(['--format' => 'json'], ['decorated' => true]));
        $this->assertSame([['locale' => 'en', 'domain' => 'messages', 'valid' => true, 'messages' => []]], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
    }

    #[RequiresPhpExtension('intl')]
    public function testJsonInvalidTranslations()
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['hello<error>name</error>' => 'Hello {name !', 'bye' => 'Bye'], 'en', 'messages+intl-icu');
        $translator->addResource('array', ['hello' => 'Bonjour {name !'], 'fr', 'messages+intl-icu');
        $translator->addResource('array', ['title' => 'Titre'], 'fr', 'admin');
        $tester = new CommandTester($this->createCommand($translator, ['en', 'fr']));

        $this->assertSame(1, $tester->execute(['--format' => 'json'], ['decorated' => true]));
        $catalogues = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame([['en', 'messages', false], ['fr', 'messages', false], ['fr', 'admin', true]], \array_map(static fn (array $catalogue) => [$catalogue['locale'], $catalogue['domain'], $catalogue['valid']], $catalogues));
        $this->assertSame(['hello<error>name</error>'], array_column($catalogues[0]['messages'], 'id'));
        $this->assertStringContainsString('Invalid message format', $catalogues[0]['messages'][0]['message']);
        $this->assertSame(['hello'], array_column($catalogues[1]['messages'], 'id'));
        $this->assertSame([], $catalogues[2]['messages']);

        $this->assertSame(1, $tester->execute(['--format' => 'json', '--locale' => ['fr']]));
        $catalogues = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame(['fr', 'fr'], array_column($catalogues, 'locale'));
    }

    #[RequiresPhpExtension('intl')]
    public function testJsonMessageIdsAreStrings()
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['404' => 'Not found {code !', "b\xFFd" => 'Bad {request !'], 'en', 'messages+intl-icu');
        $tester = new CommandTester($this->createCommand($translator, ['en']));

        $this->assertSame(1, $tester->execute(['--format' => 'json']));
        $this->assertSame(['404', "b\u{FFFD}d"], array_column(json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR)[0]['messages'], 'id'));
    }

    #[RequiresPhpExtension('intl')]
    public function testFilterByDomain()
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['hello' => 'Hello {name !'], 'en', 'messages+intl-icu');
        $translator->addResource('array', ['title' => 'Title'], 'en', 'admin');
        $translator->addResource('array', ['required' => 'Required'], 'en', 'validators');
        $tester = new CommandTester($this->createCommand($translator, ['en']));

        $this->assertSame(0, $tester->execute(['--format' => 'json', '--domain' => ['admin', 'validators']]));
        $catalogues = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame(['admin', 'validators'], array_column($catalogues, 'domain'));
        $this->assertSame(1, $tester->execute(['--domain' => ['messages']]));
        $this->assertSame(1, $tester->execute(['--domain' => ['messages+intl-icu']]));
        $this->assertStringContainsString('Errors for locale "en" and domain "messages"', $tester->getDisplay());
    }

    #[TestWith([['mesages'], 'mesages'])]
    #[TestWith([['shop', 'mesages', 'amin'], 'mesages", "amin'])]
    public function testFilterByUnknownDomain(array $domains, string $unknownDomains)
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['title' => 'Title'], 'en', 'admin');
        $translator->addResource('array', ['cart' => 'Panier'], 'fr', 'shop');
        $tester = new CommandTester($this->createCommand($translator, ['en', 'fr']));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('No translation files were found for these domains: "%s".', $unknownDomains));

        $tester->execute(['--domain' => $domains]);
    }

    public function testDomainOfOneLocaleOnly()
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['title' => 'Title'], 'en', 'admin');
        $translator->addResource('array', ['cart' => 'Panier'], 'fr', 'shop');
        $tester = new CommandTester($this->createCommand($translator, ['en', 'fr']));

        $this->assertSame(0, $tester->execute(['--format' => 'json', '--domain' => ['shop']]));
        $this->assertSame([['locale' => 'fr', 'domain' => 'shop', 'valid' => true, 'messages' => []]], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testJsonWithoutTranslations()
    {
        $tester = new CommandTester($this->createCommand(new Translator('en'), []));

        $this->assertSame(0, $tester->execute(['--format' => 'json']));
        $this->assertSame([], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
    }

    #[RequiresPhpExtension('intl')]
    public function testGithubFormat()
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['hello' => 'Hello!'], 'en');
        $translator->addResource('array', ["hello\n<info>" => 'Bonjour {name !'], 'fr', 'messages+intl-icu');
        $tester = new CommandTester($this->createCommand($translator, ['en', 'fr']));

        $this->assertSame(1, $tester->execute(['--format' => 'github'], ['decorated' => true]));
        $this->assertStringContainsString('::error::Translation key "hello%0A<info>" is invalid for locale "fr" and domain "messages": Invalid message format', $tester->getDisplay());
        $this->assertStringContainsString('Errors for locale "fr" and domain "messages"', $tester->getDisplay());

        $this->assertSame(0, $tester->execute(['--format' => 'github', '--locale' => ['en']]));
        $this->assertStringNotContainsString('::error::', $tester->getDisplay());
        $this->assertStringContainsString('[OK] All translations are valid.', $tester->getDisplay());
    }

    #[RequiresPhpExtension('intl')]
    #[TestWith(['true', null, true])]
    #[TestWith(['true', 'txt', false])]
    #[TestWith(['true', 'json', false])]
    #[TestWith([null, null, false])]
    public function testGithubFormatIsTheDefaultInGithubActions(?string $githubActions, ?string $format, bool $annotations)
    {
        $previous = getenv('GITHUB_ACTIONS');
        putenv(null === $githubActions ? 'GITHUB_ACTIONS' : 'GITHUB_ACTIONS='.$githubActions);

        try {
            $translator = new Translator('en');
            $translator->addLoader('array', new ArrayLoader());
            $translator->addResource('array', ['hello' => 'Hello {name !'], 'en', 'messages+intl-icu');
            $tester = new CommandTester($this->createCommand($translator, ['en']));

            $this->assertSame(1, $tester->execute(null === $format ? [] : ['--format' => $format]));
            $this->assertSame($annotations, str_contains($tester->getDisplay(), '::error::'));
        } finally {
            putenv(false === $previous ? 'GITHUB_ACTIONS' : 'GITHUB_ACTIONS='.$previous);
        }
    }

    public function testUnsupportedFormat()
    {
        $tester = new CommandTester($this->createCommand(new Translator('en'), []));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Supported formats are "txt", "json" and "github".');
        $tester->execute(['--format' => 'xml']);
    }

    public function testCompleteFormat()
    {
        $tester = new CommandCompletionTester($this->createCommand(new Translator('en'), []));

        $this->assertSame(['txt', 'json', 'github'], $tester->complete(['--format', '']));
    }

    public function testCompleteDomain()
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['hello' => 'Hello'], 'en', 'messages+intl-icu');
        $translator->addResource('array', ['title' => 'Title'], 'en', 'admin');
        $translator->addResource('array', ['title' => 'Titre'], 'fr', 'admin');
        $translator->addResource('array', ['cart' => 'Panier'], 'fr', 'shop');
        $tester = new CommandCompletionTester($this->createCommand($translator, ['en', 'fr']));

        $this->assertSame(['messages', 'admin', 'shop'], $tester->complete(['--domain', '']));
        $this->assertSame(['admin', 'shop'], $tester->complete(['--locale=fr', '--domain', '']));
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

    #[RequiresPhpExtension('intl')]
    public function testLintMixedAlphabets()
    {
        $command = $this->createCommand($this->createTranslatorWithMixedAlphabets(), ['uk', 'el', 'mn', 'hy', 'ja', 'zh', 'ko', 'tr']);
        $commandTester = new CommandTester($command);

        $this->assertSame(1, $commandTester->execute(['--check-mixed-alphabets' => true], ['decorated' => false]));

        $display = $this->getNormalizedDisplay($commandTester);
        $this->assertStringContainsString(<<<EOF
            Errors for locale "uk" and domain "security"
            --------------------------------------------

             Translation key "Cookie has already been used by someone else." is invalid:

             [ERROR] The word "сookie" mixes letters from different alphabets: Cyrillic "с", Latin "ookie".

            Errors for locale "el" and domain "validators"
            ----------------------------------------------

             Translation key "This collection should contain exactly {{ limit }} element." is invalid:

             [ERROR] The word "στοιχείo" mixes letters from different alphabets: Greek "στοιχεί", Latin "o".

            Errors for locale "mn" and domain "validators"
            ----------------------------------------------

             Translation key "This value should be equal to {{ compared_value }}." is invalid:

             [ERROR] The word "тaй" mixes letters from different alphabets: Cyrillic "тй", Latin "a".

            Errors for locale "hy" and domain "messages"
            --------------------------------------------

             Translation key "Sign in with Google" is invalid:

             [ERROR] The word "Gօօgle" mixes letters from different alphabets: Latin "Ggle", Armenian "օօ".
            EOF,
            $display
        );
        $this->assertStringNotContainsString('Errors for locale "ja"', $display);
        $this->assertStringNotContainsString('Errors for locale "zh"', $display);
        $this->assertStringNotContainsString('Errors for locale "ko"', $display);
        $this->assertStringNotContainsString('Errors for locale "tr"', $display);
    }

    #[RequiresPhpExtension('intl')]
    public function testMixedAlphabetsAreNotCheckedByDefault()
    {
        $command = $this->createCommand($this->createTranslatorWithMixedAlphabets(), ['uk', 'el', 'mn', 'hy', 'ja', 'zh', 'ko', 'tr']);
        $commandTester = new CommandTester($command);

        $commandTester->execute([], ['decorated' => false]);

        $commandTester->assertCommandIsSuccessful();
        $this->assertStringContainsString('[OK] All translations are valid.', $this->getNormalizedDisplay($commandTester));
    }

    #[RequiresPhpExtension('intl')]
    public function testMixedAlphabetsInPlaceholdersAndMarkup()
    {
        $translator = new Translator('uk');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['cookies' => '{сount, plural, one {сookie} other {# cookies}}'], 'uk', 'messages+intl-icu');
        $translator->addResource('array', ['files' => '<a href="/сookies">%сount% файлів</a>'], 'uk', 'messages');
        $translator->addResource('array', ['brace' => 'Дужка { перед сookie'], 'uk', 'messages');

        $command = $this->createCommand($translator, ['uk']);
        $commandTester = new CommandTester($command);

        $this->assertSame(1, $commandTester->execute(['--check-mixed-alphabets' => true], ['decorated' => false]));

        $this->assertStringContainsString(<<<EOF
             Translation key "cookies" is invalid:

             [ERROR] The word "сount" mixes letters from different alphabets: Cyrillic "с", Latin "ount".

             [ERROR] The word "сookie" mixes letters from different alphabets: Cyrillic "с", Latin "ookie".

             Translation key "files" is invalid:

             [ERROR] The word "сookies" mixes letters from different alphabets: Cyrillic "с", Latin "ookies".

             [ERROR] The word "сount" mixes letters from different alphabets: Cyrillic "с", Latin "ount".

             Translation key "brace" is invalid:

             [ERROR] The word "сookie" mixes letters from different alphabets: Cyrillic "с", Latin "ookie".
            EOF,
            $this->getNormalizedDisplay($commandTester)
        );
    }

    #[RequiresPhpExtension('intl')]
    public function testEachErrorOfAMessageIsReportedInJsonAndGithubFormats()
    {
        $translator = new Translator('uk');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['404' => 'Цей сookie {name !'], 'uk', 'messages+intl-icu');
        $commandTester = new CommandTester($this->createCommand($translator, ['uk']));

        $this->assertSame(1, $commandTester->execute(['--check-mixed-alphabets' => true, '--format' => 'json']));
        $messages = json_decode($commandTester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR)[0]['messages'];
        $this->assertSame(['404', '404'], array_column($messages, 'id'));
        $this->assertStringContainsString('Invalid message format', $messages[0]['message']);
        $this->assertSame('The word "сookie" mixes letters from different alphabets: Cyrillic "с", Latin "ookie".', $messages[1]['message']);

        $this->assertSame(1, $commandTester->execute(['--check-mixed-alphabets' => true, '--format' => 'github'], ['decorated' => true]));
        $this->assertStringContainsString('::error::Translation key "404" is invalid for locale "uk" and domain "messages": Invalid message format', $commandTester->getDisplay());
        $this->assertStringContainsString('::error::Translation key "404" is invalid for locale "uk" and domain "messages": The word "сookie" mixes letters from different alphabets: Cyrillic "с", Latin "ookie".', $commandTester->getDisplay());
    }

    private function createTranslatorWithMixedAlphabets(): Translator
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['Cookie has already been used by someone else.' => 'Хтось інший вже використав цей сookie.'], 'uk', 'security');
        $translator->addResource('array', ['This collection should contain exactly {{ limit }} element.' => 'Αυτή η συλλογή πρέπει να περιέχει ακριβώς {{ limit }} στοιχείo.'], 'el', 'validators');
        $translator->addResource('array', ['This value should be equal to {{ compared_value }}.' => 'Энэ утга {{ compared_value }} -тaй тэнцүү байх ёстой.'], 'mn', 'validators');
        $translator->addResource('array', ['Sign in with Google' => 'Մուտք գործել Gօօgle-ով'], 'hy', 'messages');
        $translator->addResource('array', ['I bought a T-shirt.' => 'Tシャツを買いました。'], 'ja', 'messages');
        $translator->addResource('array', ['Enter your PIN.' => '请输入PIN码。'], 'zh', 'messages');
        $translator->addResource('array', ['Enter your PIN.' => 'PIN을 입력하세요.'], 'ko', 'messages');
        $translator->addResource('array', ['welcome to istanbul' => "i\u{307}stanbul'a hoş geldiniz"], 'tr', 'messages');

        return $translator;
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
        return implode("\n", \array_map(rtrim(...), explode("\n", $commandTester->getDisplay(true))));
    }
}
