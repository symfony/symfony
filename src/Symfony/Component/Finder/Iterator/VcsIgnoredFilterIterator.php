<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Finder\Iterator;

use Symfony\Component\Finder\Gitignore;

/**
 * @extends \FilterIterator<string, \SplFileInfo>
 */
final class VcsIgnoredFilterIterator extends \FilterIterator
{
    private readonly string $searchDir;
    private readonly string $realSearchDir;
    private string $baseDir;
    private ?string $gitInfoExcludeFile = null;

    /**
     * @var array<string, list<array{0: string, 1: bool, 2: bool}>|null>
     */
    private array $gitignoreFilesCache = [];

    /**
     * @var array<string, bool>
     */
    private array $ignoredPathsCache = [];

    /**
     * @param \Iterator<string, \SplFileInfo> $iterator
     */
    public function __construct(\Iterator $iterator, string $baseDir)
    {
        $this->searchDir = rtrim($this->normalizePath($baseDir), '/').'/';
        // realpath() does not resolve stream wrapper URLs, to which the Finder adds a trailing slash
        $this->baseDir = $this->normalizePath(realpath($baseDir) ?: rtrim($baseDir, '/'));
        $this->realSearchDir = rtrim($this->baseDir, '/').'/';

        foreach ([$this->baseDir, ...$this->parentDirectoriesUpwards($this->baseDir)] as $directory) {
            if (@file_exists("{$directory}/.git")) {
                $this->baseDir = $directory;
                $this->gitInfoExcludeFile = $this->getGitInfoExcludePath();
                break;
            }
        }

        parent::__construct($iterator);
    }

    public function accept(): bool
    {
        return $this->acceptFile($this->current());
    }

    /**
     * @internal
     */
    public function acceptFile(\SplFileInfo $file): bool
    {
        $path = $this->normalizePath($file->getPathname());

        // git matches a symlink by its own path, so only the search directory is resolved
        if (str_starts_with($path, $this->searchDir)) {
            $path = $this->realSearchDir.substr($path, \strlen($this->searchDir));
        }

        return !$this->isIgnored($path);
    }

    private function isIgnored(string $path): bool
    {
        if (isset($this->ignoredPathsCache[$path])) {
            return $this->ignoredPathsCache[$path];
        }

        $parent = $this->normalizePath(\dirname($path));

        // Paths inside an ignored directory cannot be re-included.
        if ($parent !== $path && $parent !== $this->baseDir && str_starts_with($parent, $this->baseDir) && $this->isIgnored($parent)) {
            return $this->ignoredPathsCache[$path] = true;
        }

        $isDir = null;
        for ($directory = $parent, $previous = $path; $directory !== $previous && str_starts_with($directory, $this->baseDir); $previous = $directory, $directory = $this->normalizePath(\dirname($directory))) {
            $rules = $this->readGitignoreFile($directory.'/.gitignore');
            if (null !== $rules && null !== $ignored = $this->matchRules($rules, $path, $directory, $isDir)) {
                return $this->ignoredPathsCache[$path] = $ignored;
            }

            // The root .gitignore takes precedence over the repository exclude file.
            if ($directory === $this->baseDir && null !== $this->gitInfoExcludeFile) {
                $rules = $this->readGitignoreFile($this->gitInfoExcludeFile);
                if (null !== $rules && null !== $ignored = $this->matchRules($rules, $path, $directory, $isDir)) {
                    return $this->ignoredPathsCache[$path] = $ignored;
                }
            }
        }

        return $this->ignoredPathsCache[$path] = false;
    }

    /**
     * @param list<array{0: string, 1: bool, 2: bool}> $rules
     */
    private function matchRules(array $rules, string $path, string $directory, ?bool &$isDir): ?bool
    {
        $relativePath = substr($path, \strlen(rtrim($directory, '/')) + 1);

        foreach ($rules as [$regex, $isNegated, $isDirOnly]) {
            if ((!$isDirOnly || ($isDir ??= !is_link($path) && is_dir($path))) && preg_match($regex, $relativePath, $matches) && $matches[0] === $relativePath) {
                return !$isNegated;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function parentDirectoriesUpwards(string $from): array
    {
        $parentDirectories = [];

        $parentDirectory = $from;

        while (true) {
            $newParentDirectory = $this->normalizePath(\dirname($parentDirectory));

            // dirname('/') = '/', dirname('scheme:') = '.'
            if ($newParentDirectory === $parentDirectory || '.' === $newParentDirectory) {
                break;
            }

            $parentDirectories[] = $parentDirectory = $newParentDirectory;
        }

        return $parentDirectories;
    }

    private function getGitInfoExcludePath(): ?string
    {
        $gitDir = "{$this->baseDir}/.git";

        // worktrees and submodules have a .git file that points to their git directory, which can be outside of open_basedir
        if (!is_dir($gitDir)) {
            if (!preg_match('~^gitdir:\s*(.+)~i', (string) @file_get_contents($gitDir), $matches)) {
                return null;
            }

            $gitDir = $this->resolveGitPath(trim($matches[1]), $this->baseDir);

            // the git directory of a worktree points to the common directory, where the exclude file is
            if (false !== $commonDir = @file_get_contents("{$gitDir}/commondir")) {
                $gitDir = $this->resolveGitPath(trim($commonDir), $gitDir);
            }
        }

        return @is_file("{$gitDir}/info/exclude") ? "{$gitDir}/info/exclude" : null;
    }

    private function resolveGitPath(string $path, string $from): string
    {
        return preg_match('~^(?:[a-zA-Z]:)?[/\\\\]~', $path) ? $path : "{$from}/{$path}";
    }

    /**
     * Returns the rules of a .gitignore file, last one first, as [regex, isNegated, isDirOnly] tuples.
     *
     * @return list<array{0: string, 1: bool, 2: bool}>|null
     */
    private function readGitignoreFile(string $path): ?array
    {
        if (\array_key_exists($path, $this->gitignoreFilesCache)) {
            return $this->gitignoreFilesCache[$path];
        }

        if (!file_exists($path)) {
            return $this->gitignoreFilesCache[$path] = null;
        }

        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException("The \"ignoreVCSIgnored\" option cannot be used by the Finder as the \"{$path}\" file is not readable.");
        }

        $rules = [];

        // git skips a UTF-8 BOM at the start of the file
        foreach (preg_split('~^\xEF\xBB\xBF|\r\n?|\n~', file_get_contents($path)) as $line) {
            // only a line starting with "#" is a comment, and only trailing spaces are stripped
            if (str_starts_with($line, '#')) {
                continue;
            }

            $line = preg_replace('~(?<!\\\\) +$~', '', $line);

            if ($isNegated = str_starts_with($line, '!')) {
                $line = substr($line, 1);
            }

            if ($isDirOnly = str_ends_with($line, '/')) {
                $line = substr($line, 0, -1);
            }

            if ('' === $line) {
                continue;
            }

            if (str_starts_with($line, '#') || str_starts_with($line, "\xEF\xBB\xBF")) {
                // the leading "!" and BOM are already stripped, so a "#" or a BOM here starts a pattern
                $line = '\\'.$line;
            }

            $rules[] = [Gitignore::toRegex($line), $isNegated, $isDirOnly];
        }

        return $this->gitignoreFilesCache[$path] = array_reverse($rules);
    }

    private function normalizePath(string $path): string
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            return str_replace('\\', '/', $path);
        }

        return $path;
    }
}
