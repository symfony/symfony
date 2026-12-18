<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\ParameterBagUtils;

class ParameterBagUtilsTest extends TestCase
{
    #[DataProvider('provideNestedPaths')]
    public function testGetParameterBagValue(array $parameters, string $path, mixed $expected)
    {
        $this->assertSame($expected, ParameterBagUtils::getParameterBagValue(new ParameterBag($parameters), $path));
    }

    #[DataProvider('provideNestedPaths')]
    public function testGetRequestParameterValue(array $parameters, string $path, mixed $expected)
    {
        $this->assertSame($expected, ParameterBagUtils::getRequestParameterValue(Request::create('/', 'POST', $parameters), $path));
    }

    public static function provideNestedPaths(): iterable
    {
        yield 'nested value' => [['login' => ['username' => 'foo']], 'login[username]', 'foo'];
        yield 'missing key' => [['login' => ['username' => 'foo']], 'login[password]', null];
        yield 'missing root' => [[], 'login[username]', null];
        yield 'scalar root' => [['login' => 'foo'], 'login[username]', null];
        yield 'scalar root and deeper path' => [['login' => 'foo'], 'login[a][b]', null];
        yield 'scalar leaf and deeper path' => [['login' => ['username' => 'foo']], 'login[username][0]', null];
        yield 'null leaf and deeper path' => [['login' => ['username' => null]], 'login[username][0]', null];
    }

    public function testGetRequestParameterValueFallsBackOnTheRequestWhenTheGivenParametersAreScalar()
    {
        $request = Request::create('/', 'POST', ['remember' => ['me' => '1']]);

        $this->assertSame('1', ParameterBagUtils::getRequestParameterValue($request, 'remember[me]', ['remember' => 'on']));
    }
}
