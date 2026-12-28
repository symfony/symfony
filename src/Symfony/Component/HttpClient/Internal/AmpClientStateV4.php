<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Internal;

use Amp\CancellationToken;
use Amp\CancelledException;
use Amp\Deferred;
use Amp\Dns\Record;
use Amp\Http\Client\Connection\ConnectionFactory;
use Amp\Http\Client\Connection\ConnectionLimitingPool;
use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\InterceptedHttpClient;
use Amp\Http\Client\Interceptor\RetryRequests;
use Amp\Http\Client\PooledHttpClient;
use Amp\Http\Client\Request;
use Amp\Http\Client\Response;
use Amp\Http\Tunnel\Http1TunnelConnector;
use Amp\Http\Tunnel\Https1TunnelConnector;
use Amp\Promise;
use Amp\Socket\Certificate;
use Amp\Socket\ClientTlsContext;
use Amp\Socket\ConnectContext;
use Amp\Socket\ConnectException;
use Amp\Socket\Connector;
use Amp\Socket\DnsConnector;
use Amp\Socket\SocketAddress;
use Amp\Success;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

use function Amp\call;

/**
 * Internal representation of the Amp client's state.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 *
 * @internal
 */
final class AmpClientStateV4 extends ClientState
{
    public array $dnsCache = [];
    public int $responseCount = 0;
    public array $pushedResponses = [];

    private array $clients = [];
    private \Closure $clientConfigurator;

    public function __construct(
        ?callable $clientConfigurator,
        private int $maxHostConnections,
        private int $maxPendingPushes,
        private ?LoggerInterface &$logger,
    ) {
        $clientConfigurator ??= static fn (PooledHttpClient $client) => new InterceptedHttpClient($client, new RetryRequests(2));
        $this->clientConfigurator = $clientConfigurator(...);
    }

    /**
     * @return Promise<Response>
     */
    public function request(array $options, Request $request, CancellationToken $cancellation, array &$info, \Closure $onProgress, &$handle): Promise
    {
        if ($options['proxy']) {
            if ($request->hasHeader('proxy-authorization')) {
                $options['proxy']['auth'] = $request->getHeader('proxy-authorization');
            }

            // Matching "no_proxy" should follow the behavior of curl
            $host = $request->getUri()->getHost();
            foreach ($options['proxy']['no_proxy'] as $rule) {
                $dotRule = '.'.ltrim($rule, '.');

                if ('*' === $rule || $host === $rule || str_ends_with($host, $dotRule)) {
                    $options['proxy'] = null;
                    break;
                }
            }
        }

        $request = clone $request;

        if ($request->hasHeader('proxy-authorization')) {
            $request->removeHeader('proxy-authorization');
        }

        if ($options['capture_peer_cert_chain']) {
            $info['peer_certificate_chain'] = [];
        }

        $hostCheck = null;

        if ($preConnect = $options['extra']['pre_connect'] ?? null) {
            // Through a proxy, connections are made to the proxy, also the ones that come from the pool
            $proxyHost = $options['proxy'] ? parse_url($options['proxy']['url'], \PHP_URL_HOST) : null;

            if (null !== $proxyHost) {
                // The proxy resolves the host itself, so the IP that is checked is the one that the host has from here
                $hostCheck = call(fn () => $this->preConnectHost($preConnect, $request, $info['url']));
            }

            $preConnect = static function (string $ip, int $port, string $host) use ($preConnect, $proxyHost, &$info): void {
                $preConnect($ip, $proxyHost ?? $host, $port, $info['url']);
            };
        }

        $request->addEventListener(new AmpListenerV4($info, $options['peer_fingerprint']['pin-sha256'] ?? [], $onProgress, $handle, $preConnect));

        if (0 < $this->maxPendingPushes) {
            $origin = $request->getUri()->getScheme().'://'.$request->getUri()->getAuthority();
            $request->setPushHandler(fn ($request, $response): Promise => $this->handlePush($request, $response, $options, $origin));
        }

        ($request->hasHeader('content-length') ? new Success((int) $request->getHeader('content-length')) : $request->getBody()->getBodyLength())
            ->onResolve(static function ($e, $bodySize) use (&$info) {
                if (null !== $bodySize && 0 <= $bodySize) {
                    $info['upload_content_length'] = ((1 + $info['upload_content_length']) ?? 1) - 1 + $bodySize;
                }
            });

        [$client, $connector] = $this->getClient($options);
        $response = !$hostCheck ? $client->request($request, $cancellation) : call(static function () use ($hostCheck, $client, $request, $cancellation) {
            yield $hostCheck;

            return yield $client->request($request, $cancellation);
        });
        $response->onResolve(static function ($e) use ($connector, &$handle) {
            if (null === $e) {
                $handle = $connector->handle;
            }
        });

        return $response;
    }

