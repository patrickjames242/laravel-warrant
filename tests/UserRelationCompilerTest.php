<?php

require_once __DIR__.'/Support/TestSupport.php';

use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Warrant\AbilityMatchMode;
use Warrant\Builders\Build;
use Warrant\DSL\Compiling\CallStack\CrossSchemaCycleException;
use Warrant\DSL\Parsing\ASTNodes\RuleSetNode;
use Warrant\DSL\Parsing\ASTNodes\WarrantSyntax;
use Warrant\DSL\Parsing\Positions\SyntaxLocation;
use Warrant\Facades\Warrant;
use Warrant\HasWarrantSchema;
use Warrant\Reachability;
use Warrant\Rules\IRuleProvider;
use Warrant\Rules\RuleProviderContext;
use Warrant\Schema\Abilities\Ability;
use Warrant\Schema\Conditions\Derived\DerivedCondition;
use Warrant\Schema\Conditions\Global\GlobalCondition;
use Warrant\Schema\Conditions\Global\GlobalConditionContext;
use Warrant\Schema\Conditions\Row\RowCondition;
use Warrant\Schema\Conditions\Row\RowConditionContext;
use Warrant\Schema\Relations\UserRelationContext;
use Warrant\Schema\Relations\UserRelationToMany;
use Warrant\Schema\Relations\UserRelationToOne;
use Warrant\Schema\RuleTemplates\RuleTemplate;
use Warrant\Schema\Types\Classes\GlobalSchema;
use Warrant\Schema\Types\Classes\ModelSchema;
use Warrant\Schema\Types\Classes\RowlessSchema;

/*
|--------------------------------------------------------------------------
| User relations: compiling `for their <relation>`
|--------------------------------------------------------------------------
|
| A `their` hop is an exists over the target's rows, narrowed by the relation's
| method to the rows related to the user, with the target's rules on top. It
| starts from the user, so it needs no row: for a check about one user the
| subquery mentions nothing from the query it lands in, and for a filter over
| users it is correlated to each user.
|
| Fixtures (at the foot of this file):
|   urc_users (id, team_id)             — UrcUser
|   urc_teams (id, manager_id, archived) — UrcTeamSchema; is_active: not archived
|   urc_docs (id)                        — UrcDocSchema
|     their home_team: urc_teams.id = the user's team_id
|   urc_settings, no rows                — UrcSettingsSchema
|   UrcGlobalSchema
|     their managed_teams: urc_teams.manager_id = the user's id
|     on_an_active_team: check(is_active for any of their managed_teams)
|
*/

beforeEach(function () {
    Schema::create('urc_users', function ($table) {
        $table->increments('id');
        $table->integer('team_id')->nullable();
    });
    Schema::create('urc_teams', function ($table) {
        $table->increments('id');
        $table->integer('manager_id')->nullable();
        $table->boolean('archived');
    });
    Schema::create('urc_docs', function ($table) {
        $table->increments('id');
    });

    config()->set('warrant.global', [UrcGlobalSchema::class]);
    useWarrantSchemas([
        'urc_docs' => UrcDocSchema::class,
        'urc_teams' => UrcTeamSchema::class,
        'urc_settings' => UrcSettingsSchema::class,
        'urc_users' => UrcUserSchema::class,
    ]);

    DB::table('urc_teams')->insert([
        ['id' => 1, 'manager_id' => 1, 'archived' => false],
        ['id' => 2, 'manager_id' => 1, 'archived' => false],
        ['id' => 3, 'manager_id' => 2, 'archived' => true],
        ['id' => 4, 'manager_id' => 2, 'archived' => false],
    ]);
    DB::table('urc_users')->insert([
        ['id' => 1, 'team_id' => 1],
        ['id' => 2, 'team_id' => 3],
        ['id' => 3, 'team_id' => null],
    ]);
    DB::table('urc_docs')->insert([['id' => 10], ['id' => 11]]);
});

afterEach(function () {
    config()->set('warrant.global', []);
});

/**
 * @param array<string, string|RuleSetNode> $syntaxByKey
 */
