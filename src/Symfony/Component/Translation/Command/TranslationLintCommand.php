<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\CI\GithubActionReporter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Translation\Exception\ExceptionInterface;
use Symfony\Component\Translation\MessageCatalogueInterface;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Lint translations files syntax and outputs encountered errors.
 *
 * @author Hugo Alliaume <hugo@alliau.me>
 */
#[AsCommand(name: 'lint:translations', description: 'Lint translations files syntax and outputs encountered errors')]
class TranslationLintCommand extends Command
{
    private SymfonyStyle $io;

    public function __construct(
        private TranslatorInterface&TranslatorBagInterface $translator,
        private array $enabledLocales = [],
    ) {
        $this->enabledLocales = array_filter($enabledLocales);
        parent::__construct();
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestOptionValuesFor('format')) {
            $suggestions->suggestValues(['txt', 'json', 'github']);
        }

        if ($input->mustSuggestOptionValuesFor('locale')) {
            $suggestions->suggestValues($this->enabledLocales);
        }

        if ($input->mustSuggestOptionValuesFor('domain')) {
            $domains = [];
            foreach ($input->getOption('locale') as $locale) {
                $domains[] = $this->translator->getCatalogue($locale)->getDomains();
            }

            $suggestions->suggestValues(array_values(array_unique(array_merge(...$domains))));
        }
    }

    protected function configure(): void
    {
        $this
            ->setDefinition([
                new InputOption('format', null, InputOption::VALUE_REQUIRED, 'The output format ("txt", "json" or "github")'),
                new InputOption('domain', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Specify the domains to lint.'),
                new InputOption('locale', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Specify the locales to lint.', $this->enabledLocales),
            ])
            ->setHelp(<<<'EOF'
                The <info>%command.name%</> command lint translations.

                  <info>%command.invocation%</>

                Limit the check to one or more domains:

                  <info>%command.invocation% --domain=messages --domain=validators</>

                Use <info>--format=json</> to output the result of each locale and domain as JSON:

                  <info>%command.invocation% --format=json</>

                Use <info>--format=github</> to emit GitHub Actions error annotations alongside the text report. This format is selected by default in GitHub Actions.
                EOF
            );
    }

    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        $this->io = new SymfonyStyle($input, $output);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format') ?? (GithubActionReporter::isGithubActionEnvironment() ? 'github' : 'txt');
        if (!\in_array($format, ['txt', 'json', 'github'], true)) {
            throw new InvalidArgumentException('Supported formats are "txt", "json" and "github".');
        }

        $locales = $input->getOption('locale');
        $selectedDomains = str_replace(MessageCatalogueInterface::INTL_DOMAIN_SUFFIX, '', $input->getOption('domain'));

        /** @var array<string, array<string, array<string, \Throwable>>> $errors */
        $errors = [];
        $domainsByLocales = [];

        foreach ($locales as $locale) {
            $messageCatalogue = $this->translator->getCatalogue($locale);

            $domains = $messageCatalogue->getDomains();
            if ($selectedDomains && !$domains = array_intersect($domains, $selectedDomains)) {
                continue;
            }

            $domainsByLocales[$locale] = $domains;
            foreach ($domains as $domain) {
                foreach ($messageCatalogue->all($domain) as $id => $translation) {
                    try {
                        $this->translator->trans($id, [], $domain, $messageCatalogue->getLocale());
                    } catch (ExceptionInterface $e) {
                        $errors[$locale][$domain][$id] = $e;
                    }
                }
            }
        }

        if ($unknownDomains = array_diff($selectedDomains, ...array_values($domainsByLocales))) {
            throw new InvalidArgumentException(\sprintf('No translation files were found for these domains: "%s".', implode('", "', $unknownDomains)));
        }

        if ('json' === $format) {
            $catalogues = [];
            foreach ($domainsByLocales as $locale => $domains) {
                foreach ($domains as $domain) {
                    $messages = [];
                    foreach ($errors[$locale][$domain] ?? [] as $id => $error) {
                        $messages[] = ['id' => (string) $id, 'message' => $error->getMessage()];
                    }
                    $catalogues[] = ['locale' => $locale, 'domain' => $domain, 'valid' => !$messages, 'messages' => $messages];
                }
            }
            $output->writeln(json_encode($catalogues, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);

            return $errors ? Command::FAILURE : Command::SUCCESS;
        }

        if ('github' === $format) {
            $githubReporter = new GithubActionReporter($this->io);
            foreach ($errors as $locale => $domains) {
                foreach ($domains as $domain => $domainsErrors) {
                    foreach ($domainsErrors as $id => $error) {
                        $githubReporter->error(\sprintf('Translation key "%s" is invalid for locale "%s" and domain "%s": %s', $id, $locale, $domain, $error->getMessage()));
                    }
                }
            }
        }

        if (!$domainsByLocales) {
            $this->io->error('No translation files were found.');

            return Command::SUCCESS;
        }

        $this->io->table(
            ['Locale', 'Domains', 'Valid?'],
            \array_map(
                static fn (string $locale, array $domains) => [
                    OutputFormatter::escape($locale),
                    implode(', ', \array_map(OutputFormatter::escape(...), $domains)),
                    !\array_key_exists($locale, $errors) ? '<info>Yes</>' : '<error>No</>',
                ],
                array_keys($domainsByLocales),
                $domainsByLocales
            ),
        );

        if ($errors) {
            foreach ($errors as $locale => $domains) {
                foreach ($domains as $domain => $domainsErrors) {
                    $this->io->section(\sprintf('Errors for locale "%s" and domain "%s"', OutputFormatter::escape($locale), OutputFormatter::escape($domain)));

                    foreach ($domainsErrors as $id => $error) {
                        $this->io->text(\sprintf('Translation key "%s" is invalid:', OutputFormatter::escape($id)));
                        $this->io->error($error->getMessage());
                    }
                }
            }

            return Command::FAILURE;
        }

        $this->io->success('All translations are valid.');

        return Command::SUCCESS;
    }
}
