<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Yaml\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\CI\GithubActionReporter;
use Symfony\Component\Console\CI\GitlabCiReporter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Exception\LogicException;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Exception\RuntimeException as YamlRuntimeException;
use Symfony\Component\Yaml\Parser;
use Symfony\Component\Yaml\Schema\FileHeaderSchemaResolver;
use Symfony\Component\Yaml\Schema\FileUri;
use Symfony\Component\Yaml\Schema\SchemaResolverInterface;
use Symfony\Component\Yaml\Schema\SchemaValidator;
use Symfony\Component\Yaml\Schema\SchemaValidatorInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Validates YAML files syntax and outputs encountered errors.
 *
 * @author Grégoire Pineau <lyrixx@lyrixx.info>
 * @author Robin Chalas <robin.chalas@gmail.com>
 */
#[AsCommand(name: 'lint:yaml', description: 'Lint a YAML file and outputs encountered errors')]
class LintCommand extends Command
{
    private Parser $parser;
    private ?string $format = null;
    private bool $displayCorrectFiles;
    private ?\Closure $directoryIteratorProvider;
    private ?\Closure $isReadableProvider;
    private ?string $schema = null;
    private bool $checkSchema = false;
    private bool $requireSchema = false;
    private SchemaResolverInterface $schemaResolver;
    private SchemaValidatorInterface $schemaValidator;
    private string $baseDir;

