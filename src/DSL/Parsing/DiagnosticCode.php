<?php

namespace Warrant\DSL\Parsing;

/**
 * Which kind of mistake a {@see Diagnostic} is about. Its message says what is
 * wrong in words for a person, and changes with the details; the code stays the
 * same for every mistake of the kind, so an editor can act on it, as a quick fix
 * does. Each value is a stable name for the kind, which an editor is handed.
 */
enum DiagnosticCode: string
{
    // -- lexical: text that is not a token ------------------------------------

    /** A character no token starts with, as `~`. */
    case UnexpectedCharacter = 'unexpected-character';

    /** A `:` with no binding name after it. */
    case MissingBindingName = 'missing-binding-name';

    /** An `@` with no word after it, or a word other than context, column, sql or include. */
    case UnknownReference = 'unknown-reference';

    /** An escape inside a string other than `\'`, `\"` and `\\`. */
    case InvalidEscape = 'invalid-escape';

    /** A string with no closing quote. */
    case UnterminatedString = 'unterminated-string';

    /** A number missing a digit, as `-` or `1.` with nothing after. */
    case MalformedNumber = 'malformed-number';

    // -- syntax: tokens that do not fit the grammar ---------------------------

    /** A token where none of its kind can be, as text after the end of a rule set. */
    case UnexpectedToken = 'unexpected-token';

    /** A bracket or keyword the grammar needs and the text leaves out, as a closing `)`. */
    case MissingToken = 'missing-token';

    /** A reserved word, as `if` or `they`, written where a name is needed. */
    case ReservedWordAsName = 'reserved-word-as-name';

    /** A name the grammar needs and the text leaves out: a schema, ability, template, context key or alias. */
    case MissingName = 'missing-name';

    /** A condition the grammar needs and the text leaves out, as after `if` or `and`. */
    case MissingCondition = 'missing-condition';

    /** An argument the grammar needs and the text leaves out, or one written wrong, as `@context` with no key. */
    case MissingArgument = 'missing-argument';

    /** A `because` with no denial message after it. */
    case MissingDenialMessage = 'missing-denial-message';

    /** A rule with no `they can ...` or `they cannot ...` clause, or a `they` with neither after it. */
    case MissingCanOrCannotClause = 'missing-can-or-cannot-clause';

    /** A key written twice in one `with` map. */
    case DuplicateContextKey = 'duplicate-context-key';

    /** An ability block header written without its `can they`, as `view, edit { ... }`. */
    case AbilityListWithoutCanThey = 'ability-list-without-can-they';

    /** A `{ ... }` block with no `for <schema>` header, where a rule set needs one. */
    case BlockWithoutHeader = 'block-without-header';

    /** A rule set beside another without braces, where every one of several needs them. */
    case UnbracedBlockBesideAnother = 'unbraced-block-beside-another';

    /** Rules with no `for` header followed by a `for` block. */
    case RulesBeforeBlock = 'rules-before-block';

    /** `otherwise when`, a chained branch, where `otherwise` takes a braced body. */
    case OtherwiseWhen = 'otherwise-when';

    /** An `@import` with no path after it. */
    case ImportPathMissing = 'import-path-missing';

    /** An `@import` after a rule or `for` block, where only the prelude may hold one. */
    case ImportOutsidePrelude = 'import-outside-prelude';

    // -- bindings and the values given for them -----------------------------

    /** A binding with no value given for it. */
    case MissingBindingValue = 'missing-binding-value';

    /** A value given for no binding in the text. */
    case UnusedBinding = 'unused-binding';

    /** A value that cannot stand where its binding is, as a number for an `@sql` body. */
    case InvalidBindingValue = 'invalid-binding-value';

    // -- the language: rules the grammar reads but the language forbids --------

    /** An ability block header that names no ability. */
    case AbilityBlockNamesNone = 'ability-block-names-none';

    /** An ability block inside another. */
    case AbilityBlockInsideBlock = 'ability-block-inside-block';

    /** A when block, or its `otherwise`, with nothing in its body. */
    case WhenBlockEmpty = 'when-block-empty';

    /** A can/cannot clause or @include inside an ability block that names abilities, which the header names already. */
    case AbilitiesNamedInsideBlock = 'abilities-named-inside-block';

    /** A can/cannot clause or @include outside an ability block that names no ability. */
    case AbilitiesUnnamedOutsideBlock = 'abilities-unnamed-outside-block';

    /** Rules with no `for` header of which some name their abilities and some do not. */
    case AbilityNamingDisagrees = 'ability-naming-disagrees';

    /** A can/cannot clause, @include or ability block naming abilities in rules that must leave them to the @include placing them. */
    case AbilitiesNamedWhereGeneric = 'abilities-named-where-generic';

    /** A denial message after `they can`, where it could never be shown. */
    case MessageOnCanClause = 'message-on-can-clause';

