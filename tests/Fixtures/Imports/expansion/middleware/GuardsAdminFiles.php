<?php

declare(strict_types=1);

namespace Warrant\Tests\Fixtures\Imports\Expansion\Middleware;

use Warrant\DSL\Imports\IImportMiddleware;
use Warrant\DSL\Imports\ImportedFile;
use Warrant\DSL\Parsing\ASTNodes\WarrantSyntax;

/**
 * Guards the rules of every `.admin.warrant` file with `is_advisor`.
 */
final class GuardsAdminFiles implements IImportMiddleware
{
    public function handle(ImportedFile $file): WarrantSyntax
    {
        return str_ends_with($file->path, '.admin.warrant') ? $file->wrappedInWhen('is_advisor') : $file->syntax;
    }
}
