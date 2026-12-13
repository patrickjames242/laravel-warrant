<?php

require_once __DIR__.'/Support/TestSupport.php';

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Model;
use Warrant\DSL\Formatting\WarrantFormatter;
use Warrant\DSL\Parsing\ASTNodes\ConditionNode;
use Warrant\DSL\Parsing\ASTNodes\ConstantRef;
use Warrant\DSL\Parsing\ASTNodes\CrossSchemaConditionNode;
use Warrant\DSL\Parsing\ASTNodes\ExpandedSyntax;
use Warrant\DSL\Parsing\ASTNodes\LiteralNode;
use Warrant\DSL\Parsing\ASTNodes\SqlRef;
use Warrant\DSL\Parsing\ASTNodes\WarrantSyntax;
use Warrant\DSL\Parsing\BoundSyntax;
use Warrant\DSL\Parsing\DiagnosticCode;
use Warrant\DSL\Parsing\WarrantSyntaxException;
use Warrant\DSL\Validation\RuleValidationException;
use Warrant\DSL\Validation\ValidationInput;
use Warrant\Facades\Warrant;
use Warrant\Rules\RuleProviderContext;
use Warrant\Schema\Abilities\Ability;
use Warrant\Schema\Conditions\Derived\DerivedCondition;
use Warrant\Schema\Conditions\Global\GlobalCondition;
use Warrant\Schema\Conditions\Global\GlobalConditionContext;
use Warrant\Schema\Conditions\Row\RowCondition;
use Warrant\Schema\Conditions\Row\RowConditionContext;
use Warrant\Schema\Constants\Constant;
use Warrant\Schema\Constants\ConstantName;
use Warrant\Schema\RuleTemplates\RuleTemplate;
use Warrant\Schema\Types\Classes\GlobalSchema;
use Warrant\Schema\Types\Classes\ModelSchema;
use Warrant\Schema\Types\Classes\RowlessSchema;
use Warrant\Schema\Vocabulary;

enum RcArgStatus: string
{
    case Open = 'open';
}

final class RcArgModulesSchema extends GlobalSchema
{
    #[Constant]
    public const PAYROLL_MODULE = 'payroll';

    #[Constant]
    public const SHARED = 'global';

    #[GlobalCondition]
    public function moduleEnabled(GlobalConditionContext $c, mixed $module): bool
    {
        return true;
    }

    #[DerivedCondition]
    public function payrollEnabled(): string
    {
        return 'module_enabled(shared)';
    }
}

class RcArgDoc extends Model
{
    use \Warrant\HasWarrantSchema;

    protected $table = 'rc_docs';

    public static function warrantSchema(): string
    {
        return RcArgDocSchema::class;
    }
}

class RcArgFolder extends Model
{
    use \Warrant\HasWarrantSchema;

    protected $table = 'rc_folders';

    public static function warrantSchema(): string
    {
        return RcArgFolderSchema::class;
    }
}

final class RcArgDocSchema extends ModelSchema
{
    public const model = RcArgDoc::class;

    /** @var list<mixed> The arguments every call to the `with_value` template was given. */
    public static array $templateArguments = [];

    #[Ability]
    public const VIEW = 'view';

    #[Ability]
    public const EDIT = 'edit';

    #[Constant]
    public const SHARED = 'own';

    #[Constant]
    public const STATUS = RcArgStatus::Open;

    #[Constant]
    public const LIMIT = 5;

    #[Constant]
    public const REVIEWERS = ['ann', 'bo'];

    #[Constant]
    public const STATUS_FILTER = "status = 'open'";

    #[Constant]
    public const LOCKED_MESSAGE = 'Locked for payroll.';

    #[RowCondition]
    public function hasValue(RowConditionContext $c, mixed $value): Builder
    {
        return $c->query->where($c->column('status'), $value);
    }

    #[RuleTemplate]
    public function withValue(mixed $value): string
    {
        self::$templateArguments[] = $value;

        return 'if has_value(:value) they can';
    }
}

final class RcArgFolderSchema extends ModelSchema
{
    public const model = RcArgFolder::class;

    #[Ability]
    public const VIEW = 'view';

    #[Constant]
    public const SHARED = 'folder';

    #[RowCondition]
    public function inScope(RowConditionContext $c, mixed $scope): Builder
    {
        return $c->query->where($c->column('scope'), $scope);
    }
}

enum RcLookupRole: string
{
    case Admin = 'admin';
}

final class RcLookupGlobalOneSchema extends GlobalSchema
{
    #[Constant]
    public const SHARED = 'global-one';

    #[Constant]
    public const GLOBAL_ONLY = 'global-only';

    #[Constant]
    public const GLOBAL_READERS = ['view'];

    /** @var list<mixed> */
    public static array $seen = [];

