<?php

namespace Warrant\LanguageServer\Vocabulary;

use PhpToken;
use Warrant\PhpSource\ClassFileLocator;
use Warrant\PhpSource\PhpAttribute;
use Warrant\PhpSource\PhpClass;
use Warrant\PhpSource\PhpExpression;
use Warrant\PhpSource\PhpMember;
use Warrant\PhpSource\PhpSourceReader;
use Warrant\Schema\Abilities\Ability;
use Warrant\Schema\Abilities\AbilityDefinition;
use Warrant\Schema\Abilities\IDeclaresAbility;
use Warrant\Schema\Conditions\ConditionDefinition;
use Warrant\Schema\Conditions\ConditionKind;
use Warrant\Schema\Conditions\Derived\DerivedCondition;
use Warrant\Schema\Conditions\Global\GlobalCondition;
use Warrant\Schema\Conditions\Row\RowCondition;
use Warrant\Schema\Constants\Constant;
use Warrant\Schema\Constants\ConstantDefinition;
use Warrant\Schema\Constants\ConstantName;
use Warrant\Schema\Context\RequiredContext;
use Warrant\Schema\Relations\RowRelation;
use Warrant\Schema\Relations\RowRelationDefinition;
use Warrant\Schema\RuleTemplates\RuleTemplate;
use Warrant\Schema\RuleTemplates\RuleTemplateContext;
use Warrant\Schema\RuleTemplates\RuleTemplateDefinition;

/**
 * Reads a project's schemas from its source, without running any of it.
 *
 * The schemas are the ones `config/warrant.php` registers: those keyed under
 * `schemas`, which is the only place a schema key is declared, and the global
 * schemas listed under `global`, in order. Each schema class is read from the file
 * Composer's autoload maps place it in, along with the classes it extends, the
 * traits it uses and the interfaces it implements, and its vocabulary is read from its attributes as the schema
 * class reads it by reflection: abilities from constants carrying an ability
 * attribute, `#[Constant]`s from constants carrying that, and conditions and
 * templates from public methods carrying theirs.
 *
 * What only running the code can tell is left out: an ability whose name is a
 * computed constant, the value of a `#[Constant]` that is computed or is an enum
 * case, the required context of an ability attribute of the project's own, how
 * many columns a query schema's `key()` returns, and a schema whose class cannot
 * be found.
 */
final class StaticSchemaScanner
{
    /**
     * The library's schema classes, the ones a project's schema extends: which one
     * it reaches says whether, and how, it has rows. They declare no vocabulary of
     * their own, so their members are never read.
     */
    private const SCHEMA_TYPES = [
        'warrant\\schema\\types\\classes\\modelschema' => 'model',
        'warrant\\schema\\types\\classes\\queryschema' => 'query',
        'warrant\\schema\\types\\classes\\rowlessschema' => 'rowless',
        'warrant\\schema\\types\\classes\\globalschema' => 'global',
    ];

    /** @var array<string, ?PhpClass> Classes read so far, by lower-cased name. */
    private array $classes = [];

    /**
     * @param string $root Absolute path of the project.
     * @param ClassFileLocator $locator Where the project's classes are declared.
     * @param array<string, string> $openFiles The text of files open in the
     *   editor, by absolute path, read in place of what is saved on disk, so
     *   rule text is checked against a schema as it is being edited.
     */
    public function __construct(
        private readonly string $root,
        private readonly ClassFileLocator $locator,
        private readonly array $openFiles = [],
    ) {
    }

    /**
     * Every schema the project registers that can be read. A class listed under
     * `global` is indexed only when its source shows it extends GlobalSchema, so
     * every global the index holds is one.
     */
    public function scan(): VocabularyIndex
    {
        $schemas = [];

        foreach ($this->registeredSchemas() as $key => $className) {
            $class = $this->classNamed($className);

            if ($class !== null) {
                $schemas[$key] = $this->schemaOf($key, $class);
            }
        }

        $globals = [];

        foreach ($this->globalSchemas() as $className) {
            $class = $this->classNamed($className);

            if ($class !== null && $this->schemaTypeOf($class) === 'global') {
                $globals[] = $this->schemaOf(null, $class);
            }
        }

        return new VocabularyIndex($schemas, $globals, $this->importSettings());
    }

