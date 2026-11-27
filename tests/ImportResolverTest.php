<?php

use Warrant\DSL\Imports\IDirectoryImporter;
use Warrant\DSL\Imports\ImportResolver;
use Warrant\DSL\Imports\IndexFileImporter;
use Warrant\DSL\Imports\UnresolvedImportException;
use Warrant\DSL\Parsing\BoundSyntax;
use Warrant\DSL\Parsing\DiagnosticCode;
use Warrant\DSL\Parsing\SyntaxProducer;
use Warrant\DSL\Parsing\SyntaxSource;
use Warrant\Facades\Warrant;
use Warrant\Tests\Fixtures\Imports\TraitRules\TraitRulesSchema;

const IMPORT_FIXTURES = __DIR__.'/Fixtures/Imports';

/**
 * A resolver over the import fixtures, with $aliases.
 *
 * @param array<string, string> $aliases
 */
function fixtureResolver(array $aliases = [], ?IDirectoryImporter $importer = null): ImportResolver
{
    return new ImportResolver(IMPORT_FIXTURES.'/base', $aliases, $importer ?? new IndexFileImporter);
}

/**
 * The files $path names, from $fromFile, each relative to the fixtures.
 *
 * @return list<string>
 */
function resolvedFixtures(ImportResolver $resolver, string $path, ?string $fromFile = IMPORT_FIXTURES.'/base/documents.warrant'): array
{
    return array_map(
        static fn (string $file): string => substr($file, strlen(realpath(IMPORT_FIXTURES)) + 1),
        $resolver->resolve($path, $fromFile),
    );
}

/**
 * Why $path names no file, as its code and message.
 *
 * @return array{0: DiagnosticCode, 1: string}
 */
function unresolvedImport(ImportResolver $resolver, string $path, ?string $fromFile = IMPORT_FIXTURES.'/base/documents.warrant'): array
{
    try {
        $resolver->resolve($path, $fromFile);
    } catch (UnresolvedImportException $e) {
        return [$e->diagnosticCode, $e->getMessage()];
    }

    throw new LogicException("The import [{$path}] resolved.");
}

// -- the three kinds of path ------------------------------------------------------

it('resolves a relative path against the directory of the importing file', function () {
    $resolver = fixtureResolver();

    expect(resolvedFixtures($resolver, './roles/editor'))->toBe(['base/roles/editor.warrant'])
        ->and(resolvedFixtures($resolver, '../shared/tenancy'))->toBe(['shared/tenancy.warrant'])
        ->and(resolvedFixtures($resolver, './editor', IMPORT_FIXTURES.'/base/roles/index.warrant'))->toBe(['base/roles/editor.warrant']);
});

it('resolves a path starting with / against the base path', function () {
    expect(resolvedFixtures(fixtureResolver(), '/roles/editor'))->toBe(['base/roles/editor.warrant']);
});

it('resolves any other path through an alias', function () {
    $resolver = fixtureResolver([
        '@shared' => IMPORT_FIXTURES.'/shared',
        'billing' => IMPORT_FIXTURES.'/lib/billing.warrant',
    ]);

    expect(resolvedFixtures($resolver, '@shared/tenancy'))->toBe(['shared/tenancy.warrant'])
        ->and(resolvedFixtures($resolver, '@shared'))->toBe(['shared/index.warrant'])
        ->and(resolvedFixtures($resolver, 'billing'))->toBe(['lib/billing.warrant']);
});

it('takes the longest alias a path starts with', function () {
    $resolver = fixtureResolver([
        '@shared' => IMPORT_FIXTURES.'/base',
        '@shared/deep' => IMPORT_FIXTURES.'/shared/deep',
    ]);

    expect(resolvedFixtures($resolver, '@shared/deep/tenancy'))->toBe(['shared/deep/tenancy.warrant'])
        ->and(resolvedFixtures($resolver, '@shared/documents'))->toBe(['base/documents.warrant']);
});

it('matches an alias only up to a / or the end of the path', function () {
    $resolver = fixtureResolver(['@shared' => IMPORT_FIXTURES.'/shared']);

    expect(unresolvedImport($resolver, '@sharedx/tenancy')[0])->toBe(DiagnosticCode::UnknownImportAlias);
});

it('matches a file alias only as written, never with more path after it', function () {
    $resolver = fixtureResolver(['billing' => IMPORT_FIXTURES.'/lib/billing']);

    expect(resolvedFixtures($resolver, 'billing'))->toBe(['lib/billing.warrant'])
        ->and(unresolvedImport($resolver, 'billing/x')[0])->toBe(DiagnosticCode::UnknownImportAlias);
});

// -- files and directories ------------------------------------------------------

it('takes the .warrant extension written or left off', function () {
    $resolver = fixtureResolver();

    expect(resolvedFixtures($resolver, '/documents.warrant'))->toBe(['base/documents.warrant'])
        ->and(resolvedFixtures($resolver, '/documents'))->toBe(['base/documents.warrant']);
});

it('reads a directory as its index.warrant', function () {
    expect(resolvedFixtures(fixtureResolver(), '/roles'))->toBe(['base/roles/index.warrant']);
});

it('takes a file before a directory of the same name', function () {
    expect(resolvedFixtures(fixtureResolver(), '/both'))->toBe(['base/both.warrant']);
});

