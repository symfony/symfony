<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Tests\Extension\HttpFoundation;

use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\Exception\UnexpectedTypeException;
use Symfony\Component\Form\Extension\Core\DataMapper\DataMapper;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationRequestHandler;
use Symfony\Component\Form\Extension\HttpFoundation\Type\FormTypeHttpFoundationExtension;
use Symfony\Component\Form\FormBuilder;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\Tests\AbstractRequestHandlerTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/**
 * @author Bernhard Schussek <bschussek@gmail.com>
 */
class HttpFoundationRequestHandlerTest extends AbstractRequestHandlerTestCase
{
    public function testRequestShouldNotBeNull()
    {
        $this->expectException(UnexpectedTypeException::class);
        $this->requestHandler->handleRequest($this->createForm('name', 'GET'));
    }

    public function testRequestShouldBeInstanceOfRequest()
    {
        $this->expectException(UnexpectedTypeException::class);
        $this->requestHandler->handleRequest($this->createForm('name', 'GET'), new \stdClass());
    }

    public function testPatchSkipsDeleteEmptyForUnsubmittedCollectionEntries()
    {
        $checked = [];
        $form = Forms::createFormFactoryBuilder()
            ->addTypeExtension(new FormTypeHttpFoundationExtension($this->requestHandler))
            ->getFormFactory()
            ->createNamed('collection', CollectionType::class, ['kept', '', 'original'], [
                'method' => 'PATCH',
                'allow_add' => true,
                'delete_empty' => static function ($value) use (&$checked): bool {
                    $checked[] = $value;

                    return null === $value;
                },
            ]);

        $form->handleRequest(Request::create('/', 'PATCH', ['collection' => [2 => 'updated', 3 => '']]));

        $this->assertSame(['kept', '', 'updated'], $form->getData());
        $this->assertSame(['updated', null], $checked);
        $this->assertFalse($form->get('0')->isSubmitted());
        $this->assertFalse($form->get('1')->isSubmitted());
        $this->assertTrue($form->get('2')->isSubmitted());
        $this->assertFalse($form->has('3'));
        $this->assertTrue($form->isValid());
    }

    protected function setRequestData($method, $data, $files = [])
    {
        $this->request = Request::create('http://localhost', $method, $data, [], $files);
    }

    protected function getRequestHandler()
    {
        return new HttpFoundationRequestHandler($this->serverParams);
    }

    protected function getUploadedFile($suffix = '')
    {
        return new UploadedFile(__DIR__.'/../../Fixtures/foo'.$suffix, 'foo'.$suffix, null, null, true);
    }

    protected function getInvalidFile()
    {
        return 'file:///etc/passwd';
    }

    protected function getFailedUploadedFile($errorCode)
    {
        $class = new \ReflectionClass(UploadedFile::class);

        if (5 === $class->getConstructor()->getNumberOfParameters()) {
            return new UploadedFile(__DIR__.'/../../Fixtures/foo', 'foo', null, $errorCode, true);
        }

        return new UploadedFile(__DIR__.'/../../Fixtures/foo', 'foo', null, null, $errorCode, true);
    }

    protected function createBuilder($name, $compound = false, array $options = [])
    {
        $factory = Forms::createFormFactoryBuilder()
            ->addTypeExtension(new FormTypeHttpFoundationExtension($this->requestHandler))
            ->getFormFactory();

        $builder = new FormBuilder($name, null, new EventDispatcher(), $factory, $options);
        $builder->setCompound($compound);

        if ($compound) {
            $builder->setDataMapper(new DataMapper());
        }

        return $builder;
    }
}
