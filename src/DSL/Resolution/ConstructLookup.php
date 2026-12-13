<?php

namespace Warrant\DSL\Resolution;

use LogicException;
use Warrant\DSL\ISchemaCatalog;
use Warrant\DSL\Parsing\SyntaxProducer;
use Warrant\Schema\Vocabulary;

/**
 * What a name in rule text means: the construct it names, and the schema that
 * declares it.
 *
 * A name is looked up from the schema its text was written in. Text written in
 * a keyed schema looks in that schema, then in each global schema in the
 * order they are registered. Text written in a global schema looks in the
 * global schemas alone, in the same order, so a global's text means the same
 * thing wherever it is reached from.
 *
 * The lookup stops at the first schema that declares the name, and a global is
 * read only when the lookup reaches it. No two global schemas may declare the
 * same name, since the later one could never be found: the first time a lookup
 * reaches the globals, every global is read, and a name two of them declare is
 * refused, on that lookup and every one after, until none is.
 *
 * A constant written with a schema prefix, `users.view_payroll`, is looked up in
 * the schema the prefix names alone: see {@see constantDeclaredBy()}.
 */
final class ConstructLookup
{
    private bool $globalNamesChecked = false;

    /**
     * @param ISchemaCatalog $catalog The schemas names are looked up in.
     * @param bool $refuseDuplicateGlobalNames Whether a name two global schemas
     *   declare is refused. The language server passes false: it reports each
     *   one where it is declared, and goes on looking names up, the global listed
     *   first answering, so the rest of the text is still checked.
     */
    public function __construct(
        private readonly ISchemaCatalog $catalog,
        private readonly bool $refuseDuplicateGlobalNames = true,
    ) {
    }

    public function condition(string $name, ISchemaId $writtenIn): ?FoundCondition
    {
        foreach ($this->searchForConstruct($writtenIn) as [$id, $vocabulary]) {
            $definition = $vocabulary->condition($name);

            if ($definition !== null) {
                return new FoundCondition($definition, $id, $vocabulary->schemaClass);
            }
        }

        return null;
    }

    public function ruleTemplate(string $name, ISchemaId $writtenIn): ?FoundRuleTemplate
    {
        foreach ($this->searchForConstruct($writtenIn) as [$id, $vocabulary]) {
            $definition = $vocabulary->ruleTemplate($name);

            if ($definition !== null) {
                return new FoundRuleTemplate($definition, $id, $vocabulary->schemaClass);
            }
        }

        return null;
    }

    /**
     * The constant a bare name written in $writtenIn names. An ability is a
     * constant, so it is found here too.
     */
    public function constant(string $name, ISchemaId $writtenIn): ?FoundConstant
    {
        foreach ($this->searchForConstruct($writtenIn) as [$id, $vocabulary]) {
            $definition = $vocabulary->constant($name);

            if ($definition !== null) {
                return new FoundConstant($definition, $id, $vocabulary->schemaClass);
            }
        }

        return null;
    }

    /**
     * The constant $name that the schema registered under $schemaKey declares
     * itself, as a name prefixed with that schema's key names it. The global
     * schemas are not searched, so a prefix only ever reaches the named schema's
     * own constants. Null when that schema declares none, or no schema is
     * registered under $schemaKey.
     */
    public function constantDeclaredBy(string $schemaKey, string $name): ?FoundConstant
    {
        $vocabulary = $this->catalog->find($schemaKey);
        $definition = $vocabulary?->constant($name);

        return $definition === null ? null : new FoundConstant($definition, new KeyedSchemaId($schemaKey), $vocabulary->schemaClass);
    }

    /**
     * Every condition a name written in $writtenIn could name, in the order they
     * are looked up in.
     *
     * @return list<string>
     */
    public function conditionKeysFrom(ISchemaId $writtenIn): array
    {
        $keys = [];

        foreach ($this->searchForConstruct($writtenIn) as [, $vocabulary]) {
            array_push($keys, ...$vocabulary->conditionKeys());
        }

        return array_values(array_unique(array_map('strval', $keys)));
    }

    /**
     * Every constant a bare name written in $writtenIn could name, in the order
     * they are looked up in.
     *
     * @return list<string>
     */
    public function constantNamesFrom(ISchemaId $writtenIn): array
    {
        $names = [];

        foreach ($this->searchForConstruct($writtenIn) as [, $vocabulary]) {
            array_push($names, ...$vocabulary->constantNames());
        }

        return array_values(array_unique($names));
    }

    /**
     * Every rule template an `@include` written in $writtenIn could name, in the
     * order they are looked up in.
     *
     * @return list<string>
     */
    public function ruleTemplateKeysFrom(ISchemaId $writtenIn): array
    {
        $keys = [];

        foreach ($this->searchForConstruct($writtenIn) as [, $vocabulary]) {
            array_push($keys, ...$vocabulary->ruleTemplateKeys());
        }

        return array_values(array_unique(array_map('strval', $keys)));
    }

