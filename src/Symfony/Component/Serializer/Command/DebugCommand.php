<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Dumper;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Serializer\Mapping\AttributeMetadata;
use Symfony\Component\Serializer\Mapping\ClassMetadataInterface;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;

/**
 * A console command to debug Serializer information.
 *
 * @author Loïc Frémont <lc.fremont@gmail.com>
 */
#[AsCommand(name: 'debug:serializer', description: 'Display serialization information for classes')]
class DebugCommand extends Command
{
    public function __construct(private readonly ClassMetadataFactoryInterface $serializer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('class', InputArgument::REQUIRED, 'A fully qualified class name')
            ->addOption('group', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only show the properties that belong to the given serialization group')
            ->setHelp(<<<'EOF'
                The <info>%command.invocation% 'App\Entity\Dummy'</info> command dumps the serializer groups for the dummy class.

                The <info>%command.invocation% 'App\Entity\Dummy' --group=read --group=write</info> command only dumps the properties that belong to the "read" or "write" group.
                EOF
            )
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $class = $input->getArgument('class');

        if (!class_exists($class)) {
            $io = new SymfonyStyle($input, $output);
            $io->error(\sprintf('Class "%s" was not found.', $class));

            return Command::FAILURE;
        }

        $this->dumpSerializerDataForClass($input, $output, $class);

        return Command::SUCCESS;
    }

    private function dumpSerializerDataForClass(InputInterface $input, OutputInterface $output, string $class): void
    {
        $io = new SymfonyStyle($input, $output);
        $title = \sprintf('<info>%s</info>', $class);
        $rows = [];
        $dumper = new Dumper($output);
        $dump = static fn (mixed $value) => OutputFormatter::escape($dumper($value));

        $classMetadata = $this->serializer->getMetadataFor($class);
        $groups = $input->getOption('group');

        foreach ($this->getAttributesData($classMetadata, $groups) as $propertyName => $data) {
            $rows[] = [
                $propertyName,
                $dump($data),
            ];
        }

        $io->section($title);

        if (!$rows) {
            $io->text($groups ? \sprintf('No Serializer data were found for this class in the groups "%s".', implode('", "', $groups)) : 'No Serializer data were found for this class.');

            return;
        }

        $table = new Table($output);
        $table->setHeaders(['Property', 'Options']);
        $table->setRows($rows);
        $table->render();
    }

    /**
     * @param string[] $groups
     *
     * @return array<string, array<string, mixed>>
     */
    private function getAttributesData(ClassMetadataInterface $classMetadata, array $groups): array
    {
        $data = [];
        $groupFilter = $groups && !\in_array('*', $groups, true) ? array_flip($groups) : [];

        $mapping = $classMetadata->getClassDiscriminatorMapping();
        $typeProperty = $mapping?->getTypeProperty();

        foreach ($classMetadata->getAttributesMetadata() as $attributeMetadata) {
            $property = $attributeMetadata->getName();

            // the type property of a discriminator map is serialized whatever the groups
            if ($groupFilter && $typeProperty !== $property && !array_intersect($groups, $attributeMetadata->getGroups())) {
                continue;
            }

            $data[$property] = [
                'groups' => $attributeMetadata->getGroups(),
                'maxDepth' => $attributeMetadata->getMaxDepth(),
                'serializedNames' => AttributeMetadata::getSerializedNamesFromAttributeMetadata($attributeMetadata),
                'serializedPaths' => array_map('strval', AttributeMetadata::getSerializedPathsFromAttributeMetadata($attributeMetadata)),
                'ignore' => $attributeMetadata->isIgnored(),
                'normalizationContexts' => $attributeMetadata->getNormalizationContexts(),
                'denormalizationContexts' => $attributeMetadata->getDenormalizationContexts(),
            ];

            if ($groupFilter) {
                foreach (['serializedNames', 'serializedPaths', 'normalizationContexts', 'denormalizationContexts'] as $option) {
                    $data[$property][$option] = array_intersect_key($data[$property][$option], $groupFilter + ['*' => true]);
                }
            }

            if ($attributeMetadata instanceof AttributeMetadata && null !== $prefix = $attributeMetadata->getUnwrappedPrefix()) {
                $data[$property]['unwrappedPrefix'] = $prefix;
            }

            if ($mapping && $typeProperty === $property) {
                $data[$property]['discriminatorMap'] = $mapping->getTypesMapping();
            }
        }

        return $data;
    }
}
