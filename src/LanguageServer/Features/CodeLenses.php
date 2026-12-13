<?php

namespace Warrant\LanguageServer\Features;

use Warrant\LanguageServer\Declarations\PhpDeclarationSites;
use Warrant\LanguageServer\Documents\Document;
use Warrant\LanguageServer\Workspace;

/**
 * A count of its uses in rule text above each condition, template, row or user
 * relation, ability, constant and schema a PHP file declares, for an editor's
 * standard code lens request. Choosing a count lists the uses, through the
 * `editor.action.showReferences` command editors know.
 */
final class CodeLenses
{
    /** The client command that shows a list of locations. */
    public const SHOW_REFERENCES = 'editor.action.showReferences';

    /**
     * A lens on the name of each member of $document that declares something
     * rule text can use. A `.warrant` file declares nothing, so has none.
     *
     * @param Workspace $workspace What the server knows.
     * @param Document $document An open document.
     * @return list<array{range: array<string, mixed>, command: array{title: string, command: string, arguments: list<mixed>}}>
     */
    public static function of(Workspace $workspace, Document $document): array
    {
        if (! str_ends_with($document->path, '.php')) {
            return [];
        }

        $lenses = [];

        foreach (PhpDeclarationSites::in($document->text) as $site) {
            $usages = Usages::of($workspace, $document->path, $site->member);

            if ($usages === null) {
                continue;
            }

            $count = count($usages['usages']);
            $range = $document->rangeOf($site->start, $site->end);

            $lenses[] = [
                'range' => $range,
                'command' => [
                    'title' => match ($count) {
                        0 => 'no uses in rule text',
                        1 => '1 use in rule text',
                        default => "{$count} uses in rule text",
                    },
                    'command' => self::SHOW_REFERENCES,
                    'arguments' => [$document->uri, $range['start'], $usages['usages']],
                ],
            ];
        }

        return $lenses;
    }
}
