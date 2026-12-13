<?php

namespace Warrant\LanguageServer\Features;

use Warrant\DSL\Lexing\Lexer;
use Warrant\LanguageServer\Declarations\PhpSiteKind;
use Warrant\LanguageServer\Documents\Document;
use Warrant\LanguageServer\Protocol\RequestFailed;
use Warrant\LanguageServer\Workspace;

/**
 * Renaming a condition, template, row relation or user relation with its uses
 * in rule text, and a frame name with each place it is written, for an
 * editor's standard rename request.
 *
 * A rename starts from a name in rule text, from the key given to a
 * condition's or template's attribute, or from a frame name. A method's own
 * name is PHP's to rename, so a rename there is left to the editor's PHP
 * support: this answers nothing for it. When a condition or template is named
 * by its method, the method is renamed with it, by its declaration alone; the
 * PHP that calls the method is PHP's own business.
 *
 * Warrant takes a method's rule-text name from its method name, as Laravel's
 * `Str::snake()` writes it: `isOwner` is `is_owner`. A new name is given to a
 * method by that conversion's exact reverse, so a name no method can have is
 * refused rather than given to a method that rule text would call something
 * else.
 */
final class Rename
{
    /** Warrant's builder methods taking a condition's name first, as in `->if('is_owner')`. */
    private const CONDITION_METHODS = ['if', 'andIf', 'orIf', 'ifNot', 'andIfNot', 'orIfNot'];

    /** The change annotation the builder strings that may name a renamed condition are given. */
    private const MAY_NAME = 'warrant.mayName';

    /**
     * The range of the name a rename at $position renames, and the name, for
     * `textDocument/prepareRename`. Null where the rename is left to PHP or
     * there is nothing to rename.
     *
     * @param Workspace $workspace What the server knows.
     * @param Document $document An open document.
     * @param array{line?: int, character?: int} $position An LSP position.
     * @return array{range: array<string, mixed>, placeholder: string}|null
     *
     * @throws RequestFailed When what is there is not renamed.
     */
    public static function prepare(Workspace $workspace, Document $document, array $position): ?array
    {
        $target = UsageTarget::at($workspace, $document, $position, withPhpNames: false);

        if ($target === null) {
            return null;
        }

        self::refuse($target);

        return ['range' => $target->range, 'placeholder' => $target->name()];
    }

    /**
     * The edit renaming what $position is on to $newName, for
     * `textDocument/rename`. Null where the rename is left to PHP or there is
     * nothing to rename.
     *
     * @param Workspace $workspace What the server knows.
     * @param Document $document An open document.
     * @param array{line?: int, character?: int} $position An LSP position.
     * @param string $newName The name rule text is to write.
     * @param bool $annotates Whether the editor takes change annotations, which
     *   let it offer the builder strings that may name a renamed condition for
     *   the user to confirm one by one. Without them those strings are left out,
     *   since nothing ties them to a schema.
     * @return array{changes?: array<string, list<array<string, mixed>>>, documentChanges?: list<array<string, mixed>>, changeAnnotations?: array<string, array<string, mixed>>}|null
     *
     * @throws RequestFailed When what is there is not renamed, or not to $newName.
     */
    public static function edits(Workspace $workspace, Document $document, array $position, string $newName, bool $annotates): ?array
    {
        $target = UsageTarget::at($workspace, $document, $position, withPhpNames: false);

        if ($target === null) {
            return null;
        }

        self::refuse($target);

        $site = $target->declarationSite($workspace);
        $problem = self::problemWith($target, $newName, $site !== null && $site[1]->kind === PhpSiteKind::Key);

        if ($problem !== null) {
            throw new RequestFailed($problem);
        }

        /** @var list<array{0: string, 1: array<string, mixed>, 2: string, 3: string|null}> $edits Each edit: its URI, its range, its new text and its annotation. */
        $edits = [];

        if ($newName !== $target->name()) {
            if ($target->declaration !== null) {
                if ($site === null) {
                    throw new RequestFailed(sprintf("The %s '%s' is declared by %s, which was not found in its file.", $target->kind(), $target->name(), $target->declaration['member']));
                }

                [$declaring, $at] = $site;
                $edits[] = [$declaring->uri, $declaring->rangeOf($at->start, $at->end), $at->kind === PhpSiteKind::Key ? $newName : (string) self::methodNameFor($newName), null];
            }

            foreach ($target->locations() as $location) {
                $edits[] = [$location['uri'], $location['range'], $newName, null];
            }

            if ($annotates && $target->kind() === 'condition') {
                foreach (self::builderStrings($workspace, $target->name()) as [$uri, $range]) {
                    $edits[] = [$uri, $range, $newName, self::MAY_NAME];
                }
            }
        }

        return $annotates ? self::annotated($edits, $target->name()) : self::plain($edits);
    }

