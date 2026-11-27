<?php

namespace Warrant\DSL\Imports;

/**
 * An import written in PHP, as `warrant_import()` makes one: the path as
 * written, and the place it was written, which a relative path is relative to.
 *
 * A schema's `rules()` and the rule provider may answer with one, alone or in a
 * list beside other rules. It is then an `@import` like any other: the files it
 * names bring in their rules for the schema, under the same checks.
 *
 * It holds a path and no rule text, so it holds no bindings either: a file
 * that needs values is read with `warrant_file()`.
 */
final readonly class WarrantImport
{
    /**
     * @param string $path The path, as an `@import` writes one.
     * @param string $calledInFile The PHP file `warrant_import()` was called in.
     * @param int $calledOnLine The line of that call.
     */
    public function __construct(
        public string $path,
        public string $calledInFile,
        public int $calledOnLine,
    ) {
    }
}
