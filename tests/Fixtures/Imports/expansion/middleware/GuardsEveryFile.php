<?php

declare(strict_types=1);

namespace Warrant\Tests\Fixtures\Imports\Expansion\Middleware;

use Warrant\DSL\Imports\IImportMiddleware;
use Warrant\DSL\Imports\ImportedFile;
use Warrant\DSL\Parsing\ASTNodes\WarrantSyntax;

/**
 * Guards the rules of every imported file with `is_teacher`.
 */
final class GuardsEveryFile implements IImportMiddleware
{
    public function handle(ImportedFile $file): WarrantSyntax
    {
        return $file->wrappedInWhen('is_teacher');
    }
}
