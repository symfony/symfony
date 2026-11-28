<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\VarDumper\Server;

use Revolt\EventLoop;
use Symfony\Component\VarDumper\Caster\ClassDumpStub;
use Symfony\Component\VarDumper\Cloner\Data;
use Symfony\Component\VarDumper\Cloner\Stub;

/**
 * @internal
 */
final class TuiDumpServer
{
    /**
     * Receives dumps while the supplied Revolt loop runner is active.
     *
     * @internal
     */
    public function run(string $host, callable $callback, callable $run): void
    {
        if (!$socket = stream_socket_server($host, $errno, $errstr)) {
            throw new \RuntimeException(\sprintf('Server start failed on "%s": "%s" %d', $host, $errstr, $errno));
        }

        stream_set_blocking($socket, false);
        $clients = [];
        $listener = EventLoop::onReadable($socket, function () use ($socket, &$clients, $callback): void {
            if (false === $client = @stream_socket_accept($socket, 0)) {
                return;
            }

            stream_set_blocking($client, false);
            $buffer = '';
            $clientWatcher = EventLoop::onReadable($client, function (string $watcher, $client) use (&$clients, &$buffer, $callback): void {
                $chunk = fread($client, 8192);
                if (false === $chunk || ('' === $chunk && feof($client))) {
                    EventLoop::cancel($watcher);
                    unset($clients[$watcher]);
                    fclose($client);

                    return;
                }

                $buffer .= $chunk;
                $offset = 0;
                while (false !== $end = strpos($buffer, "\n", $offset)) {
                    $this->dispatchMessage(substr($buffer, $offset, $end - $offset), (int) $client, $callback);
                    $offset = $end + 1;
                }
                $buffer = substr($buffer, $offset);
            });
            $clients[$clientWatcher] = $client;
        });

        try {
            $run();
        } finally {
            EventLoop::cancel($listener);
            foreach ($clients as $watcher => $client) {
                EventLoop::cancel($watcher);
                fclose($client);
            }
            fclose($socket);
        }
    }

    private function dispatchMessage(string $message, int $clientId, callable $callback): void
    {
        $payload = @unserialize(base64_decode($message), ['allowed_classes' => [Data::class, Stub::class, ClassDumpStub::class]]);
        if (\is_array($payload) && ($payload[0] ?? null) instanceof Data && \is_array($payload[1] ?? null)) {
            $callback($payload[0], $payload[1], $clientId);
        }
    }
}
