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

use Amp\ByteStream\ResourceStream;
use Amp\Cancellation;
use Amp\CancelledException;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Dns\DnsException;
use Amp\Dns\DnsRecord;
use Amp\Future;
use Amp\Http\Client\Connection\Connection;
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
use Amp\Socket\Certificate;
use Amp\Socket\ClientTlsContext;
use Amp\Socket\ConnectContext;
use Amp\Socket\ConnectException;
use Amp\Socket\DnsSocketConnector;
use Amp\Socket\InternetAddress;
use Amp\Socket\Socket;
use Amp\Socket\SocketAddress;
use Amp\Socket\SocketConnector;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Recorder\Redactor\DefaultRedactor;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Internal representation of the Amp client's state.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 *
 * @internal
 */
final class AmpClientState extends ClientState
{
    public array $dnsCache = [];
    public int $responseCount = 0;
    public array $pushedResponses = [];
    public array $clients = [];
    /** @var array<string, DeferredFuture> */
    public array $pausedResponses = [];
    public array $streamingResponses = [];

    private \Closure $clientConfigurator;

    public function __construct(
        ?callable $clientConfigurator,
        private int $maxHostConnections,
        private int $maxPendingPushes,
        private ?LoggerInterface &$logger,
    ) {
        $clientConfigurator ??= static fn (PooledHttpClient $client) => new InterceptedHttpClient($client, new RetryRequests(2), []);
        $this->clientConfigurator = $clientConfigurator(...);
    }

    public function request(array $options, Request $request, DeferredCancellation $canceller, array &$info, \Closure $onProgress, &$handle): Response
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

        if ($request->hasHeader('proxy-authorization')) {
            $request->removeHeader('proxy-authorization');
        }

        if ($options['capture_peer_cert_chain']) {
            $info['peer_certificate_chain'] = [];
        }

        if ($preConnect = $options['extra']['pre_connect'] ?? null) {
            // Through a proxy, connections are made to the proxy, also the ones that come from the pool
            $proxyHost = $options['proxy'] ? parse_url($options['proxy']['url'], \PHP_URL_HOST) : null;

            if (null !== $proxyHost) {
                // The proxy resolves the host itself, so the IP that is checked is the one that the host has from here
                $this->preConnectHost($preConnect, $request, $info['url'], $canceller->getCancellation());
            }

            $preConnect = static function (string $ip, int $port, string $host) use ($preConnect, $proxyHost, &$info): void {
                $preConnect($ip, $proxyHost ?? $host, $port, $info['url']);
            };
        }

        $request->addEventListener(new AmpListener($info, $options['peer_fingerprint']['pin-sha256'] ?? [], $onProgress, $handle, $options['max_connect_duration'], $canceller, $preConnect));

        if (0 < $this->maxPendingPushes) {
            $origin = $request->getUri()->getScheme().'://'.$request->getUri()->getAuthority();
            $request->setPushHandler(fn ($request, $response) => $this->handlePush($request, $response, $options, $origin));
        }

        if (0 <= $bodySize = $request->hasHeader('content-length') ? (int) $request->getHeader('content-length') : $request->getBody()->getContentLength() ?? -1) {
            $info['upload_content_length'] = ((1 + $info['upload_content_length']) ?? 1) - 1 + $bodySize;
        }

        [$client, $connector] = $this->getClient($options);
        $response = $client->request($request, $canceller->getCancellation());
        $handle = $connector->handle;

