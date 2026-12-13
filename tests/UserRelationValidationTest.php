<?php

require_once __DIR__.'/Support/TestSupport.php';

use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Model;
use Warrant\DSL\Parsing\Positions\SyntaxLocation;
use Warrant\DSL\Parsing\ASTNodes\RuleSetNode;
use Warrant\Builders\WarrantRuleBuilder;
use Warrant\Builders\Build;
use Warrant\DSL\Expanding\DerivedConditionNode;
use Warrant\DSL\Parsing\ASTNodes\WarrantSyntax;
use Warrant\DSL\Parsing\Diagnostic;
use Warrant\DSL\Parsing\DiagnosticCode;
use Warrant\DSL\Validation\RuleValidationException;
use Warrant\Facades\Warrant;
use Warrant\HasWarrantSchema;
use Warrant\Schema\Abilities\Ability;
use Warrant\Schema\Conditions\Derived\DerivedCondition;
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
| User relations: validation and expansion
|--------------------------------------------------------------------------
|
| `for their <relation>` names a user relation the text can see: one the
| schema the text was written in declares, or one a global schema declares.
| Validation finds the relation, follows it to its target, and checks the
| ability or predicate against that target, as it does for a schema named by
| key. Expansion reads a check(...) predicate against the same target.
|
*/

beforeEach(function () {
    config()->set('warrant.global', [UvGlobalSchema::class]);
    useWarrantSchemas([
        'uv_docs' => UvDocSchema::class,
        'uv_teams' => UvTeamSchema::class,
        'uv_settings' => UvSettingsSchema::class,
        'uv_hiding' => UvHidingSchema::class,
    ]);
});

afterEach(function () {
    config()->set('warrant.global', []);
});

function validateUvDocSyntax(string $syntax, string $schemaKey = 'uv_docs'): void
{
    validateRegistered(WarrantSyntax::parse($syntax)->validateWithoutSchemas()->scopedTo($schemaKey));
}

/**
 * The diagnostics for $source written for $schemaKey, as [code, the text each
 * covers].
 *
 * @return list<array{0: DiagnosticCode, 1: string}>
 */
function uvDiagnostics(string $source, string $schemaKey = 'uv_docs'): array
{
    return array_map(
        static fn (Diagnostic $diagnostic): array => [
            $diagnostic->code,
            substr($source, $diagnostic->offset, $diagnostic->endOffset - $diagnostic->offset),
        ],
        analyzedDiagnostics($source, Warrant::registry(), $schemaKey),
    );
}

// -- what validates -----------------------------------------------------------

it('accepts a can(...) over a user relation, with a quantifier, an alias and a with map', function (string $syntax) {
    validateUvDocSyntax($syntax);

    expect(true)->toBeTrue();
})->with([
    'bare' => 'if can(view for their home_team) they can view',
    'quantified' => 'if can(view for all of their teams) they can view',
    'aliased' => 'if can(view for their home_team as t) they can view',
    'with a with map' => 'if can(view for their home_team with org = @context org) they can view',
]);

it('accepts a user relation a global schema declares, from any schema\'s rules', function (string $schemaKey) {
    validateUvDocSyntax('if can(view for their team) they can view', $schemaKey);

    expect(true)->toBeTrue();
})->with(['uv_docs', 'uv_teams']);

it('accepts a user relation in rules for a schema with no rows, which have no row to start from', function () {
    validateUvDocSyntax('if can(view for their team) they can manage', 'uv_settings');

    expect(true)->toBeTrue();
});

it('accepts a check(...) over a user relation, reading its predicate against the relation\'s target', function () {
    validateUvDocSyntax('if check(is_archived for their home_team) they cannot view');

    expect(true)->toBeTrue();
});

