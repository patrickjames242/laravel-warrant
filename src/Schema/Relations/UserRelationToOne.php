<?php

namespace Warrant\Schema\Relations;

use Attribute;

/**
 * Declares a method as a user relation that reaches at most one row of the
 * target schema for the user. Rule text follows it with no quantifier.
 *
 * ```php
 * #[UserRelationToOne(RoleSchema::class)]
 * public function role(UserRelationContext $c): Builder
 * {
 *     return $c->relatedQuery->where($c->relatedColumn('id'), $c->userColumn('role_id'));
 * }
 * ```
 *
 * ```
 * if can(edit for their role) they can edit
 * ```
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class UserRelationToOne extends UserRelation
{
}
