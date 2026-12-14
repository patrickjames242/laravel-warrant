---
banner:
  content: 'Laravel Warrant is in <strong>beta</strong> and still being tested — expect API changes between releases. <a href="https://github.com/patrickjames242/laravel-warrant/issues">Report an issue</a>.'
title: Zed
description: Installing the extension, turning it on for PHP, and what it gives you.
sidebar:
  order: 5
---

Zed has no TextMate support. Every language it highlights is defined by a
tree-sitter grammar, a real generated parser, plus queries mapping the syntax tree
to theme colours. So Warrant ships a grammar for it in `editors/tree-sitter-warrant/`,
with the extension around it in `editors/zed/`. The extension also starts the
[language server](/editors/language-server/), which gives Zed what VS Code and
PhpStorm have: diagnostics, hover, completion, go to definition, quick fixes,
formatting, finding usages and renaming, in `.warrant` files and in the Warrant
inside PHP.

## Install

Until the extension is listed in Zed's registry, install it from a checkout of
the repository. It is written in Rust, so Zed needs Rust installed through
`rustup` to build it. Then run **zed: install dev extension** from the command
palette and choose the `editors/zed` directory. `editors/zed/README.md` in the
repository has the details.

## In `.warrant` files

A `.warrant` file is recognised by its extension and highlighted by the
grammar. When the project has the package installed, the language server starts
for it too, with nothing to configure.

```warrant
for documents {
    if is_mine or in_my_team they can view, update

    can they update {
        if is_locked they cannot because 'This document is locked.'
    }
}
```

Zed gives a file its icon from the icon theme in use, and an extension cannot add
an icon to a theme it does not ship. So the extension ships an icon theme,
**Zed (Default) + Warrant**: Zed's own icons, with the Warrant icon on `.warrant`
files. Choose it with **icon theme selector: toggle**, or in `settings.json`:

```json
"icon_theme": "Zed (Default) + Warrant"
```

The body of an `@sql "..."` reference is highlighted as SQL when a SQL extension
is installed, which no TextMate grammar can do:

```warrant
if matches(@sql "select pay_period_id from settings where active = 1 limit 1")
they can view
```

## In PHP

Most PHP projects have no Warrant in them, so the server starts for PHP files
only once you name it in PHP's language servers. In `settings.json`, or in the
project's `.zed/settings.json`:

```json
"languages": {
    "PHP": {
        "language_servers": ["intelephense", "warrant", "..."]
    }
}
```

Put your PHP language server first, as above. Zed sends rename, document
highlight and outline requests only to the first server that can answer them, so
the PHP server keeps renaming PHP and outlining the file. Hover, completion,
diagnostics, go to definition, find all references, code actions and code
lenses come from every server, so Warrant's arrive with the PHP server's.

Then turn on semantic tokens for PHP, which is how the server colours the rule
text inside PHP strings:

```json
"languages": {
    "PHP": {
        "language_servers": ["intelephense", "warrant", "..."],
        "semantic_tokens": "combined"
    }
}
```

**`WARRANT` heredocs** are highlighted by the grammar even without the server,
because Zed's PHP extension injects whatever language a heredoc's closing label
names:

```php
$rules = Warrant::parse(<<<'WARRANT'
    for documents {
        if is_mine they can view
    }
WARRANT)->validate()->ruleSet();
```

