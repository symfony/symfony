<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Cache\Command;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Service\ServiceCollectionInterface;

/**
 * Cache pool pruner command.
 *
 * @author Rob Frawley 2nd <rmf@src.run>
 */
#[AsCommand(name: 'cache:pool:prune', description: 'Prune cache pools')]
final class CachePoolPruneCommand extends Command
{
    /**
     * @param iterable<mixed, CacheItemPoolInterface> $pools
     */
    public function __construct(
        private iterable $pools,
    ) {
        parent::__construct();
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('pools')) {
            $suggestions->suggestValues(array_keys($this->pools instanceof ServiceCollectionInterface ? $this->pools->getProvidedServices() : iterator_to_array($this->pools)));
        }
    }

    protected function configure(): void
    {
        $this
            ->addArgument('pools', InputArgument::IS_ARRAY, 'Names of the pools to prune (defaults to all pruneable pools)')
            ->setHelp(<<<'EOF'
                The <info>%command.name%</info> command deletes all expired items from all pruneable pools.

                    %command.invocation%

                To prune only specific pools:

                    %command.invocation% cache.products cache.reports
                EOF
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $exitCode = Command::SUCCESS;

        $pools = $this->pools;
        if ($names = $input->getArgument('pools')) {
            if (!$pools instanceof ServiceCollectionInterface) {
                $pools = iterator_to_array($pools);
            }

            $selected = [];
            foreach (array_unique($names) as $name) {
                if ($pools instanceof ServiceCollectionInterface) {
                    $pool = $pools->has($name) ? $pools->get($name) : null;
                } else {
                    $pool = $pools[$name] ?? null;
                }

                if (!$pool instanceof PruneableInterface) {
                    $io->error(\sprintf('Cache pool "%s" does not exist or cannot be pruned.', $name));

                    return Command::FAILURE;
                }
                $selected[$name] = $pool;
            }
            $pools = $selected;
        }

        foreach ($pools as $name => $pool) {
            if (!$pool instanceof PruneableInterface) {
                // the adapter of a pool that is configured with a DSN is known only at runtime
                continue;
            }

            $io->comment(\sprintf('Pruning cache pool: <info>%s</info>', $name));

            if (!$pool->prune()) {
                $io->error(\sprintf('Cache pool "%s" could not be pruned.', $name));
                $exitCode = Command::FAILURE;
            }
        }

        if (Command::SUCCESS === $exitCode) {
            $io->success('Successfully pruned cache pool(s).');
        }

        return $exitCode;
    }
}

if (!class_exists('Symfony\Bundle\FrameworkBundle\Command\CachePoolPruneCommand', false)) {
    class_alias(CachePoolPruneCommand::class, 'Symfony\Bundle\FrameworkBundle\Command\CachePoolPruneCommand');
}
