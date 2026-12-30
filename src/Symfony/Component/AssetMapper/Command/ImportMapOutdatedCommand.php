<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AssetMapper\Command;

use Symfony\Component\AssetMapper\ImportMap\ImportMapUpdateChecker;
use Symfony\Component\AssetMapper\ImportMap\PackageUpdateInfo;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'importmap:outdated', description: 'List outdated JavaScript packages and their latest versions')]
final class ImportMapOutdatedCommand extends Command
{
    private const COLOR_MAPPING = [
        'update-possible' => 'yellow',
        'semver-safe-update' => 'red',
    ];

    public function __construct(
        private readonly ImportMapUpdateChecker $updateChecker,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(
                name: 'packages',
                mode: InputArgument::IS_ARRAY | InputArgument::OPTIONAL,
                description: 'A list of packages to check',
            )
            ->addOption(
                name: 'format',
                mode: InputOption::VALUE_REQUIRED,
                description: \sprintf('The output format ("%s")', implode(', ', $this->getAvailableFormatOptions())),
                default: 'txt',
            )
            ->setHelp(<<<'EOT'
                The <info>%command.name%</info> command will list the latest updates available for the 3rd party packages in <comment>importmap.php</comment>.
                The Wanted column shows the version that <info>importmap:update --target=compatible</info> would install.
                Versions showing in <fg=red>red</> are semver compatible versions and you should upgrading.
                Versions showing in <fg=yellow>yellow</> are major updates that include backward compatibility breaks according to semver.

                   <info>%command.invocation%</info>

                Or specific packages only:

                   <info>%command.invocation% <packages></info>

                The <info>--format</info> option specifies the format of the command output:

                  <info>%command.invocation% --format=json</info>

                EOT
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $packages = $input->getArgument('packages');
        $withheldColumn = 0 < $this->updateChecker->getMinimumReleaseAge();
        $packagesUpdateInfos = $this->updateChecker->getAvailableUpdates($packages);
        $availableUpdates = array_filter($packagesUpdateInfos, static fn ($packageUpdateInfo) => $packageUpdateInfo->hasUpdate());
        $packagesUpdateInfos = array_filter($packagesUpdateInfos, static fn ($packageUpdateInfo) => $packageUpdateInfo->hasUpdate() || null !== $packageUpdateInfo->withheldVersion);
        if (!$packagesUpdateInfos) {
            if ('json' === $input->getOption('format')) {
                $io->writeln('[]');
            } else {
                $io->writeln('No updates found.');
            }

            return Command::SUCCESS;
        }

        $displayData = \array_map(static function (string $importName, PackageUpdateInfo $packageUpdateInfo) use ($withheldColumn) {
            $datum = [
                'name' => $importName,
                'current' => $packageUpdateInfo->currentVersion,
                'wanted' => $packageUpdateInfo->compatibleVersion ?? $packageUpdateInfo->currentVersion,
                'latest' => $packageUpdateInfo->latestVersion,
            ];

            if ($withheldColumn) {
                $datum['withheld'] = $packageUpdateInfo->withheldVersion;
            }

            if (!$packageUpdateInfo->hasUpdate()) {
                $datum['latest-status'] = 'withheld';
            } else {
                $datum['latest-status'] = PackageUpdateInfo::UPDATE_TYPE_MAJOR === $packageUpdateInfo->updateType ? 'update-possible' : 'semver-safe-update';
            }

            return $datum;
        }, array_keys($packagesUpdateInfos), $packagesUpdateInfos);

        if ('json' === $input->getOption('format')) {
            $io->writeln(json_encode($displayData, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);
        } else {
            $table = $io->createTable();
            $table->setHeaders($withheldColumn ? ['Package', 'Current', 'Wanted', 'Latest', 'Withheld'] : ['Package', 'Current', 'Wanted', 'Latest']);
            foreach ($displayData as $datum) {
                $color = self::COLOR_MAPPING[$datum['latest-status']] ?? 'default';
                $row = [
                    \sprintf('<fg=%s>%s</>', $color, OutputFormatter::escape($datum['name'])),
                    $datum['current'],
                    OutputFormatter::escape($datum['wanted']),
                    \sprintf('<fg=%s>%s</>', $color, OutputFormatter::escape($datum['latest'])),
                ];

                if ($withheldColumn) {
                    $row[] = $datum['withheld'] ?? '';
                }

                $table->addRow($row);
            }
            $table->render();

            if ($withheldColumn) {
                $io->comment('Versions in the "Withheld" column are published but too recent for "asset_mapper.minimum_release_age".');
            }
        }

        return $availableUpdates ? Command::FAILURE : Command::SUCCESS;
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestOptionValuesFor('format')) {
            $suggestions->suggestValues($this->getAvailableFormatOptions());
        }
    }

    /** @return string[] */
    private function getAvailableFormatOptions(): array
    {
        return ['txt', 'json'];
    }
}
