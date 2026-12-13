<?php

use Warrant\LanguageServer\Declarations\PhpDeclarationSites;
use Warrant\LanguageServer\Declarations\PhpSite;
use Warrant\LanguageServer\Declarations\PhpSiteKind;

const SCHEMA_SOURCE = <<<'PHP'
<?php

namespace App\Schemas;

class DocumentSchema extends BaseSchema
{
    #[Ability]
    public const EDIT = 'edit';

    #[Ability]
    public const string ARCHIVE = "archive";

    public const PLAIN = 'plain';

    #[RowCondition]
    public function isOwner(RowConditionContext $c): mixed
    {
        return null;
    }

    #[RowCondition(key: 'in_folder')]
    public function insideFolder(RowConditionContext $c, int $folder): mixed
    {
        return null;
    }

    #[RuleTemplate('owner_edits')]
    public function ownerEdits(): string
    {
        return '';
    }

    #[RowRelationToOne(FolderSchema::class, 'parent_folder')]
    public function folder(): mixed
    {
        return FolderSchema::class;
    }

    #[UserRelationToMany(FolderSchema::class, 'own_folders')]
    public function createdFolders(): mixed
    {
        return FolderSchema::class;
    }

    public function helper(): string
    {
        return 'is_owner';
    }
}
PHP;

/**
 * The site at the `|` in $text, with the `|` taken out.
 */
function siteAtBar(string $text): ?PhpSite
{
    $offset = (int) strpos($text, '|');

    return PhpDeclarationSites::at(str_replace('|', '', $text), $offset);
}

/**
 * $site as `<kind> <member> <text>`, with what it spans in $text checked to be
 * its text.
 */
function describeSite(?PhpSite $site, string $text): ?string
{
    if ($site === null) {
        return null;
    }

    expect(substr(str_replace('|', '', $text), $site->start, $site->end - $site->start))->toBe($site->text);

    return "{$site->kind->name} {$site->member} {$site->text}";
}

/** SCHEMA_SOURCE with a `|` put just after the first $after. */
function barAfter(string $after, int $past = 0): string
{
    $offset = strpos(SCHEMA_SOURCE, $after) + $past;

    return substr(SCHEMA_SOURCE, 0, $offset).'|'.substr(SCHEMA_SOURCE, $offset);
}

it('reads a method, a constant and a class by the name each is declared with', function () {
    foreach ([
        ['function isO', 'Method isOwner isOwner'],
        ['const EDI', 'Constant EDIT EDIT'],
        ['const string ARC', 'Constant ARCHIVE ARCHIVE'],
        ['class Doc', 'ClassName App\Schemas\DocumentSchema DocumentSchema'],
    ] as [$before, $expected]) {
        $text = barAfter($before, strlen($before));

        expect(describeSite(siteAtBar($text), $text))->toBe($expected);
    }
});

it('reads a name with the cursor at either end of it', function () {
    $start = barAfter('isOwner(');
    $end = barAfter('isOwner(', strlen('isOwner'));

    expect(describeSite(siteAtBar($start), $start))->toBe('Method isOwner isOwner')
        ->and(describeSite(siteAtBar($end), $end))->toBe('Method isOwner isOwner');
});

it('reads a key given to an attribute by name, by position, and second to a row or user relation', function () {
    foreach ([
        ["key: 'in_f", 'Key insideFolder in_folder'],
        ["RuleTemplate('owner", 'Key ownerEdits owner_edits'],
        ["::class, 'parent", 'Key folder parent_folder'],
        ["::class, 'own_", 'Key createdFolders own_folders'],
    ] as [$before, $expected]) {
        $text = barAfter($before, strlen($before));

        expect(describeSite(siteAtBar($text), $text))->toBe($expected);
    }
});

it('reads the value of a constant, quoted either way', function () {
    $single = barAfter("'edit", 2);
    $double = barAfter('"archive', 2);

    expect(describeSite(siteAtBar($single), $single))->toBe('Value EDIT edit')
        ->and(describeSite(siteAtBar($double), $double))->toBe('Value ARCHIVE archive');
});

it('reads nothing on a name that is not declared there, or a string that is no key or value', function () {
    foreach (['extends Base', 'RowConditionContext $c): mixed', "return 'is_own", 'FolderSchema::cla', 'return nu'] as $before) {
        expect(siteAtBar(barAfter($before, strlen($before))))->toBeNull();
    }
});

it('reads neither an anonymous class nor Foo::class as a class declared', function () {
    expect(PhpDeclarationSites::at('<?php $x = new class Foo {};', 22))->toBeNull()
        ->and(PhpDeclarationSites::at('<?php $x = Foo::class;', 17))->toBeNull()
        ->and(PhpDeclarationSites::at('<?php enum Status {}', 12)?->kind)->toBe(PhpSiteKind::ClassName);
});

it('lists every attributed method and constant, and every class, in the order they are written', function () {
    expect(array_map(
        static fn (PhpSite $site): string => "{$site->kind->name} {$site->member}",
        PhpDeclarationSites::in(SCHEMA_SOURCE),
    ))->toBe([
        'ClassName App\Schemas\DocumentSchema',
        'Constant EDIT',
        'Constant ARCHIVE',
        'Method isOwner',
        'Method insideFolder',
        'Method ownerEdits',
        'Method folder',
        'Method createdFolders',
    ]);
});

