<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Finder\Tests\Iterator;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\Iterator\VcsIgnoredFilterIterator;

class VcsIgnoredFilterIteratorTest extends IteratorTestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = realpath(sys_get_temp_dir()).\DIRECTORY_SEPARATOR.'sf_finder_'.hash('xxh32', __FILE__).\DIRECTORY_SEPARATOR.'vcs_ignored';
        mkdir($this->tmpDir, 0o777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory(\dirname($this->tmpDir));
    }

    /**
     * @param array<string, string> $gitIgnoreFiles
     */
    #[DataProvider('getAcceptData')]
    public function testAccept(array $gitIgnoreFiles, array $otherFileNames, array $expectedResult, string $baseDir = '')
    {
        $otherFileNames = $this->toAbsolute($otherFileNames);
        foreach ($otherFileNames as $path) {
            if (str_ends_with($path, '/')) {
                mkdir($path);
            } else {
                touch($path);
            }
        }

        foreach ($gitIgnoreFiles as $path => $content) {
            file_put_contents("{$this->tmpDir}/{$path}", $content);
        }

        $inner = new InnerNameIterator($otherFileNames);

        $baseDir = $this->tmpDir.('' !== $baseDir ? '/'.$baseDir : '');
        $iterator = new VcsIgnoredFilterIterator($inner, $baseDir);

        $this->assertIterator($this->toAbsolute($expectedResult), $iterator);
    }

    public static function getAcceptData(): iterable
    {
        yield 'a hash in the middle of a line is not a comment' => [
            [
                '.gitignore' => "fi#le.txt\n",
            ],
            [
                'fi#le.txt',
                'fi',
            ],
            [
                'fi',
            ],
        ];

        yield 'a negated pattern starting with a hash' => [
            [
                '.gitignore' => "*\n!#a.txt\n",
            ],
            [
                '#a.txt',
                'b.txt',
            ],
            [
                '#a.txt',
            ],
        ];

        yield 'a BOM at the start of the file' => [
            [
                '.gitignore' => "\xEF\xBB\xBF*.txt\n",
                'nested/.gitignore' => "\xEF\xBB\xBF!a.txt\n",
            ],
            [
                'a.txt',
                'nested/',
                'nested/a.txt',
                'nested/b.txt',
            ],
            [
                'nested',
                'nested/a.txt',
            ],
        ];

        yield 'a BOM after the start of the file' => [
            [
                '.gitignore' => "a.txt\n\xEF\xBB\xBFb.txt\n",
            ],
            [
                'a.txt',
                'b.txt',
            ],
            [
                'b.txt',
            ],
        ];

        yield 'simple file' => [
            [
                '.gitignore' => 'a.txt',
            ],
            [
                'a.txt',
                'b.txt',
                'dir/',
                'dir/a.txt',
            ],
            [
                'b.txt',
                'dir',
            ],
        ];

        yield 'simple file - .gitignore and in() from repository root' => [
            [
                '.gitignore' => 'a.txt',
            ],
            [
                '.git',
                'a.txt',
                'b.txt',
                'dir/',
                'dir/a.txt',
            ],
            [
                '.git',
                'b.txt',
                'dir',
            ],
        ];

        yield 'nested git repositories only consider .gitignore files of the most inner repository' => [
            [
                '.gitignore' => "nested/*\na.txt",
                'nested/.gitignore' => 'c.txt',
                'nested/dir/.gitignore' => 'f.txt',
            ],
            [
                '.git',
                'a.txt',
                'b.txt',
                'nested/',
                'nested/.git',
                'nested/c.txt',
                'nested/d.txt',
                'nested/dir/',
                'nested/dir/e.txt',
                'nested/dir/f.txt',
            ],
            [
                '.git',
                'a.txt',
                'b.txt',
                'nested',
                'nested/.git',
                'nested/d.txt',
                'nested/dir',
                'nested/dir/e.txt',
            ],
            'nested',
        ];

        yield 'a .git file (worktree or submodule) marks the repository root' => [
            [
                '.gitignore' => 'worktree/',
            ],
            [
                '.git/',
                'worktree/',
                'worktree/.git',
                'worktree/a.txt',
            ],
            [
                '.git',
                'worktree',
                'worktree/.git',
                'worktree/a.txt',
            ],
            'worktree',
        ];

        yield 'simple file at root' => [
            [
                '.gitignore' => '/a.txt',
            ],
            [
                'a.txt',
                'b.txt',
                'dir/',
                'dir/a.txt',
            ],
            [
                'b.txt',
                'dir',
                'dir/a.txt',
            ],
        ];

        yield 'directory' => [
            [
                '.gitignore' => 'dir/',
            ],
            [
                'a.txt',
                'dir/',
                'dir/a.txt',
                'dir/b.txt',
            ],
            [
                'a.txt',
            ],
        ];

        yield 'directory matching a file' => [
            [
                '.gitignore' => 'dir.txt/',
            ],
            [
                'dir.txt',
            ],
            [
                'dir.txt',
            ],
        ];

        yield 'directory at root' => [
            [
                '.gitignore' => '/dir/',
            ],
            [
                'dir/',
                'dir/a.txt',
                'other/',
                'other/dir/',
                'other/dir/b.txt',
            ],
            [
                'other',
                'other/dir',
                'other/dir/b.txt',
            ],
        ];

        yield 'simple file in nested .gitignore' => [
            [
                'nested/.gitignore' => 'a.txt',
            ],
            [
                'a.txt',
                'nested/',
                'nested/a.txt',
                'nested/nested/',
                'nested/nested/a.txt',
            ],
            [
                'a.txt',
                'nested',
                'nested/nested',
            ],
        ];

        yield 'simple file at root of nested .gitignore' => [
            [
                'nested/.gitignore' => '/a.txt',
            ],
            [
                'a.txt',
                'nested/',
                'nested/a.txt',
                'nested/nested/',
                'nested/nested/a.txt',
            ],
            [
                'a.txt',
                'nested',
                'nested/nested',
                'nested/nested/a.txt',
            ],
        ];

        yield 'directory in nested .gitignore' => [
            [
                'nested/.gitignore' => 'dir/',
            ],
            [
                'a.txt',
                'dir/',
                'dir/a.txt',
                'nested/',
                'nested/dir/',
                'nested/dir/a.txt',
                'nested/nested/',
                'nested/nested/dir/',
                'nested/nested/dir/a.txt',
            ],
            [
                'a.txt',
                'dir',
                'dir/a.txt',
                'nested',
                'nested/nested',
            ],
        ];

        yield 'directory matching a file in nested .gitignore' => [
            [
                'nested/.gitignore' => 'dir.txt/',
            ],
            [
                'dir.txt',
                'nested/',
                'nested/dir.txt',
            ],
            [
                'dir.txt',
                'nested',
                'nested/dir.txt',
            ],
        ];

        yield 'directory at root of nested .gitignore' => [
            [
                'nested/.gitignore' => '/dir/',
            ],
            [
                'a.txt',
                'dir/',
                'dir/a.txt',
                'nested/',
                'nested/dir/',
                'nested/dir/a.txt',
                'nested/nested/',
                'nested/nested/dir/',
                'nested/nested/dir/a.txt',
            ],
            [
                'a.txt',
                'dir',
                'dir/a.txt',
                'nested',
                'nested/nested',
                'nested/nested/dir',
                'nested/nested/dir/a.txt',
            ],
        ];

        yield 'negated pattern in nested .gitignore' => [
            [
                '.gitignore' => '*.txt',
                'nested/.gitignore' => "!a.txt\ndir/",
            ],
            [
                'a.txt',
                'b.txt',
                'nested/',
                'nested/a.txt',
                'nested/b.txt',
                'nested/dir/',
                'nested/dir/a.txt',
                'nested/dir/b.txt',
            ],
            [
                'nested',
                'nested/a.txt',
            ],
        ];

        yield 'negated pattern in ignored nested .gitignore' => [
            [
                '.gitignore' => "*.txt\n/nested/",
                'nested/.gitignore' => "!a.txt\ndir/",
            ],
            [
                'a.txt',
                'b.txt',
                'nested/',
                'nested/a.txt',
                'nested/b.txt',
                'nested/dir/',
                'nested/dir/a.txt',
                'nested/dir/b.txt',
            ],
            [],
        ];

        yield 'directory pattern negated in a subdirectory' => [
            [
                '.gitignore' => 'c/',
                'a/.gitignore' => '!c/',
            ],
            [
                'a/',
                'a/b/',
                'a/b/c/',
                'a/b/c/d.txt',
            ],
            [
                'a',
                'a/b',
                'a/b/c',
                'a/b/c/d.txt',
            ],
        ];

        yield 'file included from subdirectory with everything excluded' => [
            [
                '.gitignore' => "/a/**\n!/a/b.txt",
            ],
            [
                'a/',
                'a/a.txt',
                'a/b.txt',
                'a/c.txt',
            ],
            [
                'a',
                'a/b.txt',
            ],
        ];

        yield 'negated pattern re-includes a file excluded by an earlier pattern' => [
            [
                '.gitignore' => "*.txt\n!a.txt",
            ],
            [
                'a.txt',
                'b.txt',
                'dir/',
                'dir/a.txt',
            ],
            [
                'a.txt',
                'dir',
                'dir/a.txt',
            ],
        ];

        yield 'later pattern wins over an earlier negated pattern' => [
            [
                '.gitignore' => "!/a.txt\n*.txt",
            ],
            [
                'a.txt',
                'b.txt',
            ],
            [],
        ];

        yield 'negated directory pattern re-includes the directory content' => [
            [
                '.gitignore' => "/b/*\n!/b/foo",
            ],
            [
                'b/',
                'b/bar/',
                'b/bar/file.txt',
                'b/foo/',
                'b/foo/file.txt',
            ],
            [
                'b',
                'b/foo',
                'b/foo/file.txt',
            ],
        ];

        yield 'directory content cannot be re-included when the directory is excluded' => [
            [
                '.gitignore' => "/a/\n!/a/foo",
            ],
            [
                'a/',
                'a/foo/',
                'a/foo/file.txt',
            ],
            [],
        ];

        yield 'file cannot be re-included when its parent directory is excluded' => [
            [
                '.gitignore' => "/d/*\n!/d/foo/file.txt",
            ],
            [
                'd/',
                'd/foo/',
                'd/foo/file.txt',
            ],
            [
                'd',
            ],
        ];
    }

    public function testAcceptAtRootDirectory()
    {
        $inner = new InnerNameIterator([__FILE__]);

        $iterator = new VcsIgnoredFilterIterator($inner, '/');

        $this->assertIterator([__FILE__], $iterator);
    }

    public function testRepositoryAtTheRootOfADrive()
    {
        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('subst is only available on Windows');
        }

        foreach (range('Z', 'D') as $drive) {
            if (!is_dir("{$drive}:\\")) {
                break;
            }
        }

        exec("subst {$drive}: ".escapeshellarg($this->tmpDir), $output, $status);

        if (0 !== $status) {
            $this->markTestSkipped('no drive letter is available');
        }

        try {
            mkdir($this->tmpDir.'/.git');
            mkdir($this->tmpDir.'/dir');
            file_put_contents($this->tmpDir.'/.gitignore', "/top.txt\n/dir/root.txt\n");
            file_put_contents($this->tmpDir.'/dir/.gitignore', "nested.txt\n");
            touch($this->tmpDir.'/top.txt');
            touch($this->tmpDir.'/dir/root.txt');
            touch($this->tmpDir.'/dir/nested.txt');
            touch($this->tmpDir.'/dir/kept.txt');

            $inner = new InnerNameIterator(["{$drive}:\\top.txt", "{$drive}:\\dir\\root.txt", "{$drive}:\\dir\\nested.txt", "{$drive}:\\dir\\kept.txt"]);
            $this->assertIterator(["{$drive}:\\dir\\kept.txt"], new VcsIgnoredFilterIterator($inner, "{$drive}:\\"));

            $inner = new InnerNameIterator(["{$drive}:\\dir\\root.txt", "{$drive}:\\dir\\nested.txt", "{$drive}:\\dir\\kept.txt"]);
            $this->assertIterator(["{$drive}:\\dir\\kept.txt"], new VcsIgnoredFilterIterator($inner, "{$drive}:\\dir"));
        } finally {
            exec("subst {$drive}: /D");
        }
    }

    public function testAcceptWithSymlinkedBaseDirectory()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('symlinks are not supported on Windows');
        }

        mkdir("{$this->tmpDir}/a");
        touch("{$this->tmpDir}/a/file.txt");
        touch("{$this->tmpDir}/b.txt");
        file_put_contents("{$this->tmpDir}/.gitignore", "a/\n");

        $link = \dirname($this->tmpDir).'/symfony_finder_vcs_link';
        symlink($this->tmpDir, $link);

        try {
            $inner = new InnerNameIterator(["{$link}/a/file.txt", "{$link}/b.txt"]);

            $iterator = new VcsIgnoredFilterIterator($inner, $link);

            $this->assertIterator(["{$link}/b.txt"], $iterator);
        } finally {
            unlink($link);
        }
    }

    public function testIgnoreGitInfoExclude()
    {
        mkdir($this->tmpDir.'/.git/info', 0o777, true);
        file_put_contents($this->tmpDir.'/.git/info/exclude', "excluded.txt\n");
        touch($this->tmpDir.'/excluded.txt');
        touch($this->tmpDir.'/visible.txt');

        $finder = Finder::create()
            ->files()
            ->in($this->tmpDir)
            ->ignoreVCSIgnored(true);

        $this->assertIterator($this->toAbsolute(['visible.txt']), $finder->getIterator());
    }

    public function testGitignoreRulesTakePrecedenceOverGitInfoExclude()
    {
        mkdir($this->tmpDir.'/.git/info', 0o777, true);
        file_put_contents($this->tmpDir.'/.git/info/exclude', "excluded.txt\n");
        file_put_contents($this->tmpDir.'/.gitignore', "!excluded.txt\n");
        touch($this->tmpDir.'/excluded.txt');
        touch($this->tmpDir.'/visible.txt');

        $finder = Finder::create()
            ->files()
            ->in($this->tmpDir)
            ->ignoreVCSIgnored(true);

        $this->assertIterator($this->toAbsolute(['excluded.txt', 'visible.txt']), $finder->getIterator());
    }

    public function testGitignoreRulesCanOverrideNegatedGitInfoExcludeRules()
    {
        mkdir($this->tmpDir.'/.git/info', 0o777, true);
        file_put_contents($this->tmpDir.'/.git/info/exclude', "!excluded.txt\n");
        file_put_contents($this->tmpDir.'/.gitignore', "excluded.txt\n");
        touch($this->tmpDir.'/excluded.txt');
        touch($this->tmpDir.'/visible.txt');

        $finder = Finder::create()
            ->files()
            ->in($this->tmpDir)
            ->ignoreVCSIgnored(true);

        $this->assertIterator($this->toAbsolute(['visible.txt']), $finder->getIterator());
    }

    public function testGitInfoExcludePatternsAreRelativeToRepositoryRoot()
    {
        mkdir($this->tmpDir.'/.git/info', 0o777, true);
        mkdir($this->tmpDir.'/nested');
        file_put_contents($this->tmpDir.'/.git/info/exclude', "nested/excluded.txt\n");
        touch($this->tmpDir.'/nested/excluded.txt');
        touch($this->tmpDir.'/nested/visible.txt');
        touch($this->tmpDir.'/visible.txt');

        $finder = Finder::create()
            ->files()
            ->in($this->tmpDir)
            ->ignoreVCSIgnored(true);

        $this->assertIterator($this->toAbsolute(['nested/visible.txt', 'visible.txt']), $finder->getIterator());
    }

    public function testGitInfoExcludeLastMatchingRuleWins()
    {
        mkdir($this->tmpDir.'/.git/info', 0o777, true);
        file_put_contents($this->tmpDir.'/.git/info/exclude', "*.txt\n!visible.txt\nvisible.txt\n");
        touch($this->tmpDir.'/excluded.txt');
        touch($this->tmpDir.'/visible.txt');
        touch($this->tmpDir.'/other.log');

        $finder = Finder::create()
            ->files()
            ->in($this->tmpDir)
            ->ignoreVCSIgnored(true);

        $this->assertIterator($this->toAbsolute(['other.log']), $finder->getIterator());
    }

    public function testGitInfoExcludeDirectoryPatternsAreAppliedToContents()
    {
        mkdir($this->tmpDir.'/.git/info', 0o777, true);
        mkdir($this->tmpDir.'/build');
        file_put_contents($this->tmpDir.'/.git/info/exclude', "build/\n");
        touch($this->tmpDir.'/build/generated.php');
        touch($this->tmpDir.'/build.txt');
        touch($this->tmpDir.'/visible.txt');

        $finder = Finder::create()
            ->files()
            ->in($this->tmpDir)
            ->ignoreVCSIgnored(true);

        $this->assertIterator($this->toAbsolute(['build.txt', 'visible.txt']), $finder->getIterator());
    }

    public function testNestedGitignoreRulesTakePrecedenceOverGitInfoExclude()
    {
        mkdir($this->tmpDir.'/.git/info', 0o777, true);
        mkdir($this->tmpDir.'/nested');
        file_put_contents($this->tmpDir.'/.git/info/exclude', "nested/excluded.txt\n");
        file_put_contents($this->tmpDir.'/nested/.gitignore', "!excluded.txt\n");
        touch($this->tmpDir.'/nested/excluded.txt');
        touch($this->tmpDir.'/nested/visible.txt');

        $finder = Finder::create()
            ->files()
            ->in($this->tmpDir)
            ->ignoreVCSIgnored(true);

        $this->assertIterator($this->toAbsolute(['nested/excluded.txt', 'nested/visible.txt']), $finder->getIterator());
    }

    public function testGitInfoExcludeSupportsWorktrees()
    {
        mkdir($this->tmpDir.'/.git-data/worktrees/main', 0o777, true);
        mkdir($this->tmpDir.'/.git-data/info', 0o777, true);
        file_put_contents($this->tmpDir.'/.git', "gitdir: .git-data/worktrees/main\n");
        file_put_contents($this->tmpDir.'/.git-data/worktrees/main/commondir', "../..\n");
        file_put_contents($this->tmpDir.'/.git-data/info/exclude', "excluded.txt\n");
        touch($this->tmpDir.'/excluded.txt');
        touch($this->tmpDir.'/visible.txt');

        $finder = Finder::create()
            ->files()
            ->in($this->tmpDir)
            ->ignoreVCSIgnored(true);

        $this->assertIterator($this->toAbsolute(['visible.txt']), $finder->getIterator());
    }

    public function testGitInfoExcludeIsAppliedWhenFinderStartsInSubdirectory()
    {
        mkdir($this->tmpDir.'/.git/info', 0o777, true);
        mkdir($this->tmpDir.'/nested');
        file_put_contents($this->tmpDir.'/.git/info/exclude', "nested/excluded.txt\n");
        touch($this->tmpDir.'/nested/excluded.txt');
        touch($this->tmpDir.'/nested/visible.txt');

        $finder = Finder::create()
            ->files()
            ->in($this->tmpDir.'/nested')
            ->ignoreVCSIgnored(true);

        $this->assertIterator($this->toAbsolute(['nested/visible.txt']), $finder->getIterator());
    }

    public function testGitInfoExcludeSupportsSubmodules()
    {
        $gitDir = $this->tmpDir.'_git';
        mkdir($gitDir.'/modules/submodule/info', 0o777, true);
        file_put_contents($this->tmpDir.'/.git', 'gitdir: '.$gitDir."/modules/submodule\n");
        file_put_contents($gitDir.'/modules/submodule/info/exclude', "excluded.txt\n");
        touch($this->tmpDir.'/excluded.txt');
        touch($this->tmpDir.'/visible.txt');

        try {
            $finder = Finder::create()
                ->files()
                ->in($this->tmpDir)
                ->ignoreVCSIgnored(true);

            $this->assertIterator($this->toAbsolute(['visible.txt']), $finder->getIterator());
        } finally {
            $this->removeDirectory($gitDir);
        }
    }

    public function testGitInfoExcludeIsNotMatchedAgainstSymlinkTargetsOutsideTheRepository()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('symlinks are not supported on Windows');
        }

        $outsideDir = \dirname($this->tmpDir).'/symfony_finder_vcs_outside';
        mkdir($outsideDir);
        touch($outsideDir.'/target.txt');
        mkdir($this->tmpDir.'/.git/info', 0o777, true);
        file_put_contents($this->tmpDir.'/.git/info/exclude', "target.txt\n");
        symlink($outsideDir.'/target.txt', $this->tmpDir.'/link.txt');
        touch($this->tmpDir.'/target.txt');

        try {
            $finder = Finder::create()
                ->files()
                ->in($this->tmpDir)
                ->ignoreVCSIgnored(true);

            $this->assertIterator($this->toAbsolute(['link.txt']), $finder->getIterator());
        } finally {
            unlink($this->tmpDir.'/link.txt');
            $this->removeDirectory($outsideDir);
        }
    }

    #[RequiresPhpExtension('phar')]
    public function testStreamWrapper()
    {
        $archive = new \PharData($this->tmpDir.'/archive.tar');
        $archive['.gitignore'] = "a.txt\n";
        $archive['a.txt'] = 'a';
        $archive['b.txt'] = 'b';
        $archive['nested/.gitignore'] = "b.txt\n";
        $archive['nested/a.txt'] = 'a';
        $archive['nested/b.txt'] = 'b';
        $archive['nested/c.txt'] = 'c';
        unset($archive);

        mkdir($this->tmpDir.'/repository/.git', 0o777, true);
        $workingDir = getcwd();
        chdir($this->tmpDir.'/repository');

        try {
            $finder = Finder::create()
                ->files()
                ->in('phar://'.$this->tmpDir.'/archive.tar')
                ->ignoreVCSIgnored(true)
                ->sortByName();

            $this->assertSame(['b.txt', 'nested'.\DIRECTORY_SEPARATOR.'c.txt'], \array_map(static fn ($file) => $file->getRelativePathname(), iterator_to_array($finder, false)));
        } finally {
            chdir($workingDir);
        }
    }

    public function testAcceptMatchesSymlinksAgainstTheirOwnPath()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('symlinks are not supported on Windows');
        }

        file_put_contents("{$this->tmpDir}/.gitignore", "/build/\n/vendor/\n/dir-link/\n*.lnk\n");
        mkdir("{$this->tmpDir}/build");
        mkdir("{$this->tmpDir}/src");
        mkdir("{$this->tmpDir}/vendor");
        touch("{$this->tmpDir}/build/generated.php");
        touch("{$this->tmpDir}/src/app.php");
        symlink('../src/app.php', "{$this->tmpDir}/build/app.php");
        symlink('../build/generated.php', "{$this->tmpDir}/src/generated.php");
        symlink('../build', "{$this->tmpDir}/src/build");
        symlink(__DIR__, "{$this->tmpDir}/vendor/outside");
        symlink('src', "{$this->tmpDir}/dir-link");
        symlink('src/app.php', "{$this->tmpDir}/app.lnk");

        $inner = new InnerNameIterator($this->toAbsolute([
            'build/app.php',
            'src/generated.php',
            'src/build',
            'src/build/generated.php',
            'vendor/outside',
            'vendor/outside/InnerNameIterator.php',
            'dir-link',
            'dir-link/app.php',
            'app.lnk',
        ]));

        $iterator = new VcsIgnoredFilterIterator($inner, $this->tmpDir);

        $this->assertIterator($this->toAbsolute([
            'src/generated.php',
            'src/build',
            'src/build/generated.php',
            'dir-link',
            'dir-link/app.php',
        ]), $iterator);
    }

    public function testFinderDoesNotTraverseIgnoredDirectories()
    {
        mkdir($this->tmpDir.'/.git');
        mkdir($this->tmpDir.'/node_modules/package', 0o777, true);
        file_put_contents($this->tmpDir.'/.gitignore', "/node_modules/\n");
        touch($this->tmpDir.'/node_modules/package/index.js');
        touch($this->tmpDir.'/visible.txt');

        $visited = [];
        $finder = Finder::create()
            ->files()
            ->in($this->tmpDir)
            ->ignoreVCSIgnored(true)
            ->filter(static function (\SplFileInfo $file) use (&$visited): bool {
                $visited[] = str_replace('\\', '/', $file->getRelativePathname());

                return true;
            });

        $this->assertIterator($this->toAbsolute(['visible.txt']), $finder->getIterator());
        sort($visited);
        $this->assertSame(['.gitignore', 'visible.txt'], $visited);
    }

    public function testFinderIteratorIsFreedOnUnset()
    {
        mkdir($this->tmpDir.'/.git');
        touch($this->tmpDir.'/visible.txt');

        $iterator = Finder::create()->files()->in($this->tmpDir)->ignoreVCSIgnored(true)->getIterator();
        $this->assertIterator($this->toAbsolute(['visible.txt']), $iterator);

        $reference = \WeakReference::create($iterator);
        unset($iterator);

        $this->assertNull($reference->get());
    }

    private function toAbsolute(array $files): array
    {
        foreach ($files as &$path) {
            $path = "{$this->tmpDir}/{$path}";
        }

        return $files;
    }

    private function removeDirectory(string $dir): void
    {
        foreach ((new Finder())->in($dir)->ignoreDotFiles(false)->ignoreVCS(false)->depth('< 1') as $file) {
            if ($file->isLink() || !$file->isDir()) {
                unlink($file->getPathname());
            } else {
                $this->removeDirectory($file->getRealPath());
            }
        }

        rmdir($dir);
    }
}
