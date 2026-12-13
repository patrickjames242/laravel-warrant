<?php

use Warrant\DSL\Resolution\KeyedSchemaId;
require_once __DIR__.'/Support.php';

use Warrant\LanguageServer\Vocabulary\ApplicationSchemaReader;
use Warrant\PhpSource\ClassFileLocator;
use Warrant\LanguageServer\Vocabulary\StaticSchemaScanner;
use Warrant\LanguageServer\Vocabulary\VocabularyIndex;
use Warrant\Schema\Conditions\ConditionKind;

it('reads the schemas config/warrant.php registers, by key, however the class is written', function () {
    $scanner = new StaticSchemaScanner(fixtureRoot(), ClassFileLocator::forProject(fixtureRoot()));

    expect($scanner->registeredSchemas())->toBe([
        'documents' => 'App\Schemas\DocumentSchema',
        'folders' => 'App\Schemas\FolderSchema',
        'billing' => 'App\Schemas\BillingSchema',
        'missing' => 'App\Schemas\MissingSchema',
    ]);
});

it('leaves out a registered schema whose class cannot be found', function () {
    expect(array_keys(fixtureVocabulary()->schemas))->toBe(['documents', 'folders', 'billing']);
});

it('reads abilities from constants, following references and inheritance, with their required context', function () {
    $documents = fixtureVocabulary()->schema('documents');

    expect(array_keys($documents->abilities))->toBe(['view', 'edit', 'archive'])
        ->and($documents->vocabulary->ability('edit')->requiredContext)->toBe(['org'])
        ->and($documents->abilities['view']->file)->toEndWith('BaseSchema.php');
});

it('takes a constant carrying an ability attribute of the project\'s own for an ability', function () {
    expect(fixtureVocabulary()->schema('documents')->vocabulary->ability('archive'))->not->toBeNull();
});

it('reads conditions from methods, their own and their traits\', with their keys, kinds and arguments', function () {
    $documents = fixtureVocabulary()->schema('documents');

    expect(array_keys($documents->conditions))->toEqualCanonicalizing(['in_team', 'is_owner', 'in_folder', 'owner_or_team'])
        ->and($documents->vocabulary->condition('in_folder')->methodName)->toBe('insideFolder')
        ->and($documents->vocabulary->condition('in_team')->kind)->toBe(ConditionKind::Global)
        ->and($documents->vocabulary->condition('in_team')->requiredArgumentCount)->toBe(1)
        ->and($documents->conditions['in_team']->parameters)->toBe(['team', 'role'])
        ->and($documents->vocabulary->condition('owner_or_team')->requiredArgumentCount)->toBe(1)
        ->and($documents->conditions['is_owner']->description)->toBe('Whether the user wrote the document.')
        ->and($documents->conditions['is_owner']->line)->toBe(38);
});

it('reads templates, required context, and whether and how rows are named', function () {
    $vocabulary = fixtureVocabulary();

    expect(array_keys($vocabulary->schema('documents')->templates))->toBe(['owner_edits', 'shared_with'])
        ->and($vocabulary->schema('documents')->vocabulary->ruleTemplate('shared_with')->requiredArgumentCount)->toBe(1)
        ->and($vocabulary->schema('documents')->vocabulary->ruleTemplate('shared_with')->takesContext)->toBeTrue()
        ->and($vocabulary->schema('documents')->vocabulary->ruleTemplate('shared_with')->callOncePerAbility)->toBeTrue()
        ->and($vocabulary->schema('documents')->templates['shared_with']->parameters)->toBe(['team'])
        ->and($vocabulary->schema('documents')->vocabulary->ruleTemplate('owner_edits')->takesContext)->toBeFalse()
        ->and($vocabulary->schema('documents')->requiredContextKeys)->toBe(['org'])
        ->and($vocabulary->schema('documents')->contextKeys())->toBe(['org'])
        ->and($vocabulary->schema('folders')->keyArgumentCount)->toBe(2)
        ->and($vocabulary->schema('billing')->hasRows)->toBeFalse()
        ->and($vocabulary->schema('documents')->hasRows)->toBeTrue()
        ->and($vocabulary->schema('documents')->model)->toBe('App\\Models\\Document')
        ->and($vocabulary->find('documents')->rowMatcher()?->requiredArgumentCount)->toBe(1)
        ->and($vocabulary->find('billing')->rowMatcher())->toBeNull();
});

