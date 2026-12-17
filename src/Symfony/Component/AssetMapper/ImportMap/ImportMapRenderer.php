<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AssetMapper\ImportMap;

use Psr\Link\EvolvableLinkProviderInterface;
use Symfony\Component\Asset\Packages;
use Symfony\Component\Console\Helper\CommandInvocation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\WebLink\EventListener\AddLinkHeaderListener;
use Symfony\Component\WebLink\GenericLinkProvider;
use Symfony\Component\WebLink\Link;

/**
 * @author Kévin Dunglas <kevin@dunglas.dev>
 * @author Ryan Weaver <ryan@symfonycasts.com>
 *
 * @final
 */
class ImportMapRenderer
{
    // https://generator.jspm.io/#S2NnYGAIzSvJLMlJTWEAAMYOgCAOAA
    private const DEFAULT_ES_MODULE_SHIMS_POLYFILL_URL = 'https://ga.jspm.io/npm:es-module-shims@1.10.0/dist/es-module-shims.js';
    private const DEFAULT_ES_MODULE_SHIMS_POLYFILL_INTEGRITY = 'sha384-ie1x72Xck445i0j4SlNJ5W5iGeL3Dpa0zD48MZopgWsjNB/lt60SuG1iduZGNnJn';

    private const LOADER_JSON = 'export default (async()=>await(await fetch(`%s`)).json())()';
    private const LOADER_CSS = 'document.head.appendChild(Object.assign(document.createElement(`link`),{rel:`stylesheet`,href:`%s`}))';
    private const LOADER_CSS_WITH_INTEGRITY = 'document.head.appendChild(Object.assign(document.createElement(`link`),{rel:`stylesheet`,href:`%s`,integrity:`%s`,crossOrigin:`anonymous`}))';

    private array $rendered = [];

    public function __construct(
        private readonly ImportMapGenerator $importMapGenerator,
        private readonly ?Packages $assetPackages = null,
        private readonly string $charset = 'UTF-8',
        private readonly string|false $polyfillImportName = false,
        private readonly array $scriptAttributes = [],
        private readonly ?RequestStack $requestStack = null,
    ) {
    }

