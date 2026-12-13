<?php

require_once __DIR__.'/Support/TestSupport.php';

use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Model;
use Warrant\Builders\Build;
use Warrant\Builders\WarrantRuleBuilder;
use Warrant\DSL\Expanding\DerivedConditionNode;
use Warrant\DSL\Parsing\ASTNodes\RuleSetNode;
use Warrant\DSL\Parsing\ASTNodes\WarrantSyntax;
use Warrant\DSL\Parsing\Diagnostic;
use Warrant\DSL\Parsing\DiagnosticCode;
use Warrant\DSL\Parsing\Positions\SyntaxLocation;
use Warrant\DSL\Validation\RuleValidationException;
use Warrant\Facades\Warrant;
use Warrant\HasWarrantSchema;
use Warrant\Schema\Abilities\Ability;
use Warrant\Schema\Conditions\Derived\DerivedCondition;
use Warrant\Schema\Conditions\Row\RowCondition;
use Warrant\Schema\Conditions\Row\RowConditionContext;
use Warrant\Schema\Relations\RowRelationContext;
use Warrant\Schema\Relations\RowRelationToMany;
use Warrant\Schema\Relations\RowRelationToOne;
use Warrant\Schema\RuleTemplates\RuleTemplate;
use Warrant\Schema\Types\Classes\GlobalSchema;
use Warrant\Schema\Types\Classes\ModelSchema;
use Warrant\Schema\Types\Classes\RowlessSchema;

/*
|--------------------------------------------------------------------------
| Row relations: validation and expansion
|--------------------------------------------------------------------------
|
| `for its <relation>` names a row relation of the schema the rule is for.
| Validation finds the relation, follows it to its target, and checks the
| ability or predicate against that target, as it does for a schema named by
| key. Expansion reads a check(...) predicate against the same target.
|
*/

beforeEach(function () {
    useWarrantSchemas([
        'rv_docs' => RvDocSchema::class,
        'rv_folders' => RvFolderSchema::class,
        'rv_settings' => RvSettingsSchema::class,
    ]);
});

function validateDocSyntax(string $syntax): void
{
    validateRegistered(WarrantSyntax::parse($syntax)->validateWithoutSchemas()->scopedTo('rv_docs'));
}

/**
 * The diagnostics for $source written for rv_docs, as [code, the text each covers].
 *
 * @return list<array{0: DiagnosticCode, 1: string}>
 */
function docDiagnostics(string $source): array
{
    return array_map(
        static fn (Diagnostic $diagnostic): array => [
            $diagnostic->code,
            substr($source, $diagnostic->offset, $diagnostic->endOffset - $diagnostic->offset),
        ],
        analyzedDiagnostics($source, Warrant::registry(), 'rv_docs'),
    );
}

// -- what validates -----------------------------------------------------------

it('accepts a can(...) over a relation, with an alias and a with map', function (string $syntax) {
    validateDocSyntax($syntax);

    expect(true)->toBeTrue();
})->with([
    'bare' => 'if can(view for its folder) they can view',
    'aliased' => 'if can(view for its folder as f) they can view',
    'with a with map' => 'if can(view for its folder with org = @context org) they can view',
]);

it('accepts a check(...) over a relation, reading its predicate against the relation\'s target', function () {
    validateDocSyntax('if check(is_locked for its folder) they cannot view');

    expect(true)->toBeTrue();
});

it('lets a check(...) predicate name the related rows by the relation, or by an alias', function (string $syntax) {
    validateDocSyntax($syntax);

    expect(true)->toBeTrue();
})->with([
    'by the relation' => 'if check(owner_is(@column folder.owner) for its folder) they can view',
    'by an alias' => 'if check(owner_is(@column f.owner) for its folder as f) they can view',
    'the rule\'s own row beside it' => 'if check(owner_is(@column rv_docs.owner) for its folder) they can view',
]);

// -- what is refused ----------------------------------------------------------