function bindUrcRules(array $syntaxByKey): void
{
    $sets = [];
    foreach ($syntaxByKey as $key => $syntax) {
        $sets[$key] = $syntax instanceof RuleSetNode ? $syntax : WarrantSyntax::parse($syntax)->validateWithoutSchemas()->scopedTo($key);
    }

    app()->instance(IRuleProvider::class, new class($sets) implements IRuleProvider {
        /** @param array<string, RuleSetNode> $sets */
        public function __construct(private array $sets) {}

        public function rules(RuleProviderContext $context): RuleSetNode
        {
            return $this->sets[$context->schemaKey] ?? new RuleSetNode(nameNode($context->schemaKey), [], SyntaxLocation::noProducer());
        }
    });

    Warrant::flush();
}

function urcUser(int $id): UrcUser
{
    return UrcUser::query()->findOrFail($id);
}

function urcDocsSql(int $userId, string $ability = 'view'): string
{
    return normalizeWarrantSql(Warrant::guard(urcUser($userId))->forSchema(UrcDocSchema::class)
        ->filterQuery(DB::table('urc_docs'), $ability, AbilityMatchMode::ALL, [])
        ->toRawSql());
}

/**
 * @return list<int>
 */
function urcDocIds(int $userId, string $ability = 'view'): array
{
    return Warrant::guard(urcUser($userId))->forSchema(UrcDocSchema::class)
        ->filterQuery(DB::table('urc_docs'), $ability, AbilityMatchMode::ALL, [])
        ->orderBy('id')
        ->pluck('id')
        ->all();
}

/**
 * @return list<int>
 */
function urcTeamIds(int $userId, string $ability = 'view'): array
{
    return Warrant::guard(urcUser($userId))->forSchema(UrcTeamSchema::class)
        ->filterQuery(DB::table('urc_teams'), $ability, AbilityMatchMode::ALL, [])
        ->orderBy('id')
        ->pluck('id')
        ->all();
}

/**
 * @return list<int>
 */
function urcUserIdsWho(string $ability, string $schemaKey): array
{
    return Warrant::filterUsers(UrcUser::query(), $ability, $schemaKey)->orderBy('id')->pluck('id')->all();
}

// -- the SQL ------------------------------------------------------------------

it('compiles a user relation to an exists over the target\'s rows that mentions nothing from the host query', function () {
    bindUrcRules([
        'urc_docs' => 'if can(view for their home_team) they can view',
        'urc_teams' => 'if is_active they can view',
    ]);

    expect(urcDocsSql(1))->toBe(normalizeWarrantSql(<<<'SQL'
        select * from "urc_docs" where (
            exists (
                select * from "urc_teams"
                where "urc_teams"."id" = (select "urc_users"."team_id" from "urc_users" where "urc_users"."id" = 1)
                    and (not ("urc_teams"."archived" = 1))
            )
        )
    SQL));
});

it('builds the same hop from Build::can()->their() as from rule text', function () {
    bindUrcRules([
        'urc_docs' => 'if can(view for their home_team) they can view',
        'urc_teams' => 'if is_active they can view',
    ]);
    $text = urcDocsSql(1);

    bindUrcRules([
        'urc_docs' => new RuleSetNode(nameNode('urc_docs'), [Build::rule()->ifCan(Build::can('view')->their('home_team'))->theyCan('view')->toRule()], SyntaxLocation::noProducer()),
        'urc_teams' => 'if is_active they can view',
    ]);

    expect(urcDocsSql(1))->toBe($text);
});

// -- what it answers ----------------------------------------------------------

it('grants on every row when the user\'s related row passes, and on none when it does not', function () {
    bindUrcRules([
        'urc_docs' => 'if can(view for their home_team) they can view',
        'urc_teams' => 'if is_active they can view',
    ]);

    expect(urcDocIds(1))->toBe([10, 11])
        ->and(urcDocIds(2))->toBe([])
        ->and(urcDocIds(3))->toBe([]);
});

it('negates a user relation as a whole', function () {
    bindUrcRules([
        'urc_docs' => 'if not can(view for their home_team) they can view',
        'urc_teams' => 'if is_active they can view',
    ]);

    expect(urcDocIds(1))->toBe([])
        ->and(urcDocIds(2))->toBe([10, 11])
        ->and(urcDocIds(3))->toBe([10, 11]);
});

