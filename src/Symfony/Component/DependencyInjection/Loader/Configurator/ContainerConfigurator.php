<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Symfony\Component\Config\Loader\ParamConfigurator;
use Symfony\Component\DependencyInjection\Argument\AbstractArgument;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedClassMapArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Loader\UndefinedExtensionHandler;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\ExpressionLanguage\Expression;

/**
 * @author Nicolas Grekas <p@tchwork.com>
 */
class ContainerConfigurator extends AbstractConfigurator
{
    public const FACTORY = 'container';

    private array $instanceof;
    private int $anonymousCount = 0;

    public function __construct(
        private ContainerBuilder $container,
        private PhpFileLoader $loader,
        array &$instanceof,
        private string $path,
        private string $file,
        private ?string $env = null,
    ) {
        $this->instanceof = &$instanceof;
    }

    final public function extension(string $namespace, mixed $config, bool $prepend = false): void
    {
        $config = static::processValue($config) ?? [];

        if ($prepend) {
            if (\is_array($config)) {
                $this->container->prependExtensionConfig($namespace, $config);

                return;
            }

            // reserve the first place in the load order, as prependExtensionConfig() accepts only arrays
            $this->container->prependExtensionConfig($namespace, []);
            $configs = $this->container->getExtensionConfig($namespace);
            $configs[0] = $config;
            $this->container->setExtensionConfig($namespace, $configs);

            return;
        }

        if (!$this->container->hasExtension($namespace)) {
            $extensions = array_filter(\array_map(static fn (ExtensionInterface $ext) => $ext->getAlias(), $this->container->getExtensions()));
            throw new InvalidArgumentException(UndefinedExtensionHandler::getErrorMessage($namespace, $this->file, $namespace, $extensions, UndefinedExtensionHandler::getPackages($this->container)));
        }

        if (\is_array($config)) {
            $this->container->loadFromExtension($namespace, $config);

            return;
        }

        // loadFromExtension() takes an array; let it check the container and resolve the
        // extension, then swap the empty config it appended for the value it cannot take
        $this->container->loadFromExtension($namespace);
        $namespace = $this->container->getExtension($namespace)->getAlias();
        $configs = $this->container->getExtensionConfig($namespace);
        $configs[array_key_last($configs)] = $config;
        $this->container->setExtensionConfig($namespace, $configs);
    }

    final public function import(string $resource, ?string $type = null, bool|string $ignoreErrors = false, string|array|null $exclude = null): void
    {
        $this->loader->setCurrentDir(\dirname($this->path));
        $this->loader->import($resource, $type, $ignoreErrors, $this->file, $exclude);
    }

    final public function parameters(): ParametersConfigurator
    {
        return new ParametersConfigurator($this->container);
    }

    final public function services(): ServicesConfigurator
    {
        return new ServicesConfigurator($this->container, $this->loader, $this->instanceof, $this->path, $this->anonymousCount);
    }

    /**
     * Get the current environment to be able to write conditional configuration.
     */
    final public function env(): ?string
    {
        return $this->env;
    }

    final public function withPath(string $path): static
    {
        $clone = clone $this;
        $clone->path = $clone->file = $path;
        $clone->loader->setCurrentDir(\dirname($path));

        return $clone;
    }
}

/**
 * Creates a parameter.
 */
function param(string $name): ParamConfigurator
{
    return new ParamConfigurator($name);
}

/**
 * Creates a reference to a service.
 */
function service(string $serviceId): ReferenceConfigurator
{
    return new ReferenceConfigurator($serviceId);
}

/**
 * Creates an inline service.
 */
function inline_service(?string $class = null): InlineServiceConfigurator
{
    return new InlineServiceConfigurator(new Definition($class));
}

/**
 * Creates a reference to a service that is injected as a lazy proxy.
 *
 * @param string|string[] $interfaces The interface(s) the proxy should implement, or none to proxy the service's own class
 */
function lazy_proxy(string $serviceId, string|array $interfaces = []): LazyProxyReferenceConfigurator
{
    return new LazyProxyReferenceConfigurator($serviceId, $interfaces);
}

/**
 * Creates a service locator.
 *
 * @param array<ReferenceConfigurator|InlineServiceConfigurator> $values
 */
function service_locator(array $values): ServiceLocatorArgument
{
    $values = AbstractConfigurator::processValue($values, true);

    return new ServiceLocatorArgument($values);
}

/**
 * Creates a lazy iterator.
 *
 * @param ReferenceConfigurator[] $values
 */
function iterator(array $values): IteratorArgument
{
    return new IteratorArgument(AbstractConfigurator::processValue($values, true));
}

/**
 * Creates a lazy iterator by tag name.
 *
 * @param string          $tag            The name of the tag identifying the target services
 * @param string|null     $indexAttribute The name of the attribute that defines the key referencing each service in the tagged collection
 * @param string|string[] $exclude        Services to exclude from the iterator
 * @param bool            $excludeSelf    Whether to automatically exclude the referencing service from the iterator
 *
 * @stable-parameter-names
 */
