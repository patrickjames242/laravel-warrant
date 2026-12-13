<?php

namespace Warrant\Schema;

use Warrant\Schema\Abilities\AbilityDefinition;
use Warrant\Schema\Abilities\IProvidesAbilities;
use Warrant\Schema\Conditions\ConditionDefinition;
use Warrant\Schema\Constants\ConstantDefinition;
use Warrant\Schema\Relations\IProvidesRowRelations;
use Warrant\Schema\Relations\RowRelationDefinition;
use Warrant\Schema\Relations\UserRelationDefinition;
use Warrant\Schema\Rows\IProvidesRows;
use Warrant\Schema\RuleTemplates\RuleTemplateDefinition;
use Warrant\Schema\Types\Interfaces\ISchema;

/**
 * What a rule may say about one schema, as data: its abilities, conditions, rule
 * templates, constants, row relations and user relations by name, and how one of
 * its rows is found.
 *
 * Validation and the language server read this, never a live schema. A running
 * application builds it from a schema with {@see of()}; the language server
 * builds it from what it read in the schema's source, without loading the class.
 */
final readonly class Vocabulary
{
    /**
     * @var array<string, AbilityDefinition>
     */
    private array $abilities;

    /**
     * @var array<string, ConditionDefinition>
     */
    private array $conditions;

    /**
     * @var array<string, RuleTemplateDefinition>
     */
    private array $ruleTemplates;

    /**
     * @var array<string, RowRelationDefinition>
     */
    private array $rowRelations;

    /**
     * @var array<string, ConstantDefinition>
     */
    private array $constants;

    /**
     * @var array<string, UserRelationDefinition>
     */
    private array $userRelations;

    /**
     * @param class-string<ISchema> $schemaClass The schema the vocabulary was
     *   read from.
     * @param list<AbilityDefinition> $abilities
     * @param list<ConditionDefinition> $conditions Every condition, of every kind.
     * @param list<RuleTemplateDefinition> $ruleTemplates
     * @param ConditionDefinition|null $rowMatcher How one row is found, or null for
     *   a schema with no rows.
     * @param list<RowRelationDefinition> $rowRelations
     * @param list<ConstantDefinition> $constants The `#[Constant]`s; the
     *   abilities are constants too, without being listed here.
     * @param list<UserRelationDefinition> $userRelations
     */
    public function __construct(
        public string $schemaClass,
        array $abilities,
        array $conditions,
        array $ruleTemplates,
        private ?ConditionDefinition $rowMatcher,
        array $rowRelations = [],
        array $constants = [],
        array $userRelations = [],
    ) {
        $this->abilities = array_column(array_map(static fn (AbilityDefinition $a): array => [$a->name, $a], $abilities), 1, 0);
        $this->conditions = array_column(array_map(static fn (ConditionDefinition $c): array => [$c->key, $c], $conditions), 1, 0);
        $this->ruleTemplates = array_column(array_map(static fn (RuleTemplateDefinition $t): array => [$t->key, $t], $ruleTemplates), 1, 0);
        $this->rowRelations = array_column(array_map(static fn (RowRelationDefinition $r): array => [$r->key, $r], $rowRelations), 1, 0);
        $this->constants = array_column(array_map(static fn (ConstantDefinition $c): array => [$c->name, $c], $constants), 1, 0);
        $this->userRelations = array_column(array_map(static fn (UserRelationDefinition $r): array => [$r->key, $r], $userRelations), 1, 0);
    }

    /**
     * Read once from $schema: abilities when it provides them, every kind of
     * condition it provides, its rule templates, constants and user relations,
     * and its row matcher and row relations when it has rows.
     */
    public static function of(ISchema $schema): self
    {
        return new self(
            $schema::class,
            $schema instanceof IProvidesAbilities ? $schema->abilities() : [],
            $schema->conditions(),
            $schema->ruleTemplates(),
            $schema instanceof IProvidesRows ? $schema->rowMatcher() : null,
            $schema instanceof IProvidesRowRelations ? $schema->rowRelations() : [],
            $schema->constants(),
            $schema->userRelations(),
        );
    }

    public function ability(string $name): ?AbilityDefinition
    {
        return $this->abilities[$name] ?? null;
    }

    public function rowRelation(string $key): ?RowRelationDefinition
    {
        return $this->rowRelations[$key] ?? null;
    }

    /**
     * @return list<string> The key of every row relation, in declaration order.
     */
    public function rowRelationKeys(): array
    {
        return array_map('strval', array_keys($this->rowRelations));
    }

    public function userRelation(string $key): ?UserRelationDefinition
    {
        return $this->userRelations[$key] ?? null;
    }

    /**
     * @return list<string> The key of every user relation, in declaration order.
     */
    public function userRelationKeys(): array
    {
        return array_map('strval', array_keys($this->userRelations));
    }

    public function condition(string $key): ?ConditionDefinition
    {
        return $this->conditions[$key] ?? null;
    }

    public function ruleTemplate(string $key): ?RuleTemplateDefinition
    {
        return $this->ruleTemplates[$key] ?? null;
    }

    /**
     * The constant named $name: a `#[Constant]`, or an ability, which is a
     * constant named by its value and holding it. Null when the schema declares
     * neither.
     */
    public function constant(string $name): ?ConstantDefinition
    {
        if (isset($this->constants[$name])) {
            return $this->constants[$name];
        }

        return isset($this->abilities[$name]) ? new ConstantDefinition($name, $name) : null;
    }

    /**
     * @return list<string> The name of every ability, in declaration order.
     */
    public function abilityNames(): array
    {
        return array_map('strval', array_keys($this->abilities));
    }

    /**
     * @return list<string> The key of every condition, of every kind.
     */
    public function conditionKeys(): array
    {
        return array_map('strval', array_keys($this->conditions));
    }

    /**
     * @return list<string> The name of every constant: each `#[Constant]`, then
     *   each ability.
     */
    public function constantNames(): array
    {
        return [...array_map('strval', array_keys($this->constants)), ...$this->abilityNames()];
    }

    /**
     * @return list<string> The key of every rule template.
     */
    public function ruleTemplateKeys(): array
    {
        return array_map('strval', array_keys($this->ruleTemplates));
    }

    /**
     * How one of the schema's rows is found from a handle's arguments, or null
     * exactly when the schema has no rows.
     */
    public function rowMatcher(): ?ConditionDefinition
    {
        return $this->rowMatcher;
    }

    public function hasRows(): bool
    {
        return $this->rowMatcher !== null;
    }
}
