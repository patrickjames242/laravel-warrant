---
banner:
  content: 'Laravel Warrant is in <strong>beta</strong> and still being tested — expect API changes between releases. <a href="https://github.com/patrickjames242/laravel-warrant/issues">Report an issue</a>.'
title: Language server
description: Diagnostics, hover, completion and go-to-definition for rule text, in any editor that speaks LSP.
sidebar:
  order: 2
---

The package ships a language server, so an editor can check rule text against
your schemas as you type. It runs from your project's `vendor/bin`, and the
[VS Code](/editors/vscode/) extension, the [PhpStorm](/editors/phpstorm/) plugin
and the [Zed](/editors/zed/) extension start it for you.

It runs on the machine your editor runs on, with PHP 8.2 or later. That PHP need
not be the one your project requires, nor the one in your project's container: the
server loads only this package's own classes, so your project's PHP requirement,
its other packages and its extensions do not matter to it.

## What it does

- **Diagnostics.** Every syntax error in rule text, and every rule of the language
  it breaks: an ability, condition, template, constant or schema that is not declared, a
  condition or template given too few arguments or too many, a `@column` naming a table that is not in
  scope. It reports them all at once, not just the first, each with a code such as
  `unknown-ability`.
- **Hover** over a condition, ability, template, constant, schema, row or user
  relation, or context key, to see what it is, its arguments, the context it
  requires, and its docblock. A relation shows the schema it reaches, and a
  [constant](/schemas/constants/) its value.
- **Completion** of whatever fits where the cursor is: abilities after
  `they can`, conditions after `if`, schemas after `for`, templates after
  `@include`, context keys after `@context`, constants in an argument, and a
  schema's own constants after its key and a dot. In a `can(...)` or `check(...)`
  handle it offers `any of` and `all of`, `its` when the schema declares a row
  relation, and the relations after `its`, and `their` when the schema or a
  global schema declares a user relation, and those relations after `their`.
  A relation to many rows chosen after a bare `its` or `their` writes `any of`
  before the handle; after a quantifier only relations to many rows and schemas
  with rows are offered. A condition or template that takes
  arguments completes with its parentheses open and the cursor inside, and so
  does a schema with rows in a `can(...)` or `check(...)` handle.
- **Parameter names** before the arguments of a condition, derived condition or
  `@include`, as an editor shows them before the arguments of a PHP call:
  `in_team(team: 1, role: 'admin')`. Only a literal or an `@sql` argument has
  one: a binding, constant, `@context` or `@column` argument is written by a name
  of its own, as a PHP variable is.
- **Go to definition** from a name to the constant or method that declares it,
  and from a frame name in `@column d2.id` to the `as d2` that names it.