it('reports a relation the schema does not declare, over its name', function () {
    expect(docDiagnostics('if can(view for its nope) they can view'))
        ->toBe([[DiagnosticCode::UnknownRowRelation, 'nope']]);

    expect(fn () => validateDocSyntax('if can(view for its nope) they can view'))
        ->toThrow(InvalidArgumentException::class, 'Schema [rv_docs] declares no row relation [nope].');
});

it('reports a relation whose schema is not registered', function () {
    expect(docDiagnostics('if can(view for its stray) they can view'))
        ->toBe([[DiagnosticCode::RelationTargetUnregistered, 'stray']]);

    expect(fn () => validateDocSyntax('if can(view for its stray) they can view'))
        ->toThrow(InvalidArgumentException::class, 'Row relation [stray] reaches [RvStraySchema], which is not a registered schema.');
});

it('reports a relation to a schema with no rows', function () {
    expect(fn () => validateDocSyntax('if can(manage for its settings) they can view'))
        ->toThrow(InvalidArgumentException::class, 'Row relation [settings] reaches schema [rv_settings], which has no rows for it to reach.');
});

it('reports a relation to a global schema as reaching no rows, not as unregistered', function () {
    config()->set('warrant.global', [RvGlobalSchema::class]);

    try {
        expect(docDiagnostics('if can(view for its the_global) they can view'))
            ->toBe([[DiagnosticCode::RowTargetOnRowlessSchema, 'the_global']]);

        expect(fn () => validateDocSyntax('if can(view for its the_global) they can view'))
            ->toThrow(InvalidArgumentException::class, 'Row relation [the_global] reaches global schema ['.RvGlobalSchema::class.'], which has no rows for it to reach.');
    } finally {
        config()->set('warrant.global', []);
    }
});

it('reports a relation to a global schema that is not listed as one as unregistered', function () {
    expect(fn () => validateDocSyntax('if can(view for its the_global) they can view'))
        ->toThrow(InvalidArgumentException::class, 'Row relation [the_global] reaches [RvGlobalSchema], which is not a registered schema.');
});

it('reports an ability the relation\'s target does not declare', function () {
    expect(fn () => validateDocSyntax('if can(fly for its folder) they can view'))
        ->toThrow(InvalidArgumentException::class, 'Ability [fly] is not declared by schema [rv_folders].');
});

it('reports a condition the relation\'s target does not declare inside a check(...)', function () {
    expect(fn () => validateDocSyntax('if check(is_shiny for its folder) they can view'))
        ->toThrow(InvalidArgumentException::class, 'is_shiny');
});

it('reports a @column naming a frame the predicate cannot see', function () {
    expect(docDiagnostics('if check(owner_is(@column nowhere.owner) for its folder) they can view'))
        ->toBe([[DiagnosticCode::ColumnNotInScope, '@column nowhere.owner']]);
});

it('refuses a relation handle inside a check(...) predicate, as it refuses any for', function () {
    expect(fn () => validateDocSyntax('if check(can(view for its folder) for rv_folders(@context id)) they can view'))
        ->toThrow(InvalidArgumentException::class, 'may not name a schema with for');
});

it('names the relation when it refuses something inside its check(...) predicate', function () {
    expect(fn () => validateDocSyntax('if check(check(is_locked for rv_folders) for its folder) they can view'))
        ->toThrow(
            InvalidArgumentException::class,
            'A check(...) may not be written inside the predicate of the check(...) for the schema row relation [folder] reaches;',
        );
});

// -- how many rows a relation reaches -----------------------------------------

it('reports a row relation to many rows followed with no quantifier, over its name', function (string $source) {
    expect(docDiagnostics($source))->toBe([[DiagnosticCode::UnquantifiedToManyRelation, 'folders']]);
})->with([
    'in a can(...)' => 'if can(view for its folders) they can view',
    'in a check(...)' => 'if check(is_locked for its folders) they cannot view',
    'under not' => 'if not can(view for its folders) they can view',
    'with an alias' => 'if check(owner_is(@column f.owner) for its folders as f) they can view',
    'in a when block' => 'when can(view for its folders) { they can view }',
]);

