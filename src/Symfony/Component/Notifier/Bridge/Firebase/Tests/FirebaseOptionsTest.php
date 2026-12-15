<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Firebase\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Bridge\Firebase\FirebaseOptions;

final class FirebaseOptionsTest extends TestCase
{
    public function testDataInOptionsIsKept()
    {
        $options = new FirebaseOptions('news', ['data' => ['key' => 'value']]);

        $this->assertSame(['data' => ['key' => 'value'], 'topic' => 'news'], $options->toArray());
    }

    public function testDataArgumentWinsOverDataInOptions()
    {
        $options = new FirebaseOptions('news', ['data' => ['key' => 'value']], ['other' => 'value']);

        $this->assertSame(['data' => ['other' => 'value'], 'topic' => 'news'], $options->toArray());
    }

    public function testDataDefaultsToAnEmptyArray()
    {
        $options = new FirebaseOptions('news');

        $this->assertSame(['data' => [], 'topic' => 'news'], $options->toArray());
    }
}