it('reads row relations, with a key given by position after the schema', function () {
    $vocabulary = fixtureVocabulary();
    $folder = $vocabulary->schema('documents')->rowRelations['folder'];

    expect(array_keys($vocabulary->schema('documents')->rowRelations))->toBe(['folder'])
        ->and($folder->definition->methodName)->toBe('folder')
        ->and($folder->definition->targetSchemaClass)->toBe('App\\Schemas\\FolderSchema')
        ->and($folder->description)->toBe('The folder the document is filed in.')
        ->and($folder->file)->toEndWith('DocumentSchema.php')
        ->and(array_keys($vocabulary->schema('folders')->rowRelations))->toBe(['docs'])
        ->and($vocabulary->find('folders')->rowRelation('docs')?->methodName)->toBe('documents')
        ->and($vocabulary->schema('billing')->rowRelations)->toBe([])
        ->and($vocabulary->constructs()->rowRelation('folder', 'documents')?->targetKey)->toBe('folders');
});

it('reads user relations, on a schema and on a global schema, with a key given by position after the schema', function () {
    $vocabulary = fixtureVocabulary();
    $own = $vocabulary->schema('documents')->userRelations['own_folders'];
    $tenancy = $vocabulary->globalSchema('App\Schemas\TenancySchema');

    expect(array_keys($vocabulary->schema('documents')->userRelations))->toBe(['own_folders', 'home_folder'])
        ->and(array_keys($vocabulary->schema('documents')->rowRelations))->toBe(['folder'])
        ->and($own->definition->methodName)->toBe('createdFolders')
        ->and($own->definition->targetSchemaClass)->toBe('App\\Schemas\\FolderSchema')
        ->and($own->definition->isToMany)->toBeTrue()
        ->and($vocabulary->schema('documents')->rowRelations['folder']->definition->isToMany)->toBeFalse()
        ->and($own->description)->toBe('The folders the user created.')
        ->and($own->member)->toBe('createdFolders')
        ->and(array_keys($tenancy->userRelations))->toBe(['tenant_documents'])
        ->and($vocabulary->constructs()->userRelation('own_folders', new KeyedSchemaId('documents'))?->targetKey)->toBe('folders')
        ->and($vocabulary->constructs()->userRelation('tenant_documents', new KeyedSchemaId('billing'))?->targetKey)->toBe('documents')
        ->and($vocabulary->constructs()->userRelation('own_folders', new KeyedSchemaId('billing')))->toBeNull();
});

it('keeps a constant\'s source when the application\'s reading of it has none', function () {
    $fromApplication = ApplicationSchemaReader::indexFrom([
        'billing' => [
            'class' => 'App\Schemas\BillingSchema',
            'hasRows' => false,
            'keyArgumentCount' => 0,
            'abilities' => [],
            'conditions' => [],
            'templates' => [],
            'requiredContextKeys' => [],
            'constants' => [['name' => 'status', 'value' => null, 'valueIsKnown' => false]],
        ],
    ]);

    $merged = VocabularyIndex::merge($fromApplication, fixtureVocabulary());

    expect($merged->schema('billing')->constants['status']->written)->toBe('InvoiceStatus::Open')
        ->and($merged->schema('billing')->constants['status']->definition->valueIsKnown)->toBeFalse();
});

it('finds a schema\'s key by its class', function () {
    expect(fixtureVocabulary()->keyOf('\App\Schemas\FolderSchema'))->toBe('folders')
        ->and(fixtureVocabulary()->keyOf('App\Other'))->toBeNull();
});