    #[GlobalCondition]
    public function moduleEnabled(GlobalConditionContext $c, mixed $module): bool
    {
        self::$seen[] = $module;

        return true;
    }

    #[GlobalCondition]
    public function isStaff(GlobalConditionContext $c): bool
    {
        return true;
    }

    #[DerivedCondition]
    public function globalUsesShared(): string
    {
        return 'module_enabled(shared)';
    }

    #[DerivedCondition]
    public function globalUsesKeyedOnly(): string
    {
        return 'module_enabled(keyed_only)';
    }

    #[DerivedCondition]
    public function globalChecksFolders(): string
    {
        return 'check(in_scope(shared) for lookup_folders)';
    }

    #[RuleTemplate]
    public function globalTemplateShared(): string
    {
        return 'if module_enabled(shared) they can';
    }

    #[RuleTemplate]
    public function globalTemplateKeyedOnly(): string
    {
        return 'if module_enabled(keyed_only) they can';
    }
}

final class RcLookupGlobalTwoSchema extends GlobalSchema
{
    #[Constant]
    public const SECOND_GLOBAL = 'second';
}

final class RcLookupDocSchema extends RowlessSchema
{
    public static string $rules = '';

    /** @var list<mixed> */
    public static array $seen = [];

    #[Ability]
    public const VIEW = 'view';

    #[Ability]
    public const EDIT = 'edit';

    #[Ability]
    public const APPROVE = 'approve';

    #[Constant]
    public const SHARED = 'docs';

    #[Constant]
    public const KEYED_ONLY = 'keyed-only';

    #[Constant]
    public const EDITORS = [self::VIEW, self::EDIT];

    #[Constant]
    public const ONE = self::APPROVE;

    #[Constant]
    public const NOTHING = null;

    #[Constant]
    public const FALSE_VALUE = false;

    #[Constant]
    public const ZERO = 0;

    #[Constant]
    public const EMPTY_STRING = '';

    #[Constant]
    public const EMPTY_LIST = [];

    #[Constant]
    public const NESTED = [[self::VIEW]];

    #[Constant]
    public const KEYED = ['a' => self::VIEW];

    #[Constant]
    public const ROLE = RcLookupRole::Admin;

    #[Constant]
    public const ROLES = [RcLookupRole::Admin];

    #[Constant]
    public const FLOAT_VALUE = 1.5;

    #[Constant]
    public const SQL_FRAGMENT = '1 = 1';

    #[Constant]
    public const MESSAGE = 'Not today.';

    #[Constant('has_value')]
    public const NAMED_LIKE_A_CONDITION = 'condition-named';

    #[Constant('lookup_folders')]
    public const NAMED_LIKE_A_SCHEMA = 'schema-named';

    #[GlobalCondition]
    public function hasValue(GlobalConditionContext $c, mixed $value): bool
    {
        self::$seen[] = $value;

        return true;
    }

    #[RuleTemplate]
    public function keyedTemplate(): string
    {
        return 'if has_value(shared) they can';
    }

    public function rules(RuleProviderContext $context): string
    {
        return self::$rules;
    }
}

final class RcLookupFolderSchema extends RowlessSchema
{
    #[Ability]
    public const VIEW = 'view';

    #[Ability]
    public const SHARE = 'share';

    #[Constant]
    public const SHARED = 'folders';

    #[Constant]
    public const ONE = self::SHARE;

    #[GlobalCondition]
    public function inScope(GlobalConditionContext $c, mixed $scope): bool
    {
        return true;
    }

    #[DerivedCondition]
    public function folderUsesShared(): string
    {
        return 'in_scope(shared)';
    }
}

final class RcLookupDuplicateGlobalSchema extends GlobalSchema
{
    #[Constant]
    public const GLOBAL_ONLY = 'again';
}

beforeEach(function () {
    config()->set('warrant.global', [RcArgModulesSchema::class]);
    useWarrantSchemas(['rc_docs' => RcArgDocSchema::class, 'rc_folders' => RcArgFolderSchema::class]);
    RcArgDocSchema::$templateArguments = [];
});

/**
 * $text, the rules of `rc_docs`, expanded.
 */
function rcExpanded(string $text): ExpandedSyntax
{
    return expandedFor(WarrantSyntax::parse($text)->validateWithoutSchemas()->scopedTo('rc_docs'), new RcArgDocSchema);
}

/**
 * The arguments of the first rule's condition, once expanded, as values.
 *
 * @return list<mixed>
 */
function rcArguments(string $text): array
{
    $condition = rcExpanded($text)->ruleNodes()[0]->conditions;

    return array_map(static fn (LiteralNode $argument): mixed => $argument->value, $condition->parameters);
}

/**
 * Every mistake $text makes as the rules of `rc_docs`, as [code, message].
 *
 * @return list<array{0: string, 1: string}>
 */
