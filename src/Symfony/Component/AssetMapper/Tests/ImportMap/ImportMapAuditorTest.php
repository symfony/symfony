<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AssetMapper\Tests\ImportMap;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\AssetMapper\Exception\RuntimeException;
use Symfony\Component\AssetMapper\ImportMap\ImportMapAuditor;
use Symfony\Component\AssetMapper\ImportMap\ImportMapConfigReader;
use Symfony\Component\AssetMapper\ImportMap\ImportMapEntries;
use Symfony\Component\AssetMapper\ImportMap\ImportMapEntry;
use Symfony\Component\AssetMapper\ImportMap\ImportMapPackageAudit;
use Symfony\Component\AssetMapper\ImportMap\ImportMapPackageAuditVulnerability;
use Symfony\Component\AssetMapper\ImportMap\ImportMapType;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class ImportMapAuditorTest extends TestCase
{
    private ImportMapConfigReader $importMapConfigReader;
    private HttpClientInterface $httpClient;
    private ImportMapAuditor $importMapAuditor;

    protected function setUp(): void
    {
        $this->importMapConfigReader = $this->createStub(ImportMapConfigReader::class);
        $this->httpClient = new MockHttpClient();
        $this->importMapAuditor = new ImportMapAuditor($this->importMapConfigReader, $this->httpClient);
    }

    public function testAudit()
    {
        $this->httpClient->setResponseFactory(new JsonMockResponse([
            [
                'ghsa_id' => 'GHSA-abcd-1234-efgh',
                'cve_id' => 'CVE-2050-00000',
                'url' => 'https =>//api.github.com/repos/repo/a-package/security-advisories/GHSA-abcd-1234-efgh',
                'summary' => 'A short summary of the advisory.',
                'severity' => 'critical',
                'vulnerabilities' => [
                    [
                        'package' => ['ecosystem' => 'pip', 'name' => 'json5'],
                        'vulnerable_version_range' => '>= 1.0.0, < 1.0.1',
                        'first_patched_version' => '1.0.1',
                    ],
                    [
                        'package' => ['ecosystem' => 'npm', 'name' => 'json5'],
                        'vulnerable_version_range' => '>= 1.0.0, < 1.0.1',
                        'first_patched_version' => '1.0.1',
                    ],
                    [
                        'package' => ['ecosystem' => 'npm', 'name' => 'another-package'],
                        'vulnerable_version_range' => '>= 1.0.0, < 1.0.1',
                        'first_patched_version' => '1.0.2',
                    ],
                ],
            ],
        ]));
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            self::createRemoteEntry('@hotwired/stimulus', '3.2.1'),
            self::createRemoteEntry('json5/some/file', '1.0.0'),
            self::createRemoteEntry('lodash', '4.17.21'),
        ]));

        $audit = $this->importMapAuditor->audit();

        $this->assertEquals([
            new ImportMapPackageAudit('@hotwired/stimulus', '3.2.1'),
            new ImportMapPackageAudit('json5', '1.0.0', [new ImportMapPackageAuditVulnerability(
                'GHSA-abcd-1234-efgh',
                'CVE-2050-00000',
                'https =>//api.github.com/repos/repo/a-package/security-advisories/GHSA-abcd-1234-efgh',
                'A short summary of the advisory.',
                'critical',
                '>= 1.0.0, < 1.0.1',
                '1.0.1',
            )]),
            new ImportMapPackageAudit('lodash', '4.17.21'),
        ], $audit);
    }

    public function testAuditReadsAllThePages()
    {
        $nextUrl = 'https://api.github.com/advisories?affects=json5%401.0.0&per_page=100&after=cursor';
        $urls = [];
        $this->httpClient->setResponseFactory(static function (string $method, string $url) use (&$urls, $nextUrl): MockResponse {
            $urls[] = $url;

            return $url === $nextUrl
                ? new JsonMockResponse([self::createAdvisory('GHSA-2', 'json5')], ['response_headers' => ['Link' => '<https://api.github.com/advisories?affects=json5%401.0.0&per_page=100&before=cursor>; rel="prev"']])
                : new JsonMockResponse([self::createAdvisory('GHSA-1', 'json5')], ['response_headers' => ['Link' => '<https://api.github.com/advisories?per_page=100&before=cursor>; rel="prev", <'.$nextUrl.'>; rel="next"']]);
        });
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            self::createRemoteEntry('json5', '1.0.0'),
        ]));

        $audit = $this->importMapAuditor->audit();

        $this->assertSame(['GHSA-1', 'GHSA-2'], array_column($audit[0]->vulnerabilities, 'ghsaId'));
        $this->assertCount(2, $urls);
        $this->assertStringContainsString('per_page=100', $urls[0]);
    }

    public function testAuditReportsAPackageWithSeveralEntriesOnce()
    {
        $this->httpClient->setResponseFactory(function (string $method, string $url): MockResponse {
            $this->assertSame(1, substr_count(rawurldecode($url), 'bootstrap@3.0.0'));

            return new JsonMockResponse([self::createAdvisory('GHSA-1', 'bootstrap')]);
        });
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            self::createRemoteEntry('bootstrap', '3.0.0'),
            self::createRemoteEntry('bootstrap/dist/css/bootstrap.min.css', '3.0.0'),
        ]));

        $audit = $this->importMapAuditor->audit();

        $this->assertCount(1, $audit);
        $this->assertCount(1, $audit[0]->vulnerabilities);
    }

    public function testAuditSplitsLongListsOfPackages()
    {
        $entries = [];
        for ($i = 0; $i < 250; ++$i) {
            $entries[] = self::createRemoteEntry('@fortawesome/free-solid-svg-icons-'.$i, '1.0.0');
        }

        $affects = '';
        $this->httpClient->setResponseFactory(function (string $method, string $url) use (&$affects): MockResponse {
            $this->assertLessThan(8000, \strlen($url));
            $affects .= rawurldecode($url);

            // an advisory can be about packages that are not in the same request
            return new JsonMockResponse([self::createAdvisory('GHSA-1', '@fortawesome/free-solid-svg-icons-249')]);
        });
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries($entries));

        $audit = $this->importMapAuditor->audit();

        $this->assertCount(250, $audit);
        $this->assertCount(1, $audit[249]->vulnerabilities);
        $this->assertSame(3, $this->httpClient->getRequestsCount());
        $this->assertSame(250, substr_count($affects, '@fortawesome/'));
    }

    #[DataProvider('provideAuditWithVersionRange')]
    public function testAuditWithVersionRange(bool $expectMatch, string $version, ?string $versionRange)
    {
        $this->httpClient->setResponseFactory(new JsonMockResponse([
            [
                'ghsa_id' => 'GHSA-abcd-1234-efgh',
                'cve_id' => 'CVE-2050-00000',
                'url' => 'https =>//api.github.com/repos/repo/a-package/security-advisories/GHSA-abcd-1234-efgh',
                'summary' => 'A short summary of the advisory.',
                'severity' => 'critical',
                'vulnerabilities' => [
                    [
                        'package' => ['ecosystem' => 'npm', 'name' => 'json5'],
                        'vulnerable_version_range' => $versionRange,
                        'first_patched_version' => '1.0.1',
                    ],
                ],
            ],
        ]));
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            self::createRemoteEntry('json5', $version),
        ]));

        $audit = $this->importMapAuditor->audit();

        $this->assertSame($expectMatch, 0 < \count($audit[0]->vulnerabilities));
    }

    public static function provideAuditWithVersionRange(): iterable
    {
        yield [true, '1.0.0', null];
        yield [true, '1.0.0', '>= *'];
        yield [true, '1.0.0', '< 1.0.1'];
        yield [true, '1.0.0', '<= 1.0.0'];
        yield [false, '1.0.0', '< 1.0.0'];
        yield [true, '1.0.0', '= 1.0.0'];
        yield [false, '1.0.0', '> 1.0.0, < 1.2.0'];
        yield [true, '1.1.0', '> 1.0.0, < 1.2.0'];
        yield [false, '1.2.0', '> 1.0.0, < 1.2.0'];
        yield [true, '11.0.0-preview.7.26381.103', '< 11.0.0'];
        yield [true, '11.0.0-preview.7.26381.103', '< 11.0.0-rc.1'];
        yield [true, '1.2.3-pre.1', '>= 1.0.0, < 1.2.3'];
        yield [true, '1.2.3-1', '< 1.2.3'];
        yield [true, '1.0.0-alpha.1', '< 1.0.0-alpha.beta'];
        yield [true, '4.0.0-canary.9', '>= 4.0.0-canary.0, < 4.0.0-canary.34'];
        yield [false, '4.0.0-canary.34', '>= 4.0.0-canary.0, < 4.0.0-canary.34'];
    }

    public function testAuditErrorWithPercentSignInResponse()
    {
        $this->httpClient->setResponseFactory(new MockResponse('<body style="width:100%;">Bad Gateway</body>', ['http_code' => 502]));
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            self::createRemoteEntry('json5', '1.0.0'),
        ]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Error 502 auditing packages. Response: <body style="width:100%;">Bad Gateway</body>');

        $this->importMapAuditor->audit();
    }

    public function testAuditError()
    {
        $this->httpClient->setResponseFactory(new MockResponse('Server error', ['http_code' => 500]));
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            self::createRemoteEntry('json5', '1.0.0'),
        ]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Error 500 auditing packages. Response: Server error');

        $this->importMapAuditor->audit();
    }

    public function testAuditSendsTheGitHubTokenAsBearer()
    {
        $response = new JsonMockResponse([]);
        $httpClient = new MockHttpClient($response);
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            self::createRemoteEntry('json5', '1.0.0'),
        ]));

        new ImportMapAuditor($this->importMapConfigReader, $httpClient, 'ghp_secret')->audit();

        $this->assertSame('https://api.github.com/advisories?affects=json5@1.0.0&per_page=100', $response->getRequestUrl());
        $this->assertContains('Authorization: Bearer ghp_secret', $response->getRequestOptions()['headers']);
    }

    public function testAuditIsAnonymousWithoutGitHubToken()
    {
        $response = new JsonMockResponse([]);
        $httpClient = new MockHttpClient($response);
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            self::createRemoteEntry('json5', '1.0.0'),
        ]));

        new ImportMapAuditor($this->importMapConfigReader, $httpClient)->audit();

        $this->assertSame([], preg_grep('/^Authorization:/i', $response->getRequestOptions()['headers']));
    }

    public function testAuditErrorHintsAtTheGitHubTokenWhenTheAnonymousRateLimitIsExceeded()
    {
        $httpClient = new MockHttpClient(new MockResponse('{"message":"API rate limit exceeded"}', [
            'http_code' => 403,
            'response_headers' => ['x-ratelimit-remaining' => '0'],
        ]));
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            self::createRemoteEntry('json5', '1.0.0'),
        ]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Error 403 auditing packages. Response: {"message":"API rate limit exceeded"} Anonymous requests to the GitHub API are rate limited, configure the "asset_mapper.github_token" option or pass a token to "ImportMapAuditor" to raise the limit.');

        new ImportMapAuditor($this->importMapConfigReader, $httpClient)->audit();
    }

    public function testAuditErrorDoesNotHintAtTheGitHubTokenWhenTheRateLimitIsNotExceeded()
    {
        $httpClient = new MockHttpClient(new MockResponse('{"message":"Forbidden"}', [
            'http_code' => 403,
            'response_headers' => ['x-ratelimit-remaining' => '59'],
        ]));
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            self::createRemoteEntry('json5', '1.0.0'),
        ]));

        try {
            new ImportMapAuditor($this->importMapConfigReader, $httpClient)->audit();
            $this->fail('An exception should have been thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('Error 403 auditing packages. Response: {"message":"Forbidden"}', $e->getMessage());
        }
    }

    public function testAuditErrorDoesNotHintAtTheGitHubTokenWhenOneIsSet()
    {
        $httpClient = new MockHttpClient(new MockResponse('{"message":"API rate limit exceeded"}', [
            'http_code' => 403,
            'response_headers' => ['x-ratelimit-remaining' => '0'],
        ]));
        $this->importMapConfigReader->method('getEntries')->willReturn(new ImportMapEntries([
            self::createRemoteEntry('json5', '1.0.0'),
        ]));

        try {
            new ImportMapAuditor($this->importMapConfigReader, $httpClient, 'ghp_secret')->audit();
            $this->fail('An exception should have been thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('Error 403 auditing packages. Response: {"message":"API rate limit exceeded"}', $e->getMessage());
        }
    }

    private static function createAdvisory(string $ghsaId, string $package): array
    {
        return [
            'ghsa_id' => $ghsaId,
            'cve_id' => null,
            'url' => 'https://api.github.com/advisories/'.$ghsaId,
            'summary' => 'A short summary of the advisory.',
            'severity' => 'critical',
            'vulnerabilities' => [
                [
                    'package' => ['ecosystem' => 'npm', 'name' => $package],
                    'vulnerable_version_range' => '< 4.0.0',
                    'first_patched_version' => '4.0.0',
                ],
            ],
        ];
    }

    private static function createRemoteEntry(string $packageSpecifier, string $version): ImportMapEntry
    {
        return ImportMapEntry::createRemote(
            'could_by_anything'.md5($packageSpecifier.$version),
            ImportMapType::JS,
            '/any/path',
            $version,
            $packageSpecifier,
            false
        );
    }
}