it('merges the application\'s reading over the reading from source, keeping locations it lacks', function () {
    $fromSource = fixtureVocabulary();
    $fromApplication = ApplicationSchemaReader::indexFrom([
        'documents' => [
            'class' => 'App\Schemas\DocumentSchema',
            'hasRows' => true,
            'model' => 'App\\Models\\Document',
            'keyArgumentCount' => 1,
            'abilities' => [['name' => 'view', 'requiredContext' => []], ['name' => 'publish', 'requiredContext' => ['org']]],
            'conditions' => [['name' => 'is_owner', 'method' => 'isOwner', 'kind' => 'Row', 'requiredArgumentCount' => 0]],
            'templates' => [],
            'requiredContextKeys' => [],
        ],
    ]);

    $merged = VocabularyIndex::merge($fromApplication, $fromSource);

    expect(array_keys($merged->schema('documents')->abilities))->toBe(['view', 'publish'])
        ->and($merged->schema('documents')->conditions['is_owner']->line)->toBe(38)
        ->and($merged->schema('folders'))->not->toBeNull();
});

it('reads a user relation whose attribute is imported, under its own name or another, or keyed by name', function () {
    $path = fixtureRoot().'/app/Schemas/DocumentSchema.php';
    $edited = str_replace(
        ['namespace App\\Schemas;', "#[\\Warrant\\Schema\\Relations\\UserRelationToMany(FolderSchema::class, 'own_folders')]"],
        ["namespace App\\Schemas;\n\nuse Warrant\\Schema\\Relations\\UserRelationToMany as UR;", "#[UR(schema: FolderSchema::class, key: 'my_folders')]"],
        (string) file_get_contents($path),
    );

    $index = (new StaticSchemaScanner(fixtureRoot(), ClassFileLocator::forProject(fixtureRoot()), [$path => $edited]))->scan();

    expect(array_keys($index->schema('documents')->userRelations))->toBe(['my_folders', 'home_folder'])
        ->and($index->schema('documents')->userRelations['my_folders']->definition->targetSchemaClass)->toBe('App\\Schemas\\FolderSchema');
});

it('reads how many rows a relation reaches however its attribute is named', function (string $use, string $toMany, string $toOne) {
    $path = fixtureRoot().'/app/Schemas/DocumentSchema.php';
    $edited = str_replace(
        [
            'namespace App\\Schemas;',
            "#[\\Warrant\\Schema\\Relations\\UserRelationToMany(FolderSchema::class, 'own_folders')]",
            '#[\\Warrant\\Schema\\Relations\\UserRelationToOne(FolderSchema::class)]',
        ],
        ["namespace App\\Schemas;\n\n{$use}", "#[{$toMany}(FolderSchema::class, 'own_folders')]", "#[{$toOne}(FolderSchema::class)]"],
        (string) file_get_contents($path),
    );

    $relations = (new StaticSchemaScanner(fixtureRoot(), ClassFileLocator::forProject(fixtureRoot()), [$path => $edited]))
        ->scan()->schema('documents')->userRelations;

    expect(array_map(static fn ($relation): bool => $relation->definition->isToMany, $relations))
        ->toBe(['own_folders' => true, 'home_folder' => false]);
})->with([
    'aliased' => ['use Warrant\\Schema\\Relations\\UserRelationToMany as Many, Warrant\\Schema\\Relations\\UserRelationToOne as One;', 'Many', 'One'],
    'imported in a group' => ['use Warrant\\Schema\\Relations\\{UserRelationToMany, UserRelationContext, UserRelationToOne};', 'UserRelationToMany', 'UserRelationToOne'],
    'under an imported namespace' => ['use Warrant\\Schema\\Relations;', 'Relations\\UserRelationToMany', 'Relations\\UserRelationToOne'],
]);

it('reads no relation from the base attribute, which says neither one nor many', function () {
    $path = fixtureRoot().'/app/Schemas/DocumentSchema.php';
    $edited = str_replace(
        "#[\\Warrant\\Schema\\Relations\\UserRelationToMany(FolderSchema::class, 'own_folders')]",
        "#[\\Warrant\\Schema\\Relations\\UserRelation(FolderSchema::class, 'own_folders')]",
        (string) file_get_contents($path),
    );

    $index = (new StaticSchemaScanner(fixtureRoot(), ClassFileLocator::forProject(fixtureRoot()), [$path => $edited]))->scan();

    expect(array_keys($index->schema('documents')->userRelations))->toBe(['home_folder']);
});

