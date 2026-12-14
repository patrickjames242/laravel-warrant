<?php

namespace Warrant\Guard\Concerns;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Warrant\AbilityMatchMode;
use Warrant\DSL\Compiling\CompilationContext;
use Warrant\DSL\Compiling\CompilationResult;
use Warrant\DSL\Compiling\Decision;
use Warrant\DSL\Compiling\QueryFactory;
use Warrant\DSL\Compiling\RuleSetCompiler;
use Warrant\DSL\Parsing\ASTNodes\RuleSetNode;
use Warrant\WarrantGate;

/**
 * The SQL runtime: turns this guard's resolved {@see RuleSetNode} into
 * access-control predicates and attaches them to entity queries (row filtering
 * and per-row ability selection). All condition SQL is produced by the
 * {@see RuleSetCompiler}, which invokes the schema's conditions through its
 * interfaces.
 *
 * Producing a predicate and attaching one are separate steps here:
 * {@see compileGate} returns the compiled gate, whose decision() is a constant
 * {@see Decision} whenever the rules settled the gate without a row.
 * {@see filterQuery} is one consumer of that — it always wants SQL — while a
 * boolean check reads the literal and skips the database entirely.
 *
 * The rule set itself comes from {@see \Warrant\WarrantManager::ruleSet()};
 * diagnosing a denial into a message lives in {@see DiagnosesDenials}.
 */
trait BuildsAccessQueries
{
    private ?RuleSetCompiler $compiler = null;

    /**
     * A fresh query over this schema's rows, to filter or select abilities on.
     *
     * A model schema is usually reached through the model instead —
     * `Timesheet::userHasAbility('view')` — but a query schema has no model to
     * hang that on, so this is how a caller gets a query to start from:
     *
     * ```php
     * $guard = Warrant::forSchema(ShiftDaySchema::class);
     * $rows = $guard->filterQuery($guard->query(), 'view')->get();
     * ```
     *
     * The rows are selected under the schema's row name, so a caller may narrow
     * and order by the columns its query projects.
     */
    public function query(): Builder
    {
        return $this->rowsQuery();
    }

    /**
     * Restricts the provided entity query to rows the guard's user can access.
     *
     * `AbilityMatchMode::ALL` requires every requested ability to match for a row.
     * `AbilityMatchMode::ANY` allows a row through if any requested ability matches.
     *
     * @param string|null $rowsAs The name the schema's rows go by in $query, for a
     *   query whose `from` does not say: a `fromSub()` or `fromRaw()`, or the rows
     *   joined onto another table. Null reads it from the `from`.
     */
    public function filterQuery(
        Builder $query,
        string|array $abilities,
        AbilityMatchMode $matchMode = AbilityMatchMode::ALL,
        array $context = [],
        ?string $rowsAs = null,
    ): Builder
    {
        $abilities = $this->normalizeAbilities($abilities);

        if ($abilities === []) {
            return $query;
        }

        /* The compiler owns the ANY/ALL combination: one predicate for the whole
           gate, spliced onto the host query as a single parenthesized group. A
           gate that folded to a constant is spelled out as `1 = 1` / `1 = 0`,
           since a row filter still has to say something out loud — reach for
           compileGate() directly when the constant is the answer you want. */
        return $this->compileGate($query, $abilities, $matchMode, $context, rowsAs: $rowsAs)->spliceInto($query);
    }

    /**
     * The compiled gate, before anything is written as SQL.
     *
     * {@see CompilationResult::decision()} is the constant the rules settled on
     * without consulting a row — the answer {@see filterQuery} throws away, since a
     * predicate spliced into a host query has to spell a constant out as
     * `1 = 1` / `1 = 0` / `null`. A caller that only wants a yes/no answer reads the
     * decision and skips the query entirely (see {@see ChecksAbilities}); one that
     * needs the SQL calls {@see CompilationResult::spliceInto()} on the same
     * result, and nothing is compiled twice.
     *
     * Validation matches `filterQuery` exactly — abilities are normalized here,
     * and the compiler checks the context has the keys they require — so folding
     * never skips an error a query would have raised. An **empty ability set folds to `true`**, the match-all
     * an empty gate has always meant; callers that treat "nothing requested" as
     * a failure (a boolean check does) handle that before calling.
     *
     * @param string|array<int, string> $abilities
     * @param Model|null $targetModel The loaded row the check names, when there is
     *   exactly one and the caller supplied it. Reaches a row condition as
     *   `$c->model`, letting it answer in PHP; every caller filtering more than one
     *   row leaves this null.
     * @param string|null $rowsAs The name the schema's rows go by in $query, as
     *   for {@see filterQuery}.
     */
    public function compileGate(
        Builder $query,
        string|array $abilities,
        AbilityMatchMode $matchMode = AbilityMatchMode::ALL,
        array $context = [],
        ?Model $targetModel = null,
        ?string $rowsAs = null,
    ): CompilationResult
    {
        $abilities = $this->normalizeAbilities($abilities);

        return $this->compiler()->compile(
            CompilationContext::gate(
                QueryFactory::for($query, $rowsAs),
                $this->user,
                new WarrantGate($abilities, $matchMode),
                $this->expandedRuleSet(),
            )
                ->forTargetRow($targetModel)
                ->withCheckContext($context),
        );
    }

