<?php

namespace Warrant\DSL\Parsing\ASTNodes;

use Warrant\DSL\Parsing\Positions\SyntaxLocation;

/**
 * One `@import`: the path of the rule file, or directory of rule files, whose
 * `for` blocks the text brings in.
 *
 * An import is written only in a syntax's prelude ({@see WarrantSyntax::$prelude}),
 * on its own or in a `when` block there, whose condition every rule it brings in
 * takes. It is a rule entry so that such a block can hold it.
 *
 * The path is kept as written, quoted or not, or as the binding whose value
 * it is: which file it names depends on where the text it is in belongs,
 * which the text alone does not say.
 */
final readonly class ImportNode implements IRuleEntryNode
{
    /**
     * @param LiteralNode|BindingNode $path The path as written, with its string
     *   value, or a binding whose value is the path, until expansion puts the
     *   value in its place. A missing path is an empty string, placed where the
     *   path should be.
     */
    public function __construct(
        public LiteralNode|BindingNode $path,
        public SyntaxLocation $location,
    ) {}

    public function children(): array
    {
        return [$this->path];
    }
}