it('says how to quantify a row relation to many rows', function () {
    expect(fn () => validateDocSyntax('if can(view for its folders) they can view'))->toThrow(
        InvalidArgumentException::class,
        "Row relation [folders] may reach many rows; say whether any of them or all of them must pass, as 'any of its folders' or 'all of its folders'.",
    );
});

it('reports a quantifier before a row relation to one row, over the quantifier', function (string $source, string $quantifier) {
    expect(docDiagnostics($source))->toBe([[DiagnosticCode::QuantifiedToOneRelation, $quantifier]]);
})->with([
    'any of in a can(...)' => ['if can(view for any of its folder) they can view', 'any of'],
    'all of in a check(...)' => ['if check(is_locked for all of its folder) they cannot view', 'all of'],
    'spread over lines' => ["if can(view for all\n    of its folder) they can view", "all\n    of"],
]);

it('says to drop a quantifier before a row relation to one row', function () {
    expect(fn () => validateDocSyntax('if can(view for any of its folder) they can view'))->toThrow(
        InvalidArgumentException::class,
        "Row relation [folder] reaches one row, so there is nothing for 'any of' to count; write 'its folder'.",
    );
});

it('accepts either quantifier before a row relation to many rows', function (string $source) {
    expect(docDiagnostics($source))->toBe([]);
})->with([
    'any of' => 'if can(view for any of its folders) they can view',
    'all of' => 'if check(is_locked for all of its folders) they cannot view',
]);

it('says nothing of how many rows a relation reaches when the relation is unknown', function () {
    expect(docDiagnostics('if can(view for all of its nope) they can view'))
        ->toBe([[DiagnosticCode::UnknownRowRelation, 'nope']]);
});

it('reports how many rows a relation reaches beside what is wrong with its target', function (string $source, array $expected) {
    expect(docDiagnostics($source))->toBe($expected);
})->with([
    'an unregistered target' => ['if can(view for all of its stray) they can view', [
        [DiagnosticCode::QuantifiedToOneRelation, 'all of'],
        [DiagnosticCode::RelationTargetUnregistered, 'stray'],
    ]],
    'a target with no rows' => ['if can(view for any of its settings) they can view', [
        [DiagnosticCode::QuantifiedToOneRelation, 'any of'],
        [DiagnosticCode::RowTargetOnRowlessSchema, 'settings'],
    ]],
]);

it('reports each relation of a rule that is quantified wrongly, wherever it stands', function (string $source) {
    expect(docDiagnostics($source))->toBe([
        [DiagnosticCode::UnquantifiedToManyRelation, 'folders'],
        [DiagnosticCode::QuantifiedToOneRelation, 'any of'],
    ]);
})->with([
    'either side of an or' => 'if can(view for its folders) or check(is_locked for any of its folder) they can view',
    'a when block and its otherwise' => 'when can(view for its folders) { they can view } otherwise { if can(view for any of its folder) they can view }',
]);

it('holds what a schema\'s own template or derived condition answers with to how many rows its relations reach', function (string $source, string $message) {
    expect(fn () => expandedFor(WarrantSyntax::parse($source)->validateWithoutSchemas()->scopedTo('rv_docs'), new RvDocSchema))
        ->toThrow(RuleValidationException::class, $message);
})->with([
    'a template' => ['@include any_folder_viewable for view', "Rule template [RvDocSchema::anyFolderViewable] answered with a mistake: Row relation [folders] may reach many rows;"],
    'a derived condition' => ['if every_folder_viewable they can view', "Derived condition [RvDocSchema::everyFolderViewable] answered with a mistake: Row relation [folder] reaches one row, so there is nothing for 'all of' to count;"],
]);

