<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Tests\Dumper;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Dumper\IcuResFileDumper;
use Symfony\Component\Translation\Loader\IcuResFileLoader;
use Symfony\Component\Translation\MessageCatalogue;

class IcuResFileDumperTest extends TestCase
{
    public function testFormatCatalogue()
    {
        $catalogue = new MessageCatalogue('en');
        $catalogue->add(['foo' => 'bar']);

        $dumper = new IcuResFileDumper();

        $this->assertStringEqualsFile(__DIR__.'/../Fixtures/resourcebundle/res/en.res', $dumper->formatCatalogue($catalogue, 'messages'));
    }

    #[DataProvider('provideMessages')]
    #[RequiresPhpExtension('intl')]
    public function testDumpedMessagesCanBeLoaded(array $messages)
    {
        $dir = sys_get_temp_dir().'/sf_icu_res_dumper_'.uniqid();

        try {
            (new IcuResFileDumper())->dump(new MessageCatalogue('en', ['messages' => $messages]), ['path' => $dir]);

            $this->assertSame($messages, (new IcuResFileLoader())->load($dir.'/messages', 'en')->all('messages'));
        } finally {
            @unlink($dir.'/messages/en.res');
            @rmdir($dir.'/messages');
            @rmdir($dir);
        }
    }

    public static function provideMessages(): iterable
    {
        yield 'non-ASCII characters' => [['foo' => 'été']];
        yield 'characters outside of the BMP' => [['foo' => '🎉 party']];
        yield 'several messages' => [['a' => 'bar', 'b' => 'baz']];
        yield 'messages of different lengths' => [['a' => '', 'b' => 'b', 'c' => 'cc', 'd' => 'ddd', 'e' => 'eeee']];
    }
}
