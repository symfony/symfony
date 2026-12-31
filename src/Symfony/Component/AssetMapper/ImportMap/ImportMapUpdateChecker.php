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

use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class ImportMapUpdateChecker
{
    private const URL_PACKAGE_METADATA = 'https://registry.npmjs.org/%s';

    /**
     * The abbreviated metadata carries `dist-tags` but omits per-version publish
     * times, so it is only enough when the minimum release age is disabled.
     */
    private const NPM_ABBREVIATED_ACCEPT_HEADER = 'application/vnd.npm.install-v1+json';

    /**
     * The full packument (default `application/json`) is the only document that
     * exposes the `time` map required to honor the minimum release age.
     */
    private const NPM_FULL_PACKUMENT_ACCEPT_HEADER = 'application/json';

    private const STABLE_STABILITY = 'stable';
    private const PRERELEASE_SEPARATOR = '-';
    private const RELEASE_AGE_MODIFIER_FORMAT = '-%d seconds';

    private readonly HttpClientInterface $httpClient;

    /**
     * @param int $minimumReleaseAge Minimum age, in seconds, a package version must have to be
     *                               eligible for an update (0 disables the check)
     */
    public function __construct(
        private readonly ImportMapConfigReader $importMapConfigReader,
        ?HttpClientInterface $httpClient = null,
        private readonly ?ClockInterface $clock = null,
        private readonly int $minimumReleaseAge = 0,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->httpClient = new BatchHttpClient($httpClient ?? HttpClient::create());
    }

    public function getMinimumReleaseAge(): int
    {
        return $this->minimumReleaseAge;
    }

    /**
     * @param string[]              $packages
     * @param ImportMapUpdateTarget $target
     *
     * @return PackageUpdateInfo[]
     */
    public function getAvailableUpdates(array $packages = [] /* , ImportMapUpdateTarget $target = ImportMapUpdateTarget::LATEST */): array
    {
        $target = 1 < \func_num_args() ? func_get_arg(1) : ImportMapUpdateTarget::LATEST;

        return $this->findAvailableUpdates($packages, $target);
    }

    /**
     * @param string[] $packages
     *
     * @return PackageUpdateInfo[]
     */
    private function findAvailableUpdates(array $packages, ImportMapUpdateTarget $target): array
    {
        $entries = $this->importMapConfigReader->getEntries();
        $updateInfos = [];
        $responses = [];
        foreach ($entries as $entry) {
            if (!$entry->isRemotePackage()) {
                continue;
            }
            if ($packages
                && !\in_array($entry->getPackageName(), $packages, true)
                && !\in_array($entry->importName, $packages, true)
            ) {
                continue;
            }

            $responses[$entry->importName] = $this->httpClient->request('GET', \sprintf(self::URL_PACKAGE_METADATA, $entry->getPackageName()), [
                'headers' => ['Accept' => $this->minimumReleaseAge ? self::NPM_FULL_PACKUMENT_ACCEPT_HEADER : self::NPM_ABBREVIATED_ACCEPT_HEADER],
            ]);
        }

        foreach ($responses as $importName => $response) {
            $entry = $entries->get($importName);
            if (200 !== $response->getStatusCode()) {
                throw new \RuntimeException(\sprintf('Unable to get latest version for package "%s".', $entry->getPackageName()));
            }
            $updateInfo = new PackageUpdateInfo($entry->getPackageName(), $entry->version);
            try {
                $metadata = json_decode($response->getContent(), true);
                $declaredLatest = $metadata['dist-tags']['latest'] ?? null;
                $boundary = $this->minimumReleaseAge ? ($this->clock?->now() ?? \DateTimeImmutable::createFromTimestamp(time()))->modify(\sprintf(self::RELEASE_AGE_MODIFIER_FORMAT, $this->minimumReleaseAge)) : null;
                $latestVersion = $this->getLatestVersion($metadata, $entry->version, $target, $boundary);
                $latestForTarget = $boundary && ImportMapUpdateTarget::LATEST !== $target ? $this->getLatestVersion($metadata, $entry->version, $target) : $declaredLatest;

                // Keep the installed version when the target or minimum release age excludes every candidate.
                if (null === $latestVersion) {
                    if (null === $declaredLatest) {
                        continue;
                    }

                    if ($this->minimumReleaseAge) {
                        $this->logger?->warning('No stable version of package "{package}" is older than the configured minimum release age ({age} seconds).', [
                            'package' => $entry->getPackageName(),
                            'age' => $this->minimumReleaseAge,
                        ]);
                    }

                    $latestVersion = $entry->version;
                }

                $updateInfo->latestVersion = $latestVersion;
                $updateInfo->withheldVersion = $boundary && $latestForTarget !== $latestVersion ? $latestForTarget : null;
                $updateInfo->updateType = $this->getUpdateType($updateInfo->currentVersion, $updateInfo->latestVersion);

                if (ImportMapUpdateTarget::LATEST === $target && $updateInfo->hasUpdate()) {
                    $compatible = PackageUpdateInfo::UPDATE_TYPE_MAJOR === $updateInfo->updateType || !$this->isStableVersion($latestVersion)
                        ? $this->getLatestVersion($metadata, $entry->version, ImportMapUpdateTarget::COMPATIBLE, $boundary)
                        : $latestVersion;

                    if (null !== $compatible && 0 < ImportMapVersionChecker::compareVersions($compatible, $entry->version)) {
                        $updateInfo->compatibleVersion = $compatible;
                    }
                }
            } catch (\Exception $e) {
                throw new \RuntimeException(\sprintf('Unable to get latest version for package "%s".', $entry->getPackageName()), 0, $e);
            }
            $updateInfos[$importName] = $updateInfo;
        }

        return $updateInfos;
    }

    private function getLatestVersion(array $metadata, string $currentVersion, ImportMapUpdateTarget $target, ?\DateTimeImmutable $boundary = null): ?string
    {
        if (null === $boundary && ImportMapUpdateTarget::LATEST === $target) {
            return $metadata['dist-tags']['latest'];
        }

        // `dist-tags.latest` is the maintainer's declared stable release and the upper
        // bound of what may be proposed. Without it there is no safe boundary, so nothing
        // is eligible.
        $latest = $metadata['dist-tags']['latest'] ?? null;
        if (null === $latest) {
            return null;
        }

        // Composer cannot parse most npm pre-release identifiers (e.g. "canary" or "next"): match version cores only
        $currentCore = $this->getVersionCore($currentVersion);
        $constraint = match ($target) {
            ImportMapUpdateTarget::PATCH => '~'.$currentCore,
            ImportMapUpdateTarget::MINOR => \sprintf('>=%s <%d.0.0', $currentCore, 1 + (int) ltrim($currentCore, 'v')),
            ImportMapUpdateTarget::COMPATIBLE => '^'.$currentCore,
            ImportMapUpdateTarget::LATEST => null,
        };

        $publishedVersions = $metadata['versions'] ?? [];
        $versions = array_keys($publishedVersions);
        usort($versions, version_compare(...));

        foreach (array_reverse($versions) as $version) {
            if (version_compare($version, $latest, '>')) {
                continue; // never exceed the declared latest stable
            }
            if (!$this->isStableVersion($version)
                && (null !== $boundary || !str_contains($currentVersion, self::PRERELEASE_SEPARATOR) || $this->getVersionCore($currentVersion) !== $this->getVersionCore($version))
            ) {
                continue;
            }

            if (null !== $constraint && !Semver::satisfies($this->getVersionCore($version), $constraint)) {
                continue;
            }

            if (null === $boundary) {
                return $version;
            }

            if (isset($metadata['time'][$version]) && new \DateTimeImmutable($metadata['time'][$version]) <= $boundary) {
                return $version;
            }
        }

        return null;
    }

    private function isStableVersion(string $version): bool
    {
        // A SemVer prerelease is anything after a hyphen (rc/beta/canary/next/...), which
        // `parseStability()` does not always flag (e.g. `canary`); reject both signals.
        return !str_contains($version, self::PRERELEASE_SEPARATOR)
            && self::STABLE_STABILITY === VersionParser::parseStability($version);
    }

    private function getVersionPart(string $version, int $part): ?string
    {
        return explode('.', $this->getVersionCore($version))[$part] ?? $version;
    }

    private function getVersionCore(string $version): string
    {
        return explode('-', $version, 2)[0];
    }

    private function getUpdateType(string $currentVersion, string $latestVersion): string
    {
        if (0 < ImportMapVersionChecker::compareVersions($currentVersion, $latestVersion)) {
            return PackageUpdateInfo::UPDATE_TYPE_DOWNGRADE;
        }
        if (0 === ImportMapVersionChecker::compareVersions($currentVersion, $latestVersion)) {
            return PackageUpdateInfo::UPDATE_TYPE_UP_TO_DATE;
        }
        if ($this->getVersionPart($currentVersion, 0) < $this->getVersionPart($latestVersion, 0)) {
            return PackageUpdateInfo::UPDATE_TYPE_MAJOR;
        }
        // like npm and Composer, ^0.186.0 excludes 0.187.0 and ^0.0.3 excludes 0.0.4
        if ($this->getVersionPart($currentVersion, 1) < $this->getVersionPart($latestVersion, 1)) {
            return str_starts_with($currentVersion, '0.') ? PackageUpdateInfo::UPDATE_TYPE_MAJOR : PackageUpdateInfo::UPDATE_TYPE_MINOR;
        }
        if ($this->getVersionPart($currentVersion, 2) < $this->getVersionPart($latestVersion, 2)) {
            return str_starts_with($currentVersion, '0.0.') ? PackageUpdateInfo::UPDATE_TYPE_MAJOR : PackageUpdateInfo::UPDATE_TYPE_PATCH;
        }
        if ($this->getVersionCore($currentVersion) === $this->getVersionCore($latestVersion)) {
            // only the pre-release differs: npm and Composer both accept 2.0.0-beta.4 and 2.0.0 for ^2.0.0-beta.3
            return PackageUpdateInfo::UPDATE_TYPE_PATCH;
        }

        throw new \LogicException(\sprintf('Unable to determine update type for "%s" and "%s".', $currentVersion, $latestVersion));
    }
}
