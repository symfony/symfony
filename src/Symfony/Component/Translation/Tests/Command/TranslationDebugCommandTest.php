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
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Translation\Command\TranslationDebugCommand;
use Symfony\Component\Translation\Extractor\ExtractorInterface;
use Symfony\Component\Translation\Extractor\PhpAstExtractor;
use Symfony\Component\Translation\Extractor\Visitor\TransMethodVisitor;
use Symfony\Component\Translation\Reader\TranslationReader;
use Symfony\Component\Translation\Translator;

class TranslationDebugCommandTest extends TestCase
{
    private Filesystem $fs;
    private string $translationDir;

    public function testDebugMissingMessages()
    {
        $tester = $this->createCommandTester(['foo' => 'foo']);
        $res = $tester->execute(['locale' => 'en', 'bundle' => 'foo']);

        $this->assertMatchesRegularExpression('/missing/', $tester->getDisplay());
        $this->assertSame(TranslationDebugCommand::EXIT_CODE_MISSING, $res);
    }

    public function testDebugUnusedMessages()
    {
        $tester = $this->createCommandTester([], ['foo' => 'foo']);
        $res = $tester->execute(['locale' => 'en', 'bundle' => 'foo']);

        $this->assertMatchesRegularExpression('/unused/', $tester->getDisplay());
        $this->assertSame(TranslationDebugCommand::EXIT_CODE_UNUSED, $res);
    }

    public function testDebugFallbackMessages()
    {
        $tester = $this->createCommandTester(['foo' => 'foo'], ['foo' => 'foo']);
        $res = $tester->execute(['locale' => 'fr', 'bundle' => 'foo']);

        $this->assertMatchesRegularExpression('/fallback/', $tester->getDisplay());
        $this->assertSame(TranslationDebugCommand::EXIT_CODE_FALLBACK, $res);
    }

    public function testDebugMissingMessagesWhoseFallbackEqualsTheirId()
    {
        $loader = $this->createStub(TranslationReader::class);
        $loader
            ->method('read')
            ->willReturnCallback(
                static function ($path, $catalogue) {
                    if ('en' === $catalogue->getLocale()) {
                        $catalogue->add(['foo' => 'foo']);
                    }
                }
            );

        $tester = new CommandTester($this->createCommand(['foo' => 'foo'], [], null, [], [], null, [], [], $loader));
        $res = $tester->execute(['locale' => 'fr', '--only-missing' => true]);

        $this->assertMatchesRegularExpression('/missing/', $tester->getDisplay());
        $this->assertDoesNotMatchRegularExpression('/fallback/', $tester->getDisplay());
        $this->assertSame(TranslationDebugCommand::EXIT_CODE_MISSING, $res);
    }

    public function testNoDefinedMessages()
    {
        $tester = $this->createCommandTester();
        $res = $tester->execute(['locale' => 'fr', 'bundle' => 'test']);

        $this->assertMatchesRegularExpression('/No defined or extracted messages for locale "fr"/', $tester->getDisplay());
        $this->assertSame(TranslationDebugCommand::EXIT_CODE_GENERAL_ERROR, $res);
    }

