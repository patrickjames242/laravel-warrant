<?php

namespace Warrant\Schema\Relations;

use Attribute;

/**
 * Declares a method as a row relation that may reach many rows of the target
 * schema for each row of this one. Rule text says whether `any of` them or
 * `all of` them must pass.
 *
 * ```php
 * #[RowRelationToMany(DocumentSchema::class)]
 * public function documents(RowRelationContext $c): Builder
 * {
 *     return $c->relatedQuery->where($c->relatedColumn('folder_id'), $c->ownColumn('id'));
 * }
 * ```
 *
 * ```
 * if can(view for all of its documents) they can view
 * ```
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class RowRelationToMany extends RowRelation
{
}
