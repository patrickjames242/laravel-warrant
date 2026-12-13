<?php

require_once __DIR__.'/Support.php';
require_once __DIR__.'/UsagesTest.php';

use Warrant\LanguageServer\Documents\Document;
use Warrant\LanguageServer\Documents\Uri;
use Warrant\LanguageServer\Features\CodeLenses;
use Warrant\LanguageServer\Features\DocumentHighlights;
use Warrant\LanguageServer\Features\References;
use Warrant\LanguageServer\Features\Rename;
use Warrant\LanguageServer\Protocol\RequestFailed;
use Warrant\LanguageServer\Workspace;

/*
 * The standard references, rename, document highlight and code lens requests,
 * answered from the server's own usages for an editor with no client of its
 * own for them.
 */

const DOCUMENT_SCHEMA = 'app/Schemas/DocumentSchema.php';

/**
 * A workspace with the fixture's DocumentSchema open as it is on disk, and the
 * LSP position $past bytes into the first $needle in it.
 *
 * @return array{0: Workspace, 1: Document, 2: array{line: int, character: int}}
 */
function openSchemaAt(string $needle, int $past = 0): array
{
    $text = (string) file_get_contents(fixtureRoot().'/'.DOCUMENT_SCHEMA);
    [$workspace, $document] = openInFixture(DOCUMENT_SCHEMA, $text);

    return [$workspace, $document, $document->positionAt((int) strpos($text, $needle) + $past)];
}

/**
 * Each edit of a workspace edit's `changes`, as `<file>:<line>:<character> <new text>`.
 *
 * @param array<string, mixed>|null $edit
 * @return list<string>
 */
function describeEdits(?array $edit): array
{
    $described = [];

    foreach ($edit['changes'] ?? [] as $uri => $edits) {
        foreach ($edits as $change) {
            $described[] = usageStarts([['uri' => $uri, 'range' => $change['range']]])[0].' '.$change['newText'];
        }
    }

    sort($described);

    return $described;
}

/**
 * The reason $request fails with.
 */
function failureOf(Closure $request): string
{
    try {
        $request();
    } catch (RequestFailed $failure) {
        return $failure->getMessage();
    }

    return 'no failure';
}

it('finds a condition\'s uses from its name in rule text, with its method first when the declaration is asked for', function () {
    [$text, $position] = positionOfBar('for documents { if is_ow|ner they can edit }');
    [$workspace, $document] = openInFixture('open.warrant', $text);

    $without = References::at($workspace, $document, $position, includeDeclaration: false);
    $with = References::at($workspace, $document, $position, includeDeclaration: true);

    expect(usageStarts($without))->toBe([
        'app/Schemas/DocumentSchema.php:51:47',
        'app/Schemas/DocumentSchema.php:61:15',
        'app/Schemas/DocumentSchema.php:68:15',
        'resources/rules/documents.warrant:1:3',
        'open.warrant:0:19',
    ])
        ->and(usageStarts($with))->toBe(['app/Schemas/DocumentSchema.php:37:20', ...usageStarts($without)])
        ->and($with[0]['range']['end'])->toBe(['line' => 37, 'character' => 27]);
});

it('finds a condition\'s uses from the name of its method in PHP', function () {
    [$workspace, $document, $position] = openSchemaAt('isOwner(', 3);

    expect(usageStarts(References::at($workspace, $document, $position, includeDeclaration: false)))->toBe([
        'app/Schemas/DocumentSchema.php:51:47',
        'app/Schemas/DocumentSchema.php:61:15',
        'app/Schemas/DocumentSchema.php:68:15',
        'resources/rules/documents.warrant:1:3',
    ]);
});

it('finds a condition\'s uses from the key its attribute gives it, and its key as its declaration', function () {
    [$workspace, $document, $position] = openSchemaAt("'in_folder'", 4);
    $document = $workspace->document($document->uri);

    $found = References::at($workspace, $document, $position, includeDeclaration: true);

    expect(usageStarts($found)[0])->toBe('app/Schemas/DocumentSchema.php:42:25')
        ->and($found[0]['range']['end']['character'])->toBe(34);
});

