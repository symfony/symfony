<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Deadline;
use Symfony\Component\HttpClient\HttpOptions;

/**
 * @author Kévin Dunglas <dunglas@gmail.com>
 */
class HttpOptionsTest extends TestCase
{
    public function testBufferAcceptsEveryFormOfTheOption()
    {
        $stream = fopen('php://temp', 'w+');
        $closure = static fn (array $headers): bool => true;

        try {
            $this->assertSame(['buffer' => false], (new HttpOptions())->buffer(false)->toArray());
            $this->assertSame(['buffer' => $stream], (new HttpOptions())->buffer($stream)->toArray());
            $this->assertSame(['buffer' => $closure], (new HttpOptions())->buffer($closure)->toArray());
        } finally {
            fclose($stream);
        }
    }

    public static function provideSetAuthBasic(): iterable
    {
        yield ['user:password', 'user', 'password'];
        yield ['user:password', 'user:password'];
        yield ['user', 'user'];
        yield ['user:0', 'user', '0'];
    }

    #[DataProvider('provideSetAuthBasic')]
    public function testSetAuthBasic(string $expected, string $user, string $password = '')
    {
        $this->assertSame($expected, (new HttpOptions())->setAuthBasic($user, $password)->toArray()['auth_basic']);
    }

    public function testSetAuthBearer()
    {
        $this->assertSame('foobar', (new HttpOptions())->setAuthBearer('foobar')->toArray()['auth_bearer']);
    }

    public function testSetPassphraseMarksPassphraseAsSensitive()
    {
        $parameter = (new \ReflectionMethod(HttpOptions::class, 'setPassphrase'))->getParameters()[0];

        $this->assertNotEmpty($parameter->getAttributes(\SensitiveParameter::class));
    }

    public function testSetHeader()
    {
        $options = new HttpOptions();
        $options->setHeader('Accept', 'application/json');
        $this->assertSame(['Accept' => 'application/json'], $options->toArray()['headers']);
        $options->setHeader('Accept-Language', 'en-US,en;q=0.5');
        $this->assertSame(['Accept' => 'application/json', 'Accept-Language' => 'en-US,en;q=0.5'], $options->toArray()['headers']);
        $options->setHeader('Accept', 'application/html');
        $this->assertSame(['Accept' => 'application/html', 'Accept-Language' => 'en-US,en;q=0.5'], $options->toArray()['headers']);
    }

    public function testSetMaxResponseSize()
    {
        $this->assertSame(['max_response_size' => 1024], (new HttpOptions())->setMaxResponseSize(1024)->toArray());
    }

    public function testSetMaxConnectDuration()
    {
        $this->assertSame(5.0, (new HttpOptions())->setMaxConnectDuration(5.0)->toArray()['max_connect_duration']);
    }

    public function testSetDeadline()
    {
        $deadline = Deadline::after(15);

        $this->assertSame($deadline, (new HttpOptions())->setDeadline($deadline)->toArray()['deadline']);
    }
}
