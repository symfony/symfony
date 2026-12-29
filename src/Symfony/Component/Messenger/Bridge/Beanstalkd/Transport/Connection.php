<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Bridge\Beanstalkd\Transport;

use Pheanstalk\Contract\PheanstalkManagerInterface;
use Pheanstalk\Contract\PheanstalkPublisherInterface;
use Pheanstalk\Contract\PheanstalkSubscriberInterface;
use Pheanstalk\Contract\SocketFactoryInterface;
use Pheanstalk\Exception;
use Pheanstalk\Exception\ConnectionException;
use Pheanstalk\Exception\JobNotFoundException;
use Pheanstalk\Pheanstalk;
use Pheanstalk\Values\JobId;
use Pheanstalk\Values\TubeName;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\TransportException;

/**
 * @author Antonio Pauletich <antonio.pauletich95@gmail.com>
 *
 * @internal
 *
 * @final
 */
class Connection
{
    private const DEFAULT_OPTIONS = [
        'tube_name' => 'default',
        'timeout' => 0,
        'ttr' => 90,
        'bury_on_reject' => false,
        'body_only' => false,
    ];

    private TubeName $tube;
    private int $timeout;
    private int $ttr;
    private bool $buryOnReject;
    private bool $bodyOnly;

    private ?string $usedTube = null;
    private bool $watchingTube = false;
    private bool $busy = false;

    /**
     * Constructor.
     *
     * Available options:
     *
     * * tube_name: name of the tube
     * * timeout: message reservation timeout (in seconds)
     * * ttr: the message time to run before it is put back in the ready queue (in seconds)
     * * bury_on_reject: bury rejected messages instead of deleting them
     * * body_only: put only the body of the messages in the jobs and read the jobs as message bodies, retries keep their headers
     */
    public function __construct(
        private array $configuration,
        private PheanstalkSubscriberInterface&PheanstalkPublisherInterface&PheanstalkManagerInterface $client,
    ) {
        $this->configuration = array_replace_recursive(self::DEFAULT_OPTIONS, $configuration);
        $this->tube = new TubeName($this->configuration['tube_name']);
        $this->timeout = $this->configuration['timeout'];
        $this->ttr = $this->configuration['ttr'];
        $this->buryOnReject = $this->configuration['bury_on_reject'];
        $this->bodyOnly = $this->configuration['body_only'];
    }