    private function preConnectHost(callable $preConnect, Request $request, string $url): \Generator
    {
        $host = $request->getUri()->getHost();
        $port = $request->getUri()->getPort() ?? ('https' === $request->getUri()->getScheme() ? 443 : 80);

        if (filter_var($ip = trim($host, '[]'), \FILTER_VALIDATE_IP)) {
            $preConnect($ip, $host, $port, $url);

            return;
        }

        $records = yield (new AmpResolverV4($this->dnsCache))->resolve($host);
        usort($records, static fn (Record $a, Record $b) => $a->getType() - $b->getType());
        $rejection = null;

        foreach ($records as $record) {
            try {
                $preConnect($record->getValue(), $host, $port, $url);

                return;
            } catch (TransportExceptionInterface $e) {
                $rejection ??= $e;
            }
        }

        throw $rejection ?? new TransportException(\sprintf('Could not resolve host "%s".', $host));
    }

    private function getClient(array $options): array
    {
        $options = [
            'bindto' => $options['bindto'] ?: '0',
            'verify_peer' => $options['verify_peer'],
            'capath' => $options['capath'],
            'cafile' => $options['cafile'],
            'local_cert' => $options['local_cert'],
            'local_pk' => $options['local_pk'],
            'ciphers' => $options['ciphers'],
            'capture_peer_cert_chain' => $options['capture_peer_cert_chain'] || $options['peer_fingerprint'],
            'proxy' => $options['proxy'],
            'crypto_method' => $options['crypto_method'],
        ];

        $key = hash('xxh128', serialize($options));

        if (isset($this->clients[$key])) {
            return $this->clients[$key];
        }

        $context = new ClientTlsContext('');
        $options['verify_peer'] || $context = $context->withoutPeerVerification();
        $options['cafile'] && $context = $context->withCaFile($options['cafile']);
        $options['capath'] && $context = $context->withCaPath($options['capath']);
        $options['local_cert'] && $context = $context->withCertificate(new Certificate($options['local_cert'], $options['local_pk']));
        $options['ciphers'] && $context = $context->withCiphers($options['ciphers']);
        $options['capture_peer_cert_chain'] && $context = $context->withPeerCapturing();
        $options['crypto_method'] && $context = $context->withMinimumVersion($options['crypto_method']);

        $handleConnector = new class implements Connector {
            public DnsConnector $connector;
            public string $uri;
            /** @var resource|null */
            public $handle;
            public AmpResolverV4 $resolver;
            public ?\Closure $preConnect = null;

            public function connect(string $uri, ?ConnectContext $context = null, ?CancellationToken $token = null): Promise
            {
                if (!$this->preConnect) {
                    return $this->doConnect($uri, $context, $token);
                }

                return call(function () use ($uri, $context, $token) {
                    $context ??= new ConnectContext();
                    $url = parse_url(str_contains($uri, '://') ? $uri : 'tcp://'.$uri);

                    if (filter_var($ip = trim($url['host'], '[]'), \FILTER_VALIDATE_IP)) {
                        $ips = [$ip];
                    } else {
                        $records = yield $this->resolver->resolve($url['host'], $context->getDnsTypeRestriction());
                        usort($records, static fn (Record $a, Record $b) => $a->getType() - $b->getType());
                        $ips = \array_map(static fn (Record $record) => $record->getValue(), $records);
                    }

                    $rejection = $failure = null;
                    $attempts = 0;

                    // Like DnsConnector, try each IP in turn, but only the ones that "pre_connect" accepts
                    foreach ($ips as $ip) {
                        try {
                            ($this->preConnect)($ip, $url['port'], $url['host']);
                        } catch (\Throwable $rejection) {
                            continue;
                        }

                        try {
                            return yield $this->doConnect('tcp://'.(str_contains($ip, ':') ? '['.$ip.']' : $ip).':'.$url['port'], $context, $token);
                        } catch (ConnectException $failure) {
                            if (++$attempts === $context->getMaxAttempts()) {
                                break;
                            }
                        }
                    }

                    throw $rejection ?? $failure;
                });
            }

            private function doConnect(string $uri, ?ConnectContext $context, ?CancellationToken $token): Promise
            {
                $result = $this->connector->connect($this->uri ?? $uri, $context, $token);
                $result->onResolve(function ($e, $socket) {
                    $this->handle = $socket?->getResource();
                });

                return $result;
            }
        };
        $handleConnector->connector = new DnsConnector($handleConnector->resolver = new AmpResolverV4($this->dnsCache));

        $context = (new ConnectContext())
            ->withTcpNoDelay()
            ->withTlsContext($context);

        if ($options['bindto']) {
            if (file_exists($options['bindto'])) {
                $handleConnector->uri = 'unix://'.$options['bindto'];
            } else {
                $context = $context->withBindTo($options['bindto']);
            }
        }

        $createConnector = static function (Connector $connector) use ($options, $context): Connector {
            if (!$options['proxy']) {
                return $connector;
            }

            $proxyUrl = parse_url($options['proxy']['url']);
            $proxySocket = new SocketAddress($proxyUrl['host'], $proxyUrl['port']);
            $proxyHeaders = $options['proxy']['auth'] ? ['Proxy-Authorization' => $options['proxy']['auth']] : [];

            if ('ssl' === $proxyUrl['scheme']) {
                return new Https1TunnelConnector($proxySocket, $context->getTlsContext(), $proxyHeaders, $connector);
            }

            return new Http1TunnelConnector($proxySocket, $proxyHeaders, $connector);
        };

        $maxHostConnections = 0 < $this->maxHostConnections ? $this->maxHostConnections : \PHP_INT_MAX;
        $pool = new class($createConnector, $handleConnector, $context) implements ConnectionFactory {
            private DefaultConnectionFactory $factory;

            public function __construct(
                private \Closure $createConnector,
                private Connector $handleConnector,
                private ConnectContext $context,
            ) {
                $this->factory = new DefaultConnectionFactory($createConnector($handleConnector), $context);
            }

            public function create(Request $request, CancellationToken $cancellationToken): Promise
            {
                foreach ($request->getEventListeners() as $listener) {
                    if ($listener instanceof AmpListenerV4 && $listener->preConnect) {
                        // Connect through a connector that checks each IP with the "pre_connect" option of the request
                        $connector = clone $this->handleConnector;
                        $connector->handle = &$this->handleConnector->handle;
                        $connector->preConnect = $listener->preConnect;

                        return (new DefaultConnectionFactory(($this->createConnector)($connector), $this->context))->create($request, $cancellationToken);
                    }
                }

                return $this->factory->create($request, $cancellationToken);
            }
        };
        $pool = ConnectionLimitingPool::byAuthority($maxHostConnections, $pool);

        return $this->clients[$key] = [($this->clientConfigurator)(new PooledHttpClient($pool)), $handleConnector];
    }

