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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Translation\Command\XliffLintCommand;

/**
 * Tests the XliffLintCommand.
 *
 * @author Javier Eguiluz <javier.eguiluz@gmail.com>
 */
class XliffLintCommandTest extends TestCase
{
    private array $files;

    public function testLintCorrectFile()
    {
        $tester = $this->createCommandTester();
        $filename = $this->createFile();

        $tester->execute(
            ['filename' => $filename],
            ['verbosity' => OutputInterface::VERBOSITY_VERBOSE, 'decorated' => false]
        );

        $tester->assertCommandIsSuccessful('Returns 0 in case of success');
        $this->assertStringContainsString('OK', trim($tester->getDisplay()));
    }

    public function testExcludeDirectories()
    {
        $file = $this->createFile();
        $directory = \dirname($file);
        mkdir($directory.'/legacy');
        mkdir($directory.'/vendor');
        try {
            $this->createFile('invalid <target>', 'en', 'legacy/bad.en.xlf');
            $this->createFile('invalid <target>', 'en', 'vendor/bad.en.xlf');
            $tester = $this->createCommandTester();
            $this->assertSame(1, $tester->execute(['filename' => [$directory], '--exclude' => ['legacy']]));
            $this->assertSame(0, $tester->execute(['filename' => [$directory], '--exclude' => ['legacy', 'vendor'], '--format' => 'json']));
            $this->assertSame(['messages.en.xlf'], array_map('basename', array_column(json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR), 'file')));
        } finally {
            unlink($directory.'/legacy/bad.en.xlf');
            unlink($directory.'/vendor/bad.en.xlf');
            rmdir($directory.'/legacy');
            rmdir($directory.'/vendor');
        }
    }

    #[TestWith(['legacy/'])]
    #[TestWith(['%s/legacy'])]
    #[TestWith(['%s/legacy/'])]
    #[TestWith(['%s/legacy/bad.en.xlf'])]
    public function testExcludePaths(string $exclude)
    {
        $directory = \dirname($this->createFile());
        mkdir($directory.'/legacy');
        try {
            $this->createFile('invalid <target>', 'en', 'legacy/bad.en.xlf');
            $tester = $this->createCommandTester();
            $this->assertSame(1, $tester->execute(['filename' => [$directory]]));
            $this->assertSame(0, $tester->execute(['filename' => [$directory], '--exclude' => [\sprintf($exclude, $directory)]]));
        } finally {
            unlink($directory.'/legacy/bad.en.xlf');
            rmdir($directory.'/legacy');
        }
    }

    public function testExcludeFilePassedAsArgument()
    {
        $filenames = [$this->createFile(), $this->createFile('invalid <target>', 'en', 'bad.en.xlf')];
        $tester = $this->createCommandTester();

        $this->assertSame(1, $tester->execute(['filename' => $filenames]));
        $this->assertSame(0, $tester->execute(['filename' => $filenames, '--exclude' => [$filenames[1]]]));
    }

    public function testLintCorrectFiles()
    {
        $tester = $this->createCommandTester();
        $filename1 = $this->createFile();
        $filename2 = $this->createFile();

        $tester->execute(
            ['filename' => [$filename1, $filename2]],
            ['verbosity' => OutputInterface::VERBOSITY_VERBOSE, 'decorated' => false]
        );

        $tester->assertCommandIsSuccessful('Returns 0 in case of success');
        $this->assertStringContainsString('OK', trim($tester->getDisplay()));
    }

    #[DataProvider('provideStrictFilenames')]
    public function testStrictFilenames($requireStrictFileNames, $fileNamePattern, $targetLanguage, $mustFail)
    {
        $tester = $this->createCommandTester($requireStrictFileNames);
        $filename = $this->createFile('note', $targetLanguage, $fileNamePattern);

        $tester->execute(
            ['filename' => $filename],
            ['verbosity' => OutputInterface::VERBOSITY_VERBOSE, 'decorated' => false]
        );

        $this->assertEquals($mustFail ? 1 : 0, $tester->getStatusCode());
        $this->assertStringContainsString($mustFail ? '[WARNING] 0 XLIFF files have valid syntax and 1 contain errors.' : '[OK] All 1 XLIFF files contain valid syntax.', $tester->getDisplay());
    }

    public function testLintXliff2TargetLanguageMatchesFilename()
    {
        $filename = $this->createXliff2File('en');
        $tester = $this->createCommandTester();

        $tester->execute(['filename' => $filename], ['decorated' => false]);

        $tester->assertCommandIsSuccessful();
    }

    public function testLintXliff2TargetLanguageMismatch()
    {
        $filename = $this->createXliff2File('fr');
        $tester = $this->createCommandTester();

        $tester->execute(['filename' => $filename], ['decorated' => false]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('There is a mismatch between the language included in the file name ("messages.en.xlf") and the "fr" value used in the "trgLang" attribute of the file.', $tester->getDisplay());
    }

    public function testLintWithoutFilename()
    {
        $validate = new \ReflectionMethod(XliffLintCommand::class, 'validate');

        foreach ([file_get_contents($this->createFile()), file_get_contents($this->createXliff2File('fr'))] as $content) {
            $result = $validate->invoke(new XliffLintCommand(), $content);

            $this->assertTrue($result['valid']);
            $this->assertNull($result['file']);
        }
    }

    public function testLintIncorrectXmlSyntax()
    {
        $tester = $this->createCommandTester();
        $filename = $this->createFile('note <target>');

        $tester->execute(['filename' => $filename], ['decorated' => false]);

        $this->assertEquals(1, $tester->getStatusCode(), 'Returns 1 in case of error');
        $this->assertStringContainsString('Opening and ending tag mismatch: target line 6 and source', trim($tester->getDisplay()));
    }

    public function testLintIncorrectTargetLanguage()
    {
        $tester = $this->createCommandTester();
        $filename = $this->createFile('note', 'es');

        $tester->execute(['filename' => $filename], ['decorated' => false]);

        $this->assertEquals(1, $tester->getStatusCode(), 'Returns 1 in case of error');
        $this->assertStringContainsString('There is a mismatch between the language included in the file name ("messages.en.xlf") and the "es" value used in the "target-language" attribute of the file.', trim($tester->getDisplay()));
    }

    public function testLintIncorrectTargetLanguageWithMarkup()
    {
        $tester = $this->createCommandTester();
        $filename = $this->createFile('note', '&lt;comment&gt;es');

        $tester->execute(['filename' => $filename], ['decorated' => false]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('There is a mismatch between the language included in the file name ("messages.en.xlf") and the "<comment>es" value used in the "target-language" attribute of the file.', $tester->getDisplay());
    }

    public function testLintFilesWithMarkupInTheirName()
    {
        $valid = @$this->createFile('note', 'en', 'a<comment>.%locale%.xlf');
        $invalid = @$this->createFile('note', 'es', 'b<comment>.%locale%.xlf');

        if (!is_file($valid) || !is_file($invalid)) {
            $this->markTestSkipped('The filesystem does not support "<" and ">" in file names.');
        }

        $cwd = getcwd();
        chdir(\dirname($valid));

        try {
            $tester = $this->createCommandTester();
            $tester->execute(['filename' => ['a<comment>.en.xlf', 'b<comment>.en.xlf']], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE, 'decorated' => false]);

            $this->assertStringContainsString('// OK in a<comment>.en.xlf', $tester->getDisplay());
            $this->assertStringContainsString('ERROR  in b<comment>.en.xlf', $tester->getDisplay());
            $this->assertStringContainsString('the file name ("b<comment>.en.xlf")', $tester->getDisplay());
        } finally {
            chdir($cwd);
        }
    }

    public function testLintIncorrectTargetLanguageWithJsonFormat()
    {
        $tester = $this->createCommandTester();
        $filename = $this->createFile('note', '&lt;comment&gt;es');

        $tester->execute(['filename' => $filename, '--format' => 'json'], ['decorated' => true]);
        $json = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertSame('There is a mismatch between the language included in the file name ("messages.en.xlf") and the "<comment>es" value used in the "target-language" attribute of the file.', $json[0]['messages'][0]['message']);
    }

    public function testLintFileWithInvalidUtf8NameWithJsonFormat()
    {
        $filename = @$this->createFile('note', 'en', "messages\xFF.%locale%.xlf");

        if (!is_file($filename)) {
            $this->markTestSkipped('The filesystem does not support non-UTF-8 file names.');
        }

        $tester = $this->createCommandTester();
        $tester->execute(['filename' => $filename, '--format' => 'json'], ['decorated' => false]);

        $tester->assertCommandIsSuccessful();
        $this->assertSame([['file' => \dirname($filename)."/messages\u{FFFD}.en.xlf", 'valid' => true, 'messages' => []]], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testLintTargetLanguageIsCaseInsensitive()
    {
        $tester = $this->createCommandTester();
        $filename = $this->createFile('note', 'zh-cn', 'messages.zh_CN.xlf');

        $tester->execute(['filename' => $filename], ['decorated' => false]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('[OK] All 1 XLIFF files contain valid syntax.', trim($tester->getDisplay()));
    }

    public function testLintSucceedsWhenLocaleInFileAndInTargetLanguageNameUsesDashesInsteadOfUnderscores()
    {
        $tester = $this->createCommandTester();
        $filename = $this->createFile('note', 'en-GB', 'messages.en-GB.xlf');

        $tester->execute(['filename' => $filename], ['decorated' => false]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('[OK] All 1 XLIFF files contain valid syntax.', trim($tester->getDisplay()));
    }

    public function testLintFileNotReadable()
    {
        $tester = $this->createCommandTester();
        $filename = $this->createFile();
        unlink($filename);

        $this->expectException(\RuntimeException::class);

        $tester->execute(['filename' => $filename], ['decorated' => false]);
    }

    public function testGetHelp()
    {
        $command = new XliffLintCommand();
        $expected = <<<EOF
            Or of a whole directory:

              <info>%command.invocation% dirname</info>

            The <info>--format</info> option specifies the format of the command output:

              <info>%command.invocation% dirname --format=json</info>

            EOF;

        $this->assertStringContainsString($expected, $command->getHelp());
    }

    public function testLintIncorrectFileWithGithubFormat()
    {
        $filename = $this->createFile('note <target>');
        $tester = $this->createCommandTester();
        $tester->execute(['filename' => [$filename], '--format' => 'github'], ['decorated' => false]);
        self::assertEquals(1, $tester->getStatusCode(), 'Returns 1 in case of error');
        self::assertStringMatchesFormat('%A::error file=%s,line=6,col=47::Opening and ending tag mismatch: target line 6 and source%A', trim($tester->getDisplay()));
    }

    public function testLintIncorrectFileWithGitlabFormat()
    {
        $filename = $this->createFile('note <target>');
        $tester = $this->createCommandTester();
        $tester->execute(['filename' => [$filename], '--format' => 'gitlab'], ['decorated' => false]);

        self::assertSame(1, $tester->getStatusCode(), 'Returns 1 in case of error');

        $report = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertNotEmpty($report);
        self::assertSame('xliff-lint', $report[0]['check_name']);
        self::assertSame('major', $report[0]['severity']);
        self::assertStringContainsString('Opening and ending tag mismatch: target line 6 and source', $report[0]['description']);
        self::assertSame($filename, $report[0]['location']['path']);
        self::assertSame(6, $report[0]['location']['lines']['begin']);
        self::assertNotEmpty($report[0]['fingerprint']);
    }

    public function testLintTargetLanguageMismatchWithGitlabFormat()
    {
        $filename = $this->createFile('note', 'es');
        $tester = $this->createCommandTester();
        $tester->execute(['filename' => [$filename], '--format' => 'gitlab'], ['decorated' => false]);

        self::assertSame(1, $tester->getStatusCode(), 'Returns 1 in case of error');

        $report = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertCount(1, $report);
        self::assertStringContainsString('There is a mismatch between the language included in the file name ("messages.en.xlf") and the "es" value used in the "target-language" attribute of the file.', $report[0]['description']);
        self::assertSame(1, $report[0]['location']['lines']['begin']);
    }

    public function testLintCorrectFileWithGitlabFormat()
    {
        $filename = $this->createFile();
        $tester = $this->createCommandTester();
        $tester->execute(['filename' => [$filename], '--format' => 'gitlab'], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE, 'decorated' => false]);

        $tester->assertCommandIsSuccessful('Returns 0 in case of success');
        self::assertSame([], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testLintAutodetectsGithubActionEnvironment()
    {
        $prev = getenv('GITHUB_ACTIONS');
        putenv('GITHUB_ACTIONS');

        try {
            putenv('GITHUB_ACTIONS=1');

            $filename = $this->createFile('note <target>');
            $tester = $this->createCommandTester();

            $tester->execute(['filename' => [$filename]], ['decorated' => false]);
            self::assertStringMatchesFormat('%A::error file=%s,line=6,col=47::Opening and ending tag mismatch: target line 6 and source%A', trim($tester->getDisplay()));
        } finally {
            putenv('GITHUB_ACTIONS'.($prev ? "=$prev" : ''));
        }
    }

    public function testPassingClosureAndCallableToConstructor()
    {
        $command = new XliffLintCommand('translation:xliff:lint',
            $this->testPassingClosureAndCallableToConstructor(...),
            [$this, 'testPassingClosureAndCallableToConstructor']
        );

        self::assertInstanceOf(XliffLintCommand::class, $command);
    }

    private function createFile($sourceContent = 'note', $targetLanguage = 'en', $fileNamePattern = 'messages.%locale%.xlf'): string
    {
        $xliffContent = <<<XLIFF
            <?xml version="1.0"?>
            <xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2">
                <file source-language="en" target-language="$targetLanguage" datatype="plaintext" original="file.ext">
                    <body>
                        <trans-unit id="note">
                            <source>$sourceContent</source>
                            <target>NOTE</target>
                        </trans-unit>
                    </body>
                </file>
            </xliff>
            XLIFF;

        $filename = sys_get_temp_dir().'/sf_translation_'.hash('xxh32', __FILE__).'/'.str_replace('%locale%', 'en', $fileNamePattern);
        file_put_contents($filename, $xliffContent);

        $this->files[] = $filename;

        return $filename;
    }

    #[RequiresMethod(CompletionSuggestions::class, 'suggestPaths')]
    #[TestWith([[]])]
    #[TestWith([['--exclude']])]
    public function testCompletePaths(array $tokens)
    {
        $command = $this->createCommand();
        $input = CompletionInput::fromTokens(['lint:xliff', ...$tokens], 1 + \count($tokens));
        $input->bind($command->getDefinition());
        $command->complete($input, $suggestions = new CompletionSuggestions());

        $this->assertSame('paths', $suggestions->getPathSuggestion());
    }

    private function createCommand($requireStrictFileNames = true, $application = null): Command
    {
        if (!$application) {
            $application = new Application();
            $application->addCommand(new XliffLintCommand(null, null, null, $requireStrictFileNames));
        }

        $command = $application->find('lint:xliff');

        $command->setApplication($application);

        return $command;
    }

    private function createCommandTester($requireStrictFileNames = true, $application = null): CommandTester
    {
        return new CommandTester($this->createCommand($requireStrictFileNames, $application));
    }

    protected function setUp(): void
    {
        $this->files = [];
        @mkdir(sys_get_temp_dir().'/sf_translation_'.hash('xxh32', __FILE__));
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (file_exists($file)) {
                @unlink($file);
            }
        }
        @rmdir(sys_get_temp_dir().'/sf_translation_'.hash('xxh32', __FILE__));
    }

    public static function provideStrictFilenames()
    {
        yield [false, 'messages.%locale%.xlf', 'en', false];
        yield [false, 'messages.%locale%.xlf', 'es', true];
        yield [false, '%locale%.messages.xlf', 'en', false];
        yield [false, '%locale%.messages.xlf', 'es', true];
        yield [true, 'messages.%locale%.xlf', 'en', false];
        yield [true, 'messages.%locale%.xlf', 'es', true];
        yield [true, '%locale%.messages.xlf', 'en', true];
        yield [true, '%locale%.messages.xlf', 'es', true];
    }

    #[DataProvider('provideCompletionSuggestions')]
    public function testComplete(array $input, array $expectedSuggestions)
    {
        $tester = new CommandCompletionTester($this->createCommand());

        $this->assertSame($expectedSuggestions, $tester->complete($input));
    }

    public static function provideCompletionSuggestions()
    {
        yield 'option' => [['--format', ''], ['txt', 'json', 'github', 'gitlab']];
    }

    public function testValidateDoesNotResolveExternalEntitiesByDefault()
    {
        $networkLoads = [];
        libxml_set_external_entity_loader(static function (?string $public, string $system, array $context) use (&$networkLoads) {
            if (preg_match('#^(?:https?|ftp)://#i', $system)) {
                $networkLoads[] = $system;
            }

            return null;
        });

        try {
            $xliffContent = <<<XLIFF
                <?xml version="1.0"?>
                <!DOCTYPE xliff [<!ENTITY xxe SYSTEM "http://127.0.0.1:1/payload.dtd">]>
                <xliff version="1.2" xmlns="urn:oasis:names:tc:xliff:document:1.2">
                    <file source-language="en" target-language="en" datatype="plaintext" original="file.ext">
                        <body>
                            <trans-unit id="note">
                                <source>note</source>
                                <target>NOTE</target>
                            </trans-unit>
                        </body>
                    </file>
                </xliff>
                XLIFF;

            $filename = sys_get_temp_dir().'/sf_translation_'.hash('xxh32', __FILE__).'/messages.en.xlf';
            file_put_contents($filename, $xliffContent);
            $this->files[] = $filename;

            $tester = $this->createCommandTester();
            $tester->execute(['filename' => $filename], ['decorated' => false]);
        } finally {
            libxml_set_external_entity_loader(null);
        }

        $this->assertSame([], $networkLoads, 'XliffLintCommand::validate() must not resolve external entities over the network.');
    }

    private function createXliff2File(string $targetLanguage): string
    {
        $xml = <<<XML
            <?xml version="1.0"?>
            <xliff xmlns="urn:oasis:names:tc:xliff:document:2.0" version="2.0" srcLang="en" trgLang="$targetLanguage">
                <file id="messages">
                    <unit id="hello">
                        <segment>
                            <source>Hello</source>
                            <target>Bonjour</target>
                        </segment>
                    </unit>
                </file>
            </xliff>
            XML;

        $filename = sys_get_temp_dir().'/sf_translation_'.hash('xxh32', __FILE__).'/messages.en.xlf';
        file_put_contents($filename, $xml);
        $this->files[] = $filename;

        return $filename;
    }
}
