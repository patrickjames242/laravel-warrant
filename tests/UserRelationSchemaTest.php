<?php

use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Warrant\DSL\Compiling\QueryFactory;
use Warrant\DSL\Resolution\GlobalSchemaId;
use Warrant\DSL\Resolution\KeyedSchemaId;
use Warrant\Registry\SchemaRegistry;
use Warrant\Schema\Abilities\Ability;
use Warrant\Schema\Conditions\Global\GlobalCondition;
use Warrant\Schema\Conditions\Global\GlobalConditionContext;
use Warrant\Schema\Conditions\UserRow;
use Warrant\Schema\Relations\RowRelationContext;
use Warrant\Schema\Relations\RowRelationToOne;
use Warrant\Schema\Relations\UserRelation;
use Warrant\Schema\Relations\UserRelationContext;
use Warrant\Schema\Relations\UserRelationToMany;
use Warrant\Schema\Relations\UserRelationToOne;
use Warrant\Schema\RuleTemplates\RuleTemplate;
use Warrant\Schema\Types\Classes\GlobalSchema;
use Warrant\Schema\Types\Classes\ModelSchema;
use Warrant\Schema\Types\Classes\RowlessSchema;
use Warrant\Schema\Vocabulary;
use Warrant\Support\StringableExpression;

require_once __DIR__.'/Support/TestSupport.php';

/*
|--------------------------------------------------------------------------
| User relations: the schema side
|--------------------------------------------------------------------------
|
| A user relation method says how the user a check is for reaches rows of
| another schema. These tests cover how a schema reads, refuses and invokes one,
| and how a relation is looked up by name.
|
*/

function urRelationContext(string $relatedTable): UserRelationContext
{
    $queries = QueryFactory::for(DB::table('users'));

    return new UserRelationContext(UserRow::forUsersQuery('users', $queries), DB::table($relatedTable), $relatedTable);
}

// -- reading relations --------------------------------------------------------

it('reads a user relation, named after its method unless it gives a key', function () {
    $schema = new UrDocSchema;

    expect(array_map(static fn ($relation): array => [$relation->key, $relation->methodName, $relation->targetSchemaClass], $schema->userRelations()))
        ->toBe([
            ['home_team', 'homeTeam', UrTeamSchema::class],
            ['managed', 'managedTeams', UrTeamSchema::class],
        ])
        ->and($schema->userRelation('home_team')?->methodName)->toBe('homeTeam')
        ->and($schema->userRelation('managed_teams'))->toBeNull();
});

it('reads user relations on every kind of schema, a global and a rowless one included', function () {
    expect(array_map(static fn ($relation): string => $relation->key, (new UrGlobalSchema)->userRelations()))->toBe(['team'])
        ->and(array_map(static fn ($relation): string => $relation->key, (new UrRowlessSchema)->userRelations()))->toBe(['team']);
});

it('holds a schema\'s user relations in its vocabulary', function () {
    $vocabulary = Vocabulary::of(new UrDocSchema);

    expect($vocabulary->userRelationKeys())->toBe(['home_team', 'managed'])
        ->and($vocabulary->userRelation('managed')?->targetSchemaClass)->toBe(UrTeamSchema::class)
        ->and($vocabulary->userRelation('missing'))->toBeNull()
        ->and($vocabulary->rowRelationKeys())->toBe(['home_team']);
});

it('reads how many rows a user relation reaches from the attribute that declares it', function () {
    $vocabulary = Vocabulary::of(new UrDocSchema);

    expect($vocabulary->userRelation('home_team')?->isToMany)->toBeFalse()
        ->and($vocabulary->userRelation('managed')?->isToMany)->toBeTrue();
});

it('reads a user relation a parent class or a trait declares, and none a child overrides without the attribute', function () {
    $keys = static fn (object $schema): array => array_map(static fn ($relation): string => $relation->key, $schema->userRelations());

    expect($keys(new UrChildSchema))->toBe(['team'])
        ->and($keys(new UrTraitSchema))->toBe(['trait_team'])
        ->and($keys(new UrOverridingChildSchema))->toBe([]);
});

it('reads no user relation from a method that is not public, or is static', function () {
    expect((new UrHiddenRelationsSchema)->userRelations())->toBe([]);
});

// -- invoking a relation ------------------------------------------------------

