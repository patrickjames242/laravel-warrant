<?php

namespace Warrant\DSL\Imports;

use Warrant\DSL\Parsing\ASTNodes\WarrantSyntax;

/**
 * What every rule file an `@import` brings in passes through before its rules
 * are taken: a middleware answers with the file's syntax as the importer is to
 * read it, changed or as it was. The ones the application uses are listed in
 * `config/warrant.php`, under `imports.middleware`, and run in that order.
 *
 * A middleware works on the parsed syntax, never on the text, so every node it
 * keeps still points into the file. To guard a file's rules with a condition,
 * {@see ImportedFile::wrappedInWhen()} answers with them under a `when`:
 *
 *     public function handle(ImportedFile $file): WarrantSyntax
 *     {
 *         return str_ends_with($file->path, '.admin.warrant')
 *             ? $file->wrappedInWhen('is_admin')
 *             : $file->syntax;
 *     }
 */
interface IImportMiddleware
{
    /**
     * The syntax $file is to be read as: its own, or one made from it. What it
     * answers with other than the file's own syntax is validated as the file is.
     */
    public function handle(ImportedFile $file): WarrantSyntax;
}
