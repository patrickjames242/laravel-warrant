<?php

namespace App\Schemas;

use App\Models\Document;
use Warrant\DSL\Parsing\BoundSyntax;
use Warrant\Schema\Abilities\Ability;
use Warrant\Schema\Conditions\Row\RowConditionContext;
use Warrant\Schema\Conditions\Derived\DerivedCondition;
use Warrant\Schema\Context\RequiredContext;
use Warrant\Schema\Conditions\Row\RowCondition;
use Warrant\Schema\RuleTemplates\RuleTemplate;
use Warrant\Facades\Warrant;
use Warrant\DSL\Parsing\ASTNodes\WarrantSyntax;

/**
 * The documents users write and share.
 */
class DocumentSchema extends BaseSchema
{
    use ChecksTeams;

    public const model = Document::class;

    #[Ability(requiredContext: ['org'])]
    public const EDIT = 'edit';

    #[TenantAbility]
    public const ARCHIVE = 'archive';

    #[RequiredContext]
    public const ORG = 'org';

    /**
     * Whether the user wrote the document.
     */
    #[RowCondition]
    public function isOwner(RowConditionContext $c): mixed
    {
        return null;
    }

    #[RowCondition(key: 'in_folder')]
    public function insideFolder(RowConditionContext $c, int $folder): mixed
    {
        return null;
    }

    #[DerivedCondition]
    public function ownerOrTeam(mixed $team): WarrantSyntax
    {
        return Warrant::parse(new BoundSyntax('is_owner or in_team(:team)', ['team' => $team]));
    }

    /**
     * Owners may edit.
     */
    #[RuleTemplate]
    public function ownerEdits(): string
    {
        return <<<'WARRANT'
            if is_owner they can
            WARRANT;
    }

    public function rules(): string
    {
        return <<<WARRANT
            if is_owner they can view, edti
            if can(view for folders(@context folder)) they can view
            WARRANT;
    }

    #[RuleTemplate(callOncePerAbility: true)]
    public function sharedWith(\Warrant\Schema\RuleTemplates\RuleTemplateContext $context, mixed $team): WarrantSyntax
    {
        return Warrant::parse(new BoundSyntax('if in_team(:team) they can', ['team' => $team]));
    }

    /**
     * The folder the document is filed in.
     */
    #[\Warrant\Schema\Relations\RowRelationToOne(FolderSchema::class)]
    public function folder(\Warrant\Schema\Relations\RowRelationContext $c): mixed
    {
        return $c->relatedQuery;
    }

    /**
     * The folders the user created.
     */
    #[\Warrant\Schema\Relations\UserRelationToMany(FolderSchema::class, 'own_folders')]
    public function createdFolders(\Warrant\Schema\Relations\UserRelationContext $c): mixed
    {
        return $c->relatedQuery;
    }

    /**
     * The folder the user starts in.
     */
    #[\Warrant\Schema\Relations\UserRelationToOne(FolderSchema::class)]
    public function homeFolder(\Warrant\Schema\Relations\UserRelationContext $c): mixed
    {
        return $c->relatedQuery;
    }
}
