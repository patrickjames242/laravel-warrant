---
banner:
  content: 'Laravel Warrant is in <strong>beta</strong> and still being tested — expect API changes between releases. <a href="https://github.com/patrickjames242/laravel-warrant/issues">Report an issue</a>.'
title: Where rules live
description: Heredocs, the database, and .warrant files, with the trade-offs of each.
sidebar:
  order: 4
---

Rules are strings or built objects, and Warrant does not care where they came from.
Four homes are common, and they suit different things.

## In PHP, as a heredoc

Label the heredoc `WARRANT` and editors highlight it:

```php
$rules = warrant(<<<'WARRANT'
    for documents {
        if is_mine or in_my_team they can view, update
        if is_locked they cannot update because 'This document is locked.'
    }
WARRANT);
```

Use the nowdoc form with quoted `'WARRANT'` unless you actually want PHP
interpolation, which you usually do not: values belong in
[bindings](/rules/values/), not interpolated into rule text, where a quote in a
value would end a string literal early.

Good for: policy that belongs in your repository, is reviewed in pull requests, and
changes with deploys. Not good for: anything an administrator edits.

## In the database

One row per role, per tenant, whatever your model is:

```php
Schema::create('role_rules', function (Blueprint $table) {
    $table->id();
    $table->string('role');
    $table->string('schema_key');
    $table->text('rules');
    $table->timestamps();
});
```

```php
return DB::table('role_rules')
    ->where('schema_key', $context->schemaKey)
    ->get()
    ->map(fn ($row) => warrant("when has_role(:role) {\n{$row->rules}\n}", ['role' => $row->role]));
```

The provider returns every row for the schema it is asked about, each inside a
`when` block on its role, so the same rules answer for every user. See
[the rule provider](/supplying-rules/provider/).

Good for: policy that differs per tenant, or that an administrator edits through a
UI. See [an admin permissions UI](/recipes/admin-ui/).

The cost is that a typo in a stored rule is a runtime error rather than a compile
error, so [validate them](/supplying-rules/validation/) on write and in CI.

## In `.warrant` files

A standalone file of `for <schema> { ... }` blocks, read from disk. A rule file
names the schema of every rule in it, and may begin with
[imports](/supplying-rules/imports/) of other rule files:

```warrant
# warrant/editor.warrant

for documents {
    if is_mine or in_my_team they can view, update
    if is_locked they cannot update because 'This document is locked.'
}

for folders {
    if is_member they can view
}
```

```php
use Warrant\DSL\Parsing\ASTNodes\WarrantSyntax;

$file = WarrantSyntax::parseFile(base_path('warrant/editor.warrant'))->validate();

$file->forSchema('documents');   // the RuleSetNode for one schema, or null
$file->schemaKeys();             // ['documents', 'folders']
```

Bindings work the same way:

```php
WarrantSyntax::parseFile(base_path('warrant/editor.warrant'), ['region' => 'west']);
```

An unreadable path throws:

```text
Unable to read Warrant rule file [/app/warrant/editor.warrant].
```

Good for: policy in version control that is long enough to deserve its own file,
and for the case where you want the [editor
tooling](/editors/overview/) working on it. `.warrant` files are what the tooling
targets by extension, so they get highlighting everywhere with no configuration.

A provider built on them returns every file. Each file says which users its rules
are for, with a `when` block on its role:

```warrant
# warrant/editor.warrant

for documents {
    when has_role('editor') {
        if is_mine or in_my_team they can view, update
    }
}
```

```php
public function rules(RuleProviderContext $context): array
{
    return array_map(
        fn (string $path) => warrant_file($path),
        glob(base_path('warrant/*.warrant')),
    );
}
```

Only each file's blocks for the schema the provider was asked about apply.
Rather than read every file, a provider or a schema's `rules()` can
[import](/supplying-rules/imports/) the ones it needs with `warrant_import()`,
which reads a path as an `@import` does. In production, cache the parse rather
than reading and parsing per request, and return the parsed file:

```php
$file = Cache::rememberForever(
    'warrant.rules.'.md5($path).'.'.filemtime($path),
    fn () => WarrantSyntax::parseFile($path),
);
```

## As built objects

No text at all, when the shape depends on runtime data:

```php
Build::ruleSet('documents', function ($rule) use ($teamIds) {
    $rule()->orIf(function ($c) use ($teamIds) {
        foreach ($teamIds as $id) {
            $c->orIf('in_team', [$id]);
        }
    })->theyCan('view');
});
```

Good for: rules whose parameters are values, especially arrays and objects, which
have no inline form in the language.

## Mixing them

Nothing stops you. [Composing from several
sources](/supplying-rules/composing/) is the page for that, and merging is safe
regardless of where each piece came from.

## Round-tripping between homes

A parsed tree renders back to text, so moving policy from one home to another is
mechanical:

```php
$file->toSyntax();        // for <schema> { ... } blocks
$file->toBoundSyntax();   // the same, parameterized, plus a bindings array
```

Rule sets from anywhere else render the same way once they are in a tree:
`(new WarrantSyntax([$documents, $folders]))->toSyntax()`.

That is also how you would write a migration that moves rules from files into a
table, or dump a tenant's stored rules into a file to review them.