it('finds an ability\'s uses from the value of its constant', function () {
    [$workspace, $document, $position] = openSchemaAt("'edit'", 2);

    expect(usageStarts(References::at($workspace, $document, $position, includeDeclaration: true)))->toBe([
        'app/Schemas/DocumentSchema.php:25:25',
        'resources/rules/documents.warrant:1:27',
    ]);
});

it('finds every place a context key is written', function () {
    [$text, $position] = positionOfBar('for documents { if can(view for folders(@context fol|der)) they can view }');
    [$workspace, $document] = openInFixture('open.warrant', $text);

    expect(usageStarts(References::at($workspace, $document, $position, includeDeclaration: true)))->toBe([
        'app/Schemas/DocumentSchema.php:69:45',
        'open.warrant:0:49',
    ]);
});

it('finds nothing on a name that names nothing, or a PHP name that declares nothing', function () {
    [$text, $position] = positionOfBar('for docu|ments { they can view }');
    [$workspace, $document] = openInFixture('open.warrant', $text);

    expect(References::at($workspace, $document, $position, includeDeclaration: true))->toBe(null);

    [$workspace, $document, $position] = openSchemaAt('function rules', 12);

    expect(References::at($workspace, $document, $position, includeDeclaration: true))->toBeNull();
});

it('highlights the as that names a frame and each @column that refers to it, in this document only', function () {
    [$text, $position] = positionOfBar('for documents { if check(in_folder(@column d.id) for documents(1) as |d) they can view }');
    [$workspace, $document] = openInFixture('open.warrant', $text);

    expect(DocumentHighlights::at($workspace, $document, $position))->toBe([
        ['range' => ['start' => ['line' => 0, 'character' => 43], 'end' => ['line' => 0, 'character' => 44]], 'kind' => 1],
        ['range' => ['start' => ['line' => 0, 'character' => 69], 'end' => ['line' => 0, 'character' => 70]], 'kind' => 1],
    ]);

    [$text, $position] = positionOfBar('for documents { if can(view for folders(@context fol|der)) they can view }');
    [$workspace, $document] = openInFixture('open.warrant', $text);

    expect(DocumentHighlights::at($workspace, $document, $position))->toHaveCount(1);

    [$text, $position] = positionOfBar('for documents { if is_ow|ner they can view }');
    [$workspace, $document] = openInFixture('open.warrant', $text);

    expect(DocumentHighlights::at($workspace, $document, $position))->toBeNull();
});

it('prepares a rename of a condition from rule text, with the name\'s range and the name', function () {
    [$text, $position] = positionOfBar('for documents { if is_ow|ner they can edit }');
    [$workspace, $document] = openInFixture('open.warrant', $text);

    expect(Rename::prepare($workspace, $document, $position))->toBe([
        'range' => ['start' => ['line' => 0, 'character' => 19], 'end' => ['line' => 0, 'character' => 27]],
        'placeholder' => 'is_owner',
    ]);
});

it('leaves a rename on a method\'s own name to PHP', function () {
    [$workspace, $document, $position] = openSchemaAt('isOwner(', 3);

    expect(Rename::prepare($workspace, $document, $position))->toBeNull()
        ->and(Rename::edits($workspace, $document, $position, 'is_author', false))->toBeNull();
});

it('refuses to rename an ability, a constant, a schema or a context key, saying why', function () {
    $refusal = static function (string $text): string {
        [$text, $position] = positionOfBar($text);
        [$workspace, $document] = openInFixture('open.warrant', $text);

        return failureOf(static fn () => Rename::prepare($workspace, $document, $position));
    };

    expect($refusal('for documents { they can ar|chive }'))->toBe('An ability is not renamed with its uses in rule text.')
        ->and($refusal('for documents { if can(view for folders(@context fol|der)) they can view }'))->toBe('A context key is not renamed: the PHP that gives a check its context names it too.');

    [$workspace, $document, $position] = openSchemaAt('DocumentSchema extends', 3);

    // A schema's class is PHP's own name, which a rename leaves to PHP.
    expect(Rename::prepare($workspace, $document, $position))->toBeNull();
});