function rcMistakes(string $text): array
{
    return array_map(
        static fn ($mistake): array => [$mistake->code->value, $mistake->message],
        mistakesOf(asSchemaRules($text, 'rc_docs'), new ValidationInput(Warrant::registry())),
    );
}

// -- parsing -------------------------------------------------------------------

it('reads a bare name and a prefixed name as constants where an argument goes', function () {
    $condition = WarrantSyntax::parse('if has_value(shared, rc_folders.shared) they can view')
        ->validateWithoutSchemas()->scopedTo('rc_docs')->entries[0]->conditions;

    expect($condition)->toBeInstanceOf(ConditionNode::class)
        ->and($condition->parameters[0])->toBeInstanceOf(ConstantRef::class)
        ->and($condition->parameters[0]->schema)->toBeNull()
        ->and($condition->parameters[0]->name->name)->toBe('shared')
        ->and($condition->parameters[1]->schema?->name)->toBe('rc_folders')
        ->and($condition->parameters[1]->written())->toBe('rc_folders.shared');
});

it('reads a constant as an @sql body and as a denial message', function () {
    $rule = WarrantSyntax::parse("if has_value(@sql status_filter) they cannot edit because locked_message")
        ->validateWithoutSchemas()->scopedTo('rc_docs')->entries[0];

    expect($rule->conditions->parameters[0])->toBeInstanceOf(SqlRef::class)
        ->and($rule->conditions->parameters[0]->sql)->toBeInstanceOf(ConstantRef::class)
        ->and($rule->cannotClauses[0]->message)->toBeInstanceOf(ConstantRef::class);
});

it('reports a prefix with no name after its dot', function () {
    expect(fn () => WarrantSyntax::parse('if has_value(rc_folders.) they can view'))
        ->toThrow(\Warrant\DSL\Parsing\WarrantSyntaxException::class, "Expected a constant name after 'rc_folders.'.");
});

it('writes a constant back as it was written', function () {
    $text = "if has_value(shared, rc_folders.shared, @sql status_filter)\nthey cannot edit because locked_message";
    $rule = WarrantSyntax::parse($text)->validateWithoutSchemas()->scopedTo('rc_docs')->entries[0];

    expect(writeSyntax($rule))->toBe($text);
});

// -- expansion -----------------------------------------------------------------

it('puts a constant\'s value in its place, looking a bare name up in the schema first, then the globals', function () {
    expect(rcArguments('if has_value(shared) they can view'))->toBe(['own'])
        ->and(rcArguments('if module_enabled(payroll_module) they can view'))->toBe(['payroll'])
        ->and(rcArguments('if has_value(view) they can view'))->toBe(['view']);
});

it('puts a prefixed constant\'s value in its place from the schema the prefix names', function () {
    expect(rcArguments('if has_value(rc_folders.shared) they can view'))->toBe(['folder'])
        ->and(rcArguments('if has_value(rc_folders.view) they can view'))->toBe(['view']);
});

it('passes a constant\'s value as PHP holds it: an enum case, a number, an array', function () {
    expect(rcArguments('if has_value(status) they can view'))->toBe([RcArgStatus::Open])
        ->and(rcArguments('if has_value(limit) they can view'))->toBe([5])
        ->and(rcArguments('if has_value(reviewers) they can view'))->toBe([['ann', 'bo']]);
});

it('keeps the place a constant was written on the value put there', function () {
    $text = 'if has_value(shared) they can view';
    $argument = rcExpanded($text)->ruleNodes()[0]->conditions->parameters[0];

    expect($argument->location->span?->offset)->toBe(strpos($text, 'shared'));
});

it('looks a constant in a check() predicate up from the schema the check names, and one in its handle from the rule', function () {
    $check = rcExpanded('if check(in_scope(shared) for rc_folders(limit)) they can view')->ruleNodes()[0]->conditions;

    expect($check)->toBeInstanceOf(CrossSchemaConditionNode::class)
        ->and($check->predicate->parameters[0]->value)->toBe('folder')
        ->and($check->handle->boundKey[0]->value)->toBe(5);
});

it('calls a template with a constant\'s value', function () {
    rcExpanded('@include with_value(status) for view');

    expect(RcArgDocSchema::$templateArguments)->toBe([RcArgStatus::Open]);
});

it('looks a constant in a global\'s derived condition up in the globals alone', function () {
    $answer = rcExpanded('if payroll_enabled they can view')->ruleNodes()[0]->conditions->body;

    expect($answer->parameters[0]->value)->toBe('global');
});

it('puts a string constant\'s value in an @sql body and a denial message', function () {
    $rule = rcExpanded('if has_value(@sql status_filter) they cannot edit because locked_message')->ruleNodes()[0];

    expect($rule->conditions->parameters[0]->sql->value)->toBe("status = 'open'")
        ->and($rule->cannotClauses[0]->message->value)->toBe('Locked for payroll.');
});

