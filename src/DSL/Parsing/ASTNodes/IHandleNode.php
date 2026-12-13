<?php

namespace Warrant\DSL\Parsing\ASTNodes;

/**
 * What follows `for` in `can(...)` and `check(...)`: the rows a reference
 * reaches: a schema named by key ({@see SchemaHandleNode}), a row relation of
 * the schema the rule is for ({@see RowRelationHandleNode}), or a user relation
 * the text can see ({@see UserRelationHandleNode}).
 */
interface IHandleNode extends INode
{
    /**
     * Whether the handle selects rows, which makes the reference an `exists` over
     * them. An unbound schema handle selects none, and asks about the schema
     * with no row at all.
     */
    public function isRowBound(): bool;

    /**
     * The arguments the handle's row selector was written with: none for a
     * handle that has no row selector.
     *
     * @return list<INode>
     */
    public function rowSelector(): array;

    /**
     * The quantifier written before the handle, `any of` or `all of`, or null
     * when none was written. A reference with none asks about any of the rows,
     * as `any of` does.
     */
    public function quantifier(): ?Quantifier;
}
