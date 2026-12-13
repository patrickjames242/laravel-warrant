<?php

use Warrant\LanguageServer\Vocabulary\ApplicationSchemaReader;
use Warrant\Tests\Fixtures\TraitAbilities\TraitAbilitiesSchema;

/**
 * Where {@see ApplicationSchemaReader} says the ability $name of
 * {@see TraitAbilitiesSchema} is declared, as `file:line` relative to the fixtures.
 */
function abilityLocation(string $name): string
{
    $location = (new ReflectionMethod(ApplicationSchemaReader::class, 'abilityLocation'))
        ->invoke(null, new ReflectionClass(TraitAbilitiesSchema::class), $name);

    return basename((string) $location['file']).':'.$location['line'];
}

it('locates an ability declared on the schema itself', function () {
    expect(abilityLocation('view'))->toBe('TraitAbilitiesSchema.php:19');
});

it('locates an ability declared in a trait the schema uses, in the trait\'s file', function () {
    expect(abilityLocation('publish'))->toBe('DeclaresPublishing.php:17');
});

it('locates an ability declared in a trait used by one of the schema\'s traits', function () {
    expect(abilityLocation('archive'))->toBe('DeclaresArchiving.php:16');
});

it('names the constant that declares an ability', function () {
    $location = (new ReflectionMethod(ApplicationSchemaReader::class, 'abilityLocation'))
        ->invoke(null, new ReflectionClass(TraitAbilitiesSchema::class), 'publish');

    expect($location['member'])->toBe('PUBLISH');
});

it('names the method that declares a condition or template, as it does the constant of an ability', function () {
    $index = ApplicationSchemaReader::indexFrom(['things' => [
        'class' => 'App\\ThingSchema',
        'hasRows' => false,
        'keyArgumentCount' => 0,
        'abilities' => [['name' => 'view', 'requiredContext' => [], 'member' => 'VIEW']],
        'conditions' => [['name' => 'is_owner', 'method' => 'isOwner', 'member' => 'isOwner', 'kind' => 'Derived', 'requiredArgumentCount' => 0]],
        'templates' => [['name' => 'owner_edits', 'method' => 'ownerEdits', 'member' => 'ownerEdits', 'requiredArgumentCount' => 0]],
    ]]);
    $schema = $index->schema('things');

    expect($schema->abilities['view']->member)->toBe('VIEW')
        ->and($schema->conditions['is_owner']->member)->toBe('isOwner')
        ->and($schema->templates['owner_edits']->member)->toBe('ownerEdits');
});

it('describes the row relations of a running schema, and reads them back', function () {
    $describe = new ReflectionMethod(ApplicationSchemaReader::class, 'describe');
    $documents = $describe->invoke(null, ArsDocSchema::class);

    expect($documents['rowRelations'])->toHaveCount(1)
        ->and($documents['rowRelations'][0])->toMatchArray([
            'name' => 'container',
            'method' => 'folder',
            'member' => 'folder',
            'schema' => ArsFolderSchema::class,
            'toMany' => false,
            'description' => 'The folder the document is in.',
        ]);

    $index = ApplicationSchemaReader::indexFrom([
        'ars_docs' => $documents,
        'ars_folders' => $describe->invoke(null, ArsFolderSchema::class),
    ]);

    expect($index->constructs()->rowRelation('container', 'ars_docs')?->targetKey)->toBe('ars_folders')
        ->and($index->schema('ars_docs')->rowRelations['container']->member)->toBe('folder')
        ->and($index->schema('ars_docs')->rowRelations['container']->definition->isToMany)->toBeFalse()
        ->and($index->schema('ars_folders')->rowRelations)->toBe([]);
});

it('describes the user relations of a running schema without rows, and reads them back', function () {
    $describe = new ReflectionMethod(ApplicationSchemaReader::class, 'describe');
    $settings = $describe->invoke(null, ArsSettingsSchema::class);

    expect($settings['userRelations'])->toHaveCount(1)
        ->and($settings['userRelations'][0])->toMatchArray([
            'name' => 'own_folders',
            'method' => 'ownedFolders',
            'member' => 'ownedFolders',
            'schema' => ArsFolderSchema::class,
            'toMany' => true,
            'description' => 'The folders the user owns.',
        ]);

    $index = ApplicationSchemaReader::indexFrom([
        'ars_settings' => $settings,
        'ars_folders' => $describe->invoke(null, ArsFolderSchema::class),
    ]);

    expect($index->constructs()->userRelation('own_folders', new Warrant\DSL\Resolution\KeyedSchemaId('ars_settings'))?->targetKey)->toBe('ars_folders')
        ->and($index->schema('ars_settings')->userRelations['own_folders']->member)->toBe('ownedFolders')
        ->and($index->schema('ars_settings')->userRelations['own_folders']->definition->isToMany)->toBeTrue()
        ->and($index->schema('ars_folders')->userRelations)->toBe([]);
});

it('describes the constants of a running schema, and reads them back', function () {
    $describe = new ReflectionMethod(ApplicationSchemaReader::class, 'describe');
    $described = $describe->invoke(null, ArsConstantsSchema::class);

    expect(array_column($described['constants'], 'name'))->toBe(['region', 'reviewers', 'status'])
        ->and($described['constants'][0])->toMatchArray([
            'value' => 'emea',
            'valueIsKnown' => true,
            'member' => 'DEFAULT_REGION',
            'description' => 'The region every invoice is filed under.',
        ])
        ->and($described['constants'][2])->toMatchArray(['value' => null, 'valueIsKnown' => false]);

    $schema = ApplicationSchemaReader::indexFrom(['ars_constants' => json_decode(json_encode($described), true)])->schema('ars_constants');

    expect($schema->vocabulary->constant('region')?->value)->toBe('emea')
        ->and($schema->vocabulary->constant('reviewers')?->value)->toBe(['view', 'audit'])
        ->and($schema->vocabulary->constant('status')?->valueIsKnown)->toBeFalse()
        ->and($schema->vocabulary->constant('view')?->value)->toBe('view')
        ->and($schema->constants['reviewers']->member)->toBe('REVIEWERS');
});