        return $response;
    }

    private function preConnectHost(callable $preConnect, Request $request, string $url, Cancellation $cancellation): void
    {
        $host = $request->getUri()->getHost();
        $port = $request->getUri()->getPort() ?? ('https' === $request->getUri()->getScheme() ? 443 : 80);

        if (filter_var($ip = trim($host, '[]'), \FILTER_VALIDATE_IP)) {
            $preConnect($ip, $host, $port, $url);

            return;
        }

        try {
            $records = (new AmpResolver($this->dnsCache))->resolve($host, null, $cancellation);
        } catch (DnsException $e) {
            throw new TransportException(\sprintf('Could not resolve host "%s".', $host), 0, $e);
        }

        usort($records, static fn (DnsRecord $a, DnsRecord $b) => $a->getType() - $b->getType());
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

        $handleConnector = new class implements SocketConnector {
            public DnsSocketConnector $connector;
            public string $uri;
            /** @var resource|null */
            public $handle;
            public AmpResolver $resolver;
            public ?\Closure $preConnect = null;

            public function connect(SocketAddress|string $uri, ?ConnectContext $context = null, ?Cancellation $cancellation = null): Socket
            {
                if (!$this->preConnect) {
                    return $this->doConnect($uri, $context, $cancellation);
                }

                $context ??= new ConnectContext();
                $uri = (string) $uri;
                $url = parse_url(str_contains($uri, '://') ? $uri : 'tcp://'.$uri);

                if (filter_var($ip = trim($url['host'], '[]'), \FILTER_VALIDATE_IP)) {
                    $ips = [$ip];
                } else {
                    try {
                        $records = $this->resolver->resolve($url['host'], $context->getDnsTypeRestriction(), $cancellation);
                    } catch (DnsException $e) {
                        throw new ConnectException(\sprintf('DNS resolution for "%s" failed: "%s"', $url['host'], $e->getMessage()), 0, $e);
                    }

                    usort($records, static fn (DnsRecord $a, DnsRecord $b) => $a->getType() - $b->getType());
                    $ips = array_map(static fn (DnsRecord $record) => $record->getValue(), $records);
                }

                $rejection = $failure = null;

                // Like DnsSocketConnector, try each IP in turn, but only the ones that "pre_connect" accepts
                foreach ($ips as $ip) {
                    try {
                        ($this->preConnect)($ip, $url['port'], $url['host']);
                    } catch (\Throwable $rejection) {
                        continue;
                    }

                    try {
                        return $this->doConnect('tcp://'.(str_contains($ip, ':') ? '['.$ip.']' : $ip).':'.$url['port'], $context, $cancellation);
                    } catch (ConnectException $failure) {
                    }
                }

                throw $rejection ?? $failure;
            }

            private function doConnect(SocketAddress|string $uri, ?ConnectContext $context, ?Cancellation $cancellation): Socket
            {
                $socket = $this->connector->connect($this->uri ?? $uri, $context, $cancellation);
                $this->handle = $socket instanceof ResourceStream ? $socket->getResource() : false;

                return $socket;
            }
        };
        $handleConnector->connector = new DnsSocketConnector($handleConnector->resolver = new AmpResolver($this->dnsCache));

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

        $createConnector = static function (SocketConnector $connector) use ($options, $context): SocketConnector {
            if (!$options['proxy']) {
                return $connector;
            }

            $proxyUrl = parse_url($options['proxy']['url']);
            $proxySocket = new InternetAddress($proxyUrl['host'], $proxyUrl['port']);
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
                private SocketConnector $handleConnector,
                private ConnectContext $context,
            ) {
                $this->factory = new DefaultConnectionFactory($createConnector($handleConnector), $context);
            }

            public function create(Request $request, Cancellation $cancellation): Connection
            {
                foreach ($request->getEventListeners() as $listener) {
                    if ($listener instanceof AmpListener && $listener->preConnect) {
                        // Connect through a connector that checks each IP with the "pre_connect" option of the request
                        $connector = clone $this->handleConnector;
                        $connector->handle = &$this->handleConnector->handle;
                        $connector->preConnect = $listener->preConnect;

                        return (new DefaultConnectionFactory(($this->createConnector)($connector), $this->context))->create($request, $cancellation);
                    }
                }

                return $this->factory->create($request, $cancellation);
            }
        };
        $pool = ConnectionLimitingPool::byAuthority($maxHostConnections, $pool);

        return $this->clients[$key] = [($this->clientConfigurator)(new PooledHttpClient($pool)), $handleConnector];
    }

    private function handlePush(Request $request, Future $response, array $options, string $origin): void
    {
        // A pushed response that is never used fails when its parent stream is closed
        $response->ignore();

        $url = $request->getUri()->getScheme().'://'.$request->getUri()->getAuthority();

        // amphp validates only the host of the pushed ":authority" header, not its port nor the ":scheme" one;
        // let's restrict pushes to the origin of the parent request (same as curl).
        if ($origin !== $url) {
            $this->logger?->debug(\sprintf('Rejecting pushed response from "%s": server is not authoritative for "%s"', $origin, DefaultRedactor::redactUrlForMessage($url)));

            throw new CancelledException();
        }

        $deferred = new DeferredFuture();
        $authority = $request->getUri()->getAuthority();

        if ($this->maxPendingPushes <= \count($this->pushedResponses[$authority] ?? [])) {
            $fifoUrl = key($this->pushedResponses[$authority]);
            unset($this->pushedResponses[$authority][$fifoUrl]);
            $this->logger?->debug(\sprintf('Evicting oldest pushed response: "%s"', DefaultRedactor::redactUrlForMessage($fifoUrl)));
        }

        $url = (string) $request->getUri();
        $this->logger?->debug(\sprintf('Queueing pushed response: "%s"', DefaultRedactor::redactUrlForMessage($url)));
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

        $deferred->getFuture()->await();
    }
}
