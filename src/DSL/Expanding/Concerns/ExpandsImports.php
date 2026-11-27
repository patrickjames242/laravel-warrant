<?php

namespace Warrant\DSL\Expanding\Concerns;

use LogicException;
use Warrant\DSL\Expanding\ExpansionTrail;
use Warrant\DSL\Imports\ImportedFile;
use Warrant\DSL\Parsing\ASTNodes\BindingNode;
use Warrant\DSL\Parsing\ASTNodes\ImportNode;
use Warrant\DSL\Parsing\ASTNodes\RuleNode;
use Warrant\DSL\Parsing\ASTNodes\ValidSyntax;
use Warrant\DSL\Parsing\BoundSyntax;
use Warrant\DSL\Parsing\SyntaxProducer;
use Warrant\DSL\Parsing\WarrantParser;
use Warrant\DSL\Validation\ValidationInput;
use Warrant\Schema\Types\Interfaces\ISchema;

/**
 * How {@see \Warrant\DSL\Expanding\Expander} expands an `@import`: the rules
 * of the files it names take its place.
 *
 * @internal
 */
trait ExpandsImports
{
    /**
     * @var array<string, true> Each rule file imported in this expansion, keyed
     *   with the `when` branches it was imported under ({@see importKey()}).
     */
    private array $importedFiles = [];

    /**
     * Start an expansion with no file imported but the rule files among
     * $syntaxes, which are handed over whole, so a cycle of imports back to one
     * ends there.
     */
    private function startImports(ValidSyntax ...$syntaxes): void
    {
        $this->importedFiles = [];

        foreach ($syntaxes as $syntax) {
            $path = $syntax->source->bound?->path;

            if ($path !== null) {
                $this->markImported(realpath($path) ?: $path, []);
            }
        }
    }

    /**
     * The rules of the files $import names, for $schemaKey, as though each
     * file's prelude and its blocks for $schemaKey were written where the import
     * is: under the `when` branches around it, ahead of what follows it. Blocks
     * for any other schema are left out, wherever the import is written, a
     * schema's own `rules()` included: a rule file is shared, and each schema
     * that imports it takes its own blocks from it.
     *
     * Each file is read, parsed and validated afresh, as the file $import
     * imported, so a mistake in it names the chain of imports that reached it.
     * It then passes through each import middleware in turn, and what they
     * answer with, when it is not the file as read, is validated as the file is.
     * A file already imported under the same `when` branches in this expansion
     * is skipped, so a cycle of imports ends with each file in it imported once.
     *
     * @return list<RuleNode>
     */
    private function expandImport(ImportNode $import, ISchema $schema, string $schemaKey, ExpansionTrail $trail): array
    {
        $imports = $this->imports
            ?? throw new LogicException('Rules with an @import are expanded only with an import resolver to find its files.');

        $rules = [];

        $path = $import->path instanceof BindingNode ? $import->path->value() : $import->path->value;

        foreach ($imports->resolve($path, $import->location->source->file()) as $file) {
            if ($this->isImported($file, $trail->whenBranches)) {
                continue;
            }

            $this->markImported($file, $trail->whenBranches);

            $producer = SyntaxProducer::import($schemaKey, $file, $import);
            $input = new ValidationInput($this->catalog, imports: $imports);
            $read = self::validateAnswer($producer, fn (): ValidSyntax => ValidSyntax::of(
                WarrantParser::parse(BoundSyntax::fromFile($file), $producer),
                $input,
            ));

            $syntax = $read;

            foreach ($imports->middleware() as $middleware) {
                $syntax = $middleware->handle(new ImportedFile($file, $path, $schemaKey, $import, $syntax, $middleware::class));
            }

            $valid = $syntax === $read ? $read : self::validateAnswer($producer, fn (): ValidSyntax => ValidSyntax::of($syntax, $input));

            array_push($rules, ...$this->expandEntries(
                $this->eachWithBindingsAndConstantsReplaced([...$valid->prelude, ...$valid->entriesFor($schemaKey)], $schemaKey),
                $schema,
                $schemaKey,
                $trail,
            ));
        }

        return $rules;
    }

    /**
     * Whether $file has been imported in this expansion under $whenBranches.
     *
     * @param array<string, true> $whenBranches
     */
    private function isImported(string $file, array $whenBranches): bool
    {
        return isset($this->importedFiles[self::importKey($file, $whenBranches)]);
    }

    /**
     * Record $file as imported in this expansion under $whenBranches.
     *
     * @param array<string, true> $whenBranches
     */
    private function markImported(string $file, array $whenBranches): void
    {
        $this->importedFiles[self::importKey($file, $whenBranches)] = true;
    }

    /**
     * The key of $file imported under $whenBranches: the same for the same
     * branches in any order, since a condition said twice is said once.
     *
     * @param array<string, true> $whenBranches
     */
    private static function importKey(string $file, array $whenBranches): string
    {
        ksort($whenBranches);

        return $file."\0".implode("\0", array_keys($whenBranches));
    }
}
