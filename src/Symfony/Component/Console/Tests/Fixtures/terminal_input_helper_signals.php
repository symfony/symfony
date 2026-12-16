<?php

namespace Symfony\Component\Console\Helper;

require __DIR__.'/../../Helper/TerminalInputHelper.php';

function shell_exec(string $command): string
{
    $GLOBALS['commands'][] = $command;

    return 'saved';
}

function pcntl_signal(int $signal, callable|int $handler): bool
{
    $GLOBALS['signals'][] = $signal;
    if ('first-fails' === $GLOBALS['argv'][1] && \SIGINT !== $signal) {
        return \pcntl_signal($signal, $handler);
    }

    trigger_error('Cannot install signal handler.', \E_USER_WARNING);

    return false;
}

set_error_handler(static function (int $type, string $message) {
    if (error_reporting() & $type) {
        throw new \ErrorException($message);
    }
});

pcntl_async_signals(false);
$commands = [];
$signals = [];
$helper = new TerminalInputHelper(\STDIN);
$async = pcntl_async_signals();
$attempted = $signals;
$signals = [];
$helper->finish();

echo json_encode([$attempted, $signals, $async, $commands]);