it('filters a query with a constant\'s value', function () {
    bindWarrantRules('if has_value(status) they can view', schemaKey: 'rc_docs');

    $query = Warrant::guard(makeWarrantTestUser())
        ->forSchema(RcArgDocSchema::class)
        ->filterQuery(warrantTestQuery('rc_docs'), 'view');

    expect($query->toSql())->toContain('"rc_docs"."status" = ?')
        ->and($query->getBindings())->toBe(['open']);
});

it('refuses, while expanding, a constant validation could not look up', function () {
    $syntax = WarrantSyntax::parse('for rc_docs { if has_value(nowhere) they can view }')->validateWithoutSchemas();

    expect(fn () => ExpandedSyntax::expand('rc_docs', new ValidationInput(Warrant::registry()), $syntax))
        ->toThrow(InvalidArgumentException::class, 'Constant [nowhere] is declared by neither schema [rc_docs] nor any global schema.');
});

it('refuses, while expanding, a prefixed constant only a global declares', function () {
    $syntax = WarrantSyntax::parse('for rc_docs { if has_value(rc_folders.payroll_module) they can view }')->validateWithoutSchemas();

    expect(fn () => ExpandedSyntax::expand('rc_docs', new ValidationInput(Warrant::registry()), $syntax))
        ->toThrow(InvalidArgumentException::class, 'schema [rc_folders] declares no constant [payroll_module]');
});

it('refuses, while expanding, an @sql constant that is not a string', function () {
    $syntax = WarrantSyntax::parse('for rc_docs { if has_value(@sql limit) they can view }')->validateWithoutSchemas();

    expect(fn () => ExpandedSyntax::expand('rc_docs', new ValidationInput(Warrant::registry()), $syntax))
        ->toThrow(InvalidArgumentException::class, 'An @sql constant must be a string, but [limit] is int.');
});

// -- validation ----------------------------------------------------------------

it('accepts constants it can look up', function () {
    expect(rcMistakes(
        "if has_value(shared) and module_enabled(payroll_module) and check(in_scope(shared) for rc_folders(limit))\n"
            ."they cannot edit because locked_message\n"
            .'@include with_value(rc_folders.shared) for view',
    ))->toBe([]);
});

it('reports a bare constant no schema it is looked up in declares, with the closest names', function () {
    expect(rcMistakes('if has_value(sharde) they can view'))->toBe([[
        DiagnosticCode::UnknownConstant->value,
        'Constant [sharde] is declared by neither schema [rc_docs] nor any global schema. Did you mean [shared]?',
    ]]);
});

it('reports a prefixed constant on a global as one the named schema does not declare', function () {
    expect(rcMistakes('if has_value(rc_folders.payroll_module) they can view'))->toBe([[
        DiagnosticCode::UnknownConstant->value,
        "Constant [rc_folders.payroll_module]: schema [rc_folders] declares no constant [payroll_module]. A schema prefix reaches that schema's own constants alone, never a global schema's.",
    ]]);
});

it('reports a constant whose prefix names no schema', function () {
    expect(rcMistakes('if has_value(rc_foldres.shared) they can view'))->toBe([[
        DiagnosticCode::UnknownSchema->value,
        'Constant [rc_foldres.shared] names unknown schema [rc_foldres]. Did you mean [rc_folders]?',
    ]]);
});

it('reports a constant in a check() predicate the checked schema cannot find, and one in its handle the rule cannot', function () {
    expect(array_column(rcMistakes('if check(in_scope(limit) for rc_folders(nowhere)) they can view'), 1))->toBe([
        'Constant [nowhere] is declared by neither schema [rc_docs] nor any global schema.',
        'Constant [limit] is declared by neither schema [rc_folders] nor any global schema.',
    ]);
});

it('reports an unknown constant given to a template', function () {
    expect(array_column(rcMistakes('@include with_value(nowhere) for view'), 0))->toBe([DiagnosticCode::UnknownConstant->value]);
});

it('reports an @sql constant and a denial message constant that are not strings', function () {
    expect(rcMistakes('if has_value(@sql limit) they cannot edit because reviewers'))->toBe([
        [DiagnosticCode::InvalidConstantValue->value, 'A denial message must be a string, but constant [reviewers] is array.'],
        [DiagnosticCode::InvalidConstantValue->value, 'An @sql constant must be a string, but [limit] is int.'],
    ]);
});

it('checks no constant where it has no schema to look it up in', function () {
    expect(WarrantSyntax::parse('if has_value(nowhere) they can view')->validateWithoutSchemas())
        ->toBeInstanceOf(\Warrant\DSL\Parsing\ASTNodes\ValidSyntax::class);
});

