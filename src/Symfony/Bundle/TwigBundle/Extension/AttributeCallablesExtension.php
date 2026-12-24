<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\TwigBundle\Extension;

use Twig\Extension\AbstractExtension;
use Twig\Extension\AttributeExtension;
use Twig\Extension\ExtensionInterface;

/**
 * Provides the callables declared with attributes by the extensions that cannot be registered through AttributeExtension, because they provide other things too.
 *
 * @internal
 */
final class AttributeCallablesExtension extends AbstractExtension
{
    /**
     * @param list<class-string<ExtensionInterface>> $classes
     */
    public function __construct(
        private readonly array $classes,
    ) {
    }

    public function getFilters(): array
    {
        $filters = [];
        foreach ($this->classes as $class) {
            $filters[] = (new AttributeExtension($class))->getFilters();
        }

        return array_merge(...$filters);
    }

    public function getFunctions(): array
    {
        $functions = [];
        foreach ($this->classes as $class) {
            $functions[] = (new AttributeExtension($class))->getFunctions();
        }

        return array_merge(...$functions);
    }

    public function getTests(): array
    {
        $tests = [];
        foreach ($this->classes as $class) {
            $tests[] = (new AttributeExtension($class))->getTests();
        }

        return array_merge(...$tests);
    }
}