    /**
     * Why $newName cannot be given to $target, or null when it can. $keyed is
     * whether a key given to its attribute names it, which takes any name rule
     * text can write; a method takes one only when a method name has it.
     */
    public static function problemWith(UsageTarget $target, string $newName, bool $keyed): ?string
    {
        if (! self::isName($newName)) {
            return "Rule text cannot write '{$newName}' as a name.";
        }

        if ($target->usages !== null) {
            if (in_array($newName, $target->usages['taken'], true)) {
                return "A schema that has this {$target->kind()} already has one named '{$newName}'.";
            }

            if (! $keyed && self::methodNameFor($newName) === null) {
                return "No PHP method has the name '{$newName}' in rule text, so the method cannot take it.";
            }
        }

        return null;
    }

    /** Whether $text is one name as rule text reads it, and no keyword or literal. */
    public static function isName(string $text): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_-]*$/', $text) === 1 && ! Lexer::isReservedWord($text);
    }

    /** The rule-text name of the method $methodName, as `Str::snake()` writes a name with no spaces. */
    public static function ruleTextNameOf(string $methodName): string
    {
        return strtolower((string) preg_replace('/(.)(?=[A-Z])/u', '$1_', $methodName));
    }

    /**
     * The method name whose rule-text name is $ruleTextName, or null when there
     * is none. An underscore with a lowercase letter after it, past the first
     * character, is the capital `Str::snake()` put it before; every other
     * underscore is the method name's own.
     */
    public static function methodNameFor(string $ruleTextName): ?string
    {
        $methodName = (string) preg_replace_callback('/(?<=.)_([a-z])/', static fn (array $match): string => strtoupper($match[1]), $ruleTextName);

        return preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $methodName) === 1 && self::ruleTextNameOf($methodName) === $ruleTextName
            ? $methodName
            : null;
    }

    /**
     * Throws with the reason a rename of $target is refused, when it is.
     *
     * @throws RequestFailed
     */
    private static function refuse(UsageTarget $target): void
    {
        $reason = match ($target->kind()) {
            'context' => 'A context key is not renamed: the PHP that gives a check its context names it too.',
            'ability' => 'An ability is not renamed with its uses in rule text.',
            'constant' => 'A constant is not renamed with its uses in rule text.',
            'schema' => 'Rule text names a schema by its key, which is not renamed.',
            default => null,
        };

        if ($reason !== null) {
            throw new RequestFailed($reason);
        }
    }

    /**
     * The project's PHP strings that may name the condition $name but that no
     * schema ties to it: the names given first to Warrant's builders, as in
     * `->if('is_owner')` and `Build::check('is_owner')`.
     *
     * @return list<array{0: string, 1: array<string, mixed>}> Each one's URI and range.
     */
    private static function builderStrings(Workspace $workspace, string $name): array
    {
        $pattern = '/(?:\??->\s*(?:'.implode('|', self::CONDITION_METHODS).')|\bBuild\s*::\s*check)\s*\(\s*([\'"])'.preg_quote($name, '/').'\1/';
        $found = [];

        foreach ($workspace->projectDocumentsHolding($name, ruleTextOnly: false) as $document) {
            if (! str_ends_with($document->path, '.php')) {
                continue;
            }

            preg_match_all($pattern, $document->text, $matches, PREG_OFFSET_CAPTURE);

            foreach ($matches[0] as [$match, $offset]) {
                $start = $offset + strlen($match) - strlen($name) - 1;
                $found[] = [$document->uri, $document->rangeOf($start, $start + strlen($name))];
            }
        }

        return $found;
    }

    /**
     * $edits as a workspace edit's `changes`, by URI.
     *
     * @param list<array{0: string, 1: array<string, mixed>, 2: string, 3: string|null}> $edits
     * @return array{changes: array<string, list<array<string, mixed>>>}
     */
    private static function plain(array $edits): array
    {
        $changes = [];

        foreach ($edits as [$uri, $range, $newText]) {
            $changes[$uri][] = ['range' => $range, 'newText' => $newText];
        }

        return ['changes' => $changes];
    }

    /**
     * $edits as a workspace edit's `documentChanges`, with the builder strings
     * annotated as needing the user to confirm them.
     *
     * @param list<array{0: string, 1: array<string, mixed>, 2: string, 3: string|null}> $edits
     * @return array{documentChanges: list<array<string, mixed>>, changeAnnotations?: array<string, array<string, mixed>>}
     */
    private static function annotated(array $edits, string $oldName): array
    {
        $byUri = [];
        $annotated = false;

        foreach ($edits as [$uri, $range, $newText, $annotation]) {
            $edit = ['range' => $range, 'newText' => $newText];

            if ($annotation !== null) {
                $edit['annotationId'] = $annotation;
                $annotated = true;
            }

            $byUri[$uri][] = $edit;
        }

        $documentChanges = [];

        foreach ($byUri as $uri => $uriEdits) {
            $documentChanges[] = ['textDocument' => ['uri' => $uri, 'version' => null], 'edits' => $uriEdits];
        }

        $edit = ['documentChanges' => $documentChanges];

        if ($annotated) {
            $edit['changeAnnotations'] = [self::MAY_NAME => [
                'label' => "Strings that may name '{$oldName}'",
                'needsConfirmation' => true,
                'description' => 'Nothing ties these to a schema. Confirm the ones that mean the condition renamed.',
            ]];
        }

        return $edit;
    }
}
