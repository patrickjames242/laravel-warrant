<?php

namespace Warrant\Schema\Relations;

use Attribute;
use InvalidArgumentException;

/**
 * Declares a method as a user relation: how the user a check is for reaches rows
 * of another schema. Rule text follows it by name, as in `can(edit for their role)`.
 *
 * ```php
 * #[UserRelation(RoleSchema::class)]
 * public function role(UserRelationContext $c): Builder
 * {
 *     return $c->relatedQuery->where($c->relatedColumn('id'), $c->userColumn('role_id'));
 * }
 * ```
 *
 * A user relation starts from the user, not from a row, so any schema may
 * declare one, a global schema included.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class UserRelation
{
    /**
     * @param class-string $schema The row schema whose rows the relation reaches.
     * @param string|null $key The name rule text uses after `their`: the method's
     *   name in snake case when omitted.
     */
    public function __construct(public string $schema, public ?string $key = null)
    {
        if ($this->key === '') {
            throw new InvalidArgumentException('UserRelation key cannot be empty.');
        }
    }
}