    public function render(string|array $entryPoint, array $attributes = []): string
    {
        $entryPoint = (array) $entryPoint;

        $importMapData = $this->importMapGenerator->getImportMapData($entryPoint, $this->polyfillImportName ?: null);
        $importMap = [];
        $integrity = [];
        $modulePreloads = [];
        $webLinks = [];
        $polyfillPath = null;
        $polyfillIntegrity = null;
        $styleIntegrity = [];
        foreach ($importMapData as $importName => $data) {
            $path = $data['path'];

            if ($this->assetPackages) {
                // ltrim so the subdirectory (if needed) can be prepended
                $path = $this->assetPackages->getUrl(ltrim($path, '/'));
            }

            // if this represents the polyfill, hide it from the import map
            if ($importName === $this->polyfillImportName) {
                $polyfillPath = $path;
                $polyfillIntegrity = $data['integrity'] ?? null;
                continue;
            }

            // for subdirectories or CDNs, the import name needs to be the full URL
            if (str_starts_with($importName, '/') && $this->assetPackages) {
                $importName = $this->assetPackages->getUrl(ltrim($importName, '/'));
            }

            $preload = $data['preload'] ?? false;
            if ('json' === $data['type']) {
                $importMap[$importName] = $this->createLoaderUrl(self::LOADER_JSON, $path);
                if ($preload) {
                    $webLinks[$path] = 'fetch';
                }
            } elseif ('css' !== $data['type']) {
                $importMap[$importName] = $path;
                if (isset($data['integrity'])) {
                    $integrity[$path] = $data['integrity'];
                }
                if ($preload) {
                    $modulePreloads[$path] = $data['integrity'] ?? null;
                }
            } elseif ($preload) {
                $webLinks[$path] = 'style';
                $styleIntegrity[$path] = $data['integrity'] ?? null;
                // importmap entry is a noop
                $importMap[$importName] = 'data:application/javascript,';
            } elseif (isset($data['integrity'])) {
                $importMap[$importName] = $this->createLoaderUrl(self::LOADER_CSS_WITH_INTEGRITY, $path, $data['integrity']);
            } else {
                $importMap[$importName] = $this->createLoaderUrl(self::LOADER_CSS, $path);
            }
        }

        // the HTML only depends on these values, so it can be reused when they did not change
        $inputs = [$entryPoint, $attributes, $importMap, $integrity, $modulePreloads, $webLinks, $styleIntegrity, $polyfillPath, $polyfillIntegrity];
        $renderKey = implode("\n", $entryPoint);

        if (($this->rendered[$renderKey][0] ?? null) === $inputs) {
            if (class_exists(AddLinkHeaderListener::class) && $request = $this->requestStack?->getCurrentRequest()) {
                $this->addWebLinkPreloads($request, $webLinks, $styleIntegrity);
            }

            return $this->rendered[$renderKey][1];
        }

        $output = '';
        foreach ($webLinks as $url => $as) {
            if ('style' === $as) {
                $styleAttributes = isset($styleIntegrity[$url]) ? " integrity=\"{$this->escapeAttributeValue($styleIntegrity[$url])}\" crossorigin=\"anonymous\"" : '';
                $output .= "\n<link rel=\"stylesheet\" href=\"{$this->escapeAttributeValue($url)}\"$styleAttributes>";
            }
        }

        if (class_exists(AddLinkHeaderListener::class) && $request = $this->requestStack?->getCurrentRequest()) {
            $this->addWebLinkPreloads($request, $webLinks, $styleIntegrity);
        }

        $scriptAttributes = $attributes || $this->scriptAttributes ? ' '.$this->createAttributesString($attributes) : '';
        $importMapConfig = ['imports' => $importMap ?: new \stdClass()];
        if ($integrity) {
            $importMapConfig['integrity'] = $integrity;
        }
        $importMapJson = json_encode($importMapConfig, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_HEX_TAG);
        $output .= <<<HTML

            <script type="importmap"$scriptAttributes>
            $importMapJson
            </script>
            HTML;

        if (false !== $this->polyfillImportName && null === $polyfillPath) {
            if ('es-module-shims' !== $this->polyfillImportName) {
                $command = class_exists(CommandInvocation::class) ? CommandInvocation::format('importmap:require', 'bin/console') : 'importmap:require';

                throw new \InvalidArgumentException(\sprintf('The JavaScript module polyfill was not found in your import map. Either disable the polyfill or run "%s "%s"" to install it.', $command, $this->polyfillImportName));
            }

            // a fallback for the default polyfill in case it's not in the importmap
            $polyfillPath = self::DEFAULT_ES_MODULE_SHIMS_POLYFILL_URL;
        }

        if ($polyfillPath) {
            $polyfillAttributes = $attributes + $this->scriptAttributes;

            // Add security attributes for the default polyfill hosted on jspm.io
            if (null !== $polyfillIntegrity) {
                $polyfillAttributes = ['crossorigin' => $polyfillAttributes['crossorigin'] ?? 'anonymous', 'integrity' => $polyfillIntegrity] + $polyfillAttributes;
            }

            if (self::DEFAULT_ES_MODULE_SHIMS_POLYFILL_URL === $polyfillPath) {
                $polyfillAttributes = [
                    'crossorigin' => 'anonymous',
                    'integrity' => self::DEFAULT_ES_MODULE_SHIMS_POLYFILL_INTEGRITY,
                ] + $polyfillAttributes;
            }

            // The CSP nonce changes per request and must not be baked into the inlined script
            // body — otherwise the rendered <head> changes on every render, which breaks Turbo's
            // <head> signature check and any cache that keys on the response body. Propagate it
            // at runtime from the parent <script> element instead.
            unset($polyfillAttributes['nonce']);

            $output .= <<<HTML
                <script$scriptAttributes>
                if (!HTMLScriptElement.supports || !HTMLScriptElement.supports('importmap')) (function () {
                    const script = document.createElement('script');
                    script.src = '{$this->escapeAttributeValue($polyfillPath, \ENT_NOQUOTES)}';
                    if (document.currentScript?.nonce) script.nonce = document.currentScript.nonce;
                    {$this->createAttributesString($polyfillAttributes, "script.setAttribute('%s', '%s');", "\n    ", \ENT_NOQUOTES)}
                    document.head.appendChild(script);
                })();
                </script>
                HTML;
        }

        foreach ($modulePreloads as $url => $integrity) {
            $url = $this->escapeAttributeValue($url);
            $integrity = null === $integrity ? '' : ' integrity="'.$this->escapeAttributeValue($integrity).'"';

            $output .= "\n<link rel=\"modulepreload\" href=\"$url\"$integrity>";
        }

        if ($entryPoint) {
            $output .= "\n<script type=\"module\"$scriptAttributes>";
            foreach ($entryPoint as $entryPointName) {
                $entryPointName = $this->escapeAttributeValue($entryPointName);

                $output .= "import '".str_replace("'", "\\'", $entryPointName)."';";
            }
            $output .= '</script>';
        }

        $this->rendered[$renderKey] = [$inputs, $output];

        return $output;
    }

