<?php

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

$vendor = __DIR__;
while (!file_exists($vendor.'/vendor')) {
    $vendor = \dirname($vendor);
}
require $vendor.'/vendor/autoload.php';

$mode = $argv[1];

$wait = static function (OutputInterface $output, callable $isDone): void {
    $output->writeln('READY');

    for ($i = 0; $i < 500 && !$isDone(); ++$i) {
        usleep(10000);
    }
};

$application = new Application();
$application->setAutoExit(false);
$application->setDispatcher(new EventDispatcher());
$application->addCommand(new class($mode, $wait) extends Command {
    private int $received = 0;

    public function __construct(private string $mode, private Closure $wait)
    {
        parent::__construct('app:signal');
    }

    public function getSubscribedSignals(): array
    {
        return 'not-subscribed' === $this->mode ? [] : [2];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        ++$this->received;

        return 'exit' === $this->mode ? $previousExitCode : false;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ('after' !== $this->mode) {
            ($this->wait)($output, fn () => $this->received);
        }

        $output->writeln('received '.$this->received);

        return 0;
    }
});

$exitCode = $application->run(new ArrayInput(['command' => 'app:signal']));

if ('after' === $mode) {
    $wait(new Symfony\Component\Console\Output\ConsoleOutput(), static fn () => false);
}

exit($exitCode);
