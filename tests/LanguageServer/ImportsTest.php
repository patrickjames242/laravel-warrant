<?php

require_once __DIR__.'/Support.php';

use Warrant\DSL\Parsing\DiagnosticCode;
use Warrant\LanguageServer\Documents\Document;
use Warrant\LanguageServer\Documents\Uri;
use Warrant\LanguageServer\Features\Completion;
use Warrant\LanguageServer\Features\Definition;
use Warrant\LanguageServer\Features\Diagnostics;
use Warrant\LanguageServer\Features\Hover;
use Warrant\LanguageServer\Vocabulary\ApplicationSchemaReader;
use Warrant\LanguageServer\Vocabulary\ImportSettings;
use Warrant\LanguageServer\Vocabulary\VocabularyIndex;
use Warrant\LanguageServer\VocabularyMode;
use Warrant\LanguageServer\Workspace;

/**
 * The codes of the diagnostics on $text, open at $relativePath in the imports
 * fixture project, with each the text it covers.
 *
 * @return list<array{0: string, 1: string}>
 */
function importDiagnostics(string $relativePath, string $text, ?VocabularyIndex $vocabulary = null, VocabularyMode $mode = VocabularyMode::Static): array
{
    $root = fixtureRoot('imports');
    $workspace = new Workspace($root, $mode, $vocabulary ?? fixtureVocabulary('imports'));
    $document = new Document(Uri::fromPath($root.'/'.$relativePath), $root.'/'.$relativePath, $text, 1);
    $workspace->open($document);

    return array_map(
        static fn (array $diagnostic): array => [
            $diagnostic['code'],
            substr($document->text, $document->offsetAt($diagnostic['range']['start']), $document->offsetAt($diagnostic['range']['end']) - $document->offsetAt($diagnostic['range']['start'])),
        ],
        Diagnostics::of($workspace, $document),
    );
}

it('reads the base path and the aliases it can from the config', function () {
    $settings = fixtureVocabulary('imports')->imports;

    expect($settings?->basePath)->toBe(fixtureRoot('imports').'/resources/rules')
        ->and($settings?->aliases)->toBe(['@shared' => fixtureRoot('imports').'/resources/shared'])
        ->and($settings?->everyAliasKnown)->toBeFalse()
        ->and($settings?->readsDirectoryIndexes)->toBeTrue();
});

it('reports an import in a .warrant file that names no rule file, and none that do', function () {
    expect(importDiagnostics('resources/rules/main.warrant', "@import /missing\n@import /roles\n@import ./documents\n@import @shared/tenancy\n\nfor documents { }"))
        ->toBe([[DiagnosticCode::ImportPathUnresolved->value, '/missing']]);
});

it('reports a directory with no index.warrant', function () {
    expect(importDiagnostics('resources/rules/main.warrant', "@import /empty\n\nfor documents { }"))
        ->toBe([[DiagnosticCode::ImportDirectoryWithoutIndex->value, '/empty']]);
});

it('leaves an unknown alias unreported when not every alias could be read', function () {
    expect(importDiagnostics('resources/rules/main.warrant', "@import @computed/x\n\nfor documents { }"))->toBe([]);
});

it('reports an unknown alias when every alias is known', function () {
    $vocabulary = new VocabularyIndex(imports: new ImportSettings(fixtureRoot('imports').'/resources/rules'));

    expect(importDiagnostics('resources/rules/main.warrant', "@import @computed/x\n\nfor documents { }", $vocabulary))
        ->toBe([[DiagnosticCode::UnknownImportAlias->value, '@computed/x']]);
});

it('leaves a directory with no index unreported when the project imports directories its own way', function () {
    $vocabulary = new VocabularyIndex(imports: new ImportSettings(fixtureRoot('imports').'/resources/rules', readsDirectoryIndexes: false));

    expect(importDiagnostics('resources/rules/main.warrant', "@import /empty\n\nfor documents { }", $vocabulary))->toBe([]);
});

it('reports a warrant_import() path in PHP that names no rule file, over the path', function () {
    $php = "<?php\n\nreturn [warrant_import('/roles'), warrant_import('./missing')];\n";

    expect(importDiagnostics('app/Rules.php', $php))->toBe([[DiagnosticCode::ImportPathUnresolved->value, './missing']]);
});

it('checks no import when the schemas are not being read', function () {
    expect(importDiagnostics('resources/rules/main.warrant', "@import /missing\n\nfor documents { }", mode: VocabularyMode::Off))->toBe([]);
});

