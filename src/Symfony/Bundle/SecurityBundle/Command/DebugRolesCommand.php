<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\Command;

use Symfony\Bundle\SecurityBundle\Debug\DebugRoleHierarchy;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Helper\CommandInvocation;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Security\Core\Dumper\MermaidDirection;
use Symfony\Component\Security\Core\Dumper\MermaidDumper;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

#[AsCommand(name: 'debug:roles', description: 'Display the role hierarchy')]
final class DebugRolesCommand extends Command
{
    private const FORMATS = ['txt', 'mermaid'];

    public function __construct(private readonly RoleHierarchyInterface $roleHierarchy)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp(<<<EOF
            The <info>%command.name%</info> command displays the current role hierarchy:

                <info>%command.invocation%</info>

            You can pass one or multiple role names to display the effective roles:

                <info>%command.invocation% ROLE_USER</info>

            To get a tree view of the inheritance, use the <info>tree</info> option:

                <info>%command.invocation% --tree</info>
                <info>%command.invocation% ROLE_USER --tree</info>

            To dump the hierarchy as a Mermaid flowchart, use the <info>mermaid</info> format:

                <info>%command.invocation% --format=mermaid > roles.mmd</info>
                <info>%command.invocation% --format=mermaid --direction=BT > roles.mmd</info>

            <comment>Note:</comment> With a custom implementation for <info>security.role_hierarchy</info>, the <info>--tree</info> option is ignored and the <info>roles</info> argument is required; the <info>mermaid</info> format is available only if it extends <info>RoleHierarchy</info>.

            EOF
        )
            ->setDefinition([
                new InputArgument('roles', ($this->roleHierarchy instanceof RoleHierarchy ? InputArgument::OPTIONAL : InputArgument::REQUIRED) | InputArgument::IS_ARRAY, 'The role(s) to resolve'),
                new InputOption('tree', 't', InputOption::VALUE_NONE, 'Show the hierarchy in a tree view'),
                new InputOption('format', null, InputOption::VALUE_REQUIRED, \sprintf('The output format ("%s")', implode('", "', self::FORMATS)), 'txt', self::FORMATS),
                new InputOption('direction', null, InputOption::VALUE_REQUIRED, \sprintf('The direction of the Mermaid flowchart ("%s")', implode('", "', array_column(MermaidDirection::cases(), 'value'))), MermaidDirection::TOP_TO_BOTTOM->value, array_column(MermaidDirection::cases(), 'value')),
            ]);
    }

    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        if (!\in_array($input->getOption('format'), self::FORMATS, true)) {
            throw new InvalidOptionException(\sprintf('Supported formats are "%s".', implode('", "', self::FORMATS)));
        }

        // the dumper reads the map of any RoleHierarchy, subclasses included
        if ('mermaid' === $input->getOption('format') && !$this->roleHierarchy instanceof RoleHierarchy) {
            throw new InvalidOptionException(\sprintf('The "mermaid" format requires the role hierarchy to extend "%s".', RoleHierarchy::class));
        }

        if (!$this->isBuiltInRoleHierarchy()) {
            $io = new SymfonyStyle($input, $output);

            if ($input->getOption('tree')) {
                $io->warning('Ignoring option "--tree" because of a custom role hierarchy implementation.');
                $input->setOption('tree', null);
            }
        }
    }

    protected function interact(InputInterface $input, OutputInterface $output): void
    {
        if (!$this->isBuiltInRoleHierarchy() && !$input->getArgument('roles') && 'mermaid' !== $input->getOption('format')) {
            $io = new SymfonyStyle($input, $output);

            $roles[] = $io->ask('Enter a role to debug', validator: static function (?string $role) {
                if ('' === $role = trim($role ?? '')) {
                    throw new \RuntimeException('You must enter a non empty role name.');
                }

                return $role;
            });
            while ('' !== $role = trim($io->ask('Add another role? (press enter to skip)') ?? '')) {
                $roles[] = $role;
            }

            $input->setArgument('roles', $roles);
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $roles = $input->getArgument('roles');

        if ('mermaid' === $input->getOption('format')) {
            if ($roles) {
                $io->getErrorStyle()->error('The "mermaid" format dumps the whole role hierarchy, it does not take role names.');

                return self::FAILURE;
            }

            if (!$direction = MermaidDirection::tryFrom($input->getOption('direction'))) {
                $io->getErrorStyle()->error(\sprintf('Invalid direction, available options are "%s".', implode('", "', array_column(MermaidDirection::cases(), 'value'))));

                return self::FAILURE;
            }

            foreach (explode("\n", (new MermaidDumper())->dump($this->roleHierarchy, $direction)) as $line) {
                $output->writeln($line, OutputInterface::OUTPUT_RAW);
            }

            return self::SUCCESS;
        }

        if (!$roles && !$this->isBuiltInRoleHierarchy()) {
            throw new RuntimeException('Not enough arguments (missing: "roles").');
        }

        if (!$roles) {
            // Full configuration output
            $io->title('Current role hierarchy configuration:');

            if ($input->getOption('tree')) {
                $this->outputTree($io, $this->getBuiltInDebugHierarchy()->getHierarchy());
            } else {
                $this->outputMap($io, $this->getBuiltInDebugHierarchy()->getMap());
            }

            $io->comment(\sprintf('To show reachable roles for a given role, re-run this command with role names. (e.g. <comment>%s ROLE_USER</comment>)', CommandInvocation::formatEscaped($this)));

            return self::SUCCESS;
        }

        // Matching roles output
        $io->title(\sprintf('Effective roles for %s:', implode(', ', array_map(static fn ($v): string => \sprintf('<info>%s</info>', $v), $roles))));

        if ($input->getOption('tree')) {
            $this->outputTree($io, $this->getBuiltInDebugHierarchy()->getHierarchy($roles));
        } else {
            $io->listing($this->roleHierarchy->getReachableRoleNames($roles));
        }

        return self::SUCCESS;
    }

    private function outputMap(OutputInterface $output, array $map): void
    {
        foreach ($map as $main => $roles) {
            if ($this->getBuiltInDebugHierarchy()->isPlaceholder($main)) {
                $main = $this->stylePlaceholder($main);
            }

            $output->writeln(\sprintf('%s:', $main));
            foreach ($roles as $r) {
                $output->writeln(\sprintf('  - %s', $r));
            }
            $output->writeln('');
        }
    }

    private function outputTree(OutputInterface $output, array $tree): void
    {
        foreach ($tree as $role => $hierarchy) {
            $output->writeln($this->generateTree($role, $hierarchy));
            $output->writeln('');
        }
    }

    /**
     * Generates a tree representation, line by line, in the tree unix style.
     *
     * Example output:
     *
     *     ROLE_A
     *     └── ROLE_B
     *
     *     ROLE_C
     *     ├── ROLE_A
     *     │   └── ROLE_B
     *     └── ROLE_D
     */
    private function generateTree(string $name, array $tree, string $indent = '', bool $last = true, bool $root = true): \Generator
    {
        if ($this->getBuiltInDebugHierarchy()->isPlaceholder($name)) {
            $name = $this->stylePlaceholder($name);
        }

        if ($root) {
            // Yield root node as it is
            yield $name;
        } else {
            // Generate line in the tree:
            // Line: [indent]├── [name]
            // Last line: [indent]└── [name]
            yield \sprintf('%s%s%s %s', $indent, $last ? "\u{2514}" : "\u{251c}", str_repeat("\u{2500}", 2), $name);

            // Update indent for next nested:
            // Append "|   " for a nested tree
            // Append "    " for last nested tree
            $indent .= ($last ? ' ' : "\u{2502}").str_repeat(' ', 3);
        }

        $i = 0;
        $count = \count($tree);
        foreach ($tree as $key => $value) {
            yield from $this->generateTree($key, $value, $indent, $i === $count - 1, false);
            ++$i;
        }
    }

    private function stylePlaceholder(string $role): string
    {
        return \sprintf('<info>%s</info>', $role);
    }

    private function isBuiltInRoleHierarchy(): bool
    {
        return $this->roleHierarchy instanceof DebugRoleHierarchy;
    }

    private function getBuiltInDebugHierarchy(): DebugRoleHierarchy
    {
        if (!$this->roleHierarchy instanceof DebugRoleHierarchy) {
            throw new \LogicException('Cannot use the built-in debug hierarchy with a custom implementation.');
        }

        return $this->roleHierarchy;
    }
}
