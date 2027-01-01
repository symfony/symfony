<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AssetMapper\Compiler;

use Psr\Log\LoggerInterface;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\AssetMapper\Exception\RuntimeException;
use Symfony\Component\AssetMapper\MappedAsset;
use Symfony\Component\Filesystem\Path;

/**
 * Resolves url() paths in CSS files.
 *
 * Originally sourced from https://github.com/rails/propshaft/blob/main/lib/propshaft/compiler/css_asset_urls.rb
 */
final class CssAssetUrlCompiler implements AssetCompilerInterface
{
    // https://regex101.com/r/BOJ3vG/2
    // "(?<!url)\(" stops an unclosed url() at the next one; without this, matching takes quadratic time
    // A single-quoted url that contains double quotes doesn't match, because compile() always writes double quotes
    public const ASSET_URL_PATTERN = <<<'REGEX'
        {
            (?|
            (url\()\s*+(?!["']?(?:/|\#|%23|data:|https?:|//))(?|
                "([^"\s?#]++(?:[ ]++[^"\s?#]++)*+)([?#][^"]*+)?"
                |
                '([^"'\s?#]++(?:[ ]++[^"'\s?#]++)*+)([?#][^"']*+)?'
                |
                ((?:[^"'()\s?#]++|(?<!url)\()++)([?#](?:[^"'()]++|(?<!url)\()*+)?
            )\s*+(\))
            |
            (@import\s*+)(?!["']?(?:/|\#|%23|data:|https?:|//))(?|
                "([^"\s?#]++(?:[ ]++[^"\s?#]++)*+)([?#][^"]*+)?"
                |
                '([^"'\s?#]++(?:[ ]++[^"'\s?#]++)*+)([?#][^"']*+)?'
            )
            )
        }ix
        REGEX;

    public function __construct(
        private readonly string $missingImportMode = self::MISSING_IMPORT_WARN,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function compile(string $content, MappedAsset $asset, AssetMapperInterface $assetMapper): string
    {
        preg_match_all('/\/\*|\*\//', $content, $commentMatches, \PREG_OFFSET_CAPTURE);

        $start = null;
        $commentBlocks = [];
        foreach ($commentMatches[0] as $match) {
            if ('/*' === $match[0]) {
                $start = $match[1];
            } elseif (null !== $start) {
                $commentBlocks[] = [$start, $match[1]];
                $start = null;
            }
        }

        $commentIndex = 0;

        return preg_replace_callback(self::ASSET_URL_PATTERN, function ($matches) use ($asset, $assetMapper, $commentBlocks, &$commentIndex) {
            $matchPos = $matches[0][1];

            // Ignore matches inside comments
            while ($matchPos > ($commentBlocks[$commentIndex][1] ?? \PHP_INT_MAX)) {
                ++$commentIndex;
            }
            if ($matchPos > ($commentBlocks[$commentIndex][0] ?? \PHP_INT_MAX)) {
                return $matches[0][0];
            }

            try {
                $resolvedSourcePath = Path::join(\dirname($asset->sourcePath), $matches[2][0]);
            } catch (RuntimeException $e) {
                $this->handleMissingImport(\sprintf('Error processing import in "%s": ', $asset->sourcePath).$e->getMessage(), $e);

                return $matches[0][0];
            }
            $dependentAsset = $assetMapper->getAssetFromSourcePath($resolvedSourcePath);

            // the characters of a file name can be percent-encoded, e.g. "foo%20bar.png"
            $decodedPath = rawurldecode($matches[2][0]);
            if ($isEncoded = null === $dependentAsset && $decodedPath !== $matches[2][0]) {
                $resolvedSourcePath = Path::join(\dirname($asset->sourcePath), $decodedPath);
                $dependentAsset = $assetMapper->getAssetFromSourcePath($resolvedSourcePath);
            }

            if (null === $dependentAsset) {
                $message = \sprintf('Unable to find asset "%s" referenced in "%s". The file "%s" ', $matches[2][0], $asset->sourcePath, $resolvedSourcePath);
                if (is_file($resolvedSourcePath)) {
                    $message .= 'exists, but it is not in a mapped asset path. Add it to the "paths" config.';
                } else {
                    $message .= 'does not exist.';
                }
                $this->handleMissingImport($message);

                // return original, unchanged path
                return $matches[0][0];
            }

            $asset->addDependency($dependentAsset);
            $relativePath = Path::makeRelative($dependentAsset->publicPath, \dirname($asset->publicPathWithoutDigest));

            if ($isEncoded) {
                $relativePath = implode('/', \array_map('rawurlencode', explode('/', $relativePath)));
            }

            // keep the query string and the fragment, e.g. "sprite.svg#icon" selects a part of the file
            return $matches[1][0].'"'.$relativePath.rtrim($matches[3][0] ?? '').'"'.($matches[4][0] ?? '');
        }, $content, -1, $count, \PREG_OFFSET_CAPTURE);
    }

    public function supports(MappedAsset $asset): bool
    {
        return 'css' === $asset->publicExtension;
    }

    private function handleMissingImport(string $message, ?\Throwable $e = null): void
    {
        match ($this->missingImportMode) {
            AssetCompilerInterface::MISSING_IMPORT_IGNORE => null,
            AssetCompilerInterface::MISSING_IMPORT_WARN => $this->logger?->warning($message),
            AssetCompilerInterface::MISSING_IMPORT_STRICT => throw new RuntimeException($message, 0, $e),
        };
    }
}
