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

use Psr\Log\LoggerInterface;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\AssetMapper\CompiledAssetMapperConfigReader;
use Symfony\Component\AssetMapper\Exception\LogicException;
use Symfony\Component\AssetMapper\MappedAsset;
use Symfony\Component\Console\Helper\CommandInvocation;

/**
 * Provides data needed to write the importmap & preloads.
 */
class ImportMapGenerator
{
    public const IMPORT_MAP_CACHE_FILENAME = 'importmap.json';
    public const ENTRYPOINT_CACHE_FILENAME_PATTERN = 'entrypoint.%s.json';
    public const ENTRYPOINT_REACHABLE_CACHE_FILENAME_PATTERN = 'entrypoint.reachable.%s.json';

    public const ENTRIES_ALL = 'all';
    public const ENTRIES_REACHABLE = 'reachable';

    private const INTEGRITY_HASH_ALGORITHMS = ['sha256', 'sha384', 'sha512'];

    private array $importMapData = [];

    /**
     * @param self::ENTRIES_* $entries
     */
    public function __construct(
        private readonly AssetMapperInterface $assetMapper,
        private readonly CompiledAssetMapperConfigReader $compiledConfigReader,
        private readonly ImportMapConfigReader $importMapConfigReader,
        private readonly array $integrityHashAlgorithms = [],
        private readonly string $entries = self::ENTRIES_ALL,
        private readonly ?LoggerInterface $logger = null,
    ) {
        if ($unsupportedAlgorithms = array_diff($this->integrityHashAlgorithms, self::INTEGRITY_HASH_ALGORITHMS)) {
            throw new LogicException(\sprintf('Unsupported integrity hash algorithm "%s". Supported ones are "%s".', implode('", "', $unsupportedAlgorithms), implode('", "', self::INTEGRITY_HASH_ALGORITHMS)));
        }

        if (!\in_array($this->entries, [self::ENTRIES_ALL, self::ENTRIES_REACHABLE], true)) {
            throw new LogicException(\sprintf('Unsupported import map entries "%s". Supported ones are "%s" and "%s".', $this->entries, self::ENTRIES_ALL, self::ENTRIES_REACHABLE));
        }
    }

    /**
     * @internal
     */
    public function isLimitedToReachableEntries(): bool
    {
        return self::ENTRIES_REACHABLE === $this->entries;
    }

    /**
     * @internal
     */
    public function getEntrypointNames(): array
    {
        $rootEntries = $this->importMapConfigReader->getEntries();
        $entrypointNames = [];
        foreach ($rootEntries as $entry) {
            if ($entry->isEntrypoint) {
                $entrypointNames[] = $entry->importName;
            }
        }

        return $entrypointNames;
    }

    /**
     * @param string[] $entrypointNames
     *
     * @return array<string, array{path: string, type: string, preload?: bool, integrity?: string}>
     *
     * @internal
     */
    public function getImportMapData(array $entrypointNames, ?string $polyfillImportName = null): array
    {
        if ($this->logger && !$this->compiledConfigReader->configExists(self::IMPORT_MAP_CACHE_FILENAME)) {
            $this->logger->warning('The import map is computed on each request because "{file}" was not found. Run "asset-map:compile" when deploying, and deploy the files it generates with the application.', ['file' => self::IMPORT_MAP_CACHE_FILENAME]);
        }

        $rawImportMapData = $this->getRawImportMapData();
        $eagerImports = [];
        $reachableImports = [];
        foreach ($entrypointNames as $i => $entrypointName) {
            $eagerImports[$i] = $this->findEagerEntrypointImports($entrypointName);
        }
        if (self::ENTRIES_REACHABLE === $this->entries) {
            foreach ($entrypointNames as $entrypointName) {
                $reachableImports[] = $this->findReachableEntrypointImports($entrypointName);
            }
        }

        // with compiled files, the inputs are the same arrays on each call, which makes this comparison cheap
        $inputs = [$entrypointNames, $polyfillImportName, $rawImportMapData, $eagerImports, $reachableImports];
        $key = implode("\n", $entrypointNames);

        if (($this->importMapData[$key][0] ?? null) === $inputs) {
            return $this->importMapData[$key][1];
        }

        $finalImportMapData = [];
        foreach ($entrypointNames as $i => $entrypointName) {
            // Entrypoint modules must be preloaded before their dependencies
            foreach ([$entrypointName, ...$eagerImports[$i]] as $import) {
                if (isset($finalImportMapData[$import])) {
                    continue;
                }

                // Missing dependency - rely on browser or compilers to warn
                if (!isset($rawImportMapData[$import])) {
                    continue;
                }

                $finalImportMapData[$import] = $rawImportMapData[$import];
                $finalImportMapData[$import]['preload'] = true;
                unset($rawImportMapData[$import]);
            }
        }

        if (self::ENTRIES_REACHABLE === $this->entries) {
            $reachable = null === $polyfillImportName ? [] : [$polyfillImportName => true];
            foreach ($reachableImports as $imports) {
                foreach ($imports as $import) {
                    $reachable[$import] = true;
                }
            }

            $rawImportMapData = array_intersect_key($rawImportMapData, $reachable);
        }

        $finalImportMapData = array_merge($finalImportMapData, $rawImportMapData);
        $this->importMapData[$key] = [$inputs, $finalImportMapData];

        return $finalImportMapData;
    }

