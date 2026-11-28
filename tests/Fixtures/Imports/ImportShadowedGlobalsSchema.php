<?php

declare(strict_types=1);

namespace Warrant\Tests\Fixtures\Imports;

use Warrant\Schema\Conditions\Global\GlobalCondition;
use Warrant\Schema\Conditions\Global\GlobalConditionContext;
use Warrant\Schema\Types\Classes\GlobalSchema;

/**
 * Declares a global condition under a name the test schema declares too, which a
 * `when` around imports may not name for that schema.
 */
final class ImportShadowedGlobalsSchema extends GlobalSchema
{
    #[GlobalCondition]
    public function isTeacher(GlobalConditionContext $c): bool
    {
        return true;
    }
}
