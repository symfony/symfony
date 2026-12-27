<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Transport\Smtp;

use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;
use Symfony\Component\Mailer\Transport\AbstractTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * @author Konstantin Myakshin <molodchick@gmail.com>
 */
final class EsmtpTransportFactory extends AbstractTransportFactory
{
    public function create(#[\SensitiveParameter] Dsn $dsn): TransportInterface
    {
        if (!\in_array($dsn->getScheme(), $this->getSupportedSchemes(), true)) {
            throw new UnsupportedSchemeException($dsn, 'smtp', $this->getSupportedSchemes());
        }

        $requireTls = $dsn->getBooleanOption('require_tls');
        $unixSocket = $dsn->getOption('unix_socket', '');
        $sourceIp = $dsn->getOption('source_ip', '');
        if ('' !== $unixSocket) {
            if (!\is_string($unixSocket) || str_contains($unixSocket, "\0")) {
                throw new InvalidArgumentException('The "unix_socket" option must be a valid socket path.');
            }

            if ('smtps' === $dsn->getScheme() || $requireTls) {
                throw new InvalidArgumentException('The "unix_socket" option cannot be used with "smtps" or "require_tls".');
            }

            if (null !== $dsn->getPort()) {
                throw new InvalidArgumentException('The "unix_socket" option cannot be used with a port.');
            }

            if ('' !== $sourceIp) {
                throw new InvalidArgumentException('The "unix_socket" option cannot be used with "source_ip".');
            }

            if ($dsn->getBooleanOption('auto_tls')) {
                throw new InvalidArgumentException('The "unix_socket" option cannot be used with "auto_tls" enabled.');
            }
        }

        $autoTls = '' === $unixSocket && ('' === $dsn->getOption('auto_tls') || $dsn->getBooleanOption('auto_tls', true));
        $tls = 'smtps' === $dsn->getScheme() ? true : ($autoTls ? null : false);
        $port = $dsn->getPort(0);
        $host = $dsn->getHost();

        $transport = new EsmtpTransport($host, $port, $tls, $this->dispatcher, $this->logger);
        $transport->setAutoTls($autoTls);
        $transport->setRequireTls($requireTls);

        /** @var SocketStream $stream */
        $stream = $transport->getStream();
        if ('' !== $unixSocket) {
            $stream->setUnixSocket($unixSocket);
        }
        if ('' !== $sourceIp) {
            $stream->setSourceIp($sourceIp);
        }

        if (null !== ($timeout = $dsn->getOption('timeout'))) {
            if (!is_numeric($timeout) || (float) $timeout <= 0) {
                throw new InvalidArgumentException(\sprintf('The "timeout" option is not valid: it must be a positive number of seconds, "%s" given.', $timeout));
            }
            $stream->setTimeout((float) $timeout);
        }
        $streamOptions = $stream->getStreamOptions();

        if ('' !== $dsn->getOption('verify_peer') && !$dsn->getBooleanOption('verify_peer', true)) {
            $streamOptions['ssl']['verify_peer'] = false;
            $streamOptions['ssl']['verify_peer_name'] = false;
        }

        if (null !== $peerFingerprint = $dsn->getOption('peer_fingerprint')) {
            $streamOptions['ssl']['peer_fingerprint'] = $peerFingerprint;
        }

        $stream->setStreamOptions($streamOptions);

        if (null !== ($user = $dsn->getUser())) {
            $transport->setUsername($user);
        }

        if (null !== ($password = $dsn->getPassword())) {
            $transport->setPassword($password);
        }

        if (null !== ($localDomain = $dsn->getOption('local_domain'))) {
            $transport->setLocalDomain($localDomain);
        }

        if (null !== ($maxPerSecond = $dsn->getOption('max_per_second'))) {
            $transport->setMaxPerSecond((float) $maxPerSecond);
        }

        if (null !== ($restartThreshold = $dsn->getOption('restart_threshold'))) {
            $transport->setRestartThreshold((int) $restartThreshold, (int) $dsn->getOption('restart_threshold_sleep', 0));
        }

        if (null !== ($pingThreshold = $dsn->getOption('ping_threshold'))) {
            $transport->setPingThreshold((int) $pingThreshold);
        }

        return $transport;
    }

    protected function getSupportedSchemes(): array
    {
        return ['smtp', 'smtps'];
    }
}
