<?php

namespace Warrant\LanguageServer\Vocabulary;

use Closure;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionMethod;
use Throwable;
use Warrant\Schema\Abilities\AbilityDefinition;
use Warrant\Schema\Abilities\IDeclaresAbility;
use Warrant\Schema\Conditions\ConditionDefinition;
use Warrant\Schema\Conditions\ConditionKind;
use Warrant\Schema\Constants\Constant;
use Warrant\Schema\Constants\ConstantDefinition;
use Warrant\Schema\Constants\ConstantName;
use Warrant\Schema\RuleTemplates\RuleTemplateDefinition;
use Warrant\Schema\Abilities\IProvidesAbilities;
use Warrant\Schema\Context\IProvidesContext;
use Warrant\Schema\Relations\IProvidesRowRelations;
use Warrant\Schema\Relations\RowRelationDefinition;
use Warrant\Schema\Relations\UserRelationDefinition;
use Warrant\Schema\Types\Interfaces\IGlobalSchema;
use Warrant\Schema\Types\Interfaces\IModelSchema;
use Warrant\Schema\Types\Interfaces\IRowSchema;
use Warrant\Schema\Types\Interfaces\ISchema;

/**
 * Reads a project's schemas from the running application, by reflection, as the
 * schemas read themselves.
 *
 * This is the exact reading: inheritance, traits, computed constants and the
 * project's own ability attributes all resolve as they do at run time. It runs
 * the project's code, so it is only ever done in a child process of the server
 * ({@see ApplicationVocabularyProcess}), whose output the server reads as JSON:
 * a broken application, or one that exits, takes only the child with it.
 */
final class ApplicationSchemaReader
{
    /** Marks the start of the JSON in the child's output, after anything booting printed. */
    public const BEGIN = '--- warrant-vocabulary ---';

    /**
     * Boot the Laravel application at $root and write its schemas to standard
     * output as JSON, after {@see BEGIN}. An application that cannot boot is
     * written as `{"error": "..."}`.
     *
     * @param string $root Absolute path of the project.
     */
    public static function dump(string $root): int
    {
        try {
            $app = require $root.'/bootstrap/app.php';
            $app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

            $schemas = [];

            foreach ((array) $app['config']->get('warrant.schemas', []) as $key => $className) {
                if (is_string($key) && is_string($className) && is_subclass_of($className, ISchema::class)) {
                    try {
                        $schemas[$key] = self::describe($className);
                    } catch (Throwable) {
                        // A schema that cannot describe itself is left to the reading from source.
                    }
                }
            }

            /* Only a class that is a global schema is written as one, so every
               global the index holds is one. */
            $globals = [];

            foreach ((array) $app['config']->get('warrant.global', []) as $className) {
                if (is_string($className) && is_subclass_of($className, IGlobalSchema::class)) {
                    try {
                        $globals[] = self::describe($className);
                    } catch (Throwable) {
                        // A global that cannot describe itself is left to the reading from source.
                    }
                }
            }

            $output = ['schemas' => $schemas, 'global' => $globals];
            $status = 0;
        } catch (Throwable $error) {
            $output = ['error' => $error->getMessage()];
            $status = 1;
        }

        fwrite(STDOUT, "\n".self::BEGIN."\n".self::json($output)."\n");

        return $status;
    }

