<?php

namespace Warrant\LanguageServer\Features;

use Warrant\LanguageServer\Documents\Document;
use Warrant\LanguageServer\Workspace;

/**
 * Every use of a condition, template, row relation, ability, constant or schema
 * in the project's rule text, and every place a context key or frame name is
 * written, for an editor's standard references request.
 *
 * It answers from a name in rule text, and in a PHP file from what declares
 * one: a method's, constant's or class's name, the key given to an attribute,
 * or an ability constant's value.
 */
final class References
{
    /**
     * The locations of every use of what $position is on, and with
     * $includeDeclaration where PHP declares it, first. Null when it is on
     * nothing whose usages the server knows.
     *
     * @param Workspace $workspace What the server knows.
     * @param Document $document An open document.
     * @param array{line?: int, character?: int} $position An LSP position.
     * @param bool $includeDeclaration Whether the declaration is asked for too.
     * @return list<array{uri: string, range: array<string, mixed>}>|null
     */
    public static function at(Workspace $workspace, Document $document, array $position, bool $includeDeclaration): ?array
    {
        $target = UsageTarget::at($workspace, $document, $position, withPhpNames: true);

        if ($target === null) {
            return null;
        }

        $site = $includeDeclaration ? $target->declarationSite($workspace) : null;

        if ($site === null) {
            return $target->locations();
        }

        [$declaring, $at] = $site;

        return [['uri' => $declaring->uri, 'range' => $declaring->rangeOf($at->start, $at->end)], ...$target->locations()];
    }
}