    /**
     * How the project's imports find their files, as `config/warrant.php`
     * writes it under `imports`: a path written as a string, or as a
     * `base_path()` or `resource_path()` call, is read; one worked out any
     * other way is not. With no base path read, null, and no import is checked.
     * An alias whose path is not read leaves the aliases incomplete, and a
     * directory importer other than the default leaves directories unread.
     */
    public function importSettings(): ?ImportSettings
    {
        $tokens = $this->configTokens();
        $imports = $tokens === null ? null : self::arrayAfterKey($tokens, 'imports', 0);

        if ($imports === null) {
            return new ImportSettings($this->root);
        }

        $settings = self::arrayEntries($tokens, $imports);
        $basePath = isset($settings['base_path']) ? $this->pathValue($settings['base_path']) : $this->root;

        if ($basePath === null) {
            return null;
        }

        $aliases = [];
        $everyAliasKnown = true;
        $aliasArray = ($settings['aliases'][0]->text ?? null) === '['
            ? self::arrayEntries($tokens, self::indexOf($tokens, $settings['aliases'][0]))
            : null;

        foreach ($aliasArray ?? [] as $alias => $value) {
            $path = is_string($alias) ? $this->pathValue($value) : null;
            $path === null ? $everyAliasKnown = false : $aliases[$alias] = $path;
        }

        if (isset($settings['aliases']) && $aliasArray === null) {
            $everyAliasKnown = false;
        }

        $importer = $settings['directory_importer'] ?? null;
        $readsIndexes = $importer === null
            || strtolower(substr((string) strrchr('\\'.($importer[0]->text ?? ''), '\\'), 1)) === 'indexfileimporter';

        return new ImportSettings($basePath, $aliases, $everyAliasKnown, $readsIndexes);
    }

    /**
     * The significant tokens of the project's `config/warrant.php`, or null when
     * it has none.
     *
     * @return list<PhpToken>|null
     */
    private function configTokens(): ?array
    {
        $text = $this->textOf($this->root.'/config/warrant.php');

        return $text === null ? null : array_values(array_filter(
            PhpToken::tokenize($text),
            static fn (PhpToken $token): bool => ! $token->isIgnorable(),
        ));
    }

    /**
     * The index of the `[` opening the array written as $key's value, at bracket
     * depth $depth of the file, or null when there is none.
     *
     * @param list<PhpToken> $tokens
     */
    private static function arrayAfterKey(array $tokens, string $key, int $depth): ?int
    {
        $at = 0;

        foreach ($tokens as $index => $token) {
            if ($token->text === '[' || $token->text === '(') {
                $at++;
            } elseif ($token->text === ']' || $token->text === ')') {
                $at--;
            } elseif ($at === $depth + 1
                && $token->is(T_CONSTANT_ENCAPSED_STRING)
                && PhpSourceReader::unquote($token->text) === $key
                && ($tokens[$index + 1]->text ?? null) === '=>'
                && ($tokens[$index + 2]->text ?? null) === '['
            ) {
                return $index + 2;
            }
        }

        return null;
    }

    /**
     * The entries of the array literal opening at $open: each value's tokens, by
     * its key when the key is a string, and by position otherwise.
     *
     * @param list<PhpToken> $tokens
     * @return array<string|int, list<PhpToken>>
     */
    private static function arrayEntries(array $tokens, int $open): array
    {
        $entries = [];
        $entry = [];
        $depth = 0;

        for ($i = $open + 1; $i < count($tokens); $i++) {
            $text = $tokens[$i]->text;

            if ($depth === 0 && ($text === ',' || $text === ']')) {
                if ($entry !== []) {
                    $arrow = array_search('=>', array_map(static fn (PhpToken $token): string => $token->text, $entry), true);
                    $key = $arrow === 1 && $entry[0]->is(T_CONSTANT_ENCAPSED_STRING) ? PhpSourceReader::unquote($entry[0]->text) : null;
                    $value = $arrow === false ? $entry : array_slice($entry, $arrow + 1);
                    $key === null ? $entries[] = $value : $entries[$key] = $value;
                }

                if ($text === ']') {
                    break;
                }

                $entry = [];

                continue;
            }

            if ($text === '[' || $text === '(') {
                $depth++;
            } elseif ($text === ']' || $text === ')') {
                $depth--;
            }

            $entry[] = $tokens[$i];
        }

        return $entries;
    }