it('answers a check with no row, on a schema with no rows', function () {
    bindUrcRules([
        'urc_settings' => 'if can(manage for any of their managed_teams) they can manage',
        'urc_teams' => 'if is_active they can manage',
    ]);

    expect(Warrant::guard(urcUser(1))->forSchema(UrcSettingsSchema::class)->can('manage'))->toBeTrue()
        ->and(Warrant::guard(urcUser(2))->forSchema(UrcSettingsSchema::class)->can('manage'))->toBeTrue()
        ->and(Warrant::guard(urcUser(3))->forSchema(UrcSettingsSchema::class)->can('manage'))->toBeFalse();
});

it('asks every related row with all of, and grants nothing when there are none', function () {
    bindUrcRules([
        'urc_settings' => 'if can(manage for all of their managed_teams) they can manage',
        'urc_teams' => 'if is_active they can manage',
    ]);

    expect(Warrant::guard(urcUser(1))->forSchema(UrcSettingsSchema::class)->can('manage'))->toBeTrue()
        ->and(Warrant::guard(urcUser(2))->forSchema(UrcSettingsSchema::class)->can('manage'))->toBeFalse()
        ->and(Warrant::guard(urcUser(3))->forSchema(UrcSettingsSchema::class)->can('manage'))->toBeFalse();
});

it('compiles a check(...) over a user relation against the target\'s conditions', function () {
    bindUrcRules(['urc_docs' => 'if check(is_active for their home_team) they can view']);

    expect(urcDocIds(1))->toBe([10, 11])
        ->and(urcDocIds(2))->toBe([]);
});

it('lets a check(...) predicate name the related rows by the relation', function () {
    bindUrcRules(['urc_docs' => 'if check(managed_by(@column home_team.manager_id) for their home_team) they can view']);

    expect(urcDocsSql(1))->toContain('"urc_teams"."manager_id" = "urc_teams"."manager_id"')
        ->and(urcDocIds(1))->toBe([10, 11])
        ->and(urcDocIds(3))->toBe([]);
});

it('follows a global\'s user relation from text that global answers with', function () {
    bindUrcRules(['urc_docs' => 'if on_an_active_team they can view']);

    expect(urcDocIds(1))->toBe([10, 11])
        ->and(urcDocIds(2))->toBe([10, 11])
        ->and(urcDocIds(3))->toBe([]);
});

// -- a filter over users ------------------------------------------------------

it('correlates a user relation to each row of a users query', function () {
    bindUrcRules([
        'urc_settings' => 'if can(manage for all of their managed_teams) they can manage',
        'urc_teams' => 'if is_active they can manage',
    ]);

    expect(urcUserIdsWho('manage', 'urc_settings'))->toBe([1]);
});

it('correlates a user relation to the users query\'s rows in the SQL', function () {
    bindUrcRules([
        'urc_settings' => 'if can(manage for their home_team) they can manage',
        'urc_teams' => 'if is_active they can manage',
    ]);

    expect(normalizeWarrantSql(Warrant::filterUsers(UrcUser::query(), 'manage', 'urc_settings')->toRawSql()))
        ->toBe(normalizeWarrantSql(<<<'SQL'
            select * from "urc_users" where (
                exists (
                    select * from "urc_teams"
                    where "urc_teams"."id" = "urc_users"."team_id"
                        and (not ("urc_teams"."archived" = 1))
                )
            )
        SQL));
});

it('renames a hop into the users table, so the user\'s columns still name the users query\'s rows', function () {
    bindUrcRules([
        'urc_settings' => 'if can(view for any of their teammates) they can manage',
        'urc_users' => 'if is_on_team(3) they can view',
    ]);

    $sql = normalizeWarrantSql(Warrant::filterUsers(UrcUser::query(), 'manage', 'urc_settings')->toRawSql());

    expect($sql)->toContain('select * from "urc_users" as "urc_users_1"')
        ->and($sql)->toContain('"urc_users_1"."team_id" = "urc_users"."team_id"')
        ->and(urcUserIdsWho('manage', 'urc_settings'))->toBe([2]);
});

// -- reachability -------------------------------------------------------------

