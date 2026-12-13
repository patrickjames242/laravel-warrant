<?php

namespace Warrant\Schema\Relations;

use Attribute;

/**
 * Declares a method as a row relation that reaches at most one row of the target
 * schema for each row of this one. Rule text follows it with no quantifier.
 *
 * ```php
 * #[RowRelationToOne(FolderSchema::class)]
 * public function folder(RowRelationContext $c): Builder
 * {
 *     return $c->relatedQuery->where($c->relatedColumn('id'), $c->ownColumn('folder_id'));
 * }
 * ```
 *
 * ```
 * if can(view for its folder) they can view
 * ```
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class RowRelationToOne extends RowRelation
{
}
