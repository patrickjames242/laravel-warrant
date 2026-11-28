<?php

require_once __DIR__.'/Support/TestSupport.php';

use Warrant\DSL\Imports\ImportResolver;
use Warrant\DSL\Imports\IndexFileImporter;
use Warrant\DSL\Parsing\ASTNodes\ConditionNode;
use Warrant\DSL\Parsing\ASTNodes\WarrantSyntax;
use Warrant\DSL\Parsing\BoundSyntax;
use Warrant\DSL\Parsing\Diagnostic;
use Warrant\DSL\Parsing\DiagnosticCode;
use Warrant\DSL\Parsing\Positions\SyntaxLocation;
use Warrant\DSL\Parsing\SyntaxProducer;
use Warrant\DSL\Parsing\WarrantParser;
use Warrant\DSL\Validation\GenericMode;
use Warrant\DSL\Validation\RuleValidationException;
use Warrant\DSL\Validation\ValidationInput;
use Warrant\Facades\Warrant;
use Warrant\Tests\Fixtures\Imports\ImportGlobalsSchema;
use Warrant\Tests\Fixtures\Imports\ImportShadowedGlobalsSchema;

const VALIDATED_IMPORTS = __DIR__.'/Fixtures/Imports';

beforeEach(function () {
    config()->set('warrant.global', [ImportGlobalsSchema::class]);
    useWarrantSchemas(['course_sections' => WarrantTestSchema::class]);
});

/**
 * The resolver over the import fixtures, with an @shared alias.
 */
function importFixturesResolver(): ImportResolver
{
    return new ImportResolver(VALIDATED_IMPORTS.'/base', ['@shared' => VALIDATED_IMPORTS.'/shared'], new IndexFileImporter);
}

/**
 * The mistakes in $syntax, as their codes and the text each covers, validated
 * with the import fixtures' resolver.
 *
 * @return list<array{0: DiagnosticCode, 1: string}>
 */
function importMistakes(WarrantSyntax $syntax, ?ImportResolver $imports = null): array
{
    $text = $syntax->source->bound?->syntax ?? '';

    return array_map(
        static fn (Diagnostic $d): array => [$d->code, substr($text, $d->offset, $d->endOffset - $d->offset)],
        mistakesOf($syntax, new ValidationInput(Warrant::registry(), imports: $imports ?? importFixturesResolver())),
    );
}

/**
 * $text as the rule file at $path.
 */
function ruleFileText(string $text, string $path = VALIDATED_IMPORTS.'/base/documents.warrant'): WarrantSyntax
{
    return WarrantParser::parse(new BoundSyntax($text, path: $path));
}

// -- paths ----------------------------------------------------------------------

it('accepts imports whose paths each name a rule file', function () {
    $syntax = ruleFileText("@import ./roles/editor\n@import /roles\n@import @shared/tenancy\nfor course_sections { }");

    expect(importMistakes($syntax))->toBe([]);
});

it('reports each import whose path names no rule file, over the path', function () {
    $syntax = ruleFileText("@import ./missing\n@import /empty\n@import nowhere\n@import 'C:/x'\nfor course_sections { }");

    expect(importMistakes($syntax))->toBe([
        [DiagnosticCode::ImportPathUnresolved, './missing'],
        [DiagnosticCode::ImportDirectoryWithoutIndex, '/empty'],
        [DiagnosticCode::UnknownImportAlias, 'nowhere'],
        [DiagnosticCode::ImportPathNotPortable, "'C:/x'"],
    ]);
});

it('resolves a relative path against the file the text belongs to', function () {
    $syntax = ruleFileText("@import ./editor\nfor course_sections { }", VALIDATED_IMPORTS.'/base/roles/index.warrant');

    expect(importMistakes($syntax))->toBe([]);
});

it('reports a relative path in text that belongs to no file', function () {
    expect(importMistakes(WarrantSyntax::parse("@import ./roles/editor\nfor course_sections { }")))
        ->toBe([[DiagnosticCode::RelativeImportWithoutFile, './roles/editor']]);
});

it('checks the paths in a prelude when block', function () {
    $syntax = ruleFileText("when is_admin {\n@import ./roles/editor\n@import ./missing\n}\nfor course_sections { }");

    expect(importMistakes(producedFor($syntax, 'course_sections', GenericMode::RequireNotGeneric)))
        ->toBe([[DiagnosticCode::ImportPathUnresolved, './missing']]);
});

