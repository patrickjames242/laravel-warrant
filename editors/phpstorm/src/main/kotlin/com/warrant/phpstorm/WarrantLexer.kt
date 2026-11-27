package com.warrant.phpstorm

import com.intellij.lexer.LexerBase
import com.intellij.psi.TokenType
import com.intellij.psi.tree.IElementType

/**
 * Hand-written lexer for the Warrant DSL. It mirrors the token rules of
 * src/RuleSyntaxTree/Parsing/Lexer.php, with three differences required of an
 * editor lexer (see the plugin notes):
 *
 *   1. It never throws. Unrecognised input becomes [TokenType.BAD_CHARACTER].
 *   2. It accounts for every character — whitespace and `#` comments are emitted
 *      as tokens, not skipped.
 *   3. It is stateless (getState == 0 always), so the platform can restart it at
 *      any token boundary for incremental re-lexing.
 *
 * If you later prefer a generated lexer, this can be swapped for a JFlex
 * FlexAdapter without touching anything else.
 */
class WarrantLexer : LexerBase() {

    private var buffer: CharSequence = ""
    private var endOffset: Int = 0
    private var tokenStart: Int = 0
    private var tokenEnd: Int = 0
    private var tokenType: IElementType? = null

    override fun start(buffer: CharSequence, startOffset: Int, endOffset: Int, initialState: Int) {
        this.buffer = buffer
        this.endOffset = endOffset
        this.tokenStart = startOffset
        this.tokenEnd = startOffset
        locateToken()
    }

    override fun getState(): Int = 0
    override fun getTokenType(): IElementType? = tokenType
    override fun getTokenStart(): Int = tokenStart
    override fun getTokenEnd(): Int = tokenEnd
    override fun getBufferSequence(): CharSequence = buffer
    override fun getBufferEnd(): Int = endOffset

    override fun advance() {
        tokenStart = tokenEnd
        locateToken()
    }

    /** Scan a single token starting at [tokenStart]; set [tokenEnd] and [tokenType]. */
    private fun locateToken() {
        val pos = tokenStart
        if (pos >= endOffset) {
            tokenType = null
            tokenEnd = pos
            return
        }

        val c = buffer[pos]
        when {
            c.isWhitespace() -> {
                tokenEnd = consumeWhile(pos) { it.isWhitespace() }
                tokenType = TokenType.WHITE_SPACE
            }
            c == '#' -> {
                tokenEnd = consumeWhile(pos) { it != '\n' }
                tokenType = WarrantTokenTypes.COMMENT
            }
            c != '\'' && c != '"' && c != ':' && followsImport(pos) -> scanImportPath(pos)
            c == '\'' || c == '"' -> scanString(pos)
            c == '@' -> {
                // The value references @context / @column / @sql, and the directives
                // @include and @import. Tolerant of any @word: Lexer.php accepts
                // exactly those five and rejects the rest, but for colouring we take
                // the @word and pick the token by which one it is (default: context).
                //
                // @include and @import colour as keywords rather than as references
                // because that is what they are — directives standing where a rule
                // stands, not values standing where an argument stands.
                tokenEnd = consumeWhile(pos + 1) { isIdentPart(it) }
                tokenType = when (buffer.subSequence(pos, tokenEnd).toString()) {
                    "@column" -> WarrantTokenTypes.COLUMN_REF
                    "@sql" -> WarrantTokenTypes.SQL_REF
                    "@include", "@import" -> WarrantTokenTypes.KEYWORD
                    else -> WarrantTokenTypes.CONTEXT_REF
                }
            }
            c == ':' -> {
                if (pos + 1 < endOffset && isIdentStart(buffer[pos + 1])) {
                    tokenEnd = consumeWhile(pos + 1) { isIdentPart(it) }
                    tokenType = WarrantTokenTypes.NAMED_BINDING
                } else {
                    tokenEnd = pos + 1
                    tokenType = TokenType.BAD_CHARACTER
                }
            }
            isDigit(c) -> scanNumber(pos)
            c == '-' && pos + 1 < endOffset && isDigit(buffer[pos + 1]) -> scanNumber(pos)
            isIdentStart(c) -> scanWord(pos)
            c == '(' -> single(pos, WarrantTokenTypes.LPAREN)
            c == ')' -> single(pos, WarrantTokenTypes.RPAREN)
            c == '{' -> single(pos, WarrantTokenTypes.LBRACE)
            c == '}' -> single(pos, WarrantTokenTypes.RBRACE)
            c == ',' -> single(pos, WarrantTokenTypes.COMMA)
            c == '.' -> single(pos, WarrantTokenTypes.DOT)
            c == '*' || c == '=' -> single(pos, WarrantTokenTypes.OPERATOR)
            else -> single(pos, TokenType.BAD_CHARACTER)
        }
    }

