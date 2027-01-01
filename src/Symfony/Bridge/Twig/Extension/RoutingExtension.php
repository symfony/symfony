<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Twig\Extension;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Attribute\AsTwigFunction;
use Twig\Extension\AbstractExtension;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Node;
use Twig\TwigFunction;

/**
 * Provides integration of the Routing component with Twig.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class RoutingExtension extends AbstractExtension
{
    public function __construct(
        private UrlGeneratorInterface $generator,
        private ?RequestStack $requestStack = null,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('url', $this->getUrl(...), ['is_safe_callback' => self::isUrlGenerationSafe(...)]),
            new TwigFunction('path', $this->getPath(...), ['is_safe_callback' => self::isUrlGenerationSafe(...)]),
            new TwigFunction('current_path', $this->getCurrentPath(...)),
        ];
    }

    #[AsTwigFunction('path', isSafeCallback: [self::class, 'isUrlGenerationSafe'])]
    public function getPath(string $name, array $parameters = [], bool $relative = false): string
    {
        return $this->generator->generate($name, $parameters, $relative ? UrlGeneratorInterface::RELATIVE_PATH : UrlGeneratorInterface::ABSOLUTE_PATH);
    }

    #[AsTwigFunction('url', isSafeCallback: [self::class, 'isUrlGenerationSafe'])]
    public function getUrl(string $name, array $parameters = [], bool $schemeRelative = false): string
    {
        return $this->generator->generate($name, $parameters, $schemeRelative ? UrlGeneratorInterface::NETWORK_PATH : UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * Returns the path of the page being visited, query string included, after changing some of its parameters.
     *
     * The main request is used, so that the result is the same in embedded controllers.
     *
     * @param array<string, mixed> $parameters The route or query parameters to change; null removes a parameter
     */
    #[AsTwigFunction('current_path')]
    public function getCurrentPath(array $parameters = []): string
    {
        if (null === $this->requestStack) {
            throw new \LogicException(\sprintf('The "current_path()" function requires an instance of "%s".', RequestStack::class));
        }

        $request = $this->requestStack->getMainRequest();

        if (null === $route = $request?->attributes->get('_route')) {
            throw new \RuntimeException('The "current_path()" function can only be used when the main request matched a route.');
        }

        $routeParameters = $request->attributes->get('_route_params', []);
        $query = $request->query->all();

        foreach ($parameters as $name => $value) {
            if ('_query' === $name) {
                $query = array_replace($query, $value);
            } elseif ('_fragment' === $name) {
                $routeParameters[$name] = $value;
            } elseif (\array_key_exists($name, $routeParameters)) {
                // when the parameter isn't in the path of the route, its current value can come from the query string
                $routeParameters[$name] = $value;
                unset($query[$name]);
            } else {
                $query[$name] = $value;
            }
        }

        // the query string is user input: passing it as "_query" prevents it from changing the route parameters
        return $this->generator->generate($route, ['_query' => $query] + $routeParameters);
    }

    /**
     * Determines at compile time whether the generated URL will be safe and thus
     * saving the unneeded automatic escaping for performance reasons.
     *
     * The URL generation process percent encodes non-alphanumeric characters. So there is no risk
     * that malicious/invalid characters are part of the URL. The only character within a URL that
     * must be escaped in html is the ampersand ("&") which separates query params. So we cannot mark
     * the URL generation as always safe, but only when we are sure there won't be multiple query
     * params. This is the case when there are none or only one constant parameter given.
     * E.g. we know beforehand this will be safe:
     * - path('route')
     * - path('route', {'param': 'value'})
     * But the following may not:
     * - path('route', var)
     * - path('route', {'param': ['val1', 'val2'] }) // a sub-array
     * - path('route', {'param1': 'value1', 'param2': 'value2'})
     * If param1 and param2 reference placeholder in the route, it would still be safe. But we don't know.
     *
     * @param Node $argsNode The arguments of the path/url function
     *
     * @return array An array with the contexts the URL is safe
     */
    public static function isUrlGenerationSafe(Node $argsNode): array
    {
        // support named arguments
        $paramsNode = $argsNode->hasNode('parameters') ? $argsNode->getNode('parameters') : (
            $argsNode->hasNode(1) ? $argsNode->getNode(1) : null
        );

        if (null === $paramsNode || $paramsNode instanceof ArrayExpression && \count($paramsNode) <= 2
            && (!$paramsNode->hasNode(1) || $paramsNode->getNode(1) instanceof ConstantExpression)
        ) {
            return ['html'];
        }

        return [];
    }
}