it('reads a file open in the editor as the editor has it, in place of what is saved', function () {
    $path = fixtureRoot().'/app/Schemas/DocumentSchema.php';
    $edited = str_replace('function isOwner(', 'function isAuthor(', (string) file_get_contents($path));

    $index = (new StaticSchemaScanner(fixtureRoot(), ClassFileLocator::forProject(fixtureRoot()), [$path => $edited]))->scan();

    expect(array_keys($index->schema('documents')->conditions))->toContain('is_author')
        ->not->toContain('is_owner')
        ->and(array_keys(fixtureVocabulary()->schema('documents')->conditions))->toContain('is_owner');
});

it('reads #[Constant]s by name, with their values, following references and spreads', function () {
    $billing = fixtureVocabulary()->schema('billing');

    expect(array_keys($billing->constants))->toBe(['invoice_prefix', 'ledger', 'managers', 'computed', 'status'])
        ->and($billing->vocabulary->constant('invoice_prefix')?->value)->toBe('inv')
        ->and($billing->vocabulary->constant('ledger')?->value)->toBe('general')
        ->and($billing->vocabulary->constant('managers')?->value)->toBe(['manage', 'audit', 'review'])
        ->and($billing->vocabulary->constant('managers')?->valueIsKnown)->toBeTrue()
        ->and($billing->vocabulary->constant('manage')?->value)->toBe('manage')
        ->and($billing->constants['invoice_prefix']->member)->toBe('INVOICE_PREFIX')
        ->and($billing->constants['invoice_prefix']->description)->toBe('The prefix every invoice number starts with.')
        ->and($billing->constants['invoice_prefix']->line)->toBe(16);
});

it('reads a #[Constant] whose value its source cannot give as one whose value is not known', function () {
    $billing = fixtureVocabulary()->find('billing');

    expect($billing->constant('computed')?->valueIsKnown)->toBeFalse()
        ->and($billing->constant('status')?->valueIsKnown)->toBeFalse();
});

// -- constants, against the library fixture -----------------------------------

/**
 * The library fixture's `pages` constants, read from source, by name.
 *
 * @return array<string, \Warrant\Schema\Constants\ConstantDefinition>
 */
function libraryPageConstants(): array
{
    return array_map(
        static fn ($declaration) => $declaration->definition,
        fixtureVocabulary('library')->schema('pages')->constants,
    );
}

/**
 * The library fixture's `pages` schema as the engine reads it by reflection,
 * its classes loaded from the fixture's source.
 */
function libraryPagesByReflection(): \Warrant\Schema\Types\Classes\Schema
{
    spl_autoload_register(static function (string $class): void {
        $file = fixtureRoot('library').'/app/'.str_replace('\\', '/', substr($class, strlen('LibraryApp\\'))).'.php';

        if (str_starts_with($class, 'LibraryApp\\') && is_file($file)) {
            require_once $file;
        }
    });

    return (new ReflectionClass('LibraryApp\Schemas\PageSchema'))->newInstanceWithoutConstructor();
}

it('reads every constant of the library fixture as the engine reads it by reflection', function () {
    $engine = [];

    foreach (libraryPagesByReflection()->constants() as $definition) {
        $engine[$definition->name] = $definition->value;
    }

    $scanned = libraryPageConstants();

    // The one name the source cannot give is the one written as an expression.
    expect(array_keys($scanned))->toEqualCanonicalizing(array_values(array_diff(array_keys($engine), ['named_by_expression'])));

    foreach ($scanned as $name => $definition) {
        if ($definition->valueIsKnown) {
            expect($definition->value)->toBe($engine[$name], "constant [{$name}]");
        }
    }
});

it('reads integers in every base and with separators, and floats, as PHP does', function (string $name, int|float $value) {
    expect(libraryPageConstants()[$name]->value)->toBe($value)
        ->and(libraryPageConstants()[$name]->valueIsKnown)->toBeTrue();
})->with([
    ['hex', 0x1F],
    ['big', 1_000],
    ['octal', 0o17],
    ['legacy_octal', 017],
    ['binary', 0b101],
    ['ratio', 1_000.5],
    ['huge', 0xFFFFFFFFFFFFFFFF],
]);