- **Usages** of a condition, template, row or user relation, ability, constant or schema across the project's
  rule text, and every place a context key or frame name is written,
  which [PhpStorm](/editors/phpstorm/#renaming-and-finding-usages),
  [VS Code](/editors/vscode/#renaming-and-finding-usages) and
  [Zed](/editors/zed/#finding-usages-and-renaming) rename and find
  usages with. It reads every `.warrant` and PHP file in the project but
  those under `vendor/`, `node_modules/`, `storage/`, `.git/` and `.idea/`, and
  any git worktree inside the project, which is another checkout of the same code.
- **Quick fixes** for a name that is not declared, offering the closest declared
  names; for a relation to many rows written with no quantifier, writing
  `any of` or `all of` before it; and for a quantifier before a relation to one
  row, dropping it.
- **An outline** of the `for` blocks, ability blocks, rules and `@include`s in a
  file.
- **Semantic colours** for constants. A bare constant looks like a condition's
  name in an argument, so no grammar can colour it; the server marks each one,
  and the editor colours it as a constant. An editor that has no grammar for the
  Warrant inside PHP strings can ask for every token of it instead.
- **Formatting** of a `.warrant` file, and of the rule text in a PHP file as the
  `source.format.warrant` code action. See [formatting](/editors/formatting/).

## Where it looks for rule text

In a `.warrant` file, the whole file.

In a PHP file, the same strings the editors highlight:

- a heredoc or nowdoc labelled `WARRANT`, wherever it stands;
- the first argument of `warrant()`, `Warrant::parse()`, `WarrantSyntax::parse()`,
  `WarrantParser::parse()`, and a builder's raw methods, `ifRaw()` to `orIfNotRaw()`;
- a string returned from `rules()` on a schema or a
  [rule provider](/supplying-rules/provider/), or from a `#[DerivedCondition]`
  or `#[RuleTemplate]` method, alone or inside a returned array.

A class is a schema or a rule provider when it implements `IProvidesRules` or
`IRuleProvider`, directly or through the classes and interfaces it extends. The
server follows those through your project's Composer autoload maps, reading
source without running it, so a `rules()` anywhere else, such as on a Laravel
form request, is left alone.

Positions are given in the PHP file itself, so an error in a heredoc is
underlined where it is written. A double-quoted string that interpolates is not
read, and neither is a string built up with `.`.

## Which schema rule text is about

Rule text with a `for` header names its own schema:

```php
Warrant::parse('for documents { if is_mine they can view }');
```

Rule text with no header is checked against:

1. the schema a `# warrant-schema: <key>` comment in it names;
2. otherwise, the schema whose class the string is written in.

```warrant
# warrant-schema: documents
if is_mine they can view
```

Rule text with neither is still checked for syntax, and for the rules of the
language that need no schema. Names are not looked up, so nothing is reported
as unknown when the server cannot know which schema to ask.

A name is looked up as Warrant looks it up at run time: in the schema the text is
about, then in each global schema in the order `config/warrant.php` lists them.
Hover, go-to-definition and completion follow the same order, so a condition a
global schema declares is described and found where it is declared.

Text returned from a `#[RuleTemplate]` or `#[DerivedCondition]` method is checked
as that method's answer. A template's rules must leave their abilities to the
`@include`, and a `for` header in either may name only the method's own schema.
Text in a global schema's methods takes no header at all, and its names are
looked up in the global schemas alone.

## How it learns your schemas

There are two readings, and the server uses both.

**From source.** The server reads `config/warrant.php` for the registered schemas
and the global schemas, finds each class through Composer's autoload maps, and reads its attributes from
the file: `#[Ability]` constants, condition and template methods,
`#[RequiredContext]` constants, `#[Constant]`s and their literal values, and what
it inherits from parent classes, traits and interfaces. It runs none of your code, so it keeps working while your application is
broken mid-edit. A class listed under `global` is used as a global schema only
when its `extends` chain reaches `GlobalSchema`.

**From the running application.** The server also starts a short-lived child
process that boots your application and asks each schema for its vocabulary by
reflection, exactly as Warrant does at run time. This covers what source cannot:
an ability named by a computed constant, a constant whose value is an expression
such as `'pay' . 'roll'`, or the required context of an ability attribute of your
own. Its answer replaces the reading from source when it
arrives. If the application cannot boot, the reading from source stands.

The child process runs under the same PHP as the server, on the same machine, so
it boots your application only where that PHP can: a version your project accepts,
with the extensions it needs. An application that runs in a container usually
cannot boot this way, and is read from source.

Both readings run again whenever a PHP file is saved. The reading from source
also runs again as you edit a PHP file open in the editor, once you pause or
before the server answers the editor's next request, and reads the open files
as the editor has them, so rule text is checked against a
schema you have changed but not saved: after renaming a condition, say. While
an open file differs from what is saved, the reading from source wins over the
application's, which sees only what is saved.

The editor setting `vocabulary` chooses between them:

| Value | What the server does |
|---|---|
| `auto` | Reads source, and boots the application in a child process. The default. |
| `static` | Reads source only. Never runs your code. |
| `off` | Learns no schemas. Checks syntax, and the rules that need no schema. |

`auto` runs your project's code. VS Code and Zed only start the server in a
trusted workspace.

## Running it from another editor

Any LSP client can start the server. The command is:

```bash
php vendor/bin/warrant-language-server
```

It speaks LSP over standard input and output, takes no arguments, and should be
started in the project's root. Send its options as `initializationOptions`:

```json
{ "vocabulary": "auto", "usageRequests": true, "ruleTextTokens": true }
```

| Option | Default | What it does |
|---|---|---|
| `vocabulary` | `auto` | How the server learns your schemas, as above. |
| `usageRequests` | `false` | Answer the protocol's references, rename, document highlight and code lens requests from the server's own usages. VS Code and PhpStorm find usages themselves, through the requests below, and leave it off; Zed turns it on. |
| `ruleTextTokens` | `false` | Make the semantic tokens of a PHP file cover every token of its rule text, each with a standard type such as `keyword`, `string` or `function`, for an editor with no grammar for the Warrant inside PHP strings. A `.warrant` file keeps its constants alone, since an editor that reads it has a grammar for it. |

Send it both `.warrant` and `.php` documents. It finds the rule text in a PHP file
itself.

With `usageRequests`, references and rename start from a name in rule text, and
in a PHP file from what declares one: a method's, constant's or class's name, a
key given to an attribute, or an ability constant's value. Rename leaves a
method's own name to the editor's PHP support, and renames a method by its
declaration alone. The strings given to Warrant's builders, as in
`->if('is_owner')`, are offered with a condition's rename only to an editor that
takes change annotations, each needing the user to confirm it. A code lens counts
the uses of each declaration in a PHP file and lists them through
`editor.action.showReferences`, and the server asks for the lenses again when
the schemas change, if the editor can be asked. A rename the server refuses
fails with code `-32803` and the reason.

Beside the protocol's requests, it answers two of its own, which name a
declaration as PHP knows it, by its file and the method or constant in it that
declares it:

| Request | Parameters | Result |
|---|---|---|
| `warrant/declaration` | `textDocument`, `position` | The condition, template or ability named there: `{kind, name, uri, member}`, where `kind` is `condition`, `template` or `ability`, and `member` the method or constant that declares it. Null on anything else. |
| `warrant/occurrences` | `textDocument`, `position` | The context key or frame name there, and every place it is written: `{kind, name, occurrences}`, where `kind` is `context` or `frame`. A context key's occurrences are every one in the project's rule text; a frame name's are the `as` that gives it and each `@column` that refers to that frame. Null on anything else, and on a frame named by its schema's key. |
| `warrant/usages` | `uri`, `member` | `{kind, name, usages, taken}`: each use in the project's rule text as a `Location`. `member` may also be a schema's class, whose uses are every place rule text names its key, with `kind` `schema`; and, in `taken`, the names a rename must not take: for a condition, template, row relation or user relation, those its kind already has in each schema that has it, with a condition's counted with either relation's; and for a condition, template or user relation, those that would change which declaration a name is looked up to, which are every schema's of its kind for one a global schema declares, and the global schemas' for one a keyed schema declares. An ability is not renamed, so its `taken` is empty. Null when the member declares none. |

## What it does not do

- It does not answer the protocol's rename or find-references requests unless
  `usageRequests` asks it to.
- It does not complete column names after `@column`, because a column is part of
  your database, not your schema's vocabulary.
- It does not expand templates or derived conditions, so a mistake inside the rule
  text a template answers with is reported where the template is written, not
  where it is included. A test that runs a check, which expands the rules, catches
  those.
