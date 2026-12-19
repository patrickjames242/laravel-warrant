<?php

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Warrant\Facades\Warrant;
use Warrant\Guard\WarrantGuardForSchema;
use Warrant\WarrantManager;
require_once __DIR__.'/Support/TestSupport.php';

/*
|------------------------------------------------------------------------------
| A schema builds its own guard
|------------------------------------------------------------------------------
|
| Every guard for a schema comes from its newGuard(), so a schema that returns a
| subclass of WarrantGuardForSchema gets that subclass however the guard is
| reached, with the subclass's own checks built on the guard's.
|
*/

class PublishingGuard extends WarrantGuardForSchema
{
    public function authorizePublishing(mixed $row): void
    {
        $this->authorize(WarrantTestSchema::ABILITY_PUBLISH, $row);
    }
}

class PublishingModel extends WarrantTestModel
{
    public static function warrantSchema(): string
    {
        return PublishingSchema::class;
    }
}

class PublishingSchema extends WarrantTestSchema
{
    public const model = PublishingModel::class;

    public function newGuard(string $schemaKey, Authenticatable $user, WarrantManager $manager): PublishingGuard
    {
        return new PublishingGuard($this, $schemaKey, $user, $manager);
    }

    public static function guard(?Authenticatable $user = null): PublishingGuard
    {
        return parent::guard($user);
    }
}

beforeEach(function () {
    useWarrantSchemas(['course_sections' => PublishingSchema::class]);

    Schema::create('course_sections', function ($table) {
        $table->string('id');
    });

    DB::table('course_sections')->insert([['id' => 'teacher:teacher-role'], ['id' => 'other-section']]);

    bindWarrantRules('if is_teacher they can publish');
});

it('gives the guard the schema builds, however it is reached', function () {
    $user = makeWarrantTestUser('teacher-role');

    expect(PublishingSchema::guard($user))->toBeInstanceOf(PublishingGuard::class);
    expect(Warrant::forSchema(PublishingSchema::class, $user))->toBeInstanceOf(PublishingGuard::class);
    expect(Warrant::guard($user)->forSchema('course_sections'))->toBeInstanceOf(PublishingGuard::class);
});

it('builds the guard once per user guard', function () {
    $userGuard = Warrant::guard(makeWarrantTestUser('teacher-role'));

    expect($userGuard->forSchema(PublishingSchema::class))->toBe($userGuard->forSchema('course_sections'));
});

it('runs the subclass checks against the guard user and schema', function () {
    $guard = PublishingSchema::guard(makeWarrantTestUser('teacher-role'));

    expect($guard->schemaKey())->toBe('course_sections');
    expect($guard->schema())->toBeInstanceOf(PublishingSchema::class);

    $guard->authorizePublishing('teacher:teacher-role');
    expect(fn () => $guard->authorizePublishing('other-section'))->toThrow(Exception::class);
});

it('gives a schema that builds no guard of its own the plain guard', function () {
    useWarrantSchemas(['course_sections' => WarrantTestSchema::class]);

    $guard = Warrant::forSchema(WarrantTestSchema::class, makeWarrantTestUser('teacher-role'));

    expect($guard::class)->toBe(WarrantGuardForSchema::class);
});