it('reads the escapes of a double-quoted string as PHP does', function () {
    expect(libraryPageConstants()['unicode']->value)->toBe("caf\u{e9}")
        ->and(libraryPageConstants()['dollar']->value)->toBe('a$b');
});

it('reads null as a value that is known, alone and in a list', function () {
    expect(libraryPageConstants()['nothing']->valueIsKnown)->toBeTrue()
        ->and(libraryPageConstants()['nothing']->value)->toBeNull()
        ->and(libraryPageConstants()['nulls']->value)->toBe([null, 'x']);
});

it('reads a keyed array as a value that is not known', function () {
    expect(libraryPageConstants()['keyed']->valueIsKnown)->toBeFalse();
});

it('reads a list spreading a keyed array, or holding a value it cannot read, as not known, and spreads a list', function () {
    expect(libraryPageConstants()['spread_keyed']->valueIsKnown)->toBeFalse()
        ->and(libraryPageConstants()['holds_computed']->valueIsKnown)->toBeFalse()
        ->and(libraryPageConstants()['spread_list']->value)->toBe(['view', 'edit', 'archive']);
});

it('keeps the source of a value it cannot read', function () {
    $constants = fixtureVocabulary('library')->schema('pages')->constants;

    expect($constants['computed']->written)->toBe("'com'.'puted'")
        ->and($constants['holds_computed']->written)->toBe("[self::COMPUTED, 'x']");
});

it('reads constants from a parent, a grandparent, a trait, an interface and the interface it extends', function () {
    expect(libraryPageConstants())->toHaveKeys(['from_parent', 'parent_protected', 'from_root', 'from_trait', 'from_interface', 'from_inner_interface'])
        ->and(libraryPageConstants()['from_inner_interface']->value)->toBe('inner-interface');
});

it('reads a schema\'s own private constants, and none a parent or grandparent declares private or gets from its trait', function () {
    expect(libraryPageConstants())->toHaveKeys(['own_private', 'own_trait_private'])
        ->not->toHaveKeys(['parent_private', 'root_private', 'base_trait_private']);
});

it('names a #[Constant] whose explicit name is another constant by that constant\'s value', function () {
    expect(libraryPageConstants())->toHaveKeys(['renamed', 'from_shelf'])
        ->not->toHaveKeys(['from_expression', 'named_from_shelf']);
});

it('leaves out a #[Constant] whose explicit name is an expression it cannot work out, rather than guess its name', function () {
    expect(libraryPageConstants())->not->toHaveKeys(['named_by_expression', 'named_by_expression']);
});

it('reads the library fixture\'s abilities, conditions, templates and relations as the engine reads them, but for those keyed by an expression', function () {
    $engine = Warrant\Schema\Vocabulary::of(libraryPagesByReflection());
    $scanned = fixtureVocabulary('library')->schema('pages')->vocabulary;

    expect($scanned->abilityNames())->toEqualCanonicalizing($engine->abilityNames())
        ->and($scanned->conditionKeys())->toEqualCanonicalizing(array_values(array_diff($engine->conditionKeys(), ['keyed_by_expression'])))
        ->and($scanned->ruleTemplateKeys())->toEqualCanonicalizing(array_values(array_diff($engine->ruleTemplateKeys(), ['tpl_by_expression'])))
        ->and($scanned->rowRelationKeys())->toEqualCanonicalizing(array_values(array_diff($engine->rowRelationKeys(), ['rel_by_expression'])));

    foreach ($engine->abilityNames() as $name) {
        expect($scanned->ability($name)?->requiredContext)->toBe($engine->ability($name)->requiredContext, "ability [{$name}]");
    }

    foreach ($scanned->ruleTemplateKeys() as $key) {
        expect($scanned->ruleTemplate($key)?->callOncePerAbility)->toBe($engine->ruleTemplate($key)->callOncePerAbility, "template [{$key}]");
    }

    foreach ($scanned->rowRelationKeys() as $key) {
        expect($scanned->rowRelation($key)?->targetSchemaClass)->toBe($engine->rowRelation($key)->targetSchemaClass, "relation [{$key}]");
    }
});