    /**
     * The index of $token among $tokens.
     *
     * @param list<PhpToken> $tokens
     */
    private static function indexOf(array $tokens, PhpToken $token): int
    {
        return (int) array_search($token, $tokens, true);
    }

    /**
     * The path $value writes, when it writes one this can read: a string, or a
     * `base_path()` or `resource_path()` call with a string or nothing. Null for
     * anything else.
     *
     * @param list<PhpToken> $value
     */
    private function pathValue(array $value): ?string
    {
        if (count($value) === 1 && $value[0]->is(T_CONSTANT_ENCAPSED_STRING)) {
            return PhpSourceReader::unquote($value[0]->text);
        }

        $function = strtolower(ltrim($value[0]->text ?? '', '\\'));
        $under = match ($function) {
            'base_path' => $this->root,
            'resource_path' => $this->root.'/resources',
            default => null,
        };

        if ($under === null || ($value[1]->text ?? null) !== '(' || ($value[count($value) - 1]->text ?? null) !== ')') {
            return null;
        }

        $arguments = array_slice($value, 2, -1);

        return match (true) {
            $arguments === [] => $under,
            count($arguments) === 1 && $arguments[0]->is(T_CONSTANT_ENCAPSED_STRING) => $under.'/'.ltrim(PhpSourceReader::unquote($arguments[0]->text), '/'),
            default => null,
        };
    }

    /**
     * The `schemas` map of the project's `config/warrant.php`: each key, and the
     * class registered under it.
     *
     * @return array<string, string>
     */
    public function registeredSchemas(): array
    {
        $schemas = [];

        foreach ($this->configEntries('schemas') as [$key, $className]) {
            if ($key !== null) {
                $schemas[$key] = $className;
            }
        }

        return $schemas;
    }

    /**
     * The `global` list of the project's `config/warrant.php`: each class, in the
     * order it is listed.
     *
     * @return list<string>
     */
    public function globalSchemas(): array
    {
        return array_map(static fn (array $entry): string => $entry[1], $this->configEntries('global'));
    }