    private function handlePush(Request $request, Promise $response, array $options, string $origin): Promise
    {
        $url = $request->getUri()->getScheme().'://'.$request->getUri()->getAuthority();

        // amphp validates only the host of the pushed ":authority" header, not its port nor the ":scheme" one;
        // let's restrict pushes to the origin of the parent request (same as curl).
        if ($origin !== $url) {
            $this->logger?->debug(\sprintf('Rejecting pushed response from "%s": server is not authoritative for "%s"', $origin, $url));

            throw new CancelledException();
        }

        $deferred = new Deferred();
        $authority = $request->getUri()->getAuthority();

        if ($this->maxPendingPushes <= \count($this->pushedResponses[$authority] ?? [])) {
            $fifoUrl = key($this->pushedResponses[$authority]);
            unset($this->pushedResponses[$authority][$fifoUrl]);
            $this->logger?->debug(\sprintf('Evicting oldest pushed response: "%s"', $fifoUrl));
        }

        $url = (string) $request->getUri();
        $this->logger?->debug(\sprintf('Queueing pushed response: "%s"', $url));
        $this->pushedResponses[$authority][] = [$url, $deferred, $request, $response, [
            'proxy' => $options['proxy'],
            'bindto' => $options['bindto'],
            'local_cert' => $options['local_cert'],
            'local_pk' => $options['local_pk'],
            'verify_peer' => $options['verify_peer'],
            'verify_host' => $options['verify_host'],
            'cafile' => $options['cafile'],
            'capath' => $options['capath'],
            'ciphers' => $options['ciphers'],
            'peer_fingerprint' => $options['peer_fingerprint'],
            'crypto_method' => $options['crypto_method'],
        ]];

        return $deferred->promise();
    }
}