it('throws the first constant mistake when validating strictly', function () {
    expect(fn () => asSchemaRules('if has_value(nowhere) they can view', 'rc_docs')->validate())
        ->toThrow(RuleValidationException::class, 'Constant [nowhere] is declared by neither schema [rc_docs] nor any global schema.');
});

/**
 * $text, the body of a `for $key { }` block, expanded without being validated
 * first, so what the expander itself does is seen.
 */
function lookupExpanded(string $text, string $key = 'lookup_docs'): ExpandedSyntax
{
    $syntax = WarrantSyntax::parse("for {$key} {\n{$text}\n}")->validateWithoutSchemas();

    return ExpandedSyntax::expand($key, new ValidationInput(Warrant::registry()), $syntax);
}

/**
 * The values the first rule's first condition is given, once expanded.
 *
 * @return list<mixed>
 */
function lookupArguments(string $text): array
{
    return array_map(static fn (LiteralNode $argument): mixed => $argument->value, lookupExpanded($text)->ruleNodes()[0]->conditions->parameters);
}

/**
 * Every mistake $text makes as the rules of `lookup_docs`, as [code, message].
 *
 * @return list<array{0: string, 1: string}>
 */
function lookupMistakes(string $text, string $key = 'lookup_docs'): array
{
    return array_map(
        static fn ($mistake): array => [$mistake->code->value, $mistake->message],
        mistakesOf(asSchemaRules($text, $key), new ValidationInput(Warrant::registry())),
    );
}

/**
 * The codes of every mistake $text makes as the rules of `lookup_docs`.
 *
 * @return list<string>
 */
function lookupCodes(string $text): array
{
    return array_column(lookupMistakes($text), 0);
}

/**
 * Whether expanding $text throws.
 */
function lookupExpansionThrows(string $text): bool
{
    try {
        lookupExpanded($text);

        return false;
    } catch (InvalidArgumentException|LogicException|RuntimeException) {
        return true;
    }
}

