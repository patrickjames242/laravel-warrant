<?php

namespace Warrant\DSL\Lexing;

enum TokenType
{
    // Keywords / rule structure.
    case IF;
    case THEY;
    case CAN;
    case CANNOT;
    case BECAUSE; // denial message: they cannot <abilities> because '<message>'
    case CHECK; // cross-schema condition builtin: check(<predicate> for <handle>)
    case FOR;  // cross-schema handle: can(<ability> for <handle>)
    case WITH; // cross-schema context map: ... with <key> = <value>
    case AS;   // cross-schema handle alias: ... for <handle> as <alias>
    case ITS;  // row relation handle: ... for its <relation>
    case ANY;  // quantifier: ... for any of <handle>
    case ALL;  // quantifier: ... for all of <handle>
    case OF;   // after a quantifier: any of / all of
    case WHEN; // when block: when <condition> { ... }
    case OTHERWISE; // the block after a when block's: } otherwise { ... }

    // Boolean operators.
    case AND;
    case OR;
    case NOT;

    // Punctuation.
    case LPAREN;
    case RPAREN;
    case LBRACE; // `{` opens a `for <schema> { ... }` rule-set block
    case RBRACE; // `}` closes a rule-set block
    case COMMA;
    case STAR;   // wildcard ability `*`
    case EQUALS; // `=` in a cross-schema `with` map
    case DOT;    // `.` separating a frame name from a column in `@column <name>.<column>`

    // Bindings.
    case NAMED_BINDING;  // :name
    case CONTEXT_REF;    // @context (followed by the key identifier)
    case COLUMN_REF;     // @column (followed by `<schema> . <column>`)
    case SQL_REF;        // @sql (followed by a quoted string literal)

    // Directives.
    case INCLUDE_REF;    // @include (followed by the rule template's name)
    case IMPORT_REF;     // @import (followed by a path, quoted or not)

    // Names and literals.
    case IDENTIFIER; // condition or ability name
    case STRING;
    case IMPORT_PATH; // an unquoted path after @import, to the end of its line
    case INT;
    case FLOAT;
    case BOOL;
    case NULL;

    case COMMENT; // `# ...` to the end of the line; the parser drops these

    case ERROR; // text a tolerant scan could not read; see Lexer::scan()

    case EOF;
}