    /**
     * The row relation `its $name` names in rules for $ownSchemaKey, or null when
     * that schema declares none.
     *
     * Only that schema is searched. A relation starts from a row of the schema the
     * rule is for, and a global schema has no rows, so no global declares one.
     */
    public function rowRelation(string $name, string $ownSchemaKey): ?FoundRowRelation
    {
        $vocabulary = $this->catalog->find($ownSchemaKey);
        $definition = $vocabulary?->rowRelation($name);

        if ($definition === null) {
            return null;
        }

        return new FoundRowRelation(
            $definition,
            new KeyedSchemaId($ownSchemaKey),
            $vocabulary->schemaClass,
            $this->catalog->keyOf($definition->targetSchemaClass),
        );
    }

    /**
     * The user relation `their $name` names in text written in $writtenIn, with
     * the key of the schema its rows are in, or null when no schema the text can
     * see declares one.
     *
     * It is looked up as a condition is: a relation starts from the user, not from
     * a row, so a global schema may declare one and any rule may follow it.
     */
    public function userRelation(string $name, ISchemaId $writtenIn): ?FoundUserRelation
    {
        foreach ($this->searchForConstruct($writtenIn) as [$id, $vocabulary]) {
            $definition = $vocabulary->userRelation($name);

            if ($definition !== null) {
                return new FoundUserRelation(
                    $definition,
                    $id,
                    $vocabulary->schemaClass,
                    $this->catalog->keyOf($definition->targetSchemaClass),
                );
            }
        }

        return null;
    }

    /**
     * Every user relation a `their` written in $writtenIn could name, in the
     * order they are looked up in.
     *
     * @return list<string>
     */
    public function userRelationKeysFrom(ISchemaId $writtenIn): array
    {
        $keys = [];

        foreach ($this->searchForConstruct($writtenIn) as [, $vocabulary]) {
            array_push($keys, ...$vocabulary->userRelationKeys());
        }

        return array_values(array_unique($keys));
    }

    /**
     * The schema the text $producer answered with was written in: the global
     * schema whose method answered, when one did, and otherwise $schemaKey, the
     * keyed schema the text's rules are for. Null when neither is known.
     *
     * @return ($schemaKey is string ? ISchemaId : ISchemaId|null)
     */
    public function writtenIn(?SyntaxProducer $producer, ?string $schemaKey): ?ISchemaId
    {
        $class = $producer?->schemaClass;

        foreach ($class === null ? [] : $this->catalog->globalClasses() as $global) {
            if (strcasecmp($global, ltrim($class, '\\')) === 0) {
                return new GlobalSchemaId($global, $this->catalog);
            }
        }

        return $schemaKey === null ? null : new KeyedSchemaId($schemaKey);
    }

    /**
     * The schemas a name written in $writtenIn is looked up in, in order, each
     * with its vocabulary, read only as the search reaches it.
     *
     * @return iterable<array{ISchemaId, Vocabulary}>
     */
    private function searchForConstruct(ISchemaId $writtenIn): iterable
    {
        if ($writtenIn instanceof KeyedSchemaId) {
            $vocabulary = $this->catalog->find($writtenIn->key);

            if ($vocabulary !== null) {
                yield [$writtenIn, $vocabulary];
            }
        }

        $this->refuseDuplicateGlobalNames();

        foreach ($this->catalog->globalClasses() as $class) {
            yield [new GlobalSchemaId($class, $this->catalog), $this->catalog->findGlobal($class)];
        }
    }

    /**
     * Throw when two global schemas declare the same name, unless this lookup
     * reports them rather than refusing them. Once the globals have been found
     * to share none, they are not read for it again.
     */
    private function refuseDuplicateGlobalNames(): void
    {
        if ($this->globalNamesChecked || ! $this->refuseDuplicateGlobalNames) {
            return;
        }

        $duplicate = $this->duplicateGlobalNames()[0] ?? null;

        if ($duplicate !== null) {
            throw new LogicException($duplicate->message());
        }

        $this->globalNamesChecked = true;
    }

    /**
     * Every condition, rule template, constant or user relation name declared by
     * more than one global schema, each naming the global listed first that
     * declares it and one listed after it. Reading it reads every global's
     * vocabulary.
     *
     * @return list<DuplicateGlobalName>
     */
    public function duplicateGlobalNames(): array
    {
        $declaredBy = ['condition' => [], 'rule template' => [], 'constant' => [], 'user relation' => []];
        $duplicates = [];

        foreach ($this->catalog->globalClasses() as $class) {
            $vocabulary = $this->catalog->findGlobal($class);

            $namesByKind = [
                'condition' => $vocabulary->conditionKeys(),
                'rule template' => $vocabulary->ruleTemplateKeys(),
                'constant' => $vocabulary->constantNames(),
                'user relation' => $vocabulary->userRelationKeys(),
            ];

            foreach ($namesByKind as $kind => $names) {
                foreach ($names as $name) {
                    if (isset($declaredBy[$kind][$name])) {
                        $duplicates[] = new DuplicateGlobalName($kind, $name, $declaredBy[$kind][$name], $class);
                    } else {
                        $declaredBy[$kind][$name] = $class;
                    }
                }
            }
        }

        return $duplicates;
    }
}
