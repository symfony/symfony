<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\Tests\Console\Descriptor;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Descriptor\TextDescriptor;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\ErrorHandler\ErrorRenderer\FileLinkFormatter;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

class TextDescriptorTest extends AbstractDescriptorTestCase
{
    private static ?FileLinkFormatter $fileLinkFormatter = null;

    protected static function getDescriptor()
    {
        return new TextDescriptor(static::$fileLinkFormatter);
    }

    protected static function getFormat()
    {
        return 'txt';
    }

    public static function getDescribeRouteWithControllerLinkTestData()
    {
        return static::getDescribeRouteWithControllerTestData('_link');
    }

    #[DataProvider('getDescribeRouteWithControllerLinkTestData')]
    public function testDescribeRouteWithControllerLink(Route $route, $expectedDescription, $file)
    {
        static::$fileLinkFormatter = new FileLinkFormatter('myeditor://open?file=%f&line=%l');
        $this->assertDescription(static::expandFixturePlaceholders($expectedDescription), $route, ['raw_text' => false]);
    }

    public static function getDescribeRouteWithControllerLinkInRawModeTestData()
    {
        return static::getDescribeRouteWithControllerTestData('_link_raw');
    }

    #[DataProvider('getDescribeRouteWithControllerLinkInRawModeTestData')]
    public function testDescribeRouteWithControllerLinkInRawMode(Route $route, $expectedDescription, $file)
    {
        static::$fileLinkFormatter = new FileLinkFormatter('myeditor://open?file=%f&line=%l');
        $this->assertDescription($expectedDescription, $route);
    }

    public function testDescribeRouteCollectionWithControllerLink()
    {
        static::$fileLinkFormatter = new FileLinkFormatter('myeditor://open?file=%f&line=%l');
        $expectedDescription = file_get_contents(__DIR__.'/../../Fixtures/Descriptor/route_collection_1_link.txt');
        $this->assertDescription(static::expandFixturePlaceholders($expectedDescription), static::getRouteCollectionWithControllers(), ['show_controllers' => true, 'raw_text' => false]);
    }

    public function testDescribeRouteCollectionWithControllerLinkInRawMode()
    {
        static::$fileLinkFormatter = new FileLinkFormatter('myeditor://open?file=%f&line=%l');
        $expectedDescription = file_get_contents(__DIR__.'/../../Fixtures/Descriptor/route_collection_1_link_raw.txt');
        $this->assertDescription($expectedDescription, static::getRouteCollectionWithControllers(), ['show_controllers' => true]);
    }

    public function testDescribeTaggedServicesWithScalarAttributes()
    {
        $builder = new ContainerBuilder();
        $builder->register('service_1', 'Full\\Qualified\\Class1')->addTag('tag1', ['true' => true, 'false' => false, 'null' => null, 'int' => 0]);
        $builder->register('service_2', 'Full\\Qualified\\Class2')->addTag('tag1', ['string' => 'foo']);

        $this->assertDescription(file_get_contents(__DIR__.'/../../Fixtures/Descriptor/builder_scalar_attributes_tag1.txt'), $builder, ['tag' => 'tag1']);
    }

    public function testDescribeRouteKeepsTextThatLooksLikeStyleTags()
    {
        $route = new Route('/post/{comment}', ['title' => '<info>x</info>'], ['comment' => '\d+'], [], '{info}.example.com', [], [], 'request.getHost() matches "/(?<error>a)/"');

        $output = $this->describeAsText($route, ['name' => 'post_comment']);

        $this->assertStringContainsString('(?P<comment>\d+)', $output);
        $this->assertStringContainsString('(?P<info>[^\.]++)', $output);
        $this->assertStringContainsString('title: <info>x</info>', $output);
        $this->assertStringContainsString('request.getHost() matches "/(?<error>a)/"', $output);
    }

    public function testDescribeContainerKeepsTextThatLooksLikeStyleTags()
    {
        $output = $this->describeAsText(new ParameterBag(['foo' => '<info>foo</info>']));
        $this->assertStringContainsString('<info>foo</info>', $output);

        $definition = (new Definition('Foo', ['<info>argument</info>', '</error>']))->addTag('tag', ['attribute' => '<info>attribute</info>']);
        $output = $this->describeAsText($definition);

        $this->assertStringContainsString('<info>argument</info>', $output);
        $this->assertStringContainsString('</error>', $output);
        $this->assertStringContainsString('attribute: <info>attribute</info>', $output);
    }

    public function testDescribeContainerEnvVarsKeepsTextThatLooksLikeStyleTags()
    {
        $dump = tempnam(sys_get_temp_dir(), 'container_dump');
        file_put_contents($dump, '%env(FOO)%');

        try {
            $builder = new ContainerBuilder();
            $builder->setParameter('debug.container.dump', $dump);
            $builder->setParameter('env(FOO)', '<info>foo</info>');

            foreach ([['env-vars' => true], ['env-vars' => true, 'name' => 'FOO']] as $options) {
                $this->assertStringContainsString('<info>foo</info>', $this->describeAsText($builder, $options));
            }
        } finally {
            unlink($dump);
        }
    }

    private function describeAsText(object $object, array $options = []): string
    {
        $output = new BufferedOutput(BufferedOutput::VERBOSITY_NORMAL, false);
        $options['output'] = new SymfonyStyle(new ArrayInput([]), $output);

        (new TextDescriptor())->describe($output, $object, $options);

        return $output->fetch();
    }

    protected function normalizeOutput(string $output): string
    {
        $output = str_replace(\PHP_EOL, "\n", $output);

        return preg_replace_callback("/\e\[([0-9]+)X\e\[([0-9]+)C/", static fn ($m) => str_repeat(' ', $m[1]), $output);
    }

    private static function getDescribeRouteWithControllerTestData(string $suffix): array
    {
        $getDescribeData = static::getDescribeRouteTestData();

        foreach ($getDescribeData as &$data) {
            $routeStub = $data[0];
            $routeStub->setDefault('_controller', \sprintf('%s::%s', MyController::class, '__invoke'));
            $file = preg_replace('#(\..*?)$#', $suffix.'$1', $data[2]);
            $data = [$routeStub, file_get_contents(__DIR__.'/../../Fixtures/Descriptor/'.$file), $file];
        }

        return $getDescribeData;
    }

    private static function getRouteCollectionWithControllers(): RouteCollection
    {
        $collection = new RouteCollection();
        foreach (ObjectsProvider::getRoutes() as $name => $route) {
            $route->setDefault('_controller', \sprintf('%s::%s', MyController::class, '__invoke'));
            $collection->add($name, $route);
        }

        return $collection;
    }

    private static function expandFixturePlaceholders(string $expectedDescription): string
    {
        return str_replace(['[:file:]', '[:line:]'], [__FILE__, (new \ReflectionMethod(MyController::class, '__invoke'))->getStartLine()], $expectedDescription);
    }
}

class MyController
{
    public function __invoke()
    {
    }
}