it('takes a condition\'s, template\'s or relation\'s key from the constant its attribute names', function () {
    $pages = fixtureVocabulary('library')->schema('pages')->vocabulary;

    expect($pages->condition('on_page')?->methodName)->toBe('keyedByConstant')
        ->and($pages->condition('keyed_by_constant'))->toBeNull()
        ->and($pages->ruleTemplate('page_template')?->methodName)->toBe('templateKeyedByConstant')
        ->and($pages->ruleTemplate('template_keyed_by_constant'))->toBeNull()
        ->and($pages->rowRelation('home_shelf')?->targetSchemaClass)->toBe('LibraryApp\Schemas\ShelfSchema')
        ->and($pages->rowRelation('relation_keyed_by_constant'))->toBeNull();
});

it('takes callOncePerAbility and required context from the constants an attribute names', function () {
    $pages = fixtureVocabulary('library')->schema('pages')->vocabulary;

    expect($pages->ruleTemplate('page_template')?->callOncePerAbility)->toBeTrue()
        ->and($pages->ability('publish')?->requiredContext)->toBe(['tenant']);
});

it('leaves out a condition whose key is an expression it cannot work out, rather than key it by its method', function () {
    expect(fixtureVocabulary('library')->schema('pages')->vocabulary->conditionKeys())
        ->not->toContain('keyed_by_expression');
});

it('leaves out a template or relation whose key is an expression it cannot work out, rather than key it by its method', function () {
    $pages = fixtureVocabulary('library')->schema('pages')->vocabulary;

    expect($pages->ruleTemplateKeys())->not->toContain('tpl_by_expression')
        ->and($pages->ruleTemplateKeys())->not->toContain('template_keyed_by_expression')
        ->and($pages->rowRelationKeys())->not->toContain('rel_by_expression')
        ->and($pages->rowRelationKeys())->not->toContain('relation_keyed_by_expression')
        ->and($pages->conditionKeys())->not->toContain('relation_keyed_by_expression');
});

it('takes a key from a constant of another class, an interface the schema implements or its parent', function () {
    $pages = fixtureVocabulary('library')->schema('pages')->vocabulary;

    expect($pages->condition('shelved')?->methodName)->toBe('keyedFromAnotherClass')
        ->and($pages->condition('interface_condition')?->methodName)->toBe('keyedFromInterface')
        ->and($pages->ruleTemplate('parent_template')?->methodName)->toBe('templateKeyedFromParent');
});

it('takes keys, a schema, callOncePerAbility and required context from constants passed by name or by position', function () {
    $pages = fixtureVocabulary('library')->schema('pages')->vocabulary;

    expect($pages->condition('named_condition')?->methodName)->toBe('keyedByNamedArgument')
        ->and($pages->rowRelation('named_relation')?->targetSchemaClass)->toBe('LibraryApp\Schemas\ShelfSchema')
        ->and($pages->ruleTemplate('positional_template')?->callOncePerAbility)->toBeTrue()
        ->and($pages->ability('archive')?->requiredContext)->toBe(['tenant', 'region'])
        ->and($pages->ability('move')?->requiredContext)->toBe(['region']);
});

it('leaves out a condition whose key is empty, or a constant it cannot find', function () {
    expect(fixtureVocabulary('library')->schema('unreadable')->vocabulary->conditionKeys())->toBe(['readable']);
});

it('leaves out a #[Constant] whose explicit name is a constant it cannot find', function () {
    expect(fixtureVocabulary('library')->schema('unreadable')->constants)
        ->not->toHaveKeys(['named_by_missing', 'missing-named']);
});

it('reads constants that refer to each other in a cycle as not known', function () {
    $constants = fixtureVocabulary('library')->schema('unreadable')->constants;

    expect($constants['loop_a']->definition->valueIsKnown)->toBeFalse()
        ->and($constants['loop_b']->definition->valueIsKnown)->toBeFalse();
});
