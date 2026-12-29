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
        $dir = sys_get_temp_dir().'/'.uniqid('sf_icu_res_', true);
        mkdir($dir);

        try {
            (new IcuResFileDumper())->dump(new MessageCatalogue('en', ['messages' => $messages]), ['path' => $dir]);

            $this->assertEquals($messages, (new IcuResFileLoader())->load($dir.'/messages', 'en')->all('messages'));

            $bundle = new \ResourceBundle('en', $dir.'/messages');
            foreach ($messages as $id => $translation) {
                $this->assertSame($translation, $bundle->get($id));
            }
        } finally {
            @unlink($dir.'/messages/en.res');
            @rmdir($dir.'/messages');
            @rmdir($dir);
        }
    }

    public static function provideMessages(): iterable
    {
        yield 'short messages' => [[
            'Save changes' => 'Enregistrer',
            'Cancel' => 'Annuler',
            'cafe' => 'café',
            'price' => '10 €',
            'smile' => '😀',
            'empty' => '',
            'a' => 'ab',
        ]];

        $messages = [];
        for ($i = 0; $i < 700; ++$i) {
            $messages[str_repeat('x', 100).$i] = 'message '.$i;
        }

        yield 'more than 64 KB of ids' => [$messages];
    }
}
