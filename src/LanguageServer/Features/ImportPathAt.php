<?php

namespace Warrant\LanguageServer\Features;

use Warrant\DSL\Imports\UnresolvedImportException;
use Warrant\LanguageServer\Documents\Document;
use Warrant\LanguageServer\Vocabulary\ImportSettings;
use Warrant\LanguageServer\Workspace;

/**
 * The import path a cursor is in: the path an `@import` writes in rule text,
 * quoted or not, or the string a `warrant_import()` call in PHP passes.
 *
 * It is read from the cursor's line rather than from a parsed tree, so a path
 * still being typed, which may not parse yet, is found all the same. An
 * `@import` in a PHP file counts only where the cursor is in rule text.
 */
final readonly class ImportPathAt
{
    /**
     * @param string $path The whole path as written so far, without quotes.
     * @param string $typed The part of it before the cursor.
     * @param int $start Byte offset in the document where the path starts.
     * @param int $end Byte offset in the document just past where it ends.
     * @param string $fromFile The file the path is written in, which a
     *   relative path is relative to.
     * @param ImportSettings $settings How the project's imports find their files.
     */
    private function __construct(
        public string $path,
        public string $typed,
        public int $start,
        public int $end,
        public string $fromFile,
        public ImportSettings $settings,
    ) {
    }

    /**
     * The import path at $position, or null when the cursor is in none or the
     * project's import settings are not known.
     *
     * @param array{line?: int, character?: int} $position An LSP position.
     */
    public static function at(Workspace $workspace, Document $document, array $position): ?self
    {
        $settings = $workspace->importSettings();

        if ($settings === null) {
            return null;
        }

        $cursor = $document->offsetAt($position);
        $lineStart = $document->offsetAt(['line' => $position['line'] ?? 0, 'character' => 0]);
        $lineEnd = strpos($document->text, "\n", $lineStart);
        $line = substr($document->text, $lineStart, ($lineEnd === false ? strlen($document->text) : $lineEnd) - $lineStart);
        $isPhp = strtolower(pathinfo($document->path, PATHINFO_EXTENSION)) === 'php';
        $inRuleText = ! $isPhp || Document::fragmentAt($workspace->analyze($document), $cursor) !== null;

        foreach (self::pathsOn($line, $isPhp, $inRuleText) as [$start, $end]) {
            if ($lineStart + $start <= $cursor && $cursor <= $lineStart + $end) {
                return new self(
                    substr($line, $start, $end - $start),
                    substr($line, $start, $cursor - $lineStart - $start),
                    $lineStart + $start,
                    $lineStart + $end,
                    $document->path,
                    $settings,
                );
            }
        }

        return null;
    }

    /**
     * The real paths of the rule files the path names.
     *
     * @return list<string>
     *
     * @throws UnresolvedImportException When it names none.
     */
    public function files(): array
    {
        return $this->settings->resolver()->resolve($this->path, $this->fromFile);
    }

    /**
     * Where each import path on $line is, as byte offsets into the line of its
     * first character and just past its last, quotes left out. A binding is no
     * path, and is left out.
     *
     * @param bool $isPhp Whether the line is PHP, where `warrant_import()` is read.
     * @param bool $inRuleText Whether the line is rule text, where `@import` is read.
     * @return list<array{0: int, 1: int}>
     */
    private static function pathsOn(string $line, bool $isPhp, bool $inRuleText): array
    {
        $found = [];

        if ($inRuleText && preg_match_all('/@import\b[ \t]*/', $line, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as [$directive, $at]) {
                $start = $at + strlen($directive);
                $first = $line[$start] ?? '';

                if ($first === ':') {
                    continue;
                }

                if ($first === "'" || $first === '"') {
                    $close = strpos($line, $first, $start + 1);
                    $found[] = [$start + 1, $close === false ? strlen($line) : $close];

                    continue;
                }

                $run = strcspn($line, "#}\r", $start);
                $found[] = [$start, $start + strlen(rtrim(substr($line, $start, $run), " \t"))];
            }
        }

        if ($isPhp && preg_match_all('/\bwarrant_import\(\s*(?:path\s*:\s*)?([\'"])/', $line, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[1] as [$quote, $at]) {
                $close = strpos($line, $quote, $at + 1);
                $found[] = [$at + 1, $close === false ? strlen($line) : $close];
            }
        }

        return $found;
    }
}
