<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DomCrawler\Tests\Field;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Field\HtmlFileFormField;

class HtmlFileFormFieldTest extends TestCase
{
    private const NO_FILE = ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => \UPLOAD_ERR_NO_FILE, 'size' => 0];

    #[TestWith(['setValue'])]
    #[TestWith(['upload'])]
    public function testUpload(string $method)
    {
        $field = $this->createField();
        $this->assertSame(self::NO_FILE, $field->getValue());

        $field->$method(__FILE__);
        $value = $field->getValue();

        $this->assertSame(basename(__FILE__), $value['name']);
        $this->assertSame('', $value['type']);
        $this->assertSame(\UPLOAD_ERR_OK, $value['error']);
        $this->assertSame(filesize(__FILE__), $value['size']);
        $this->assertStringEndsWith('.php', $value['tmp_name']);
        $this->assertFileEquals(__FILE__, $value['tmp_name']);

        $field->$method(null);
        $this->assertSame(self::NO_FILE, $field->getValue());
    }

    public function testUploadWithoutExtension()
    {
        $file = sys_get_temp_dir().'/html_file_form_field_'.bin2hex(random_bytes(4));
        touch($file);

        try {
            $field = $this->createField();
            $field->upload($file);

            $this->assertSame(basename($file), $field->getValue()['name']);
            $this->assertStringEndsNotWith('.', $field->getValue()['tmp_name']);
        } finally {
            unlink($file);
        }
    }

    public function testTemporaryUploadsAreRemovedAtShutdown()
    {
        $code = <<<'PHP'
            require $argv[1].'/HtmlFormField.php';
            require $argv[1].'/HtmlFileFormField.php';

            $node = \Dom\HTMLDocument::createEmpty()->createElement('input');
            $node->setAttribute('type', 'file');
            $files = [];

            foreach ([1, 2] as $i) {
                $field = new \Symfony\Component\DomCrawler\Field\HtmlFileFormField($node);
                $field->upload($argv[2]);
                $files[] = $field->getValue()['tmp_name'];
            }

            unset($field);
            echo json_encode([$files, array_map('is_file', $files)]);
            PHP;
        $process = proc_open([\PHP_BINARY, '-r', $code, \dirname(__DIR__, 2).'/Field', __FILE__], [1 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        $this->assertSame(0, proc_close($process));
        [$files, $exist] = json_decode($output, true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame([true, true], $exist);
        $this->assertFileDoesNotExist($files[0]);
        $this->assertFileDoesNotExist($files[1]);
    }

    public function testSetErrorCode()
    {
        $field = $this->createField();
        $field->upload(__FILE__);
        $field->setErrorCode(\UPLOAD_ERR_FORM_SIZE);

        $this->assertSame(array_replace(self::NO_FILE, ['error' => \UPLOAD_ERR_FORM_SIZE]), $field->getValue());
    }

    #[TestWith([\UPLOAD_ERR_OK])]
    #[TestWith([12345])]
    public function testRejectsInvalidErrorCode(int $error)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The error code "%s" is not valid.', $error));

        $this->createField()->setErrorCode($error);
    }

    public function testSetFilePath()
    {
        $field = $this->createField();
        $field->setFilePath(__FILE__);

        $this->assertSame(__FILE__, $field->getValue());
    }

    #[TestWith(['textarea', 'file', 'An HtmlFileFormField can only be created from an input tag (textarea given).'])]
    #[TestWith(['input', 'text', 'An HtmlFileFormField can only be created from an input tag with a type of file (given type is "text").'])]
    public function testRejectsInvalidNode(string $tag, string $type, string $message)
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        $this->createField($tag, $type);
    }

    private function createField(string $tag = 'input', string $type = 'FILE'): HtmlFileFormField
    {
        $node = \Dom\HTMLDocument::createEmpty()->createElement($tag);
        $node->setAttribute('type', $type);

        return new HtmlFileFormField($node);
    }
}
