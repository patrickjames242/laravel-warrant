<?php

declare(strict_types=1);

namespace Warrant\Tests\Fixtures\Imports;

use Warrant\Schema\Conditions\Derived\DerivedCondition;
use Warrant\Schema\Conditions\Global\GlobalCondition;
use Warrant\Schema\Conditions\Global\GlobalConditionContext;
use Warrant\Schema\Types\Classes\GlobalSchema;

/**
 * The conditions a `when` around imports may name in the import tests.
 */
final class ImportGlobalsSchema extends GlobalSchema
{
    #[GlobalCondition]
    public function isAdmin(GlobalConditionContext $c, mixed $area = null): bool
    {
        return true;
    }

    #[GlobalCondition]
    public function isMember(GlobalConditionContext $c): bool
    {
        return true;
    }

    #[DerivedCondition]
    public function isStaffAdmin(): string
    {
        return 'is_admin and is_member';
    }
}
