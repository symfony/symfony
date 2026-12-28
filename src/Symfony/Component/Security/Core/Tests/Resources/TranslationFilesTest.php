<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Core\Tests\Resources;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Component\Translation\Util\XliffUtils;

class TranslationFilesTest extends TestCase
{
    #[DataProvider('provideTranslationFiles')]
    public function testTranslationFileIsValid($filePath)
    {
        $document = new \DOMDocument();
        $document->loadXML(file_get_contents($filePath));

        $errors = XliffUtils::validateSchema($document);

        $this->assertCount(0, $errors, \sprintf('"%s" is invalid:%s', $filePath, \PHP_EOL.implode(\PHP_EOL, array_column($errors, 'message'))));
    }

    #[DataProvider('provideTranslationFiles')]
    public function testTranslationFileIsValidWithoutEntityLoader($filePath)
    {
        $document = new \DOMDocument();
        $document->loadXML(file_get_contents($filePath));

        $errors = XliffUtils::validateSchema($document);

        $this->assertCount(0, $errors, \sprintf('"%s" is invalid:%s', $filePath, \PHP_EOL.implode(\PHP_EOL, array_column($errors, 'message'))));
    }

    public static function provideTranslationFiles()
    {
        return \array_map(
            static fn ($filePath) => (array) $filePath,
            glob(\dirname(__DIR__, 2).'/Resources/translations/*.xlf')
        );
    }

    public function testNorwegianAlias()
    {
        $this->assertFileEquals(
            \dirname(__DIR__, 2).'/Resources/translations/security.nb.xlf',
            \dirname(__DIR__, 2).'/Resources/translations/security.no.xlf',
            'The NO locale should be an alias for the NB variant of the Norwegian language.'
        );
    }

    public function testPluralMessagesHaveAllTheFormsOfTheirLocale()
    {
        $invalidUnits = [];

        foreach (glob(\dirname(__DIR__, 2).'/Resources/translations/*.xlf') as $filePath) {
            $translator = new IdentityTranslator();
            $translator->setLocale(substr(basename($filePath), \strlen('security.'), -\strlen('.xlf')));

            $countsByForm = [];
            for ($count = 0; $count < 200; ++$count) {
                $countsByForm[$translator->trans('0|1|2|3|4|5', ['%count%' => $count])] ??= $count;
            }

            $document = new \DOMDocument();
            $document->load($filePath);

            foreach ($document->getElementsByTagName('trans-unit') as $unit) {
                // the sources have no plural, only the targets do
                $target = $unit->getElementsByTagName('target')->item(0)->textContent;

                if (!str_contains($target, '|')) {
                    continue;
                }

                try {
                    foreach ($countsByForm as $count) {
                        $translator->trans($target, ['%count%' => $count]);
                    }
                } catch (\InvalidArgumentException) {
                    $invalidUnits[] = basename($filePath).' #'.$unit->getAttribute('id');
                }
            }
        }

        $this->assertSame([], $invalidUnits);
    }
}