    /**
     * @internal
     *
     * @return array<string, array{path: string, type: string, integrity?: string}>
     */
    public function getRawImportMapData(): array
    {
        if ($this->compiledConfigReader->configExists(self::IMPORT_MAP_CACHE_FILENAME)) {
            return $this->compiledConfigReader->loadConfig(self::IMPORT_MAP_CACHE_FILENAME);
        }

        $allEntries = [];
        $resolvedAssets = [];
        $urlSuffixes = [];
        foreach ($this->importMapConfigReader->getEntries() as $rootEntry) {
            $allEntries[$rootEntry->importName] = $rootEntry;
            $allEntries = $this->addImplicitEntries($rootEntry, $allEntries, $resolvedAssets, $urlSuffixes);
        }

        $rawImportMapData = [];
        foreach ($allEntries as $entry) {
            $asset = $resolvedAssets[$entry->importName] ?? $this->findAsset($entry->path);
            if (!$asset) {
                throw $this->createMissingImportMapAssetException($entry);
            }

            $path = $asset->publicPath.($urlSuffixes[$entry->importName] ?? '');
            $data = ['path' => $path, 'type' => $entry->type->value];
            if (null !== $integrity = $this->getIntegrity($asset)) {
                $data['integrity'] = $integrity;
            }
            $rawImportMapData[$entry->importName] = $data;
        }

        return $rawImportMapData;
    }

    /**
     * Given an importmap entry name, finds all the non-lazy module imports in its chain.
     *
     * @internal
     *
     * @return array<string> The array of import names
     */
    public function findEagerEntrypointImports(string $entryName): array
    {
        if ($this->compiledConfigReader->configExists(\sprintf(self::ENTRYPOINT_CACHE_FILENAME_PATTERN, $entryName))) {
            return $this->compiledConfigReader->loadConfig(\sprintf(self::ENTRYPOINT_CACHE_FILENAME_PATTERN, $entryName));
        }

        return $this->findImports($this->getEntrypointAsset($entryName), false);
    }

    /**
     * Given an importmap entry name, finds all the module imports in its chain, the lazy ones included.
     *
     * @internal
     *
     * @return array<string> The array of import names
     */
    public function findReachableEntrypointImports(string $entryName): array
    {
        if ($this->compiledConfigReader->configExists(\sprintf(self::ENTRYPOINT_REACHABLE_CACHE_FILENAME_PATTERN, $entryName))) {
            return $this->compiledConfigReader->loadConfig(\sprintf(self::ENTRYPOINT_REACHABLE_CACHE_FILENAME_PATTERN, $entryName));
        }

        return $this->findImports($this->getEntrypointAsset($entryName), true);
    }

    private function getEntrypointAsset(string $entryName): MappedAsset
    {
        $rootImportEntries = $this->importMapConfigReader->getEntries();
        if (!$rootImportEntries->has($entryName)) {
            throw new \InvalidArgumentException(\sprintf('The entrypoint "%s" does not exist in "importmap.php".', $entryName));
        }

        if (!$rootImportEntries->get($entryName)->isEntrypoint) {
            throw new \InvalidArgumentException(\sprintf('The entrypoint "%s" is not an entry point in "importmap.php". Set "entrypoint" => true to make it available as an entrypoint.', $entryName));
        }

        if ($rootImportEntries->get($entryName)->isRemotePackage()) {
            throw new \InvalidArgumentException(\sprintf('The entrypoint "%s" is a remote package and cannot be used as an entrypoint.', $entryName));
        }

        $asset = $this->findAsset($rootImportEntries->get($entryName)->path);
        if (!$asset) {
            throw new \InvalidArgumentException(\sprintf('The path "%s" of the entrypoint "%s" mentioned in "importmap.php" cannot be found in any asset map paths.', $rootImportEntries->get($entryName)->path, $entryName));
        }

        return $asset;
    }

