<?php

declare(strict_types=1);

namespace Warrant\Tests\Fixtures\Imports\TraitRules;

/**
 * Gives {@see TraitRulesSchema} its rules(), so the text it answers with
 * belongs to this file.
 */
trait WritesRulesText
{
    public function rules(): string
    {
        return '@import ./roles/editor';
    }
}