it('imports the files a directory importer gives, in its order', function () {
    $importer = new class implements IDirectoryImporter
    {
        public function filesIn(string $directory): array
        {
            return [$directory.'/editor.warrant', $directory.'/index.warrant'];
        }
    };

    expect(resolvedFixtures(fixtureResolver([], $importer), '/roles'))
        ->toBe(['base/roles/editor.warrant', 'base/roles/index.warrant']);
});

// -- paths that name no file ----------------------------------------------------

it('reports a path that names no file or directory, saying where it looked', function () {
    [$code, $message] = unresolvedImport(fixtureResolver(), './roles/missing');

    expect($code)->toBe(DiagnosticCode::ImportPathUnresolved)
        ->and($message)->toBe(sprintf(
            'The import [./roles/missing] names no rule file: there is no [%1$s.warrant] and no directory [%1$s].',
            IMPORT_FIXTURES.'/base/roles/missing',
        ));
});

it('reports a written .warrant file that is not there', function () {
    expect(unresolvedImport(fixtureResolver(), '/missing.warrant'))->toBe([
        DiagnosticCode::ImportPathUnresolved,
        sprintf('The import [/missing.warrant] names no rule file: there is no [%s/base/missing.warrant].', IMPORT_FIXTURES),
    ]);
});

it('reports a directory with no index.warrant as such', function () {
    expect(unresolvedImport(fixtureResolver(), '/empty'))->toBe([
        DiagnosticCode::ImportDirectoryWithoutIndex,
        sprintf('The import [/empty] names the directory [%s/base/empty], which has no index.warrant.', IMPORT_FIXTURES),
    ]);
});

it('reports a path matching no alias, naming the aliases there are', function () {
    expect(unresolvedImport(fixtureResolver(['@shared' => IMPORT_FIXTURES.'/shared', '@lib' => IMPORT_FIXTURES.'/lib']), 'documents'))->toBe([
        DiagnosticCode::UnknownImportAlias,
        'No import alias matches [documents]; the aliases are @shared, @lib. A path from the base path starts with /, and a relative one with ./ or ../.',
    ])->and(unresolvedImport(fixtureResolver(), 'documents')[1])
        ->toBe('No import alias matches [documents], and none is set. A path from the base path starts with /, and a relative one with ./ or ../.');
});

it('reports a relative path in text that belongs to no file', function () {
    expect(unresolvedImport(fixtureResolver(), './roles/editor', null)[0])->toBe(DiagnosticCode::RelativeImportWithoutFile)
        ->and(resolvedFixtures(fixtureResolver(), '/roles/editor', null))->toBe(['base/roles/editor.warrant']);
});

it('reports a path written for one kind of machine', function (string $path) {
    expect(unresolvedImport(fixtureResolver(), $path)[0])->toBe(DiagnosticCode::ImportPathNotPortable);
})->with([
    'a backslash' => ['.\\roles\\editor'],
    'a Windows drive' => ['C:/warrant/documents'],
]);

it('refuses an alias that starts like another kind of path, or a binding', function (string $alias) {
    expect(fn () => fixtureResolver([$alias => IMPORT_FIXTURES.'/shared']))
        ->toThrow(InvalidArgumentException::class, 'An import alias starts with none of . / and :');
})->with(['./shared', '/shared', ':shared', '']);

// -- the application's resolver -------------------------------------------------

it('builds the application\'s resolver from config, and takes aliases a package adds', function () {
    config()->set('warrant.imports.base_path', IMPORT_FIXTURES.'/base');
    config()->set('warrant.imports.aliases', ['@shared' => IMPORT_FIXTURES.'/shared']);
    app()->forgetInstance(ImportResolver::class);

    Warrant::importAlias('@lib', IMPORT_FIXTURES.'/lib');
    $resolver = app(ImportResolver::class);

    expect(resolvedFixtures($resolver, '/documents'))->toBe(['base/documents.warrant'])
        ->and(resolvedFixtures($resolver, '@shared/tenancy'))->toBe(['shared/tenancy.warrant'])
        ->and(resolvedFixtures($resolver, '@lib/billing'))->toBe(['lib/billing.warrant']);
});

// -- the file a text belongs to -------------------------------------------------

it('says a text read from a file belongs to that file', function () {
    $source = new SyntaxSource(BoundSyntax::fromFile(IMPORT_FIXTURES.'/base/documents'));

    expect($source->file())->toBe(IMPORT_FIXTURES.'/base/documents.warrant');
});

it('says text written through warrant() belongs to the file that called it', function () {
    expect((new SyntaxSource(warrant('they can view')))->file())->toBe(__FILE__);
});

it('says text an editor read belongs to the document it read', function () {
    $source = new SyntaxSource(new BoundSyntax('they can view'), SyntaxProducer::editor('/app/rules.php'));

    expect($source->file())->toBe('/app/rules.php');
});

it('says a string a method answered with belongs to the file declaring the method, a trait\'s included', function () {
    $source = new SyntaxSource(new BoundSyntax('they can view'), SyntaxProducer::schemaRules('documents', TraitRulesSchema::class));

    expect($source->file())->toBe(realpath(IMPORT_FIXTURES.'/TraitRules/WritesRulesText.php'));
});

it('says text belongs to no file when nothing it came from is one', function () {
    expect((new SyntaxSource(new BoundSyntax('they can view')))->file())->toBeNull()
        ->and((new SyntaxSource(null, SyntaxProducer::rawCondition()))->file())->toBeNull();
});