it('lets a check(...) predicate name the related rows by the relation, or by an alias', function (string $syntax) {
    validateUvDocSyntax($syntax);

    expect(true)->toBeTrue();
})->with([
    'by the relation' => 'if check(lead_is(@column home_team.lead_id) for their home_team) they can view',
    'by an alias' => 'if check(lead_is(@column t.lead_id) for their home_team as t) they can view',
    'the rule\'s own row beside it' => 'if check(lead_is(@column uv_docs.owner_id) for their home_team) they can view',
    'quantified' => 'if check(is_archived for any of their teams) they cannot view',
    'with a with map' => 'if check(is_archived for their home_team with org = @context org) they cannot view',
]);

it('follows a schema\'s own user relation over a global one of the same name', function () {
    validateUvDocSyntax('if can(view for their team) they can view', 'uv_hiding');

    expect(fn () => validateUvDocSyntax('if check(is_archived for their team) they can view', 'uv_hiding'))
        ->toThrow(InvalidArgumentException::class, 'Condition [is_archived] is declared by neither schema [uv_docs] nor any global schema.');

    validateUvDocSyntax('if check(is_archived for their team) they can view', 'uv_teams');
});

// -- what is refused ----------------------------------------------------------

it('reports a user relation no schema the text can see declares, over its name', function () {
    expect(uvDiagnostics('if can(view for their home_teem) they can view'))
        ->toBe([[DiagnosticCode::UnknownUserRelation, 'home_teem']]);

    expect(fn () => validateUvDocSyntax('if can(view for their home_teem) they can view'))
        ->toThrow(InvalidArgumentException::class, 'User relation [home_teem] is declared by neither schema [uv_docs] nor any global schema.');
});

it('suggests the user relations the text can see', function () {
    expect(fn () => validateUvDocSyntax('if can(view for their home_teem) they can view'))
        ->toThrow(InvalidArgumentException::class, 'home_team');
});

it('suggests a global schema\'s user relation from a schema that declares none', function () {
    expect(fn () => validateUvDocSyntax('if can(view for their teem) they can view', 'uv_teams'))
        ->toThrow(InvalidArgumentException::class, 'User relation [teem] is declared by neither schema [uv_teams] nor any global schema.')
        ->and(fn () => validateUvDocSyntax('if can(view for their teem) they can view', 'uv_teams'))
        ->toThrow(InvalidArgumentException::class, 'Did you mean [team]?');
});

it('reports a missing or reserved relation name after their, over where it belongs', function () {
    expect(uvDiagnostics('if check(is_archived for their) they can view'))->toBe([[DiagnosticCode::MissingName, ')']])
        ->and(uvDiagnostics('if can(view for their their) they can view'))->toBe([[DiagnosticCode::ReservedWordAsName, 'their']])
        ->and(uvDiagnostics('if their they can view'))->toBe([[DiagnosticCode::ReservedWordAsName, 'their']]);
});

it('does not find a user relation another keyed schema declares', function () {
    expect(uvDiagnostics('if can(view for their home_team) they can view', 'uv_teams'))
        ->toBe([[DiagnosticCode::UnknownUserRelation, 'home_team']]);
});

it('reports a user relation whose schema is not registered', function () {
    expect(uvDiagnostics('if can(view for their stray) they can view'))
        ->toBe([[DiagnosticCode::RelationTargetUnregistered, 'stray']]);

    expect(fn () => validateUvDocSyntax('if can(view for their stray) they can view'))
        ->toThrow(InvalidArgumentException::class, 'User relation [stray] reaches [UvStraySchema], which is not a registered schema.');
});

it('reports a user relation to a schema with no rows, over its name', function () {
    expect(uvDiagnostics('if can(manage for their settings) they can view'))
        ->toBe([[DiagnosticCode::RowTargetOnRowlessSchema, 'settings']]);

    expect(fn () => validateUvDocSyntax('if can(manage for their settings) they can view'))
        ->toThrow(InvalidArgumentException::class, 'User relation [settings] reaches schema [uv_settings], which has no rows for it to reach.');
});

it('reports a user relation to a global schema as reaching no rows, not as unregistered', function () {
    expect(uvDiagnostics('if can(view for their the_global) they can view'))
        ->toBe([[DiagnosticCode::RowTargetOnRowlessSchema, 'the_global']]);

    expect(fn () => validateUvDocSyntax('if can(view for their the_global) they can view'))
        ->toThrow(InvalidArgumentException::class, 'User relation [the_global] reaches global schema ['.UvGlobalSchema::class.'], which has no rows for it to reach.');
});