it('invokes a relation against the user\'s row, comparing as columns', function () {
    $schema = new UrDocSchema;
    $related = $schema->invokeUserRelation($schema->userRelation('home_team'), urRelationContext('ur_teams'));

    expect($related)->toBeInstanceOf(QueryBuilder::class)
        ->and($related->toSql())->toBe('select * from "ur_teams" where "ur_teams"."id" = "users"."team_id"')
        ->and($related->getBindings())->toBe([]);
});

it('names the related rows by the name the query gives them', function () {
    $c = urRelationContext('ur_teams_2');

    expect($c->relatedColumn('id'))->toBeInstanceOf(StringableExpression::class)
        ->and((string) $c->relatedColumn('id'))->toBe('"ur_teams_2"."id"')
        ->and((string) $c->userColumn('team_id'))->toBe('"users"."team_id"')
        ->and($c->user)->toBeNull();
});

it('refuses a relation that answers with anything but the query', function () {
    $schema = new UrBoolAnswerSchema;

    expect(fn () => $schema->invokeUserRelation($schema->userRelation('team'), urRelationContext('ur_teams')))
        ->toThrow(InvalidArgumentException::class, 'User relation [team] on schema [UrBoolAnswerSchema] must return the query it constrained; it returned a [bool].');
});

// -- refusing a relation declared wrongly -------------------------------------

it('refuses a user relation that takes more than its context', function () {
    expect(fn () => new UrExtraParameterSchema)
        ->toThrow(InvalidArgumentException::class, 'User relation [UrExtraParameterSchema::team] must take exactly one parameter, a ['.UserRelationContext::class.'].');
});

it('refuses a user relation whose parameter is a row relation\'s context', function () {
    expect(fn () => new UrWrongContextSchema)
        ->toThrow(InvalidArgumentException::class, 'User relation [UrWrongContextSchema::team] must take exactly one parameter');
});

it('refuses a user relation declared twice under one key', function () {
    expect(fn () => new UrDuplicateSchema)
        ->toThrow(InvalidArgumentException::class, 'Schema [UrDuplicateSchema] declares user relation [team] more than once.');
});

it('refuses a user relation named like a condition', function () {
    expect(fn () => new UrNamedLikeAConditionSchema)
        ->toThrow(InvalidArgumentException::class, 'Schema [UrNamedLikeAConditionSchema] declares [team] as both a condition and a user relation');
});

it('refuses one method declared as a user relation and a condition, row relation or rule template', function (string $schema, string $construct) {
    expect(fn () => new $schema)
        ->toThrow(InvalidArgumentException::class, "Method [{$schema}::team] cannot be both a user relation and {$construct}.");
})->with([
    'condition' => [UrConditionAndRelationSchema::class, 'a condition'],
    'row relation' => [UrRowAndUserRelationSchema::class, 'a row relation'],
    'rule template' => [UrTemplateAndRelationSchema::class, 'a rule template'],
]);

it('refuses a user relation attribute on matchKey', function () {
    expect(fn () => new UrRelationOnMatchKeySchema)
        ->toThrow(InvalidArgumentException::class, 'declares a vocabulary attribute on matchKey()');
});

it('refuses a user relation named by a word rule text reads as a keyword or a literal', function (string $schema, string $method, string $key) {
    expect(fn () => new $schema)->toThrow(
        InvalidArgumentException::class,
        "User relation [{$schema}::{$method}] is named [{$key}], which rule text reads as a keyword or a literal.",
    );
})->with([
    'a key of their' => [UrKeyedTheirSchema::class, 'team', 'their'],
    'a key of null' => [UrKeyedNullSchema::class, 'team', 'null'],
    'a method named all' => [UrMethodNamedAllSchema::class, 'all', 'all'],
]);

it('refuses a method marked with the user relation base, which says neither one nor many', function () {
    expect(fn () => (new UrBaseMarkedSchema)->userRelations())
        ->toThrow(InvalidArgumentException::class, 'Method [UrBaseMarkedSchema::team] is marked #[UserRelation], which does not say how many rows it reaches; use #[UserRelationToOne] or #[UserRelationToMany].');
});

it('refuses a method marked as a user relation to one and to many', function () {
    expect(fn () => (new UrOneAndManySchema)->userRelations())
        ->toThrow(InvalidArgumentException::class, 'Method [UrOneAndManySchema::team] declares more than one user relation.');
});

it('refuses an empty user relation key', function () {
    expect(fn () => new UserRelationToOne(UrTeamSchema::class, ''))
        ->toThrow(InvalidArgumentException::class, '#[UserRelationToOne] key cannot be empty.');
});

// -- looking a relation up by name --------------------------------------------

