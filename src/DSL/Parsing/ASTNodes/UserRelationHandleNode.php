<?php

namespace Warrant\DSL\Parsing\ASTNodes;

use Warrant\DSL\Parsing\Positions\SyntaxLocation;

/**
 * A handle that follows a user relation: `their <relation>`. The relation is one
 * the text can see, and the rows it reaches are those related to the user the
 * check is for, so the handle always selects rows, whether or not the rule is
 * about a row. A relation may reach many, so the handle may be written after a
 * quantifier, as `all of their <relation>`.
 */
final readonly class UserRelationHandleNode implements IHandleNode
{
    /**
     * @param NameNode $relation The relation's name, as rule text writes it.
     * @param Quantifier|null $writtenQuantifier The `any of` or `all of` written
     *   before `their`, or null when none was.
     * @param SyntaxLocation|null $quantifierLocation Where the quantifier was
     *   written, or null when none was.
     */
    public function __construct(
        public NameNode $relation,
        public ?Quantifier $writtenQuantifier,
        public SyntaxLocation $location,
        public ?SyntaxLocation $quantifierLocation,
    ) {
    }

    public function quantifier(): ?Quantifier
    {
        return $this->writtenQuantifier;
    }

    public function isRowBound(): bool
    {
        return true;
    }

    public function rowSelector(): array
    {
        return [];
    }

    public function children(): array
    {
        return [$this->relation];
    }
}
