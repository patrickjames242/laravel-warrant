<?php

namespace Warrant\Schema\Relations;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Grammars\Grammar;
use Warrant\Schema\Conditions\UserRow;
use Warrant\Support\StringableExpression;

/**
 * What a `#[UserRelation]` method is handed: the related schema's rows, to narrow
 * to the ones related to the user, and a way to name a column of the related
 * rows or of the user's own row.
 *
 * The related rows are a hop of their own, renamed when their table is already
 * in scope, so a relation names their columns through {@see relatedColumn()},
 * never by table. The user's row is reached through {@see userColumn()}, which
 * stands for the one user a check is for, or for each row of a users query a
 * filter answers for at once (see {@see UserRow}):
 *
 *     return $c->relatedQuery->where($c->relatedColumn('id'), $c->userColumn('role_id'));
 *
 * Both columns are expressions, so they compare as columns wherever a builder is
 * handed them, including a where's value position.
 *
 * `relatedQuery` carries none of the related model's global scopes: a relation
 * reaches the rows its method names, and nothing the model would otherwise add.
 */
final readonly class UserRelationContext
{
    /**
     * The user the check is for, or null for a filter over users, which answers
     * for every user at once. A relation reaches the user's row through
     * {@see userColumn()} either way, so it reads `user` only for what it cannot
     * ask in SQL, and must not assume one is there.
     */
    public ?Authenticatable $user;

    /**
     * @param UserRow $userRow The user the check is for, and their row, which
     *   {@see userColumn()} reads.
     * @param Builder $relatedQuery The related schema's rows under the hop's name.
     * @param string $relatedTable The name the related rows go by inside the hop.
     * @param array<string, mixed> $context The related schema's check context.
     */
    public function __construct(
        private UserRow $userRow,
        public Builder $relatedQuery,
        private string $relatedTable,
        public array $context = [],
    ) {
        $this->user = $userRow->user;
    }

    /**
     * A column of the user's row. See {@see UserRow} for the SQL it stands for.
     */
    public function userColumn(string $column): StringableExpression
    {
        return $this->userRow->column($column);
    }

    /**
     * A column of the related rows, qualified and quoted:
     * `relatedColumn('id')` → `"roles"."id"`.
     */
    public function relatedColumn(string $column): StringableExpression
    {
        return new StringableExpression($this->grammar()->wrap($this->relatedTable.'.'.$column));
    }

    private function grammar(): Grammar
    {
        $query = $this->relatedQuery instanceof EloquentBuilder ? $this->relatedQuery->getQuery() : $this->relatedQuery;

        return $query->getGrammar();
    }
}
