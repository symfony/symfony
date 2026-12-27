<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\PhpUnit\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpunit;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\ConfigLoaderIssueTriggerResolver;
use Symfony\Bridge\PhpUnit\Tests\Fixtures\ConfigLoaderIssueTriggerResolver\DeprecatingLoader;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Loader\DelegatingLoader;
use Symfony\Component\Config\Loader\LoaderResolver;

/**
 * @requires PHPUnit >= 13.1
 */
#[RequiresPhpunit('>=13.1.0')]
final class ConfigLoaderIssueTriggerResolverTest extends TestCase
{
    private const CONFIG = __DIR__.'/Fixtures/ConfigLoaderIssueTriggerResolver/config.yaml';

    public function testUsesLoadedFileAsCaller()
    {
        $resolution = (new ConfigLoaderIssueTriggerResolver())->resolve([
            ['function' => 'trigger_error', 'file' => __FILE__],
            ['class' => DeprecatingLoader::class, 'function' => 'load', 'args' => [self::CONFIG]],
        ], 'Some deprecation');

        $this->assertNotNull($resolution);
        $this->assertSame(__FILE__, $resolution->callee());
        $this->assertSame(realpath(self::CONFIG), $resolution->caller());
    }

    public function testUsesInnermostLoadedFileAsCaller()
    {
        $resolution = (new ConfigLoaderIssueTriggerResolver())->resolve([
            ['function' => 'trigger_error', 'file' => __FILE__],
            ['class' => DeprecatingLoader::class, 'function' => 'load', 'args' => [self::CONFIG]],
            ['class' => DeprecatingLoader::class, 'function' => 'load', 'args' => [__FILE__]],
        ], 'Some deprecation');

        $this->assertSame(realpath(self::CONFIG), $resolution->caller());
    }

    #[DataProvider('provideTracesWithoutLoadedFile')]
    public function testDoesNotResolveTracesWithoutLoadedFile(array $trace)
    {
        $this->assertNull((new ConfigLoaderIssueTriggerResolver())->resolve($trace, 'Some deprecation'));
    }

    public static function provideTracesWithoutLoadedFile(): iterable
    {
        $trigger = ['function' => 'trigger_error', 'file' => __FILE__];
        $load = ['class' => DeprecatingLoader::class, 'function' => 'load', 'args' => [self::CONFIG]];

        yield 'empty trace' => [[]];
        yield 'no loader frame' => [[$trigger]];
        yield 'load method of another class' => [[$trigger, ['class' => self::class] + $load]];
        yield 'resource that is not a file' => [[$trigger, ['args' => [self::class]] + $load]];
        yield 'resource that is not a string' => [[$trigger, ['args' => [[]]] + $load]];
        yield 'deprecation raised while autoloading a class' => [[$trigger, ['class' => self::class, 'function' => 'loadClass'], $load]];
    }

    public function testResolvesResourceRelativeToTheLocatorOfTheLoader()
    {
        $loader = new DelegatingLoader(new LoaderResolver([
            new DeprecatingLoader(new FileLocator(\dirname(self::CONFIG))),
        ]));
        $resolution = null;

        set_error_handler(static function (int $type, string $message) use (&$resolution): bool {
            $resolution = (new ConfigLoaderIssueTriggerResolver())->resolve(\array_slice(debug_backtrace(), 1), $message);

            return true;
        }, \E_USER_DEPRECATED);

        try {
            $loader->load('config.yaml');
        } finally {
            restore_error_handler();
        }

        $this->assertNotNull($resolution);
        $this->assertSame(realpath(self::CONFIG), $resolution->caller());
    }

    public function testClassifiesConfigLoaderDeprecationAsDirectWhenRegisteredThroughPhpunitConfiguration()
    {
        [$output, $status] = $this->runPhpunit('phpunit-without-resolver.xml.dist');

        $this->assertSame(0, $status, $output);
        $this->assertStringNotContainsString('option is deprecated', $output);

        [$output, $status] = $this->runPhpunit('phpunit-with-resolver.xml.dist');

        $this->assertSame(1, $status, $output);
        $this->assertStringContainsString('Deprecations: 1', $output);
        $this->assertStringContainsString('option is deprecated', $output);
    }

    /**
     * @return array{string, int}
     */
    private function runPhpunit(string $configuration): array
    {
        $command = [
            \PHP_BINARY,
            \dirname(\PHPUNIT_COMPOSER_INSTALL, 2).'/phpunit',
            '--configuration',
            $configuration,
            '--colors=never',
        ];
        $environment = getenv();
        $environment['SYMFONY_DEPRECATIONS_HELPER'] = 'disabled';
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__.'/Fixtures/ConfigLoaderIssueTriggerResolverIntegration', $environment);

        $this->assertIsResource($process);

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $output .= stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        return [$output, proc_close($process)];
    }
}
