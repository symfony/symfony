<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Tests\Provider;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Exception\UnsupportedSchemeException;
use Symfony\Component\Translation\Provider\AbstractProviderFactory;
use Symfony\Component\Translation\Provider\ProviderFactoryInterface;
use Symfony\Component\Translation\Provider\TranslationProviderCollectionFactory;

class SensitiveParameterTest extends TestCase
{
    public function testDsnIsMarkedAsSensitive()
    {
        $methodsByClass = [
            ProviderFactoryInterface::class => ['create', 'supports'],
            AbstractProviderFactory::class => ['supports', 'getUser', 'getPassword'],
            TranslationProviderCollectionFactory::class => ['fromDsnObject'],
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
