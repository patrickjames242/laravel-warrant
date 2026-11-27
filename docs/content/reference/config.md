---
banner:
  content: 'Laravel Warrant is in <strong>beta</strong> and still being tested — expect API changes between releases. <a href="https://github.com/patrickjames242/laravel-warrant/issues">Report an issue</a>.'
title: Configuration
description: Every key in config/warrant.php.
sidebar:
  order: 10
---

```bash
php artisan vendor:publish --tag=warrant-config
```

```php
// config/warrant.php

return [
    // The class that hands Warrant the rules for the current request.
    // Warrant ships NO default; you must set this.
    'rule_provider' => App\Warrant\DatabaseRuleProvider::class,

    // Every schema Warrant should know about, keyed by its schema key.
    'schemas' => [
        'documents' => App\Warrant\DocumentSchema::class,
        'folders'   => App\Warrant\FolderSchema::class,
        'settings'  => App\Warrant\SettingsSchema::class,
    ],

    // Global schemas, whose conditions and templates any rule may use by name.
    // Searched in this order. A global schema has no key.
    'global' => [
        App\Warrant\TenancySchema::class,
    ],

    // Resolve Warrant abilities through Laravel's Gate: $user->can(), @can,
    // can: middleware. Set false to opt out. Defaults to true.
    'register_gate' => true,

    // The model whose table holds your users, for userColumn(). Only read
    // when the user is not an Eloquent model.
    'user_model' => App\Models\User::class,

    // How an @import finds the rule files it names.
    'imports' => [
        'base_path' => base_path(),
        'aliases' => [
            '@shared' => base_path('resources/rules/shared'),
        ],
        'directory_importer' => Warrant\DSL\Imports\IndexFileImporter::class,
        'middleware' => [],
    ],
];
```

## `rule_provider`

A class-string implementing `Warrant\Rules\IRuleProvider`. Built through the
container, so constructor dependencies are injected.

Optional, and `null` by default. Left unset, each schema's own `rules()` governs
access to that schema alone; with neither, every check denies.

See [the provider contract](/supplying-rules/provider/).

## `schemas`

A map of schema key to schema class. The array key **is** the schema key: what rule
strings write, and what your provider is handed.

Listing a schema does not load it. The index is a plain string-to-string map, so
registering hundreds costs one array, and a schema class and its model are loaded
the first time that schema is used.

Registering the same schema under two keys throws when the index is built, since a
schema needs one key to write back into rule syntax.

Treat a key like a database identifier. Renaming one changes the meaning of every
stored rule that references it.

See [registering schemas](/schemas/registering/).

## `global`

A list of global schema classes: each extends `GlobalSchema`, and its global
conditions, derived conditions and rule templates may be used by name in any
schema's rules. It is empty by default.

The order is the order a name is looked up in: a schema's own constructs first,
then each global in turn. No two globals may declare the same condition or
template; one that does is refused the first time a lookup reaches the globals.
A global schema has no key, because no rule names it.

A class may be listed once across `schemas` and `global`. Listing a global does
not build it; every global is built the first time a lookup reaches them.

See [global schemas](/schemas/global-schemas/).

## `register_gate`

When true, the default, Warrant registers a `Gate::before` hook so its abilities
resolve through `$user->can()`, `@can`, `Gate::authorize()`, and `can:` route
middleware.

The hook returns `null` for abilities no registered schema declares, so Laravel
falls through to your own policies. Guests always fall through.

Set it false to reach Warrant only through the facade, the guards, the query
scopes, and the `warrant` middleware. See
[the Gate bridge](/checking/gate/).

## `user_model`

A class-string of the Eloquent model whose table holds your users. Optional, and
`null` by default.

A condition's `userColumn()` reads a column of the user's row from the database.
When the user is an Eloquent model, Warrant reads it from that model's own table and
never looks at this key. Set it when your auth provider returns users that are not
models, such as Laravel's `database` provider, which returns `GenericUser`.

Each such user must have a row in this model's table, found by its auth identifier.
A user with no row there, such as one from an external identity service, gets a
`userColumn()` that matches nothing.

See [conditions](/schemas/conditions/#the-users-row).

## `imports`

How an [`@import`](/supplying-rules/imports/) finds the rule files it names.

- `base_path`: what a path starting with `/` is read from. The application's root
  by default, so `@import /resources/rules/roles` reads
  `resources/rules/roles.warrant`.
- `aliases`: each alias, and the file or directory it stands for. A path that is
  neither relative nor from the base path is read through an alias. An alias
  starts with none of `.`, `/` and `:`. A package adds its own with
  `Warrant::importAlias()`.
- `directory_importer`: a class implementing `Warrant\DSL\Imports\IDirectoryImporter`,
  which says what an import of a directory brings in. The default reads the
  directory's `index.warrant`.
- `middleware`: classes implementing `Warrant\DSL\Imports\IImportMiddleware`,
  which every imported file passes through, in order.

The [language server](/editors/language-server/) reads `base_path` and `aliases`
from this file when they are strings or `base_path()` / `resource_path()` calls,
and from the running application otherwise.

## Requirements

| | |
|---|---|
| PHP | 8.2 or newer |
| Laravel | 11, 12, or 13 |
| Database | PostgreSQL, MySQL or MariaDB, or SQLite |

Laravel 13 requires PHP 8.3 or newer, so on PHP 8.2 Composer resolves Warrant
against Laravel 11 or 12.

The database list is about the [per-row ability column](/checking/abilities/),
which needs a native JSON aggregate. Everything else is ordinary SQL.

## Registered middleware aliases

Registered by the service provider, with nothing to add:

```text
warrant
warrant.could-ever      warrant.could-ever.any
warrant.always          warrant.always.any
warrant.never           warrant.never.any
```

## Event listeners

Also registered by the service provider. They drop the per-request memo wherever a
process moves on to unrelated work:

| Runtime | Events |
| --- | --- |
| Octane | `RequestTerminated`, `TaskTerminated` |
| Queue workers | `JobProcessed`, `JobFailed` |

See [Octane and long-lived processes](/production/octane/).
