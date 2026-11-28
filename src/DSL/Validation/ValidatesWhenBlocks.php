<?php

namespace Warrant\DSL\Validation;

use Warrant\DSL\Parsing\ASTNodes\ConditionNode;
use Warrant\DSL\Parsing\ASTNodes\CrossSchemaConditionNode;
use Warrant\DSL\Parsing\ASTNodes\IBooleanExpressionNode;
use Warrant\DSL\Parsing\ASTNodes\INode;
use Warrant\DSL\Parsing\ASTNodes\WhenBlockNode;
use Warrant\DSL\Parsing\DiagnosticCode;
use Warrant\DSL\Resolution\NameSearch;
use Warrant\Schema\Vocabulary;

/**
 * How a {@see SyntaxValidator} checks a when block of its own: its condition,
 * and that neither body is empty. The entries in its bodies are checked where
 * they stand, as the entries around the block are.
 *
 * @internal
 */
trait ValidatesWhenBlocks
{
    /**
     * A when block's condition is a condition like a rule's, or, around imports,
     * one of the global schemas' conditions, and neither of its bodies is empty:
     * a body with nothing in it guards nothing, and an empty `otherwise` is one
     * to leave off.
     */
    private function validateWhenBlock(WhenBlockNode $block, ?Vocabulary $schema, ?string $schemaKey): void
    {
        $block->isAroundImports()
            ? $this->validateConditionForEverySchema($block->condition, $schema, $schemaKey)
            : $this->validateCondition($block->condition, $schema, $schemaKey);

        if ($block->entries === []) {
            $this->fail(DiagnosticCode::WhenBlockEmpty, LanguageRuleMessages::whenBlockEmpty(), $block->location);
        }

        if ($block->otherwiseEntries === []) {
            $this->fail(DiagnosticCode::WhenBlockEmpty, LanguageRuleMessages::otherwiseEmpty(), $block->location);
        }
    }

    /**
     * The condition of a `when` around imports, which names the global schemas'
     * conditions only: what it guards may be for any schema, and only a global
     * schema's conditions mean the same for each. `can(...)` and `check(...)`
     * name their own schema, and are checked as anywhere else.
     *
     * The rules are compiled with the names looked up in the schema they are for
     * before the global schemas, so a condition of that schema sharing a global
     * one's name would answer for it. With that schema known, such a condition is
     * a mistake.
     */
    private function validateConditionForEverySchema(IBooleanExpressionNode $condition, ?Vocabulary $schema, ?string $schemaKey): void
    {
        $this->validateExpression(
            $condition,
            $schema,
            $schema === null ? null : $this->rootScope($schema, $schemaKey),
            $this->input->catalog === null ? null : NameSearch::inGlobalSchemas(),
        );

        if ($schema === null || $schemaKey === null || $this->input->catalog === null) {
            return;
        }

        foreach (self::conditionsNamedIn($condition) as $node) {
            $name = $node->conditionKey->name;

            if ($schema->condition($name) !== null && $this->constructs()->condition($name, NameSearch::inGlobalSchemas()) !== null) {
                $this->fail(DiagnosticCode::GlobalConditionShadowed, LanguageRuleMessages::shadowsGlobalCondition($schemaKey, $name), $node->conditionKey->location);
            }
        }
    }

    /**
     * The conditions $node names of the schema its rules are for, at any depth,
     * leaving out a `check(...)` predicate's, which are another schema's.
     *
     * @return list<ConditionNode>
     */
    private static function conditionsNamedIn(INode $node): array
    {
        if ($node instanceof ConditionNode) {
            return [$node];
        }

        if ($node instanceof CrossSchemaConditionNode) {
            return [];
        }

        return array_merge([], ...array_map(self::conditionsNamedIn(...), $node->children()));
    }
}
