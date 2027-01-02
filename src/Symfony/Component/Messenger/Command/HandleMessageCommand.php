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
use Symfony\Component\Messenger\Handler\HandlersLocator;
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
#[AsCommand(name: 'messenger:handle', description: 'Handle a message immediately using a message bus')]
final class HandleMessageCommand extends Command
{
    /** @param array<class-string, array<string, list<string|null>>> $messageBuses */
    public function __construct(
        private readonly RoutableMessageBus $bus,
        private readonly ?SerializerInterface $serializer,
        private readonly array $messageBuses,
        private readonly ?string $defaultBus = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('message', InputArgument::REQUIRED, 'The short or fully qualified name of a registered message class')
            ->addArgument('json', InputArgument::OPTIONAL, 'The JSON payload used to construct the message')
            ->addOption('bus', null, InputOption::VALUE_REQUIRED, 'The message bus to use (inferred when only one bus handles the message)')
            ->addOption('from-transport', null, InputOption::VALUE_REQUIRED, 'The transport name to use when selecting handlers', 'sync')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $name = ltrim($input->getArgument('message'), '\\');
        $classes = $this->findMessageClasses($name);
        if (!$classes) {
            $io->error(\sprintf('No registered message class matches "%s".%s', $name, str_contains($name, '\\') ? '' : ' Messages handled through a parent class or an interface need their fully qualified name.'));

            return self::INVALID;
        }

        if (1 < \count($classes)) {
            $io->error(\sprintf('Message name "%s" is ambiguous. Use one of these fully qualified names: "%s".', $name, implode('", "', $classes)));

            return self::INVALID;
        }

        $class = $classes[0];
        $transport = $input->getOption('from-transport');
        $buses = $this->findMessageBuses($class, $transport);
        if (!$buses) {
            $io->error(\sprintf('No handler for message "%s" accepts messages from transport "%s".', $class, $transport));

            return self::INVALID;
        }

        $bus = $input->getOption('bus') ?? (1 === \count($buses) ? $buses[0] : null);
        if (null === $bus && null !== $this->defaultBus && !\in_array($this->defaultBus, $buses, true)) {
            $io->error(\sprintf('Message "%s" is not handled by the default bus. Use --bus with one of these buses: "%s".', $class, implode('", "', $buses)));

            return self::INVALID;
        }

        $json = $input->getArgument('json');
        if (null === $json) {
            $reflection = new \ReflectionClass($class);
            if ($reflection->isEnum()) {
                $io->error(\sprintf('Message "%s" is an enum. Provide a JSON payload.', $class));

                return self::INVALID;
            }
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
        $envelope = new Envelope($message, [new ReceivedStamp($transport), TrustStamp::trusted()]);
        if (null !== $bus) {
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
        if (str_contains($name, '\\') && class_exists($name)) {
            $reflection = new \ReflectionClass($name);

            return ($reflection->isInstantiable() || $reflection->isEnum()) && $this->findMessageBuses($reflection->getName()) ? [$reflection->getName()] : [];
        }

        foreach (array_keys($this->messageBuses) as $class) {
            if (interface_exists($class) || (class_exists($class) && !enum_exists($class) && !(new \ReflectionClass($class))->isInstantiable())) {
                continue;
            }

            if (0 === strcasecmp($name, $class)) {
                return [$class];
            }

            if (0 === strcasecmp($name, substr(strrchr('\\'.$class, '\\'), 1))) {
                $matches[] = $class;
            }
        }

        return $matches;
    }

    /** @param class-string $class */
    private function findMessageBuses(string $class, ?string $transport = null): array
    {
        $buses = [];
        foreach (HandlersLocator::listTypesForClass($class) as $type) {
            foreach ($this->messageBuses[$type] ?? [] as $bus => $transports) {
                if (null === $transport || \in_array(null, $transports, true) || \in_array($transport, $transports, true)) {
                    $buses[$bus] = true;
                }
            }
        }

        return array_keys($buses);
    }
}
