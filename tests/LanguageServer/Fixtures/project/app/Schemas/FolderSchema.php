<?php

namespace App\Schemas;

use Warrant\Schema\Abilities\Ability;
use Warrant\Schema\Conditions\Row\RowCondition;
use Warrant\Schema\Conditions\Row\RowConditionContext;

final class FolderSchema extends BaseSchema
{
    public const model = 'App\Models\Folder';

    #[Ability]
    public const SHARE = 'share';

    #[RowCondition]
    public function isShared(RowConditionContext $c): mixed
    {
        return null;
    }

    public function matchKey(RowConditionContext $c, mixed $team, mixed $slug): mixed
    {
        return null;
    }

    #[\Warrant\Schema\Relations\RowRelationToMany(DocumentSchema::class, 'docs')]
    public function documents(\Warrant\Schema\Relations\RowRelationContext $c): mixed
    {
        return $c->relatedQuery;
    }

    /**
     * The documents the user wrote, named like the folder's own.
     */
    #[\Warrant\Schema\Relations\UserRelationToMany(DocumentSchema::class, 'docs')]
    public function writtenDocuments(\Warrant\Schema\Relations\UserRelationContext $c): mixed
    {
        return $c->relatedQuery;
    }
}
