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
use Symfony\Bundle\WebProfilerBundle\Profiler\CodeExtension;
use Symfony\Bundle\WebProfilerBundle\Twig\WebProfilerExtension;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\ErrorHandler\ErrorRenderer\FileLinkFormatter;
use Symfony\Component\HttpKernel\DataCollector\LateDataCollectorInterface;
use Symfony\Component\Messenger\DataCollector\MessengerDataCollector;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\TraceableMessageBus;
use Symfony\Component\Serializer\DataCollector\SerializerDataCollector;
use Symfony\Component\Serializer\Debug\TraceableSerializer;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\DataCollector\ValidatorDataCollector;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\TraceableValidator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

class PanelCallerExcerptTest extends TestCase
{
    public function testMessengerPanelPreservesColorLiterals()
    {
        if (!class_exists(MessengerDataCollector::class)) {
            $this->markTestSkipped('The Messenger component is not installed.');
        }

        $bus = new TraceableMessageBus(new MessageBus());
        $bus->dispatch(new \ArrayObject(['color' => '#DD0000']));

        $collector = new MessengerDataCollector();
        $collector->registerBus('messenger.bus.default', $bus);

        $this->assertStringContainsString("'#DD0000'", $this->renderCallerLine('messenger', $collector));
    }

    public function testValidatorPanelPreservesColorLiterals()
    {
        if (!class_exists(ValidatorDataCollector::class)) {
            $this->markTestSkipped('The Validator component is not installed.');
        }

        $validator = new TraceableValidator(Validation::createValidator());
        $validator->validate('#007700', new NotBlank());

        $this->assertStringContainsString("'#007700'", $this->renderCallerLine('validator', new ValidatorDataCollector($validator)));
    }

    public function testSerializerPanelPreservesColorLiterals()
    {
        if (!class_exists(SerializerDataCollector::class)) {
            $this->markTestSkipped('The Serializer component is not installed.');
        }

        $collector = new SerializerDataCollector();
        $serializer = new TraceableSerializer(new Serializer([], [new JsonEncoder()]), $collector);
        $serializer->serialize('#0000BB', 'json');

        $this->assertStringContainsString("'#0000BB'", $this->renderCallerLine('serializer', $collector));
    }

    private function renderCallerLine(string $panel, LateDataCollectorInterface $collector): string
    {
        $collector->lateCollect();

        $loader = new FilesystemLoader();
        $loader->addPath(\dirname(__DIR__, 2).'/Resources/views', 'WebProfiler');

        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addExtension(new WebProfilerExtension());
        $twig->addExtension(new CodeExtension(new FileLinkFormatter(), '', 'UTF-8'));

        $html = $twig->load('@WebProfiler/Collector/'.$panel.'.html.twig')->renderBlock('panel', ['collector' => unserialize(serialize($collector))]);

        return (new Crawler($html))->filter('.trace li.selected')->text();
    }
}
