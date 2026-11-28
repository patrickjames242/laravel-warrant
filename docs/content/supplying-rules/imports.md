---
banner:
  content: 'Laravel Warrant is in <strong>beta</strong> and still being tested — expect API changes between releases. <a href="https://github.com/patrickjames242/laravel-warrant/issues">Report an issue</a>.'
title: Importing rule files
description: '@import, the three kinds of path, aliases, imports under a condition, warrant_import(), and import middleware.'
sidebar:
  order: 5
---

A rule file can bring in the rules of another with `@import`. Policy split
across files, by role, by feature or by schema, is then put back together where
it is used:

```warrant
@import ./roles/editor
@import @shared/tenancy

when is_admin {
    @import ./documents.admin
}

for documents {
    if is_owner they can view, edit
}
```

The `for` blocks of each imported file are read as though they were written
where the import is, ahead of the text's own rules. An import inside a `when`
block puts the block's condition on every rule the file brings in.

## Where an import goes

Imports come first, before every rule and `for` block. Comments may sit between
them, and so may `when` blocks that hold imports and nothing else:

```warrant
# the roles every document schema shares
@import ./roles/viewer
@import ./roles/editor

when is_suspended {
    @import ./lockdown
} otherwise {
    @import ./documents.normal
}

for documents { if is_owner they can view }
```

An `@import` written anywhere else is a syntax error: `An @import comes before
every rule and \`for\` block, at the top of the text.`

Imports may be written in `.warrant` files, in the text a schema's `rules()`
returns, and in the text the [rule provider](/supplying-rules/provider/) returns.
A [rule template](/rules/templates/), a derived condition and a builder's raw
condition answer with rules or a condition for one place, so they cannot import.

## A rule file holds only imports and `for` blocks

A `.warrant` file names the schema of every rule in it: imports, then `for`
blocks. Rules with no `for` header are reported:

```text
A .warrant file holds only imports and `for` blocks, so each rule says which schema it is for.
```

Rule text in a PHP string may still leave its header off, since a schema's
`rules()` or the rule provider always hands it over for a schema.

## Writing a path

Quotes are optional. A path without them runs to the end of its line, stopping
at a `}` or a `#`, and may hold spaces:

```warrant
@import ./roles/admin rules         # admin rules.warrant
@import "./odd#name"                # quoted, since it holds a #
when is_admin { @import /admin }    # the } ends the path
```

The [formatter](/editors/formatting/) writes every path without quotes, and adds
them only to a path that needs them.

`.warrant` may be left off. A path naming a directory imports its
`index.warrant`:

```warrant
@import /resources/rules/roles      # roles.warrant, or roles/index.warrant
```

A file is found before a directory of the same name.

## Three kinds of path

The first character of a path says how it is read, and no kind is tried after
another:

| Written | Read from |
|---|---|
| `./x`, `../x` | the directory of the file the import is written in |
| `/x` | the base path, which is the application's root by default |
| anything else, such as `@shared/x` | an alias |

A path is never a filesystem path: `/resources/rules/roles` is
`base_path('resources/rules/roles.warrant')`, wherever the application is
installed. A `\` or a Windows drive is an error.

### The base path

Set it in `config/warrant.php`:

```php
'imports' => [
    'base_path' => base_path('resources/rules'),
],
```

`@import /roles` then reads `resources/rules/roles.warrant`.

### Aliases

An alias stands for a file or a directory:

```php
'imports' => [
    'aliases' => [
        '@shared' => base_path('resources/rules/shared'),   // a directory
        '@tenancy' => base_path('packages/tenancy/rules.warrant'),   // a file
    ],
],
```

`@import @shared/roles` reads `resources/rules/shared/roles.warrant`, and
`@import @tenancy` reads the tenancy package's file. A directory alias matches up
to a `/`, the longest one first; a file alias matches only as written. An alias
starts with none of `.`, `/` and `:`, and the `@` is a convention, not syntax.

A package adds its own from its service provider:

```php
public function boot(): void
{
    Warrant::importAlias('@billing', __DIR__.'/../rules');
}
```

A path that is no relative path, no path from the base path and no alias is an
error that lists the aliases there are.

## What a relative path is relative to

The file the import is written in. For a `.warrant` file that is plain. Text in
PHP belongs to a file too:

- text written with `warrant()` belongs to the file that called `warrant()`;
- a plain string a method returns belongs to the file that declares the method,
  which is the trait's file for a method a class takes from a trait.

So a string built in one class and returned from another resolves against the
class that returns it. Write it with `warrant()` there, which records where it
was written.

Text with no file at all, such as `WarrantSyntax::parse('…')` in code, cannot
use a relative path.

## A file under a condition

An import inside a `when` block puts the condition on every rule the file
brings in, the rules of the files it imports included. An `otherwise` block
takes the condition's negation:

```warrant
when is_admin {
    @import ./documents.admin
} otherwise {
    @import ./documents.member
}
```

A `when` block that holds an import holds imports only. A rule written in one is
reported: write it after the imports, in a `when` block of its own.

### Only the global schemas' conditions

What a `when` around imports guards may be for any schema, so its condition
names conditions a [global schema](/schemas/global-schemas/) declares, global or
derived, which mean the same for every schema. A condition of a keyed schema is
reported:

```text
Condition [is_owner] is declared by no global schema; a `when` around imports names the conditions of the global schemas only, since what it imports may be for any schema.
```

`can(...)` and `check(...)` name the schema they ask about, so they may stand
there too.

A schema's own condition comes before a global one of the same name when its
rules are compiled, so a schema whose rules import under such a `when` may not
declare a condition named as one the `when` uses:

```text
Schema [documents] declares condition [is_admin] too, so its own would answer for the global schema's that a `when` around imports names; rename one of them.
```

## Each file once

A file reached by two imports is brought in once, and a cycle of imports ends
with each file in it brought in once, in the text that started the walk:

```warrant
# a.warrant
@import ./b

