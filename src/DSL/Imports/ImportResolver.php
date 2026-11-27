<?php

namespace Warrant\DSL\Imports;

use InvalidArgumentException;
use Warrant\DSL\Parsing\DiagnosticCode;

/**
 * Turns an import path, as an `@import` writes it, into the rule files it
 * names. It reads no rule text.
 *
 * The first character of a path says how it resolves, and no form is tried
 * after another:
 *
 *   - `./x`, `../x`   against the directory of the file the importing text
 *                     belongs to;
 *   - `/x`            against the base path;
 *   - anything else   through an alias, and only an alias.
 *
 * A path is never a filesystem path, so rule text reads the same on any
 * machine. `.warrant` may be left off. A path naming a directory brings in the
 * files the {@see IDirectoryImporter} gives for it.
 *
 * It also holds the {@see IImportMiddleware} every file it finds is passed
 * through, being what the application configures its imports with.
 */
final class ImportResolver
{
    /** @var array<string, string> Each alias, and the file or directory it stands for. */
    private array $aliases = [];

    /**
     * @param string $basePath What a path starting with `/` is relative to.
     * @param array<string, string> $aliases Each alias, and the file or
     *   directory it stands for.
     * @param list<IImportMiddleware> $middleware What every imported file passes
     *   through, in order.
     */
    public function __construct(
        private readonly string $basePath,
        array $aliases,
        private readonly IDirectoryImporter $directoryImporter,
        private readonly array $middleware = [],
    ) {
        foreach ($aliases as $alias => $path) {
            $this->alias($alias, $path);
        }
    }

    /**
     * Let $alias stand for the file or directory at $path. An alias starts with
     * none of `.`, `/` and `:`, which start a relative path, a path from the base
     * path and a binding.
     */
    public function alias(string $alias, string $path): void
    {
        if ($alias === '' || in_array($alias[0], ['.', '/', ':'], true)) {
            throw new InvalidArgumentException(sprintf(
                'An import alias starts with none of . / and :, which start a relative path, a path from the base path and a binding; got [%s].',
                $alias,
            ));
        }

        $this->aliases[$alias] = rtrim($path, '/\\');
    }

    /**
     * What a path starting with `/` is relative to.
     */
    public function basePath(): string
    {
        return $this->basePath;
    }

    /**
     * Each alias, and the file or directory it stands for.
     *
     * @return array<string, string>
     */
    public function aliases(): array
    {
        return $this->aliases;
    }

    /**
     * What an import of a directory brings in.
     */
    public function directoryImporter(): IDirectoryImporter
    {
        return $this->directoryImporter;
    }

    /**
     * What every imported file passes through, in order.
     *
     * @return list<IImportMiddleware>
     */
    public function middleware(): array
    {
        return $this->middleware;
    }

    /**
     * The real paths of the rule files $path names, in the order they are
     * imported.
     *
     * @param string $path The path as the import writes it.
     * @param string|null $fromFile The file the importing text belongs to, which
     *   a relative path is relative to; null when it belongs to none.
     * @return list<string>
     *
     * @throws UnresolvedImportException When $path names no rule file.
     */
    public function resolve(string $path, ?string $fromFile): array
    {
        if (str_contains($path, '\\') || preg_match('/^[A-Za-z]:/', $path) === 1) {
            throw new UnresolvedImportException(DiagnosticCode::ImportPathNotPortable, sprintf(
                'The import [%s] is written for one kind of machine. Separate its parts with /, and start it with ./ or ../, with / for the base path, or with an alias.',
                $path,
            ));
        }

        return $this->filesAt(self::normalized($this->located($path, $fromFile)), $path);
    }

    /**
     * Where $path points, before any file is looked for there.
     */
    private function located(string $path, ?string $fromFile): string
    {
        if ($path === '.' || $path === '..' || str_starts_with($path, './') || str_starts_with($path, '../')) {
            if ($fromFile === null) {
                throw new UnresolvedImportException(DiagnosticCode::RelativeImportWithoutFile, sprintf(
                    'The import [%s] is relative, but the text it is in belongs to no file. Import from the base path with a leading /, or through an alias.',
                    $path,
                ));
            }

            return dirname($fromFile).'/'.$path;
        }

        if (str_starts_with($path, '/')) {
            return rtrim($this->basePath, '/\\').$path;
        }

        return $this->throughAlias($path);
    }

    /**
     * Where $path points through the longest alias it starts with. A file alias
     * matches only the path written exactly; a directory alias matches the path
     * written exactly or followed by `/`.
     */
    private function throughAlias(string $path): string
    {
        $matched = null;

        foreach ($this->aliases as $alias => $target) {
            $matches = $path === $alias
                || (str_starts_with($path, $alias.'/') && ! self::namesFile($target));

            if ($matches && strlen($alias) > strlen($matched ?? '')) {
                $matched = $alias;
            }
        }

        if ($matched === null) {
            throw new UnresolvedImportException(DiagnosticCode::UnknownImportAlias, sprintf(
                'No import alias matches [%s]%s. A path from the base path starts with /, and a relative one with ./ or ../.',
                $path,
                $this->aliases === [] ? ', and none is set' : '; the aliases are '.implode(', ', array_keys($this->aliases)),
            ));
        }

        return $this->aliases[$matched].substr($path, strlen($matched));
    }

    /**
     * The rule files at $located, which the import wrote as $written.
     *
     * @return list<string>
     */
    private function filesAt(string $located, string $written): array
    {
        if (str_ends_with($located, '.warrant')) {
            if (is_file($located)) {
                return [(string) realpath($located)];
            }

            throw new UnresolvedImportException(DiagnosticCode::ImportPathUnresolved, sprintf(
                'The import [%s] names no rule file: there is no [%s].',
                $written,
                $located,
            ));
        }

        if (is_file($located.'.warrant')) {
            return [(string) realpath($located.'.warrant')];
        }

        if (is_dir($located)) {
            $files = $this->directoryImporter->filesIn((string) realpath($located));

            if ($files === []) {
                throw new UnresolvedImportException(DiagnosticCode::ImportDirectoryWithoutIndex, sprintf(
                    $this->directoryImporter instanceof IndexFileImporter
                        ? 'The import [%s] names the directory [%s], which has no index.warrant.'
                        : 'The import [%s] names the directory [%s], in which the directory importer finds no rule file.',
                    $written,
                    $located,
                ));
            }

            return array_values(array_map(static fn (string $file): string => realpath($file) ?: $file, $files));
        }

        throw new UnresolvedImportException(DiagnosticCode::ImportPathUnresolved, sprintf(
            'The import [%s] names no rule file: there is no [%s.warrant] and no directory [%s].',
            $written,
            $located,
            $located,
        ));
    }

    /**
     * Whether an alias's $target is a file, so the alias names only it.
     */
    private static function namesFile(string $target): bool
    {
        return str_ends_with($target, '.warrant') || is_file($target) || is_file($target.'.warrant');
    }

    /**
     * $path with its `.` and `..` parts worked out, so a message names the place
     * plainly. A `..` past the start of a relative path is kept.
     */
    private static function normalized(string $path): string
    {
        $parts = [];

        foreach (explode('/', str_replace('\\', '/', $path)) as $index => $part) {
            if ($part === '.' || ($part === '' && $index > 0)) {
                continue;
            }

            if ($part === '..' && $parts !== [] && end($parts) !== '..' && end($parts) !== '') {
                array_pop($parts);

                continue;
            }

            $parts[] = $part;
        }

        return implode('/', $parts);
    }
}