it('reports an ability the user relation\'s target does not declare', function () {
    expect(fn () => validateUvDocSyntax('if can(fly for their home_team) they can view'))
        ->toThrow(InvalidArgumentException::class, 'Ability [fly] is not declared by schema [uv_teams].');
});

it('reports a condition the user relation\'s target does not declare inside a check(...)', function () {
    expect(fn () => validateUvDocSyntax('if check(is_shiny for their home_team) they can view'))
        ->toThrow(InvalidArgumentException::class, 'is_shiny');
});

it('reports a @column naming a frame the predicate cannot see', function () {
    expect(uvDiagnostics('if check(lead_is(@column nowhere.lead_id) for their home_team) they can view'))
        ->toBe([[DiagnosticCode::ColumnNotInScope, '@column nowhere.lead_id']]);
});

it('names the related rows by the alias alone once one is given', function () {
    expect(uvDiagnostics('if check(lead_is(@column home_team.lead_id) for their home_team as t) they can view'))
        ->toBe([[DiagnosticCode::ColumnNotInScope, '@column home_team.lead_id']]);
});

it('refuses a user relation handle inside a check(...) predicate, as it refuses any for', function () {
    expect(fn () => validateUvDocSyntax('if check(can(view for their team) for uv_teams(@context id)) they can view'))
        ->toThrow(InvalidArgumentException::class, 'may not name a schema with for');
});

it('names the user relation when it refuses something inside its check(...) predicate', function () {
    expect(fn () => validateUvDocSyntax('if check(check(is_archived for uv_teams) for their home_team) they can view'))
        ->toThrow(
            InvalidArgumentException::class,
            'A check(...) may not be written inside the predicate of the check(...) for the schema user relation [home_team] reaches;',
        );
});

// -- text a global schema answers with ------------------------------------------

it('finds a global\'s user relation from the text that global answers with', function () {
    $expanded = expandedFor(
        WarrantSyntax::parse('if on_an_active_team they can view')->validateWithoutSchemas()->scopedTo('uv_docs'),
        new UvDocSchema,
    );

    $check = $expanded->ruleNodes()[0]->conditions->body;

    expect($check->predicate)->toBeInstanceOf(DerivedConditionNode::class)
        ->and($check->predicate->conditionKey->name)->toBe('is_active');
});

it('does not find a keyed schema\'s user relation from the text a global answers with', function () {
    expect(fn () => expandedFor(
        WarrantSyntax::parse('if on_a_home_team they can view')->validateWithoutSchemas()->scopedTo('uv_docs'),
        new UvDocSchema,
    ))->toThrow(
        RuleValidationException::class,
        'User relation [home_team] is declared by no global schema; the text global schema ['.UvGlobalSchema::class.'] answers with looks only in the global schemas.',
    );
});

it('finds a global\'s user relation from a template that global answers with, and only the globals\'', function () {
    $expanded = expandedFor(
        WarrantSyntax::parse('@include active_team_only for view')->validateWithoutSchemas()->scopedTo('uv_docs'),
        new UvDocSchema,
    );

    expect($expanded->ruleNodes())->toHaveCount(1);

    expect(fn () => expandedFor(
        WarrantSyntax::parse('@include home_team_only for view')->validateWithoutSchemas()->scopedTo('uv_docs'),
        new UvDocSchema,
    ))->toThrow(
        RuleValidationException::class,
        'User relation [home_team] is declared by no global schema; the text global schema ['.UvGlobalSchema::class.'] answers with looks only in the global schemas.',
    );
});

// -- how many rows a relation reaches -----------------------------------------

