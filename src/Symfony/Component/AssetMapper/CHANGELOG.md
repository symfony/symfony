CHANGELOG
=========

8.3
---

 * Show the version selected by `importmap:update --target=compatible` in the `Wanted` column of `importmap:outdated`
 * Add `--format=json` to `debug:asset-map`
 * Resolve static relative `import.meta.resolve()` references to versioned asset URLs
 * Add the `--target` option to `importmap:update` with `patch`, `minor`, `latest` and `compatible` targets
 * Deprecate omitting `--target` from `importmap:update`; its default will change from `latest` to `compatible` in Symfony 9.0
 * Add the `ImportMapUpdateTarget` enum and a `$target` argument to `ImportMapManager::update()` and `ImportMapUpdateChecker::getAvailableUpdates()`
 * Add an `extra_files` option to importmap entries to download other files of a remote package
 * Download the WebAssembly modules that remote packages load with `new URL('file.wasm', import.meta.url)`
 * Add the `asset_mapper.importmap_download_licenses` option and the `$downloadLicenses` argument of `JsDelivrEsmResolver` to download root license files alongside importmap packages
 * Add the `importmap:export-remote` command and `PackageUrlResolverInterface` to export remote packages as HTML
 * Add the `asset_mapper.github_token` option and the `$githubToken` argument of `ImportMapAuditor` to authenticate the requests of `importmap:audit` to the GitHub advisory API

8.2
---

 * Resolve env vars at compile time in bundle options used to build the container
 * Resolve the env vars of the `asset_mapper.server` option while the container is compiled
 * Add a `$cache` argument to `CompiledAssetMapperConfigReader` to keep the decoded compiled files in a cache pool
 * Add `asset_mapper.metadata_dir` option to choose where `asset-map:compile` writes its metadata
 * Add a `$logger` argument to `ImportMapGenerator` to warn when the import map is not compiled
 * Add `AssetMapperBundle`, which provides the `asset_mapper` configuration and the services previously provided by `FrameworkBundle` under `framework.asset_mapper`
 * Add the `asset_mapper.importmap_entries` option and the `$entries` argument of `ImportMapGenerator` to restrict the import map to the entries reachable from the rendered entrypoints
 * Sort importmap entries alphabetically
 * Add the `asset_mapper.importmap_integrity_algorithms` option to add integrity metadata to importmaps
 * Add a `--no-esm` option to `importmap:require` and an `esm` option to importmap entries
 * Add the `asset_mapper.minimum_release_age` option to delay JavaScript package updates until a version reaches a minimum age
 * Add `PackageUpdateInfo::$withheldVersion` to report a version that the minimum release age keeps out of reach
 * Make the `asset_mapper.missing_import_mode` option default to `strict` in debug mode and to `warn` otherwise

8.0
---

 * Remove `ImportMapConfigReader::splitPackageNameAndFilePath()`, use `ImportMapEntry::splitPackageNameAndFilePath()` instead
 * Make argument `$projectDir` of `ImportMapRequireCommand` mandatory

7.4
---

 * Add support for loading JSON using import statements

7.3
---

 * Add support for pre-compressing assets with Brotli, Zstandard, Zopfli, and gzip
 * Add option `--dry-run` to `importmap:require` command
 * `ImportMapRequireCommand` now takes `projectDir` as a required third constructor argument

7.2
---

 * Shorten the public digest of mapped assets to 7 characters

7.1
---

 * Deprecate `ImportMapConfigReader::splitPackageNameAndFilePath()`, use `ImportMapEntry::splitPackageNameAndFilePath()` instead

6.4
---

 * Mark the component as non experimental
 * Add CSS support to the importmap
 * Add "entrypoints" concept to the importmap
 * Always download packages locally instead of using a CDN
 * Allow relative path strings in the importmap
 * Automatically set `_links` attribute for preload CSS files for WebLink integration
 * Add `PreAssetsCompileEvent` event when running `asset-map:compile`
 * Add support for importmap paths to use the Asset component (for subdirectories)
 * Removed the `importmap:export` command
 * Add a `importmap:install` command to download all missing downloaded packages
 * Allow specifying packages to update for the `importmap:update` command
 * Add a `importmap:audit` command to check for security vulnerability advisories in dependencies
 * Add a `importmap:outdated` command to check for outdated packages
 * Change the polyfill used for the importmap renderer from a URL to an entry in the importmap

6.3
---

 * Add the component as experimental
