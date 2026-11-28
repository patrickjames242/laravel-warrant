<?php

declare(strict_types=1);

namespace Warrant\Tests\Fixtures\Imports\Expansion\Middleware;

use Warrant\DSL\Imports\IImportMiddleware;
use Warrant\DSL\Imports\ImportedFile;
use Warrant\DSL\Parsing\ASTNodes\WarrantSyntax;

/**
 * Guards every imported file with a condition no global schema declares.
 */
final class GuardsWithATypo implements IImportMiddleware
{
    public function handle(ImportedFile $file): WarrantSyntax
    {
        return $file->wrappedInWhen('is_admn');
    }
}
