<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Controller\ArgumentResolver;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\SourceValueResolverInterface;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\Stopwatch\Stopwatch;

/**
 * @internal
 */
final class TraceableSourceValueResolver implements ValueResolverInterface, SourceValueResolverInterface
{
    private readonly TraceableValueResolver $resolver;

    public function __construct(ValueResolverInterface&SourceValueResolverInterface $inner, Stopwatch $stopwatch)
    {
        $this->resolver = new TraceableValueResolver($inner, $stopwatch);
    }

    public static function wrap(ValueResolverInterface $inner, Stopwatch $stopwatch): ValueResolverInterface
    {
        return $inner instanceof SourceValueResolverInterface ? new self($inner, $stopwatch) : new TraceableValueResolver($inner, $stopwatch);
    }

    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        return $this->resolver->resolve($request, $argument);
    }

    public function getDecoratedResolver(): ValueResolverInterface
    {
        return $this->resolver->getDecoratedResolver();
    }
}
