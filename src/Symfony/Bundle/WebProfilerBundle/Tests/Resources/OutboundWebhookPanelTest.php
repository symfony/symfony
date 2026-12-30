<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\WebProfilerBundle\Tests\Resources;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

class OutboundWebhookPanelTest extends TestCase
{
    public function testPanelListsAttemptsAndEscapesEventNames()
    {
        $loader = new FilesystemLoader();
        $loader->addPath(\dirname(__DIR__, 2).'/Resources/views', 'WebProfiler');
        $template = new Environment($loader, ['strict_variables' => true])->load('@WebProfiler/Collector/outbound_webhook.html.twig');

        $panel = $template->renderBlock('panel', ['collector' => ['attempts' => [
            ['name' => 'order<paid>', 'id' => 'evt-1', 'host' => 'example.org'],
            ['name' => 'order<paid>', 'id' => 'evt-1', 'host' => 'example.net'],
        ]]]);

        $this->assertSame(2, substr_count($panel, 'order&lt;paid&gt;'));
        $this->assertStringContainsString('evt-1', $panel);
        $this->assertStringContainsString('example.org', $panel);
        $this->assertStringContainsString('example.net', $panel);
    }
}
