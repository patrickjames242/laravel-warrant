<?php

namespace Warrant\DSL\Parsing\Grammar\RuleEntries;

use Warrant\DSL\Lexing\TokenType;
use Warrant\DSL\Parsing\DiagnosticCode;
use Warrant\DSL\Parsing\Parsers\TokensAhead;

/**
 * What the tokens ahead say about rule entries: whether one starts here,
 * whether a can/cannot clause has just ended, whether the entries end here, and where
 * reading can go on after a mistake among them. Used by parsers of the grammar,
 * which supply the token helpers these read with.
 */
trait LooksAheadAtRuleEntries
{
    /**
     * Whether a rule entry starts here: the entries' own starts, so this agrees
     * with what {@see ParseRuleEntry} reads.
     */
    private function ruleEntryAhead(): bool
    {
        return ParseRuleEntry::startsHere($this->tokensAhead());
    }

    /**
     * Whether the rule entries of a body end here: at the `}` that closes it,
     * the `for` or `{` of a block after it, or the end of the input. Whatever
     * reads the body says whether that end is the right one.
     *
     * @param TokensAhead $ahead The tokens from where the next entry would start.
     */
    private static function ruleEntriesEndHere(TokensAhead $ahead): bool
    {
        return $ahead->nextIs(TokenType::RBRACE)
            || $ahead->nextIs(TokenType::LBRACE)
            || $ahead->nextIs(TokenType::FOR)
            || $ahead->nextIs(TokenType::EOF);
    }

    /**
     * Whether reading can go on here after a token between rule entries that
     * starts none: where the entries end, or where an `if` rule, an `@include`,
     * an `@import` (reported as out of place), an ability block or a when block
     * starts. A rule of bare can/cannot clauses is not one,
     * because a `they` after such a token most often goes on with the rule
     * before it, as in `if a(1)) they can view`, and is skipped with the token
     * rather than read as a rule that grants to everyone.
     *
     * @param TokensAhead $ahead The tokens from where the parse has skipped to.
     */
    private static function ruleEntriesResumeHere(TokensAhead $ahead): bool
    {
        return self::ruleEntriesEndHere($ahead)
            || $ahead->nextIs(TokenType::IF)
            || $ahead->nextIs(TokenType::INCLUDE_REF)
            || $ahead->nextIs(TokenType::IMPORT_REF)
            || $ahead->nextIs(TokenType::WHEN)
            || $ahead->nextIs(TokenType::CAN, TokenType::THEY);
    }

    /**
     * Whether the next token follows a finished `they can` / `they cannot`
     * clause: the start of another can/cannot clause or entry, a `because`, a `for`
     * header, or the end of the input. In rules with no `for` header, a can/cannot
     * clause leaves out its abilities exactly when one of these follows its
     * keyword, so a reserved word written as an ability is reported as one
     * rather than as an ability-less can/cannot clause followed by a stray token.
     */
    private function canOrCannotClauseEndAhead(): bool
    {
        return $this->ruleEntryAhead()
            || $this->check(TokenType::BECAUSE)
            || $this->check(TokenType::FOR)
            || $this->check(TokenType::EOF);
    }

    /**
     * Report an ability list sitting where a rule or a condition should start.
     * That is the block header written without its `can they`, and neither
     * "expected end of input" nor an expression error would name the mistake.
     */
    private function assertNoAbilityListWithoutCanThey(): void
    {
        if (($this->check(TokenType::IDENTIFIER) || $this->check(TokenType::STAR) || $this->check(TokenType::NAMED_BINDING))
            && in_array($this->peekAhead()->type, [TokenType::LBRACE, TokenType::COMMA], true)) {
            $this->report($this->errorAtCurrent(
                DiagnosticCode::AbilityListWithoutCanThey,
                'An ability block header is written `can they <ability>, ... { ... }`.'
            ));
        }
    }
}
