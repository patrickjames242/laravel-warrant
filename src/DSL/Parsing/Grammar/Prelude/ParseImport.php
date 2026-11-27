<?php

namespace Warrant\DSL\Parsing\Grammar\Prelude;

use Warrant\DSL\Lexing\TokenType;
use Warrant\DSL\Parsing\ASTNodes\ImportNode;
use Warrant\DSL\Parsing\ASTNodes\LiteralNode;
use Warrant\DSL\Parsing\DiagnosticCode;
use Warrant\DSL\Parsing\Parsers\Parser;
use Warrant\DSL\Parsing\Parsers\TokensAhead;

/**
 * One `@import` and the path after it, quoted or not.
 *
 * A missing path is reported at the `@import`. A tolerant parse keeps the
 * import, with an empty path placed where the path should be.
 *
 * @extends Parser<ImportNode>
 */
final class ParseImport extends Parser
{
    protected static function startsHere(TokensAhead $ahead): bool
    {
        return $ahead->nextIs(TokenType::IMPORT_REF);
    }

    protected function read(): ImportNode
    {
        $import = $this->advance(); // consume '@import'
        $path = $this->parse(ParseImportPath::class)?->value;

        if ($path === null) {
            $this->report($this->errorAt(
                DiagnosticCode::ImportPathMissing,
                "Expected a path after '@import', such as `@import ./roles/editor`.",
                $import,
            ));

            $path = new LiteralNode('', $this->emptyLocationHere());
        }

        return new ImportNode($path, $this->locationEndingHere());
    }
}
