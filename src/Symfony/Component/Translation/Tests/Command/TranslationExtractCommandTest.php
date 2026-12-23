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
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Translation\Command\TranslationExtractCommand;
use Symfony\Component\Translation\Extractor\ExtractorInterface;
use Symfony\Component\Translation\Extractor\PhpAstExtractor;
use Symfony\Component\Translation\Extractor\Visitor\TransMethodVisitor;
use Symfony\Component\Translation\MessageCatalogue;
use Symfony\Component\Translation\MessageCatalogueInterface;
use Symfony\Component\Translation\Reader\TranslationReader;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Translation\Writer\TranslationWriter;

class TranslationExtractCommandTest extends TestCase
{
    private Filesystem $fs;
    private string $translationDir;

    public function testDumpMessagesAndClean()
    {
        $tester = $this->createCommandTester(['messages' => ['foo' => 'foo']]);
        $tester->execute(['command' => 'translation:extract', 'locale' => 'en', 'bundle' => 'foo', '--dump-messages' => true, '--clean' => true]);
        $this->assertMatchesRegularExpression('/foo/', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/1 message was successfully extracted/', $tester->getDisplay());
    }

    public function testDumpMessagesAsTreeAndClean()
    {
        $tester = $this->createCommandTester(['messages' => ['foo' => 'foo']]);
        $tester->execute(['command' => 'translation:extract', 'locale' => 'en', 'bundle' => 'foo', '--dump-messages' => true, '--clean' => true, '--as-tree' => 1]);
        $this->assertMatchesRegularExpression('/foo/', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/1 message was successfully extracted/', $tester->getDisplay());
    }

    public function testDumpSortedMessagesAndClean()
    {
        $tester = $this->createCommandTester(['messages' => ['foo' => 'foo', 'test' => 'test', 'bar' => 'bar']]);
        $tester->execute(['command' => 'translation:extract', 'locale' => 'en', 'bundle' => 'foo', '--dump-messages' => true, '--clean' => true, '--sort' => 'asc']);
        $this->assertMatchesRegularExpression("/\*bar\*foo\*test/", preg_replace('/\s+/', '', $tester->getDisplay()));
        $this->assertMatchesRegularExpression('/3 messages were successfully extracted/', $tester->getDisplay());
    }

    public function testDumpReverseSortedMessagesAndClean()
    {
        $tester = $this->createCommandTester(['messages' => ['foo' => 'foo', 'test' => 'test', 'bar' => 'bar']]);
        $tester->execute(['command' => 'translation:extract', 'locale' => 'en', 'bundle' => 'foo', '--dump-messages' => true, '--clean' => true, '--sort' => 'desc']);
        $this->assertMatchesRegularExpression("/\*test\*foo\*bar/", preg_replace('/\s+/', '', $tester->getDisplay()));
        $this->assertMatchesRegularExpression('/3 messages were successfully extracted/', $tester->getDisplay());
    }

    public function testDumpSortWithoutValueAndClean()
    {
        $tester = $this->createCommandTester(['messages' => ['foo' => 'foo', 'test' => 'test', 'bar' => 'bar']]);
        $tester->execute(['command' => 'translation:extract', 'locale' => 'en', 'bundle' => 'foo', '--dump-messages' => true, '--clean' => true, '--sort']);
        $this->assertMatchesRegularExpression("/\*bar\*foo\*test/", preg_replace('/\s+/', '', $tester->getDisplay()));
        $this->assertMatchesRegularExpression('/3 messages were successfully extracted/', $tester->getDisplay());
    }

    public function testDumpWrongSortAndClean()
    {
        $tester = $this->createCommandTester(['messages' => ['foo' => 'foo', 'test' => 'test', 'bar' => 'bar']]);
        $tester->execute(['command' => 'translation:extract', 'locale' => 'en', 'bundle' => 'foo', '--dump-messages' => true, '--clean' => true, '--sort' => 'test']);
        $this->assertMatchesRegularExpression('/\[ERROR\] Wrong sort order/', $tester->getDisplay());
    }

    public function testDumpMessagesAndCleanInRootDirectory()
    {
        $tester = $this->createCommandTester(['messages' => ['foo' => 'foo']], [], null, [$this->translationDir.'/trans'], [$this->translationDir.'/views']);
        $tester->execute(['command' => 'translation:extract', 'locale' => 'en', '--dump-messages' => true, '--clean' => true]);
        $this->assertMatchesRegularExpression('/foo/', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/1 message was successfully extracted/', $tester->getDisplay());
    }

    public function testDumpTwoMessagesAndClean()
    {
        $tester = $this->createCommandTester(['messages' => ['foo' => 'foo', 'bar' => 'bar']]);
        $tester->execute(['command' => 'translation:extract', 'locale' => 'en', 'bundle' => 'foo', '--dump-messages' => true, '--clean' => true]);
        $this->assertMatchesRegularExpression('/foo/', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/bar/', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/2 messages were successfully extracted/', $tester->getDisplay());
    }

    public function testDumpMessagesForSpecificDomain()
    {
        $tester = $this->createCommandTester(['messages' => ['foo' => 'foo'], 'mydomain' => ['bar' => 'bar']]);
        $tester->execute(['command' => 'translation:extract', 'locale' => 'en', 'bundle' => 'foo', '--dump-messages' => true, '--clean' => true, '--domain' => 'mydomain']);
        $this->assertMatchesRegularExpression('/bar/', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/1 message was successfully extracted/', $tester->getDisplay());
    }

    public function testWriteMessages()
    {
        $tester = $this->createCommandTester(['messages' => ['foo' => 'foo', 'test' => 'test', 'bar' => 'bar']], writerMessages: ['foo', 'test', 'bar']);
        $tester->execute(['command' => 'translation:extract', 'locale' => 'en', 'bundle' => 'foo', '--force' => true]);
        $this->assertMatchesRegularExpression('/Translation files were successfully updated./', $tester->getDisplay());
    }

    #[DataProvider('provideXliffFormats')]
    public function testWriteXliffMessages(string $format, string $version)
    {
        $tester = $this->createCommandTester(['messages' => ['foo' => 'foo']], [], null, [], [], ['foo'], null, $version);
        $tester->execute(['command' => 'translation:extract', 'locale' => 'en', 'bundle' => 'foo', '--force' => true, '--dump-messages' => true, '--format' => $format]);

        $tester->assertCommandIsSuccessful();
        $this->assertStringContainsString('Xliff output version is '.$version, $tester->getDisplay());
    }

    public static function provideXliffFormats(): iterable
    {
        yield ['xlf12', '1.2'];
        yield ['xlf20', '2.0'];
        yield ['xlf21', '2.1'];
        yield ['xlf22', '2.2'];
    }

    public function testWriteSortMessages()
    {
        $tester = $this->createCommandTester(['messages' => ['foo' => 'foo', 'test' => 'test', 'bar' => 'bar']], writerMessages: ['bar', 'foo', 'test']);
        $tester->execute(['command' => 'translation:extract', 'locale' => 'en', 'bundle' => 'foo', '--force' => true, '--sort' => 'asc']);
        $this->assertMatchesRegularExpression('/Translation files were successfully updated./', $tester->getDisplay());
    }

    public function testWriteReverseSortedMessages()
    {
        $tester = $this->createCommandTester(['messages' => ['foo' => 'foo', 'test' => 'test', 'bar' => 'bar']], writerMessages: ['test', 'foo', 'bar']);
        $tester->execute(['command' => 'translation:extract', 'locale' => 'en', 'bundle' => 'foo', '--force' => true, '--sort' => 'desc']);
        $this->assertMatchesRegularExpression('/Translation files were successfully updated./', $tester->getDisplay());
    }

    public function testWriteMessagesInRootDirectory()
    {
        $tester = $this->createCommandTester(['messages' => ['foo' => 'foo']]);
        $tester->execute(['command' => 'translation:extract', 'locale' => 'en', '--force' => true]);
        $this->assertMatchesRegularExpression('/Translation files were successfully updated./', $tester->getDisplay());
    }

    public function testWriteMessagesForSpecificDomain()
    {
        $tester = $this->createCommandTester(['messages' => ['foo' => 'foo'], 'mydomain' => ['bar' => 'bar']]);
        $tester->execute(['command' => 'translation:extract', 'locale' => 'en', 'bundle' => 'foo', '--force' => true, '--domain' => 'mydomain']);
        $this->assertMatchesRegularExpression('/Translation files were successfully updated./', $tester->getDisplay());
    }

    #[DataProvider('provideFilteringOptions')]
    public function testWriteMessagesWithSameTextAsIntlIcuMessages(array $options)
    {
        $tester = $this->createCommandTester([], ['messages' => ['foo' => 'same'], 'messages+intl-icu' => ['bar' => 'same']], writerMessages: ['bar', 'foo']);
        $tester->execute(['command' => 'translation:extract', 'locale' => 'en', 'bundle' => 'foo', '--force' => true] + $options);
        $this->assertMatchesRegularExpression('/Translation files were successfully updated./', $tester->getDisplay());
    }

    public static function provideFilteringOptions(): iterable
    {
        yield 'sort' => [['--sort' => 'asc']];
        yield 'domain' => [['--domain' => 'messages']];
    }

    public function testFilterDuplicateTransPaths()
    {
        $transPaths = [
            $this->translationDir.'/a/test/folder/with/a/subfolder',
            $this->translationDir.'/a/test/folder/',
            $this->translationDir.'/a/test/folder/with/a/subfolder/and/a/file.txt',
            $this->translationDir.'/a/different/test/folder',
        ];

        foreach ($transPaths as $transPath) {
            if (realpath($transPath)) {
                continue;
            }

            if (preg_match('/\.[a-z]+$/', $transPath)) {
                if (!realpath(\dirname($transPath))) {
                    mkdir(\dirname($transPath), 0o777, true);
                }

                touch($transPath);
            } else {
                mkdir($transPath, 0o777, true);
            }
        }

        $command = $this->createStub(TranslationExtractCommand::class);

        $method = new \ReflectionMethod(TranslationExtractCommand::class, 'filterDuplicateTransPaths');

        $filteredTransPaths = $method->invoke($command, $transPaths);

        $expectedPaths = [
            realpath($this->translationDir.'/a/different/test/folder'),
            realpath($this->translationDir.'/a/test/folder'),
        ];

        $this->assertEquals($expectedPaths, $filteredTransPaths);
    }

    #[DataProvider('removeNoFillProvider')]
    public function testRemoveNoFillTranslationsMethod($noFillCounter, $messages)
    {
        // Preparing mock
        $operation = $this->createMock(MessageCatalogueInterface::class);
        $operation
            ->method('getDomains')
            ->willReturn(['messages']);
        $operation
            ->method('all')
            ->willReturnMap([
                ['messages', $messages],
            ]);
        $operation
            ->expects($this->exactly($noFillCounter))
            ->method('set');

        // Calling private method
        $translationUpdate = $this->createStub(TranslationExtractCommand::class);
        $reflection = new \ReflectionObject($translationUpdate);
        $method = $reflection->getMethod('removeNoFillTranslations');
        $method->invokeArgs($translationUpdate, [$operation]);
    }

    public function testRemoveNoFillTranslationsAcrossAllDomains()
    {
        $operation = $this->createMock(MessageCatalogueInterface::class);
        $operation
            ->method('getDomains')
            ->willReturn(['messages', 'validators', 'validators+intl-icu']);
        $operation
            ->method('all')
            ->willReturnMap([
                ['messages', ['greeting' => "\0NoFill\0Hello"]],
                ['validators', ['err' => 'plain error']],
                ['validators+intl-icu', ['desc' => "\0NoFill\0Description is mandatory"]],
            ]);

        $calls = [];
        $operation
            ->expects($this->exactly(2))
            ->method('set')
            ->willReturnCallback(static function ($id, $translation, $domain) use (&$calls): void {
                $calls[] = [$id, $translation, $domain];
            });

        $translationUpdate = $this->createStub(TranslationExtractCommand::class);
        $reflection = new \ReflectionObject($translationUpdate);
        $method = $reflection->getMethod('removeNoFillTranslations');
        $method->invokeArgs($translationUpdate, [$operation]);

        $this->assertSame([
            ['greeting', '', 'messages'],
            ['desc', '', 'validators+intl-icu'],
        ], $calls);
    }

    public static function removeNoFillProvider(): array
    {
        return [
            [0, []],
            [0, ['foo' => 'foo', 'bar' => 'bar', 'baz' => 'baz']],
            [0, ['foo' => "\0foo"]],
            [0, ['foo' => "foo\0NoFill\0"]],
            [0, ['foo' => "f\0NoFill\000"]],
            [0, ['foo' => 'foo', 'bar' => 'bar']],
            [1, ['foo' => "\0NoFill\0foo"]],
            [1, ['foo' => "\0NoFill\0foo", 'bar' => 'bar']],
            [1, ['foo' => 'foo', 'bar' => "\0NoFill\0bar"]],
            [2, ['foo' => "\0NoFill\0foo", 'bar' => "\0NoFill\0bar"]],
            [3, ['foo' => "\0NoFill\0foo", 'bar' => "\0NoFill\0bar", 'baz' => "\0NoFill\0baz"]],
        ];
    }

    #[DataProvider('provideBundleTemplateDirectories')]
    public function testExtractPhpMessagesFromBundle(?string $templateDirectory, bool $useDirectory = false)
    {
        $bundlePath = $this->translationDir.'/bundle';
        $this->fs->dumpFile($bundlePath.'/Service.php', '<?php $translator->trans("bundle.root");');
        $this->fs->dumpFile($bundlePath.'/src/Service.php', '<?php $translator->trans("bundle.src");');
        $this->fs->dumpFile($bundlePath.'/tests/fixtures/invalid.php', '<?php function');
        $this->fs->dumpFile($bundlePath.'/vendor/Service.php', '<?php $translator->trans("bundle.vendor");');
        $this->fs->dumpFile($bundlePath.'-sibling/Service.php', '<?php $translator->trans("bundle.sibling");');
        $this->fs->dumpFile($this->translationDir.'/templates/page.php', '<?php $translator->trans("application.template");');
        $this->fs->dumpFile($this->translationDir.'/src/Service.php', '<?php $translator->trans("application.source");');
        $this->fs->dumpFile($this->translationDir.'/other-bundle/Service.php', '<?php $translator->trans("other.bundle");');
        if (null !== $templateDirectory) {
            $this->fs->dumpFile($bundlePath.'/'.$templateDirectory.'/page.php', '<?php $translator->trans("bundle.template");');
        }
        $kernel = $this->createStub(KernelInterface::class);
        if ($useDirectory) {
            $this->fs->mkdir($bundlePath.'/translations');
            $kernel->method('getBundle')->willThrowException(new \InvalidArgumentException());
        } else {
            $kernel->method('getBundle')->willReturn($this->getBundle($bundlePath));
        }
        $kernel->method('getProjectDir')->willReturn($this->translationDir);
        $tester = $this->createCommandTester([], [], $kernel, [], [
            $bundlePath.'/Service.php',
            $bundlePath.'/src/Service.php',
            $bundlePath.'-sibling/Service.php',
            $this->translationDir.'/src/Service.php',
            $this->translationDir.'/other-bundle/Service.php',
        ], null, new PhpAstExtractor([new TransMethodVisitor()]));

        $this->assertSame(0, $tester->execute(['locale' => 'en', 'bundle' => $useDirectory ? $bundlePath : 'foo', '--dump-messages' => true, '--clean' => true]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('bundle.root', $display);
        $this->assertStringContainsString('bundle.src', $display);
        if ($useDirectory) {
            $this->assertStringNotContainsString('application.template', $display);
        } else {
            $this->assertStringContainsString('application.template', $display);
        }
        $this->assertStringNotContainsString('application.source', $display);
        $this->assertStringNotContainsString('other.bundle', $display);
        $this->assertStringNotContainsString('bundle.vendor', $display);
        $this->assertStringNotContainsString('bundle.sibling', $display);
        if (null !== $templateDirectory) {
            $this->assertStringContainsString('bundle.template', $display);
        }
        $this->assertStringContainsString((null !== $templateDirectory && !$useDirectory ? '4' : '3').' messages were successfully extracted', $display);
    }

    public static function provideBundleTemplateDirectories(): iterable
    {
        yield 'modern bundle' => ['templates'];
        yield 'legacy bundle' => ['Resources/views'];
        yield 'bundle without templates' => [null];
        yield 'explicit directory' => ['templates', true];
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

    private function createCommandTester($extractedMessages = [], $loadedMessages = [], ?KernelInterface $kernel = null, array $transPaths = [], array $codePaths = [], ?array $writerMessages = null, ?ExtractorInterface $extractor = null, ?string $xliffVersion = null): CommandTester
    {
        $translator = new Translator('fr');
        $translator->setFallbackLocales(['en']);

        if (null === $extractor) {
            $extractor = $this->createStub(ExtractorInterface::class);
            $extractor
                ->method('extract')
                ->willReturnCallback(
                    static function ($path, $catalogue) use ($extractedMessages) {
                        foreach ($extractedMessages as $domain => $messages) {
                            $catalogue->add($messages, $domain);
                        }
                    }
                );
        }

        $loader = $this->createStub(TranslationReader::class);
        $loader
            ->method('read')
            ->willReturnCallback(
                static function ($path, $catalogue) use ($loadedMessages) {
                    foreach ($loadedMessages as $domain => $messages) {
                        $catalogue->add($messages, $domain);
                    }
                }
            );

        $writer = $this->createStub(TranslationWriter::class);
        $writer
            ->method('getFormats')
            ->willReturn(
                ['xlf', 'yml', 'yaml']
            );
        if (null !== $writerMessages) {
            $writer
                ->method('write')
                ->willReturnCallback(
                    function (MessageCatalogue $catalogue, string $format, array $options) use ($writerMessages, $xliffVersion) {
                        $this->assertSame($writerMessages, array_keys($catalogue->all()['messages']));
                        if (null !== $xliffVersion) {
                            $this->assertSame('xlf', $format);
                            $this->assertSame($xliffVersion, $options['xliff_version']);
                        }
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
            ->willReturn([]);

        $container = new Container();
        $kernel
            ->method('getContainer')
            ->willReturn($container);

        $command = new TranslationExtractCommand($kernel, $writer, $loader, $extractor, 'en', $this->translationDir.'/translations', $this->translationDir.'/templates', $transPaths, $codePaths);

        $application = new Application();
        $application->addCommand($command);

        return new CommandTester($application->find('translation:extract'));
    }

    private function getBundle($path)
    {
        $bundle = $this->createStub(BundleInterface::class);
        $bundle
            ->method('getPath')
            ->willReturn($path)
        ;

        return $bundle;
    }
}