it('follows a user relation to the target\'s rules when asking whether an ability is reachable', function () {
    bindUrcRules([
        'urc_docs' => 'if can(manage for their home_team) they can edit',
        'urc_teams' => 'they cannot manage',
    ]);

    expect(Warrant::guard(urcUser(1))->forSchema(UrcDocSchema::class)->reachabilityOf('edit'))->toBe(Reachability::NEVER);
});

it('denies on every row when the user\'s related row passes, and a user with no related row is not denied', function () {
    bindUrcRules([
        'urc_docs' => "they can view\nif can(view for their home_team) they cannot view",
        'urc_teams' => 'if is_active they can view',
    ]);

    expect(urcDocsSql(1))->toContain('not exists (select * from "urc_teams" where "urc_teams"."id" = (select "urc_users"."team_id" from "urc_users" where "urc_users"."id" = 1)')
        ->and(urcDocIds(1))->toBe([])
        ->and(urcDocIds(2))->toBe([10, 11])
        ->and(urcDocIds(3))->toBe([10, 11]);
});

it('answers a check on one row and a check with no row alike, since the hop starts from the user', function () {
    bindUrcRules([
        'urc_docs' => 'if can(view for their home_team) they can view',
        'urc_teams' => 'if is_active they can view',
    ]);

    $first = Warrant::guard(urcUser(1))->forSchema(UrcDocSchema::class);
    $second = Warrant::guard(urcUser(2))->forSchema(UrcDocSchema::class);

    expect($first->can('view', UrcDoc::query()->findOrFail(10)))->toBeTrue()
        ->and($first->can('view'))->toBeTrue()
        ->and($second->can('view', UrcDoc::query()->findOrFail(10)))->toBeFalse()
        ->and($second->can('view'))->toBeFalse();
});

it('renames a hop into the table already in scope, and still reads the user\'s own row', function () {
    bindUrcRules(['urc_teams' => "if can(view for their my_team) they can manage\nif is_active they can view"]);

    expect(normalizeWarrantSql(Warrant::guard(urcUser(1))->forSchema(UrcTeamSchema::class)
        ->filterQuery(DB::table('urc_teams'), 'manage', AbilityMatchMode::ALL, [])->toRawSql()))
        ->toContain('exists (select * from "urc_teams" as "urc_teams_1" where "urc_teams_1"."id" = (select "urc_users"."team_id" from "urc_users" where "urc_users"."id" = 1) and (not ("urc_teams_1"."archived" = 1)))')
        ->and(urcTeamIds(1, 'manage'))->toBe([1, 2, 3, 4])
        ->and(urcTeamIds(2, 'manage'))->toBe([]);
});

it('hands the reference\'s with map to the relation as its context', function (string $rules, array $ids) {
    bindUrcRules([
        'urc_docs' => $rules,
        'urc_teams' => 'if is_active they can view',
    ]);

    expect(urcDocIds(1))->toBe($ids);
})->with([
    'above team 3, which leaves only team 4, which is active' => ['if can(view for all of their teams_above with min = 3) they can view', [10, 11]],
    'above team 2, which takes in the archived team 3' => ['if can(view for all of their teams_above with min = 2) they can view', []],
    'the target\'s default context, every team' => ['if can(view for all of their teams_above) they can view', []],
]);

it('names the related rows by the alias in the SQL, and by nothing else', function () {
    bindUrcRules(['urc_docs' => 'if check(managed_by(@column ht.manager_id) for their home_team as ht) they can view']);

    expect(urcDocsSql(1))->toContain('select * from "urc_teams" as "ht" where "ht"."id" = (select "urc_users"."team_id" from "urc_users" where "urc_users"."id" = 1) and ("ht"."manager_id" = "ht"."manager_id")')
        ->and(urcDocIds(1))->toBe([10, 11])
        ->and(urcDocIds(3))->toBe([]);
});

it('follows the schema\'s own relation over a global one of the same name', function () {
    bindUrcRules(['urc_docs' => 'if check(is_active for their home_team) they can view']);

    /* The docs home_team is the user's own team, the global one the teams the
       user manages. User 2 is on archived team 3 and manages active team 4. */
    expect(urcDocIds(1))->toBe([10, 11])
        ->and(urcDocIds(2))->toBe([]);
});

