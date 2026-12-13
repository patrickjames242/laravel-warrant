<?php

namespace Warrant\Schema\Relations;

use Attribute;

/**
 * Declares a method as a user relation that may reach many rows of the target
 * schema for the user. Rule text says whether `any of` them or `all of` them
 * must pass.
 *
 * ```php
 * #[UserRelationToMany(TeamSchema::class)]
 * public function teams(UserRelationContext $c): Builder
 * {
 *     return $c->relatedQuery->where($c->relatedColumn('manager_id'), $c->userColumn('id'));
 * }
 * ```
 *
 * ```
 * if can(view for any of their teams) they can view
 * ```
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class UserRelationToMany extends UserRelation
{
}
