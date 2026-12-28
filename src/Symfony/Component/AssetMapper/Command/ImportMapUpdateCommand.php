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

use Symfony\Component\AssetMapper\ImportMap\ImportMapEntry;
use Symfony\Component\AssetMapper\ImportMap\ImportMapManager;
use Symfony\Component\AssetMapper\ImportMap\ImportMapUpdateTarget;
use Symfony\Component\AssetMapper\ImportMap\ImportMapVersionChecker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @author Kévin Dunglas <kevin@dunglas.dev>
 */
#[AsCommand(name: 'importmap:update', description: 'Update JavaScript packages to their latest versions')]
final class ImportMapUpdateCommand extends Command
{
    use VersionProblemCommandTrait;

    public function __construct(
        private readonly ImportMapManager $importMapManager,
        private readonly ImportMapVersionChecker $importMapVersionChecker,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('packages', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'List of packages\' names')
            ->addOption('target', null, InputOption::VALUE_REQUIRED, 'Allowed updates: patch, minor, latest or compatible (defaults to latest until Symfony 9.0)', null, array_column(ImportMapUpdateTarget::cases(), 'value'))
            ->setHelp(<<<'EOT'
                The <info>%command.name%</info> command updates third-party packages in <comment>importmap.php</comment>.

                    <info>%command.invocation% --target=compatible</info>

                Or specific packages only:

                    <info>%command.invocation% --target=patch <packages></info>

                The target controls which versions can be selected:

                  * <comment>patch</comment>: patch releases within the installed minor version;
                  * <comment>minor</comment>: minor and patch releases within the installed major version;
                  * <comment>latest</comment>: the latest version, including major releases;
                  * <comment>compatible</comment>: releases allowed by a Composer-style caret constraint based on the installed version.

                For example, <comment>compatible</comment> allows 1.x updates for 1.2.3, 0.2.x updates for 0.2.3, and keeps 0.0.3 at that version.
                The minimum release age applies to every target.

                Omitting <comment>--target</comment> is deprecated.
                It defaults to <comment>latest</comment> until Symfony 9.0, when it will default to <comment>compatible</comment>.
                EOT
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $packages = $input->getArgument('packages');
        $io = new SymfonyStyle($input, $output);
        $targetName = $input->getOption('target');
        $target = $this->parseTarget($targetName, $io);
        $updatedPackages = $this->importMapManager->update($packages, $target);

        $this->renderVersionProblems($this->importMapVersionChecker, $output);

        if (0 < \count($packages)) {
            $io->success(\sprintf(
                'Updated %s package%s in importmap.php.',
                implode(', ', \array_map(static fn (ImportMapEntry $entry): string => $entry->importName, $updatedPackages)),
                1 < \count($updatedPackages) ? 's' : '',
            ));
        } else {
            $io->success('Updated all packages in importmap.php.');
        }

        return Command::SUCCESS;
    }

    private function parseTarget(?string $target, SymfonyStyle $io): ImportMapUpdateTarget
    {
        if (null === $target) {
            trigger_deprecation('symfony/asset-mapper', '8.3', 'Not passing the "--target" option to the "importmap:update" command is deprecated. Its default will change from "latest" to "compatible" in Symfony 9.0.');
            $io->warning('Not passing "--target" is deprecated. Pass "--target=latest" to keep the current behavior or "--target=compatible" to adopt the Symfony 9.0 default.');

            return ImportMapUpdateTarget::LATEST;
        }

        return ImportMapUpdateTarget::tryFrom($target) ?? throw new \InvalidArgumentException(\sprintf('Invalid update target "%s". Expected "patch", "minor", "latest" or "compatible".', $target));
    }
}
