<?php

namespace Warrant\DSL\Validation;

use Warrant\DSL\Imports\UnresolvedImportException;
use Warrant\DSL\Parsing\ASTNodes\BindingNode;
use Warrant\DSL\Parsing\ASTNodes\ImportNode;
use Warrant\DSL\Parsing\ASTNodes\IRuleEntryNode;
use Warrant\DSL\Parsing\ASTNodes\WhenBlockNode;
use Warrant\DSL\Parsing\DiagnosticCode;
use Warrant\DSL\Parsing\SyntaxProducerKind;
use Warrant\Schema\Vocabulary;

/**
 * The checks on a text's prelude, and on what a rule file may hold: where an
 * import may stand, that a `when` block of the prelude holds only imports,
 * that each import's path names a rule file, and that a file brought in by an
 * import has no bindings. The file a path names is found,
 * never read: what it holds is checked when it is brought in.
 */
trait ValidatesImports
{
    /**
     * A rule file an `@import` brought in has no bindings written in it: nothing
     * passes it values. A condition a middleware wrapped it in is a text of its
     * own, whose bindings are checked against its own values.
     */
    private function assertImportedFileHasNoBindings(): void
    {
        foreach ([...$this->syntax->prelude, ...$this->syntax->children] as $child) {
            foreach (self::bindingsIn($child) as [$binding]) {
                if ($binding->location->source !== $this->syntax->source) {
                    continue;
                }

                $this->fail(
                    DiagnosticCode::BindingInImportedFile,
                    sprintf('A rule file brought in by @import has no bindings, since nothing passes it values; [:%s] has none.', $binding->name),
                    $binding->location,
                    'Write the value in the file, or read the file with warrant_file() and pass its values there.',
                );
            }
        }
    }

    /**
     * A rule file holds only its prelude and `for` blocks: rules with no header,
     * or a condition, belong to no schema it names.
     */
    private function assertFileNamesItsSchemas(): void
    {
        $path = $this->syntax->source->bound?->path ?? $this->input->producer?->path;

        if ($path === null || ! str_ends_with($path, '.warrant') || ! ($this->syntax->isRuleEntries() || $this->syntax->isExpression())) {
            return;
        }

        $this->fail(
            DiagnosticCode::HeaderlessFile,
            'A .warrant file holds only imports and `for` blocks, so each rule says which schema it is for.',
            $this->syntax->children[0]->location,
            'Wrap the rules in `for <schema> { ... }`.',
        );
    }

    /**
     * The imports a text writes before its rules: allowed only where rule files
     * are brought in, and only ahead of rules, each naming a rule file.
     *
     * @param Vocabulary|null $schema The schema the text's rules with no `for`
     *   header are for, which a `when` condition of the prelude guards.
     * @param string|null $schemaKey Its key.
     */
    private function validatePrelude(?Vocabulary $schema, ?string $schemaKey): void
    {
        $prelude = $this->syntax->prelude;

        if ($prelude === []) {
            return;
        }

        $producer = $this->input->producer;

        if ($producer !== null && in_array($producer->kind, [SyntaxProducerKind::RuleTemplate, SyntaxProducerKind::DerivedCondition, SyntaxProducerKind::RawCondition], true)) {
            $this->fail(
                DiagnosticCode::ImportNotAllowedHere,
                sprintf('%s answered with an @import; only rule files, a schema\'s rules() and the rule provider bring in rule files.', $producer->describe()),
                $prelude[0]->location,
            );

            return;
        }

        if ($this->syntax->isExpression()) {
            $this->fail(
                DiagnosticCode::ImportBeforeExpression,
                'An @import brings in rules, so it cannot come before a condition.',
                $prelude[0]->location,
            );
        }

        $this->validatePreludeEntries($prelude, $schema, $schemaKey);
    }

    /**
     * @param list<IRuleEntryNode> $entries Imports, and `when` blocks holding
     *   them.
     */
    private function validatePreludeEntries(array $entries, ?Vocabulary $schema, ?string $schemaKey): void
    {
        foreach ($entries as $entry) {
            match (true) {
                $entry instanceof ImportNode => $this->assertImportResolves($entry),
                $entry instanceof WhenBlockNode => $this->validatePreludeWhenBlock($entry, $schema, $schemaKey),
                default => $this->fail(
                    DiagnosticCode::ImportMixedWithRules,
                    'A `when` block holding an @import holds only imports.',
                    $entry->location,
                    'Write the rules after the imports, in a `when` block of their own.',
                ),
            };
        }
    }

    private function validatePreludeWhenBlock(WhenBlockNode $block, ?Vocabulary $schema, ?string $schemaKey): void
    {
        $this->validateWhenBlock($block, $schema, $schemaKey);
        $this->validatePreludeEntries([...$block->entries, ...$block->otherwiseEntries ?? []], $schema, $schemaKey);
    }

    /**
     * $import's path names a rule file, looked for from the file the text belongs
     * to. With no resolver, paths are not looked for.
     */
    private function assertImportResolves(ImportNode $import): void
    {
        $path = self::writtenPath($import);

        // A missing path was reported where it was read.
        if ($this->input->imports === null || $path === null || $path === '') {
            return;
        }

        try {
            $this->input->imports->resolve($path, $import->location->source->file());
        } catch (UnresolvedImportException $e) {
            $this->fail($e->diagnosticCode, $e->getMessage(), $import->path->location);
        }
    }

    /**
     * The path $import names: as written, or the value its binding is given.
     * Null when that is not known: the values are not being checked, or the
     * binding has none, or one that is no path, which the binding checks
     * report.
     */
    private function writtenPath(ImportNode $import): ?string
    {
        $path = $import->path;

        if (! $path instanceof BindingNode) {
            return $path->value;
        }

        if (! $this->input->checkBindingValues || ! $path->hasValue()) {
            return null;
        }

        return is_string($path->value()) ? $path->value() : null;
    }
}