it('reports a user relation to many rows followed with no quantifier, over its name', function (string $source) {
    expect(uvDiagnostics($source))->toBe([[DiagnosticCode::UnquantifiedToManyRelation, 'teams']]);
})->with([
    'in a can(...)' => 'if can(view for their teams) they can view',
    'in a check(...)' => 'if check(is_archived for their teams) they cannot view',
    'under not' => 'if not can(view for their teams) they can view',
    'with an alias and a with map' => 'if check(lead_is(@column t.lead_id) for their teams as t with org = @context org) they can view',
    'in a when block' => 'when can(view for their teams) { they can view }',
]);

it('says how to quantify a user relation to many rows', function () {
    expect(fn () => validateUvDocSyntax('if can(view for their teams) they can view'))->toThrow(
        InvalidArgumentException::class,
        "User relation [teams] may reach many rows; say whether any of them or all of them must pass, as 'any of their teams' or 'all of their teams'.",
    );
});

it('reports a quantifier before a user relation to one row, over the quantifier', function (string $source, string $quantifier) {
    expect(uvDiagnostics($source))->toBe([[DiagnosticCode::QuantifiedToOneRelation, $quantifier]]);
})->with([
    'any of in a can(...)' => ['if can(view for any of their home_team) they can view', 'any of'],
    'all of in a check(...)' => ['if check(is_archived for all of their home_team) they cannot view', 'all of'],
    'under not' => ['if not can(view for all of their home_team) they can view', 'all of'],
]);

it('says to drop a quantifier before a user relation to one row', function () {
    expect(fn () => validateUvDocSyntax('if can(view for all of their home_team) they can view'))->toThrow(
        InvalidArgumentException::class,
        "User relation [home_team] reaches one row, so there is nothing for 'all of' to count; write 'their home_team'.",
    );
});

it('accepts either quantifier before a user relation to many rows, and none before one to one row', function (string $source) {
    expect(uvDiagnostics($source))->toBe([]);
})->with([
    'any of' => 'if can(view for any of their teams) they can view',
    'all of' => 'if check(is_archived for all of their teams) they cannot view',
    'none' => 'if can(view for their home_team) they can view',
]);

it('holds the text a global schema answers with to how many rows its relations reach', function () {
    expect(fn () => expandedFor(
        WarrantSyntax::parse('@include every_team_only for view')->validateWithoutSchemas()->scopedTo('uv_docs'),
        new UvDocSchema,
    ))->toThrow(
        RuleValidationException::class,
        "User relation [team] reaches one row, so there is nothing for 'all of' to count; write 'their team'.",
    );
});

it('reports how many rows a user relation reaches beside what is wrong with its target', function (string $source, array $expected) {
    expect(uvDiagnostics($source))->toBe($expected);
})->with([
    'an unregistered target' => ['if can(view for all of their stray) they can view', [
        [DiagnosticCode::QuantifiedToOneRelation, 'all of'],
        [DiagnosticCode::RelationTargetUnregistered, 'stray'],
    ]],
    'a target with no rows' => ['if can(manage for any of their settings) they can view', [
        [DiagnosticCode::QuantifiedToOneRelation, 'any of'],
        [DiagnosticCode::RowTargetOnRowlessSchema, 'settings'],
    ]],
]);

it('reports each user relation of a rule that is quantified wrongly', function () {
    expect(uvDiagnostics('if can(view for their teams) and not check(is_archived for all of their home_team) they can view'))->toBe([
        [DiagnosticCode::UnquantifiedToManyRelation, 'teams'],
        [DiagnosticCode::QuantifiedToOneRelation, 'all of'],
    ]);
});

it('holds a rule the builder makes to how many rows its relations reach', function () {
    $validate = static fn (WarrantRuleBuilder $rule) => validateRegistered(
        new RuleSetNode(nameNode('uv_docs'), [$rule->toRule()], SyntaxLocation::noProducer()),
    );

    $validate(Build::rule()->ifCan(Build::can('view')->anyOfTheir('teams'))->theyCan('view'));
    $validate(Build::rule()->ifCan(Build::can('view')->their('home_team'))->theyCan('view'));

    expect(fn () => $validate(Build::rule()->ifCan(Build::can('view')->their('teams'))->theyCan('view')))
        ->toThrow(InvalidArgumentException::class, 'User relation [teams] may reach many rows')
        ->and(fn () => $validate(Build::rule()->ifCan(Build::can('view')->allOfTheir('home_team'))->theyCan('view')))
        ->toThrow(InvalidArgumentException::class, 'User relation [home_team] reaches one row');
});