    public function testDebugDefaultDirectory()
    {
        $tester = $this->createCommandTester(['foo' => 'foo'], ['bar' => 'bar']);
        $res = $tester->execute(['locale' => 'en']);
        $expectedExitStatus = TranslationDebugCommand::EXIT_CODE_MISSING | TranslationDebugCommand::EXIT_CODE_UNUSED;

        $this->assertMatchesRegularExpression('/missing/', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/unused/', $tester->getDisplay());
        $this->assertSame($expectedExitStatus, $res);
    }

    public function testDebugDefaultRootDirectory()
    {
        $expectedExitStatus = TranslationDebugCommand::EXIT_CODE_MISSING | TranslationDebugCommand::EXIT_CODE_UNUSED;

        $tester = $this->createCommandTester(['foo' => 'foo'], ['bar' => 'bar'], null, [$this->translationDir.'/trans'], [$this->translationDir.'/views']);
        $res = $tester->execute(['locale' => 'en']);

        $this->assertMatchesRegularExpression('/missing/', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/unused/', $tester->getDisplay());
        $this->assertSame($expectedExitStatus, $res);
    }

    public function testDebugCustomDirectory()
    {
        $this->fs->mkdir($this->translationDir.'/customDir/translations');
        $this->fs->mkdir($this->translationDir.'/customDir/templates');
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->expects($this->once())
            ->method('getBundle')
            ->with($this->equalTo($this->translationDir.'/customDir'))
            ->willThrowException(new \InvalidArgumentException());

        $expectedExitStatus = TranslationDebugCommand::EXIT_CODE_MISSING | TranslationDebugCommand::EXIT_CODE_UNUSED;

        $tester = $this->createCommandTester(['foo' => 'foo'], ['bar' => 'bar'], $kernel);
        $res = $tester->execute(['locale' => 'en', 'bundle' => $this->translationDir.'/customDir']);

        $this->assertMatchesRegularExpression('/missing/', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/unused/', $tester->getDisplay());
        $this->assertSame($expectedExitStatus, $res);
    }

    public function testDebugInvalidDirectory()
    {
        $kernel = $this->createMock(KernelInterface::class);
        $kernel->expects($this->once())
            ->method('getBundle')
            ->with($this->equalTo('dir'))
            ->willThrowException(new \InvalidArgumentException());

        $tester = $this->createCommandTester([], [], $kernel);

        $this->expectException(\InvalidArgumentException::class);

        $tester->execute(['locale' => 'en', 'bundle' => 'dir']);
    }

    public function testNoErrorWithOnlyMissingOptionAndNoResults()
    {
        $tester = $this->createCommandTester([], ['foo' => 'foo']);
        $res = $tester->execute(['locale' => 'en', '--only-missing' => true]);

        $this->assertSame(Command::SUCCESS, $res);
    }

    public function testNoErrorWithOnlyUnusedOptionAndNoResults()
    {
        $tester = $this->createCommandTester(['foo' => 'foo']);
        $res = $tester->execute(['locale' => 'en', '--only-unused' => true]);

        $this->assertSame(Command::SUCCESS, $res);
    }

    public function testDebugMessagesWithMarkup()
    {
        $tester = $this->createCommandTester(['<info>key.extracted</info></error>' => '<info>extracted</info></error>'], ['<info>key.loaded</info></error>' => '<info>loaded</info></error>']);
        $res = $tester->execute(['locale' => 'fr']);

        $this->assertSame(TranslationDebugCommand::EXIT_CODE_MISSING | TranslationDebugCommand::EXIT_CODE_UNUSED | TranslationDebugCommand::EXIT_CODE_FALLBACK, $res);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('<info>key.extracted</info></error>', $display);
        $this->assertStringContainsString('<info>key.loaded</info></error>', $display);
        $this->assertSame(2, substr_count($display, '<info>loaded</info></error>'));
    }

    #[DataProvider('provideBundleArguments')]
    public function testDebugPhpMessagesFromBundle(bool $useDirectory)
    {
        $bundlePath = $this->translationDir.'/bundle';
        $this->fs->dumpFile($bundlePath.'/src/Service.php', '<?php $translator->trans("bundle.used");');
        $this->fs->dumpFile($bundlePath.'/tests/fixtures/invalid.php', '<?php function');
        $this->fs->dumpFile($bundlePath.'-sibling/Service.php', '<?php $translator->trans("bundle.sibling");');

        $kernel = $this->createStub(KernelInterface::class);
        if ($useDirectory) {
            $this->fs->mkdir($bundlePath.'/translations');
            $kernel->method('getBundle')->willThrowException(new \InvalidArgumentException());
        } else {
            $kernel->method('getBundle')->willReturn($this->getBundle($bundlePath));
        }
        $kernel->method('getProjectDir')->willReturn($this->translationDir);
        $command = $this->createCommand([], ['bundle.used' => 'Used message'], $kernel, [], [
            $bundlePath.'/src/Service.php',
            $bundlePath.'-sibling/Service.php',
        ], new PhpAstExtractor([new TransMethodVisitor()]));
        $tester = new CommandTester($command);

        $exitCode = $tester->execute(['locale' => 'en', 'bundle' => $useDirectory ? $bundlePath : 'foo']);
        $this->assertSame(0, $exitCode & TranslationDebugCommand::EXIT_CODE_UNUSED);
        $this->assertSame(0, $exitCode & TranslationDebugCommand::EXIT_CODE_MISSING);
        $this->assertStringContainsString('bundle.used', $tester->getDisplay());
        $this->assertStringNotContainsString('bundle.sibling', $tester->getDisplay());
    }

    public static function provideBundleArguments(): iterable
    {
        yield 'registered bundle' => [false];
        yield 'explicit directory' => [true];
    }

    public function testJsonFormat()
    {
        $message = "Bonjour <info>monde</info>, \"Symfony\"!\n".str_repeat('é', 50);
        $tester = $this->createCommandTester(['missing' => 'missing', 'translated' => 'translated'], ['translated' => $message, 'unused' => 'Unused']);
        $status = $tester->execute(['locale' => 'fr', '--format' => 'json'], ['decorated' => true]);

        $this->assertSame(TranslationDebugCommand::EXIT_CODE_MISSING | TranslationDebugCommand::EXIT_CODE_UNUSED | TranslationDebugCommand::EXIT_CODE_FALLBACK, $status);
        $this->assertSame([
            ['state' => ['missing'], 'domain' => 'messages', 'id' => 'missing', 'message' => null, 'fallback' => ['en' => null]],
            ['state' => ['fallback'], 'domain' => 'messages', 'id' => 'translated', 'message' => $message, 'fallback' => ['en' => $message]],
            ['state' => ['unused', 'fallback'], 'domain' => 'messages', 'id' => 'unused', 'message' => 'Unused', 'fallback' => ['en' => 'Unused']],
        ], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('<info>monde</info>', $tester->getDisplay());
    }

    public function testJsonFormatSubstitutesInvalidUtf8AndPreservesNumericIds()
    {
        $tester = $this->createCommandTester([], [404 => "invalid \xE9"]);
        $this->assertSame(TranslationDebugCommand::EXIT_CODE_UNUSED, $tester->execute(['locale' => 'en', '--format' => 'json']));

        $entry = json_decode($tester->getDisplay(), false, 512, \JSON_THROW_ON_ERROR)[0];
        $this->assertSame('404', $entry->id);
        $this->assertSame("invalid \u{FFFD}", $entry->message);
        $this->assertInstanceOf(\stdClass::class, $entry->fallback);
        $this->assertSame([], (array) $entry->fallback);
    }

    public function testJsonFormatKeepsNumericDomainsAsStrings()
    {
        $extractor = $this->createStub(ExtractorInterface::class);
        $extractor->method('extract')->willReturnCallback(static fn ($path, $catalogue) => $catalogue->add(['foo' => 'foo'], '500'));
        $tester = new CommandTester($this->createCommand([], [], null, [], [], $extractor));
        $tester->execute(['locale' => 'en', '--format' => 'json']);

        $this->assertSame('500', json_decode($tester->getDisplay(), false, 512, \JSON_THROW_ON_ERROR)[0]->domain);
    }

    public function testJsonFormatWithNoMatchingMessages()
    {
        $tester = $this->createCommandTester([], ['foo' => 'foo']);
        $this->assertSame(Command::SUCCESS, $tester->execute(['locale' => 'en', '--only-missing' => true, '--format' => 'json']));
        $this->assertSame("[]\n", $tester->getDisplay(true));
    }

    public function testJsonFormatWithoutMessages()
    {
        $tester = $this->createCommandTester();
        $status = $tester->execute(['locale' => 'en', '--format' => 'json'], ['capture_stderr_separately' => true]);

        $this->assertSame(TranslationDebugCommand::EXIT_CODE_GENERAL_ERROR, $status);
        $this->assertSame("[]\n", $tester->getDisplay(true));
        $this->assertStringContainsString('No defined or extracted messages', $tester->getErrorOutput());
    }

    public function testJsonFormatFiltersMessages()
    {
        $tester = $this->createCommandTester(['missing' => 'missing'], ['unused' => 'Unused']);
        $status = $tester->execute(['locale' => 'en', '--domain' => 'messages', '--only-unused' => true, '--format' => 'json']);

        $this->assertSame(TranslationDebugCommand::EXIT_CODE_UNUSED, $status);
        $this->assertSame([
            ['state' => ['unused'], 'domain' => 'messages', 'id' => 'unused', 'message' => 'Unused', 'fallback' => []],
        ], json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testInvalidFormat()
    {
        $tester = $this->createCommandTester();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported format "xml". Supported formats are "txt", "json".');
        $tester->execute(['locale' => 'en', '--format' => 'xml']);
    }

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->translationDir = sys_get_temp_dir().'/sf_translation_'.hash('xxh32', __FILE__);
        $this->fs->remove($this->translationDir);
        $this->fs->mkdir($this->translationDir.'/translations');
        $this->fs->mkdir($this->translationDir.'/templates');
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->translationDir);
    }

    private function createCommandTester(array $extractedMessages = [], array $loadedMessages = [], ?KernelInterface $kernel = null, array $transPaths = [], array $codePaths = []): CommandTester
    {
        return new CommandTester($this->createCommand($extractedMessages, $loadedMessages, $kernel, $transPaths, $codePaths));
    }

    private function createCommand(array $extractedMessages = [], array $loadedMessages = [], ?KernelInterface $kernel = null, array $transPaths = [], array $codePaths = [], ?ExtractorInterface $extractor = null, array $bundles = [], array $enabledLocales = [], ?TranslationReader $loader = null): TranslationDebugCommand
    {
        $translator = new Translator('fr');
        $translator->setFallbackLocales(['en']);

        if (!$extractor) {
            $extractor = $this->createStub(ExtractorInterface::class);
            $extractor
                ->method('extract')
                ->willReturnCallback(
                    static function ($path, $catalogue) use ($extractedMessages) {
                        $catalogue->add($extractedMessages);
                    }
                );
        }

        if (!$loader) {
            $loader = $this->createStub(TranslationReader::class);
            $loader
                ->method('read')
                ->willReturnCallback(
                    static function ($path, $catalogue) use ($loadedMessages) {
                        $catalogue->add($loadedMessages);
                    }
                );
        }

        if (null === $kernel) {
            $returnValues = [
                ['foo', $this->getBundle($this->translationDir)],
                ['test', $this->getBundle('test')],
            ];
            $kernel = $this->createStub(KernelInterface::class);
            $kernel
                ->method('getBundle')
                ->willReturnMap($returnValues);
        }

        $kernel
            ->method('getBundles')
            ->willReturn($bundles);

        $container = new Container();
        $kernel
            ->method('getContainer')
            ->willReturn($container);

        $command = new TranslationDebugCommand($kernel, $translator, $loader, $extractor, $this->translationDir.'/translations', $this->translationDir.'/templates', $transPaths, $codePaths, $enabledLocales);

        $application = new Application();
        $application->addCommand($command);

        return $application->find('debug:translation');
    }

    private function getBundle($path, string $name = '', ?string $alias = null)
    {
        $bundle = $this->createStub(BundleInterface::class);
        $bundle
            ->method('getPath')
            ->willReturn($path)
        ;
        $bundle
            ->method('getName')
            ->willReturn($name)
        ;

        if (null !== $alias) {
            $extension = $this->createStub(ExtensionInterface::class);
            $extension
                ->method('getAlias')
                ->willReturn($alias)
            ;
            $bundle
                ->method('getContainerExtension')
                ->willReturn($extension)
            ;
        }

        return $bundle;
    }

    #[DataProvider('provideCompletionSuggestions')]
    public function testComplete(array $input, array $expectedSuggestions)
    {
        $extractedMessagesWithDomains = [
            'messages' => [
                'foo' => 'foo',
            ],
            'validators' => [
                'foo' => 'foo',
            ],
            'custom_domain' => [
                'foo' => 'foo',
            ],
        ];
        $extractor = $this->createStub(ExtractorInterface::class);
        $extractor
            ->method('extract')
            ->willReturnCallback(
                static function ($path, $catalogue) use ($extractedMessagesWithDomains) {
                    foreach ($extractedMessagesWithDomains as $domain => $message) {
                        $catalogue->add($message, $domain);
                    }
                }
            );

        $tester = new CommandCompletionTester($this->createCommand([], [], null, [], [], $extractor, [$this->getBundle('foo', 'FooBundle', 'foo')], ['fr', 'nl']));
        $suggestions = $tester->complete($input);
        $this->assertSame($expectedSuggestions, $suggestions);
    }

    public static function provideCompletionSuggestions(): iterable
    {
        yield 'locale' => [
            [''],
            ['fr', 'nl'],
        ];

        yield 'bundle' => [
            ['fr', '--domain', 'messages', ''],
            ['FooBundle', 'foo'],
        ];

        yield 'option --format' => [
            ['en', '--format', ''],
            ['txt', 'json'],
        ];

        yield 'option --domain' => [
            ['en', '--domain', ''],
            ['messages', 'validators', 'custom_domain'],
        ];
    }
}
