<?php

return [
    /*
     * The global rule provider: a class implementing Warrant\Rules\IRuleProvider.
     *
     * Optional. It maps the current user to the rule set that governs their
     * access to an entity, built from wherever your access rules live:
     * role/permission tables, JWT claims, a remote service, config, etc. Its
     * rules are merged with each schema's own rules(); left null, a schema's
     * rules() alone govern access to it.
     */
    'rule_provider' => null,

    /*
     * The Warrant schemas registered with the application, keyed by schema key.
     *
     * The array key *is* the schema key: the short, stable identifier that
     * appears in rule strings (`for posts { ... }`, `can(view for posts)`,
     * `@column posts.author_id`) and in the RuleProviderContext handed to your
     * rule provider. It is the only place a schema key is declared, so treat it
     * like a database identifier — renaming one changes the meaning of every
     * rule string that already references it.
     *
     * Registration is explicit: a schema that is not listed here is unknown to
     * access checks and lookups. Nothing in this array is loaded until a schema
     * is actually used, so listing hundreds of schemas costs one array of
     * strings, not hundreds of class loads.
     */
    'schemas' => [
        // 'posts' => App\Schemas\PostSchema::class,
    ],

    /*
     * The global schemas: classes extending Warrant\Schema\Types\Classes\GlobalSchema,
     * whose global conditions, derived conditions and rule templates any rule may
     * use without naming them.
     *
     * The order is the order they are searched in, top down: where two declare
     * the same name, the one listed first is used. A schema's own constructs come
     * before all of these. A global schema's own constructs do not: the names in
     * its templates and derived conditions are looked up in this list alone.
     *
     * A global schema has no key, because no rule names it.
     */
    'global' => [
        // App\Schemas\TenancySchema::class,
    ],

    /*
     * When true, Warrant registers a Gate::before hook so its abilities resolve
     * through Laravel's Gate — $user->can(), @can, Gate::authorize, and the
     * `can:` route middleware. Abilities that no registered schema declares fall
     * through untouched to your own policies. Set false to opt out entirely.
     */
    'register_gate' => true,

    /*
     * The model whose table holds your users, for userColumn() in a condition.
     *
     * Optional. A user that is an Eloquent model is read from its own table, and
     * this is never consulted. Name one when your auth provider returns users
     * that are not models, such as Laravel's `database` provider. Each such user
     * must have a row in this model's table.
     */
    'user_model' => null,

    /*
     * How an `@import` in rule text finds the files it names. A path's first
     * character says how it resolves:
     *
     *   @import ./roles/editor              beside the file the import is written in
     *   @import /resources/rules/documents  from base_path below
     *   @import @shared/tenancy             through an alias below
     *
     * The `.warrant` extension may be left off. A path naming a directory
     * imports the files the directory importer gives for it: by default, the
     * directory's index.warrant.
     */
    'imports' => [
        // What a path starting with / is relative to: the application's root,
        // so a path from it reads as where the file is in the project.
        'base_path' => base_path(),

        // Alias => the file or directory it stands for. An alias starts with
        // none of . / and :. A package can add its own with Warrant::importAlias().
        'aliases' => [
            // '@shared' => base_path('resources/rules/shared'),
        ],

        // A class implementing Warrant\DSL\Imports\IDirectoryImporter.
        'directory_importer' => Warrant\DSL\Imports\IndexFileImporter::class,

        // Classes implementing Warrant\DSL\Imports\IImportMiddleware, which
        // every imported file passes through, in this order: to guard the
        // rules of some files with a condition, say.
        'middleware' => [
            // App\Warrant\GuardAdminRuleFiles::class,
        ],
    ],
];
