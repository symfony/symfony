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

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpKernel\CacheClearer\Psr6CacheClearer;

/**
 * Delete one or more items from a cache pool.
 *
 * @author Pierre du Plessis <pdples@gmail.com>
 */
#[AsCommand(name: 'cache:pool:delete', description: 'Delete one or more items from a cache pool')]
final class CachePoolDeleteCommand extends Command
{
    /**
     * @param string[]|null $poolNames
     */
    public function __construct(
        private Psr6CacheClearer $poolClearer,
        private ?array $poolNames = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDefinition([
                new InputArgument('pool', InputArgument::REQUIRED, 'The cache pool from which to delete the items'),
                new InputArgument('key', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'The cache keys to delete from the pool'),
            ])
            ->setHelp(<<<'EOF'
                The <info>%command.name%</info> deletes one or more items from a given cache pool.

                    %command.invocation% cache.app product_42 product_43
                EOF
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $pool = $input->getArgument('pool');
        $cachePool = $this->poolClearer->getPool($pool);

        // check all the keys first, so that an invalid one is reported before anything is deleted
        $keys = [];
        foreach (array_unique((array) $input->getArgument('key')) as $key) {
            if ($cachePool->hasItem($key)) {
                $keys[] = $key;
            } else {
                $io->note(\sprintf('Cache item "%s" does not exist in cache pool "%s".', $key, $pool));
            }
        }

        $failedKeys = [];
        foreach ($keys as $key) {
            if ($cachePool->deleteItem($key)) {
                $io->success(\sprintf('Cache item "%s" was successfully deleted.', $key));
            } else {
                $failedKeys[] = $key;
            }
        }

        if ($failedKeys) {
            throw new \Exception(\sprintf('Cache item%s "%s" could not be deleted.', 1 < \count($failedKeys) ? 's' : '', implode('", "', $failedKeys)));
        }

        return 0;
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if (\is_array($this->poolNames) && $input->mustSuggestArgumentValuesFor('pool')) {
            $suggestions->suggestValues($this->poolNames);
        }
    }
}

if (!class_exists('Symfony\Bundle\FrameworkBundle\Command\CachePoolDeleteCommand', false)) {
    class_alias(CachePoolDeleteCommand::class, 'Symfony\Bundle\FrameworkBundle\Command\CachePoolDeleteCommand');
}
