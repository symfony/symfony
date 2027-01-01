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

#[AsCommand(name: 'messenger:resume', description: 'Make the workers consume paused transports again')]
class ResumeTransportsCommand extends Command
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
                new InputArgument('transports', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Names of the transports to resume'),
            ])
            ->setHelp(<<<'EOF'
                The <info>%command.name%</info> command makes the running <info>messenger:consume</info> processes
                consume again the transports paused with <info>messenger:pause</info>:

                    <info>%command.invocation% async</info>
                EOF
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $transportNames = $input->getArgument('transports');
        $this->transportPauser->resume(...$transportNames);

        new SymfonyStyle($input, $output)->success(\sprintf('Workers now consume "%s" again.', implode('", "', $transportNames)));

        return 0;
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('transports')) {
            $suggestions->suggestValues(array_diff($this->transportNames, array_diff($input->getArgument('transports'), [$input->getCompletionValue()])));
        }
    }
}
