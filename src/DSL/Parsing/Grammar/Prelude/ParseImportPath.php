<?php

namespace Warrant\DSL\Parsing\Grammar\Prelude;

use Warrant\DSL\Lexing\TokenType;
use Warrant\DSL\Parsing\ASTNodes\BindingNode;
use Warrant\DSL\Parsing\ASTNodes\LiteralNode;
use Warrant\DSL\Parsing\Parsers\Parser;
use Warrant\DSL\Parsing\Parsers\TokensAhead;

/**
 * The path an `@import` names: a quoted string, or the unquoted path the lexer
 * reads whole after `@import`, either with the path's text as its value; or a
 * `:name` binding, whose value is the path.
 *
 * @extends Parser<LiteralNode|BindingNode>
 */
final class ParseImportPath extends Parser
{
    protected static function startsHere(TokensAhead $ahead): bool
    {
        return $ahead->nextIs(TokenType::STRING)
            || $ahead->nextIs(TokenType::IMPORT_PATH)
            || $ahead->nextIs(TokenType::NAMED_BINDING);
    }

    protected function read(): LiteralNode|BindingNode
    {
        $token = $this->advance();

        return $token->type === TokenType::NAMED_BINDING
            ? new BindingNode($token->value, $this->locationEndingHere())
            : new LiteralNode($token->value, $this->locationEndingHere());
    }
}