    /** A denial message that is not text, as a `@context` reference. */
    case MessageNotText = 'message-not-text';

    /** An ability or a binding written twice in one ability list, or among one rule's `can` or `cannot` clauses. */
    case DuplicateAbility = 'duplicate-ability';

    /** `*` written beside another ability or a binding in one ability list. */
    case StarBesideAbilities = 'star-beside-abilities';

    // -- the schema: names and shapes the schema does not have ---------------

    /** A schema name no schema is registered under. */
    case UnknownSchema = 'unknown-schema';

    /** An ability the schema does not declare. */
    case UnknownAbility = 'unknown-ability';

    /** A condition the schema does not declare. */
    case UnknownCondition = 'unknown-condition';

    /** A rule template the schema does not declare, named by an `@include`. */
    case UnknownTemplate = 'unknown-template';

    /** A constant no schema the name is looked up in declares. */
    case UnknownConstant = 'unknown-constant';

    /** A constant whose value cannot stand where it is written, as a number for an `@sql` body. */
    case InvalidConstantValue = 'invalid-constant-value';

    /** A row relation the schema the rule is for does not declare, named after `its`. */
    case UnknownRelation = 'unknown-relation';

    /** A row relation whose `schema:` is not a registered schema. */
    case RelationTargetUnregistered = 'relation-target-unregistered';

    /** Fewer arguments than a condition, a rule template, or a schema's row key, needs. */
    case TooFewArguments = 'too-few-arguments';

    /** A condition or template given more arguments than it has parameters for. */
    case TooManyArguments = 'too-many-arguments';

    /** A `@column` reference naming a frame that is not in scope where it is written. */
    case ColumnNotInScope = 'column-not-in-scope';

    /** An `as` alias on a reference that selects no row for it to name. */
    case AliasWithoutRow = 'alias-without-row';

    /** An `any of` or `all of` on a reference that selects no rows for it to count. */
    case QuantifierWithoutRow = 'quantifier-without-row';

    /** A row selector on a reference to a schema that has no rows. */
    case RowTargetOnRowlessSchema = 'row-target-on-rowless-schema';

    /** A row selector whose value is null. */
    case NullRowTarget = 'null-row-target';

    /** A `with` map on a `can(...)` that crosses to no other schema. */
    case ContextMapWithoutSchema = 'context-map-without-schema';

    /** A constant inside a check(...) predicate, which asks the target nothing. */
    case ConstantInCheckPredicate = 'constant-in-check-predicate';

    /** A check(...) written inside another check(...) predicate. */
    case NestedCheck = 'nested-check';

    /** A can(... for ...) written inside a check(...) predicate. */
    case SchemaCanInCheck = 'schema-can-in-check';

    /** A `for` header in a template's or derived condition's answer naming a schema other than its own. */
    case HeaderNamesAnotherSchema = 'header-names-another-schema';

    /** A `for` header in a global schema's template or derived condition, which no header can name. */
    case HeaderInGlobalAnswer = 'header-in-global-answer';

    /** A condition or rule template a global schema declares that a global listed before it declares too. */
    case DuplicateGlobalName = 'duplicate-global-name';

    // -- imports: where one may stand, and a path that names no rule file -------

    /** An `@import` in text that answers for a rule template, a derived condition or a raw condition, which bring in no rule file. */
    case ImportNotAllowedHere = 'import-not-allowed-here';

    /** An `@import` before a condition, which holds no rules for it to bring in beside. */
    case ImportBeforeExpression = 'import-before-expression';

    /** A rule written in a `when` block of the prelude, which holds only imports. */
    case ImportMixedWithRules = 'import-mixed-with-rules';

    /** Rules with no `for` header, or a bare condition, in a `.warrant` file, which holds only imports and `for` blocks. */
    case HeaderlessFile = 'headerless-file';

    /** A binding in a rule file an `@import` brought in, which nothing passes a value. */
    case BindingInImportedFile = 'binding-in-imported-file';

    /** A condition a schema declares under the name of the global schema's condition a `when` around imports names. */
    case GlobalConditionShadowed = 'global-condition-shadowed';

    /** An import path written with a `\` separator or a Windows drive, which reads only on one kind of machine. */
    case ImportPathNotPortable = 'import-path-not-portable';

    /** A relative import path in text that belongs to no file, so it has nothing to be relative to. */
    case RelativeImportWithoutFile = 'relative-import-without-file';

    /** An import path that is neither relative nor from the base path, and matches no alias. */
    case UnknownImportAlias = 'unknown-import-alias';

    /** An import path that names no rule file and no directory. */
    case ImportPathUnresolved = 'import-path-unresolved';

    /** An import path naming a directory the directory importer finds no rule file in. */
    case ImportDirectoryWithoutIndex = 'import-directory-without-index';

    /** A rule the schema cannot accept for a reason none of the kinds above names, as one its own code gives. */
    case InvalidRule = 'invalid-rule';
}
