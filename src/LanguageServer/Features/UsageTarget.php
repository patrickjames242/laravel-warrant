<?php

namespace Warrant\LanguageServer\Features;

use Warrant\LanguageServer\Declarations\PhpDeclarationSites;
use Warrant\LanguageServer\Declarations\PhpSite;
use Warrant\LanguageServer\Documents\Document;
use Warrant\LanguageServer\Documents\Uri;
use Warrant\LanguageServer\Workspace;

/**
 * What a position is on, for the editor's standard requests about usages:
 * something PHP declares, with where rule text uses it, or a name no PHP
 * declares, a context key or a frame name, with every place it is written.
 *
 * Exactly one of $usages and $occurrences is set.
 */
final readonly class UsageTarget
{
    /**
     * @param array{kind: string, name: string, uri: string, member: string}|null $declaration
     *   What declares it, for something PHP declares.
     * @param array{kind: string, name: string, usages: list<array{uri: string, range: array<string, mixed>}>, taken: list<string>}|null $usages
     *   Where rule text uses it, for something PHP declares, as {@see Usages::of()} gives it.
     * @param array{kind: string, name: string, occurrences: list<array{uri: string, range: array<string, mixed>}>}|null $occurrences
     *   Every place it is written, for a context key or a frame name, as
     *   {@see Occurrences::at()} gives it.
     * @param array{start: array{line: int, character: int}, end: array{line: int, character: int}} $range
     *   The name at the position.
     */
    public function __construct(
        public ?array $declaration,
        public ?array $usages,
        public ?array $occurrences,
        public array $range,
    ) {
    }

    /**
     * What $position in $document is on, or null when it is on nothing whose
     * usages the server knows.
     *
     * @param Workspace $workspace What the server knows.
     * @param Document $document An open document.
     * @param array{line?: int, character?: int} $position An LSP position.
     * @param bool $withPhpNames Whether a method's, constant's or class's own
     *   name in PHP stands for what it declares. A rename leaves those to PHP.
     */
    public static function at(Workspace $workspace, Document $document, array $position, bool $withPhpNames): ?self
    {
        $site = str_ends_with($document->path, '.php') ? PhpDeclarationSites::at($document->text, $document->offsetAt($position)) : null;

        if ($site !== null) {
            if ($site->kind->isPhpName() && ! $withPhpNames) {
                return null;
            }

            $usages = Usages::of($workspace, $document->path, $site->member);

            if ($usages !== null && ($site->kind->isPhpName() || $usages['name'] === $site->text)) {
                return new self(
                    ['kind' => $usages['kind'], 'name' => $usages['name'], 'uri' => $document->uri, 'member' => $site->member],
                    $usages,
                    null,
                    $document->rangeOf($site->start, $site->end),
                );
            }

            if ($site->kind->isPhpName()) {
                return null;
            }
        }

        $declaration = Usages::declarationAt($workspace, $document, $position);

        if ($declaration !== null) {
            $path = Uri::toPath($declaration['uri']);
            $usages = $path === null ? null : Usages::of($workspace, $path, $declaration['member']);

            return $usages === null ? null : new self($declaration, $usages, null, self::rangeAt($document, $position, $usages['usages']));
        }

        $occurrences = Occurrences::at($workspace, $document, $position);

        return $occurrences === null ? null : new self(null, null, $occurrences, self::rangeAt($document, $position, $occurrences['occurrences']));
    }

    /** The name it is on, as written in rule text or in PHP. */
    public function name(): string
    {
        return $this->usages['name'] ?? $this->occurrences['name'] ?? '';
    }

    /** What it is: `condition`, `template`, `row relation`, `user relation`, `ability`, `constant`, `schema`, `context` or `frame`. */
    public function kind(): string
    {
        return $this->usages['kind'] ?? $this->occurrences['kind'] ?? '';
    }

    /**
     * Every place rule text uses or writes it.
     *
     * @return list<array{uri: string, range: array<string, mixed>}>
     */
    public function locations(): array
    {
        return $this->usages['usages'] ?? $this->occurrences['occurrences'] ?? [];
    }

    /**
     * Where PHP writes the name of what declares it, or null for a name no PHP
     * declares, or a declaration not found in its file.
     *
     * @param Workspace $workspace What the server knows.
     * @return array{0: Document, 1: PhpSite}|null
     */
    public function declarationSite(Workspace $workspace): ?array
    {
        if ($this->declaration === null) {
            return null;
        }

        $path = Uri::toPath($this->declaration['uri']);
        $document = $path === null ? null : $workspace->documentAt($path);
        $site = $document === null ? null : PhpDeclarationSites::of($document->text, $this->declaration['kind'], $this->declaration['member'], $this->declaration['name']);

        return $document === null || $site === null ? null : [$document, $site];
    }

    /**
     * The one of $locations in $document holding $position, or else the name
     * written at $position.
     *
     * @param list<array{uri: string, range: array<string, mixed>}> $locations
     * @return array{start: array{line: int, character: int}, end: array{line: int, character: int}}
     */
    private static function rangeAt(Document $document, array $position, array $locations): array
    {
        $at = ['line' => (int) ($position['line'] ?? 0), 'character' => (int) ($position['character'] ?? 0)];

        foreach ($locations as $location) {
            $range = $location['range'];

            if ($location['uri'] === $document->uri && self::compare($range['start'], $at) <= 0 && self::compare($at, $range['end']) <= 0) {
                return $range;
            }
        }

        $offset = $document->offsetAt($position);
        $start = $offset;
        $end = $offset;

        while ($start > 0 && preg_match('/[\w-]/', $document->text[$start - 1]) === 1) {
            $start--;
        }

        while ($end < strlen($document->text) && preg_match('/[\w-]/', $document->text[$end]) === 1) {
            $end++;
        }

        return $document->rangeOf($start, $end);
    }

    /**
     * @param array{line: int, character: int} $a
     * @param array{line: int, character: int} $b
     */
    private static function compare(array $a, array $b): int
    {
        return [$a['line'], $a['character']] <=> [$b['line'], $b['character']];
    }
}