    /**
     * Whether [pos] starts an unquoted import path: it follows `@import` and the
     * spaces after it on the same line. The lexer is stateless, so it looks back
     * at the text rather than remembering the `@import` it read, and reads a path
     * whole wherever the platform restarts it.
     */
    private fun followsImport(pos: Int): Boolean {
        var i = pos - 1
        while (i >= 0 && (buffer[i] == ' ' || buffer[i] == '\t')) i--
        val directive = "@import"
        return i < pos - 1 && i + 1 >= directive.length &&
            buffer.subSequence(i + 1 - directive.length, i + 1).toString() == directive
    }

    /**
     * An unquoted import path, as Lexer.php reads one: everything up to the end
     * of its line, a `}` or a `#`, less the spaces before that. A path holds
     * characters that mean something else everywhere else, so it is read whole,
     * and coloured as a string.
     */
    private fun scanImportPath(pos: Int) {
        val run = consumeWhile(pos) { it != '\n' && it != '\r' && it != '}' && it != '#' }
        var end = run
        while (end > pos && (buffer[end - 1] == ' ' || buffer[end - 1] == '\t')) end--
        tokenEnd = end
        tokenType = WarrantTokenTypes.STRING
    }

    private fun single(pos: Int, type: IElementType) {
        tokenEnd = pos + 1
        tokenType = type
    }

    private fun scanWord(pos: Int) {
        val end = consumeWhile(pos) { isIdentPart(it) }
        val text = buffer.subSequence(pos, end).toString()
        tokenEnd = end
        tokenType = when {
            KEYWORDS.contains(text) -> WarrantTokenTypes.KEYWORD
            CONSTANTS.contains(text) -> WarrantTokenTypes.CONSTANT
            else -> WarrantTokenTypes.IDENTIFIER
        }
    }

    private fun scanNumber(pos: Int) {
        var i = pos
        if (buffer[i] == '-') i++
        while (i < endOffset && isDigit(buffer[i])) i++
        if (i + 1 < endOffset && buffer[i] == '.' && isDigit(buffer[i + 1])) {
            i++ // consume '.'
            while (i < endOffset && isDigit(buffer[i])) i++
        }
        tokenEnd = i
        tokenType = WarrantTokenTypes.NUMBER
    }

    /**
     * A string literal, as Lexer.php reads one: it may run across lines up to its
     * closing quote, and one that is never closed ends at its first line break,
     * so the text after that line break is read as rules again.
     */
    private fun scanString(pos: Int) {
        val quote = buffer[pos]
        var firstLineBreak = -1
        var i = pos + 1 // skip opening quote

        while (i < endOffset) {
            val c = buffer[i]
            if (c == '\\') {
                // An escaped character, \' or \" or \\, is part of the string.
                if (i + 1 < endOffset && buffer[i + 1] == '\n' && firstLineBreak < 0) firstLineBreak = i + 1
                i += 2
                continue
            }
            if (c == '\n' && firstLineBreak < 0) firstLineBreak = i
            if (c == quote) {
                tokenEnd = i + 1
                tokenType = WarrantTokenTypes.STRING
                return
            }
            i++
        }

        tokenEnd = if (firstLineBreak >= 0) firstLineBreak else endOffset
        tokenType = WarrantTokenTypes.STRING
    }

    private inline fun consumeWhile(start: Int, pred: (Char) -> Boolean): Int {
        var i = start
        while (i < endOffset && pred(buffer[i])) i++
        return i
    }

    private fun isDigit(c: Char): Boolean = c in '0'..'9'

    private fun isIdentStart(c: Char): Boolean =
        c in 'a'..'z' || c in 'A'..'Z' || c == '_'

    // Matches Lexer::isIdentifierPart — letters, digits, underscore and dashes.
    private fun isIdentPart(c: Char): Boolean =
        isIdentStart(c) || isDigit(c) || c == '-'

    companion object {
        // Mirror of Lexer::KEYWORDS. Keep in sync with the PHP lexer.
        private val KEYWORDS = setOf(
            "if", "they", "can", "cannot", "because",
            "check", "and", "or", "not", "for", "with", "as", "its", "any", "all", "of",
            "when", "otherwise",
        )
        private val CONSTANTS = setOf("true", "false", "null")
    }
}
