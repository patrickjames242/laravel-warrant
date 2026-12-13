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

/**
 * Implements {@see IProvidesRowRelations} over the schema's methods marked with
 * a {@see RowRelation} attribute, read once per class.
 */
trait ReflectsRowRelations
{
    /**
     * @var array<class-string, array<string, RowRelationDefinition>>
     */
    private static array $rowRelationMethods = [];

    public function rowRelations(): array
    {
        return array_values(self::rowRelationMethods());
    }

    public function rowRelation(string $key): ?RowRelationDefinition
    {
        return self::rowRelationMethods()[$key] ?? null;
    }

    /**
     * A relation names rows rather than deciding anything, so it answers with the
     * query it constrained: never a bool, and never null for unknown.
     */
    public function invokeRowRelation(RowRelationDefinition $relation, RowRelationContext $c): QueryBuilder
    {
        $result = $this->{$relation->methodName}($c);

        if ($result instanceof EloquentBuilder) {
            $result = $result->toBase();
        }

        if (! $result instanceof QueryBuilder) {
            throw new InvalidArgumentException(sprintf(
                'Row relation [%s] on schema [%s] must return the query it constrained; it returned a [%s].',
                $relation->key,
                static::class,
                get_debug_type($result),
            ));
        }

        return $result;
    }

    /**
     * @return array<string, RowRelationDefinition>
     */
    private static function rowRelationMethods(): array
    {
        return self::$rowRelationMethods[static::class] ??= self::readRowRelationMethods();
    }

    /**
     * @return array<string, RowRelationDefinition>
     */
    private static function readRowRelationMethods(): array
    {
        $relations = [];

        foreach ((new ReflectionClass(static::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $attributes = $method->getAttributes(RowRelation::class, ReflectionAttribute::IS_INSTANCEOF);

            if ($method->isStatic() || $attributes === []) {
                continue;
            }

            self::assertTakesOnlyTheContext($method);

            $declared = self::declaredRowRelation($method, $attributes);
            $key = $declared->key ?? Str::snake($method->getName());

            if (Lexer::isReservedWord($key)) {
                throw new InvalidArgumentException(sprintf(
                    '%s [%s::%s] is named [%s], which rule text reads as a keyword or a literal. '
                        .'Rename the method, or give the relation a key with #[%s(..., key: \'...\')].',
                    'Row relation',
                    static::class,
                    $method->getName(),
                    $key,
                    class_basename($declared),
                ));
            }

            if (isset($relations[$key])) {
                throw new InvalidArgumentException(sprintf(
                    'Schema [%s] declares row relation [%s] more than once.',
                    static::class,
                    $key,
                ));
            }

            $relations[$key] = new RowRelationDefinition($key, $method->getName(), $declared->schema, $declared instanceof RowRelationToMany);
        }

        return $relations;
    }

    /**
     * The relation $attributes declare on $method. Which attribute declares it
     * says how many rows it reaches, so one that says neither, such as the
     * RowRelation base, is refused, and so is a method declaring two.
     *
     * @param list<ReflectionAttribute<RowRelation>> $attributes
     */
    private static function declaredRowRelation(ReflectionMethod $method, array $attributes): RowRelation
    {
        if (count($attributes) > 1) {
            throw new InvalidArgumentException(sprintf(
                'Method [%s::%s] declares more than one row relation.',
                static::class,
                $method->getName(),
            ));
        }

        $name = $attributes[0]->getName();

        if ($name !== RowRelationToOne::class && $name !== RowRelationToMany::class) {
            throw new InvalidArgumentException(sprintf(
                'Method [%s::%s] is marked #[%s], which does not say how many rows it reaches; '
                    .'use #[RowRelationToOne] or #[RowRelationToMany].',
                static::class,
                $method->getName(),
                class_basename($name),
            ));
        }

        return $attributes[0]->newInstance();
    }

    private static function assertTakesOnlyTheContext(ReflectionMethod $method): void
    {
        $parameters = $method->getParameters();
        $firstType = ($parameters[0] ?? null)?->getType();

        if (count($parameters) === 1 && $firstType instanceof ReflectionNamedType && $firstType->getName() === RowRelationContext::class) {
            return;
        }

        throw new InvalidArgumentException(sprintf(
            'Row relation [%s::%s] must take exactly one parameter, a [%s].',
            static::class,
            $method->getName(),
            RowRelationContext::class,
        ));
    }
}