it('finds where a declaration\'s name is written: its key when an attribute gives one, and else its method', function () {
    $describe = static fn (string $kind, string $member, string $name): ?string => describeSite(PhpDeclarationSites::of(SCHEMA_SOURCE, $kind, $member, $name), SCHEMA_SOURCE);

    expect($describe('condition', 'isOwner', 'is_owner'))->toBe('Method isOwner isOwner')
        ->and($describe('condition', 'ISOWNER', 'is_owner'))->toBe('Method isOwner isOwner')
        ->and($describe('condition', 'insideFolder', 'in_folder'))->toBe('Key insideFolder in_folder')
        ->and($describe('template', 'ownerEdits', 'owner_edits'))->toBe('Key ownerEdits owner_edits')
        ->and($describe('row relation', 'folder', 'parent_folder'))->toBe('Key folder parent_folder')
        ->and($describe('user relation', 'createdFolders', 'own_folders'))->toBe('Key createdFolders own_folders')
        ->and($describe('ability', 'EDIT', 'edit'))->toBe('Value EDIT edit')
        ->and($describe('ability', 'EDIT', 'modify'))->toBe('Constant EDIT EDIT')
        ->and($describe('constant', 'PLAIN', 'PLAIN'))->toBe('Constant PLAIN PLAIN')
        ->and($describe('schema', 'App\Schemas\DocumentSchema', 'documents'))->toBe('ClassName App\Schemas\DocumentSchema DocumentSchema')
        ->and($describe('condition', 'missing', 'missing'))->toBeNull();
});

it('reads a relation\'s key given second to its attribute imported under another name, or written across lines', function () {
    $aliased = "<?php\nuse Warrant\\Schema\\Relations\\UserRelationToMany as UR;\nuse Warrant\\Schema\\Relations\\RowRelationToOne as RR;\n\nclass S {\n    #[UR(T::class, 'my_tags')]\n    public function tags() {}\n\n    #[RR(T::class, 'parent_tag')]\n    public function parent() {}\n\n    #[UserRelationToOne(\n        T::class,\n        'other_tags'\n    )]\n    public function others() {}\n}";

    expect(describeSite(PhpDeclarationSites::of($aliased, 'user relation', 'tags', 'my_tags'), $aliased))->toBe('Key tags my_tags')
        ->and(describeSite(PhpDeclarationSites::of($aliased, 'row relation', 'parent', 'parent_tag'), $aliased))->toBe('Key parent parent_tag')
        ->and(describeSite(PhpDeclarationSites::of($aliased, 'user relation', 'others', 'other_tags'), $aliased))->toBe('Key others other_tags');
});

it('reads a relation\'s key given second to its attribute under an alias any kind of use gives it', function (string $uses) {
    $text = "<?php\nnamespace App\\Schemas;\n\n{$uses}\n\nclass S {\n    #[UR(T::class, 'my_tags')]\n    public function tags() {}\n\n    #[RR(T::class, 'parent_tag')]\n    public function parent() {}\n}";

    expect(describeSite(PhpDeclarationSites::of($text, 'user relation', 'tags', 'my_tags'), $text))->toBe('Key tags my_tags')
        ->and(describeSite(PhpDeclarationSites::of($text, 'row relation', 'parent', 'parent_tag'), $text))->toBe('Key parent parent_tag');
})->with([
    'several classes in one use' => ['use Warrant\\Schema\\Relations\\UserRelationToMany as UR, Warrant\\Schema\\Relations\\RowRelationToOne as RR;'],
    'a group in braces' => ['use Warrant\\Schema\\Relations\\{UserRelationToMany as UR, UserRelationContext, RowRelationToOne as RR};'],
    'a group from further up' => ['use Warrant\\Schema\\{Relations\\UserRelationToMany as UR, Relations\\RowRelationToOne as RR};'],
    'other letter case' => ["use warrant\\schema\\relations\\userrelationtomany as UR;\nuse WARRANT\\SCHEMA\\RELATIONS\\ROWRELATIONTOONE as RR;"],
]);

it('reads no key given second to an attribute that is not a relation, under an alias of another class', function () {
    $text = "<?php\nuse App\\Attributes\\Tagged as UR;\nuse Warrant\\Schema\\Relations\\UserRelationContext as RR;\n\nclass S {\n    #[UR(T::class, 'my_tags')]\n    public function tags() {}\n\n    #[RR(T::class, 'parent_tag')]\n    public function parent() {}\n}";

    expect(describeSite(PhpDeclarationSites::of($text, 'user relation', 'tags', 'my_tags'), $text))->not->toStartWith('Key')
        ->and(describeSite(PhpDeclarationSites::of($text, 'row relation', 'parent', 'parent_tag'), $text))->not->toStartWith('Key');
});

it('counts offsets in bytes, past text that is not ASCII', function () {
    $text = "<?php\n// café ☕\nclass Résumé {}";
    $site = PhpDeclarationSites::at($text, strpos($text, 'Résumé') + 1);

    expect($site?->text)->toBe('Résumé')
        ->and(substr($text, (int) $site?->start, (int) $site?->end - (int) $site?->start))->toBe('Résumé');
});
