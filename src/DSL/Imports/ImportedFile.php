<?php

namespace Warrant\DSL\Imports;

use InvalidArgumentException;
use Warrant\Builders\CrossSchemaCanBuilder;
use Warrant\Builders\CrossSchemaCheckBuilder;
use Warrant\Builders\WarrantConditionBuilder;
use Warrant\DSL\Parsing\ASTNodes\IBooleanExpressionNode;
use Warrant\DSL\Parsing\ASTNodes\ImportNode;
use Warrant\DSL\Parsing\ASTNodes\RuleSetNode;
use Warrant\DSL\Parsing\ASTNodes\WarrantSyntax;
use Warrant\DSL\Parsing\ASTNodes\WhenBlockNode;
use Warrant\DSL\Parsing\BoundSyntax;
use Warrant\DSL\Parsing\Positions\SyntaxLocation;
use Warrant\DSL\Parsing\SyntaxProducer;
use Warrant\DSL\Parsing\SyntaxSource;
use Warrant\DSL\Parsing\WarrantParser;

/**
 * A rule file an `@import` brought in, as an {@see IImportMiddleware} is handed
 * it: where it is, how the import wrote it, the schema whose rules are being
 * expanded, and its syntax as the middleware before this one left it.
 */
final readonly class ImportedFile
{
    /**
     * @param string $path The file's real path.
     * @param string $pathWrittenAs The path as the import wrote it.
     * @param string $schemaKey The schema whose rules are being expanded; the
     *   file's blocks for any other are left out after every middleware has run.
     * @param ImportNode $importedBy The import that brought the file in.
     * @param WarrantSyntax $syntax The file's syntax: its prelude and its `for`
     *   blocks.
     * @param class-string<IImportMiddleware> $middleware The middleware handed it.
     */
    public function __construct(
        public string $path,
        public string $pathWrittenAs,
        public string $schemaKey,
        public ImportNode $importedBy,
        public WarrantSyntax $syntax,
        private string $middleware,
    ) {
    }

    /**
     * The file's syntax with every rule it holds under `when <$condition>`: each
     * `for` block's entries in a `when` block of their own, and its prelude in
     * one too, so the rules of the files it imports take the condition as well.
     * A block with no entries is left as it is.
     *
     * The condition may be written as text, with or without bindings, built
     * with a condition builder, a `can(...)` or `check(...)` builder, or be a
     * node. Its producer is this middleware, unless a node's source already has
     * one, so a mistake in it says so.
     */
    public function wrappedInWhen(
        string|BoundSyntax|IBooleanExpressionNode|WarrantConditionBuilder|CrossSchemaCanBuilder|CrossSchemaCheckBuilder $condition,
    ): WarrantSyntax {
        $producer = SyntaxProducer::importMiddleware($this->schemaKey, $this->middleware, $this->path);
        $guard = $this->conditionNode($condition, $producer);

        /* The blocks are this middleware's, whatever made the condition, so a
           block says which middleware built it. */
        $at = SyntaxLocation::builtIn(new SyntaxSource(null, $producer));

        $children = array_map(
            static fn ($child) => $child instanceof RuleSetNode && $child->entries !== []
                ? new RuleSetNode($child->schemaKey, [new WhenBlockNode($guard, $child->entries, null, $at)], $child->location)
                : $child,
            $this->syntax->children,
        );

        $prelude = $this->syntax->prelude === [] ? [] : [new WhenBlockNode($guard, $this->syntax->prelude, null, $at)];

        return new WarrantSyntax($children, $this->syntax->source, $prelude);
    }

    /**
     * $condition as a node, made in a source whose producer is $producer: text
     * parsed, a builder resolved, or a node as it is, which takes $producer when
     * its source has none.
     */
    private function conditionNode(
        string|BoundSyntax|IBooleanExpressionNode|WarrantConditionBuilder|CrossSchemaCanBuilder|CrossSchemaCheckBuilder $condition,
        SyntaxProducer $producer,
    ): IBooleanExpressionNode {
        if (is_string($condition) || $condition instanceof BoundSyntax) {
            $parsed = WarrantParser::parse($condition, $producer);

            return $parsed->isExpression() ? $parsed->children[0] : throw new InvalidArgumentException(sprintf(
                '%s wraps the file in [%s], which is not a condition.',
                $producer->describe(),
                is_string($condition) ? $condition : $condition->syntax,
            ));
        }

        if ($condition instanceof IBooleanExpressionNode) {
            if ($condition->location->source->producer() === null) {
                $condition->location->source->setProducer($producer);
            }

            return $condition;
        }

        $source = new SyntaxSource(null, $producer);

        if ($condition instanceof WarrantConditionBuilder) {
            return $condition->buildConditions($source) ?? throw new InvalidArgumentException(sprintf(
                '%s wraps the file in a condition builder with no terms, which would hold for every row.',
                $producer->describe(),
            ));
        }

        return $condition->toNode($source);
    }
}
