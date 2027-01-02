<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Transport;

use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;

/**
 * @author Konstantin Myakshin <molodchick@gmail.com>
 */
final class SendmailTransportFactory extends AbstractTransportFactory
{
    public function create(#[\SensitiveParameter] Dsn $dsn): TransportInterface
    {
        if ('sendmail+smtp' === $dsn->getScheme() || 'sendmail' === $dsn->getScheme()) {
            $transport = new SendmailTransport($dsn->getOption('command'), $this->dispatcher, $this->logger);
            if (null !== ($timeout = $dsn->getOption('timeout'))) {
                if (!is_numeric($timeout) || !is_finite((float) $timeout) || (float) $timeout <= 0) {
                    throw new InvalidArgumentException(\sprintf('The "timeout" option is not valid: it must be a positive number of seconds, "%s" given.', $timeout));
                }
                $transport->setTimeout((float) $timeout);
            }

            return $transport;
        }

        throw new UnsupportedSchemeException($dsn, 'sendmail', $this->getSupportedSchemes());
    }

    protected function getSupportedSchemes(): array
    {
        return ['sendmail', 'sendmail+smtp'];
    }
}
