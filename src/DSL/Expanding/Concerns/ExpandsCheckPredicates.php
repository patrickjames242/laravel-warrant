<?php

namespace Warrant\DSL\Expanding\Concerns;

use Warrant\DSL\Expanding\Expander;
use Warrant\DSL\Expanding\ExpansionTrail;
use Warrant\DSL\Parsing\ASTNodes\CrossSchemaConditionNode;
use Warrant\DSL\Parsing\ASTNodes\RowRelationHandleNode;
use Warrant\DSL\Parsing\ASTNodes\UserRelationHandleNode;
use Warrant\DSL\Resolution\KeyedSchemaId;

/**
 * How {@see Expander} expands a `check(...)`: its predicate is read
 * against the schema it names, whose conditions those are.
 *
 * @internal
 */
trait ExpandsCheckPredicates
{
    /**
     * A `check(...)` with its predicate expanded against the schema it names,
     * whose conditions those are.
     *
     * @param string $schemaKey The schema the rule is for, whose row relation an
     *   `its` handle follows.
     */
    private function expandCheckPredicate(CrossSchemaConditionNode $node, string $schemaKey, ExpansionTrail $trail): CrossSchemaConditionNode
    {
        $targetKey = $this->checkTargetKey($node, $schemaKey);

        /* A schema nobody registered, or a relation nothing declares, has no
           conditions to expand. Leaving the reference as it is lets the validator
           and the compiler reject it with the message they give for either. */
        $target = $targetKey === null ? null : $this->schemaNamed($targetKey);

        if ($target === null) {
            return $node;
        }

        /* The `for` names the schema the predicate's names are written for,
           whatever text the check sits in. */
        $predicate = $this->expandExpression(
            $node->predicate,
            $target,
            $targetKey,
            new KeyedSchemaId($targetKey),
            $trail,
        );

        return $predicate === $node->predicate ? $node : new CrossSchemaConditionNode(
            $node->handle,
            $predicate,
            $node->contextMap,
            $node->alias,
            $node->location,
        );
    }

    /**
     * The key of the schema a `check(...)` names: the one written after `for`, or
     * the target of the relation `its` or `their` follows. Null for a relation
     * nothing declares.
     *
     * A `their` handle's relation is looked up from the schema the check's text
     * was written in, as a condition's name is.
     *
     * @param string $schemaKey The schema the rule is for, whose row relation an
     *   `its` handle follows.
     */
    private function checkTargetKey(CrossSchemaConditionNode $node, string $schemaKey): ?string
    {
        $handle = $node->handle;
        $lookup = $this->catalog->constructs();

        return match (true) {
            $handle instanceof RowRelationHandleNode => $lookup->rowRelation($handle->relation->name, $schemaKey)?->targetKey,
            $handle instanceof UserRelationHandleNode => $lookup->userRelation(
                $handle->relation->name,
                $lookup->writtenIn($handle->location->source->producer(), $schemaKey),
            )?->targetKey,
            default => $handle->schemaKey->name,
        };
    }
}
