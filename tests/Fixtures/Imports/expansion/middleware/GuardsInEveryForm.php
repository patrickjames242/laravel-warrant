<?php

declare(strict_types=1);

namespace Warrant\Tests\Fixtures\Imports\Expansion\Middleware;

use Closure;
use Warrant\DSL\Imports\IImportMiddleware;
use Warrant\DSL\Imports\ImportedFile;
use Warrant\DSL\Parsing\ASTNodes\WarrantSyntax;

/**
 * Guards every imported file with whatever condition the test hands it, in
 * any form wrappedInWhen() takes.
 */
final class GuardsInEveryForm implements IImportMiddleware
{
    /** @var Closure(): mixed|null What makes the condition. */
    public static ?Closure $condition = null;

    public function handle(ImportedFile $file): WarrantSyntax
    {
        return $file->wrappedInWhen((self::$condition)());
    }
}