it('reports a .warrant file with rules and no for header', function () {
    expect(importDiagnostics('resources/rules/main.warrant', 'they can view'))
        ->toBe([[DiagnosticCode::HeaderlessFile->value, 'they can view']]);
});

it('reads the import settings the running application writes', function () {
    $settings = new ImportSettings('/app/rules', ['@pkg' => '/vendor/pkg/rules'], readsDirectoryIndexes: false);

    expect(ApplicationSchemaReader::indexFrom([], [], json_decode((string) json_encode($settings->toArray()), true))->imports)->toEqual($settings)
        ->and(ApplicationSchemaReader::indexFrom([], [], null)->imports)->toBeNull();
});

// -- definition, hover and completion ---------------------------------------------

/**
 * A workspace over the imports fixture with $text, a `|` marking the cursor,
 * open at $relativePath; and the cursor's position.
 *
 * @return array{0: Workspace, 1: Document, 2: array{line: int, character: int}}
 */
function openImportsFixture(string $relativePath, string $text): array
{
    [$text, $position] = positionOfBar($text);
    $root = fixtureRoot('imports');
    $workspace = new Workspace($root, VocabularyMode::Static, fixtureVocabulary('imports'));
    $document = new Document(Uri::fromPath($root.'/'.$relativePath), $root.'/'.$relativePath, $text, 1);
    $workspace->open($document);

    return [$workspace, $document, $position];
}

it('goes from an import path to the file it names', function (string $relativePath, string $text, string $file) {
    $location = Definition::at(...openImportsFixture($relativePath, $text));

    expect($location['uri'] ?? null)->toBe(Uri::fromPath(realpath(fixtureRoot('imports').'/'.$file)))
        ->and($location['range']['start'] ?? null)->toBe(['line' => 0, 'character' => 0]);
})->with([
    'an @import in a rule file' => ['resources/rules/main.warrant', "@import /ro|les\n\nfor documents { }", 'resources/rules/roles/index.warrant'],
    'a quoted @import' => ['resources/rules/main.warrant', "@import '@shared/ten|ancy'\n\nfor documents { }", 'resources/shared/tenancy.warrant'],
    'warrant_import() in PHP' => ['app/Rules.php', "<?php\n\nreturn warrant_import('../resources/rules/docu|ments');\n", 'resources/rules/documents.warrant'],
]);

it('shows the files an import path names, or why it names none', function () {
    $named = Hover::at(...openImportsFixture('resources/rules/main.warrant', "@import /ro|les\n\nfor documents { }"));
    $missing = Hover::at(...openImportsFixture('resources/rules/main.warrant', "@import /mis|sing\n\nfor documents { }"));

    expect($named['contents']['value'] ?? null)->toBe("**Imports**\n\n`resources/rules/roles/index.warrant`")
        ->and($missing['contents']['value'] ?? null)->toStartWith('The import [/missing] names no rule file');
});

it('offers the ways a path begins, and the aliases, at the start of an import path', function () {
    $labels = array_column(Completion::at(...openImportsFixture('resources/rules/main.warrant', "@import |\n\nfor documents { }")), 'label');

    expect($labels)->toBe(['./', '../', '/', '@shared/']);
});

it('offers the directories and rule files in the directory written so far', function (string $text, array $labels) {
    expect(array_column(Completion::at(...openImportsFixture('resources/rules/main.warrant', $text)), 'label'))->toBe($labels);
})->with([
    'from the base path' => ["@import /|\n\nfor documents { }", ['documents', 'empty/', 'roles/']],
    'through an alias' => ["@import @shared/t|\n\nfor documents { }", ['tenancy']],
    'relative, part typed' => ["@import ./roles/|\n\nfor documents { }", ['index']],
]);

it('offers paths inside a warrant_import() string', function () {
    expect(array_column(Completion::at(...openImportsFixture('app/Rules.php', "<?php\n\nreturn warrant_import('/|');\n")), 'label'))
        ->toBe(['documents', 'empty/', 'roles/']);
});

it('replaces only what is typed after the last /', function () {
    [$workspace, $document, $position] = openImportsFixture('resources/rules/main.warrant', "@import /rol|\n\nfor documents { }");
    $roles = array_values(array_filter(Completion::at($workspace, $document, $position), static fn (array $item): bool => $item['label'] === 'roles/'))[0];

    expect($roles['textEdit']['range'])->toBe(['start' => ['line' => 0, 'character' => 9], 'end' => ['line' => 0, 'character' => 12]]);
});
