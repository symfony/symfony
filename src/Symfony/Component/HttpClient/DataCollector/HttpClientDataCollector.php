<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\DataCollector;

use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\HttpClientTrait;
use Symfony\Component\HttpClient\TraceableHttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DataCollector;
use Symfony\Component\HttpKernel\DataCollector\LateDataCollectorInterface;
use Symfony\Component\VarDumper\Caster\ImgStub;

/**
 * @author Jérémy Romey <jeremy@free-agent.fr>
 */
final class HttpClientDataCollector extends DataCollector implements LateDataCollectorInterface
{
    use HttpClientTrait;

    /**
     * @var TraceableHttpClient[]
     */
    private array $clients = [];

    public function registerClient(string $name, TraceableHttpClient $client): void
    {
        $this->clients[$name] = $client;
    }

    public function collect(Request $request, Response $response, ?\Throwable $exception = null): void
    {
        $this->lateCollect();
    }

    public function lateCollect(): void
    {
        $this->data['request_count'] ??= 0;
        $this->data['error_count'] ??= 0;
        $this->data['total_time'] ??= 0.0;
        $this->data += ['clients' => []];

        foreach ($this->clients as $name => $client) {
            [$errorCount, $traces] = $this->collectOnClient($client);

            $this->data['clients'] += [
                $name => [
                    'traces' => [],
                    'error_count' => 0,
                ],
            ];

            $this->data['clients'][$name]['traces'] = array_merge($this->data['clients'][$name]['traces'], $traces);
            $this->data['request_count'] += \count($traces);
            $this->data['error_count'] += $errorCount;
            $this->data['total_time'] += array_sum(array_column($traces, 'total_time'));
            $this->data['clients'][$name]['error_count'] += $errorCount;

            if ($traces) {
                $client->reset();
            }
        }
    }

    public function getClients(): array
    {
        return $this->data['clients'] ?? [];
    }

    public function getRequestCount(): int
    {
        return $this->data['request_count'] ?? 0;
    }

    public function getErrorCount(): int
    {
        return $this->data['error_count'] ?? 0;
    }

    /**
     * The sum of the durations of all requests, in seconds.
     *
     * Concurrent requests are each counted in full, so this total can exceed
     * the wall time actually spent waiting for them.
     */
    public function getTotalTime(): float
    {
        return $this->data['total_time'] ?? 0.0;
    }

    public function getName(): string
    {
        return 'http_client';
    }

    public function reset(): void
    {
        $this->data = [
            'clients' => [],
            'request_count' => 0,
            'error_count' => 0,
            'total_time' => 0.0,
        ];
    }

    private function collectOnClient(TraceableHttpClient $client): array
    {
        $traces = $client->getTracedRequests();
        $errorCount = 0;
        $baseInfo = [
            'response_headers' => 1,
            'retry_count' => 1,
            'redirect_count' => 1,
            'redirect_url' => 1,
            'user_data' => 1,
            'error' => 1,
            'url' => 1,
            'trace_content_truncated' => 1,
        ];

        foreach ($traces as $i => $trace) {
            if (400 <= ($trace['info']['http_code'] ?? 0)) {
                ++$errorCount;
            }

            $info = $trace['info'];
            $traces[$i]['http_code'] = $info['http_code'] ?? 0;

            if (0 < ($info['total_time'] ?? 0)) {
                $traces[$i]['total_time'] = (float) $info['total_time'];
            }

            // an empty response body is worth reporting, an empty request body is the default for most requests
            if (isset($info['size_download'])) {
                $traces[$i]['size_download'] = (int) $info['size_download'];
            }

            if (0 < ($info['size_upload'] ?? 0)) {
                $traces[$i]['size_upload'] = (int) $info['size_upload'];
            }

            unset($info['filetime'], $info['http_code'], $info['ssl_verify_result'], $info['content_type'], $info['total_time'], $info['size_download'], $info['size_upload']);

            if (($info['http_method'] ?? null) === $trace['method']) {
                unset($info['http_method']);
            }

            if (($info['url'] ?? null) === $trace['url']) {
                unset($info['url']);
            }

            foreach ($info as $k => $v) {
                if (!$v || (is_numeric($v) && 0 > $v)) {
                    unset($info[$k]);
                }
            }

            if (\is_string($content = $trace['content'])) {
                $contentType = 'application/octet-stream';

                foreach ($info['response_headers'] ?? [] as $h) {
                    if (0 === stripos($h, 'content-type: ')) {
                        $contentType = substr($h, \strlen('content-type: '));
                        break;
                    }
                }

                if (str_starts_with($contentType, 'image/') && class_exists(ImgStub::class)) {
                    $content = new ImgStub($content, $contentType, '');
                } else {
                    $content = [$content];
                }

                $content = ['response_content' => $content];
            } elseif (\is_array($content)) {
                $content = ['response_json' => $content];
            } else {
                $content = [];
            }

            if (isset($info['retry_count'])) {
                $content['retries'] = $info['previous_info'];
                unset($info['previous_info']);
            }

            $debugInfo = array_diff_key($info, $baseInfo);
            $info = ['info' => $debugInfo] + array_diff_key($info, $debugInfo) + $content;
            unset($traces[$i]['info'], $traces[$i]['options']); // break PHP references used by TraceableHttpClient
            $traces[$i]['info'] = $this->cloneVar($info);
            $traces[$i]['options'] = $this->cloneVar($trace['options']);
            $traces[$i]['curlCommand'] = $this->getCurlCommand($trace);
        }

        return [$errorCount, $traces];
    }

