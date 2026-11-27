<?php

namespace Warrant\DSL\Parsing\Grammar\Prelude;

use Warrant\DSL\Lexing\TokenType;
use Warrant\DSL\Parsing\ASTNodes\IRuleEntryNode;
use Warrant\DSL\Parsing\Grammar\RuleEntries\ParseWhenBlock;
use Warrant\DSL\Parsing\Parsers\Parser;
use Warrant\DSL\Parsing\Parsers\TokensAhead;

/**
 * What a text writes before everything else: `@import`s, and `when` blocks
 * holding them, in any order. Empty when the text starts with anything else.
 *
 * A `when` block is the prelude's when the first token in its body is an
 * `@import`. Its bodies are read with imports allowed in them, and whatever else
 * they hold is read as well, for the validator to report.
 *
 * @extends Parser<list<IRuleEntryNode>>
 */
final class ParsePrelude extends Parser
{
    /**
     * Whether a `when` block of the prelude starts here: `when`, a condition,
     * and a `{` followed by `@import`. A condition holds no braces, so the first
     * `{` after the `when` opens its body.
     */
    public static function whenBlockAhead(TokensAhead $ahead): bool
    {
        if (! $ahead->nextIs(TokenType::WHEN)) {
            return false;
        }

        for ($distance = 1; ; $distance++) {
            $type = $ahead->peekAhead($distance)->type;

            if ($type === TokenType::LBRACE) {
                return $ahead->peekAhead($distance + 1)->type === TokenType::IMPORT_REF;
            }

            if ($type === TokenType::RBRACE || $type === TokenType::EOF) {
                return false;
            }
        }
    }

    /**
     * @return list<IRuleEntryNode>
     */
    protected function read(): array
    {
        $prelude = [];

        while (true) {
            $entry = $this->parse(ParseImport::class)
                ?? (self::whenBlockAhead($this->tokensAhead()) ? $this->parse(new ParseWhenBlock(inPrelude: true)) : null);

            if ($entry === null) {
                return $prelude;
            }

            $prelude[] = $entry->value;
        }
    }
}
