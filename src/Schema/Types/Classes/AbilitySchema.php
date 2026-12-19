<?php

namespace Warrant\Schema\Types\Classes;

use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;
use Warrant\Facades\Warrant;
use Warrant\Guard\WarrantGuardForSchema;
use Warrant\Rules\RuleProviderContext;
use Warrant\Schema\Abilities\ReflectsAbilities;
use Warrant\Schema\Context\ReflectsRequiredContext;
use Warrant\Schema\Denials\WarrantDenialContext;
use Warrant\Schema\Denials\WarrantUngrantedContext;
use Warrant\Schema\Types\Interfaces\IAbilitySchema;
use Warrant\WarrantManager;

/**
 * What every schema checks are made against shares: abilities, the schema's own
 * rules, its context policy, and its denial messages.
 *
 * Nothing extends this directly. A schema extends {@see RowlessSchema},
 * {@see ModelSchema} or {@see QuerySchema}.
 */
abstract class AbilitySchema extends Schema implements IAbilitySchema
{
    use ReflectsAbilities;
    use ReflectsRequiredContext;

    /**
     * The guard for this schema and a user, the current one by default:
     * `DocumentSchema::guard($user)->can('publish', $document)`.
     */
    public static function guard(?Authenticatable $user = null): WarrantGuardForSchema
    {
        return Warrant::forSchema(static::class, $user);
    }

    /**
     * Builds this schema's guard. A schema whose guard carries checks of its own
     * overrides this to return a subclass of {@see WarrantGuardForSchema}, and
     * narrows {@see guard()}'s return type to that subclass:
     *
     * ```php
     * public function newGuard(string $schemaKey, Authenticatable $user, WarrantManager $manager): DocumentGuard
     * {
     *     return new DocumentGuard($this, $schemaKey, $user, $manager);
     * }
     *
     * public static function guard(?Authenticatable $user = null): DocumentGuard
     * {
     *     return parent::guard($user);
     * }
     * ```
     */
    public function newGuard(string $schemaKey, Authenticatable $user, WarrantManager $manager): WarrantGuardForSchema
    {
        return new WarrantGuardForSchema($this, $schemaKey, $user, $manager);
    }

    /**
     * This schema's own rules, merged ahead of whatever the global
     * {@see \Warrant\Rules\IRuleProvider} returns, and validated and compiled
     * exactly as its rules are. Called once per guard, which is fixed to one
     * schema and one user, so the rules may depend on the user:
     *
     * ```php
     * public function rules(RuleProviderContext $context): string
     * {
     *     return <<<'WARRANT'
     *         if is_super_admin they can *
     *         if is_suspended they cannot *
     *     WARRANT;
     * }
     * ```
     */
    public function rules(RuleProviderContext $context): mixed
    {
        return [];
    }

    /**
     * Override to source the context from the request, the tenant or the
     * container, so a check that takes no context still receives it:
     *
     * ```php
     * public function defaultContext(): array
     * {
     *     return ['workspace_id' => app('tenant')->id];
     * }
     * ```
     *
     * @return array<string, mixed>
     */
    public function defaultContext(): array
    {
        return [];
    }

    public function forbiddenDenialMessage(WarrantDenialContext $context): string|\Throwable|null
    {
        return null;
    }

    public function ungrantedDenialMessage(WarrantUngrantedContext $context): string|\Throwable|null
    {
        return null;
    }

    protected function verifyDeclarations(): void
    {
        parent::verifyDeclarations();

        $abilityNames = array_flip($this->abilityNames());

        /* An ability is a constant named by its value, so a `#[Constant]` of the
           same name would leave rule text naming two things at once. */
        foreach ($this->constants() as $constant) {
            if (isset($abilityNames[$constant->name])) {
                throw new InvalidArgumentException(sprintf(
                    'Schema [%s] declares constant [%s] and an ability of the same name; an ability is a constant '
                        .'named by its value, so a name may be only one of them.',
                    static::class,
                    $constant->name,
                ));
            }
        }
    }
}