    /**
     * Adds "implicit" entries to the importmap.
     *
     * This recursively searches the dependencies of the given entry
     * (i.e. it looks for modules imported from other modules)
     * and adds them to the importmap.
     *
     * @param array<string, ImportMapEntry> $currentImportEntries
     * @param array<string, MappedAsset>    $resolvedAssets       Filled with the asset of each expanded entry
     * @param array<string, string>         $urlSuffixes          Filled with the query string or fragment of the implicit entries that have one
     *
     * @return array<string, ImportMapEntry>
     */
    private function addImplicitEntries(ImportMapEntry $entry, array $currentImportEntries, array &$resolvedAssets, array &$urlSuffixes): array
    {
        // only process import dependencies for JS files
        if (ImportMapType::JS !== $entry->type) {
            return $currentImportEntries;
        }

        if (isset($resolvedAssets[$entry->importName])) {
            return $currentImportEntries;
        }

        if (!$asset = $this->findAsset($entry->path)) {
            // should only be possible at this point for root importmap.php entries
            throw $this->createMissingImportMapAssetException($entry);
        }
        $resolvedAssets[$entry->importName] = $asset;

        foreach ($asset->getJavaScriptImports() as $javaScriptImport) {
            $importName = $javaScriptImport->importName;

            if (isset($currentImportEntries[$importName])) {
                // entry already exists
                continue;
            }

            // check if this import requires an automatic importmap entry
            if ($javaScriptImport->addImplicitlyToImportMap) {
                if (!$importedAsset = $this->assetMapper->getAsset($javaScriptImport->assetLogicalPath)) {
                    // should not happen at this point, unless something added a bogus JavaScriptImport to this asset
                    throw new LogicException(\sprintf('Cannot find imported JavaScript asset "%s" in asset mapper.', $javaScriptImport->assetLogicalPath));
                }

                if (str_starts_with($importName, $importedAsset->publicPathWithoutDigest.'?') || str_starts_with($importName, $importedAsset->publicPathWithoutDigest.'#')) {
                    $urlSuffixes[$importName] = substr($importName, \strlen($importedAsset->publicPathWithoutDigest));
                }

                $nextEntry = ImportMapEntry::createLocal(
                    $importName,
                    ImportMapType::tryFrom($importedAsset->publicExtension) ?: ImportMapType::JS,
                    $importedAsset->logicalPath,
                    false,
                );

                $currentImportEntries[$importName] = $nextEntry;
            } else {
                $nextEntry = $this->importMapConfigReader->findRootImportMapEntry($importName);
            }

            // unless there was some missing importmap entry, recurse
            if ($nextEntry) {
                $currentImportEntries = $this->addImplicitEntries($nextEntry, $currentImportEntries, $resolvedAssets, $urlSuffixes);
            }
        }

        return $currentImportEntries;
    }

    /**
     * Finds the MappedAsset allowing for a "logical path", relative or absolute filesystem path.
     */
    private function findAsset(string $path): ?MappedAsset
    {
        if ($asset = $this->assetMapper->getAsset($path)) {
            return $asset;
        }

        return $this->assetMapper->getAssetFromSourcePath($this->importMapConfigReader->convertPathToFilesystemPath($path));
    }

    /**
     * Finds recursively all the modules imported by an asset, the lazy ones included or not.
     *
     * @return array<string> The array of deduplicated import names
     */
    private function findImports(MappedAsset $asset, bool $includeLazy): array
    {
        $dependencies = [];
        $queue = [$asset];

        for ($i = 0; isset($queue[$i]); ++$i) {
            $asset = $queue[$i];
            unset($queue[$i]);
            foreach ($asset->getJavaScriptImports() as $javaScriptImport) {
                if (!$includeLazy && $javaScriptImport->isLazy) {
                    continue;
                }
                if (isset($dependencies[$javaScriptImport->importName])) {
                    continue;
                }
                $dependencies[$javaScriptImport->importName] = true;

                // Follow its imports!
                if (!$javaScriptAsset = $this->assetMapper->getAsset($javaScriptImport->assetLogicalPath)) {
                    // should not happen at this point, unless something added a bogus JavaScriptImport to this asset
                    throw new LogicException(\sprintf('Cannot find JavaScript asset "%s" (imported in "%s") in asset mapper.', $javaScriptImport->assetLogicalPath, $asset->logicalPath));
                }
                $queue[] = $javaScriptAsset;
            }
        }

        return array_keys($dependencies);
    }

    private function createMissingImportMapAssetException(ImportMapEntry $entry): \InvalidArgumentException
    {
        if ($entry->isRemotePackage()) {
            if (!is_file($entry->path)) {
                $command = class_exists(CommandInvocation::class) ? CommandInvocation::format('importmap:install', 'bin/console') : 'importmap:install';

                throw new LogicException(\sprintf('The "%s" vendor asset is missing. Try running the "%s" command.', $entry->importName, $command));
            }

            throw new LogicException(\sprintf('The "%s" vendor file exists locally (%s), but cannot be found in any asset map paths. Be sure the assets vendor directory is an asset mapper path.', $entry->importName, $entry->path));
        }

        throw new LogicException(\sprintf('The asset "%s" cannot be found in any asset map paths.', $entry->path));
    }

    /**
     * Computes the subresource integrity of an asset that lands in the import map.
     */
    private function getIntegrity(MappedAsset $asset): ?string
    {
        $integrity = null;

        foreach ($this->integrityHashAlgorithms as $algorithm) {
            $hash = null !== $asset->content ? hash($algorithm, $asset->content, true) : hash_file($algorithm, $asset->sourcePath, true);
            $integrity .= \sprintf('%s%s-%s', $integrity ? ' ' : '', $algorithm, base64_encode($hash));
        }

        return $integrity;
    }
}
