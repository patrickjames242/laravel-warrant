<?php

require_once __DIR__.'/Support/TestSupport.php';

use Warrant\DSL\Imports\ImportResolver;
use Warrant\DSL\Parsing\ASTNodes\RuleNode;
use Warrant\DSL\Parsing\ASTNodes\WarrantSyntax;
use Warrant\DSL\Parsing\DiagnosticCode;
use Warrant\DSL\Validation\RuleValidationException;
use Warrant\Facades\Warrant;
use Warrant\Rules\IRuleProvider;
use Warrant\Rules\RuleProviderContext;
use Warrant\Tests\Fixtures\Imports\Expansion\Php\ImportsElsewhere;
use Warrant\WarrantManager;

const EXPANDED_IMPORTS = __DIR__.'/Fixtures/Imports/expansion';

beforeEach(function () {
    config()->set('warrant.imports.base_path', EXPANDED_IMPORTS);
    app()->forgetInstance(ImportResolver::class);
    useWarrantSchemas(['course_sections' => WarrantTestSchema::class, 'other_sections' => WarrantScopedModelSchema::class]);
});

/**
 * The rules $schemaKey expands to when the rule provider answers with $rules,
 * each written back as text.
 *
 * @return list<string>
 */
function importedRules(mixed $rules, string $schemaKey = 'course_sections'): array
{
    app()->instance(IRuleProvider::class, new class($rules) implements IRuleProvider
    {
        public function __construct(private mixed $rules) {}

        public function rules(RuleProviderContext $context): mixed
        {
            return $this->rules;
        }
    });

    app(WarrantManager::class)->flush();

    return array_map(
        static fn (RuleNode $rule): string => str_replace("\n", ' ', (new WarrantSyntax([$rule]))->validateWithoutSchemas()->toSyntax()),
        Warrant::ruleSet($schemaKey, null)->ruleNodes(),
    );
}

/**
 * The mistake the rule provider's $rules make once their imports are brought in.
 */
function importedRulesError(mixed $rules): RuleValidationException
{
    try {
        importedRules($rules);
    } catch (RuleValidationException $error) {
        return $error;
    }

    throw new LogicException('The imported rules expanded without a mistake.');
}

it('brings in the rules of the file an import names', function () {
    expect(importedRules('@import /teacher'))->toBe(['if is_teacher they can view']);
});

it('puts an import\'s rules ahead of the rules written after it', function () {
    expect(importedRules("@import /teacher\nthey can create"))->toBe([
        'if is_teacher they can view',
        'they can create',
    ]);
});

it('guards what a prelude when block brings in with its condition, and the otherwise body with its negation', function () {
    expect(importedRules("when is_advisor {\n    @import /teacher\n} otherwise {\n    @import /advisor\n}"))->toBe([
        'if is_advisor and is_teacher they can view',
        'if not is_advisor and is_advisor they can update',
    ]);
});

it('brings in a file two imports reach once', function () {
    expect(importedRules("@import /diamond/a\n@import /diamond/b"))->toBe([
        'they can archive',
        'they can create',
        'they can publish',
    ]);
});

it('ends a cycle of imports, bringing in each file in it once', function () {
    expect(importedRules('@import /cycle/a'))->toBe([
        'they can publish',
        'they can create',
    ]);
});

it('counts a rule file handed over whole as brought in, so a cycle back to it ends there', function () {
    expect(importedRules(warrant_file(EXPANDED_IMPORTS.'/cycle/a')))->toBe([
        'they can publish',
        'they can create',
    ]);
});

it('brings in one file under two different conditions twice, once under each', function () {
    expect(importedRules("when is_advisor {\n    @import /teacher\n}\nwhen is_teacher {\n    @import /teacher\n}"))->toBe([
        'if is_advisor and is_teacher they can view',
        'if is_teacher and is_teacher they can view',
    ]);
});

it('ends a file importing itself under a condition once that condition is already around it', function () {
    expect(importedRules('@import /when-cycle/a'))->toBe([
        'if is_teacher they can view',
        'they can view',
    ]);
});

it('takes from an imported file the blocks for the schema being expanded, and leaves the rest', function () {
    expect(importedRules('@import /two-schemas'))->toBe(['they can view'])
        ->and(importedRules('@import /two-schemas', 'other_sections'))->toBe(['they can update']);
});

it('refuses a binding in an imported file', function () {
    $error = importedRulesError('@import /bound');

    expect($error->diagnosticCode)->toBe(DiagnosticCode::BindingInImportedFile)
        ->and($error->getMessage())->toContain('has no bindings, since nothing passes it values; [:subject] has none.');
});

it('refuses a binding in an imported file\'s prelude', function () {
    expect(importedRulesError('@import /bound-prelude')->diagnosticCode)->toBe(DiagnosticCode::BindingInImportedFile);
});

it('puts the value of a binding in a prelude when condition on the rules it guards', function () {
    expect(importedRules(warrant("when is_teacher(:subject) {\n    @import /teacher\n}", ['subject' => 'math'])))
        ->toBe(["if is_teacher('math') and is_teacher they can view"]);
});

it('imports the file a binding as a path is given', function () {
    expect(importedRules(warrant("@import :file\nwhen is_advisor {\n    @import :guarded\n}", ['file' => '/teacher', 'guarded' => '/advisor'])))->toBe([
        'if is_teacher they can view',
        'if is_advisor and is_advisor they can update',
    ]);
});

it('refuses a binding as a path in an imported file', function () {
    expect(importedRulesError('@import /bound-path')->diagnosticCode)->toBe(DiagnosticCode::BindingInImportedFile);
});

it('names the chain of imports that reached a file with a mistake', function () {
    $error = importedRulesError('@import /chain/first');

    expect($error->diagnosticCode)->toBe(DiagnosticCode::UnknownCondition)
        ->and($error->getMessage())->toStartWith(sprintf(
            'The rule file [%s], imported at [%s:1], imported on line 1 of the rule provider has a mistake: Condition [is_teachr]',
            realpath(EXPANDED_IMPORTS.'/chain/broken.warrant'),
            realpath(EXPANDED_IMPORTS.'/chain/first.warrant'),
        ));
});

// -- warrant_import() -----------------------------------------------------------

it('imports from PHP as @import does', function () {
    expect(importedRules(warrant_import('/teacher')))->toBe(['if is_teacher they can view']);
});

it('resolves warrant_import()\'s relative path against the file it is called in, not the one returning it', function () {
    expect(importedRules(ImportsElsewhere::teacher()))->toBe(['if is_teacher they can view']);
});

it('takes warrant_import() in a list beside other rules, in order', function () {
    expect(importedRules([warrant_import('/teacher'), warrant('they can create')]))->toBe([
        'if is_teacher they can view',
        'they can create',
    ]);
});

it('ends a cycle reached through warrant_import(), bringing in each file once', function () {
    expect(importedRules(warrant_import('/cycle/a')))->toBe([
        'they can publish',
        'they can create',
    ]);
});

it('points a warrant_import() path that names no file at the string in the call', function () {
    [$line, $import] = [__LINE__, warrant_import('/missing')];

    $error = importedRulesError($import);

    expect($error->diagnosticCode)->toBe(DiagnosticCode::ImportPathUnresolved)
        ->and($error->getFile())->toBe(__FILE__)
        ->and($error->getLine())->toBe($line)
        ->and($error->excerpt->column())->toBe(strpos((string) file(__FILE__)[$line - 1], "'/missing'") + 2);
});