describe('constants across schemas, globals, templates and blocks', function () {
    beforeEach(function () {
        config()->set('warrant.global', [RcLookupGlobalOneSchema::class, RcLookupGlobalTwoSchema::class]);
        useWarrantSchemas(['lookup_docs' => RcLookupDocSchema::class, 'lookup_folders' => RcLookupFolderSchema::class]);
        RcLookupDocSchema::$rules = '';
        RcLookupDocSchema::$seen = [];
        RcLookupGlobalOneSchema::$seen = [];
    });

    // -- lookup ----------------------------------------------------------------------

    it('reaches a schema\'s own constants through a prefix naming that same schema', function () {
        expect(lookupArguments('if has_value(lookup_docs.shared) they can view'))->toBe(['docs'])
            ->and(lookupArguments('if has_value(lookup_docs.view) they can view'))->toBe(['view'])
            ->and(lookupArguments('if has_value(lookup_folders.share) they can view'))->toBe(['share']);
    });

    it('prefers the schema\'s own constant over a global one of the same name, and finds the second global', function () {
        expect(lookupArguments('if has_value(shared) they can view'))->toBe(['docs'])
            ->and(lookupArguments('if has_value(second_global) they can view'))->toBe(['second']);
    });

    it('refuses two globals declaring one constant when a constant is looked up', function () {
        config()->set('warrant.global', [RcLookupGlobalOneSchema::class, RcLookupDuplicateGlobalSchema::class]);
        useWarrantSchemas(['lookup_docs' => RcLookupDocSchema::class, 'lookup_folders' => RcLookupFolderSchema::class]);

        expect(fn () => lookupExpanded('if has_value(global_only) they can view'))
            ->toThrow(LogicException::class, 'both declare constant [global_only]');
    });

    it('looks a constant in a global derived condition\'s answer up in the globals, not the keyed schema that named it', function () {
        $answer = lookupExpanded('if global_uses_shared they can view')->ruleNodes()[0]->conditions->body;

        expect($answer->parameters[0]->value)->toBe('global-one');
    });

    it('refuses a constant in a global derived condition\'s answer that only the keyed schema declares', function () {
        expect(fn () => lookupExpanded('if global_uses_keyed_only they can view'))->toThrow(Exception::class, 'Constant [keyed_only] is declared by no global schema');
    });

    it('looks a constant in a keyed derived condition reached through a check() up in the schema that declares it', function () {
        $check = lookupExpanded('if check(folder_uses_shared for lookup_folders) they can view')->ruleNodes()[0]->conditions;

        expect($check->predicate->body->parameters[0]->value)->toBe('folders');
    });

    it('looks a constant in a global template\'s answer up in the globals', function () {
        $rule = lookupExpanded('@include global_template_shared for view')->ruleNodes()[0];

        expect($rule->conditions->parameters[0]->value)->toBe('global-one');
    });

    it('refuses a constant in a global template\'s answer that only the keyed schema declares', function () {
        expect(fn () => lookupExpanded('@include global_template_keyed_only for view'))->toThrow(Exception::class, 'Constant [keyed_only] is declared by no global schema');
    });

    it('looks a constant in a keyed template\'s answer up in that schema', function () {
        $rule = lookupExpanded('@include keyed_template for view')->ruleNodes()[0];

        expect($rule->conditions->parameters[0]->value)->toBe('docs');
    });

    // -- values as arguments -----------------------------------------------------------

    it('passes falsy and odd constant values exactly as PHP holds them', function () {
        expect(lookupArguments('if has_value(nothing) they can view'))->toBe([null])
            ->and(lookupArguments('if has_value(false_value) they can view'))->toBe([false])
            ->and(lookupArguments('if has_value(zero) they can view'))->toBe([0])
            ->and(lookupArguments('if has_value(empty_string) they can view'))->toBe([''])
            ->and(lookupArguments('if has_value(empty_list) they can view'))->toBe([[]])
            ->and(lookupArguments('if has_value(nested) they can view'))->toBe([[['view']]])
            ->and(lookupArguments('if has_value(keyed) they can view'))->toBe([['a' => 'view']])
            ->and(lookupArguments('if has_value(roles) they can view'))->toBe([[RcLookupRole::Admin]])
            ->and(lookupArguments('if has_value(float_value) they can view'))->toBe([1.5]);
    });

    it('hands a condition a constant\'s value when the rule is checked', function () {
        RcLookupDocSchema::$rules = 'if has_value(role) and has_value(nothing) they can view';

        expect(Warrant::guard(makeWarrantTestUser())->forSchema(RcLookupDocSchema::class)->can('view'))->toBeTrue()
            ->and(RcLookupDocSchema::$seen)->toBe([RcLookupRole::Admin, null]);
    });

    it('resolves constants in a when block\'s condition and in its otherwise', function () {
        $rules = lookupExpanded("when has_value(shared) {\n if has_value(keyed_only) they can view\n} otherwise {\n if has_value(global_only) they can edit\n}")->ruleNodes();

        expect(count($rules))->toBe(2);
    });

    it('resolves a constant in a can() context map from the rule', function () {
        $can = lookupExpanded('if can(view for lookup_folders with scope = shared) they can view')->ruleNodes()[0]->conditions;

        expect($can->contextMap[0]->value->value)->toBe('docs');
    });

    it('resolves a constant in a check() context map from the rule, not the checked schema', function () {
        $check = lookupExpanded('if check(in_scope(shared) for lookup_folders with scope = shared) they can view')->ruleNodes()[0]->conditions;

        expect($check->predicate->parameters[0]->value)->toBe('folders')
            ->and($check->contextMap[0]->value->value)->toBe('docs');
    });

    // -- @sql and denial messages ---------------------------------------------------------

    it('refuses an @sql constant that is null, an enum, a float or an empty list, in the validator and the expander alike', function (string $name) {
        expect(lookupCodes("if has_value(@sql {$name}) they can view"))->toBe([DiagnosticCode::InvalidConstantValue->value])
            ->and(lookupExpansionThrows("if has_value(@sql {$name}) they can view"))->toBeTrue();
    })->with(['nothing', 'role', 'float_value', 'empty_list']);

    it('refuses a denial message constant that is not a string, in the validator and the expander alike', function (string $name) {
        expect(lookupCodes("if has_value(zero) they cannot edit because {$name}"))->toBe([DiagnosticCode::InvalidConstantValue->value])
            ->and(lookupExpansionThrows("if has_value(zero) they cannot edit because {$name}"))->toBeTrue();
    })->with(['nothing', 'false_value', 'role', 'editors']);

    it('reports an unknown denial message constant in a when block and an ability block', function () {
        expect(lookupCodes("when has_value(zero) {\n if has_value(zero) they cannot edit because nowhere\n}"))->toBe([DiagnosticCode::UnknownConstant->value])
            ->and(lookupCodes("can they edit {\n if has_value(zero) they cannot because nowhere\n}"))->toBe([DiagnosticCode::UnknownConstant->value]);
    });

    it('refuses an unknown denial message constant while expanding', function () {
        expect(lookupExpansionThrows('if has_value(zero) they cannot edit because nowhere'))->toBeTrue();
    });

    it('puts a denial message constant\'s value in place inside an ability block', function () {
        $rule = lookupExpanded("can they edit {\n if has_value(zero) they cannot because message\n}")->ruleNodes()[0];

        expect($rule->cannotClauses[0]->message->value)->toBe('Not today.');
    });

    it('puts an @sql constant\'s value in place in a check() handle\'s context map', function () {
        $check = lookupExpanded('if check(in_scope(1) for lookup_folders with scope = @sql sql_fragment) they can view')->ruleNodes()[0]->conditions;

        expect($check->contextMap[0]->value->sql->value)->toBe('1 = 1');
    });

    it('reports an @sql constant that is not a string in a with map', function () {
        expect(lookupCodes('if check(in_scope(1) for lookup_folders with scope = @sql zero) they can view'))
            ->toBe([DiagnosticCode::InvalidConstantValue->value]);
    });

    // -- where abilities are written ---------------------------------------------------------

    it('reads a constant\'s name where abilities go as an ability the schema does not declare', function () {
        expect(lookupCodes('if is_staff they can editors'))->toBe([DiagnosticCode::UnknownAbility->value])
            ->and(lookupCodes("can they editors {\n if is_staff they can\n}"))->toBe([DiagnosticCode::UnknownAbility->value])
            ->and(lookupCodes('if can(one) they can view'))->toBe([DiagnosticCode::UnknownAbility->value])
            ->and(lookupCodes('if can(one for lookup_folders) they can view'))->toBe([DiagnosticCode::UnknownAbility->value])
            ->and(lookupCodes('if is_staff they can global_readers'))->toBe([DiagnosticCode::UnknownAbility->value]);

        RcLookupDocSchema::$rules = 'if is_staff they can editors';

        expect(fn () => Warrant::guard(makeWarrantTestUser())->forSchema(RcLookupDocSchema::class)->can('view'))->toThrow(Exception::class);
    });

    it('refuses a prefixed name where abilities go and in can()', function () {
        expect(fn () => WarrantSyntax::parse('if is_staff they can lookup_docs.editors'))->toThrow(WarrantSyntaxException::class)
            ->and(fn () => WarrantSyntax::parse('if can(lookup_folders.one for lookup_folders) they can view'))->toThrow(WarrantSyntaxException::class)
            ->and(fn () => WarrantSyntax::parse('if can lookup_docs.one they can view'))->toThrow(WarrantSyntaxException::class);
    });

    it('reads a constant\'s name after they cannot and in an @include\'s for list as an ability the schema does not declare', function () {
        expect(lookupCodes('if is_staff they cannot editors'))->toBe([DiagnosticCode::UnknownAbility->value])
            ->and(lookupCodes('@include keyed_template for editors'))->toBe([DiagnosticCode::UnknownAbility->value]);
    });

    it('names the schema a can() looks a constant\'s name up in, as an ability it does not declare', function () {
        expect(array_column(lookupMistakes('if can(one) they can view'), 1))->toBe(['Ability [one] is not declared by the schema.'])
            ->and(array_column(lookupMistakes('if can(one for lookup_folders) they can view'), 1))->toBe(['Ability [one] is not declared by schema [lookup_folders].']);
    });

    it('keeps a constant\'s name where abilities go as that ability when expanding, never the constant\'s value', function () {
        expect(lookupExpanded('if is_staff they can editors')->rules[0]->grantedAbilities())->toBe(['editors'])
            ->and(lookupExpanded('if is_staff they cannot editors')->rules[0]->deniedAbilities())->toBe(['editors'])
            ->and(lookupExpanded("can they editors {\n if is_staff they can\n}")->rules[0]->grantedAbilities())->toBe(['editors'])
            ->and(lookupExpanded('@include keyed_template for editors')->rules[0]->grantedAbilities())->toBe(['editors'])
            ->and(treeToString(lookupExpanded('if can(one) they can view')->ruleNodes()[0]->conditions))->toBe('can(one)')
            ->and(treeToString(lookupExpanded('if can(one for lookup_folders) they can view')->ruleNodes()[0]->conditions))->toBe('can(one for lookup_folders)')
            ->and(lookupExpansionThrows('if is_staff they can empty_list'))->toBeFalse()
            ->and(lookupExpansionThrows('if is_staff they can zero'))->toBeFalse();
    });

    it('refuses a prefixed name in every place an ability goes, saying what it expected', function (string $text, string $message) {
        expect(fn () => WarrantSyntax::parse($text))->toThrow(WarrantSyntaxException::class, $message);
    })->with([
        'after they can' => ['if a they can x.y', 'Unexpected token; expected end of input. (line 1, column 16)'],
        'after they cannot' => ['if a they cannot x.y', 'Unexpected token; expected end of input. (line 1, column 19)'],
        'in an ability block header' => ['can they x.y { if a they can }', "Expected '{' to open the ability block body. (line 1, column 11)"],
        'in an @include\'s for list' => ['@include t for x.y', 'Unexpected token; expected end of input. (line 1, column 17)'],
        'in can() with a for' => ['if can(x.y for z) they can v', "Expected 'for' or ')' after the ability name in 'can(...)'. (line 1, column 9)"],
        'in can() with no for' => ['if can(x.y) they can v', "Expected 'for' or ')' after the ability name in 'can(...)'. (line 1, column 9)"],
    ]);

    // -- parsing and writing -----------------------------------------------------------------

    it('refuses a name with two dots where an argument goes', function () {
        expect(fn () => WarrantSyntax::parse('if has_value(lookup_docs.shared.more) they can view'))->toThrow(WarrantSyntaxException::class);
    });

    it('writes constants back in every position they may stand', function () {
        $text = "if has_value(shared, lookup_folders.shared, @sql sql_fragment)\n"
            ."they can view\n"
            .'they cannot approve because message';
        $rule = WarrantSyntax::parse($text)->validateWithoutSchemas()->scopedTo('lookup_docs')->entries[0];

        expect(WarrantSyntax::parse(writeSyntax($rule))->validateWithoutSchemas()->scopedTo('lookup_docs')->entries[0])->toEqualSyntax($rule);
    });

    it('formats constants in every position they may stand, keeping each as written', function () {
        $text = "for lookup_docs {\n    if has_value(shared, lookup_folders.shared, @sql sql_fragment)\n"
            ."    they can view\n"
            ."    they cannot approve because lookup_docs.message\n"
            ."    @include keyed_template(lookup_docs.shared) for view\n}\n";

        $formatted = (new WarrantFormatter)->format($text);

        expect($formatted)->toContain('lookup_folders.shared', '@sql sql_fragment', 'because lookup_docs.message', 'keyed_template(lookup_docs.shared)')
            ->and((new WarrantFormatter)->format($formatted))->toBe($formatted);
    });


    // -- text written by a global, more ------------------------------------------------------

    it('looks a constant in the predicate of a check() a global answered with up in the checked schema', function () {
        $answer = lookupExpanded('if global_checks_folders they can view')->ruleNodes()[0]->conditions->body;

        expect($answer->predicate->parameters[0]->value)->toBe('folders');
    });

    it('looks a constant in a global derived condition named inside a check() predicate up in the globals', function () {
        $check = lookupExpanded('if check(global_uses_shared for lookup_folders) they can view')->ruleNodes()[0]->conditions;

        expect($check->predicate->body->parameters[0]->value)->toBe('global-one');
    });

    // -- values are never looked up twice ----------------------------------------------------

    it('reads a binding\'s string value as an ability name, never as a constant of that name', function () {
        $syntax = WarrantSyntax::parse(new BoundSyntax("for lookup_docs {\nif is_staff they can :x\n}", ['x' => 'editors']))->validateWithoutSchemas();
        $rule = ExpandedSyntax::expand('lookup_docs', new ValidationInput(Warrant::registry()), $syntax)->rules[0];

        expect($rule->grantedAbilities())->toBe(['editors']);
    });

    it('reads a constant sharing its name with a condition or a schema key as the constant where an argument goes', function () {
        expect(lookupArguments('if has_value(has_value) they can view'))->toBe(['condition-named'])
            ->and(lookupArguments('if has_value(lookup_folders) they can view'))->toBe(['schema-named'])
            ->and(lookupArguments('if has_value(lookup_folders.shared) they can view'))->toBe(['folders'])
            ->and(lookupCodes('if has_value(has_value) and has_value(lookup_folders) and has_value(lookup_folders.shared) they can view'))->toBe([]);
    });


    // -- targets that cannot be found ----------------------------------------------------------

    it('looks a constant in the predicate of a check() through a relation nothing declares up as the rule\'s own, leaving the check for the validator to refuse', function () {
        $text = 'if check(has_value(shared) for its nowhere) they can view';

        expect(treeToString(lookupExpanded($text)->ruleNodes()[0]->conditions))->toBe("check(has_value('docs') for its nowhere)")
            ->and(lookupCodes($text))->toBe([DiagnosticCode::UnknownRowRelation->value]);
    });

    it('keeps the bare ability of a can() whose target cannot be found, through a relation or a schema key', function () {
        expect(treeToString(lookupExpanded('if can(one for its nowhere) they can view')->ruleNodes()[0]->conditions))->toBe('can(one for its nowhere)')
            ->and(treeToString(lookupExpanded('if can(one for unregistered) they can view')->ruleNodes()[0]->conditions))->toBe('can(one for unregistered)')
            ->and(lookupCodes('if can(one for unregistered) they can view'))->toBe([DiagnosticCode::UnknownSchema->value])
            ->and(lookupCodes('if can(one for its nowhere) they can view'))->toBe([DiagnosticCode::UnknownRowRelation->value]);
    });

    it('reports no constant in rules whose for header names no schema, only the header', function () {
        expect(lookupMistakes("for unregistered {\n if has_value(nowhere_at_all) they can view\n}"))->toBe([
            [DiagnosticCode::UnknownSchema->value, 'The `for` header names unknown schema [unregistered].'],
        ]);
    });

    it('refuses an empty explicit constant name', function () {
        expect(fn () => new Constant(''))->toThrow(InvalidArgumentException::class, 'Constant name cannot be empty.');
    });
});
