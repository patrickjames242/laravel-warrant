<?php

namespace Warrant\Schema\Relations;

/**
 * A user relation a schema declares, as data: the name rule text uses for it,
 * the method that builds it, the schema whose rows it reaches, and whether it
 * may reach many of them, which rule text must then quantify.
 */
final readonly class UserRelationDefinition
{
    /**
     * @param class-string $targetSchemaClass
     */
    public function __construct(
        public string $key,
        public string $methodName,
        public string $targetSchemaClass,
        public bool $isToMany,
    ) {
    }
}