it('looks a relation up on the schema the text was written in, with its target\'s key', function () {
    $registry = new SchemaRegistry(['ur_docs' => UrDocSchema::class, 'ur_teams' => UrTeamSchema::class], [UrGlobalSchema::class]);
    $found = $registry->constructs()->userRelation('home_team', new KeyedSchemaId('ur_docs'));

    expect($found?->definition->methodName)->toBe('homeTeam')
        ->and($found?->targetKey)->toBe('ur_teams')
        ->and($found?->schemaClass())->toBe(UrDocSchema::class)
        ->and($found?->declaredIn())->toEqual(new KeyedSchemaId('ur_docs'));
});

it('finds a global schema\'s relation from text written in any schema, or in the global itself', function () {
    $registry = new SchemaRegistry(['ur_docs' => UrDocSchema::class, 'ur_teams' => UrTeamSchema::class], [UrGlobalSchema::class]);
    $fromKeyed = $registry->constructs()->userRelation('team', new KeyedSchemaId('ur_teams'));
    $fromGlobal = $registry->constructs()->userRelation('team', new GlobalSchemaId(UrGlobalSchema::class, $registry));

    expect($fromKeyed?->schemaClass())->toBe(UrGlobalSchema::class)
        ->and($fromKeyed?->targetKey)->toBe('ur_teams')
        ->and($fromGlobal?->schemaClass())->toBe(UrGlobalSchema::class);
});

it('finds no keyed schema\'s relation from text written in a global or another schema', function () {
    $registry = new SchemaRegistry(['ur_docs' => UrDocSchema::class, 'ur_teams' => UrTeamSchema::class], [UrGlobalSchema::class]);

    expect($registry->constructs()->userRelation('home_team', new KeyedSchemaId('ur_teams')))->toBeNull()
        ->and($registry->constructs()->userRelation('home_team', new GlobalSchemaId(UrGlobalSchema::class, $registry)))->toBeNull()
        ->and($registry->constructs()->userRelation('missing', new KeyedSchemaId('ur_docs')))->toBeNull();
});

it('lists the user relations text written in a schema can name, its own first', function () {
    $registry = new SchemaRegistry(['ur_docs' => UrDocSchema::class, 'ur_teams' => UrTeamSchema::class], [UrGlobalSchema::class]);

    expect($registry->constructs()->userRelationKeysFrom(new KeyedSchemaId('ur_docs')))->toBe(['home_team', 'managed', 'team'])
        ->and($registry->constructs()->userRelationKeysFrom(new KeyedSchemaId('ur_teams')))->toBe(['team']);
});

it('finds a relation whose target is not registered, with no target key', function () {
    $registry = new SchemaRegistry(['ur_docs' => UrDocSchema::class], []);

    expect($registry->constructs()->userRelation('home_team', new KeyedSchemaId('ur_docs'))?->targetKey)->toBeNull();
});

it('refuses two global schemas declaring the same user relation', function () {
    $registry = new SchemaRegistry([], [UrGlobalSchema::class, UrOtherGlobalSchema::class]);

    expect(fn () => $registry->constructs()->userRelation('team', new KeyedSchemaId('nowhere')))
        ->toThrow(LogicException::class, 'Global schemas [UrGlobalSchema] and [UrOtherGlobalSchema] both declare user relation [team]');
});

// -- fixtures -----------------------------------------------------------------

class UrDoc extends Model
{
    use \Warrant\HasWarrantSchema;

    protected $table = 'ur_docs';

    public static function warrantSchema(): string
    {
        return UrDocSchema::class;
    }
}

class UrTeam extends Model
{
    use \Warrant\HasWarrantSchema;

    protected $table = 'ur_teams';

    public static function warrantSchema(): string
    {
        return UrTeamSchema::class;
    }
}

class UrTeamSchema extends ModelSchema
{
    public const model = UrTeam::class;

    #[Ability]
    public const VIEW = 'view';
}

class UrDocSchema extends ModelSchema
{
    public const model = UrDoc::class;

    #[Ability]
    public const VIEW = 'view';

    /* A row relation and a user relation may share a name: `its home_team` and
       `their home_team` are told apart by the word before them. */
    #[RowRelationToOne(UrTeamSchema::class, key: 'home_team')]
    public function homeTeamOfTheDoc(RowRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('id'), $c->ownColumn('team_id'));
    }

    #[UserRelationToOne(UrTeamSchema::class)]
    public function homeTeam(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('id'), $c->userColumn('team_id'));
    }

    #[UserRelationToMany(UrTeamSchema::class, key: 'managed')]
    public function managedTeams(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('manager_id'), $c->userColumn('id'));
    }
}

