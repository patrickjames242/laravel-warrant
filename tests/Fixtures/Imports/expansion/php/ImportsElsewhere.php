<?php

declare(strict_types=1);

namespace Warrant\Tests\Fixtures\Imports\Expansion\Php;

use Warrant\DSL\Imports\WarrantImport;

/**
 * Writes an import in this file for a rule provider in another to answer with,
 * so its relative path is relative to this file's directory.
 */
final class ImportsElsewhere
{
    public static function teacher(): WarrantImport
    {
        return warrant_import('../teacher');
    }
}