    private function getCurlCommand(array $trace): ?string
    {
        if (!isset($trace['info']['debug'])) {
            return null;
        }

        $url = $trace['info']['original_url'] ?? $trace['info']['url'] ?? $trace['url'];
        $command = ['curl', '--compressed'];

        if (isset($trace['options']['resolve'])) {
            $port = parse_url($url, \PHP_URL_PORT) ?: (str_starts_with($url, 'http:') ? 80 : 443);
            foreach ($trace['options']['resolve'] as $host => $ip) {
                if (\is_array($ip)) {
                    $ip = $ip[0] ?? null;
                }
                if (null !== $ip) {
                    $command[] = '--resolve '.$this->escapeArgument("$host:$port:$ip");
                }
            }
        }

        $dataArg = [];
        $body = $trace['options']['body'] ?? '';

        if (isset($trace['options']['json'])) {
            $dataArg[] = '--data-raw '.$this->escapeArgument(self::jsonEncode($trace['options']['json']));
        } elseif ('' !== $body && [] !== $body) {
            if (\is_string($body)) {
                $dataArg[] = '--data-raw '.$this->escapeArgument($body);
            } elseif (\is_array($body)) {
                try {
                    $body = self::normalizeBody($body);
                } catch (TransportException) {
                    return null;
                }
                if (!\is_string($body)) {
                    return null;
                }
                foreach (explode('&', $body) as $value) {
                    $dataArg[] = '--data-raw '.$this->escapeArgument($value);
                }
            } else {
                return null;
            }
        }

        $dataArg = $dataArg ? implode(' ', $dataArg) : null;
        $inTunnel = false;

        foreach (explode("\n", $trace['info']['debug']) as $line) {
            $line = substr($line, 0, -1);

            if ($inTunnel && !str_starts_with($line, '> ')) {
                continue;
            }

            if ('' === $line || str_starts_with($line, '< ')) {
                // End of the request, beginning of the response. Stop parsing.
                break;
            }

            if (str_starts_with($line, 'Due to a bug in curl ')) {
                // When the curl client disables debug info due to a curl bug, we cannot build the command.
                return null;
            }

            if (preg_match('/^[*<]|(Host: )/', $line)) {
                continue;
            }

            if (preg_match('/^> ([A-Z]+)/', $line, $match)) {
                if ($inTunnel = 'CONNECT' === $match[1]) {
                    continue;
                }

                // with "--request HEAD", curl waits for a body that never comes, but "--head" can't be used with data
                $command[] = 'HEAD' === $match[1] && null === $dataArg ? '--head' : \sprintf('--request %s', $match[1]);
                $command[] = \sprintf('--url %s', $this->escapeArgument($url));
                continue;
            }

            $command[] = '--header '.$this->escapeArgument($line);
        }

        if ($inTunnel) {
            return null;
        }

        if (null !== $dataArg) {
            $command[] = $dataArg;
        }

        return implode(" \\\n  ", $command);
    }

    /**
     * The command joins its arguments with "\" line continuations, so it targets a POSIX
     * shell on every platform. escapeshellarg() cannot be used: it drops bytes that are
     * not valid in the current locale, and turns "%" into a space on Windows.
     */
    private function escapeArgument(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }
}
