<?php

namespace Warrant\DSL\Parsing\Grammar\Prelude;

use Warrant\DSL\Lexing\TokenType;
use Warrant\DSL\Parsing\ASTNodes\LiteralNode;
use Warrant\DSL\Parsing\Parsers\Parser;
use Warrant\DSL\Parsing\Parsers\TokensAhead;

/**
 * The path an `@import` names: a quoted string, or the unquoted path the lexer
 * reads whole after `@import`. Either is the path's text as its value.
 *
 * @extends Parser<LiteralNode>
 */
final class ParseImportPath extends Parser
{
    protected static function startsHere(TokensAhead $ahead): bool
    {
        return $ahead->nextIs(TokenType::STRING) || $ahead->nextIs(TokenType::IMPORT_PATH);
    }

    protected function read(): LiteralNode
    {
        return new LiteralNode($this->advance()->value, $this->locationEndingHere());
    }
}