class UrGlobalSchema extends GlobalSchema
{
    #[UserRelationToOne(UrTeamSchema::class)]
    public function team(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('id'), $c->userColumn('team_id'));
    }
}

class UrOtherGlobalSchema extends GlobalSchema
{
    #[UserRelationToOne(UrTeamSchema::class)]
    public function team(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }
}

class UrRowlessSchema extends RowlessSchema
{
    #[Ability]
    public const VIEW = 'view';

    #[UserRelationToOne(UrTeamSchema::class)]
    public function team(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }
}

class UrBoolAnswerSchema extends GlobalSchema
{
    #[UserRelationToOne(UrTeamSchema::class)]
    public function team(UserRelationContext $c): bool
    {
        return true;
    }
}

class UrExtraParameterSchema extends GlobalSchema
{
    #[UserRelationToOne(UrTeamSchema::class)]
    public function team(UserRelationContext $c, string $type): BuilderContract
    {
        return $c->relatedQuery;
    }
}

class UrWrongContextSchema extends ModelSchema
{
    public const model = UrDoc::class;

    #[UserRelationToOne(UrTeamSchema::class)]
    public function team(RowRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }
}

class UrDuplicateSchema extends GlobalSchema
{
    #[UserRelationToOne(UrTeamSchema::class)]
    public function team(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }

    #[UserRelationToOne(UrTeamSchema::class, key: 'team')]
    public function homeTeam(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }
}

class UrNamedLikeAConditionSchema extends GlobalSchema
{
    #[GlobalCondition('team')]
    public function onATeam(GlobalConditionContext $c): BuilderContract
    {
        return $c->query->whereNotNull($c->userColumn('team_id'));
    }

    #[UserRelationToOne(UrTeamSchema::class)]
    public function team(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }
}

class UrConditionAndRelationSchema extends GlobalSchema
{
    #[GlobalCondition]
    #[UserRelationToOne(UrTeamSchema::class)]
    public function team(GlobalConditionContext $c): BuilderContract
    {
        return $c->query;
    }
}

class UrRowAndUserRelationSchema extends ModelSchema
{
    public const model = UrDoc::class;

    #[RowRelationToOne(UrTeamSchema::class)]
    #[UserRelationToOne(UrTeamSchema::class)]
    public function team(RowRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }
}

class UrTemplateAndRelationSchema extends GlobalSchema
{
    #[RuleTemplate]
    #[UserRelationToOne(UrTeamSchema::class)]
    public function team(): string
    {
        return 'they can view';
    }
}

class UrRelationOnMatchKeySchema extends ModelSchema
{
    public const model = UrDoc::class;

    #[UserRelationToOne(UrTeamSchema::class)]
    public function matchKey(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }
}

class UrChildSchema extends UrGlobalSchema
{
}

class UrOverridingChildSchema extends UrGlobalSchema
{
    public function team(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }
}

trait DeclaresATeamRelation
{
    #[UserRelationToOne(UrTeamSchema::class)]
    public function traitTeam(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }
}

class UrTraitSchema extends GlobalSchema
{
    use DeclaresATeamRelation;
}

class UrHiddenRelationsSchema extends GlobalSchema
{
    #[UserRelationToOne(UrTeamSchema::class)]
    protected function hidden(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }

    #[UserRelationToOne(UrTeamSchema::class)]
    private function secret(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }

    #[UserRelationToOne(UrTeamSchema::class)]
    public static function shared(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }
}

class UrKeyedTheirSchema extends GlobalSchema
{
    #[UserRelationToOne(UrTeamSchema::class, key: 'their')]
    public function team(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }
}

class UrKeyedNullSchema extends GlobalSchema
{
    #[UserRelationToOne(UrTeamSchema::class, 'null')]
    public function team(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }
}

class UrMethodNamedAllSchema extends GlobalSchema
{
    #[UserRelationToOne(UrTeamSchema::class)]
    public function all(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }
}

class UrBaseMarkedSchema extends GlobalSchema
{
    #[UserRelation(UrTeamSchema::class)]
    public function team(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }
}

class UrOneAndManySchema extends GlobalSchema
{
    #[UserRelationToOne(UrTeamSchema::class)]
    #[UserRelationToMany(UrTeamSchema::class)]
    public function team(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }
}