    /**
     * @param SchemaResolverInterface|null  $schemaResolver  Resolves the schema of the files that do not force one
     * @param SchemaValidatorInterface|null $schemaValidator The validator that checks the content against its JSON Schema
     * @param string|null                   $baseDir         The directory schema paths are displayed relative to
     */
    public function __construct(?string $name = null, ?callable $directoryIteratorProvider = null, ?callable $isReadableProvider = null, ?SchemaResolverInterface $schemaResolver = null, ?SchemaValidatorInterface $schemaValidator = null, ?string $baseDir = null)
    {
        $this->directoryIteratorProvider = null === $directoryIteratorProvider ? null : $directoryIteratorProvider(...);
        $this->isReadableProvider = null === $isReadableProvider ? null : $isReadableProvider(...);
        $this->schemaResolver = $schemaResolver ?? new FileHeaderSchemaResolver();
        $this->schemaValidator = $schemaValidator ?? new SchemaValidator();
        $this->baseDir = $baseDir ?? (getcwd() ?: '');

        // configure() reads the validator to set the default of the --check-schema option
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $schemaHelp = $this->schemaValidator->isSupported()
            ? <<<'EOF'
                The content of each file is also validated against its JSON Schema, if it has
                one and the schema is a local file. A schema can be declared inside the file
                itself with a header, resolved relative to the file location:
                EOF
            : <<<'EOF'
                Install the "opis/json-schema" package to also validate the content of each
                file against its JSON Schema, if it has one and the schema is a local file. A
                schema can be declared inside the file itself with a header, resolved relative
                to the file location:
                EOF;

        $this
            ->addArgument('filename', InputArgument::IS_ARRAY, 'A file, a directory or "-" for reading from STDIN')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, \sprintf('The output format ("%s")', implode('", "', $this->getAvailableFormatOptions())))
            ->addOption('exclude', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Path(s) to exclude')
            ->addOption('parse-tags', null, InputOption::VALUE_NEGATABLE, 'Parse custom tags', null)
            ->addOption('check-schema', null, InputOption::VALUE_NEGATABLE, 'Validate the content against its JSON Schema', $this->schemaValidator->isSupported())
            ->addOption('schema', null, InputOption::VALUE_REQUIRED, 'The JSON Schema file to validate all files against')
            ->setHelp(<<<EOF
                The <info>%command.name%</info> command lints a YAML file and outputs to STDOUT
                the first encountered syntax error.

                You can validates YAML contents passed from STDIN:

                  <info>cat filename | %command.invocation% -</info>

                You can also validate the syntax of a file:

                  <info>%command.invocation% filename</info>

                Or of a whole directory:

                  <info>%command.invocation% dirname</info>

                The <info>--format</info> option specifies the format of the command output:

                  <info>%command.invocation% dirname --format=json</info>

                You can also exclude one or more specific files:

                  <info>%command.invocation% dirname --exclude="dirname/foo.yaml" --exclude="dirname/bar.yaml"</info>

                {$schemaHelp}

                  <info># yaml-language-server: \$schema=schema.json</info>
                  <info># \$schema: schema.json</info>

                Use <info>none</info> as the location to skip this validation for the file.

                The <info>--check-schema</info> option makes this validation mandatory: it fails
                when a schema cannot be loaded.
                The <info>--no-check-schema</info> option only checks the syntax:

                  <info>%command.invocation% dirname --no-check-schema</info>

                The <info>--schema</info> option validates all files against the given schema file:

                  <info>%command.invocation% filename --schema=schema.json</info>

                EOF
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $filenames = (array) $input->getArgument('filename');
        $excludes = $input->getOption('exclude');
        $this->format = $input->getOption('format');
        $flags = $input->getOption('parse-tags');

        $this->checkSchema = (bool) $input->getOption('check-schema');
        $this->schema = $input->getOption('schema');
        // Unlike the default, an explicit --check-schema or --schema fails when the validation cannot run
        $this->requireSchema = null !== $this->schema || ($this->checkSchema && $input->hasParameterOption('--check-schema', true));

        if ($this->requireSchema && !$this->schemaValidator->isSupported()) {
            throw new LogicException('Validating against a JSON Schema requires the "opis/json-schema" package. Try running "composer require opis/json-schema".');
        }

        if (null !== $this->schema && !$this->checkSchema) {
            throw new InvalidArgumentException('The "--schema" option cannot be used with "--no-check-schema".');
        }

        if (null === $this->format) {
            // Autodetect format according to CI environment
            $this->format = class_exists(GithubActionReporter::class) && GithubActionReporter::isGithubActionEnvironment() ? 'github' : 'txt';
        }

        $flags = $flags ? Yaml::PARSE_CUSTOM_TAGS : 0;

        $this->displayCorrectFiles = $output->isVerbose();

        if (['-'] === $filenames) {
            return $this->display($io, [$this->validate(file_get_contents('php://stdin'), $flags)]);
        }

        if (!$filenames) {
            throw new RuntimeException('Please provide a filename or pipe file content to STDIN.');
        }

        $filesInfo = [];
        foreach ($filenames as $filename) {
            if (!$this->isReadable($filename)) {
                throw new RuntimeException(\sprintf('File or directory "%s" is not readable.', $filename));
            }

            foreach ($this->getFiles($filename) as $file) {
                if (!\in_array($file->getPathname(), $excludes, true)) {
                    $filesInfo[] = $this->validate(file_get_contents($file), $flags, $file);
                }
            }
        }

        return $this->display($io, $filesInfo);
    }

    private function validate(string $content, int $flags, ?string $file = null): array
    {
        $prevErrorHandler = set_error_handler(function ($level, $message, $file, $line) use (&$prevErrorHandler) {
            if (\E_USER_DEPRECATED === $level) {
                throw new ParseException($message, $this->getParser()->getRealCurrentLineNb() + 1);
            }

            return $prevErrorHandler ? $prevErrorHandler($level, $message, $file, $line) : false;
        });

        try {
            // Mappings are parsed as objects for the schema, so that an empty one is not mistaken for an empty sequence.
            $data = $this->getParser()->parse($content, Yaml::PARSE_CONSTANT | $flags | ($this->checkSchema ? Yaml::PARSE_OBJECT_FOR_MAP : 0));
        } catch (ParseException $e) {
            return ['file' => $file, 'line' => $e->getParsedLine(), 'valid' => false, 'message' => $e->getMessage()];
        } finally {
            restore_error_handler();
        }

        if (!$this->checkSchema) {
            return ['file' => $file, 'valid' => true];
        }

        $schema = $this->schema ?? $this->schemaResolver->resolve($content, $file);
        // A document without content, such as a file with only comments, has nothing to validate.
        // A document can opt out with "$schema: none", unless the --schema option forces a schema for all files.
        if (!$schema || null === $data || (null === $this->schema && SchemaResolverInterface::NONE === $schema)) {
            return ['file' => $file, 'valid' => true, 'schema' => null];
        }

        // Unless the validation is required, a schema that is not a local file is skipped, for example a generated one that does not exist yet.
        if (!$this->requireSchema && !self::isLocalFile($schema)) {
            return ['file' => $file, 'valid' => true, 'schema' => null, 'unavailableSchema' => $schema];
        }

        // Unquoted dates are validated as strings, as JSON Schema tools such as yaml-language-server read them.
        // The parse above still reports an invalid date, such as 2024-50-50, as a syntax error.
        try {
            $data = $this->getParser()->parse($content, Yaml::PARSE_CONSTANT | $flags | Yaml::PARSE_OBJECT_FOR_MAP | Yaml::PARSE_DATETIME_AS_STRING);
        } catch (ParseException $e) {
            // Keys that only differ as a date and a string, such as 2026-06-15 and "2026-06-15", become duplicates.
            return ['file' => $file, 'line' => $e->getParsedLine(), 'valid' => false, 'message' => $e->getMessage()];
        }

        try {
            $errors = $this->schemaValidator->validate($data, $schema, $content);
        } catch (YamlRuntimeException $e) {
            // An unresolvable or invalid schema fails this file only, not the whole run.
            return ['file' => $file, 'line' => 0, 'valid' => false, 'message' => $e->getMessage(), 'schema' => $schema];
        }

        if ($errors) {
            return [
                'file' => $file,
                'line' => $errors[0]['line'],
                'valid' => false,
                'message' => implode(\PHP_EOL, array_column($errors, 'message')),
                'schema' => $schema,
            ];
        }

        return ['file' => $file, 'valid' => true, 'schema' => $schema];
    }

    /**
     * Tells whether the schema location, a path or a URI as described by SchemaResolverInterface::resolve(), is a local file.
     */
    private static function isLocalFile(string $schema): bool
    {
        if (str_starts_with($schema, 'http://') || str_starts_with($schema, 'https://')) {
            return false;
        }

        if (str_starts_with($schema, 'file:') && null === $schema = FileUri::toPath($schema)) {
            return false;
        }

        // Unlike is_file(), realpath() does not go through stream wrappers, which warn on an unknown scheme and connect on ftp://.
        return !str_contains($schema, "\0") && false !== ($path = realpath($schema)) && is_file($path);
    }

    private function schemaComment(array $info): string
    {
        if (!$this->displayCorrectFiles || !\array_key_exists('schema', $info)) {
            return '';
        }

        return match (true) {
            null !== $info['schema'] => \sprintf(' (validated against %s)', OutputFormatter::escape($this->relativizeSchema($info['schema']))),
            isset($info['unavailableSchema']) => \sprintf(' (schema %s not available)', OutputFormatter::escape($this->relativizeSchema($info['unavailableSchema']))),
            default => ' (no schema)',
        };
    }

    /**
     * Displays the schema path relative to the base directory when possible.
     */
    private function relativizeSchema(string $schema): string
    {
        $baseDir = str_replace('\\', '/', $this->baseDir);

        return $baseDir && str_starts_with(str_replace('\\', '/', $schema), $baseDir.'/') ? substr($schema, \strlen($baseDir) + 1) : $schema;
    }

    private function display(SymfonyStyle $io, array $files): int
    {
        return match ($this->format) {
            'txt' => $this->displayTxt($io, $files),
            'json' => $this->displayJson($io, $files),
            'junit' => $this->displayJunit($io, $files),
            'github' => $this->displayTxt($io, $files, true),
            'gitlab' => class_exists(GitlabCiReporter::class)
                ? $this->displayGitlab($io, $files)
                : throw new InvalidArgumentException('The "gitlab" format requires symfony/console 8.2 or higher.'),
            default => throw new InvalidArgumentException(\sprintf('Supported formats are "%s".', implode('", "', $this->getAvailableFormatOptions()))),
        };
    }

    private function displayGitlab(SymfonyStyle $io, array $filesInfo): int
    {
        $reporter = new GitlabCiReporter($io, 'yaml-lint');
        $erroredFiles = 0;

        foreach ($filesInfo as $info) {
            if ($info['valid']) {
                continue;
            }

            ++$erroredFiles;

            $reporter->error($info['message'], $info['file'] ?? 'php://stdin', $info['line']);
        }

        $reporter->write();

        return min($erroredFiles, 1);
    }

    private function displayTxt(SymfonyStyle $io, array $filesInfo, bool $errorAsGithubAnnotations = false): int
    {
        $countFiles = \count($filesInfo);
        $erroredFiles = 0;
        $suggestTagOption = false;

        if ($errorAsGithubAnnotations) {
            $githubReporter = new GithubActionReporter($io);
        }

        foreach ($filesInfo as $info) {
            if ($info['valid'] && $this->displayCorrectFiles) {
                $io->comment('<info>OK</info>'.($info['file'] ? \sprintf(' in %s', OutputFormatter::escape($info['file'])) : '').$this->schemaComment($info));
            } elseif (!$info['valid']) {
                ++$erroredFiles;
                $io->text('<error> ERROR </error>'.($info['file'] ? \sprintf(' in %s', OutputFormatter::escape($info['file'])) : '').$this->schemaComment($info));
                $io->text(\sprintf('<error> >> %s</error>', OutputFormatter::escape($info['message'])));

                if (str_contains($info['message'], 'PARSE_CUSTOM_TAGS')) {
                    $suggestTagOption = true;
                }

                if ($errorAsGithubAnnotations) {
                    $githubReporter->error($info['message'], $info['file'] ?? 'php://stdin', $info['line']);
                }
            }
        }

        if (0 === $erroredFiles) {
            $io->success(\sprintf('All %d YAML files contain valid syntax%s.', $countFiles, array_filter(array_column($filesInfo, 'schema')) ? ' and conform to the schema' : ''));
        } else {
            $io->warning(\sprintf('%d YAML files have valid syntax and %d contain errors.%s', $countFiles - $erroredFiles, $erroredFiles, $suggestTagOption ? ' Use the --parse-tags option if you want parse custom tags.' : ''));
        }

        return min($erroredFiles, 1);
    }

    private function displayJunit(SymfonyStyle $io, array $filesInfo): int
    {
        $failures = 0;
        $testCases = '';

        foreach ($filesInfo as $info) {
            $file = $this->escapeXml((string) ($info['file'] ?? 'php://stdin'));
            $testCases .= \sprintf('    <testcase name="%s" classname="lint:yaml" file="%s"', $file, $file);

            if ($info['valid']) {
                $testCases .= "/>\n";

                continue;
            }

            ++$failures;
            $message = $this->escapeXml($info['message']);
            $testCases .= \sprintf(">\n      <failure type=\"error\" message=\"%s\">%s</failure>\n    </testcase>\n", $message, $message);
        }

        $io->writeln('<?xml version="1.0" encoding="UTF-8"?>', OutputInterface::OUTPUT_RAW);
        $io->writeln('<testsuites>', OutputInterface::OUTPUT_RAW);
        $io->writeln(\sprintf('  <testsuite name="lint:yaml" tests="%d" failures="%d" errors="0">', \count($filesInfo), $failures), OutputInterface::OUTPUT_RAW);
        $io->write($testCases, false, OutputInterface::OUTPUT_RAW);
        $io->writeln('  </testsuite>', OutputInterface::OUTPUT_RAW);
        $io->writeln('</testsuites>', OutputInterface::OUTPUT_RAW);

        return min($failures, 1);
    }

    private function escapeXml(string $value): string
    {
        return htmlspecialchars($value, \ENT_XML1 | \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
    }

    private function displayJson(SymfonyStyle $io, array $filesInfo): int
    {
        $errors = 0;

        array_walk($filesInfo, static function (&$v) use (&$errors) {
            $v['file'] = (string) $v['file'];
            unset($v['unavailableSchema']);
            if (!$v['valid']) {
                ++$errors;
            }

            if (isset($v['message']) && str_contains($v['message'], 'PARSE_CUSTOM_TAGS')) {
                $v['message'] .= ' Use the --parse-tags option if you want parse custom tags.';
            }
        });

        $io->writeln(json_encode($filesInfo, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);

        return min($errors, 1);
    }

    private function getFiles(string $fileOrDirectory): iterable
    {
        if (is_file($fileOrDirectory)) {
            yield new \SplFileInfo($fileOrDirectory);

            return;
        }

        foreach ($this->getDirectoryIterator($fileOrDirectory) as $file) {
            if (!\in_array($file->getExtension(), ['yml', 'yaml'], true)) {
                continue;
            }

            yield $file;
        }
    }

    private function getParser(): Parser
    {
        return $this->parser ??= new Parser();
    }

    private function getDirectoryIterator(string $directory): iterable
    {
        $default = static fn ($directory) => new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        if (null !== $this->directoryIteratorProvider) {
            return ($this->directoryIteratorProvider)($directory, $default);
        }

        return $default($directory);
    }

    private function isReadable(string $fileOrDirectory): bool
    {
        $default = is_readable(...);

        if (null !== $this->isReadableProvider) {
            return ($this->isReadableProvider)($fileOrDirectory, $default);
        }

        return $default($fileOrDirectory);
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestOptionValuesFor('format')) {
            $suggestions->suggestValues($this->getAvailableFormatOptions());
        } elseif (($input->mustSuggestArgumentValuesFor('filename') || $input->mustSuggestOptionValuesFor('exclude') || $input->mustSuggestOptionValuesFor('schema')) && method_exists($suggestions, 'suggestPaths')) {
            $suggestions->suggestPaths();
        }
    }

    /** @return string[] */
    private function getAvailableFormatOptions(): array
    {
        $formats = ['txt', 'json', 'github', 'junit'];

        if (class_exists(GitlabCiReporter::class)) {
            $formats[] = 'gitlab';
        }

        return $formats;
    }
}
