<?php

namespace LibraryApp\Schemas;

use Warrant\Schema\Abilities\Ability;
use Warrant\Schema\Conditions\Row\RowCondition;
use Warrant\Schema\Conditions\Row\RowConditionContext;
use Warrant\Schema\Constants\Constant;
use Warrant\Schema\Relations\RowRelationContext;
use Warrant\Schema\Relations\RowRelationToOne;
use Warrant\Schema\RuleTemplates\RuleTemplate;
use Warrant\Schema\RuleTemplates\RuleTemplateContext;

final class PageSchema extends PageBase implements PageConstants
{
    use DeclaresPageConstants;

    public const model = 'LibraryApp\Models\Page';

    public const NAME_SOURCE = 'renamed';

    #[Ability]
    public const VIEW = 'view';

    #[Ability]
    public const EDIT = 'edit';

    #[Constant]
    public const SHARED = 'pages';

    #[Constant]
    public const EDITORS = [self::VIEW, self::EDIT];

    #[Constant(self::NAME_SOURCE)]
    public const FROM_EXPRESSION = 'expression';

    #[Constant]
    public const HEX = 0x1F;

    #[Constant]
    public const BIG = 1_000;

    #[Constant]
    public const KEYED = ['a' => self::VIEW];

    #[Constant]
    public const COMPUTED = 'com'.'puted';

    #[Constant]
    public const NOTHING = null;

    #[Constant]
    public const SPREAD_KEYED = [...self::KEYED];

    #[Constant]
    public const HOLDS_COMPUTED = [self::COMPUTED, 'x'];

    #[Constant]
    public const SPREAD_LIST = [...self::EDITORS, 'archive'];

    #[Constant]
    public const UNICODE = "caf\u{e9}";

    #[Constant('in_scope')]
    public const NAMED_LIKE_A_CONDITION = 'scope';

    #[RowCondition]
    public function inScope(RowConditionContext $c, mixed $scope): mixed
    {
        return null;
    }

    #[RowRelationToOne(ShelfSchema::class)]
    public function shelf(RowRelationContext $c): mixed
    {
        return $c->relatedQuery;
    }

    #[Constant]
    public const OCTAL = 0o17;

    #[Constant]
    public const LEGACY_OCTAL = 017;

    #[Constant]
    public const BINARY = 0b101;

    #[Constant]
    public const RATIO = 1_000.5;

    #[Constant]
    public const HUGE = 0xFFFFFFFFFFFFFFFF;

    #[Constant]
    public const NULLS = [null, 'x'];

    #[Constant]
    public const DOLLAR = "a\$b";

    #[Constant]
    private const OWN_PRIVATE = 'own';

    #[Constant(ShelfSchema::LABEL)]
    public const NAMED_FROM_SHELF = 'shelf-named';

    #[Constant('named_'.'by_expression')]
    public const NAMED_BY_EXPRESSION = 'expression-named';

    public const CONDITION_KEY = 'on_page';

    public const TEMPLATE_KEY = 'page_template';

    public const ONCE = true;

    public const SHELF_SCHEMA = ShelfSchema::class;

    public const RELATION_KEY = 'home_shelf';

    public const PUBLISH_CONTEXT = ['tenant'];

    #[Ability(requiredContext: self::PUBLISH_CONTEXT)]
    public const PUBLISH = 'publish';

    #[RowCondition(self::CONDITION_KEY)]
    public function keyedByConstant(RowConditionContext $c): mixed
    {
        return null;
    }

    #[RowCondition('keyed_'.'by_expression')]
    public function keyedByExpression(RowConditionContext $c): mixed
    {
        return null;
    }

    #[RuleTemplate(self::TEMPLATE_KEY, callOncePerAbility: self::ONCE)]
    public function templateKeyedByConstant(RuleTemplateContext $context): string
    {
        return 'if on_page they can';
    }

    #[RowRelationToOne(self::SHELF_SCHEMA, self::RELATION_KEY)]
    public function relationKeyedByConstant(RowRelationContext $c): mixed
    {
        return $c->relatedQuery;
    }

    #[RuleTemplate('tpl_'.'by_expression')]
    public function templateKeyedByExpression(RuleTemplateContext $context): string
    {
        return 'if on_page they can';
    }

    #[RowRelationToOne(ShelfSchema::class, 'rel_'.'by_expression')]
    public function relationKeyedByExpression(RowRelationContext $c): mixed
    {
        return $c->relatedQuery;
    }

    #[RowCondition(ShelfSchema::PAGE_CONDITION_KEY)]
    public function keyedFromAnotherClass(RowConditionContext $c): mixed
    {
        return null;
    }

    #[RowCondition(self::INTERFACE_CONDITION_KEY)]
    public function keyedFromInterface(RowConditionContext $c): mixed
    {
        return null;
    }

    #[RuleTemplate(self::PARENT_TEMPLATE_KEY)]
    public function templateKeyedFromParent(RuleTemplateContext $context): string
    {
        return 'if on_page they can';
    }

    public const NAMED_CONDITION_KEY = 'named_condition';

    public const NAMED_RELATION_KEY = 'named_relation';

    public const POSITIONAL_TEMPLATE_KEY = 'positional_template';

    public const ARCHIVE_CONTEXT = ['tenant', 'region'];

    public const REGION_KEY = 'region';

    #[RowCondition(key: self::NAMED_CONDITION_KEY)]
    public function keyedByNamedArgument(RowConditionContext $c): mixed
    {
        return null;
    }

    #[RowRelationToOne(schema: self::SHELF_SCHEMA, key: self::NAMED_RELATION_KEY)]
    public function relationByNamedArguments(RowRelationContext $c): mixed
    {
        return $c->relatedQuery;
    }

    #[RuleTemplate(self::POSITIONAL_TEMPLATE_KEY, self::ONCE)]
    public function templateWithPositionalOnce(RuleTemplateContext $context): string
    {
        return 'if on_page they can';
    }

    #[Ability(self::ARCHIVE_CONTEXT)]
    public const ARCHIVE = 'archive';

    #[Ability(requiredContext: [self::REGION_KEY])]
    public const MOVE = 'move';
}