it('renames a condition named by its method: the method by its declaration, and every use in rule text', function () {
    [$text, $position] = positionOfBar('for documents { if is_ow|ner they can edit }');
    [$workspace, $document] = openInFixture('open.warrant', $text);

    expect(describeEdits(Rename::edits($workspace, $document, $position, 'is_author', false)))->toBe([
        'app/Schemas/DocumentSchema.php:37:20 isAuthor',
        'app/Schemas/DocumentSchema.php:51:47 is_author',
        'app/Schemas/DocumentSchema.php:61:15 is_author',
        'app/Schemas/DocumentSchema.php:68:15 is_author',
        'open.warrant:0:19 is_author',
        'resources/rules/documents.warrant:1:3 is_author',
    ]);
});

it('renames a condition named by its key: the key, not the method', function () {
    [$workspace, $document, $position] = openSchemaAt("'in_folder'", 4);

    expect(describeEdits(Rename::edits($workspace, $document, $position, 'in_directory', false)))
        ->toBe(['app/Schemas/DocumentSchema.php:42:25 in_directory']);
});

it('renames a frame name with each place it is written', function () {
    [$text, $position] = positionOfBar('for documents { if check(in_folder(@column d.id) for documents(1) as |d) they can view }');
    [$workspace, $document] = openInFixture('open.warrant', $text);

    expect(describeEdits(Rename::edits($workspace, $document, $position, 'doc', false)))
        ->toBe(['open.warrant:0:43 doc', 'open.warrant:0:69 doc']);
});

it('changes nothing for a rename to the name it has', function () {
    [$text, $position] = positionOfBar('for documents { if is_ow|ner they can edit }');
    [$workspace, $document] = openInFixture('open.warrant', $text);

    expect(Rename::edits($workspace, $document, $position, 'is_owner', false))->toBe(['changes' => []]);
});

it('refuses a new name rule text cannot write, one the schema already has, and one no method can have', function () {
    [$text, $position] = positionOfBar('for documents { if is_ow|ner they can edit }');
    [$workspace, $document] = openInFixture('open.warrant', $text);
    $renaming = static fn (string $newName): string => failureOf(static fn () => Rename::edits($workspace, $document, $position, $newName, false));

    expect($renaming('if'))->toBe("Rule text cannot write 'if' as a name.")
        ->and($renaming('is owner'))->toBe("Rule text cannot write 'is owner' as a name.")
        ->and($renaming('in_team'))->toBe("A schema that has this condition already has one named 'in_team'.")
        ->and($renaming('is-author'))->toBe("No PHP method has the name 'is-author' in rule text, so the method cannot take it.");

    [$workspace, $document, $position] = openSchemaAt("'in_folder'", 4);

    // A key takes any name rule text can write.
    expect(describeEdits(Rename::edits($workspace, $document, $position, 'in-folder', false)))
        ->toBe(['app/Schemas/DocumentSchema.php:42:25 in-folder']);
});

it('offers the builder strings that may name a renamed condition, for confirming one by one, to an editor that takes change annotations', function () {
    $builder = fixtureRoot().'/app/Policies/DocumentPolicy.php';
    @mkdir(dirname($builder));
    file_put_contents($builder, "<?php\n\nBuild::rule()->if('is_owner')->orIf(\"is_owner\")->theyCan('edit');\nBuild::check('is_owner');\n\$x = 'is_owner';\n");

    try {
        [$text, $position] = positionOfBar('for documents { if is_ow|ner they can edit }');
        [$workspace, $document] = openInFixture('open.warrant', $text);

        $plain = Rename::edits($workspace, $document, $position, 'is_author', false);
        $annotated = Rename::edits($workspace, $document, $position, 'is_author', true);
        $policy = array_values(array_filter($annotated['documentChanges'], static fn (array $change): bool => str_ends_with($change['textDocument']['uri'], 'DocumentPolicy.php')));

        expect(describeEdits($plain))->not->toContain(fn (string $edit): bool => str_contains($edit, 'DocumentPolicy'))
            ->and($policy)->toHaveCount(1)
            ->and(array_map(static fn (array $edit): array => [$edit['range']['start'], $edit['annotationId']], $policy[0]['edits']))->toBe([
                [['line' => 2, 'character' => 19], 'warrant.mayName'],
                [['line' => 2, 'character' => 37], 'warrant.mayName'],
                [['line' => 3, 'character' => 14], 'warrant.mayName'],
            ])
            ->and($annotated['changeAnnotations']['warrant.mayName']['needsConfirmation'])->toBeTrue()
            ->and(count($annotated['documentChanges']))->toBe(4);
    } finally {
        @unlink($builder);
        @rmdir(dirname($builder));
    }
});

