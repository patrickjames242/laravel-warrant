package com.warrant.phpstorm

import com.intellij.psi.tree.IElementType

/** A lexer token belonging to the Warrant language. */
class WarrantTokenType(debugName: String) : IElementType(debugName, WarrantLanguage)

/**
 * The token vocabulary the lexer emits. Kept intentionally coarse — grouped by
 * *color*, not by grammar role — because highlighting is all this needs, with
 * one exception: each bracket has an opening and a closing type, since
 * [WarrantBraceMatcher] pairs them.
 * Whitespace and invalid input use the platform's own token types
 * (`TokenType.WHITE_SPACE` / `TokenType.BAD_CHARACTER`).
 *
 * Source of truth for the underlying rules: src/DSL/Lexing/Lexer.php.
 */
object WarrantTokenTypes {
    @JvmField val KEYWORD = WarrantTokenType("WARRANT_KEYWORD")            // if they can cannot because check and or not for with as its any all of when otherwise @include @import
    @JvmField val CONSTANT = WarrantTokenType("WARRANT_CONSTANT")         // true false null
    @JvmField val IDENTIFIER = WarrantTokenType("WARRANT_IDENTIFIER")     // ability / condition / schema names
    @JvmField val STRING = WarrantTokenType("WARRANT_STRING")            // '...', and an unquoted @import path
    @JvmField val NUMBER = WarrantTokenType("WARRANT_NUMBER")            // 42, -3.5
    @JvmField val COMMENT = WarrantTokenType("WARRANT_COMMENT")          // # ...
    @JvmField val CONTEXT_REF = WarrantTokenType("WARRANT_CONTEXT_REF")  // @context
    @JvmField val COLUMN_REF = WarrantTokenType("WARRANT_COLUMN_REF")    // @column
    @JvmField val SQL_REF = WarrantTokenType("WARRANT_SQL_REF")          // @sql
    @JvmField val NAMED_BINDING = WarrantTokenType("WARRANT_NAMED_BINDING") // :name
    @JvmField val OPERATOR = WarrantTokenType("WARRANT_OPERATOR")        // ! * =
    @JvmField val LPAREN = WarrantTokenType("WARRANT_LPAREN")            // (
    @JvmField val RPAREN = WarrantTokenType("WARRANT_RPAREN")            // )
    @JvmField val LBRACE = WarrantTokenType("WARRANT_LBRACE")            // {
    @JvmField val RBRACE = WarrantTokenType("WARRANT_RBRACE")            // }
    @JvmField val COMMA = WarrantTokenType("WARRANT_COMMA")              // ,
    @JvmField val DOT = WarrantTokenType("WARRANT_DOT")                  // . in @column <name>.<column> and <schema>.<constant>
}
