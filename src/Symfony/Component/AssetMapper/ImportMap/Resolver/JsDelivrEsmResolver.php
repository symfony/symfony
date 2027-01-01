<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AssetMapper\ImportMap\Resolver;

use Symfony\Component\AssetMapper\Compiler\CssAssetUrlCompiler;
use Symfony\Component\AssetMapper\Compiler\Parser\JavaScriptImportScanner;
use Symfony\Component\AssetMapper\Exception\RuntimeException;
use Symfony\Component\AssetMapper\ImportMap\BatchHttpClient;
use Symfony\Component\AssetMapper\ImportMap\ImportMapEntry;
use Symfony\Component\AssetMapper\ImportMap\ImportMapType;
use Symfony\Component\AssetMapper\ImportMap\PackageRequireOptions;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class JsDelivrEsmResolver implements PackageResolverInterface, PackageUrlResolverInterface
{
    public const URL_PATTERN_VERSION = 'https://data.jsdelivr.com/v1/packages/npm/%s/resolved';
    public const URL_PATTERN_DIST_CSS = 'https://cdn.jsdelivr.net/npm/%s@%s%s';
    public const URL_PATTERN_DIST = self::URL_PATTERN_DIST_CSS.'/+esm';
    public const URL_PATTERN_ENTRYPOINT = 'https://data.jsdelivr.com/v1/packages/npm/%s@%s/entrypoints';

    public const IMPORT_REGEX = '#(?:import\s*(?:[\w$]+,)?(?:(?:\{[^}]*\}|[\w$]+|\*\s*as\s+[\w$]+)\s*\bfrom\s*)?|export\s*(?:\{[^}]*\}|\*)\s*from\s*|import\()("/npm/((?:@[^/]+/)?[^@]+?)(?:@([^/]+))?((?:/[^/]+)*?)/\+esm")(?:\)*)#';

    private const ES_MODULE_SHIMS = 'es-module-shims';

    private readonly HttpClientInterface $httpClient;

    public function __construct(
        ?HttpClientInterface $httpClient = null,
        private readonly bool $downloadLicenses = false,
    ) {
        $this->httpClient = new BatchHttpClient($httpClient ?? HttpClient::create());
    }

    public function resolvePackages(array $packagesToRequire): array
    {
        $resolvedPackages = [];
        /** @var \WeakMap<PackageRequireOptions, true> $lazyPackages */
        $lazyPackages = new \WeakMap();

        resolve_packages:

        // request the version of each package
        $requiredPackages = [];
        foreach ($packagesToRequire as $options) {
            $packageSpecifier = trim($options->packageModuleSpecifier, '/');

            // avoid resolving the same package twice
            if (isset($resolvedPackages[$packageSpecifier])) {
                continue;
            }

            [$packageName, $filePath] = ImportMapEntry::splitPackageNameAndFilePath($packageSpecifier);

            if (!$options->useEsm && !$filePath) {
                // relative imports inside the raw file are resolved against its directory, which is unknown
                // as long as jsDelivr is the one picking the file from the package "main" entry
                throw new RuntimeException(\sprintf('The package "%s" must be required with the path to the file to download, e.g. "%s/dist/index.js", when the jsDelivr ESM build is not used.', $packageName, $packageName));
            }

            $versionUrl = \sprintf(self::URL_PATTERN_VERSION, $packageName);
            if (null !== $options->versionConstraint) {
                $versionUrl .= '?specifier='.urlencode($options->versionConstraint);
            }
            $response = $this->httpClient->request('GET', $versionUrl);
            $requiredPackages[] = [$options, $response, $packageName, $filePath, /* resolved version */ null];
        }

        // use the version of each package to request the contents
        $findVersionErrors = [];
        $entrypointResponses = [];
        foreach ($requiredPackages as $i => [$options, $response, $packageName, $filePath]) {
            if (200 !== $response->getStatusCode()) {
                if (404 === $response->getStatusCode() && isset($lazyPackages[$options])) {
                    unset($requiredPackages[$i]);
                } else {
                    $findVersionErrors[] = [$packageName, $response];
                }
                continue;
            }

            $version = $response->toArray()['version'];
            if (null === $version) {
                throw new RuntimeException(\sprintf('Unable to find the latest version for package "%s" - try specifying the version manually.', $packageName));
            }

            $pattern = $this->resolveUrlPattern($packageName, $filePath, null, $options->useEsm);
            $requiredPackages[$i][1] = $this->httpClient->request('GET', \sprintf($pattern, $packageName, $version, $filePath));
            $requiredPackages[$i][4] = $version;

            if (!$filePath) {
                $entrypointResponses[$packageName] = [$this->httpClient->request('GET', \sprintf(self::URL_PATTERN_ENTRYPOINT, $packageName, $version)), $version];
            }
        }

        try {
            ($findVersionErrors[0][1] ?? null)?->getHeaders();
        } catch (HttpExceptionInterface $e) {
            $response = $e->getResponse();
            $packages = implode('", "', array_column($findVersionErrors, 0));

            throw new RuntimeException(\sprintf('Error %d finding version from jsDelivr for the following packages: "%s". Check your package names. Response: ', $response->getStatusCode(), $packages).$response->getContent(false), 0, $e);
        }

        // process the contents of each package & add the resolved package
        $packagesToRequire = [];
        $getContentErrors = [];
        foreach ($requiredPackages as [$options, $response, $packageName, $filePath, $version]) {
            if (200 !== $response->getStatusCode()) {
                // the package works without the modules that it imports lazily and that jsDelivr cannot find (404), build (500), or that are too big for it (403)
                if (!isset($lazyPackages[$options]) || !\in_array($response->getStatusCode(), [403, 404, 500], true)) {
                    $getContentErrors[] = [$options->packageModuleSpecifier, $response];
                }
                continue;
            }

            $contentType = $response->getHeaders()['content-type'][0] ?? '';
            $type = str_starts_with($contentType, 'text/css') ? ImportMapType::CSS : ImportMapType::JS;
            $resolvedPackages[$options->packageModuleSpecifier] = new ResolvedImportMapPackage($options, $version, $type);

            foreach ($this->fetchPackageRequirementsFromImports($response->getContent()) as [$dependency, $isLazy]) {
                $isLazy = $isLazy || isset($lazyPackages[$options]);
                $id = $dependency->packageModuleSpecifier.'@'.$dependency->versionConstraint;

                // many modules can import the same one
                if ($isLazy && isset($packagesToRequire[$id])) {
                    continue;
                }

                $packagesToRequire[$id] = $dependency;

                if ($isLazy) {
                    $lazyPackages[$dependency] = true;
                }
            }
        }

        try {
            ($getContentErrors[0][1] ?? null)?->getHeaders();
        } catch (HttpExceptionInterface $e) {
            $response = $e->getResponse();
            $packages = implode('", "', array_column($getContentErrors, 0));

            throw new RuntimeException(\sprintf('Error %d requiring packages from jsDelivr for "%s". Check your package names. Response: ', $response->getStatusCode(), $packages).$response->getContent(false), 0, $e);
        }

        // process any pending CSS entrypoints
        $entrypointErrors = [];
        foreach ($entrypointResponses as $package => [$cssEntrypointResponse, $version]) {
            if (200 !== $cssEntrypointResponse->getStatusCode()) {
                $entrypointErrors[] = [$package, $cssEntrypointResponse];
                continue;
            }

            $entrypoints = $cssEntrypointResponse->toArray()['entrypoints'] ?? [];
            $cssFile = $entrypoints['css']['file'] ?? null;
            $guessed = $entrypoints['css']['guessed'] ?? true;

            if (!$cssFile || $guessed) {
                continue;
            }

            $packagesToRequire[] = new PackageRequireOptions($package.$cssFile, $version);
        }

        try {
            ($entrypointErrors[0][1] ?? null)?->getHeaders();
        } catch (HttpExceptionInterface $e) {
            $response = $e->getResponse();
            $packages = implode('", "', array_column($entrypointErrors, 0));

            throw new RuntimeException(\sprintf('Error %d checking for a CSS entrypoint for "%s". Response: ', $response->getStatusCode(), $packages).$response->getContent(false), 0, $e);
        }

        if ($packagesToRequire) {
            goto resolve_packages;
        }

        return array_values($resolvedPackages);
    }

    /**
     * @param ImportMapEntry[] $importMapEntries
     *
     * @return array<string, array{content: string, dependencies: string[], extraFiles: array<string, string>}>
     */
    public function downloadPackages(array $importMapEntries, ?callable $progressCallback = null): array
    {
        /** @var array<string, ResponseInterface> $responses */
        $responses = [];
        foreach ($importMapEntries as $package => $entry) {
            $url = $this->getPackageUrl($entry);

            $responses[$package] = $this->httpClient->request('GET', $url);
        }

        $errors = [];
        $contents = [];
        $extraFileResponses = [];
        $requestedExtraFiles = [];
        $wasmUrls = [];
        foreach ($importMapEntries as $package => $entry) {
            // don't keep the content of all the responses in memory
            $response = $responses[$package];
            unset($responses[$package]);

            if (200 !== $response->getStatusCode()) {
                $errors[] = [$package, $response];
                continue;
            }

            if ($progressCallback) {
                $progressCallback($package, 'started', $response, \count($importMapEntries));
            }

            $dependencies = [];
            $extraFiles = [];
            foreach ($entry->extraFiles as $file) {
                $extraFiles[Path::canonicalize('/'.$file)] = false;
            }
            $content = $this->makeImportsBare($response->getContent(), $dependencies, $extraFiles, $entry->type, $entry->getPackagePathString(), $entry->useEsm);
            if (ImportMapType::JS === $entry->type && $entry->useEsm) {
                $wasmUrls[$package] = $this->findWasmUrls($content, $entry);
                $extraFiles += array_fill_keys($wasmUrls[$package], true);
            }
            $contents[$package] = [
                'content' => $content,
                'dependencies' => $dependencies,
                'extraFiles' => [],
            ];

            if ('' !== $packagePath = $entry->getPackagePathString()) {
                $requestedExtraFiles[$package][$packagePath] = true;
            }

            if ($extraFiles) {
                foreach ($extraFiles as $extraFile => $isLazy) {
                    if (isset($requestedExtraFiles[$package][$extraFile])) {
                        continue;
                    }

                    $requestedExtraFiles[$package][$extraFile] = true;
                    $extraFileResponses[$package][] = [$this->httpClient->request('GET', \sprintf(self::URL_PATTERN_DIST_CSS, $entry->getPackageName(), $entry->version, $extraFile)), $extraFile, $entry->getPackageName(), $entry->version, $isLazy];
                }
            }

            if ($progressCallback) {
                $progressCallback($package, 'finished', $response, \count($importMapEntries));
            }
        }

        try {
            ($errors[0][1] ?? null)?->getHeaders();
        } catch (HttpExceptionInterface $e) {
            $response = $e->getResponse();
            $packages = implode('", "', array_column($errors, 0));

            throw new RuntimeException(\sprintf('Error %d downloading packages from jsDelivr for "%s". Check your package names. Response: ', $response->getStatusCode(), $packages).$response->getContent(false), 0, $e);
        }

        $extraFileErrors = [];
        download_extra_files:
        $packageFileResponses = $extraFileResponses;
        $extraFileResponses = [];
        foreach ($packageFileResponses as $package => $responses) {
            foreach ($responses as [$response, $extraFile, $packageName, $version, $isLazy]) {
                if (200 !== $response->getStatusCode()) {
                    // the package works without the missing files that it imports lazily, and it may work without its WebAssembly modules
                    if (!$isLazy || (404 !== $response->getStatusCode() && !\in_array($extraFile, $wasmUrls[$package] ?? [], true))) {
                        $extraFileErrors[] = [$package, $response];
                    }
                    continue;
                }

                $dependencies = [];
                $extraFiles = [];

                $content = $response->getContent();
                // only rewrite what can carry imports: an extra file can also be a font, an image or a source map
                if (str_ends_with($extraFile, '.css')) {
                    $content = $this->makeImportsBare($content, $dependencies, $extraFiles, ImportMapType::CSS, $extraFile, false);
                } elseif (str_ends_with($extraFile, '.js') || str_ends_with($extraFile, '.mjs')) {
                    $content = $this->makeImportsBare($content, $dependencies, $extraFiles, ImportMapType::JS, $extraFile, false);
                }
                $contents[$package]['extraFiles'][$extraFile] = $content;

                if ($extraFiles) {
                    foreach ($extraFiles as $newExtraFile => $isNewLazy) {
                        if (isset($requestedExtraFiles[$package][$newExtraFile])) {
                            continue;
                        }

                        $requestedExtraFiles[$package][$newExtraFile] = true;
                        $extraFileResponses[$package][] = [$this->httpClient->request('GET', \sprintf(self::URL_PATTERN_DIST_CSS, $packageName, $version, $newExtraFile)), $newExtraFile, $packageName, $version, $isLazy || $isNewLazy];
                    }
                }
            }
        }

        if ($extraFileResponses) {
            goto download_extra_files;
        }

        try {
            ($extraFileErrors[0][1] ?? null)?->getHeaders();
        } catch (HttpExceptionInterface $e) {
            $response = $e->getResponse();
            $packages = implode('", "', array_column($extraFileErrors, 0));

            throw new RuntimeException(\sprintf('Error %d downloading extra imported files from jsDelivr for "%s". Response: ', $response->getStatusCode(), $packages).$response->getContent(false), 0, $e);
        }

        foreach ($wasmUrls as $package => $urls) {
            $directory = Path::canonicalize(\dirname('/'.$importMapEntries[$package]->getPackagePathString()));

            foreach ($urls as $url => $file) {
                // the package may work without the file, so keep the URL when the file can't be downloaded
                if (isset($contents[$package]['extraFiles'][$file])) {
                    $path = Path::makeRelative($file, $directory);
                    $contents[$package]['content'] = str_replace($url, \sprintf('new URL(import.meta.resolve("%s"))', str_starts_with($path, '../') ? $path : './'.$path), $contents[$package]['content']);
                }
            }
        }

        if (!$this->downloadLicenses) {
            return $contents;
        }

        $licenseResponses = [];
        foreach ($importMapEntries as $entry) {
            $package = $entry->getPackageName().'@'.$entry->version;
            $licenseResponses[$package] ??= $this->httpClient->request('GET', 'https://data.jsdelivr.com/v1/packages/npm/'.$package);
        }

        $licenseFileResponses = [];
        foreach ($licenseResponses as $package => $response) {
            try {
                $files = $response->toArray()['files'];
            } catch (HttpExceptionInterface $e) {
                throw new RuntimeException(\sprintf('Error %d checking for license files from jsDelivr for "%s". Response: ', $response->getStatusCode(), $package).$response->getContent(false), 0, $e);
            }

            foreach ($files as $file) {
                if ('file' !== $file['type'] || !preg_match('/\A(?:licen[cs]e|copying)(?:\.[\w.-]*[\w-])?\z/i', $file['name'])) {
                    continue;
                }

                $licenseFileResponses[$package]['/'.$file['name']] = $this->httpClient->request('GET', 'https://cdn.jsdelivr.net/npm/'.$package.'/'.$file['name']);
            }
        }

        $licenseFiles = [];
        foreach ($licenseFileResponses as $package => $responses) {
            foreach ($responses as $file => $response) {
                try {
                    $licenseFiles[$package][$file] = $response->getContent();
                } catch (HttpExceptionInterface $e) {
                    throw new RuntimeException(\sprintf('Error %d downloading license files from jsDelivr for "%s". Response: ', $response->getStatusCode(), $package).$response->getContent(false), 0, $e);
                }
            }
        }

        foreach ($importMapEntries as $package => $entry) {
            $contents[$package]['extraFiles'] += $licenseFiles[$entry->getPackageName().'@'.$entry->version] ?? [];
        }

        return $contents;
    }

    public function getPackageUrl(ImportMapEntry $entry): string
    {
        if (!$entry->isRemotePackage()) {
            throw new \InvalidArgumentException(\sprintf('The entry "%s" is not a remote package.', $entry->importName));
        }

        return \sprintf(
            $this->resolveUrlPattern($entry->getPackageName(), $entry->getPackagePathString(), $entry->type, $entry->useEsm),
            $entry->getPackageName(),
            $entry->version,
            $entry->getPackagePathString(),
        );
    }

    /**
     * Parses the very specific import syntax used by jsDelivr.
     *
     * Replaces those with normal import "package/name" statements and
     * records the package as a dependency, so it can be downloaded and
     * added to the importmap.
     *
     * @return list<array{PackageRequireOptions, bool}> The packages and whether they are imported lazily
     */
    private function fetchPackageRequirementsFromImports(string $content): array
    {
        // imports from jsdelivr follow a predictable format
        preg_match_all(self::IMPORT_REGEX, $content, $matches);
        $dependencies = [];
        foreach ($matches[2] as $index => $packageName) {
            $version = $matches[3][$index] ? rawurldecode($matches[3][$index]) : null;
            $packageName .= $matches[4][$index]; // add the path if any

            self::checkPackagePath($packageName);
            $dependencies[] = [new PackageRequireOptions($packageName, $version), str_starts_with($matches[0][$index], 'import(')];
        }

        return $dependencies;
    }

    /**
     * Parses the very specific import syntax used by jsDelivr.
     *
     * Replaces those with normal import "package/name" statements.
     */
    private function makeImportsBare(string $content, array &$dependencies, array &$extraFiles, ImportMapType $type, string $sourceFilePath, bool $useEsm = true): string
    {
        if (ImportMapType::JS === $type) {
            if ($useEsm) {
                $content = preg_replace_callback(self::IMPORT_REGEX, static function ($matches) use (&$dependencies) {
                    $packageName = $matches[2].$matches[4]; // add the path if any
                    self::checkPackagePath($packageName);
                    $dependencies[] = $packageName;

                    // replace the "/npm/package@version/+esm" with "package@version"
                    return str_replace($matches[1], \sprintf('"%s"', $packageName), $matches[0]);
                }, $content);
            } else {
                foreach (JavaScriptImportScanner::scan($content) as [, $path, $isLazy]) {
                    if (preg_match('{^\.\.?/}', $path)) {
                        $path = $this->resolveRelativePackagePath($sourceFilePath, $path);
                        $extraFiles[$path] = $isLazy && ($extraFiles[$path] ?? true);
                    }
                }
            }

            // source maps are not also downloaded - so remove the sourceMappingURL
            // remove the final one only (in case sourceMappingURL is used in the code)
            if (false !== $lastPos = strrpos($content, '//# sourceMappingURL=')) {
                $content = substr($content, 0, $lastPos).preg_replace('{//# sourceMappingURL=.*$}m', '', substr($content, $lastPos));
            }

            return $content;
        }

        // the compiler ignores the urls in comments too
        $contentWithoutComments = preg_replace('{/\*(?:[^*/]++|\*(?!/)|/(?!\*))*+\*/}', '', $content) ?? $content;
        preg_match_all(CssAssetUrlCompiler::ASSET_URL_PATTERN, $contentWithoutComments, $matches);
        foreach ($matches[2] as $path) {
            if (str_starts_with($path, 'data:')) {
                continue;
            }

            if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
                continue;
            }

            $extraFiles[Path::join(\dirname('/'.$sourceFilePath), $path)] = false;
        }

        return preg_replace('{/\*# sourceMappingURL=[^ ]*+ \*/}', '', $content);
    }

    /**
     * Finds the WebAssembly modules that the package loads.
     *
     * jsDelivr turns "new URL('file.wasm', import.meta.url)" into
     * "new URL('file.wasm',new URL("/npm/package@version/path/to/source.js",import.meta.url).href)".
     *
     * @return array<string, string> The paths of the files in the package, indexed by the code that creates their URL
     */
    private function findWasmUrls(string $content, ImportMapEntry $entry): array
    {
        $pattern = \sprintf('#new URL\((["\'`])((?![a-z][a-z\d+.-]*:|/)[^"\'`\\\\$?\#]+\.wasm)\1,new URL\("/npm/%s@[^/"]+(/[^"]+)",import\.meta\.url\)\.href\)#i', preg_quote($entry->getPackageName(), '#'));

        preg_match_all($pattern, $content, $matches, \PREG_SET_ORDER);

        $urls = [];
        foreach ($matches as [$url, , $path, $sourcePath]) {
            $urls[$url] = $this->resolveRelativePackagePath($sourcePath, $path);
        }

        return $urls;
    }

    private function resolveRelativePackagePath(string $sourceFilePath, string $path): string
    {
        $path = substr($path, 0, strcspn($path, '?#'));

        return Path::canonicalize(Path::join(\dirname('/'.$sourceFilePath), $path));
    }

    private static function checkPackagePath(string $packageName): void
    {
        if (preg_match('{(?:^|/)\.\.?(?:/|$)}', $packageName)) {
            throw new RuntimeException(\sprintf('Invalid import "%s": "." and ".." path segments are not allowed.', $packageName));
        }
    }

    /**
     * Determine the URL pattern to be used by the HTTP Client.
     */
    private function resolveUrlPattern(string $packageName, string $path, ?ImportMapType $type = null, bool $useEsm = true): string
    {
        // The URL for the es-module-shims polyfill package uses the CSS pattern to
        // prevent a syntax error in the browser console, so check the package name
        // as part of the condition.
        if (!$useEsm || self::ES_MODULE_SHIMS === $packageName || str_ends_with($path, '.css') || ImportMapType::CSS === $type) {
            return self::URL_PATTERN_DIST_CSS;
        }

        return self::URL_PATTERN_DIST;
    }
}