    /**
     * Adds a computed abilities column to every row in the provided entity query.
     *
     * The computed column contains a JSON array of abilities the guard's user has
     * for that specific row. The base row selection is preserved by ensuring `*`
     * is selected when needed.
     *
     * @param array<int, string>|null $onlyAbilities When given, compute only these
     *   per-row abilities instead of the full declared set. Use it when the UI
     *   gates on a known subset (e.g. just `update` for an Edit button): the
     *   attached subquery grows one UNION branch per ability, so narrowing it from
     *   all abilities to one is a large per-row cost reduction on list endpoints.
     * @param string|null $rowsAs The name the schema's rows go by in $query, as
     *   for {@see filterQuery}.
     */
    public function selectAbilitiesInQuery(
        Builder $query,
        string $selectedAbilitiesKey = 'abilities',
        ?array $onlyAbilities = null,
        array $context = [],
        ?string $rowsAs = null,
    ): Builder
    {
        if ($query->columns === null) {
            $query->select('*');
        }

        if ($onlyAbilities === null) {
            $abilities = $this->schema->abilityNames();
        } else {
            $abilities = $this->normalizeAbilities($onlyAbilities);
        }

        if ($abilities === []) {
            return $query->selectRaw("'[]' as {$selectedAbilitiesKey}");
        }

        $context = $this->contextPolicy()->resolveEffectiveContext($context);

        /* A per-row list enumerates abilities, so any whose per-ability required
           context wasn't supplied is skipped rather than throwing. */
        $abilities = $this->contextPolicy()->partitionAbilitiesByContext($abilities, $context)['satisfied'];

        if ($abilities === []) {
            return $query->selectRaw("'[]' as {$selectedAbilitiesKey}");
        }

        /* One branch per ability, each compiled against the target row. Unlike the
           no-target path, nothing is folded away here: a per-row list has to name
           every ability it was asked about, and a constant is per-row too. */
        $ruleSet = $this->expandedRuleSet();
        $branches = [];

        $queries = QueryFactory::for($query, $rowsAs);

        foreach ($abilities as $ability) {
            $branches[] = [$ability, $this->compiler()->compile(
                CompilationContext::ability($queries, $this->user, $ability, $ruleSet)
                    ->forTargetRow()
                    ->withCheckContext($context),
            )->toQuery()];
        }

        $abilitySelectQuery = $this->unionAbilityBranches($query, $branches);

        /* The JSON aggregate function differs per driver; default to an empty
           array (json_agg/json_arrayagg yield null over an empty set). */
        $wrappedAbility = $query->getGrammar()->wrap('ability');
        $driver = $query->getConnection()->getDriverName();
        $abilitiesJsonAggregate = match ($driver) {
            'pgsql' => "coalesce(json_agg({$wrappedAbility}), '[]'::json)",
            'mysql', 'mariadb' => "coalesce(json_arrayagg({$wrappedAbility}), json_array())",
            'sqlite' => "coalesce(json_group_array({$wrappedAbility}), json_array())",
            default => throw new RuntimeException(
                sprintf('Warrant ability selection does not support the [%s] database driver.', $driver)
            ),
        };

        $aggregateQuery = $query->newQuery()
            ->fromSub($abilitySelectQuery, 'available_abilities')
            ->selectRaw($abilitiesJsonAggregate);

        $query->selectSub(
            $aggregateQuery,
            $selectedAbilitiesKey
        );

        return $query;
    }

    /**
     * Returns the abilities the guard's user can perform without a target.
     *
     * The evaluation uses only conditions that do not require a target row
     * (row conditions are forced false). When abilities are provided
     * explicitly, `AbilityMatchMode::ALL` returns an empty array unless every
     * requested ability matches in that context.
     *
     * @return array<int, string>
     */
    public function getAbilitiesWithoutTarget(
        string|array|null $abilities = null,
        AbilityMatchMode $matchMode = AbilityMatchMode::ANY,
        array $context = []
    ): array
    {
        if ($abilities === null) {
            return $this->enumerateAbilitiesWithoutTarget(null, $context);
        }

        /* Explicit named abilities: a missing per-ability requirement throws, from
           the compiler. */
        $requestedAbilities = $this->normalizeAbilities($abilities);

        if ($requestedAbilities === []) {
            return [];
        }

        $allowedAbilities = $this->runNoTargetAbilityQuery($requestedAbilities, $context);

        if (
            $matchMode === AbilityMatchMode::ALL
            && count($allowedAbilities) !== count($requestedAbilities)
        ) {
            return [];
        }

        return $allowedAbilities;
    }

