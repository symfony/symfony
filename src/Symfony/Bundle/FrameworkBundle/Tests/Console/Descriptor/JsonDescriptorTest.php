<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\Tests\Console\Descriptor;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Descriptor\JsonDescriptor;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\ExpressionLanguage\Expression;

class JsonDescriptorTest extends AbstractDescriptorTestCase
{
    #[DataProvider('provideDefinitionArguments')]
    public function testDescribeDefinitionArgument(mixed $argument, mixed $expected)
    {
        $output = new BufferedOutput();
        (new JsonDescriptor())->describe($output, new Definition('stdClass', [$argument]));

        $this->assertSame([$expected], json_decode($output->fetch(), true)['arguments']);
    }

    public static function provideDefinitionArguments(): iterable
    {
        $parameter = ['type' => 'parameter', 'id' => 'kernel.secret'];
        $expression = ['type' => 'expression', 'text' => 'service("foo").bar()'];

        yield 'parameter' => [new Parameter('kernel.secret'), $parameter];
        yield 'expression' => [new Expression('service("foo").bar()'), $expression];
        yield 'array' => [['a' => new Parameter('kernel.secret'), 'b' => new Expression('service("foo").bar()')], ['a' => $parameter, 'b' => $expression]];
        yield 'iterator' => [new IteratorArgument([new Parameter('kernel.secret'), new Expression('service("foo").bar()')]), [$parameter, $expression]];
        yield 'string' => ['%env(FOO)%', '%env(FOO)%'];
    }

    protected static function getDescriptor()
    {
        return new JsonDescriptor();
    }

    protected static function getFormat()
    {
        return 'json';
    }
}