    /**
     * $output as the JSON {@see dump()} writes. A whole float keeps its `.0`, so
     * `2.0` reads back as a float and not the integer 2.
     *
     * @param array<string, mixed> $output What the dump describes.
     */
    private static function json(array $output): string
    {
        return (string) json_encode($output, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * The index the JSON {@see dump()} wrote describes.
     *
     * @param array<string, mixed> $data The decoded JSON's `schemas`.
     * @param list<mixed> $globals The decoded JSON's `global`.
     */
    public static function indexFrom(array $data, array $globals = []): VocabularyIndex
    {
        $schemas = [];

        foreach ($data as $key => $schema) {
            if (is_array($schema)) {
                $schemas[(string) $key] = self::indexedSchema((string) $key, $schema);
            }
        }

        return new VocabularyIndex($schemas, array_values(array_map(
            static fn (array $schema): IndexedSchema => self::indexedSchema(null, $schema),
            array_filter($globals, 'is_array'),
        )));
    }

    /**
     * The schema one entry of the JSON describes.
     *
     * @param string|null $key The key it is registered under; null for a global.
     * @param array<string, mixed> $schema The entry.
     */
    private static function indexedSchema(?string $key, array $schema): IndexedSchema
    {
        $declarations = static function (string $kind, Closure $definition) use ($schema): array {
            $read = [];

            foreach ((array) ($schema[$kind] ?? []) as $item) {
                $read[(string) $item['name']] = new Declaration(
                    (string) $item['name'],
                    $definition($item),
                    $item['file'] ?? null,
                    $item['line'] ?? null,
                    $item['description'] ?? null,
                    array_values((array) ($item['parameters'] ?? [])),
                    $item['member'] ?? null,
                );
            }

            return $read;
        };

        return new IndexedSchema(
            $key,
            (string) $schema['class'],
            $schema['file'] ?? null,
            $schema['line'] ?? null,
            $schema['description'] ?? null,
            (bool) $schema['hasRows'],
            isset($schema['model']) ? (string) $schema['model'] : null,
            (int) $schema['keyArgumentCount'],
            $declarations('abilities', static fn (array $item): AbilityDefinition => new AbilityDefinition($item['name'], array_values((array) $item['requiredContext']))),
            $declarations('conditions', static fn (array $item): ConditionDefinition => new ConditionDefinition(
                $item['name'],
                $item['method'],
                constant(ConditionKind::class.'::'.$item['kind']),
                (int) $item['requiredArgumentCount'],
                isset($item['maxArgumentCount']) ? (int) $item['maxArgumentCount'] : null,
            )),
            $declarations('templates', static fn (array $item): RuleTemplateDefinition => new RuleTemplateDefinition(
                $item['name'],
                $item['method'],
                (int) $item['requiredArgumentCount'],
                (bool) ($item['takesContext'] ?? false),
                (bool) ($item['callOncePerAbility'] ?? false),
                isset($item['maxArgumentCount']) ? (int) $item['maxArgumentCount'] : null,
            )),
            array_values((array) ($schema['requiredContextKeys'] ?? [])),
            $declarations('rowRelations', static fn (array $item): RowRelationDefinition => new RowRelationDefinition(
                $item['name'],
                $item['method'],
                $item['schema'],
                (bool) $item['toMany'],
            )),
            $declarations('constants', static fn (array $item): ConstantDefinition => new ConstantDefinition(
                $item['name'],
                $item['value'] ?? null,
                (bool) $item['valueIsKnown'],
            )),
            $declarations('userRelations', static fn (array $item): UserRelationDefinition => new UserRelationDefinition(
                $item['name'],
                $item['method'],
                $item['schema'],
                (bool) $item['toMany'],
            )),
        );
    }

    /**
     * What {@see dump()} writes for one schema.
     *
     * @param class-string<ISchema> $className Its class.
     * @return array<string, mixed>
     */
    private static function describe(string $className): array
    {
        $class = new ReflectionClass($className);
        $schema = new $className;

        return [
            'class' => $className,
            'file' => $class->getFileName() ?: null,
            'line' => $class->getStartLine() ?: null,
            'description' => StaticSchemaScanner::summary($class->getDocComment() ?: null),
            'hasRows' => $schema instanceof IRowSchema,
            'model' => $schema instanceof IModelSchema ? $schema::model() : null,
            'keyArgumentCount' => $schema instanceof IRowSchema ? $schema->rowMatcher()->requiredArgumentCount : 0,
            'abilities' => array_map(
                static fn (AbilityDefinition $ability): array => [
                    'name' => $ability->name,
                    'requiredContext' => $ability->requiredContext,
                    ...self::abilityLocation($class, $ability->name),
                ],
                $schema instanceof IProvidesAbilities ? $schema->abilities() : [],
            ),
            'conditions' => array_map(
                static fn (ConditionDefinition $condition): array => [
                    'name' => $condition->key,
                    'method' => $condition->methodName,
                    'member' => $condition->methodName,
                    'kind' => $condition->kind->name,
                    'requiredArgumentCount' => $condition->requiredArgumentCount,
                    'maxArgumentCount' => $condition->maxArgumentCount,
                    ...self::methodLocation($class, $condition->methodName, $condition->kind === ConditionKind::Derived ? 0 : 1),
                ],
                $schema->conditions(),
            ),
            'templates' => array_map(
                static fn (RuleTemplateDefinition $template): array => [
                    'name' => $template->key,
                    'method' => $template->methodName,
                    'member' => $template->methodName,
                    'requiredArgumentCount' => $template->requiredArgumentCount,
                    'maxArgumentCount' => $template->maxArgumentCount,
                    'takesContext' => $template->takesContext,
                    'callOncePerAbility' => $template->callOncePerAbility,
                    ...self::methodLocation($class, $template->methodName, $template->takesContext ? 1 : 0),
                ],
                $schema->ruleTemplates(),
            ),
            'requiredContextKeys' => $schema instanceof IProvidesContext ? $schema->requiredContextKeys() : [],
            'rowRelations' => array_map(
                static fn (RowRelationDefinition $relation): array => [
                    'name' => $relation->key,
                    'method' => $relation->methodName,
                    'member' => $relation->methodName,
                    'schema' => $relation->targetSchemaClass,
                    'toMany' => $relation->isToMany,
                    ...self::methodLocation($class, $relation->methodName, 1),
                ],
                $schema instanceof IProvidesRowRelations ? $schema->rowRelations() : [],
            ),
            'constants' => array_map(
                static fn (ConstantDefinition $constant): array => [
                    'name' => $constant->name,
                    ...(self::isJsonValue($constant->value)
                        ? ['value' => $constant->value, 'valueIsKnown' => true]
                        : ['value' => null, 'valueIsKnown' => false]),
                    ...self::constantLocation(self::constantNamed($class, $constant->name)),
                ],
                $schema->constants(),
            ),
            'userRelations' => array_map(
                static fn (UserRelationDefinition $relation): array => [
                    'name' => $relation->key,
                    'method' => $relation->methodName,
                    'member' => $relation->methodName,
                    'schema' => $relation->targetSchemaClass,
                    'toMany' => $relation->isToMany,
                    ...self::methodLocation($class, $relation->methodName, 1),
                ],
                $schema->userRelations(),
            ),
        ];
    }

    /**
     * Whether $value reads back from JSON as itself: a scalar, null, or an array
     * of them. An enum case or other object does not, and nor does INF or NAN,
     * which JSON cannot hold at all, so its value is written as not known.
     */
    private static function isJsonValue(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (! self::isJsonValue($item)) {
                    return false;
                }
            }

            return true;
        }

        return is_float($value) ? is_finite($value) : $value === null || is_scalar($value);
    }