    /**
     * The abilities the user holds without a target, among $onlyAbilities when
     * given and among every declared ability otherwise. An enumeration skips,
     * never throws for, an ability whose per-ability required context is absent.
     *
     * @param array<int, string>|null $onlyAbilities
     * @return array<int, string>
     */
    private function enumerateAbilitiesWithoutTarget(?array $onlyAbilities, array $context): array
    {
        $abilities = $onlyAbilities === null
            ? $this->schema->abilityNames()
            : $this->normalizeAbilities($onlyAbilities);

        $context = $this->contextPolicy()->resolveEffectiveContext($context);

        $satisfied = $this->contextPolicy()->partitionAbilitiesByContext($abilities, $context)['satisfied'];

        return $satisfied === []
            ? []
            : $this->runNoTargetAbilityQuery($satisfied, $context);
    }

    /**
     * Run the no-target ability predicate for the given abilities and return the
     * ones the user holds.
     *
     * @param array<int, string> $abilities
     * @return array<int, string>
     */
    private function runNoTargetAbilityQuery(array $abilities, array $context): array
    {
        /* A connection to evaluate the ability predicates on (rule-set lookup
           itself is the rule provider's job, on its own connection). No-target
           conditions may reference tenant tables, so a schema with no rows uses
           the default connection — the current tenant under tenancy. */
        $connection = $this->rowsConnection();
        $queries = QueryFactory::forConnection($connection);
        $baseQuery = $queries->newQuery();
        $ruleSet = $this->expandedRuleSet();

        /* Without a row to consult, a great many abilities fold outright — every
           targeted condition is forced false, so anything gated on one is settled
           here. Sort those out before building the union: a folded ability needs no
           branch, and with none left there is nothing to ask the database. */
        $held = [];
        $branches = [];

        foreach ($abilities as $ability) {
            $result = $this->compiler()->compile(
                CompilationContext::ability($queries, $this->user, $ability, $ruleSet)
                    ->withoutTarget()
                    ->withCheckContext($context),
            );

            /* An unknown denies, exactly as a false does: the ability is not
               reported, and no branch is built for it. */
            match ($result->decision()) {
                Decision::True => $held[] = $ability,
                Decision::False, Decision::Unknown => null,
                Decision::NeedsQuery => $branches[] = [$ability, $result->toQuery()],
            };
        }

        if ($branches === []) {
            return $held;
        }

        $queriedAbilities = $baseQuery->newQuery()
            ->fromSub($this->unionAbilityBranches($baseQuery, $branches), 'available_abilities')
            ->pluck('ability')
            ->all();

        /* Merge the two sources back into the order asked for — the caller sees
           one list and cannot tell which abilities took a query to decide. */
        $allowed = [...$held, ...$queriedAbilities];

        return array_values(array_filter(
            $abilities,
            fn (string $ability): bool => in_array($ability, $allowed, true),
        ));
    }

    /**
     * Memoized for the guard's lifetime: a single check compiles through it more
     * than once (folding, then materializing), and it is stateless anyway.
     */
    protected function compiler(): RuleSetCompiler
    {
        return $this->compiler ??= new RuleSetCompiler($this->schema, $this->schemaKey, $this->manager);
    }

    /**
     * Assemble one `select '<ability>' as "ability" where (<predicate>)` branch
     * per entry, UNION ALL'd into a single query — the row set an ability list is
     * read out of, whether per-row ({@see selectAbilitiesInQuery}) or with no
     * target at all ({@see getAbilitiesWithoutTarget}).
     *
     * Taking the predicates already built lets the no-target path compile once:
     * it folds each ability to decide whether a branch is needed at all, and
     * passes only the survivors here.
     *
     * At least one branch is required — a union of nothing is not a query. Both
     * callers have already established that: the per-row path rejects an empty
     * ability set upstream, and the no-target path returns its folded answer
     * before getting here.
     *
     * @param list<array{string, Builder}> $branches Ability name with its predicate.
     */
    private function unionAbilityBranches(Builder $query, array $branches): Builder
    {
        $abilitySelectQuery = null;

        foreach ($branches as [$ability, $predicate]) {
            $singleAbilitySelectQuery = $query->newQuery()
                ->selectRaw('? as "ability"', [$ability])
                ->addNestedWhereQuery($predicate);

            if ($abilitySelectQuery === null) {
                $abilitySelectQuery = $singleAbilitySelectQuery;
            } else {
                $abilitySelectQuery->unionAll($singleAbilitySelectQuery);
            }
        }

        return $abilitySelectQuery;
    }
}