it('looks for no path when validated with no resolver', function () {
    $syntax = WarrantSyntax::parse("@import ./missing\nfor course_sections { }");

    expect(mistakesOf($syntax, new ValidationInput(Warrant::registry())))->toBe([])
        ->and(fn () => $syntax->validateWithoutSchemas())->not->toThrow(RuleValidationException::class);
});

it('looks for paths with the application\'s resolver when validated against the registered schemas', function () {
    config()->set('warrant.imports.base_path', VALIDATED_IMPORTS.'/base');
    app()->forgetInstance(ImportResolver::class);

    expect(fn () => WarrantSyntax::parse("@import /roles\nfor course_sections { }")->validate())->not->toThrow(RuleValidationException::class)
        ->and(fn () => WarrantSyntax::parse("@import /missing\nfor course_sections { }")->validate())
        ->toThrow(RuleValidationException::class, 'The import [/missing] names no rule file');
});

// -- where an import may stand --------------------------------------------------

it('refuses an import in what a template, a derived condition or a raw condition answers with', function (SyntaxProducer $producer) {
    $syntax = WarrantSyntax::parse("@import /roles\nthey can view");
    $syntax->source->setProducer($producer);

    [$mistake] = mistakesOf($syntax, new ValidationInput(Warrant::registry(), imports: importFixturesResolver()));

    expect($mistake->code)->toBe(DiagnosticCode::ImportNotAllowedHere)
        ->and($mistake->message)->toContain('answered with an @import; only rule files, a schema\'s rules() and the rule provider bring in rule files.');
})->with([
    'a template' => fn () => producedFor(WarrantSyntax::parse(''), 'course_sections', GenericMode::RequireGeneric)->source->producer(),
    'a derived condition' => fn () => SyntaxProducer::derivedCondition('course_sections', WarrantTestSchema::class, 'derived', 'derived', new ConditionNode(nameNode('derived'), [], SyntaxLocation::noProducer())),
    'a raw condition' => fn () => SyntaxProducer::rawCondition(),
]);

it('refuses an import before a condition', function () {
    expect(importMistakes(WarrantSyntax::parse("@import /roles\nis_teacher")))
        ->toBe([[DiagnosticCode::ImportBeforeExpression, '@import /roles']]);
});

it('refuses rules in a when block of the prelude', function () {
    $syntax = ruleFileText("when is_admin {\n@import /roles\nthey can view\n}\nfor course_sections { }");

    expect(importMistakes(producedFor($syntax, 'course_sections', GenericMode::RequireNotGeneric)))
        ->toBe([[DiagnosticCode::ImportMixedWithRules, 'they can view']]);
});

it('checks a prelude when condition against the global schemas', function () {
    $syntax = WarrantSyntax::parse("when is_teachr { @import /roles }\nthey can view");

    expect(importMistakes(producedFor($syntax, 'course_sections', GenericMode::RequireNotGeneric)))
        ->toBe([[DiagnosticCode::UnknownCondition, 'is_teachr']]);
});

// -- what a rule file holds -----------------------------------------------------

it('refuses rules with no for header in a rule file', function (string $text, string $covered) {
    expect(importMistakes(ruleFileText($text))[0] ?? null)->toBe([DiagnosticCode::HeaderlessFile, $covered]);
})->with([
    'rules' => ["@import /roles\nthey can view", 'they can view'],
    'a condition' => ['is_teacher', 'is_teacher'],
]);

it('refuses rules with no for header in a .warrant document an editor reads', function () {
    $syntax = WarrantParser::analyze('they can view', SyntaxProducer::editor('/app/rules.warrant'))->syntax;

    expect(array_map(static fn (Diagnostic $d): DiagnosticCode => $d->code, mistakesOf($syntax, new ValidationInput(null, checkBindingValues: false))))
        ->toBe([DiagnosticCode::HeaderlessFile]);
});

it('accepts rules with no for header in a string, and a rule file of imports alone', function () {
    expect(importMistakes(producedFor(WarrantSyntax::parse('they can view'), 'course_sections', GenericMode::RequireNotGeneric)))->toBe([])
        ->and(importMistakes(ruleFileText('@import /roles')))->toBe([])
        ->and(importMistakes(ruleFileText('')))->toBe([]);
});

