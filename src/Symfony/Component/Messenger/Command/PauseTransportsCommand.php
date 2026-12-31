<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\TransportPauser;

#[AsCommand(name: 'messenger:pause', description: 'Make the workers skip some transports until they are resumed')]
class PauseTransportsCommand extends Command
{
    /**
     * @param string[] $transportNames
     */
    public function __construct(
        private TransportPauser $transportPauser,
        private array $transportNames = [],
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDefinition([
                new InputArgument('transports', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Names of the transports to pause'),
            ])
            ->setHelp(<<<'EOF'
                The <info>%command.name%</info> command makes the running <info>messenger:consume</info> processes
                skip the given transports, without stopping them:

                    <info>%command.invocation% async</info>

                The workers check the pause before each fetch, not before each message: they finish
                the current fetch, which is up to <info>--fetch-size</info> messages, even when the transport
                gets them from the queue one by one. They keep consuming their other transports.
                The messages wait in the paused transports, also when a worker is restarted,
                until you run <info>messenger:resume</info>.

                The paused transports are stored in the <info>cache.messenger.restart_workers_signal</info>
                cache pool, which uses the app cache. All the workers must share it, and they consume
                the transports again when the pause is lost:

                 * <info>cache:clear</info> removes it when the pool is stored in the cache directory of the
                   application, which is the default. Use another adapter, like Redis, to keep it;
                 * a release deployed in another directory does not see it, even with a shared pool,
                   unless the <info>cache.prefix_seed</info> option is set to the same value in all releases.

                Run <info>messenger:stats</info> to see which transports are paused.
                EOF
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $transportNames = $input->getArgument('transports');
        $this->transportPauser->pause(...$transportNames);

        new SymfonyStyle($input, $output)->success(\sprintf('Workers now skip "%s". Run "messenger:resume" to consume again.', implode('", "', $transportNames)));

        return 0;
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('transports')) {
            $suggestions->suggestValues(array_diff($this->transportNames, array_diff($input->getArgument('transports'), [$input->getCompletionValue()])));
        }
    }
}
