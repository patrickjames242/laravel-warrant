<?php

namespace Warrant\DSL\Parsing\Grammar\Prelude;

use Warrant\DSL\Lexing\TokenType;
use Warrant\DSL\Parsing\DiagnosticCode;

/**
 * Reporting an `@import` written after the prelude, where a rule or a `for`
 * block stands. Used by parsers of the grammar, which supply the token helpers
 * this reads with.
 */
trait ReportsImportOutsidePrelude
{
    /**
     * Report the `@import` here, when there is one, and read past it: a strict
     * parse throws, and a tolerant one notes it and drops the import, so what
     * follows is read as it would be without it.
     *
     * @return bool Whether an `@import` was here.
     */
    private function skippedImportOutsidePrelude(): bool
    {
        if (! $this->check(TokenType::IMPORT_REF)) {
            return false;
        }

        $this->report($this->errorAtCurrent(
            DiagnosticCode::ImportOutsidePrelude,
            'An @import comes before every rule and `for` block, at the top of the text.',
        ));

        $this->parse(ParseImport::class);

        return true;
    }
}
