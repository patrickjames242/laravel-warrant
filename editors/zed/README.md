# Warrant for Zed

Language support for the Warrant authorization rule language in
[Zed](https://zed.dev): highlighting from a tree-sitter grammar, and
diagnostics, hover, completion, go to definition, quick fixes, formatting,
usages and renaming from the Warrant language server, in `.warrant` files and in
the rule text inside PHP. The docs page `docs/content/editors/zed.md` describes
it for users; this file is for working on it.

| Path | What it is |
|------|------------|
| `../tree-sitter-warrant/` | The tree-sitter grammar: a parser for the language, generated from `grammar.js`. |
| `languages/warrant/` | The language config and the queries: highlights, brackets, indents, outline, injections, overrides, text objects. |
| `src/lib.rs` | The extension: reads the `lsp.warrant` settings and asks `src/launch.rs` how to start the server. |
| `src/launch.rs` | The command that starts the project's own `warrant-language-server`, and the initialization options it is sent. |
| `tests/` | Rust tests that start the server through the launcher, and that check the manifests agree. |

## How the server starts

The server ships with `laravel-warrant`, so the extension bundles none. Zed's
extension API can read only files in the worktree's index, which leaves out a
gitignored `vendor/`, so the extension cannot check for the script itself.
It starts `php -r '<finder>'` instead, where the finder is a few lines of PHP
that require the first of these that exists under the project's root:

1. `vendor/bin/warrant-language-server`
2. `vendor/patrickhanna/laravel-warrant/bin/warrant-language-server`
3. `bin/warrant-language-server`, which is this repository's own

When there is none, it writes where it looked to standard error and exits with
1, which Zed shows in the language server's log. `lsp.warrant.binary.path`
chooses the PHP, and `lsp.warrant.binary.arguments` replaces the finder
altogether.

The extension always sends `usageRequests` and `ruleTextTokens` as
initialization options, so the server answers the standard references, rename,
document highlight and code lens requests, and colours the rule text inside PHP
with semantic tokens. Zed can run no client code of its own, so this is how it
gets what the VS Code and PhpStorm clients do themselves.

## Testing

```bash
cd editors/zed
cargo test
```

runs the launcher's unit tests, starts the real server through the finder (from
this repository, through a Composer-style proxy in `vendor/bin`, and in a
project with none), and checks that `extension.toml`, `Cargo.toml` and
`languages/warrant/config.toml` agree. It needs PHP on the `PATH` and
`composer install` run at the repository's root.

```bash
cd editors/tree-sitter-warrant
npm install
npm test
```

runs the grammar's corpus tests, the highlight tests under `test/highlight/`,
which assert colours against this extension's `highlights.scm`, a parse of every
Warrant sample in the docs, the playground and the language server's fixtures,
and `scripts/check-queries.mjs`, which runs each of this extension's queries
against a sample and checks what it captures.

The server's side is tested with the package: `vendor/bin/pest tests/LanguageServer`.

## Developing

The grammar is pinned by commit, so a change to it is two commits: one that
changes it, and one that sets `rev` in `extension.toml` to that commit.

`src/parser.c` is generated but committed. Zed compiles it and never runs
`tree-sitter generate`, so a regenerated parser goes in the same commit as the
`grammar.js` change that produced it. It is generated at ABI 15.

Zed cannot fetch an unpushed commit. To try a grammar change locally, commit it,
set the grammar's `repository` to `file:///absolute/path/to/laravel-warrant`
and `rev` to that commit, and set both back before pushing.

`icon_themes/warrant.json` is Zed's default icon theme with `.warrant` mapped to
`icons/warrant.svg`. A theme that has no entry for a suffix gives the file the
generic icon, so its `file_stems` and `file_suffixes` copy those of Zed's
default theme, from `FILE_STEMS_BY_ICON_KEY` and `FILE_SUFFIXES_BY_ICON_KEY` in
`crates/theme/src/icon_theme.rs` in the Zed repository. It defines only the
`warrant` icon: Zed takes every other icon key from its default theme. When Zed
maps new suffixes, copy them in again.

To install it, run **zed: install dev extension** from the command palette and
choose this directory. Zed builds the Rust with the `rustup` toolchain, adding
the `wasm32-wasip2` target itself. Then:

- After editing a `.scm` query, run **zed: reload extensions**.
- After editing `grammar.js` or the Rust, press **Rebuild** next to the extension
  on the Extensions page.
- **editor: debug tree-sitter** shows what the parser produced, and
  **dev: open language server logs** what the server said.

## Publishing

Submission is a pull request to
[zed-industries/extensions](https://github.com/zed-industries/extensions), which
its maintainers review. This extension meets the
[prerequisites](https://zed.dev/docs/extensions/publishing/prerequisites): the id
`warrant` is unclaimed and contains neither `zed` nor `extension`, and the MIT
license is in this directory, as they require. It must be tried in Zed at the
commit submitted.

1. Push the repository, with the grammar committed and `rev` pointing at it.
2. In a fork of the registry, add this repository as a submodule under
   `extensions/warrant`, and add to `extensions.toml`:

   ```toml
   [warrant]
   submodule = "extensions/warrant"
   path = "editors/zed"
   version = "0.7.0"
   ```

3. Open the pull request. `version` must match `extension.toml` and
   `Cargo.toml`.
