<?php

namespace Warrant\Schema\Types\Interfaces;

use Illuminate\Contracts\Auth\Authenticatable;
use Warrant\Guard\WarrantGuardForSchema;
use Warrant\Schema\Abilities\IProvidesAbilities;
use Warrant\Schema\Context\IProvidesContext;
use Warrant\Schema\Denials\IProvidesDenialMessages;
use Warrant\Schema\Rules\IProvidesRules;
use Warrant\WarrantManager;

/**
 * A schema checks are made against: it declares abilities, the rules about them,
 * a context policy, and what to say when a check is denied.
 */
interface IAbilitySchema extends ISchema, IProvidesAbilities, IProvidesRules, IProvidesContext, IProvidesDenialMessages
{
    /**
     * Builds this schema's guard for $user, registered under $schemaKey. Every guard
     * for the schema comes from here, whichever way it is reached.
     */
    public function newGuard(string $schemaKey, Authenticatable $user, WarrantManager $manager): WarrantGuardForSchema;
}