    /**
     * The `Class::class` entries of the array the project's `config/warrant.php`
     * gives under $name, in order: each with the key it is written under, or null
     * for an entry written with none.
     *
     * @param string $name The config key, `schemas` or `global`.
     * @return list<array{0: ?string, 1: string}>
     */
    private function configEntries(string $name): array
    {
        $text = $this->textOf($this->root.'/config/warrant.php');

        if ($text === null) {
            return [];
        }

        $tokens = array_values(array_filter(
            PhpToken::tokenize($text),
            static fn (PhpToken $token): bool => ! $token->isIgnorable(),
        ));

        $imports = [];

        foreach ($tokens as $index => $token) {
            if ($token->is(T_USE) && isset($tokens[$index + 1]) && $tokens[$index + 1]->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING])) {
                $imported = ltrim($tokens[$index + 1]->text, '\\');
                $alias = ($tokens[$index + 2]->text ?? null) === 'as' ? $tokens[$index + 3]->text : substr((string) strrchr('\\'.$imported, '\\'), 1);
                $imports[strtolower($alias)] = $imported;
            }
        }

        $start = null;

        foreach ($tokens as $index => $token) {
            if ($token->is(T_CONSTANT_ENCAPSED_STRING)
                && PhpSourceReader::unquote($token->text) === $name
                && ($tokens[$index + 1]->text ?? null) === '=>'
            ) {
                $start = $index + 2;
                break;
            }
        }

        if ($start === null) {
            return [];
        }

        $entries = [];
        $depth = 0;

        for ($i = $start; $i < count($tokens); $i++) {
            $text = $tokens[$i]->text;

            if ($text === '[' || $text === '(') {
                $depth++;
            } elseif ($text === ']' || $text === ')') {
                if (--$depth === 0) {
                    break;
                }
            } elseif ($depth === 1
                && ($tokens[$i + 1]->text ?? null) === '::'
                && strtolower($tokens[$i + 2]->text ?? '') === 'class'
                && $tokens[$i]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
            ) {
                $keyed = ($tokens[$i - 1]->text ?? null) === '=>' && ($tokens[$i - 2] ?? null)?->is(T_CONSTANT_ENCAPSED_STRING);
                $written = $tokens[$i]->text;
                $segments = explode('\\', ltrim($written, '\\'), 2);
                $imported = str_starts_with($written, '\\') ? null : ($imports[strtolower($segments[0])] ?? null);

                $entries[] = [
                    $keyed ? PhpSourceReader::unquote($tokens[$i - 2]->text) : null,
                    $imported === null ? ltrim($written, '\\') : $imported.(isset($segments[1]) ? '\\'.$segments[1] : ''),
                ];
            }
        }

        return $entries;
    }

    /**
     * The schema $class declares, registered under $key.
     *
     * @param string|null $key The key it is registered under; null for a global
     *   schema, which has none.
     * @param PhpClass $class The schema class.
     */
    private function schemaOf(?string $key, PhpClass $class): IndexedSchema
    {
        $constants = $this->members($class, 'constants');
        $methods = $this->members($class, 'methods');

        $abilities = [];
        $requiredContext = [];
        $declaredConstants = [];

        foreach ($constants as [$owner, $constant]) {
            $value = $this->constantValue($owner, $constant);
            $marked = $constant->attribute([Constant::class]);

            if ($marked !== null) {
                $explicitName = $this->argumentOf($owner, $marked, 'name', 0);

                /* A name given as an expression the source cannot work out is
                   not known, and the PHP name is not it. */
                if ($explicitName !== null && ! is_string($explicitName)) {
                    continue;
                }

                $name = ConstantName::of($constant->name, $explicitName);
                $isKnown = ! $value instanceof PhpExpression;

                $declaredConstants[$name] = new Declaration(
                    $name,
                    new ConstantDefinition($name, $isKnown ? $value : null, $isKnown),
                    $owner->file,
                    $constant->line,
                    self::summary($constant->docComment),
                    member: $constant->name,
                    written: $constant->written,
                );

                continue;
            }

            if (! is_string($value)) {
                continue;
            }

            if ($constant->attribute([RequiredContext::class]) !== null) {
                $requiredContext[] = $value;
            }

            $attribute = $this->abilityAttribute($constant);

            if ($attribute !== null) {
                $context = $attribute->name === Ability::class ? $this->argumentOf($owner, $attribute, 'requiredContext', 0) : [];

                $abilities[$value] = new Declaration(
                    $value,
                    new AbilityDefinition($value, is_array($context) ? array_values(array_filter($context, 'is_string')) : []),
                    $owner->file,
                    $constant->line,
                    self::summary($constant->docComment),
                    member: $constant->name,
                );
            }
        }

        $conditions = [];
        $templates = [];
        $relations = [];

        foreach ($methods as [$owner, $method]) {
            if (! $method->isPublic || $method->isStatic) {
                continue;
            }

            $relation = $method->attribute([RowRelation::class]);
            $target = $relation === null ? null : $this->argumentOf($owner, $relation, 'schema', 0);

            /* The schema comes first, so a key given by position is the second
               argument rather than the first, as it is on every other attribute. */
            if ($relation !== null && is_string($target)) {
                $relationKey = self::keyOf($this->argumentOf($owner, $relation, 'key', 1), $method->name);

                if ($relationKey === null) {
                    continue;
                }

                $relations[$relationKey] = new Declaration(
                    $relationKey,
                    new RowRelationDefinition($relationKey, $method->name, $target),
                    $owner->file,
                    $method->line,
                    self::summary($method->docComment),
                    member: $method->name,
                );

                continue;
            }

            $template = $method->attribute([RuleTemplate::class]);

            if ($template !== null) {
                $templateKey = self::keyOf($this->argumentOf($owner, $template, 'key', 0), $method->name);

                if ($templateKey === null) {
                    continue;
                }

                /* A template may take a context first, which rule text does not
                   pass. */
                $takesContext = ($method->parameters[0] ?? null)?->type === RuleTemplateContext::class;
                $dslParameters = $takesContext ? array_slice($method->parameters, 1) : $method->parameters;

                $templates[$templateKey] = new Declaration(
                    $templateKey,
                    new RuleTemplateDefinition(
                        $templateKey,
                        $method->name,
                        max(0, $method->requiredParameterCount() - ($takesContext ? 1 : 0)),
                        $takesContext,
                        $this->argumentOf($owner, $template, 'callOncePerAbility', 1) === true,
                        self::dslArgumentLimit($method->maxParameterCount(), $takesContext ? 1 : 0),
                    ),
                    $owner->file,
                    $method->line,
                    self::summary($method->docComment),
                    array_map(static fn ($parameter): string => $parameter->name, $dslParameters),
                    $method->name,
                );

                continue;
            }

            $kind = match (true) {
                $method->attribute([RowCondition::class]) !== null => ConditionKind::Row,
                $method->attribute([GlobalCondition::class]) !== null => ConditionKind::Global,
                $method->attribute([DerivedCondition::class]) !== null => ConditionKind::Derived,
                default => null,
            };

            if ($kind === null) {
                continue;
            }

            $attribute = $method->attribute([RowCondition::class, GlobalCondition::class, DerivedCondition::class]);
            $conditionKey = self::keyOf($attribute === null ? null : $this->argumentOf($owner, $attribute, 'key', 0), $method->name);

            if ($conditionKey === null) {
                continue;
            }

            /* A row or global condition is handed its context object first, and rule
               text passes the parameters after it; a derived condition is handed
               rule text's arguments alone. */
            $dslParameters = $kind === ConditionKind::Derived ? $method->parameters : array_slice($method->parameters, 1);

            $conditions[$conditionKey] = new Declaration(
                $conditionKey,
                new ConditionDefinition(
                    $conditionKey,
                    $method->name,
                    $kind,
                    $kind === ConditionKind::Derived ? $method->requiredParameterCount() : max(0, $method->requiredParameterCount() - 1),
                    self::dslArgumentLimit($method->maxParameterCount(), $kind === ConditionKind::Derived ? 0 : 1),
                ),
                $owner->file,
                $method->line,
                self::summary($method->docComment),
                array_map(static fn ($parameter): string => $parameter->name, $dslParameters),
                $method->name,
            );
        }

        $type = $this->schemaTypeOf($class);
        $model = $type === 'model' ? $this->constantValueNamed($class, 'model') : null;
        $matchKey = $methods['matchkey'][1] ?? null;

        /* A row is found by matchKey() when the schema declares one, and otherwise
           by its key: a model's is one column, and a query schema's is however many
           its key() returns, which only running it can tell, so none is required
           here rather than a guess. */
        $keyArgumentCount = match (true) {
            $matchKey !== null => max(0, $matchKey->requiredParameterCount() - 1),
            $type === 'model' => 1,
            default => 0,
        };

        return new IndexedSchema(
            $key,
            $class->name,
            $class->file,
            $class->line,
            self::summary($class->docComment),
            $type === 'model' || $type === 'query',
            is_string($model) && $model !== '' ? $model : null,
            $keyArgumentCount,
            $abilities,
            $conditions,
            $templates,
            array_values(array_unique($requiredContext)),
            /* A schema with no rows has no row for a relation to start from, and
               refuses one when it is constructed. */
            $type === 'model' || $type === 'query' ? $relations : [],
            $declaredConstants,
        );
    }

    /**
     * Every constant or method $class has, its own and those of the classes it
     * extends and the traits it uses, each with the class that declares it, as
     * reflection lists them. Constants come from the interfaces it implements
     * too, and none that a parent class declares private, which a child does not
     * inherit. A class's own member hides one of the same name further up, and
     * nothing is read from the library's schema classes, which declare no
     * vocabulary.
     *
     * @param PhpClass $class The class to read.
     * @param 'constants'|'methods' $kind Which members.
     * @param array<string, true> $seen The classes already read, so a cycle in
     *   broken code ends.
     * @return array<string, array{0: PhpClass, 1: PhpMember}> By lower-cased name
     *   for methods, by name for constants.
     */
    private function members(PhpClass $class, string $kind, array $seen = []): array
    {
        if (isset($seen[strtolower($class->name)])) {
            return [];
        }

        $seen[strtolower($class->name)] = true;
        $members = [];

        $ancestors = [
            ...($kind === 'constants' ? $class->interfaces : []),
            ...($class->parent === null ? [] : [$class->parent]),
            ...$class->traits,
        ];

        foreach ($ancestors as $ancestorName) {
            if (str_starts_with(strtolower(ltrim($ancestorName, '\\')), 'warrant\\schema\\')) {
                continue;
            }

            $ancestor = $this->classNamed($ancestorName);

            if ($ancestor === null) {
                continue;
            }

            $inherited = $this->members($ancestor, $kind, $seen);

            /* Every private member a parent has is its own or its traits', and
               a child inherits none of them. */
            if ($kind === 'constants' && $ancestorName === $class->parent) {
                $inherited = array_filter($inherited, static fn (array $member): bool => ! $member[1]->isPrivate);
            }

            $members = [...$members, ...$inherited];
        }

        foreach ($class->{$kind} as $name => $member) {
            $members[$kind === 'methods' ? strtolower($name) : $name] = [$class, $member];
        }

        return $members;
    }

    /**
     * Which of the library's schema classes $class extends, following its parents
     * through the project's source: 'model', 'query', 'rowless' or 'global'. Null
     * when the chain leaves the project's source before reaching one.
     *
     * @param PhpClass $class The schema class.
     * @param int $depth How many parents have been followed, so a cycle ends.
     */
    private function schemaTypeOf(PhpClass $class, int $depth = 0): ?string
    {
        if ($class->parent === null || $depth > 16) {
            return null;
        }

        $type = self::SCHEMA_TYPES[strtolower(ltrim($class->parent, '\\'))] ?? null;

        if ($type !== null) {
            return $type;
        }

        $parent = $this->classNamed($class->parent);

        return $parent === null ? null : $this->schemaTypeOf($parent, $depth + 1);
    }

    /**
     * The value of $constant, declared on $owner, with every reference to another
     * constant in it followed and every spread spread. A {@see PhpExpression}
     * when any part of it cannot be read from source.
     *
     * @param PhpClass $owner The class that declares it.
     * @param PhpMember $constant The constant.
     */
    private function constantValue(PhpClass $owner, PhpMember $constant): mixed
    {
        return $this->evaluated($owner, $constant->value, 0);
    }

    /**
     * $value, as {@see PhpSourceReader} read it in $owner, with its references
     * followed and its spreads spread; a {@see PhpExpression} when any part of it
     * cannot be read.
     *
     * @param PhpClass $owner The class $value is written in, which `self` names.
     * @param mixed $value The value as read.
     * @param int $depth How many references have been followed, so a cycle ends.
     */
    private function evaluated(PhpClass $owner, mixed $value, int $depth): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (isset($value['class'], $value['constant'])) {
            $target = in_array($value['class'], ['self', 'static'], true) ? $owner : $this->classNamed($value['class']);
            $found = $target === null || $depth > 8 ? null : $this->members($target, 'constants')[$value['constant']] ?? null;

            return $found === null
                ? new PhpExpression($value['class'].'::'.$value['constant'])
                : $this->evaluated($found[0], $found[1]->value, $depth + 1);
        }

        $items = [];

        foreach ($value as $item) {
            $spread = is_array($item) && array_key_exists('spread', $item);
            $evaluated = $this->evaluated($owner, $spread ? $item['spread'] : $item, $depth);

            if ($evaluated instanceof PhpExpression) {
                return $evaluated;
            }

            /* Spreading a keyed array keeps its keys, which a list read from
               source does not hold. */
            if ($spread && ! (is_array($evaluated) && array_is_list($evaluated))) {
                return new PhpExpression('...');
            }

            array_push($items, ...($spread ? $evaluated : [$evaluated]));
        }

        return $items;
    }

    /**
     * The value of the constant $name as $class sees it.
     *
     * @param PhpClass $class The class.
     * @param string $name The constant's name.
     */
    private function constantValueNamed(PhpClass $class, string $name): mixed
    {
        $found = $this->members($class, 'constants')[$name] ?? null;

        return $found === null ? null : $this->constantValue($found[0], $found[1]);
    }

    /**
     * The attribute declaring $constant an ability: {@see Ability}, or an
     * attribute of the project's own that implements {@see IDeclaresAbility}.
     *
     * @param PhpMember $constant A class constant.
     */
    private function abilityAttribute(PhpMember $constant): ?PhpAttribute
    {
        foreach ($constant->attributes as $attribute) {
            if ($attribute->name === Ability::class || $this->implements($attribute->name, IDeclaresAbility::class)) {
                return $attribute;
            }
        }

        return null;
    }

    /**
     * Whether the class $className implements $interface, as far as its source
     * can be read.
     *
     * @param string $className The class.
     * @param string $interface The interface, fully qualified.
     */
    private function implements(string $className, string $interface): bool
    {
        $class = $this->classNamed($className);

        if ($class === null) {
            return false;
        }

        foreach ($class->interfaces as $implemented) {
            if (strcasecmp($implemented, $interface) === 0) {
                return true;
            }
        }

        return $class->parent !== null && $this->implements($class->parent, $interface);
    }

    /**
     * The class $className, read from the file the project's autoload maps place
     * it in; null when it cannot be found or read.
     *
     * @param string $className A fully qualified class name.
     */
    private function classNamed(string $className): ?PhpClass
    {
        $lower = strtolower(ltrim($className, '\\'));

        if (array_key_exists($lower, $this->classes)) {
            return $this->classes[$lower];
        }

        $this->classes[$lower] = null;
        $file = $this->locator->fileOf($className);

        if ($file === null) {
            return null;
        }

        $file = realpath($file) ?: $file;

        foreach (PhpSourceReader::read($file, (string) $this->textOf($file)) as $class) {
            $this->classes[strtolower($class->name)] = $class;
        }

        return $this->classes[$lower];
    }

    /**
     * The text of the file at $path: as the editor has it when it is open, and
     * as it is on disk otherwise. Null when it cannot be read.
     *
     * @param string $path Absolute path.
     */
    private function textOf(string $path): ?string
    {
        $text = $this->openFiles[$path] ?? $this->openFiles[realpath($path) ?: $path] ?? @file_get_contents($path);

        return $text === false ? null : $text;
    }

    /**
     * The most DSL arguments a method takes, given the most parameters it does
     * and how many of those come before rule text's arguments; null when it
     * takes any number.
     *
     * @param int|null $maxParameters The method's parameters, or null when the
     *   last is variadic.
     * @param int $leading How many parameters rule text does not pass.
     */
    private static function dslArgumentLimit(?int $maxParameters, int $leading): ?int
    {
        return $maxParameters === null ? null : max(0, $maxParameters - $leading);
    }

    /**
     * The key an attribute gives, or else the one the method's name gives: its
     * name in snake case, as the schema class derives it. Null when the key is
     * given but is not a name the source can give, such as an expression it
     * cannot work out, or an empty string, which the attribute refuses: the
     * method's name is not the key then.
     *
     * @param mixed $given The attribute's `key` argument, as {@see argumentOf()}
     *   reads it.
     * @param string $methodName The method's name.
     */
    private static function keyOf(mixed $given, string $methodName): ?string
    {
        if ($given === null) {
            return strtolower((string) preg_replace('/(.)(?=[A-Z])/u', '$1_', $methodName));
        }

        return is_string($given) && $given !== '' ? $given : null;
    }

    /**
     * The argument $attribute passes as $name, or else at $position, as PHP
     * evaluates it before the attribute receives it: with its references to
     * constants followed and its spreads spread. Null when it passes none; a
     * {@see PhpExpression} when its source cannot give it.
     *
     * @param PhpClass $owner The class the attribute is written in, which `self`
     *   names.
     * @param PhpAttribute $attribute The attribute.
     * @param string $name The parameter's name.
     * @param int $position Its 0-based position.
     */
    private function argumentOf(PhpClass $owner, PhpAttribute $attribute, string $name, int $position): mixed
    {
        return $this->evaluated($owner, $attribute->argument($name, $position), 0);
    }

    /**
     * The text of a docblock before its first tag, without its comment markers.
     *
     * @param string|null $docComment The docblock as written.
     */
    public static function summary(?string $docComment): ?string
    {
        if ($docComment === null) {
            return null;
        }

        $lines = [];

        foreach (preg_split('/\R/', $docComment) ?: [] as $line) {
            $line = (string) preg_replace('#^\s*/\*\*\s?|\s*\*/\s*$|^\s*\*\s?#', '', $line);

            if (str_starts_with(ltrim($line), '@')) {
                break;
            }

            $lines[] = rtrim($line);
        }

        $summary = trim(implode("\n", $lines));

        return $summary === '' ? null : $summary;
    }
}
