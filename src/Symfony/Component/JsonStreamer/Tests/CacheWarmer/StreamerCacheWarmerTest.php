<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonStreamer\Tests\CacheWarmer;

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\JsonStreamer\CacheWarmer\StreamerCacheWarmer;
use Symfony\Component\JsonStreamer\Mapping\PropertyMetadataLoader;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\ClassicDummy;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithNameAttributes;
use Symfony\Component\JsonStreamer\Tests\Fixtures\Model\DummyWithUnresolvableType;
use Symfony\Component\JsonStreamer\Tests\ServiceContainer;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolver;

class StreamerCacheWarmerTest extends TestCase
{
    private string $streamWritersDir;
    private string $streamReadersDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->streamWritersDir = sys_get_temp_dir().'/sf_json-streamer_'.hash('xxh32', __FILE__).'/stream_writer';
        $this->streamReadersDir = sys_get_temp_dir().'/sf_json-streamer_'.hash('xxh32', __FILE__).'/stream_reader';

        if (is_dir($this->streamWritersDir)) {
            \array_map('unlink', glob($this->streamWritersDir.'/*'));
            rmdir($this->streamWritersDir);
        }

        if (is_dir($this->streamReadersDir)) {
            \array_map('unlink', glob($this->streamReadersDir.'/*'));
            rmdir($this->streamReadersDir);
        }
    }

    public function testWarmUp()
    {
        $this->cacheWarmer([
            ClassicDummy::class => ['object' => true, 'list' => true],
            DummyWithNameAttributes::class => ['object' => true, 'list' => false],
        ])->warmUp('useless');

        $this->assertSame([
            \sprintf('%s/5de7b9044479bb77e59d53c9f9b51b24.json.php', $this->streamWritersDir),
            \sprintf('%s/6b00c58ad20749c1d80c228baa0c3cae.json.php', $this->streamWritersDir),
            \sprintf('%s/ef42287453ad85ab00264910fbd4f803.json.php', $this->streamWritersDir),
        ], glob($this->streamWritersDir.'/*'));

        $this->assertSame([
            \sprintf('%s/5de7b9044479bb77e59d53c9f9b51b24.json.php', $this->streamReadersDir),
            \sprintf('%s/5de7b9044479bb77e59d53c9f9b51b24.json.stream.php', $this->streamReadersDir),
            \sprintf('%s/6b00c58ad20749c1d80c228baa0c3cae.json.php', $this->streamReadersDir),
            \sprintf('%s/6b00c58ad20749c1d80c228baa0c3cae.json.stream.php', $this->streamReadersDir),
            \sprintf('%s/ef42287453ad85ab00264910fbd4f803.json.php', $this->streamReadersDir),
            \sprintf('%s/ef42287453ad85ab00264910fbd4f803.json.stream.php', $this->streamReadersDir),
        ], glob($this->streamReadersDir.'/*'));
    }

    public function testWarmUpSkipsTypesThatCannotBeResolved()
    {
        $this->cacheWarmer([
            DummyWithUnresolvableType::class => ['object' => true, 'list' => false],
            ClassicDummy::class => ['object' => true, 'list' => false],
        ])->warmUp('useless');

        $this->assertCount(1, glob($this->streamWritersDir.'/*'));
        $this->assertCount(2, glob($this->streamReadersDir.'/*'));
    }

    /**
     * @param array<class-string, array{object: bool, list: bool}> $streamable
     */
    private function cacheWarmer(array $streamable = []): StreamerCacheWarmer
    {
        $typeResolver = TypeResolver::create();

        return new StreamerCacheWarmer(
            $streamable,
            new PropertyMetadataLoader($typeResolver),
            new PropertyMetadataLoader($typeResolver),
            $this->streamWritersDir,
            $this->streamReadersDir,
            new NullLogger(),
            null,
            new ServiceContainer(),
        );
    }
}