    /**
     * The `#[Constant]` of $class that rule text names $name.
     *
     * @param ReflectionClass<object> $class The schema class.
     * @param string $name The name rule text uses.
     */
    private static function constantNamed(ReflectionClass $class, string $name): ?ReflectionClassConstant
    {
        foreach ($class->getReflectionConstants() as $constant) {
            $attribute = $constant->getAttributes(Constant::class)[0] ?? null;

            if ($attribute !== null && ConstantName::of($constant->getName(), $attribute->newInstance()->name) === $name) {
                return $constant;
            }
        }

        return null;
    }

    /**
     * Where the method $name is declared, what its docblock says, and the names
     * of the parameters rule text passes it.
     *
     * @param ReflectionClass<object> $class The schema class.
     * @param string $name The method's name.
     * @param int $skip How many leading parameters rule text does not pass.
     * @return array{file: ?string, line: ?int, description: ?string, parameters: list<string>}
     */
    private static function methodLocation(ReflectionClass $class, string $name, int $skip): array
    {
        $method = new ReflectionMethod($class->getName(), $name);

        return [
            'file' => $method->getFileName() ?: null,
            'line' => $method->getStartLine() ?: null,
            'description' => StaticSchemaScanner::summary($method->getDocComment() ?: null),
            'parameters' => array_values(array_map(
                static fn ($parameter): string => $parameter->getName(),
                array_slice($method->getParameters(), $skip),
            )),
        ];
    }

    /**
     * Which ability constant has the value $ability, where it is declared, and
     * what its docblock says.
     *
     * @param ReflectionClass<object> $class The schema class.
     * @param string $ability The ability's name.
     * @return array{member?: string, file?: ?string, line?: ?int, description?: ?string}
     */
    private static function abilityLocation(ReflectionClass $class, string $ability): array
    {
        foreach ($class->getReflectionConstants() as $constant) {
            if ($constant->getValue() === $ability && $constant->getAttributes(IDeclaresAbility::class, ReflectionAttribute::IS_INSTANCEOF) !== []) {
                return self::constantLocation($constant);
            }
        }

        return [];
    }

    /**
     * The name of $constant, where it is declared, and what its docblock says. A
     * constant has no line of its own in reflection, so the line is found in the
     * file of the class that declares it. Empty when there is no constant.
     *
     * @return array{member?: string, file?: ?string, line?: ?int, description?: ?string}
     */
    private static function constantLocation(?ReflectionClassConstant $constant): array
    {
        if ($constant === null) {
            return [];
        }

        $pattern = '/\bconst\s+(?:[\w\\\\|?]+\s+)?'.preg_quote($constant->getName(), '/').'\b/';
        $file = $constant->getDeclaringClass()->getFileName() ?: null;
        $line = null;

        foreach (self::declaringCandidates($constant->getDeclaringClass()) as $candidate) {
            $line = self::lineMatching($candidate->getFileName() ?: null, $pattern);

            if ($line !== null) {
                $file = $candidate->getFileName() ?: null;
                break;
            }
        }

        return [
            'member' => $constant->getName(),
            'file' => $file,
            'line' => $line,
            'description' => StaticSchemaScanner::summary($constant->getDocComment() ?: null),
        ];
    }

    /**
     * $class and every trait it uses, its own traits' traits included, in the
     * order a constant's declaration is looked for. Reflection names the class
     * using a trait as the declaring class of the trait's constants, so the
     * declaration itself may be in any of these files.
     *
     * @param ReflectionClass<object> $class The constant's declaring class.
     * @return list<ReflectionClass<object>>
     */
    private static function declaringCandidates(ReflectionClass $class): array
    {
        $candidates = [$class];

        foreach ($class->getTraits() as $trait) {
            array_push($candidates, ...self::declaringCandidates($trait));
        }

        return $candidates;
    }

    /**
     * The 1-based number of the first line of $file that $pattern matches, or
     * null when none does or there is no file.
     *
     * @param string|null $file Absolute path.
     * @param string $pattern A regular expression.
     */
    private static function lineMatching(?string $file, string $pattern): ?int
    {
        foreach ($file === null ? [] : (file($file) ?: []) as $number => $text) {
            if (preg_match($pattern, $text) === 1) {
                return $number + 1;
            }
        }

        return null;
    }
}