    private function createLoaderUrl(string $loader, string ...$values): string
    {
        $loader = \sprintf($loader, ...array_map(static fn ($value): string => addcslashes($value, '\\`$'), $values));

        // Polyfills like es-module-shims inline the URL in single-quoted strings without escaping it
        return 'data:application/javascript,'.strtr($loader, ['%' => '%25', '#' => '%23', "'" => '%27', '\\' => '%5C']);
    }

    private function escapeAttributeValue(string $value, int $flags = \ENT_COMPAT | \ENT_SUBSTITUTE): string
    {
        $value = htmlspecialchars($value, $flags, $this->charset);

        return \ENT_NOQUOTES & $flags ? addslashes($value) : $value;
    }

    private function createAttributesString(array $attributes, string $pattern = '%s="%s"', string $glue = ' ', int $flags = \ENT_COMPAT | \ENT_SUBSTITUTE): string
    {
        $attributeString = '';

        $attributes += $this->scriptAttributes;
        if (isset($attributes['src']) || isset($attributes['type'])) {
            throw new \InvalidArgumentException(\sprintf('The "src" and "type" attributes are not allowed on the <script> tag rendered by "%s".', self::class));
        }

        foreach ($attributes as $name => $value) {
            if ('' !== $attributeString) {
                $attributeString .= $glue;
            }
            if (true === $value) {
                $value = $name;
            }
            $attributeString .= \sprintf($pattern, $this->escapeAttributeValue($name, $flags), $this->escapeAttributeValue($value, $flags));
        }

        $attributeString = preg_replace('/\b([^ =]++)="\1"/', '\1', $attributeString);

        return $attributeString;
    }

    private function addWebLinkPreloads(Request $request, array $links, array $styleIntegrity): void
    {
        foreach ($links as $url => $as) {
            $links[$url] = (new Link('preload', $url))->withAttribute('as', $as);
            if ('fetch' === $as) {
                $links[$url] = $links[$url]->withAttribute('crossorigin', 'anonymous');
            } elseif (isset($styleIntegrity[$url])) {
                $links[$url] = $links[$url]->withAttribute('crossorigin', 'anonymous')->withAttribute('integrity', $styleIntegrity[$url]);
            }
        }

        if (null === $linkProvider = $request->attributes->get('_links')) {
            $request->attributes->set('_links', new GenericLinkProvider($links));

            return;
        }

        if (!$linkProvider instanceof EvolvableLinkProviderInterface) {
            return;
        }

        foreach ($links as $link) {
            $linkProvider = $linkProvider->withLink($link);
        }

        $request->attributes->set('_links', $linkProvider);
    }
}
