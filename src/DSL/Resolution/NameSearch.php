<?php

namespace Warrant\DSL\Resolution;

/**
 * Where the names written in a text are looked up, in order, as the text it
 * is written in decides: the schema the text is for and then the global
 * schemas, or the global schemas alone.
 *
 * The global schemas alone are searched for text a global schema answered
 * with, and for text written for every schema alike, as a `when` around
 * imports is: what it guards may be for any schema, and only a global schema's
 * names mean the same for each.
 *
 * It says where a search starts, not where a name is found: a name found is
 * found in one schema, its {@see ISchemaId}.
 */
final readonly class NameSearch
{
    /**
     * @param string|null $schemaKey The keyed schema searched before the global
     *   schemas; null when only the global schemas are searched.
     * @param string|null $globalClass The global schema whose own text this is,
     *   when it is one's: the global schemas alone are searched, as they are for
     *   every name such text writes.
     */
    private function __construct(
        public ?string $schemaKey,
        public ?string $globalClass,
    ) {
    }

    /**
     * Text written for the keyed schema $schemaKey: that schema, then the
     * global schemas.
     */
    public static function inSchema(string $schemaKey): self
    {
        return new self($schemaKey, null);
    }

    /**
     * Text the global schema $class answered with: the global schemas alone.
     *
     * @param string $class The global schema's class, as the config lists it.
     */
    public static function inGlobalSchema(string $class): self
    {
        return new self(null, $class);
    }

    /**
     * Text written for every schema alike, as a `when` around imports is: the
     * global schemas alone.
     */
    public static function inGlobalSchemas(): self
    {
        return new self(null, null);
    }
}