it('follows a user relation from inside another hop, from the same user, into the users table', function () {
    bindUrcRules([
        'urc_settings' => 'if can(view for any of their managed_teams) they can manage',
        'urc_teams' => 'if can(view for any of their coworkers) they can view',
        'urc_users' => 'if is_on_team(3) they can view',
    ]);

    expect(normalizeWarrantSql(Warrant::filterUsers(UrcUser::query(), 'manage', 'urc_settings')->toRawSql()))
        ->toContain('select * from "urc_users" as "urc_users_1" where "urc_users_1"."team_id" = "urc_users"."team_id"')
        ->and(urcUserIdsWho('manage', 'urc_settings'))->toBe([2])
        ->and(Warrant::guard(urcUser(1))->forSchema(UrcSettingsSchema::class)->can('manage'))->toBeFalse()
        ->and(Warrant::guard(urcUser(2))->forSchema(UrcSettingsSchema::class)->can('manage'))->toBeTrue();
});

it('grants no user every one of no related rows, under not as well', function () {
    bindUrcRules([
        'urc_settings' => 'if not can(manage for all of their managed_teams) they can manage',
        'urc_teams' => 'if is_active they can manage',
    ]);

    /* User 1 manages two active teams; user 2 an archived one; user 3 none. */
    expect(urcUserIdsWho('manage', 'urc_settings'))->toBe([2, 3]);
});

it('refuses a cycle that runs through user relations, and finds it maybe reachable', function () {
    bindUrcRules([
        'urc_docs' => 'if can(view for their home_team) they can view',
        'urc_teams' => 'if can(view for any of their global_docs) they can view',
    ]);

    expect(fn () => urcDocIds(1))->toThrow(CrossSchemaCycleException::class, '[urc_docs:view] re-entered')
        ->and(Warrant::guard(urcUser(1))->forSchema(UrcDocSchema::class)->reachabilityOf('view'))->toBe(Reachability::MAYBE);
});

// -- text a global schema answers with ------------------------------------------

it('follows a global template\'s relation, not the including schema\'s of the same name, inside a when block too', function (string $rules) {
    bindUrcRules([
        'urc_docs' => $rules,
        'urc_teams' => 'if is_active they can view',
    ]);

    /* The global home_team is the teams the user manages; the docs one is the
       user's own team. User 2 manages team 4, which is active, and is on team 3,
       which is archived. */
    expect(urcDocIds(2))->toBe([10, 11])
        ->and(urcDocIds(3))->toBe([]);
})->with([
    'included' => '@include via_global_home for view',
    'included in a when block' => 'when everyone { @include via_global_home for view }',
    'included in an otherwise' => 'when no_one { they can edit } otherwise { @include via_global_home for view }',
]);

it('reads a global derived condition\'s body among the globals inside a when block', function () {
    bindUrcRules([
        'urc_docs' => 'when everyone { if home_is_active they can view }',
        'urc_teams' => 'if is_active they can view',
    ]);

    expect(urcDocIds(1))->toBe([10, 11])
        ->and(urcDocIds(2))->toBe([10, 11])
        ->and(urcDocIds(3))->toBe([]);
});

it('denies through a global template\'s relation inside a when block', function () {
    bindUrcRules([
        'urc_docs' => "they can view\nwhen everyone { @include not_via_global_home for view }",
        'urc_teams' => 'if is_active they can view',
    ]);

    /* User 2's own team is archived, but a team the user manages is active. */
    expect(urcDocIds(1))->toBe([])
        ->and(urcDocIds(2))->toBe([])
        ->and(urcDocIds(3))->toBe([10, 11]);
});

it('reads the names in a global template\'s check(...) predicate against the schema it names, inside a when block', function () {
    bindUrcRules([
        'urc_docs' => 'when everyone { @include when_team_one_checks for view }',
        'urc_teams' => 'they can view',
    ]);

    expect(urcDocIds(1))->toBe([10, 11])
        ->and(urcDocIds(3))->toBe([]);
});

