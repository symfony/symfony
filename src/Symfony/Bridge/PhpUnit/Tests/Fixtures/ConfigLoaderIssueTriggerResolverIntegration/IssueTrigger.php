<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\PhpUnit\Tests\Fixtures\ConfigLoaderIssueTriggerResolverIntegration;

use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\Tests\Fixtures\ConfigLoaderIssueTriggerResolver\DeprecatingLoader;
use Symfony\Component\Config\FileLocator;

final class IssueTrigger extends TestCase
{
    public function testConfigLoaderDeprecation()
    {
        $loader = new DeprecatingLoader(new FileLocator(__DIR__.'/../ConfigLoaderIssueTriggerResolver'));

        $this->assertNull($loader->load('config.yaml'));
    }
}
