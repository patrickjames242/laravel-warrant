<?php

use Warrant\DSL\Imports\WarrantImport;
use Warrant\DSL\Parsing\BoundSyntax;

if (! function_exists('warrant')) {
    /**
     * Rule text with the values for its placeholders, as a schema's `rules()`, the
     * rule provider, a rule template or a derived condition may answer with.
     * `Warrant::parse()` reads one into a tree.
     *
     *     return warrant('if in_team(:team) they can view', ['team' => $team]);
     *
     * Where it is called is kept, so an error in the text can point at the line
     * of PHP that wrote it, wherever that is.
     *
     * @param array<string, mixed> $bindings Values for `:name` placeholders, by name.
     */
    function warrant(string $syntax, array $bindings = []): BoundSyntax
    {
        $call = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0];

        return new BoundSyntax($syntax, $bindings, calledInFile: $call['file'] ?? null, calledOnLine: $call['line'] ?? null);
    }
}

if (! function_exists('warrant_file')) {
    /**
     * The rule text in a file, with the values for its placeholders: the
     * `.warrant` extension may be left off. `Warrant::parseFile()` reads one
     * into a tree.
     *
     *     return warrant_file(resource_path('warrant/timesheets'));
     *
     * @param array<string, mixed> $bindings Values for `:name` placeholders, by name.
     */
    function warrant_file(string $path, array $bindings = []): BoundSyntax
    {
        return BoundSyntax::fromFile($path, $bindings);
    }
}

if (! function_exists('warrant_import')) {
    /**
     * An `@import` written in PHP, as a schema's `rules()` or the rule provider
     * may answer with: the path is written as `@import` writes one, and a
     * relative path is relative to the file this is called in.
     *
     *     return warrant_import('./rules/documents');
     *     return [warrant_import('/resources/rules/roles'), warrant('if is_owner they can view')];
     *
     * A path names a rule file by where it is, never as a filesystem path; read a
     * file at a filesystem path, or one that needs values, with warrant_file().
     */
    function warrant_import(string $path): WarrantImport
    {
        $call = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0];

        return new WarrantImport($path, $call['file'] ?? '', $call['line'] ?? 0);
    }
}