function tagged_iterator(string $tag, ?string $indexAttribute = null, string|array|null $exclude = [], bool|string|null $excludeSelf = true, ...$_): TaggedIteratorArgument
{
    if (\func_num_args() > 4 || !\is_bool($excludeSelf) || \array_key_exists('defaultIndexMethod', $_) || \array_key_exists('defaultPriorityMethod', $_) || (\is_string($exclude) && str_starts_with($exclude, 'get') && ctype_upper($exclude[3] ?? ''))) {
        [, , $defaultIndexMethod, $defaultPriorityMethod, $exclude, $excludeSelf] = \func_get_args() + [2 => null, null, [], true];
        $defaultIndexMethod = $_['defaultIndexMethod'] ?? $defaultIndexMethod;
        $defaultPriorityMethod = $_['defaultPriorityMethod'] ?? $defaultPriorityMethod;
    } else {
        $defaultIndexMethod = false;
        $defaultPriorityMethod = false;
    }

    if (false !== $defaultIndexMethod || false !== $defaultPriorityMethod) {
        return new TaggedIteratorArgument($tag, $indexAttribute, $defaultIndexMethod, false, $defaultPriorityMethod, (array) $exclude, $excludeSelf);
    }

    return new TaggedIteratorArgument($tag, $indexAttribute, false, (array) $exclude, $excludeSelf);
}

/**
 * Creates a service locator by tag name.
 *
 * @param string          $tag            The name of the tag identifying the target services
 * @param string|null     $indexAttribute The name of the attribute that defines the key referencing each service in the tagged collection
 * @param string|string[] $exclude        Services to exclude from the iterator
 * @param bool            $excludeSelf    Whether to automatically exclude the referencing service from the iterator
 */
function tagged_locator(string $tag, ?string $indexAttribute = null, string|array|null $exclude = [], bool|string|null $excludeSelf = true, ...$_): ServiceLocatorArgument
{
    if (\func_num_args() > 4 || !\is_bool($excludeSelf) || \array_key_exists('defaultIndexMethod', $_) || \array_key_exists('defaultPriorityMethod', $_) || (\is_string($exclude) && str_starts_with($exclude, 'get') && ctype_upper($exclude[3] ?? ''))) {
        [, , $defaultIndexMethod, $defaultPriorityMethod, $exclude, $excludeSelf] = \func_get_args() + [2 => null, null, [], true];
        $defaultIndexMethod = $_['defaultIndexMethod'] ?? $defaultIndexMethod;
        $defaultPriorityMethod = $_['defaultPriorityMethod'] ?? $defaultPriorityMethod;
    } else {
        $defaultIndexMethod = false;
        $defaultPriorityMethod = false;
    }

    if (false !== $defaultIndexMethod || false !== $defaultPriorityMethod) {
        return new ServiceLocatorArgument(new TaggedIteratorArgument($tag, $indexAttribute, $defaultIndexMethod, true, $defaultPriorityMethod, (array) $exclude, $excludeSelf));
    }

    return new ServiceLocatorArgument(new TaggedIteratorArgument($tag, $indexAttribute, true, (array) $exclude, $excludeSelf));
}

/**
 * Creates a class map by resource tag name.
 *
 * @param string          $tag            The tag name identifying the target classes
 * @param string|null     $indexAttribute The name of the attribute that defines the key referencing each class in the tagged collection; defaults to the tag's last dot-segment
 * @param string|string[] $exclude        A FQCN or a list of FQCNs to exclude from the class map
 */
function tagged_class_map(string $tag, ?string $indexAttribute = null, string|array $exclude = []): TaggedClassMapArgument
{
    return new TaggedClassMapArgument($tag, $indexAttribute, (array) $exclude);
}

/**
 * Creates an expression.
 */
function expr(string $expression): ExpressionConfigurator
{
    return new ExpressionConfigurator($expression);
}

/**
 * Creates an abstract argument.
 */
function abstract_arg(string $description): AbstractArgument
{
    return new AbstractArgument($description);
}

/**
 * Creates an environment variable reference.
 */
function env(string $name): EnvConfigurator
{
    return new EnvConfigurator($name);
}

/**
 * Creates a closure service reference.
 */
function service_closure(string $serviceId): ClosureReferenceConfigurator
{
    return new ClosureReferenceConfigurator($serviceId);
}

/**
 * Creates a closure.
 */
function closure(string|array|\Closure|ReferenceConfigurator|Expression $callable): InlineServiceConfigurator
{
    return (new InlineServiceConfigurator(new Definition('Closure')))
        ->factory(['Closure', 'fromCallable'])
        ->args([$callable]);
}
