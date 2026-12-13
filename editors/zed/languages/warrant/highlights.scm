; Highlight queries for the Warrant rule DSL.
;
; Capture names are Zed's theme vocabulary; the scope *intent* mirrors
; editors/vscode/syntaxes/warrant.tmLanguage.json so that a rule looks the same
; in Zed as it does in VS Code and PhpStorm. Two places deliberately do better
; than the TextMate grammar can, because a real parse tree knows more than a
; regex: a `@context` key is a property rather than falling through to the
; bare-identifier rule, and a bare constant in an argument is a constant rather
; than a condition's name.

; -- keywords ----------------------------------------------------------------

[
  "if"
  "when"
  "otherwise"
  "they"
  "can"
  "cannot"
  "because"
  "for"
  "with"
  "as"
  "its"
  "their"
  "any"
  "all"
  "of"
  "and"
  "or"
  "not"
  "check"
  "@include"
] @keyword

; -- names -------------------------------------------------------------------

; A schema, both as a block header and as a cross-schema handle.
(schema_header
  schema: (identifier) @type)

(handle
  schema: (identifier) @type)

; A row relation after `its` or a user relation after `their`, which stands
; where a schema name would.
(handle
  relation: (identifier) @type)

; The frame name `as` gives a handle's rows, coloured as the `@column`s that
; refer to it are.
(handle
  alias: (identifier) @type)

; Condition names, and the ability named inside `can(...)`.
(condition
  name: (identifier) @function)

(can_expression
  ability: (identifier) @function)

; The rule template an `@include` expands.
(include
  template: (identifier) @function)

; Abilities granted or denied by a can/cannot clause.
(ability
  (identifier) @function)

(ability
  (wildcard) @operator)

; Schema constants: bare in an argument, or `<schema>.<name>` anywhere.
(constant
  schema: (identifier) @type)

(constant
  name: (identifier) @constant)

; Keys: `with` map entries, `@context` keys, and `@column` column names.
(with_entry
  key: (identifier) @property)

(context_ref
  key: (identifier) @property)

; A column, and the frame before it when one names its rows.
(column_ref
  alias: (identifier) @type)

(column_ref
  column: (identifier) @property)

; -- bindings and references -------------------------------------------------

; The `@`-prefixed markers are language built-ins, not user-chosen names.
[
  "@context"
  "@column"
  "@sql"
] @variable.special

; Parse-time bindings: `:name`.
(named_binding) @variable.special

; -- literals ----------------------------------------------------------------

(string) @string

(escape_sequence) @string.escape

(integer) @number

(float) @number

(boolean) @boolean

(null) @constant

(comment) @comment

; -- punctuation -------------------------------------------------------------

"=" @operator

[
  ","
  "."
] @punctuation.delimiter

[
  "("
  ")"
  "{"
  "}"
] @punctuation.bracket
