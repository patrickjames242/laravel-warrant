<?php

namespace Warrant\LanguageServer\Features;

use Warrant\LanguageServer\Documents\Document;

/**
 * What may come next in an import path being typed: at its start, the three
 * ways a path begins and every alias; after a `/`, the directories and rule
 * files in the directory written so far.
 */
final class ImportPathCompletion
{
    private const KIND_MODULE = 9;
    private const KIND_FILE = 17;
    private const KIND_FOLDER = 19;

    /**
     * The completions for $import, each replacing what is typed after its last
     * `/`.
     *
     * @return list<array<string, mixed>> LSP `CompletionItem` objects.
     */
    public static function of(ImportPathAt $import, Document $document): array
    {
        $slash = strrpos($import->typed, '/');
        $directory = $slash === false ? '' : substr($import->typed, 0, $slash + 1);
        $range = $document->rangeOf($import->start + strlen($directory), $import->start + strlen($import->typed));

        $items = $directory === '' ? self::starts($import) : self::inDirectory($import, $directory);

        return array_map(
            static fn (array $item): array => [
                'label' => $item[0],
                'kind' => $item[1],
                'detail' => $item[2],
                'textEdit' => ['range' => $range, 'newText' => $item[0]],
            ],
            $items,
        );
    }

    /**
     * The ways a path begins: relative, from the base path, or an alias.
     *
     * @return list<array{0: string, 1: int, 2: string}>
     */
    private static function starts(ImportPathAt $import): array
    {
        $items = [
            ['./', self::KIND_FOLDER, 'beside this file'],
            ['../', self::KIND_FOLDER, 'above this file'],
            ['/', self::KIND_FOLDER, 'from the base path'],
        ];

        foreach ($import->settings->aliases as $alias => $target) {
            $items[] = [is_dir($target) ? $alias.'/' : $alias, self::KIND_MODULE, $target];
        }

        return $items;
    }

    /**
     * The directories and rule files in the directory $written names: each
     * directory with its `/`, each rule file without its `.warrant`.
     *
     * @param string $written The path up to and including its last `/`.
     * @return list<array{0: string, 1: int, 2: string}>
     */
    private static function inDirectory(ImportPathAt $import, string $written): array
    {
        $directory = self::directoryOf($import, $written);

        if ($directory === null || ! is_dir($directory)) {
            return [];
        }

        $items = [];

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }

            if (is_dir($directory.'/'.$entry)) {
                $items[] = [$entry.'/', self::KIND_FOLDER, 'directory'];
            } elseif (str_ends_with($entry, '.warrant')) {
                $items[] = [substr($entry, 0, -strlen('.warrant')), self::KIND_FILE, $entry];
            }
        }

        return $items;
    }

    /**
     * The directory $written names, by the same rules the path resolves by.
     */
    private static function directoryOf(ImportPathAt $import, string $written): ?string
    {
        if (str_starts_with($written, './') || str_starts_with($written, '../')) {
            return dirname($import->fromFile).'/'.$written;
        }

        if (str_starts_with($written, '/')) {
            return rtrim($import->settings->basePath, '/').$written;
        }

        $matched = null;

        foreach (array_keys($import->settings->aliases) as $alias) {
            if (str_starts_with($written, $alias.'/') && strlen($alias) > strlen($matched ?? '')) {
                $matched = $alias;
            }
        }

        return $matched === null ? null : $import->settings->aliases[$matched].substr($written, strlen($matched));
    }
}