enum ArsStatus: string
{
    case Open = 'open';
}

class ArsConstantsSchema extends Warrant\Schema\Types\Classes\RowlessSchema
{
    #[Warrant\Schema\Abilities\Ability]
    public const VIEW = 'view';

    /**
     * The region every invoice is filed under.
     */
    #[Warrant\Schema\Constants\Constant('region')]
    public const DEFAULT_REGION = 'emea';

    #[Warrant\Schema\Constants\Constant]
    public const REVIEWERS = [self::VIEW, 'audit'];

    #[Warrant\Schema\Constants\Constant]
    public const STATUS = ArsStatus::Open;
}

class ArsDoc extends Illuminate\Database\Eloquent\Model
{
    protected $table = 'ars_docs';
}

class ArsFolder extends Illuminate\Database\Eloquent\Model
{
    protected $table = 'ars_folders';
}

class ArsFolderSchema extends Warrant\Schema\Types\Classes\ModelSchema
{
    public const model = ArsFolder::class;
}

class ArsDocSchema extends Warrant\Schema\Types\Classes\ModelSchema
{
    public const model = ArsDoc::class;

    /**
     * The folder the document is in.
     */
    #[Warrant\Schema\Relations\RowRelationToOne(ArsFolderSchema::class, key: 'container')]
    public function folder(Warrant\Schema\Relations\RowRelationContext $c): Illuminate\Contracts\Database\Query\Builder
    {
        return $c->relatedQuery->where($c->relatedColumn('id'), $c->ownColumn('folder_id'));
    }
}

class ArsSettingsSchema extends Warrant\Schema\Types\Classes\RowlessSchema
{
    /**
     * The folders the user owns.
     */
    #[Warrant\Schema\Relations\UserRelationToMany(ArsFolderSchema::class, key: 'own_folders')]
    public function ownedFolders(Warrant\Schema\Relations\UserRelationContext $c): Illuminate\Contracts\Database\Query\Builder
    {
        return $c->relatedQuery->where($c->relatedColumn('owner_id'), $c->userColumn('id'));
    }
}

class ReaderUnwritableValuesSchema extends Warrant\Schema\Types\Classes\RowlessSchema
{
    #[Warrant\Schema\Constants\Constant]
    public const CEILING = INF;

    #[Warrant\Schema\Constants\Constant]
    public const NOTHING = NAN;

    #[Warrant\Schema\Constants\Constant]
    public const FLOOR = [-INF, 1];

    #[Warrant\Schema\Constants\Constant]
    public const KEYED = ['a' => 'view', 2 => 'edit'];

    #[Warrant\Schema\Constants\Constant]
    public const WHOLE_FLOAT = 2.0;

    #[Warrant\Schema\Constants\Constant]
    public const WHOLE_FLOATS = [1.0, 2.5];

    #[Warrant\Schema\Constants\Constant]
    public const COUNT = 2;
}

/**
 * The JSON the application reader writes for a dump holding $classes' schemas,
 * keyed by their keys.
 *
 * @param array<string, class-string> $classes
 */
function readerJson(array $classes): string
{
    $describe = new ReflectionMethod(ApplicationSchemaReader::class, 'describe');

    return (new ReflectionMethod(ApplicationSchemaReader::class, 'json'))
        ->invoke(null, ['schemas' => array_map(static fn (string $class): array => $describe->invoke(null, $class), $classes)]);
}

/**
 * $classes' schemas as the language server reads them back from the JSON.
 *
 * @param array<string, class-string> $classes
 */
function readerReadBack(array $classes): \Warrant\LanguageServer\Vocabulary\VocabularyIndex
{
    return ApplicationSchemaReader::indexFrom(json_decode(readerJson($classes), true)['schemas']);
}

it('writes a constant whose value JSON cannot hold, such as INF or NAN, as not known', function () {
    $schema = readerReadBack(['unwritable' => ReaderUnwritableValuesSchema::class])->schema('unwritable');

    expect($schema->vocabulary->constant('ceiling')?->valueIsKnown)->toBeFalse()
        ->and($schema->vocabulary->constant('nothing')?->valueIsKnown)->toBeFalse()
        ->and($schema->vocabulary->constant('floor')?->valueIsKnown)->toBeFalse();
});

it('keeps the dump readable, every other schema with it, when one schema holds INF or NAN', function () {
    $json = readerJson(['unwritable' => ReaderUnwritableValuesSchema::class, 'traits' => TraitAbilitiesSchema::class]);

    expect(json_decode($json, true))->toBeArray()
        ->and(readerReadBack(['unwritable' => ReaderUnwritableValuesSchema::class, 'traits' => TraitAbilitiesSchema::class])->schema('traits'))->not->toBeNull();
});

it('reads a keyed array, whole floats and an integer back from the JSON as they were', function () {
    $schema = readerReadBack(['unwritable' => ReaderUnwritableValuesSchema::class])->schema('unwritable');

    expect($schema->vocabulary->constant('keyed')?->value)->toBe(['a' => 'view', 2 => 'edit'])
        ->and($schema->vocabulary->constant('whole_float')?->value)->toBe(2.0)
        ->and($schema->vocabulary->constant('whole_floats')?->value)->toBe([1.0, 2.5])
        ->and($schema->vocabulary->constant('count')?->value)->toBe(2);
});
