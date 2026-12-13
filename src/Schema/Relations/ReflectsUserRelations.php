<?php

namespace Warrant\Schema\Relations;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Warrant\DSL\Lexing\Lexer;
use Warrant\Schema\Conditions\Derived\DerivedCondition;
use Warrant\Schema\Conditions\Global\GlobalCondition;
use Warrant\Schema\Conditions\Row\RowCondition;
use Warrant\Schema\RuleTemplates\RuleTemplate;

/**
 * Implements {@see IProvidesUserRelations} over the schema's methods marked with
 * a {@see UserRelation} attribute, read once per class.
 */
trait ReflectsUserRelations
{
    /**
     * @var array<class-string, array<string, UserRelationDefinition>>
     */
    private static array $userRelationMethods = [];

    public function userRelations(): array
    {
        return array_values(self::userRelationMethods());
    }

    public function userRelation(string $key): ?UserRelationDefinition
    {
        return self::userRelationMethods()[$key] ?? null;
    }

    /**
     * A relation names rows rather than deciding anything, so it answers with the
     * query it constrained: never a bool, and never null for unknown.
     */
    public function invokeUserRelation(UserRelationDefinition $relation, UserRelationContext $c): QueryBuilder
    {
        $result = $this->{$relation->methodName}($c);

        if ($result instanceof EloquentBuilder) {
            $result = $result->toBase();
        }

        if (! $result instanceof QueryBuilder) {
            throw new InvalidArgumentException(sprintf(
                'User relation [%s] on schema [%s] must return the query it constrained; it returned a [%s].',
                $relation->key,
                static::class,
                get_debug_type($result),
            ));
        }

        return $result;
    }

    /**
     * @return array<string, UserRelationDefinition>
     */
    private static function userRelationMethods(): array
    {
        return self::$userRelationMethods[static::class] ??= self::readUserRelationMethods();
    }

    /**
     * @return array<string, UserRelationDefinition>
     */
    private static function readUserRelationMethods(): array
    {
        $relations = [];

        foreach ((new ReflectionClass(static::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $attributes = $method->getAttributes(UserRelation::class, ReflectionAttribute::IS_INSTANCEOF);

            if ($method->isStatic() || $attributes === []) {
                continue;
            }

            self::refuseOtherConstructsOn($method);
            self::assertTakesOnlyTheUserRelationContext($method);

            $declared = self::declaredUserRelation($method, $attributes);
            $key = $declared->key ?? Str::snake($method->getName());

            if (Lexer::isReservedWord($key)) {
                throw new InvalidArgumentException(sprintf(
                    '%s [%s::%s] is named [%s], which rule text reads as a keyword or a literal. '
                        .'Rename the method, or give the relation a key with #[%s(..., key: \'...\')].',
                    'User relation',
                    static::class,
                    $method->getName(),
                    $key,
                    class_basename($declared),
                ));
            }

            if (isset($relations[$key])) {
                throw new InvalidArgumentException(sprintf(
                    'Schema [%s] declares user relation [%s] more than once.',
                    static::class,
                    $key,
                ));
            }

            $relations[$key] = new UserRelationDefinition($key, $method->getName(), $declared->schema, $declared instanceof UserRelationToMany);
        }

        return $relations;
    }

    /**
     * A user relation names rows; a condition answers about a row or a user, a
     * row relation starts from a row, and a template answers with rule text. A
     * method wearing two of these has no single meaning to pick.
     */
    private static function refuseOtherConstructsOn(ReflectionMethod $method): void
    {
        $others = [
            RowCondition::class => 'a condition',
            GlobalCondition::class => 'a condition',
            DerivedCondition::class => 'a condition',
            RowRelation::class => 'a row relation',
            RuleTemplate::class => 'a rule template',
        ];

        foreach ($others as $attribute => $construct) {
            if ($method->getAttributes($attribute, ReflectionAttribute::IS_INSTANCEOF) !== []) {
                throw new InvalidArgumentException(sprintf(
                    'Method [%s::%s] cannot be both a user relation and %s.',
                    static::class,
                    $method->getName(),
                    $construct,
                ));
            }
        }
    }

    /**
     * The relation $attributes declare on $method. Which attribute declares it
     * says how many rows it reaches, so one that says neither, such as the
     * UserRelation base, is refused, and so is a method declaring two.
     *
     * @param list<ReflectionAttribute<UserRelation>> $attributes
     */
    private static function declaredUserRelation(ReflectionMethod $method, array $attributes): UserRelation
    {
        if (count($attributes) > 1) {
            throw new InvalidArgumentException(sprintf(
                'Method [%s::%s] declares more than one user relation.',
                static::class,
                $method->getName(),
            ));
        }

        $name = $attributes[0]->getName();

        if ($name !== UserRelationToOne::class && $name !== UserRelationToMany::class) {
            throw new InvalidArgumentException(sprintf(
                'Method [%s::%s] is marked #[%s], which does not say how many rows it reaches; '
                    .'use #[UserRelationToOne] or #[UserRelationToMany].',
                static::class,
                $method->getName(),
                class_basename($name),
            ));
        }

        return $attributes[0]->newInstance();
    }

    private static function assertTakesOnlyTheUserRelationContext(ReflectionMethod $method): void
    {
        $parameters = $method->getParameters();
        $firstType = ($parameters[0] ?? null)?->getType();

        if (count($parameters) === 1 && $firstType instanceof ReflectionNamedType && $firstType->getName() === UserRelationContext::class) {
            return;
        }

        throw new InvalidArgumentException(sprintf(
            'User relation [%s::%s] must take exactly one parameter, a [%s].',
            static::class,
            $method->getName(),
            UserRelationContext::class,
        ));
    }
}
