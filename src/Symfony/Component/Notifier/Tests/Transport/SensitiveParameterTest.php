<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Tests\Transport;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Exception\UnsupportedSchemeException;
use Symfony\Component\Notifier\Transport;
use Symfony\Component\Notifier\Transport\AbstractTransportFactory;
use Symfony\Component\Notifier\Transport\TransportFactoryInterface;

class SensitiveParameterTest extends TestCase
{
    public function testDsnIsMarkedAsSensitive()
    {
        $methodsByClass = [
            TransportFactoryInterface::class => ['create', 'supports'],
            AbstractTransportFactory::class => ['supports', 'getUser', 'getPassword'],
            Transport::class => ['fromDsnObject'],
            UnsupportedSchemeException::class => ['__construct'],
        ];

        foreach ($methodsByClass as $class => $methods) {
            foreach ($methods as $method) {
                $parameter = new \ReflectionParameter([$class, $method], 'dsn');

                $this->assertNotEmpty($parameter->getAttributes(\SensitiveParameter::class), \sprintf('%s::%s() must redact its DSN.', $class, $method));
            }
        }
    }
}
