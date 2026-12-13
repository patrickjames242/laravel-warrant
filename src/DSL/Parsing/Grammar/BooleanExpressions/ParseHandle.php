<?php

namespace Warrant\DSL\Parsing\Grammar\BooleanExpressions;

use Warrant\DSL\Lexing\TokenType;
use Warrant\DSL\Parsing\ASTNodes\IHandleNode;
use Warrant\DSL\Parsing\ASTNodes\Quantifier;
use Warrant\DSL\Parsing\ASTNodes\RowRelationHandleNode;
use Warrant\DSL\Parsing\ASTNodes\SchemaHandleNode;
use Warrant\DSL\Parsing\ASTNodes\UserRelationHandleNode;
use Warrant\DSL\Parsing\Grammar\Arguments\ParseArguments;
use Warrant\DSL\Parsing\Grammar\ReportsMissingSyntax;
use Warrant\DSL\Parsing\Parsers\Parser;
use Warrant\DSL\Parsing\Positions\SyntaxLocation;

/**
 * The handle after `for` in `can(...)` and `check(...)`: `its <relation>`,
 * `their <relation>`, or a schema name with an optional row selector
 * `schema(<arg>, …)`. A schema handle without a row selector is unbound: it
 * selects no rows.
 *
 * The selector's arguments are bound positionally to the target schema's row
 * key, as a condition's arguments are bound to its parameters, and are read
 * the same way, so `schema()` is an empty list rather than a syntax error. How
 * many the target's key requires is not knowable here, so arity is left to
 * {@see \Warrant\DSL\Validation\SyntaxValidator}, along with whether the schema
 * or relation exists.
 *
 * Any of them may follow a quantifier, `any of` or `all of`, which the handle's
 * location covers. Whether the handle selects rows for it to count is left to
 * the validator, as an alias is.
 *
 * The `as <alias>` that may follow is read by {@see ParseHandleAlias}, so the
 * handle's location covers the handle alone.
 *
 * @extends Parser<IHandleNode>
 */
final class ParseHandle extends Parser
{
    use ReportsMissingSyntax;

    protected function read(): IHandleNode
    {
        [$quantifier, $quantifierLocation] = $this->quantifier();

        if ($this->check(TokenType::ITS)) {
            $this->advance(); // consume 'its'

            return new RowRelationHandleNode($this->nameOrMissing("a relation name after 'its'"), $quantifier, $this->locationEndingHere(), $quantifierLocation);
        }

        if ($this->check(TokenType::THEIR)) {
            $this->advance(); // consume 'their'

            return new UserRelationHandleNode($this->nameOrMissing("a relation name after 'their'"), $quantifier, $this->locationEndingHere(), $quantifierLocation);
        }

        $schemaKey = $this->nameOrMissing('a schema name');
        $boundKey = $this->parse(new ParseArguments('the row selector'));

        return new SchemaHandleNode($schemaKey, $boundKey !== null, $boundKey?->value ?? [], $quantifier, $this->locationEndingHere());
    }

    /**
     * The `any of` or `all of` the handle starts with, and where it was written,
     * or two nulls when it starts with neither.
     *
     * @return array{0: Quantifier|null, 1: SyntaxLocation|null}
     */
    private function quantifier(): array
    {
        $quantifier = match (true) {
            $this->check(TokenType::ANY) => Quantifier::Any,
            $this->check(TokenType::ALL) => Quantifier::All,
            default => null,
        };

        if ($quantifier === null) {
            return [null, null];
        }

        $word = $this->advance()->lexeme;
        $this->expectOrAssume(TokenType::OF, "Expected 'of' after '{$word}'.");

        return [$quantifier, $this->locationEndingHere()];
    }
}