// -- expansion ----------------------------------------------------------------

it('expands a check(...) predicate over a user relation against the relation\'s target', function () {
    $expanded = expandedFor(
        WarrantSyntax::parse('if check(is_active for their home_team) they can view')->validateWithoutSchemas()->scopedTo('uv_docs'),
        new UvDocSchema,
    );

    $predicate = $expanded->ruleNodes()[0]->conditions->predicate;

    expect($predicate)->toBeInstanceOf(DerivedConditionNode::class)
        ->and($predicate->conditionKey->name)->toBe('is_active');
});

// -- fixtures -----------------------------------------------------------------

class UvDoc extends Model
{
    use HasWarrantSchema;

    protected $table = 'uv_docs';

    public static function warrantSchema(): string
    {
        return UvDocSchema::class;
    }
}

class UvTeam extends Model
{
    use HasWarrantSchema;

    protected $table = 'uv_teams';

    public static function warrantSchema(): string
    {
        return UvTeamSchema::class;
    }
}

class UvTeamSchema extends ModelSchema
{
    public const model = UvTeam::class;

    #[Ability]
    public const VIEW = 'view';

    #[RowCondition]
    public function isArchived(RowConditionContext $c): BuilderContract
    {
        return $c->query->where($c->column('archived'), true);
    }

    #[RowCondition]
    public function leadIs(RowConditionContext $c, mixed $lead): BuilderContract
    {
        return $c->query->where($c->column('lead_id'), $lead);
    }

    #[DerivedCondition]
    public function isActive(): string
    {
        return 'not is_archived';
    }
}

class UvSettingsSchema extends RowlessSchema
{
    #[Ability]
    public const MANAGE = 'manage';
}

class UvStraySchema extends ModelSchema
{
    public const model = UvTeam::class;
}

class UvDocSchema extends ModelSchema
{
    public const model = UvDoc::class;

    #[Ability]
    public const VIEW = 'view';

    #[UserRelationToOne(UvTeamSchema::class)]
    public function homeTeam(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('id'), $c->userColumn('team_id'));
    }

    #[UserRelationToMany(UvTeamSchema::class)]
    public function teams(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('lead_id'), $c->userColumn('id'));
    }

    #[UserRelationToOne(UvStraySchema::class)]
    public function stray(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('id'), $c->userColumn('stray_id'));
    }

    #[UserRelationToOne(UvSettingsSchema::class)]
    public function settings(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }

    #[UserRelationToOne(UvGlobalSchema::class)]
    public function theGlobal(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }
}

/** Declares a `team` of its own, reaching documents, beside the global `team` reaching teams. */
class UvHidingSchema extends RowlessSchema
{
    #[Ability]
    public const VIEW = 'view';

    #[UserRelationToOne(UvDocSchema::class)]
    public function team(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('team_id'), $c->userColumn('team_id'));
    }
}

class UvGlobalSchema extends GlobalSchema
{
    #[UserRelationToOne(UvTeamSchema::class)]
    public function team(UserRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('id'), $c->userColumn('team_id'));
    }

    #[DerivedCondition]
    public function onAnActiveTeam(): string
    {
        return 'check(is_active for their team)';
    }

    #[DerivedCondition]
    public function onAHomeTeam(): string
    {
        return 'check(is_active for their home_team)';
    }

    #[RuleTemplate]
    public function activeTeamOnly(): string
    {
        return 'if check(is_active for their team) they can';
    }

    #[RuleTemplate]
    public function homeTeamOnly(): string
    {
        return 'if check(is_active for their home_team) they can';
    }

    #[RuleTemplate]
    public function everyTeamOnly(): string
    {
        return 'if check(is_active for all of their team) they can';
    }
}
