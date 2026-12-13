<?php

namespace Warrant\Schema\Types\Interfaces;

use Warrant\Schema\Conditions\Derived\IProvidesDerivedConditions;
use Warrant\Schema\Conditions\Global\IProvidesGlobalConditions;
use Warrant\Schema\Constants\IProvidesConstants;
use Warrant\Schema\Relations\IProvidesUserRelations;
use Warrant\Schema\RuleTemplates\IProvidesRuleTemplates;

/**
 * What every schema has: rule templates, constants, the conditions that need no
 * row, and the user relations, which start from the user rather than a row.
 */
interface ISchema extends IProvidesRuleTemplates, IProvidesConstants, IProvidesGlobalConditions, IProvidesDerivedConditions, IProvidesUserRelations
{
}