it('counts the uses in rule text above each member of a PHP file that declares something, listing them when chosen', function () {
    [$workspace, $document] = openSchemaAt('isOwner');

    $lenses = [];

    foreach (CodeLenses::of($workspace, $document) as $lens) {
        $lenses[usageStarts([['uri' => $document->uri, 'range' => $lens['range']]])[0]] = $lens['command']['title'];
    }

    expect($lenses)->toMatchArray([
        'app/Schemas/DocumentSchema.php:18:6' => 'no uses in rule text',
        'app/Schemas/DocumentSchema.php:25:17' => '1 use in rule text',
        'app/Schemas/DocumentSchema.php:28:17' => 'no uses in rule text',
        'app/Schemas/DocumentSchema.php:37:20' => '4 uses in rule text',
    ])->and($lenses)->not->toHaveKey('app/Schemas/DocumentSchema.php:65:20');

    $owner = array_values(array_filter(CodeLenses::of($workspace, $document), static fn (array $lens): bool => $lens['range']['start'] === ['line' => 37, 'character' => 20]))[0];

    expect($owner['command']['command'])->toBe('editor.action.showReferences')
        ->and($owner['command']['arguments'][0])->toBe($document->uri)
        ->and($owner['command']['arguments'][1])->toBe(['line' => 37, 'character' => 20])
        ->and(usageStarts($owner['command']['arguments'][2]))->toHaveCount(4);
});

it('has no code lenses for a .warrant file, which declares nothing', function () {
    [$workspace, $document] = openInFixture('open.warrant', 'for documents { if is_owner they can view }');

    expect(CodeLenses::of($workspace, $document))->toBe([]);
});

it('turns a method name into its rule-text name and back, as Str::snake() writes it', function () {
    expect(Rename::ruleTextNameOf('isOwner'))->toBe('is_owner')
        ->and(Rename::ruleTextNameOf('inHTTPZone'))->toBe('in_h_t_t_p_zone')
        ->and(Rename::methodNameFor('is_owner'))->toBe('isOwner')
        ->and(Rename::methodNameFor('group_123'))->toBe('group_123')
        ->and(Rename::methodNameFor('_private_thing'))->toBe('_privateThing')
        ->and(Rename::methodNameFor('is-owner'))->toBeNull()
        ->and(Rename::methodNameFor('Is_owner'))->toBeNull();
});

it('renames a condition a trait declares, finding its method in the trait\'s file though that file holds no rule text', function () {
    [$text, $position] = positionOfBar('for documents { if in_te|am(1) they can view }');
    [$workspace, $document] = openInFixture('open.warrant', $text);

    expect(describeEdits(Rename::edits($workspace, $document, $position, 'on_team', false)))->toBe([
        'app/Schemas/ChecksTeams.php:15:20 onTeam',
        'app/Schemas/DocumentSchema.php:51:59 on_team',
        'app/Schemas/DocumentSchema.php:76:50 on_team',
        'open.warrant:0:19 on_team',
    ]);
});

it('renames a user relation named by its key from rule text: the key, and every use', function () {
    [$text, $position] = positionOfBar('for documents { if can(view for their own_fol|ders) they can view }');
    [$workspace, $document] = openInFixture('open.warrant', $text);

    expect(Rename::prepare($workspace, $document, $position))->toBe([
        'range' => ['start' => ['line' => 0, 'character' => 38], 'end' => ['line' => 0, 'character' => 49]],
        'placeholder' => 'own_folders',
    ])->and(describeEdits(Rename::edits($workspace, $document, $position, 'my_folders', false)))->toBe([
        'app/Schemas/DocumentSchema.php:91:73 my_folders',
        'open.warrant:0:38 my_folders',
    ]);
});

