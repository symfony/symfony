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
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\TrustStamp;
use Symfony\Component\Serializer\Exception\ExceptionInterface;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * @internal
 */
#[AsCommand(name: 'messenger:execute', description: 'Handle a message immediately using a message bus')]
final class ExecuteMessageCommand extends Command
{
    /** @param list<class-string> $messageClasses */
    public function __construct(
        private readonly RoutableMessageBus $bus,
        private readonly ?SerializerInterface $serializer,
        private readonly array $messageClasses,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('message', InputArgument::REQUIRED, 'The short or fully qualified name of a registered message class')
            ->addArgument('json', InputArgument::OPTIONAL, 'The JSON payload used to construct the message')
            ->addOption('bus', null, InputOption::VALUE_REQUIRED, 'The message bus to use (defaults to the default bus)')
            ->addOption('from-transport', null, InputOption::VALUE_REQUIRED, 'The transport name to use when selecting handlers', 'sync')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $name = ltrim($input->getArgument('message'), '\\');
        $classes = $this->findMessageClasses($name);
        if (!$classes) {
            $io->error(\sprintf('No registered message class matches "%s".', $name));

            return self::INVALID;
        }

        if (1 < \count($classes)) {
            $io->error(\sprintf('Message name "%s" is ambiguous. Use one of these fully qualified names: "%s".', $name, implode('", "', $classes)));

            return self::INVALID;
        }

        $class = $classes[0];
        $json = $input->getArgument('json');
        if (null === $json) {
            $reflection = new \ReflectionClass($class);
            if ($reflection->getConstructor()?->getNumberOfRequiredParameters()) {
                $io->error(\sprintf('Message "%s" requires constructor arguments. Provide a JSON payload.', $class));

                return self::INVALID;
            }

            $message = $reflection->newInstance();
        } else {
            if (null === $this->serializer) {
                $io->error('A JSON payload requires the Symfony Serializer service.');

                return self::INVALID;
            }

            try {
                $message = $this->serializer->deserialize($json, $class, 'json');
            } catch (ExceptionInterface $e) {
                $io->error(\sprintf('Could not deserialize message "%s": %s', $class, $e->getMessage()));

                return self::INVALID;
            }
        }

        // the ReceivedStamp keeps the message from being sent, and must not hide that it was created in this process
        $envelope = new Envelope($message, [new ReceivedStamp($input->getOption('from-transport')), TrustStamp::trusted()]);
        if (null !== $bus = $input->getOption('bus')) {
            $envelope = $envelope->with(new BusNameStamp($bus));
        }

        if (!$this->bus->dispatch($envelope)->last(HandledStamp::class)) {
            $io->error(\sprintf('No handler executed for message "%s".', $class));

            return self::FAILURE;
        }

        $io->success(\sprintf('Message "%s" handled.', $class));

        return self::SUCCESS;
    }

    /** @return list<class-string> */
    private function findMessageClasses(string $name): array
    {
        $matches = [];
        foreach ($this->messageClasses as $class) {
            if (0 === strcasecmp($name, $class)) {
                return [$class];
            }

            if (0 === strcasecmp($name, substr(strrchr('\\'.$class, '\\'), 1))) {
                $matches[] = $class;
            }
        }

        return $matches;
    }
}
