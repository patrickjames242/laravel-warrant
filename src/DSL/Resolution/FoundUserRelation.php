<?php

namespace Warrant\DSL\Resolution;

use Warrant\Schema\Relations\UserRelationDefinition;
use Warrant\Schema\Types\Interfaces\ISchema;

/**
 * The user relation a `their <name>` resolved to: the schema that declares it,
 * keyed or global, and the key of the schema whose rows it reaches.
 */
final readonly class FoundUserRelation implements IFoundConstruct
{
    use LoadsDeclaringSchema;

    /**
     * @param class-string<ISchema> $schemaClass
     * @param string|null $targetKey The key the relation's target schema is
     *   registered under, or null when its class is not a registered schema.
     */
    public function __construct(
        public UserRelationDefinition $definition,
        private ISchemaId $declaredIn,
        private string $schemaClass,
        public ?string $targetKey,
    ) {
    }
}
