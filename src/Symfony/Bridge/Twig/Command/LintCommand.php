<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Twig\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\CI\GithubActionReporter;
use Symfony\Component\Console\CI\GitlabCiReporter;
use Symfony\Component\Console\CI\JunitReporter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Finder\Finder;
use Twig\Environment;
use Twig\Error\Error;
use Twig\Loader\ArrayLoader;
use Twig\Loader\FilesystemLoader;
use Twig\Source;

/**
 * Command that will validate your template syntax and output encountered errors.
 *
 * @author Marc Weistroff <marc.weistroff@sensiolabs.com>
 * @author Jérôme Tamarelle <jerome@tamarelle.net>
 */
#[AsCommand(name: 'lint:twig', description: 'Lint a Twig template and outputs encountered errors')]
class LintCommand extends Command
{
    private array $excludes;
    private string $format;

    public function __construct(
        private Environment $twig,
        private array $namePatterns = ['*.twig'],
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('format', null, InputOption::VALUE_REQUIRED, \sprintf('The output format ("%s")', implode('", "', $this->getAvailableFormatOptions())))
            ->addOption('show-deprecations', null, InputOption::VALUE_NONE, 'Show deprecations as errors')
            ->addArgument('filename', InputArgument::IS_ARRAY, 'A file, a directory or "-" for reading from STDIN')
            ->addOption('excludes', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Excluded directories', [])
            ->setHelp(<<<'EOF'
                The <info>%command.name%</info> command lints a template and outputs to STDOUT
                the first encountered syntax error.

                You can validate the syntax of contents passed from STDIN:

                  <info>cat filename | %command.invocation% -</info>

                Or the syntax of a file:

                  <info>%command.invocation% filename</info>

                Or of a whole directory:

                  <info>%command.invocation% dirname</info>

                The <info>--format</info> option specifies the format of the command output:

                  <info>%command.invocation% dirname --format=json</info>

                EOF
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $filenames = $input->getArgument('filename');
        $showDeprecations = $input->getOption('show-deprecations');
        $this->excludes = $input->getOption('excludes');
        $this->format = $input->getOption('format') ?? (GithubActionReporter::isGithubActionEnvironment() ? 'github' : 'txt');

        if (['-'] === $filenames) {
            return $this->display($input, $output, $io, [$this->validate(file_get_contents('php://stdin'), 'Standard Input', $showDeprecations)]);
        }

        if (!$filenames) {
            $loader = $this->twig->getLoader();
            if ($loader instanceof FilesystemLoader) {
                $paths = [];
                foreach ($loader->getNamespaces() as $namespace) {
                    $paths[] = $loader->getPaths($namespace);
                }
                $filenames = array_merge(...$paths);
            }

            if (!$filenames) {
                throw new RuntimeException('Please provide a filename or pipe template content to STDIN.');
            }
        }

        return $this->display($input, $output, $io, $this->getFilesInfo($filenames, $showDeprecations));
    }

    private function getFilesInfo(array $filenames, bool $showDeprecations): array
    {
        $filesInfo = [];
        foreach ($filenames as $filename) {
            foreach ($this->findFiles($filename) as $file) {
                $filesInfo[] = $this->validate(file_get_contents($file), $file, $showDeprecations);
            }
        }

        return $filesInfo;
    }

    protected function findFiles(string $filename): iterable
    {
        if (is_file($filename)) {
            return [$filename];
        } elseif (is_dir($filename)) {
            return Finder::create()->files()->in($filename)->name($this->namePatterns)->exclude($this->excludes);
        }

        throw new RuntimeException(\sprintf('File or directory "%s" is not readable.', $filename));
    }

    private function validate(string $template, string $file, bool $collectDeprecation): array
    {
        $deprecations = [];
        if ($collectDeprecation) {
            $prevErrorHandler = set_error_handler(static function ($level, $message, $fileName, $line) use (&$prevErrorHandler, &$deprecations, $file) {
                if (\E_USER_DEPRECATED === $level) {
                    $templateLine = 0;
                    if (preg_match('/ at line (\d+)[ .]/', $message, $matches)) {
                        $templateLine = $matches[1];
                    }

                    $deprecations[] = ['message' => $message, 'file' => $file, 'line' => $templateLine];

                    return true;
                }

                return $prevErrorHandler ? $prevErrorHandler($level, $message, $fileName, $line) : false;
            });
        }

        $realLoader = $this->twig->getLoader();
        try {
            $temporaryLoader = new ArrayLoader([$file => $template]);
            $this->twig->setLoader($temporaryLoader);
            $nodeTree = $this->twig->parse($this->twig->tokenize(new Source($template, $file)));
            $this->twig->compile($nodeTree);
            $this->twig->setLoader($realLoader);
        } catch (Error $e) {
            $this->twig->setLoader($realLoader);

            return ['template' => $template, 'file' => $file, 'line' => $e->getTemplateLine(), 'valid' => false, 'exception' => $e];
        } finally {
            if ($collectDeprecation) {
                restore_error_handler();
            }
        }

        return ['template' => $template, 'file' => $file, 'deprecations' => $deprecations, 'valid' => true];
    }

    private function display(InputInterface $input, OutputInterface $output, SymfonyStyle $io, array $files): int
    {
        return match ($this->format) {
            'txt' => $this->displayTxt($output, $io, $files),
            'json' => $this->displayJson($output, $files),
            'github' => $this->displayTxt($output, $io, $files, true),
            'gitlab' => $this->displayGitlab($output, $files),
            'junit' => class_exists(JunitReporter::class)
                ? $this->displayJunit($output, $files)
                : throw new InvalidArgumentException('The "junit" format requires symfony/console 8.3 or higher.'),
            default => throw new InvalidArgumentException(\sprintf('Supported formats are "%s".', implode('", "', $this->getAvailableFormatOptions()))),
        };
    }

    private function displayTxt(OutputInterface $output, SymfonyStyle $io, array $filesInfo, bool $errorAsGithubAnnotations = false): int
    {
        $errors = 0;
        $githubReporter = $errorAsGithubAnnotations ? new GithubActionReporter($output) : null;
        $deprecations = array_merge(...array_column($filesInfo, 'deprecations'));

        foreach ($deprecations as $deprecation) {
            $this->renderDeprecation($io, $deprecation['line'], $deprecation['message'], $deprecation['file'], $githubReporter);
        }

        foreach ($filesInfo as $info) {
            if ($info['valid'] && $output->isVerbose()) {
                $io->comment('<info>OK</info>'.($info['file'] ? \sprintf(' in %s', OutputFormatter::escape($info['file'])) : ''));
            } elseif (!$info['valid']) {
                ++$errors;
                $this->renderException($io, $info['template'], $info['exception'], $info['file'], $githubReporter);
            }
        }

        if (0 === $errors) {
            $io->success(\sprintf('All %d Twig files contain valid syntax.', \count($filesInfo)));
        } else {
            $io->warning(\sprintf('%d Twig files have valid syntax and %d contain errors.', \count($filesInfo) - $errors, $errors));
        }

        return !$deprecations && !$errors ? 0 : 1;
    }

    private function displayGitlab(OutputInterface $output, array $filesInfo): int
    {
        $reporter = new GitlabCiReporter($output, 'twig-lint');
        $deprecations = array_merge(...array_column($filesInfo, 'deprecations'));
        $errors = 0;

        foreach ($deprecations as $deprecation) {
            $reporter->error($deprecation['message'], $deprecation['file'], $deprecation['line'] <= 0 ? null : (int) $deprecation['line']);
        }

        foreach ($filesInfo as $info) {
            if (!$info['valid']) {
                ++$errors;
                $line = $info['exception']->getTemplateLine();
                $reporter->error($info['exception']->getRawMessage(), $info['file'], $line <= 0 ? null : $line);
            }
        }

        $reporter->write();

        return !$deprecations && !$errors ? 0 : 1;
    }

    private function displayJson(OutputInterface $output, array $filesInfo): int
    {
        $errors = 0;

        array_walk($filesInfo, static function (&$v) use (&$errors) {
            $v['file'] = (string) $v['file'];
            unset($v['template']);
            if (!$v['valid']) {
                $v['message'] = $v['exception']->getMessage();
                unset($v['exception']);
                ++$errors;
            }
        });

        $output->writeln(json_encode($filesInfo, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);

        return min($errors, 1);
    }

    private function displayJunit(OutputInterface $output, array $filesInfo): int
    {
        $failures = 0;
        $reporter = new JunitReporter($output, 'lint:twig');

        foreach ($filesInfo as $info) {
            $file = (string) $info['file'];

            if (!$info['valid']) {
                ++$failures;
                $reporter->fail($file, $info['exception']->getRawMessage(), $info['exception']->getMessage());
            } elseif ($info['deprecations']) {
                ++$failures;
                $reporter->fail($file, \sprintf('%d deprecation(s) found', \count($info['deprecations'])), implode("\n", \array_map(static fn (array $deprecation) => \sprintf('Line %d: %s', $deprecation['line'], $deprecation['message']), $info['deprecations'])), 'deprecation');
            } else {
                $reporter->pass($file);
            }
        }

        $reporter->write();

        return min($failures, 1);
    }

    private function renderDeprecation(SymfonyStyle $output, int $line, string $message, string $file, ?GithubActionReporter $githubReporter): void
    {
        $githubReporter?->error($message, $file, $line <= 0 ? null : $line);

        if ($file) {
            $output->text(\sprintf('<info> DEPRECATION </info> in %s (line %s)', OutputFormatter::escape($file), $line));
        } else {
            $output->text(\sprintf('<info> DEPRECATION </info> (line %s)', $line));
        }

        $output->text(\sprintf('<info> >> %s</info> ', OutputFormatter::escape($message)));
    }

    private function renderException(SymfonyStyle $output, string $template, Error $exception, ?string $file = null, ?GithubActionReporter $githubReporter = null): void
    {
        $line = $exception->getTemplateLine();

        $githubReporter?->error($exception->getRawMessage(), $file, $line <= 0 ? null : $line);

        if ($file) {
            $output->text(\sprintf('<error> ERROR </error> in %s (line %s)', OutputFormatter::escape($file), $line));
        } else {
            $output->text(\sprintf('<error> ERROR </error> (line %s)', $line));
        }

        // If the line is not known (this might happen for deprecations if we fail at detecting the line for instance),
        // we render the message without context, to ensure the message is displayed.
        if ($line <= 0) {
            $output->text(\sprintf('<error> >> %s</error> ', OutputFormatter::escape($exception->getRawMessage())));

            return;
        }

        foreach ($this->getContext($template, $line) as $lineNumber => $code) {
            $output->text(\sprintf(
                '%s %-6s %s',
                $lineNumber === $line ? '<error> >> </error>' : '    ',
                $lineNumber,
                OutputFormatter::escape($code)
            ));
            if ($lineNumber === $line) {
                $output->text(\sprintf('<error> >> %s</error> ', OutputFormatter::escape($exception->getRawMessage())));
            }
        }
    }

    private function getContext(string $template, int $line, int $context = 3): array
    {
        $lines = explode("\n", $template);

        $position = max(0, $line - $context);
        $max = min(\count($lines), $line - 1 + $context);

        $result = [];
        while ($position < $max) {
            $result[$position + 1] = $lines[$position];
            ++$position;
        }

        return $result;
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestOptionValuesFor('format')) {
            $suggestions->suggestValues($this->getAvailableFormatOptions());
        } elseif ($input->mustSuggestArgumentValuesFor('filename') && method_exists($suggestions, 'suggestPaths')) {
            $extensions = [];
            foreach ($this->namePatterns as $pattern) {
                // Finder also accepts arbitrary globs and regular expressions.
                if (!preg_match('/^\*\.([a-zA-Z0-9][a-zA-Z0-9_.+-]*)$/D', $pattern, $matches)) {
                    $suggestions->suggestPaths();

                    return;
                }
                $extensions[] = $matches[1];
            }
            $suggestions->suggestPaths(...$extensions);
        }
    }

    /** @return string[] */
    private function getAvailableFormatOptions(): array
    {
        $formats = ['txt', 'json', 'github', 'gitlab'];

        if (class_exists(JunitReporter::class)) {
            $formats[] = 'junit';
        }

        return $formats;
    }
}
