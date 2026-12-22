<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Event;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\VarExporter\LazyObjectInterface;

/**
 * Allows filtering of a controller callable.
 *
 * You can call getController() to retrieve the current controller. With
 * setController() you can set a new controller that is used in the processing
 * of the request.
 *
 * Controllers should be callables.
 *
 * @author Bernhard Schussek <bschussek@gmail.com>
 */
final class ControllerEvent extends KernelEvent
{
    private string|array|object $controller;
    private \ReflectionFunctionAbstract $controllerReflector;
    private array $attributes;

    public function __construct(HttpKernelInterface $kernel, callable $controller, Request $request, ?int $requestType)
    {
        parent::__construct($kernel, $request, $requestType);

        $this->setController($controller);
    }

    public function getController(): callable
    {
        return $this->controller;
    }

    public function getControllerReflector(): \ReflectionFunctionAbstract
    {
        return $this->controllerReflector;
    }

    /**
     * @param array<class-string, list<object>>|null $attributes
     */
    public function setController(callable $controller, ?array $attributes = null): void
    {
        if (null !== $attributes) {
            $this->attributes = $attributes;
        }

        if (isset($this->controller) && ($controller instanceof \Closure ? $controller == $this->controller : $controller === $this->controller)) {
            $this->controller = $controller;

            return;
        }

        if (null === $attributes) {
            unset($this->attributes);
        }

        if (\is_array($controller) && method_exists(...$controller)) {
            $this->controllerReflector = self::getRealMethod(...$controller);
        } elseif (\is_string($controller) && str_contains($controller, '::')) {
            $this->controllerReflector = new \ReflectionMethod(...explode('::', $controller, 2));
        } elseif ($controller instanceof LazyObjectInterface) {
            $this->controllerReflector = self::getRealMethod($controller, '__invoke');
        } else {
            $this->controllerReflector = new \ReflectionFunction($controller(...));

            if (($object = $this->controllerReflector->getClosureThis()) instanceof LazyObjectInterface && method_exists($object, $this->controllerReflector->name)) {
                $this->controllerReflector = self::getRealMethod($object, $this->controllerReflector->name);
            }
        }

        $this->controller = $controller;
    }

    /**
     * @template T of class-string|null
     *
     * @param T $className
     *
     * @return array<class-string, list<object>>|list<object>
     *
     * @psalm-return (T is null ? array<class-string, list<object>> : list<object>)
     */
    public function getAttributes(?string $className = null): array
    {
        if (isset($this->attributes)) {
            return null === $className ? $this->attributes : $this->attributes[$className] ?? [];
        }

        if (\is_array($this->controller) && method_exists(...$this->controller)) {
            $class = new \ReflectionClass(self::getRealClass($this->controller[0]));
        } elseif (\is_string($this->controller) && false !== $i = strpos($this->controller, '::')) {
            $class = new \ReflectionClass(substr($this->controller, 0, $i));
        } elseif ($this->controllerReflector instanceof \ReflectionMethod) {
            $class = new \ReflectionClass(self::getRealClass($this->controller instanceof \Closure ? (new \ReflectionFunction($this->controller))->getClosureThis() : $this->controller));
        } else {
            $class = str_contains($this->controllerReflector->name, '{closure') ? null : (\PHP_VERSION_ID >= 80111 ? $this->controllerReflector->getClosureCalledClass() : $this->controllerReflector->getClosureScopeClass());
        }
        $this->attributes = [];

        foreach (array_merge($class?->getAttributes() ?? [], $this->controllerReflector->getAttributes()) as $attribute) {
            if (class_exists($attribute->getName())) {
                $this->attributes[$attribute->getName()][] = $attribute->newInstance();
            }
        }

        return null === $className ? $this->attributes : $this->attributes[$className] ?? [];
    }

    private static function getRealMethod(object|string $objectOrClass, string $method): \ReflectionMethod
    {
        $class = self::getRealClass($objectOrClass);

        return new \ReflectionMethod(is_subclass_of($objectOrClass, LazyObjectInterface::class) && method_exists($class, $method) ? $class : $objectOrClass, $method);
    }

    private static function getRealClass(object|string $objectOrClass): string
    {
        // lazy objects generated by VarExporter extend the class of the service, whose attributes they don't inherit
        if (is_subclass_of($objectOrClass, LazyObjectInterface::class) && false !== $parent = get_parent_class($objectOrClass)) {
            return $parent;
        }

        return \is_object($objectOrClass) ? $objectOrClass::class : $objectOrClass;
    }
}
