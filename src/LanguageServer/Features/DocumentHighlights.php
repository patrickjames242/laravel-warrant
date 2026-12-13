<?php

namespace Warrant\LanguageServer\Features;

use Warrant\LanguageServer\Documents\Document;
use Warrant\LanguageServer\Workspace;

/**
 * The other places in a document that the context key or frame name under the
 * cursor is written, for an editor's standard document highlight request.
 */
final class DocumentHighlights
{
    /** The `DocumentHighlightKind` of text that is read and written alike. */
    private const TEXT = 1;

    /**
     * Each place in $document the context key or frame name at $position is
     * written. Null when the position is on neither.
     *
     * @param Workspace $workspace What the server knows.
     * @param Document $document An open document.
     * @param array{line?: int, character?: int} $position An LSP position.
     * @return list<array{range: array<string, mixed>, kind: int}>|null
     */
    public static function at(Workspace $workspace, Document $document, array $position): ?array
    {
        $found = Occurrences::at($workspace, $document, $position);

        if ($found === null) {
            return null;
        }

        return array_values(array_map(
            static fn (array $occurrence): array => ['range' => $occurrence['range'], 'kind' => self::TEXT],
            array_filter($found['occurrences'], static fn (array $occurrence): bool => $occurrence['uri'] === $document->uri),
        ));
    }
}
