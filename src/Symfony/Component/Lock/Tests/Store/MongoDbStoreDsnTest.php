<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Lock\Tests\Store;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Exception\InvalidArgumentException;
use Symfony\Component\Lock\Store\MongoDbStore;

class MongoDbStoreDsnTest extends TestCase
{
    public function testDatabasePathIsDecoded()
    {
        $store = new MongoDbStore('mongodb://localhost/%61pp?authSource=admin&collection=locks');
        $reflection = new \ReflectionObject($store);

        $this->assertSame('app.locks', $reflection->getProperty('namespace')->getValue($store));
        $this->assertSame('mongodb://localhost/%61pp?authSource=admin', $reflection->getProperty('uri')->getValue($store));

        $store = new MongoDbStore('mongodb://localhost/%2561pp?collection=locks');
        $this->assertSame('%61pp.locks', $reflection->getProperty('namespace')->getValue($store));
        $this->assertSame('mongodb://localhost/%2561pp', $reflection->getProperty('uri')->getValue($store));
    }

    public function testZeroDatabasePath()
    {
        $store = new MongoDbStore('mongodb://localhost/0?collection=locks');
        $reflection = new \ReflectionObject($store);

        $this->assertSame('0.locks', $reflection->getProperty('namespace')->getValue($store));
        $this->assertSame('mongodb://localhost/0', $reflection->getProperty('uri')->getValue($store));
    }

    public function testDatabasePathOverridesOptions()
    {
        foreach (['0' => '0', '%61pp' => 'app', 'path_db' => 'path_db'] as $path => $database) {
            $store = new MongoDbStore('mongodb://localhost/'.$path.'?collection=locks', ['database' => 'fallback', 'collection' => 'other']);

            $this->assertSame($database.'.locks', (new \ReflectionObject($store))->getProperty('namespace')->getValue($store));
        }
    }

    public function testEmptyDatabasePathUsesOptions()
    {
        foreach (['mongodb://localhost/?collection=locks', 'mongodb://localhost?collection=locks'] as $uri) {
            $store = new MongoDbStore($uri, ['database' => 'fallback']);

            $this->assertSame('fallback.locks', (new \ReflectionObject($store))->getProperty('namespace')->getValue($store));
        }
    }

    public function testMissingDatabaseUsesTheDefault()
    {
        $store = new MongoDbStore('mongodb://localhost/?collection=locks');

        $this->assertSame('app.locks', (new \ReflectionObject($store))->getProperty('namespace')->getValue($store));
    }

    public function testHostListWithoutLastPortIsRejectedWithAHint()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The given MongoDB Connection URI is invalid. When it lists several hosts, add the port of the last one too.');

        new MongoDbStore('mongodb://host1:27017,host2/app');
    }

    public function testInvalidUriWithoutHostListHasNoHint()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/^The given MongoDB Connection URI is invalid\.$/');

        new MongoDbStore('mongodb://user:p?ss@localhost/app');
    }

    public function testInvalidUriIsNotExposedInExceptionMessage()
    {
        foreach (['mongo://user:s3cr3t@localhost/app?collection=locks', 'mongodb://user:s3cr3t@localhost:999999/app?collection=locks'] as $uri) {
            try {
                new MongoDbStore($uri);
                $this->fail('An exception should have been thrown.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringNotContainsString('s3cr3t', $e->getMessage());
            }
        }
    }

    public function testCredentialsAreNotExposedInTrace()
    {
        if (!class_exists(\SensitiveParameterValue::class)) {
            $this->markTestSkipped('Sensitive parameter support requires PHP 8.2.');
        }

        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            foreach ([
                ['mongodb://user:s3cr3t@localhost/?collection=', []],
                ['mongodb://user:s3cr3t@localhost:999999/app?collection=locks', []],
                ['mongodb://localhost/?collection=locks', ['database' => '', 'uriOptions' => ['password' => 's3cr3t']]],
            ] as [$uri, $options]) {
                try {
                    new MongoDbStore($uri, $options);
                    $this->fail('An exception should have been thrown.');
                } catch (InvalidArgumentException $e) {
                    $this->assertStringNotContainsString('s3cr3t', json_encode($e->getTrace(), \JSON_THROW_ON_ERROR));
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', $previous);
        }
    }
}