it('holds a rule the builder makes to how many rows its relations reach', function () {
    $validate = static fn (WarrantRuleBuilder $rule) => validateRegistered(
        new RuleSetNode(nameNode('rv_docs'), [$rule->toRule()], SyntaxLocation::noProducer()),
    );

    $validate(Build::rule()->ifCan(Build::can('view')->allOfIts('folders'))->theyCan('view'));
    $validate(Build::rule()->ifCan(Build::can('view')->its('folder'))->theyCan('view'));

    expect(fn () => $validate(Build::rule()->ifCan(Build::can('view')->its('folders'))->theyCan('view')))
        ->toThrow(InvalidArgumentException::class, 'Row relation [folders] may reach many rows')
        ->and(fn () => $validate(Build::rule()->ifCan(Build::can('view')->anyOfIts('folder'))->theyCan('view')))
        ->toThrow(InvalidArgumentException::class, 'Row relation [folder] reaches one row');
});

// -- expansion ----------------------------------------------------------------

it('expands a check(...) predicate over a relation against the relation\'s target', function () {
    $expanded = expandedFor(
        WarrantSyntax::parse('if check(is_open for its folder) they can view')->validateWithoutSchemas()->scopedTo('rv_docs'),
        new RvDocSchema,
    );

    $predicate = $expanded->ruleNodes()[0]->conditions->predicate;

    expect($predicate)->toBeInstanceOf(DerivedConditionNode::class)
        ->and($predicate->conditionKey->name)->toBe('is_open');
});

// -- fixtures -----------------------------------------------------------------

class RvDoc extends Model
{
    use HasWarrantSchema;

    protected $table = 'rv_docs';

    public static function warrantSchema(): string
    {
        return RvDocSchema::class;
    }
}

class RvFolder extends Model
{
    use HasWarrantSchema;

    protected $table = 'rv_folders';

    public static function warrantSchema(): string
    {
        return RvFolderSchema::class;
    }
}

class RvFolderSchema extends ModelSchema
{
    public const model = RvFolder::class;

    #[Ability]
    public const VIEW = 'view';

    #[RowCondition]
    public function isLocked(RowConditionContext $c): BuilderContract
    {
        return $c->query->where($c->column('locked'), true);
    }

    #[RowCondition]
    public function ownerIs(RowConditionContext $c, mixed $owner): BuilderContract
    {
        return $c->query->where($c->column('owner'), $owner);
    }

    #[DerivedCondition]
    public function isOpen(): string
    {
        return 'not is_locked';
    }
}

class RvSettingsSchema extends RowlessSchema
{
    #[Ability]
    public const MANAGE = 'manage';
}

class RvStraySchema extends ModelSchema
{
    public const model = RvFolder::class;
}

class RvDocSchema extends ModelSchema
{
    public const model = RvDoc::class;

    #[Ability]
    public const VIEW = 'view';

    #[RowRelationToOne(RvFolderSchema::class)]
    public function folder(RowRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('id'), $c->ownColumn('folder_id'));
    }

    #[RowRelationToMany(RvFolderSchema::class)]
    public function folders(RowRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('owner'), $c->ownColumn('owner'));
    }

    /* Each answers with a relation quantified wrongly, which is found when the
       answer is expanded. */
    #[RuleTemplate]
    public function anyFolderViewable(): string
    {
        return 'if can(view for its folders) they can';
    }

    #[DerivedCondition]
    public function everyFolderViewable(): string
    {
        return 'can(view for all of its folder)';
    }

    #[RowRelationToOne(RvStraySchema::class)]
    public function stray(RowRelationContext $c): BuilderContract
    {
        return $c->relatedQuery->where($c->relatedColumn('id'), $c->ownColumn('stray_id'));
    }

    #[RowRelationToOne(RvSettingsSchema::class)]
    public function settings(RowRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }

    #[RowRelationToOne(RvGlobalSchema::class)]
    public function theGlobal(RowRelationContext $c): BuilderContract
    {
        return $c->relatedQuery;
    }
}

class RvGlobalSchema extends GlobalSchema
{
}