it('follows a global template\'s relation to the schema it reaches, inside a when block, in reachability as in compiling', function () {
    bindUrcRules([
        'urc_docs' => 'when everyone { @include via_global_crew for view }',
        'urc_teams' => 'they can view',
        'urc_users' => 'they cannot view',
    ]);

    /* The global crew reaches users, who can never be viewed; the docs crew
       reaches teams, which always can. */
    expect(Warrant::guard(urcUser(1))->forSchema(UrcDocSchema::class)->reachabilityOf('view'))->toBe(Reachability::NEVER)
        ->and(urcDocIds(1))->toBe([]);

    bindUrcRules([
        'urc_docs' => 'if can(view for their crew) they can view',
        'urc_teams' => 'they can view',
        'urc_users' => 'they cannot view',
    ]);

    expect(Warrant::guard(urcUser(1))->forSchema(UrcDocSchema::class)->reachabilityOf('view'))->not->toBe(Reachability::NEVER)
        ->and(urcDocIds(1))->toBe([10, 11]);
});

it('resolves a global template\'s condition among the globals, not the including schema, inside a when block too', function (string $rules) {
    bindUrcRules(['urc_docs' => $rules]);

    expect(urcDocIds(1))->toBe([10, 11])
        ->and(urcDocIds(3))->toBe([]);
})->with([
    'included' => '@include with_a_team for view',
    'included in a when block' => 'when everyone { @include with_a_team for view }',
]);

// -- what is refused ----------------------------------------------------------

it('refuses a user relation that joins', function () {
    bindUrcRules([
        'urc_docs' => 'if can(view for their joined) they can view',
        'urc_teams' => 'they can view',
    ]);

    expect(fn () => urcDocIds(1))
        ->toThrow(InvalidArgumentException::class, 'User relation [joined] on schema [UrcDocSchema] may only add where clauses, but it emitted a [join]');
});

it('refuses a user relation for a user that is not saved, which has no row to read', function () {
    bindUrcRules([
        'urc_docs' => 'if can(view for their home_team) they can view',
        'urc_teams' => 'if is_active they can view',
    ]);

    $unsaved = new UrcUser;
    $unsaved->team_id = 1;

    expect(fn () => Warrant::guard($unsaved)->forSchema(UrcDocSchema::class)
        ->filterQuery(DB::table('urc_docs'), 'view', AbilityMatchMode::ALL, [])->get())
        ->toThrow(BadMethodCallException::class, 'has no key: it is not saved.');
});

it('refuses a user relation that narrows nothing', function () {
    bindUrcRules([
        'urc_docs' => 'if can(view for any of their everything) they can view',
        'urc_teams' => 'they can view',
    ]);

    expect(fn () => urcDocIds(1))
        ->toThrow(InvalidArgumentException::class, 'User relation [everything] on schema [UrcDocSchema] added no where clause');
});

// -- fixtures -----------------------------------------------------------------

class UrcUser extends User
{
    use HasWarrantSchema;

    protected $table = 'urc_users';

    public $timestamps = false;

    public static function warrantSchema(): string
    {
        return UrcUserSchema::class;
    }
}

class UrcUserSchema extends ModelSchema
{
    public const model = UrcUser::class;

    #[Ability]
    public const VIEW = 'view';

    #[RowCondition]
    public function isOnTeam(RowConditionContext $c, int $teamId): BuilderContract
    {
        return $c->query->where($c->column('team_id'), $teamId);
    }
}

class UrcTeam extends Model
{
    use HasWarrantSchema;

    protected $table = 'urc_teams';

    public static function warrantSchema(): string
    {
        return UrcTeamSchema::class;
    }
}

class UrcDoc extends Model
{
    use HasWarrantSchema;

    protected $table = 'urc_docs';

    public static function warrantSchema(): string
    {
        return UrcDocSchema::class;
    }
}

class UrcTeamSchema extends ModelSchema
{
    public const model = UrcTeam::class;

    #[Ability]
    public const VIEW = 'view';

    #[Ability]
    public const MANAGE = 'manage';

    #[RowCondition]
    public function isArchived(RowConditionContext $c): BuilderContract
    {
        return $c->query->where($c->column('archived'), true);
    }

    #[DerivedCondition]
    public function isActive(): string
    {
        return 'not is_archived';
    }

    #[RowCondition]
    public function managedBy(RowConditionContext $c, mixed $managerId): BuilderContract
    {
        return $c->query->where($c->column('manager_id'), $managerId);
    }

    public function defaultContext(): array
    {
        return ['min' => 0];
    }