    public static function fromDsn(#[\SensitiveParameter] string $dsn, array $options = []): self
    {
        if (false === $components = parse_url($dsn)) {
            throw new InvalidArgumentException('The given Beanstalkd DSN is invalid.');
        }

        $connectionCredentials = [
            'host' => $components['host'],
            'port' => $components['port'] ?? SocketFactoryInterface::DEFAULT_PORT,
        ];

        $query = [];
        if (isset($components['query'])) {
            parse_str($components['query'], $query);
        }

        $configuration = [];
        foreach (self::DEFAULT_OPTIONS as $k => $v) {
            $value = $options[$k] ?? $query[$k] ?? $v;

            $configuration[$k] = match (\gettype($v)) {
                'integer' => filter_var($value, \FILTER_VALIDATE_INT, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException(\sprintf('Option "%s" of the Beanstalkd Messenger transport must be an integer.', $k)),
                'boolean' => filter_var($value, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) ?? throw new InvalidArgumentException(\sprintf('Option "%s" of the Beanstalkd Messenger transport must be a boolean.', $k)),
                default => $value,
            };
        }

        // check for extra keys in options
        $optionsExtraKeys = array_diff(array_keys($options), array_keys(self::DEFAULT_OPTIONS));
        if ($optionsExtraKeys) {
            throw new InvalidArgumentException(\sprintf('Unknown option found : [%s]. Allowed options are [%s].', implode(', ', $optionsExtraKeys), implode(', ', array_keys(self::DEFAULT_OPTIONS))));
        }

        // check for extra keys in options
        $queryExtraKeys = array_diff(array_keys($query), array_keys(self::DEFAULT_OPTIONS));
        if ($queryExtraKeys) {
            throw new InvalidArgumentException(\sprintf('Unknown option found in DSN: [%s]. Allowed options are [%s].', implode(', ', $queryExtraKeys), implode(', ', array_keys(self::DEFAULT_OPTIONS))));
        }

        return new self(
            $configuration,
            Pheanstalk::create($connectionCredentials['host'], $connectionCredentials['port'])
        );
    }

    public function getConfiguration(): array
    {
        return $this->configuration;
    }

    public function getTube(): string
    {
        return (string) $this->tube;
    }

    /**
     * @param int     $delay       The delay in milliseconds
     * @param ?int    $priority    The priority at which the message will be reserved
     * @param ?string $tube        The tube to put the message in instead of the configured one
     * @param bool    $keepHeaders Whether to put the headers in the job even with the "body_only" option
     *
     * @return string The inserted id
     */
    public function send(string $body, array $headers, int $delay = 0, ?int $priority = null, ?string $tube = null, bool $keepHeaders = false): string
    {
        $tube = null !== $tube ? new TubeName($tube) : $this->tube;

        if ($this->bodyOnly && !$keepHeaders) {
            $message = $body;
        } else {
            try {
                $message = json_encode([
                    'body' => $body,
                    $this->bodyOnly ? 'symfony_headers' : 'headers' => $headers,
                ], \JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new TransportException($exception->getMessage(), 0, $exception);
            }
        }

        return $this->withReconnect(function () use ($message, $delay, $priority, $tube) {
            $this->useTube($tube);
            $job = $this->client->put(
                $message,
                $priority ?? PheanstalkPublisherInterface::DEFAULT_PRIORITY,
                (int) ceil($delay / 1000),
                $this->ttr
            );

            return $job->getId();
        });
    }

    public function get(): ?array
    {
        $job = $this->withReconnect(function () {
            $this->watchTube();

            return $this->client->reserveWithTimeout($this->timeout);
        });

        if (null === $job) {
            return null;
        }

        $data = $job->getData();

        $beanstalkdEnvelope = json_decode($data, true);

        if ($this->bodyOnly) {
            $beanstalkdEnvelope = \is_array($beanstalkdEnvelope) && 2 === \count($beanstalkdEnvelope) && \is_string($beanstalkdEnvelope['body'] ?? null) && \is_array($beanstalkdEnvelope['symfony_headers'] ?? null)
                ? ['body' => $beanstalkdEnvelope['body'], 'headers' => $beanstalkdEnvelope['symfony_headers']]
                : ['body' => $data, 'headers' => []];
        }

        return [
            'id' => $job->getId(),
            'body' => \is_string($beanstalkdEnvelope['body'] ?? null) ? $beanstalkdEnvelope['body'] : null,
            'headers' => \is_array($beanstalkdEnvelope['headers'] ?? null) ? $beanstalkdEnvelope['headers'] : null,
        ];
    }

    public function ack(string $id): void
    {
        $jobId = new JobId($id);

        $this->withReconnect(function () use ($jobId) {
            $this->useTube();
            $this->client->delete($jobId);
        }, $jobId);
    }

    public function reject(string $id, ?int $priority = null, bool $forceDelete = false): void
    {
        $jobId = new JobId($id);

        $this->withReconnect(function () use ($jobId, $priority, $forceDelete) {
            $this->useTube();

            if (!$forceDelete && $this->buryOnReject) {
                $this->client->bury($jobId, $priority ?? PheanstalkPublisherInterface::DEFAULT_PRIORITY);
            } else {
                $this->client->delete($jobId);
            }
        }, $jobId);
    }

    public function keepalive(string $id): void
    {
        // keepalive can be triggered by a signal while another command awaits its
        // response; a touch sent now would cross replies with it on the shared socket
        if ($this->busy) {
            return;
        }

        $jobId = new JobId($id);

        $this->withReconnect(function () use ($jobId) {
            $this->useTube();
            $this->client->touch($jobId);
        }, $jobId);
    }

    public function getMessageCount(): int
    {
        return $this->getQueueStats()['count'];
    }

    /** @return array{count: int, delayed: int} */
    public function getQueueStats(): array
    {
        return $this->withReconnect(function () {
            $this->useTube();
            $tubeStats = $this->client->statsTube($this->tube);

            return ['count' => $tubeStats->currentJobsReady, 'delayed' => $tubeStats->currentJobsDelayed];
        });
    }

    public function getMessagePriority(string $id): int
    {
        return $this->withReconnect(function () use ($id) {
            $jobStats = $this->client->statsJob(new JobId($id));

            return $jobStats->priority;
        });
    }

    public function close(): void
    {
        $this->client->disconnect();

        // the next command opens a new session, which uses and watches the "default" tube
        $this->usedTube = null;
        $this->watchingTube = false;
    }

    private function useTube(?TubeName $tube = null): void
    {
        $tube ??= $this->tube;

        if ((string) $tube === $this->usedTube) {
            return;
        }

        $this->client->useTube($tube);
        $this->usedTube = (string) $tube;
    }

    private function watchTube(): void
    {
        if ($this->watchingTube) {
            return;
        }

        if ($this->client->watch($this->tube) > 1) {
            foreach ($this->client->listTubesWatched() as $tube) {
                if ((string) $tube !== (string) $this->tube) {
                    $this->client->ignore($tube);
                }
            }
        }

        $this->watchingTube = true;
    }

    /**
     * @param ?JobId $reservedJobId The id of a job the command may only run on while holding its
     *                              reservation, which then has to be reacquired after a reconnect
     *                              before the command can be retried
     *
     * @param-immediately-invoked-callable $command
     */
    private function withReconnect(callable $command, ?JobId $reservedJobId = null): mixed
    {
        return $this->holdSignals(function () use ($command, $reservedJobId) {
            $this->busy = true;

            try {
                try {
                    return $command();
                } catch (ConnectionException) {
                    $this->close();

                    if (null !== $reservedJobId) {
                        try {
                            $this->client->reserveJob($reservedJobId);
                        } catch (JobNotFoundException $exception) {
                            throw new TransportException(\sprintf('Failed to reacquire the reservation for the Beanstalkd job "%s": the job no longer exists or was reserved by another consumer.', $reservedJobId->getId()), 0, $exception);
                        }
                    }

                    return $command();
                }
            } catch (Exception $exception) {
                if ($exception instanceof ConnectionException) {
                    // the next command opens a new session, which uses and watches the "default" tube
                    $this->usedTube = null;
                    $this->watchingTube = false;
                }

                throw new TransportException($exception->getMessage(), 0, $exception);
            } finally {
                $this->busy = false;
            }
        });
    }

    /**
     * Runs $command with asynchronous signal dispatching suspended.
     *
     * The keepalive alarm of messenger:consume is raised at any point of the program, and the
     * signal handler cannot send a touch while a command awaits its response on the same socket.
     * Holding the signals until the command is done sends the keepalive a moment later instead of
     * skipping it, which matters most with a "timeout" option: the worker then spends nearly all
     * of its time inside reserve-with-timeout, where every keepalive would be skipped.
     *
     * @param-immediately-invoked-callable $command
     */
    private function holdSignals(callable $command): mixed
    {
        $asyncSignals = \function_exists('pcntl_async_signals') && \function_exists('pcntl_signal_dispatch') && pcntl_async_signals(false);

        try {
            return $command();
        } finally {
            if ($asyncSignals) {
                pcntl_async_signals(true);
                pcntl_signal_dispatch();
            }
        }
    }
}
