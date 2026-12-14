<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Warrant\Facades\Warrant;
require_once __DIR__.'/Support/TestSupport.php';

/*
|------------------------------------------------------------------------------
| abilities() asked about only some abilities
|------------------------------------------------------------------------------
|
| `onlyAbilities` narrows the abilities `abilities()` and `loadUserAbilities()`
| ask about, as it narrows `selectUserAbilities`: the user's held abilities among
| those named, and nothing about the rest.
|
*/

beforeEach(function () {
    useWarrantSchemas(['course_sections' => WarrantTestSchema::class]);

    Schema::create('course_sections', function ($table) {
        $table->string('id');
    });

    DB::table('course_sections')->insert([['id' => 'teacher:teacher-role'], ['id' => 'other-section']]);

    bindWarrantRules('they can publish if is_teacher they can view, update');
});

it('lists only the named abilities the user holds on a row', function () {
    $guard = Warrant::guard(makeWarrantTestUser('teacher-role'))->forSchema(WarrantTestSchema::class);

    expect($guard->abilities('teacher:teacher-role'))->toEqualCanonicalizing(['publish', 'view', 'update']);
    expect($guard->abilities('teacher:teacher-role', onlyAbilities: ['update', 'archive']))->toBe(['update']);
    expect($guard->abilities('other-section', onlyAbilities: ['update']))->toBe([]);
});

it('lists only the named abilities the user holds with no row', function () {
    $guard = Warrant::guard(makeWarrantTestUser('teacher-role'))->forSchema(WarrantTestSchema::class);

    expect($guard->abilities(null, onlyAbilities: ['publish', 'create']))->toBe(['publish']);
    expect($guard->abilities(null, onlyAbilities: ['create']))->toBe([]);
});

it('lists nothing when asked about no abilities', function () {
    $guard = Warrant::guard(makeWarrantTestUser('teacher-role'))->forSchema(WarrantTestSchema::class);

    expect($guard->abilities('teacher:teacher-role', onlyAbilities: []))->toBe([]);
    expect($guard->abilities(null, onlyAbilities: []))->toBe([]);
});

it('passes the named abilities through the facade', function () {
    $user = makeWarrantTestUser('teacher-role');

    expect(Warrant::abilities([WarrantTestModel::class, 'teacher:teacher-role'], user: $user, onlyAbilities: ['view']))->toBe(['view']);
    expect(Warrant::abilities(WarrantTestModel::class, user: $user, onlyAbilities: ['publish', 'view']))->toBe(['publish']);
});

it('loads only the named abilities onto a model', function () {
    $section = WarrantTestModel::query()->findOrFail('teacher:teacher-role');

    expect($section->loadUserAbilities(makeWarrantTestUser('teacher-role'), onlyAbilities: ['update']))->toBe(['update']);
    expect($section->getAttribute('abilities'))->toBe(['update']);
});

it('refuses an ability the schema does not declare', function () {
    $guard = Warrant::guard(makeWarrantTestUser('teacher-role'))->forSchema(WarrantTestSchema::class);

    expect(fn () => $guard->abilities('teacher:teacher-role', onlyAbilities: ['delete']))
        ->toThrow(InvalidArgumentException::class, 'Ability [delete] is not defined');
    expect(fn () => $guard->abilities(null, onlyAbilities: ['delete']))
        ->toThrow(InvalidArgumentException::class, 'Ability [delete] is not defined');
});