**Rule-text arguments and returned rule text** are coloured by the server's
semantic tokens: the first argument of `warrant()`, `Warrant::parse()` and the
other parsing calls, and a string a schema method returns as rule text, the same
strings [VS Code](/editors/vscode/) and [PhpStorm](/editors/phpstorm/) highlight.
See [where the server looks for rule text](/editors/language-server/#where-it-looks-for-rule-text).

```php
warrant('is_owner or in_team(:team)', ['team' => $team]);
```

A theme colours each token by a standard kind: keywords, strings, numbers,
comments, functions for conditions, abilities and templates, types for schemas,
relations and frames, properties for context keys and columns, and parameters
for bindings. To change one, add a rule under
`global_lsp_settings.semantic_token_rules`, as Zed's
[semantic tokens](https://zed.dev/docs/semantic-tokens) page describes.

## Finding usages and renaming

Find All References finds where rule text uses a condition, template, row or
user relation, ability, constant or schema: `.warrant` files, `WARRANT` heredocs, and
the rule text in PHP strings. It starts from any of the places that name it:

- a condition or template method, `isOwner`, or a key given to its attribute,
  `#[RowCondition(key: 'in_folder')]`
- an ability constant, `EDIT`, or its value, `'edit'`
- a `#[Constant]`, `PAYROLL_MODULE`
- a schema class, whose uses are every place rule text names it by its key
- a name in rule text

On a context key or a frame name it finds every place the name is written, and
with the cursor on one, the other places it is written in the file are
highlighted.

**Counting uses.** Turn on code lenses, and a count of its uses in rule text
shows above each condition or template method, ability constant and schema
class. Click it to list them.

```json
"code_lens": "on"
```

**Renaming.** Rename Symbol on a name in rule text, or on a key given to an
attribute, renames the condition, template, or row or user relation with every
use. It
asks for the name rule text writes, `is_author`, and a method takes it in camel
case, `isAuthor`. A method whose attribute gives a key keeps its name, and the
key is renamed. Rename on a frame name renames the `as` that gives it and each
`@column` that refers to it.

A rename refuses a name rule text cannot write, a name another condition or
template of the same kind already has on a schema that has this one, and, for a
method, a name no method could have. An ability, a constant, a schema and a
context key are not renamed.

Renaming in Zed differs from VS Code and PhpStorm in three ways:

- Rename on a method's own name in PHP is the PHP server's, and renames the PHP
  alone. Start from a use in rule text, or from the attribute's key, to rename
  with the uses.
- A method renamed from rule text is renamed where it is declared; the PHP that
  calls it by name is left as it is.
- The strings given to Warrant's builders, as in `->if('is_owner')`, are not
  offered with the rename: nothing ties them to a schema, and Zed has no preview
  to confirm them one by one in.

In a PHP file, the PHP server answers rename, so a rename from rule text inside
PHP needs Warrant's server listed before it. Do it from a `.warrant` file
instead, or from the attribute's key.

## Formatting

Format Document formats a `.warrant` file in the
[house style](/editors/formatting/). To format the rule text in a PHP file each
time Zed formats it, ask for the server's code action:

```json
"languages": {
    "PHP": {
        "code_actions_on_format": { "source.format.warrant": true }
    }
}
```

## Settings

The extension finds PHP on your `PATH`, and the server script at
`vendor/bin/warrant-language-server`,
`vendor/patrickhanna/laravel-warrant/bin/warrant-language-server` or
`bin/warrant-language-server` under the project's root, in that order. It needs
PHP 8.2 or later, which need not be the PHP your project runs on. Under `lsp` in
`settings.json`:

```json
"lsp": {
    "warrant": {
        "binary": {
            "path": "/opt/homebrew/bin/php",
            "arguments": ["tools/warrant-language-server"]
        },
        "initialization_options": {
            "vocabulary": "static"
        }
    }
}
```

| Setting | What it does |
|---|---|
| `binary.path` | The PHP executable that runs the server. |
| `binary.arguments` | What PHP is given in place of the script found in the project, when the server is somewhere else. |
| `binary.env` | Environment variables for the server. |
| `initialization_options.vocabulary` | How the server learns your schemas: `auto`, the default, `static` or `off`. See [how it learns your schemas](/editors/language-server/#how-it-learns-your-schemas). |

**editor: restart language server** restarts it, and **dev: open language server
logs** shows what it is doing. Zed starts language servers only in a trusted
worktree, which matters because `auto` boots your application.

## Typing

`(`, `{`, `'` and `"` close as you type them, and a quote typed inside a string
or a comment is left as it is. Toggle Comments comments lines out with `#`. Enter
inside a `{ }` block, a parenthesised group, or the brackets of a call, `can(...)`
or `check(...)` indents the new line one level, and the closing bracket goes back,
as the [formatter](/editors/formatting/) writes them. A level is four spaces.

The outline lists a file's `for` blocks, ability blocks, `when` blocks and
`@include`s. In vim mode, `af` selects a rule, `ac` a block and `ic` its body.
