<?php

namespace Warrant\Schema\Relations;

use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * A schema whose `#[UserRelation]` methods reach other schemas' rows from the
 * user a check is for.
 */
interface IProvidesUserRelations
{
    /**
     * @return list<UserRelationDefinition> Every user relation, in declaration order.
     */
    public function userRelations(): array;

    /**
     * The user relation rule text names $key, or null when the schema declares none.
     */
    public function userRelation(string $key): ?UserRelationDefinition;

    /**
     * Calls the relation's method with $c, and answers with the query it
     * constrained.
     */
    public function invokeUserRelation(UserRelationDefinition $relation, UserRelationContext $c): QueryBuilder;
}
