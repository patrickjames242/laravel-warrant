<?php

namespace Warrant\DSL\Expanding\Concerns;

use Warrant\DSL\Expanding\Expander;
use Warrant\DSL\Expanding\ExpansionTrail;
use Warrant\DSL\Formatting\SyntaxShape;
use Warrant\DSL\Parsing\ASTNodes\AndNode;
use Warrant\DSL\Parsing\ASTNodes\IBooleanExpressionNode;
use Warrant\DSL\Parsing\ASTNodes\NotNode;
use Warrant\DSL\Parsing\ASTNodes\RuleNode;
use Warrant\DSL\Parsing\ASTNodes\WhenBlockNode;
use Warrant\DSL\Parsing\Positions\SyntaxLocation;
use Warrant\DSL\Parsing\SyntaxProducerKind;
use Warrant\DSL\Resolution\NameSearch;
use Warrant\Schema\Types\Interfaces\ISchema;

/**
 * How {@see Expander} expands a when block: its bodies are expanded into
 * rules, and the block's condition is put on every rule the `when` body
 * expands to, and its negation on every rule the `otherwise` body expands to.
 *
 * `otherwise` is a literal `not`, so when the condition is unknown neither body
 * has any effect: `not` of an unknown is unknown, and an unknown never grants
 * and never lifts a deny.
 *
 * @internal
 */
trait ExpandsWhenBlocks
{
    /**
     * The rules a when block stands for.
     *
     * The condition is expanded once, and that one instance goes on every rule
     * of the `when` body, as one `not` around it goes on every rule of the
     * `otherwise` body, so the rules a block stands for can be told to share
     * it. The `and` and `not` the block implies were written nowhere, so they
     * are placed in the block's source with no text of their own; the condition
     * keeps its place at the `when`.
     *
     * A block is grouping and nothing more, so it spends nothing of the trail's
     * depth. The trail records which branch each body is under, since a rule
     * file an `@import` there names is imported once under each set of branches.
     *
     * @return list<RuleNode>
     */
    private function expandWhenBlock(
        WhenBlockNode $block,
        ISchema $schema,
        string $schemaKey,
        ExpansionTrail $trail,
    ): array {
        $implied = SyntaxLocation::builtIn($block->location->source);

        $writtenIn = $block->isAroundImports()
            ? NameSearch::inGlobalSchemas()
            : $this->catalog->constructs()->writtenIn($block->condition->location->source->producer(), $schemaKey);
        $condition = $this->expandExpression($block->condition, $schema, $schemaKey, $writtenIn, $trail);

        $rules = self::guarded(
            $this->expandEntries($block->entries, $schema, $schemaKey, $trail->underWhenBranch(self::whenBranch($block, false))),
            $condition,
            $implied,
        );

        if ($block->otherwiseEntries !== null) {
            array_push($rules, ...self::guarded(
                $this->expandEntries($block->otherwiseEntries, $schema, $schemaKey, $trail->underWhenBranch(self::whenBranch($block, true))),
                new NotNode($condition, $implied),
                $implied,
            ));
        }

        return $rules;
    }

    /**
     * A name for one branch of $block that is the same each time its text is
     * read: the rule file and offset it is written at. A file an `@import` brings
     * in is read afresh each time, so its nodes are new objects each time; text
     * with no file is read once, and its source names it. A block an import
     * middleware builds is named by the middleware, the file and the condition.
     *
     * @param bool $otherwise Whether it is the `otherwise` branch.
     */
    private static function whenBranch(WhenBlockNode $block, bool $otherwise): string
    {
        $source = $block->location->source;
        $producer = $source->producer();

        /* A middleware builds its block afresh each time it wraps a file, so the
           block is named by what makes it: the middleware, the file and the
           condition, by its shape, since a condition built in code has no text. */
        if ($producer?->kind === SyntaxProducerKind::ImportMiddleware) {
            return sprintf(
                '%s on %s: %s%s',
                $producer->providerClass,
                $producer->path,
                json_encode(SyntaxShape::ofNode($block->condition)),
                $otherwise ? ' otherwise' : '',
            );
        }

        return sprintf(
            '%s@%s%s',
            $source->bound?->path ?? '#'.spl_object_id($source),
            $block->location->span?->offset ?? '#'.spl_object_id($block),
            $otherwise ? ' otherwise' : '',
        );
    }

    /**
     * $rules, each holding only where $guard holds too: `$guard and (its own
     * condition)`, or $guard alone for a rule with none.
     *
     * @param list<RuleNode> $rules
     * @return list<RuleNode>
     */
    private static function guarded(array $rules, IBooleanExpressionNode $guard, SyntaxLocation $implied): array
    {
        return array_map(
            static fn (RuleNode $rule): RuleNode => new RuleNode(
                $rule->conditions === null ? $guard : new AndNode($guard, $rule->conditions, $implied),
                $rule->canClauses,
                $rule->cannotClauses,
                $rule->location,
            ),
            $rules,
        );
    }
}
