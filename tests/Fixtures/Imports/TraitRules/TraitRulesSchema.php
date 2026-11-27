<?php

declare(strict_types=1);

namespace Warrant\Tests\Fixtures\Imports\TraitRules;

/**
 * A class whose rules() comes from a trait in another file.
 */
final class TraitRulesSchema
{
    use WritesRulesText;
}
