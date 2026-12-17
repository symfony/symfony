<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Tests\Kernel;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Compiler\JsonSchemaConfigDumpPass;
use Symfony\Component\DependencyInjection\Compiler\PhpConfigReferenceDumpPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractKernel;
use Symfony\Component\DependencyInjection\Kernel\KernelTrait;
use Symfony\Component\DependencyInjection\Kernel\ServicesBundle;
use Symfony\Component\Filesystem\Filesystem;

class ServicesBundleTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/sf_services_bundle_test';
        mkdir($this->projectDir.'/config', 0o777, true);
        file_put_contents($this->projectDir.'/config/bundles.php', '<?php return ['.ServicesBundle::class.'::class => [\'all\' => true]];');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    public function testBuildWithoutKernelParameters()
    {
        $container = new ContainerBuilder();
        new ServicesBundle()->build($container);

        foreach ($container->getCompilerPassConfig()->getPasses() as $pass) {
            $this->assertNotInstanceOf(PhpConfigReferenceDumpPass::class, $pass);
            $this->assertNotInstanceOf(JsonSchemaConfigDumpPass::class, $pass);
        }
    }

    #[TestWith(['config/services.yaml'])]
    #[TestWith(['config/packages/example.yaml'])]
    public function testConfigReferenceAndSchemaAreDumpedInDebug(string $yamlFile)
    {
        new Filesystem()->dumpFile($this->projectDir.'/'.$yamlFile, "services: {}\n");

        $kernel = new ServicesBundleTestKernel('test', true, $this->projectDir);
        $kernel->boot();

        $this->assertFileExists($this->projectDir.'/config/reference.php');
        $this->assertStringContainsString('final class App', file_get_contents($this->projectDir.'/config/reference.php'));
        $this->assertFileExists($this->projectDir.'/config/schema.json');
    }

    public function testConfigReferenceAndSchemaAreDumpedWhenTheProjectDirContainsPercentSigns()
    {
        file_put_contents($this->projectDir.'/config/services.yaml', "services: {}\n");
        new Filesystem()->rename($this->projectDir, $projectDir = $this->projectDir.'_%2Fpercent%2F', true);
        $this->projectDir = $projectDir;

        $kernel = new ServicesBundleTestKernel('test', true, $projectDir);
        $kernel->boot();

        $this->assertFileExists($projectDir.'/config/reference.php');
        $this->assertFileExists($projectDir.'/config/schema.json');
    }

    public function testSchemaIsDumpedForYamlConfigImportedFromOutsideTheConfigDir()
    {
        $fs = new Filesystem();
        $fs->dumpFile($this->projectDir.'/etc/services.yaml', "services: {}\n");
        $fs->dumpFile($this->projectDir.'/config/services.php', <<<'PHP'
            <?php

            namespace Symfony\Component\DependencyInjection\Loader\Configurator;

            return static function (ContainerConfigurator $container) {
                $container->import('../etc/services.yaml');
            };
            PHP);

        $kernel = new ServicesBundleTestKernel('test', true, $this->projectDir);
        $kernel->boot();

        $this->assertFileExists($this->projectDir.'/config/schema.json');
    }

    public function testOnlyConfigReferenceIsDumpedWithoutYamlConfig()
    {
        new Filesystem()->dumpFile($this->projectDir.'/config/routes.yaml', "home:\n    path: /\n");

        $kernel = new ServicesBundleTestKernel('test', true, $this->projectDir);
        $kernel->boot();

        $this->assertFileExists($this->projectDir.'/config/reference.php');
        $this->assertFileDoesNotExist($this->projectDir.'/config/schema.json');
    }

    public function testConfigReferenceAndSchemaAreNotDumpedWithoutDebug()
    {
        file_put_contents($this->projectDir.'/config/services.yaml', "services: {}\n");

        $kernel = new ServicesBundleTestKernel('test', false, $this->projectDir);
        $kernel->boot();

        $this->assertFileDoesNotExist($this->projectDir.'/config/reference.php');
        $this->assertFileDoesNotExist($this->projectDir.'/config/schema.json');
    }
}

class ServicesBundleTestKernel extends AbstractKernel
{
    use KernelTrait;

    public function __construct(string $env, bool $debug, private readonly string $dir)
    {
        parent::__construct($env, $debug);
    }

    public function getProjectDir(): string
    {
        return $this->dir;
    }
}