it('renames a global schema\'s user relation named by its method: the method, and every use', function () {
    [$text, $position] = positionOfBar('for billing { if can(view for their tenant_doc|uments) they can view }');
    [$workspace, $document] = openInFixture('open.warrant', $text);

    expect(describeEdits(Rename::edits($workspace, $document, $position, 'tenant_docs', false)))->toBe([
        'app/Schemas/TenancySchema.php:46:20 tenantDocs',
        'open.warrant:0:36 tenant_docs',
    ]);
});

it('refuses a user relation\'s rename to a name that would change what a lookup finds, and allows one a row relation has', function () {
    [$text, $position] = positionOfBar('for documents { if can(view for their own_fol|ders) they can view }');
    [$workspace, $document] = openInFixture('open.warrant', $text);
    $renaming = static fn (string $newName): string => failureOf(static fn () => Rename::edits($workspace, $document, $position, $newName, false));

    expect($renaming('in_team'))->toContain("'in_team'")
        ->and($renaming('tenant_documents'))->toContain("'tenant_documents'")
        ->and(describeEdits(Rename::edits($workspace, $document, $position, 'folder', false)))->toContain('open.warrant:0:38 folder');

    [$text, $position] = positionOfBar('for billing { if can(view for their tenant_doc|uments) they can view }');
    [$workspace, $document] = openInFixture('open.warrant', $text);

    expect(failureOf(static fn () => Rename::edits($workspace, $document, $position, 'own_folders', false)))->toContain("'own_folders'");
});

it('counts the uses of a user relation in a code lens over its method, in a keyed schema and in a global one', function () {
    [$workspace] = openInFixture('open.warrant', "for documents { if can(view for their own_folders) they can view }\nfor billing { if check(is_owner for their tenant_documents) or can(view for any of their tenant_documents) they can view }");
    $titles = [];

    foreach (['app/Schemas/DocumentSchema.php' => 92, 'app/Schemas/TenancySchema.php' => 46] as $path => $line) {
        $file = fixtureRoot().'/'.$path;
        $document = new Document(Uri::fromPath($file), $file, (string) file_get_contents($file), 1);
        $workspace->open($document);
        $titles[$path] = array_values(array_map(
            static fn (array $lens): string => $lens['command']['title'],
            array_filter(CodeLenses::of($workspace, $document), static fn (array $lens): bool => $lens['range']['start']['line'] === $line),
        ));
    }

    expect($titles)->toBe([
        'app/Schemas/DocumentSchema.php' => ['1 use in rule text'],
        'app/Schemas/TenancySchema.php' => ['2 uses in rule text'],
    ]);
});

it('refuses a condition\'s rename to a name that would change what a lookup finds, from a keyed schema and from a global one', function () {
    $refusal = static function (string $source, string $newName): ?string {
        [$text, $position] = positionOfBar($source);
        [$workspace, $document] = openInFixture('open.warrant', $text);

        try {
            Rename::edits($workspace, $document, $position, $newName, false);

            return null;
        } catch (RequestFailed $failure) {
            return $failure->getMessage();
        }
    };

    // The schema's own is_staff would hide the global's from every rule the schema has.
    expect($refusal('for documents { if is_ow|ner they can edit }', 'is_staff'))->toContain("'is_staff'")
        // A global's in_team would be hidden by the documents' own in its rules.
        ->and($refusal('for documents { if is_st|aff they can edit }', 'in_team'))->toContain("'in_team'")
        // A name no schema has is free.
        ->and($refusal('for documents { if is_st|aff they can edit }', 'is_admin'))->toBeNull();
});

it('refuses a template\'s rename to a name that would change what a lookup finds, from a keyed schema and from a global one', function () {
    $refusal = static function (string $source, string $newName): ?string {
        [$text, $position] = positionOfBar($source);
        [$workspace, $document] = openInFixture('open.warrant', $text);

        try {
            Rename::edits($workspace, $document, $position, $newName, false);

            return null;
        } catch (RequestFailed $failure) {
            return $failure->getMessage();
        }
    };

    expect($refusal('for documents { @include owner_ed|its for edit }', 'tenant_only'))->toContain("'tenant_only'")
        ->and($refusal('for documents { @include tenant_o|nly for edit }', 'owner_edits'))->toContain("'owner_edits'")
        // A template may share a condition's name; they are looked up apart.
        ->and($refusal('for documents { @include tenant_o|nly for edit }', 'is_owner'))->toBeNull();
});
