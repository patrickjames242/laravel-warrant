# Changelog

Changes to the `laravel-warrant` package. Releases up to v4.3.4 are described in
the [GitHub releases](https://github.com/patrickjames242/laravel-warrant/releases).
The VS Code extension keeps its own changelog in `editors/vscode/CHANGELOG.md`.

## 4.15.2 — 2026-12-19

### Added

- A schema builds its own guard in `newGuard()`, which every way of reaching the
  guard calls. `WarrantGuardForSchema` can be subclassed: a schema returns its
  subclass from `newGuard()` and narrows `guard()`'s return type to it, so
  checks a family of schemas shares live on the guard, as
  `DocumentSchema::guard()->authorizePublishing($document)`.

## 4.15.1 — 2026-12-14

### Added

- `Warrant::abilities()`, the guards' `abilities()` and `loadUserAbilities()`
  take `onlyAbilities`, as `selectUserAbilities` does: a list of abilities to ask
  about in place of every declared one. The answer is the ones the user holds
  among them, in the order given; one whose required context is absent is
  skipped, and one the schema does not declare is refused.

## 4.15.0 — 2026-12-13

### Added

- User relations. A `#[UserRelationToOne(TargetSchema::class)]` or
  `#[UserRelationToMany(TargetSchema::class)]` method says how the user being
  checked reaches rows of another schema, by narrowing
  `UserRelationContext::$relatedQuery` with `relatedColumn()` and `userColumn()`.
  Any schema may declare one, global schemas among them, and rule text follows it
  by name after `their`, as `can(view for their team)` or
  `check(is_active for any of their managed_teams)`, looked up as a condition is:
  in the schema the text was written in, then in the global schemas. It compiles
  to an `exists` over the related rows, starting from the user, so it holds with
  or without a row. The builders write it as `->their()`, `->anyOfTheir()` and
  `->allOfTheir()`. Validation, reachability, the formatter, the language server
  and the editor grammars read it, and `their` is a reserved word.
- Hover on a relation says whether it reaches one row or many.
- Quick fixes write `any of` or `all of` before a relation to many rows written
  with neither, and drop a quantifier before a relation to one row. Completion
  offers a relation to many rows after a bare `its` or `their` by writing
  `any of` before the handle, and only relations to many rows after a
  quantifier.

### Changed

- Every relation says whether it reaches one row or many. `#[RowRelation]` is
  replaced by `#[RowRelationToOne]` and `#[RowRelationToMany]`; `RowRelation`
  and `UserRelation` are abstract bases that mark nothing, and a method marked
  with either, or with both a to-one and a to-many attribute, is refused when its
  schema is read. `RowRelationDefinition` and `UserRelationDefinition` carry
  `isToMany`.
- A reference through a relation to many rows must say `any of` or `all of`;
  `its documents` alone is refused with `unquantified-to-many-relation`. A
  quantifier before a relation to one row is refused with
  `quantified-to-one-relation`. A schema handle with no quantifier still means
  `any of`.
- A row or user relation keyed by a word rule text reads as a keyword or a
  literal is refused when its schema is read.
- A relation reaching a global schema is reported as reaching no rows,
  `row-target-on-rowless-schema`, rather than as reaching an unregistered schema.

### Fixed

- A name in the text a global schema's template or derived condition answers
  with is looked up from that global schema inside a `when` block too, rather
  than from the schema the block is written in.
- A rename in the language server is refused when the new name would change
  which declaration a condition, template or user relation is looked up to.
- The editors find a relation's key given by position when its attribute is
  imported under another name.

## 4.14.1 — 2026-12-12

### Added

- A Zed extension, in `editors/zed/`, with a tree-sitter grammar in
  `editors/tree-sitter-warrant/`. It highlights `.warrant` files, `WARRANT`
  heredocs and the SQL in `@sql`, and starts the language server for `.warrant`
  files, and for PHP files in a project that turns it on.
- The language server's `usageRequests` option answers the protocol's
  references, rename, prepare rename, document highlight and code lens requests,
  from the usages it finds for the VS Code and PhpStorm clients. A refused
  rename fails with the reason, and the code lenses are asked for again when the
  schemas change.
- The language server's `ruleTextTokens` option colours every token of the rule
  text in a PHP file with semantic tokens, for an editor with no grammar for it.

## 4.14.0 — 2026-11-30

### Removed

- A constant no longer stands where an ability does. An ability list, an ability
  block header, an `@include`'s `for` list and a `can(...)` name abilities and
  bindings alone, so `they can editors` reads `editors` as an ability, and
  `they can billing.managers` is a syntax error. Constants stand where arguments
  do, as before. The language server no longer offers, colours or resolves
  constants where abilities go.

### Fixed

- The language server reads constants from source as PHP does. Hexadecimal,
  octal, binary and digit-separated integers, floats, and double-quoted escapes
  such as `\u{e9}` and `\$` read as their real values; `null` reads as a known
  value; constants come from the interfaces a schema implements, and never from
  a parent's private ones; and a `#[Constant]` named by another constant, as
  `#[Constant(self::NAME)]`, takes that constant's value as its name. So does an
  attribute's key, schema, `callOncePerAbility` or `requiredContext` written as a
  constant, as `#[RowCondition(self::KEY)]`; a key the source cannot give leaves
  the condition, template or relation out rather than keying it by its method.
- Hover shows a constant whose value is an expression as it is written.
- Completion offers no constants after `<schema>.` where abilities go.
- A constant holding `INF` or `NAN` no longer stops the language server reading
  the running application, and a whole float such as `2.0` reaches the editor as
  a float.

## 4.13.0 — 2026-11-23

### Added

- Schema constants. A class constant marked `#[Constant]` is a value rule text
  names by the constant's name in snake_case, or by a name the attribute gives:
  `if module_enabled(payroll_module) they can view`. A bare name is looked up as
  a condition is, in the schema and then the global schemas; `billing.region`
  names a constant of the `billing` schema alone. A constant stands wherever an
  argument does, as an `@sql` body and as a denial message, and holds any value
  PHP allows, which a condition receives as it is, an enum case included.
- A constant holding abilities stands wherever an ability does, as a binding
  can, so `#[Constant] public const EDITORS = [self::VIEW, self::EDIT]` makes
  `they can editors` grant both. Every ability is a constant too, named by its
  value, so `users.view_payroll` passes the string `'view_payroll'`.
- A schema is refused when two of its constants share a name, a constant shares
  an ability's name, or a constant or ability is named as a keyword or literal.
- The language server completes, describes, finds and fixes constants, and
  colours them with semantic tokens. The VS Code and PhpStorm clients find a
  constant's uses from its PHP declaration, and the TextMate grammar reads
  `<schema>.<name>`.

- `filterQuery()`, `selectAbilitiesInQuery()`, `compileGate()` and the
  `userHasAbility` and `selectUserAbilities` scopes take `rowsAs`, the name the
  schema's rows go by in the query. It covers a query whose `from` does not name
  them: a `fromSub()` or `fromRaw()`, or the rows joined onto another table.

- Filtering users by the abilities they hold on a row.
  `User::query()->hasAbilityOn('edit', $document)` keeps the users who can edit
  the document, through one correlated `exists`, and `Warrant::filterUsers()`
  does the same for any users query. The target is named as a check's is: a
  model, a `[ModelClass|SchemaClass, $id]` tuple, or a class for abilities with
  no target. It is the mirror of `userHasAbility`, which takes a user and keeps
  rows.
- `$c->userColumn('team_id')` in a condition names a column of the user's own
  row, so a condition compares the target row with the user in SQL. It answers
  both when one user is checked and when users are filtered.
- The `warrant.user_model` config names the model whose table holds your users,
  for `userColumn()` when the auth provider returns users that are not models,
  as Laravel's `database` provider does.
- `Warrant::ruleSet($schemaKey, $user)` returns the resolved rule set for a
  schema and a user, or for no user.

### Changed

- A row condition's `column()` takes a column name always. With no argument it
  fell back to the key column of the rows.
- A condition's `$c->user` and a rule provider's `$context->user` are null when
  users are filtered, since the rules then answer for every user at once. A
  provider is asked once per schema for no user, as well as once per user and
  schema, and the docs show providers branching on role in rule text with
  `when` blocks, so the same rules answer both.
- Rule sets are memoized per schema and user, in one place every check reads
  through, so a hop to another schema or a reachability analysis reuses the
  rules resolved for the same user. Guards are not memoized:
  `Warrant::guard($user)` builds a new guard each time, and every guard reads
  the same memoized rules.
- A compile through `RuleSetCompiler` merges the schema's default context under
  the context it is given and throws when a required key is missing, as a check
  through a guard does.

### Removed

- `Warrant\DSL\RuleSyntaxExamples`, a class of rule text examples that never
  ran. The documentation is the reference for rule syntax.
- Zed support: the Zed extension, the tree-sitter grammar it used, and their
  docs. VS Code and PhpStorm are the supported editors.

### Fixed

- The language server reads the project's Composer maps once, and again only
  after Composer rewrites them, rather than for every document it analyses. In
  a project whose classmap lists every vendor class, as Laravel's
  `optimize-autoloader` makes it, a search for usages spent most of its time
  reading the same map.
- Editing a PHP file analyses rule text afresh only when the schemas read from
  it differ from the ones known, and a PHP file that cannot hold rule text is
  not analysed at all. Typing in any PHP file re-analysed every open document.
- The language server lists the rest of the project when a directory in it
  cannot be read, as a database volume owned by another user often cannot.
  Every search for usages failed.

## 4.12.3 — 2026-11-12

### Fixed

- The language server leaves a git worktree inside the project out of its
  search for usages, wherever the worktree is and whatever it is called. A
  project with worktrees in it, as `.claude/worktrees/` holds them, was searched
  once for each checkout and ran the server out of memory. `.idea/` is left out
  too.
- The language server keeps the text of a project file it has read only when
  the file may hold rule text. For any other file it keeps the file's
  modification time alone, and reads it again once that changes, so what it
  holds grows with the project's rule text rather than with all of its PHP. A
  file no longer in the project is forgotten when the project is listed again.

## 4.12.2 — 2026-11-10

### Changed

- An error's message is one line again: the error and its hint. When the file
  the rule text is written in was found, the place is the exception's own file
  and line and is left out of the message; otherwise the message ends the error
  with the line and column in the text and what answered with it, as
  `(line 3, column 18 of the rules() of schema [...])`. Laravel's error page
  shows HTML, which joined the laid-out lines into one run of text.
- `RuleTextExcerpt::describe()` lays an error out over several lines, with the
  lines around it and what it is about underlined, for code that shows it in a
  fixed-width font. `WarrantSyntaxException::$excerpt` holds one too.

## 4.12.1 — 2026-11-10

### Added

- An error in rule text points at the file and line the text is written in: the
  `.warrant` file it was read from, the string a `warrant()` call was given, or
  the one string the method that answered returns. The exception's `getFile()`
  and `getLine()` are that place too, so Laravel's error page opens the rule
  text. `warrant()` notes the file and line it is called from for this.
- An error about a name that is not declared ends with the closest declared
  names, as `Did you mean [is_owner]?`, and one about a row relation lists the
  relations the schema declares. `RuleValidationException::$hint` holds it.
- `ISchemaCatalog::schemaKeys()` lists the keys of every registered schema.

### Changed

- An error's message shows the lines on either side of the one it is on, and
  underlines all of what it is about, under a `-->` line giving where it is.
  `RuleValidationException::$excerpt`, a `RuleTextExcerpt`, replaces
  `$position`.
- `Schema [%s] declares no row relation [%s].` names the schema by its key.

### Fixed

- `warrant/usages` for a row relation analyzes only the files that write `its`
  before the relation's name. A relation named like a common word, as `user`
  is, no longer has the language server analyze nearly every file in the
  project, which took long enough for an editor's rename to give up waiting.

## 4.12.0 — 2026-11-10

### Added

- Row relations. A `#[RowRelation(TargetSchema::class)]` method says how a row of
  a schema reaches rows of another, by narrowing `RowRelationContext::$relatedQuery`
  with `ownColumn()` and `relatedColumn()`. Rule text follows it by name, as
  `can(view for its folder)` or `check(is_open for its pay_period)`, and it
  compiles to an `exists` over the related rows with the relation's `where`
  clauses in it. A relation may reach many rows, and `its` asks whether any of
  them passes. The builders write it as `->its('folder')`. Validation, the
  formatter, the language server and the editor grammars read it.
- The quantifiers `any of` and `all of` on `its` and on a row-bound handle:
  `can(edit for all of its documents)` passes when there is at least one document
  and every one passes, and a row on which the other schema's rules answer null
  fails. `any of` is what a handle with no quantifier means. The builders write
  them as `anyOfIts()`, `allOfIts()`, `forAnyOf()` and `forAllOf()`. A quantifier
  on an unbound handle is rejected with the `quantifier-without-row` diagnostic.
  `its`, `any`, `all` and `of` are reserved words.
- The language server answers `warrant/occurrences`, giving the context key or
  frame name at a position and every place it is written: every one in the
  project's rule text for a context key, and the `as` that names a frame and
  each `@column` referring to it for a frame name. `warrant/usages` also takes a
  schema's class, and gives every place rule text names the schema by its key.
- The language server answers `textDocument/inlayHint` with the name of the
  parameter each literal or `@sql` argument of a condition, derived condition
  or `@include` is passed as, such as `team:` before the `1` of `in_team(1)`. A
  binding, `@context` or `@column` argument, which is written by a name of its
  own, gets none.

### Changed

- `RowConditionContext::column()` returns a `Warrant\Support\StringableExpression`
  quoted by the query's grammar, in place of an unquoted string. A builder writes it
  as a column wherever you put it, so `->where('team_members.team_id',
  $c->column('team_id'))` inside a correlated subquery compares the two columns
  instead of binding the column's name as text. It is still a string, so it can be
  written into `whereRaw()`, where it is now quoted too.

- `warrant/usages` gives no names a rename must not take for an ability, which
  is not renamed; its `taken` is empty.

- The language server reads the schemas from source again as a PHP file open in
  the editor changes, once the editor is quiet or before it answers a request,
  whichever comes first, reading the open files as the editor has them, so rule text is checked against a schema that has changed but
  not been saved, such as after a rename. While an open PHP file differs from
  what is saved, the reading from source wins over the running application's.
  `StaticSchemaScanner` takes the open files' text for that.

## 4.11.0 — 2026-10-29

### Added

- The language server answers `warrant/declaration`, naming the condition,
  template or ability at a position and the method or constant that declares
  it, and `warrant/usages`, listing the uses of one across the project's rule
  text, `.warrant` and PHP files alike, with the names a rename of it must not
  take. The PhpStorm plugin renames and finds usages through them.
- The language server keeps the list of the project's files between searches,
  listing it again once the editor says a file was created or deleted, and keeps
  each search's answer until a document, the schemas or a project file changes.
  It now watches `.warrant` files as well as PHP files.
- `FragmentExtractor::mayHoldRuleText()` says from a file's text alone, without
  tokenizing it, whether it may hold rule text, so a search skips the files that
  cannot.

## 4.10.0 — 2026-10-27

### Removed

- `* except <abilities>` and `Build::everyAbilityExcept()`, with the
  `excepts-every-ability` diagnostic code. `except` is not a reserved word, so an
  ability or condition may be named it.

## 4.9.0 — 2026-10-27

### Added

- `* except <abilities>` stands wherever `*` may, in a `they can` or
  `they cannot` clause, a `can they` header and an `@include`'s `for` list: every
  ability the schema declares but the ones it lists, which may be names or
  bindings. A binding there names an ability or a list of them, never `*`. It is
  reported, while validating and again while expanding, when it leaves out an
  ability the schema does not declare, names one twice, or leaves out every
  ability; the last carries the new diagnostic code `excepts-every-ability`.
- `Build::everyAbilityExcept(...)` builds `* except` in PHP, and `theyCan()`,
  `theyCannot()`, `theyCannotBecause()` and an include's `for()` accept it.
- The formatter keeps `* except` on its line and breaks what it leaves out one
  to a line when it does not fit. The language server offers `except` after `*`,
  and the abilities it may leave out after it.

### Changed

- `except` is a reserved word, so no ability or condition may be named it.
- Expansion replaces `*` with every ability the schema declares, so an expanded
  rule set never holds a wildcard. A rule template's `RuleTemplateContext`
  lists those abilities too, and a template declared `callOncePerAbility` is
  called once for each of them where `*` is written.
- An expanded rule set holds `ExpandedRule`s, which read which abilities a
  rule grants and denies (`grantedAbilities()`, `deniedAbilities()`,
  `denies()`) and with what message (`messageFor()`). `RuleNode` no longer has
  `canAbilities()`, `cannotAbilities()`, `deniesAbility()` or `messageFor()`.
  `ExpandedSyntax::ruleNodes()` gives the `RuleNode`s to write back out as text,
  and a denial closure's `$c->rule` is the `ExpandedRule`.

## 4.8.1 — 2026-10-27

### Fixed

- Rule text is read from `rules()` only on a class that provides rules: one
  that implements `IProvidesRules` or `IRuleProvider`, directly or through the
  classes and interfaces it extends, followed through the project's Composer
  autoload maps without running any of its code. A `rules()` on any other
  class, such as a Laravel form request's, is never read, whatever its array
  holds, so the formatter and the language server leave it alone.

## 4.8.0 — 2026-10-27

### Added

- `php artisan warrant:format` formats rule text, taking the same arguments and
  options as `vendor/bin/warrant-format`.
- Both take glob patterns, with `**` for any number of directories and `{a,b}`
  for alternatives, beside files and directories, and `--diff` to show what
  would change. `--ignore-unparsable` reports rule text that does not parse
  without failing.
- The formatter formats rule text in a quoted PHP string written over several
  lines, keeping the string's own indentation. A quoted string on one line is
  still formatted on one line.

### Changed

- Rule text that does not parse, or a path that matches nothing, makes the exit
  code 2, apart from the 1 that `--check` gives for a file that would change.

### Fixed

- Rule text returned from `rules()` is only a string returned alone or as an
  item of a returned list. A string under an array key, at any depth, is no
  longer read as rule text, so the validation rules a Laravel form request
  returns from its `rules()` are neither checked by the language server nor
  formatted.

## 4.7.1 — 2026-10-27

### Changed

- The formatter puts a rule's clause on the line after its condition whenever
  the condition is more than one plain condition: a chain of `and` or `or`, a
  `can(...)` with a `for`, or a `check(...)`, however short the rule. A rule
  with one plain condition still stays on one line when it fits. `toSyntax()`
  and `toBoundSyntax()` write rules the same way.

### Fixed

- The formatter breaks an `@include`'s `for` list one ability to a line when it
  does not fit, as it does a clause's, instead of leaving it to overflow. The
  `for` stays on the `@include` line.

## 4.7.0 — 2026-10-27

### Added

- A formatter for rule text, as strict as Prettier, with nothing to configure.
  `Warrant\DSL\Formatting\WarrantFormatter` formats text, refusing text with a
  syntax error and checking every result says what the original said and keeps
  its comments.
- `vendor/bin/warrant-format` formats `.warrant` files and the rule text in PHP
  files, in place or, with `--check`, listing what would change. With
  `--stdin-filepath`, it formats standard input for an editor.
- The language server formats a `.warrant` file, and the rule text in a PHP file
  as the `source.format.warrant` code action.
- The language server completes a condition or template that takes arguments,
  and a schema with rows in a `can(...)` or `check(...)` handle, with its
  parentheses open and the cursor inside, in an editor that takes snippets.

### Changed

- `toSyntax()` and `toBoundSyntax()` write rule text in the formatter's house
  style: the tree is written on one line and laid out by `WarrantFormatter`.

## 4.6.1 — 2026-10-26

### Fixed

- The language server completes a derived condition's answer as a condition:
  it offers conditions, `can(`, `check(` and `not` at its start, and only `and`
  and `or` after an operand, where it offered the words that start a rule.

## 4.6.0 — 2026-10-26

### Changed

- A condition or rule template given more arguments than its method has
  parameters for is refused, as one given too few is: by validation, with the
  new `too-many-arguments` diagnostic, and by expansion and the compiler for a
  rule that skipped validation. A method whose last parameter is variadic takes
  any number. Extra arguments no longer pass through to `$c->arguments`; a
  condition that reads its arguments from there declares a variadic parameter.
- `ConditionDefinition` and `RuleTemplateDefinition` carry `maxArgumentCount`,
  null for a variadic method, and the language server reads it from source and
  from the running application.

## 4.5.0 — 2026-10-26

### Added

- `Warrant\Schema\Context\ContextPolicy` merges a schema's default context and
  enforces its required context keys, from what the schema declares.
- `Warrant\Schema\Vocabulary` holds what rule text may say about one schema, as
  data: its abilities, conditions and templates by name, and how a row is found.
  `Vocabulary::of($schema)` builds one.
- `SchemaRegistry::resolveOrFail()` and `resolveOrNull()` answer with a
  `ResolvedSchema`: the schema instance, built once and kept, and the key it is
  registered under. `WarrantGuardForSchema::schemaKey()` returns a guard's key.
- A query schema's key may span several columns without a `matchKey()`:
  `key()` returns the columns, and a row is named by one argument per column.
- Hover in the language server says where a schema's rows come from.
- Global schemas. A class extending `GlobalSchema` and listed under `global` in
  `config/warrant.php` declares global conditions, derived conditions and rule
  templates any schema's rules may use by name. A name is looked up in the
  schema its text was written in, then in each global in the order listed; text
  a global answers with is looked up in the globals alone. A global schema has
  no key, so no rule names it. No two globals may declare the same condition or
  template: the first lookup that reaches the globals throws, and the language
  server marks the later declaration (`duplicate-global-name`).
- `Warrant\DSL\Resolution\ConstructLookup` says what a condition or template
  name means: `condition()` and `ruleTemplate()` answer with the definition and
  the schema that declares it, as an `IFoundConstruct` whose `schema()` loads
  that schema. `ISchemaId` names a schema: `KeyedSchemaId` by its key,
  `GlobalSchemaId` by its class.
- `ISchemaCatalog::globalClasses()`, `findGlobal()` and `constructs()`. The
  `SchemaRegistry` is the application's catalog: it reads each schema's
  vocabulary once and keeps one `ConstructLookup`.
- A rule template's body may sit under a `for` header naming its own schema, so
  an editor knows whose names it uses when the body lives in a file of its own.
- The diagnostics `header-names-another-schema`, for a template's or derived
  condition's answer under a header naming another schema, and
  `header-in-global-answer`, for a global's answer under any header.
- The language server reads the global schemas, from source and from the
  running application. It checks text returned from a `#[RuleTemplate]` or
  `#[DerivedCondition]` method as that method's answer, and hover,
  go-to-definition, completion and quick fixes find a global's conditions and
  templates where they are declared.

### Removed

- `!` is no longer a synonym for `not`. A rule writing it is rejected as an
  unexpected character; write `not` instead.
- `WarrantSchema`, replaced by the schema classes below.
- `RegisteredSchemas`. The `SchemaRegistry` is the catalog;
  `Warrant::registry()` stands where `new RegisteredSchemas` did.
- `SchemaVocabulary` and `ConditionResolver`. Validation reads a `Vocabulary`
  through `ISchemaCatalog`, and the compiler reads a schema through its
  interfaces.
- A query schema that cannot name a row. One with neither `key()` nor
  `matchKey()` is refused when it is first constructed, and the `unnameable-row`
  diagnostic is gone.
- `schemaKey()` on a schema, and the static `abilityNames()`,
  `abilityDefinitions()`, `conditionKeys()`, `rowConditionKeys()`,
  `globalConditionKeys()`, `derivedConditionKeys()`, `ruleTemplateKeys()`,
  `hasRows()`, `hasRowKey()`, `keyDefinition()`, `requiredContextKeys()` and
  `partitionAbilitiesByContext()`. Ask the registry for a schema's key, and a
  schema instance for the rest.

### Changed

- A schema extends one of three classes, by where its rows come from, all in
  `Warrant\Schema\Types\Classes`:
  - `ModelSchema`, rows from a model's table, named by `const model` as before;
  - `QuerySchema`, rows from a query: `virtualTable()` is now an instance
    `rows()`, and `const key` is now `key()`;
  - `RowlessSchema`, no rows, in place of a schema with `const model = ''`.
- The engine reads a schema through interfaces in
  `Warrant\Schema\Types\Interfaces`: `ISchema`, `IAbilitySchema`, `IRowSchema`
  and `IModelSchema`, each combining one `IProvides…` interface per construct. A
  schema in `config/warrant.php` must implement `ISchema`, and a check is made
  only against an `IAbilitySchema`.
- A schema is read through instance methods: `abilities()`, `abilityNames()`,
  `ability()`, `conditions()`, `condition()`, `rowConditions()`,
  `globalConditions()`, `derivedConditions()`, `ruleTemplates()`,
  `ruleTemplate()`, `requiredContextKeys()` and `rowMatcher()`.
- `defaultContext()` is public.
- A query schema's rows are named `warrant_rows` in SQL, in place of the schema
  key, unless a hop names them.
- `RowConditionContext::$keyColumn` is now `$keyColumns`, a list. `column()` with
  no argument needs a key of exactly one column.
- The schema classes are grouped by feature under `Warrant\Schema`, each beside
  its `IProvides…` interface and the trait that reads it: `Abilities\`;
  `Conditions\`, with `Row\`, `Global\` and `Derived\` holding each kind's
  attribute and context; `Context\`, holding `RequiredContext`;
  `Denials\`; `Rows\`; `Rules\`; and `RuleTemplates\`.
- Messages, docs and names say "can/cannot clause" where they said only
  "clause". The `missing-clause` diagnostic is now
  `missing-can-or-cannot-clause` (`DiagnosticCode::MissingCanOrCannotClause`),
  and `RuleNode::hasGenericClause()` is now
  `hasGenericCanOrCannotClause()`.
- `WarrantRuleNode` is now `RuleNode`.
- A `for` header only says whose names a text uses. Whether its rules name their
  abilities comes from what produced the text, header or none: a schema's rules
  and a rule provider's name them, a template's leave them off, and text nothing
  has placed may do either, so long as all its rules agree.
- An unknown condition or template is reported as declared by neither the
  schema nor any global schema, or, in a global's answer, by no global schema.
  The compiler says the same as validation, in place of `Condition [x] is not
  defined on schema [Class]`.
- A can/cannot clause or `@include` naming no abilities where it must is
  reported as `the rules for [x] hold one that names none`, header or none.
- `Vocabulary` takes the class of the schema it was read from as its first
  argument, `$schemaClass`.
- Every interface's name starts with `I`, so it can't be mistaken for a class:
  `DeclaresAbility`, `RuleProvider`, `SchemaCatalog` and `CompilationUnit` are
  now `IDeclaresAbility`, `IRuleProvider`, `ISchemaCatalog` and
  `ICompilationUnit`. The syntax node interfaces keep theirs: `INode`,
  `IBooleanExpressionNode`, `IRuleEntryNode` and `ISchemaScopedNode`.

## 4.4.0 — 2026-10-21

### Added

- A rule template can be told the abilities its `@include` supplies: take a
  `RuleTemplateContext` as the first parameter and read `$context->abilities`.
  It comes from the include's `for` list, the ability block around it, or the
  include that expanded the template it sits in.
- `#[RuleTemplate(callOncePerAbility: true)]` calls a template once for each
  ability, each call's rules taking that ability alone, and
  `$context->ability()` returns which one. `ability()` throws for a template
  not declared `callOncePerAbility`, even when its include names one ability.
- Rule text a template or derived condition returns as a string may write the
  method's parameters as bindings, by name as declared or in snake case:
  `:parentRelation` or `:parent_relation`.
- A binding may stand for abilities wherever one is written, its value an
  ability name or a list of them: `if is_editor they can view, :editing`.
- A `can` that names only an ability may leave off its parentheses:
  `if can comment they can share`.
- `Build` is the entry point for building rules in code, with `Build::rule()`,
  `Build::condition()`, `Build::ruleSet()`, fluent `Build::can()` and
  `Build::check()` references, includes, every raw variant (`ifRaw()` to
  `orIfNotRaw()`) and `when()` branches.
- The `warrant()` and `warrant_file()` helpers return a `BoundSyntax`, rule text
  with its bindings, which `Warrant::parse()`, `WarrantSyntax::parse()` and a
  provider's `rules()` accept.
- Every syntax node carries a `location`: the source it was written in, where in
  that source, and what produced it (a rule provider, a schema's `rules()`, a
  template, a derived condition, or a file open in an editor). Errors point at the node that caused them,
  including inside a template's body.
- `$guard->expandedRuleSet()` returns an `ExpandedSyntax`, the validated and
  expanded rules every check compiles, each rule saying where it was written.

- When blocks: `when <condition> { ... } otherwise { ... }` says a condition once
  over the rules in its body, and its negation over the rules in its
  `otherwise`. Expansion joins the condition to each rule with `and`, so a block
  decides every check exactly as the rules written out in full. Both bodies are
  always braced, there is no `otherwise when`, and an unknown condition leaves
  both bodies without effect. `when` and `otherwise` are reserved words. The VS
  Code (0.13.0) and PhpStorm (0.8.0) extensions and the language server know
  them.

### Changed

- Rule text is handled in fixed stages: validate, put binding values in place,
  then expand. Only a validated `ValidSyntax` hands out nodes, so `->rule()`,
  `->scopedTo()` and the like validate the text first.
  `WarrantSyntax::validateWithoutSchemas()` checks text that names no schema.
- A row condition names its columns with `$c->column()`, which replaces
  `$c->row()`.
- `Warrant::parse()` takes rule text or a `BoundSyntax`; bindings are passed
  through `warrant()`: `Warrant::parse(warrant($text, ['team' => $team]))`.
- `theyCannotBecause()` takes a generic denial's message by name,
  `theyCannotBecause(message: '...')`, and throws a `LogicException` when called
  without one, so a lone ability is never read as a message.
- `rules()` on a rule provider and a schema is declared `mixed`.
- A rule names each ability once among what it grants and once among what it
  denies, and `*` stands alone: `they can view, view` and `they can *, view` are
  errors.
- A bound ability is validated: its value must be an ability name, or a
  non-empty list of them in an ability list, and is checked against the schema.
- A `with` map naming a key twice is rejected, and so is a row selector bound to
  `null`.

### Removed

- Positional `?` bindings. Every binding is named.
- `Warrant::validate()`. Use `WarrantSyntax::validate()`.
- `Warrant::rule()` and `Warrant::condition()`. Use `Build::rule()` and
  `Build::condition()`.
- `ExpandedRuleSet`, replaced by `ExpandedSyntax`.

### Docs

- Usage Examples pages; the tutorial is renamed Basic Tutorial and writes its
  rules in a `.warrant` file; the Core concepts section is gone.
- Rule text in the docs is highlighted as the VS Code and PhpStorm extensions
  highlight it.
- New sections on building rules through `Build`, abilities from bindings, each
  ability written once, template and derived condition parameters as bindings,
  and telling a template its abilities.
- A When blocks page under Rules, and when blocks in the grammar reference, the
  cheat sheet and the expansion steps.
