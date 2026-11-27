<?php

namespace Warrant\DSL\Imports;

use InvalidArgumentException;
use Warrant\DSL\Parsing\DiagnosticCode;

/**
 * An import path that names no rule file, and why.
 */
final class UnresolvedImportException extends InvalidArgumentException
{
    public function __construct(public readonly DiagnosticCode $diagnosticCode, string $message)
    {
        parent::__construct($message);
    }
}
