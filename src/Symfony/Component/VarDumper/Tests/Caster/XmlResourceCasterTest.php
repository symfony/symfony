<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\VarDumper\Tests\Caster;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\VarDumper\Test\VarDumperTestTrait;

#[RequiresPhpExtension('xml')]
class XmlResourceCasterTest extends TestCase
{
    use VarDumperTestTrait;

    public function testCastXml()
    {
        $parser = xml_parser_create();

        $this->assertDumpMatchesFormat(<<<'EODUMP'
            XMLParser {
              current_byte_index: %i
              current_column_number: %i
              current_line_number: %i
              error_code: XML_ERROR_NONE
            }
            EODUMP,
            $parser
        );

        xml_parse($parser, "<foo>\n<bar/></foo>", true);

        $this->assertDumpMatchesFormat(<<<'EODUMP'
            XMLParser {
              current_byte_index: %d
              current_column_number: %d
              current_line_number: 2
              error_code: XML_ERROR_NONE
            }
            EODUMP,
            $parser
        );
    }
}