// -- bindings in the prelude ----------------------------------------------------

it('checks the bindings in a prelude when condition as any other', function () {
    $given = WarrantParser::parse(new BoundSyntax("when is_admin(:subject) { @import /roles }\nthey can view", ['subject' => 'math']));
    $missing = WarrantSyntax::parse("when is_admin(:subject) { @import /roles }\nthey can view");

    expect(mistakesOf($given, new ValidationInput(null)))->toBe([])
        ->and(array_map(static fn (Diagnostic $d): string => $d->message, mistakesOf($missing, new ValidationInput(null))))
        ->toBe(['No binding provided for ":subject".']);
});

// -- a binding as a path ------------------------------------------------------

it('resolves a binding as a path by the value it is given', function () {
    $bound = static fn (mixed $file): WarrantSyntax => WarrantParser::parse(new BoundSyntax("@import :file\nfor course_sections { }", ['file' => $file]));

    expect(importMistakes($bound('/roles')))->toBe([])
        ->and(importMistakes($bound('/missing')))->toBe([[DiagnosticCode::ImportPathUnresolved, ':file']])
        ->and(importMistakes($bound(5)))->toBe([[DiagnosticCode::InvalidBindingValue, ':file']])
        ->and(importMistakes(WarrantSyntax::parse("@import :file\nfor course_sections { }")))->toBe([[DiagnosticCode::MissingBindingValue, ':file']]);
});

it('looks for no path given by a binding when the values are not being checked', function () {
    $syntax = WarrantSyntax::parse("@import :file\nfor course_sections { }");

    expect(mistakesOf($syntax, new ValidationInput(Warrant::registry(), checkBindingValues: false, imports: importFixturesResolver())))->toBe([]);
});

// -- conditions around imports ----------------------------------------------------

it('takes only the global schemas\' conditions in a when around imports', function (string $condition, array $mistakes) {
    $syntax = producedFor(WarrantSyntax::parse("when {$condition} { @import /roles }\nthey can view"), 'course_sections', GenericMode::RequireNotGeneric);

    expect(importMistakes($syntax))->toBe($mistakes);
})->with([
    'a global condition' => ['is_admin', []],
    'a derived condition of a global schema' => ['is_staff_admin', []],
    'can(...) and check(...)' => ['can(view for course_sections) or check(is_teacher for course_sections)', []],
    'a condition of the schema the text is for' => ['is_teacher', [[DiagnosticCode::UnknownCondition, 'is_teacher']]],
]);

it('says why a condition of a keyed schema is refused around imports', function () {
    $syntax = producedFor(WarrantSyntax::parse("when is_teacher { @import /roles }\nthey can view"), 'course_sections', GenericMode::RequireNotGeneric);
    [$mistake] = mistakesOf($syntax, new ValidationInput(Warrant::registry(), imports: importFixturesResolver()));

    expect($mistake->message)->toContain('Condition [is_teacher] is declared by no global schema; a `when` around imports names the conditions of the global schemas only');
});

it('checks a when around imports in a rule file whose schema is not known', function () {
    $syntax = WarrantParser::analyze("when is_teacher { @import /roles }\n\nfor course_sections { }", SyntaxProducer::editor('/app/rules.warrant'))->syntax;

    expect(array_map(static fn (Diagnostic $d): DiagnosticCode => $d->code, mistakesOf($syntax, new ValidationInput(Warrant::registry(), checkBindingValues: false))))
        ->toBe([DiagnosticCode::UnknownCondition]);
});

it('refuses a global condition around imports that the schema the text is for declares too', function () {
    config()->set('warrant.global', [ImportGlobalsSchema::class, ImportShadowedGlobalsSchema::class]);
    useWarrantSchemas(['course_sections' => WarrantTestSchema::class]);

    $syntax = producedFor(WarrantSyntax::parse("when is_teacher { @import /roles }\nthey can view"), 'course_sections', GenericMode::RequireNotGeneric);

    expect(importMistakes($syntax))->toBe([[DiagnosticCode::GlobalConditionShadowed, 'is_teacher']]);
});