for documents { they can create }
```

```warrant
# b.warrant
@import ./a

for documents { they can publish }
```

Importing `a` gives `they can publish`, then `they can create`.

A file imported under two different conditions is brought in twice, once under
each, since those are different rules.

## Rule sets for other schemas

An imported file may hold blocks for any schema. Each schema takes its own and
leaves the rest, so one file can serve every schema that imports it:

```warrant
# roles/editor.warrant
for documents { if is_member they can view, edit }
for folders   { if is_member they can view }
```

`DocumentSchema` and `FolderSchema` can both `@import /roles/editor`. Text a
schema's own `rules()` returns is held to more: every rule set written in it is
for that schema. The files it imports are not.

## Bindings

The path of an import may be a binding:

```php
return warrant('@import :roles', ['roles' => "/resources/rules/roles/{$role}"]);
```

The file an import brings in has no bindings of its own, since nothing passes it
values. A file that needs values is read with
[`warrant_file()`](/supplying-rules/where-rules-live/), which takes them.

## Importing from PHP

`warrant_import()` writes an import in PHP. Its path is read as `@import` reads
one, and a relative path is relative to the file `warrant_import()` is called
in:

```php
public function rules(RuleProviderContext $context): array
{
    return [
        warrant_import('./rules/documents'),
        warrant('if is_owner they can view'),
    ];
}
```

`warrant_file()` is the other way to bring in a file: it reads the file at a
filesystem path, as given, and takes values for its bindings. What it returns is
the text handed over, not an import, so import middleware does not run on it.

## Import middleware

Every file an import brings in passes through the import middleware listed in
`config/warrant.php`, in order. A middleware answers with the file's syntax as
the importer is to read it, changed or not:

```php
use Warrant\DSL\Imports\IImportMiddleware;
use Warrant\DSL\Imports\ImportedFile;
use Warrant\DSL\Parsing\ASTNodes\WarrantSyntax;

final class GuardAdminRuleFiles implements IImportMiddleware
{
    public function handle(ImportedFile $file): WarrantSyntax
    {
        return str_ends_with($file->path, '.admin.warrant')
            ? $file->wrappedInWhen('is_admin')
            : $file->syntax;
    }
}
```

```php
'imports' => [
    'middleware' => [
        App\Warrant\GuardAdminRuleFiles::class,
    ],
],
```

`wrappedInWhen()` puts every rule of the file under the condition, the files it
imports included. The condition may be text, `warrant()` text with bindings, a
condition builder, a `Build::can()` or `Build::check()`, or a node. Like any
`when` around imports, it names the global schemas' conditions only. A mistake
in it names the middleware and the file.

`ImportedFile` also gives the file's real `path`, the `pathWrittenAs` by the
import, the `schemaKey` whose rules are being expanded, and the `importedBy`
node.

## Importing directories another way

A directory is imported as its `index.warrant` by default. A class implementing
`IDirectoryImporter` says otherwise:

```php
use Warrant\DSL\Imports\IDirectoryImporter;

final class EveryFileImporter implements IDirectoryImporter
{
    public function filesIn(string $directory): array
    {
        return glob($directory.'/*.warrant');
    }
}
```

```php
'imports' => [
    'directory_importer' => App\Warrant\EveryFileImporter::class,
],
```

## When files are read

An import is checked when the text it is in is validated: the path must name a
rule file. The file itself is read, parsed and validated when the rules are
expanded for a check, and a mistake in it names the chain of imports that
reached it:

```text
The rule file [/app/resources/rules/roles/broken.warrant], imported at
[/app/resources/rules/roles/index.warrant:1], imported on line 1 of the rules()
of schema [App\Schemas\DocumentSchema] has a mistake: Condition [is_ownr] …
```

The [language server](/editors/language-server/) checks paths as you type,
offers paths after `@import`, and goes from a path to its file.