    /** Reaches teams' own table, from a team's rules. */
    #[UserRelationToOne(UrcTeamSchema::class)]
    public function myTeam(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('id'), $c->userColumn('team_id'));
    }
}

class UrcDocSchema extends ModelSchema
{
    public const model = UrcDoc::class;

    #[Ability]
    public const VIEW = 'view';

    #[Ability]
    public const EDIT = 'edit';

    #[UserRelationToOne(UrcTeamSchema::class)]
    public function homeTeam(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('id'), $c->userColumn('team_id'));
    }

    #[UserRelationToMany(UrcTeamSchema::class)]
    public function everything(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }

    #[UserRelationToOne(UrcTeamSchema::class)]
    public function joined(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->join('urc_users', 'urc_users.team_id', '=', 'urc_teams.id')->where($c->relatedColumn('id'), 1);
    }

    /** The teams numbered above the `min` the reference's context gives. */
    #[UserRelationToMany(UrcTeamSchema::class)]
    public function teamsAbove(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('id'), '>', $c->context['min']);
    }

    /** Named like the global's crew, which reaches users. */
    #[UserRelationToOne(UrcTeamSchema::class)]
    public function crew(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('id'), $c->userColumn('team_id'));
    }

    /** Named like the global's condition, and never true. */
    #[RowCondition]
    public function hasATeam(RowConditionContext $c): BuilderContract
    {
        return $c->query->where($c->column('id'), '<', 0);
    }
}

class UrcSettingsSchema extends RowlessSchema
{
    #[Ability]
    public const MANAGE = 'manage';

    #[UserRelationToOne(UrcTeamSchema::class)]
    public function homeTeam(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('id'), $c->userColumn('team_id'));
    }

    #[UserRelationToMany(UrcUserSchema::class)]
    public function teammates(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('team_id'), $c->userColumn('team_id'));
    }
}

class UrcGlobalSchema extends GlobalSchema
{
    #[UserRelationToMany(UrcTeamSchema::class)]
    public function managedTeams(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('manager_id'), $c->userColumn('id'));
    }

    #[DerivedCondition]
    public function onAnActiveTeam(): string
    {
        return 'check(is_active for any of their managed_teams)';
    }

    /** The users on the user's own team, the user included. */
    #[UserRelationToMany(UrcUserSchema::class)]
    public function coworkers(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('team_id'), $c->userColumn('team_id'));
    }

    #[UserRelationToMany(UrcDocSchema::class)]
    public function globalDocs(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('id'), '>', 0);
    }

    /** Named like the docs schema's relation, which is the user's own team. */
    #[UserRelationToMany(UrcTeamSchema::class, key: 'home_team')]
    public function teamsManaged(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('manager_id'), $c->userColumn('id'));
    }

    #[GlobalCondition]
    public function hasATeam(GlobalConditionContext $c): BuilderContract
    {
        return $c->query->whereNotNull($c->userColumn('team_id'));
    }

    #[GlobalCondition]
    public function everyone(GlobalConditionContext $c): bool
    {
        return true;
    }

    #[GlobalCondition]
    public function noOne(GlobalConditionContext $c): bool
    {
        return false;
    }

    #[RuleTemplate]
    public function viaGlobalHome(): string
    {
        return 'if check(is_active for any of their home_team) they can';
    }

    #[RuleTemplate]
    public function withATeam(): string
    {
        return 'if has_a_team they can';
    }

    /** Named like the docs schema's crew, which reaches teams. */
    #[UserRelationToMany(UrcUserSchema::class, key: 'crew')]
    public function usersOnMyTeam(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('team_id'), $c->userColumn('team_id'));
    }

    #[DerivedCondition]
    public function homeIsActive(): string
    {
        return 'check(is_active for any of their home_team)';
    }

    #[RuleTemplate]
    public function notViaGlobalHome(): string
    {
        return 'if check(is_active for any of their home_team) they cannot';
    }

    #[RuleTemplate]
    public function whenTeamOneChecks(): string
    {
        return 'if check(has_a_team for urc_teams(1)) they can';
    }

    #[RuleTemplate]
    public function viaGlobalCrew(): string
    {
        return 'if can(view for any of their crew) they can';
    }
}
