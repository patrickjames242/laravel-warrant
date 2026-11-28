---
banner:
  content: 'Laravel Warrant is in <strong>beta</strong> and still being tested — expect API changes between releases. <a href="https://github.com/patrickjames242/laravel-warrant/issues">Report an issue</a>.'
title: Cheat sheet
description: One page covering the whole surface.
sidebar:
  order: 11
---

## A schema

```php
class DocumentSchema extends ModelSchema
{
    public const model = Document::class;

    #[Ability] public const VIEW = 'view';
    #[Ability(requiredContext: ['workspace_id'])] public const PUBLISH = 'publish';
    #[RequiredContext] public const TENANT = 'tenant_id';
    #[Constant] public const SALES_TEAM = 'sales';

    #[RowCondition]
    public function isMine(RowConditionContext $c): Builder
    {
        return $c->query->where($c->column('user_id'), $c->userColumn('id'));
    }

    #[GlobalCondition]
    public function isAdmin(GlobalConditionContext $c): Builder
    {
        return $c->query->where($c->userColumn('is_admin'), true);
    }

    #[DerivedCondition]
    public function canEdit(): string
    {
        return 'is_mine or is_admin';
    }

    #[RuleTemplate]
    public function requiresApproval(): string
    {
        return "if not is_approved they cannot because 'Needs approval.'";
    }

    #[RowRelation(FolderSchema::class)]
    public function folder(RowRelationContext $c): Builder
    {
        return $c->relatedQuery->where($c->relatedColumn('id'), $c->ownColumn('folder_id'));
    }

    public function rules(RuleProviderContext $context): string
    {
        return 'if is_suspended they cannot *';
    }

    public function defaultContext(): array
    {
        return ['tenant_id' => app(Tenancy::class)->currentId()];
    }
}
```

## A global schema

```php
class TenancySchema extends GlobalSchema
{
    #[GlobalCondition]
    public function inCurrentTenant(GlobalConditionContext $c): Builder
    {
        return $c->query->where($c->userColumn('tenant_id'), $c->context['tenant_id']);
    }

    #[RuleTemplate]
    public function tenantOnly(): string
    {
        return 'if in_current_tenant they can';   // names looked up in the globals alone, no `for` header
    }
}
```

```warrant
if is_mine and in_current_tenant they can view   # own schema first, then each global in order
@include tenant_only for edit
```

## Rules

```warrant
if is_mine they can view, update
if is_locked they cannot update because 'This document is locked.'
if is_admin they can *

can they view {
    if is_public they can
    if is_confidential they cannot
}

when is_published {
    if is_member they can view
} otherwise {
    they cannot view because 'Not published.'
}

if is_mine and not is_locked they can update
if is_manager and (in_team('sales') or in_team('eng')) they can approve

if in_workspace(@context workspace_id) they can view
if matches(@column pay_period_id) they can view
if matches(@sql "select id from settings limit 1") they can view
if is_editor they can view, :editing
if in_team(sales_team) they can view, publish
if in_team(billing.finance_team) they can view

if can(view for folders(@column folder_id)) they can view
if check(is_open for pay_periods(@context period_id)) they can submit
if can(view for folders(@context f) with tenant_id = @context t) they can view
if can(view for its folder) they can view
if can(edit for all of its documents) they can archive
if can(read) they can comment

@include requires_approval for view, edit
```

A rule file, imports first:

```warrant
@import ./roles/editor
@import /resources/rules/shared/tenancy
@import @shared/billing

when in_current_tenant {      # a global schema's conditions only
    @import ./documents.tenant
}

for documents {
    if is_mine they can view
}
```

## Checks

```php
Warrant::can('update', $document);
Warrant::canAny(['view', 'approve'], $document);
Warrant::cannot('delete', $document);
Warrant::authorize('update', $document);
Warrant::abilities($document);
Warrant::can('create', Document::class);
Warrant::can('update', $document, ['workspace_id' => 'ws-1']);
Warrant::can('update', $document, user: $other);

$user->can('view', $document);
$user->warrant()->can('view', $document);
DocumentSchema::guard($user)->can('view', 42);
```

## Queries

```php
Document::query()->userHasAbility('view')->paginate();
Document::query()->userHasAbility(['a','b'], matchMode: AbilityMatchMode::ANY)->get();
Document::query()->selectUserAbilities(onlyAbilities: ['update'])->get();
$document->loadUserAbilities();

$guard = Warrant::forSchema(Document::class, $user);
$guard->filterQuery($query, 'view');
$guard->compileGate($query, 'view')->decision();
```

## Reachability

```php
Warrant::reachabilityOf(Document::class, 'update');   // NEVER | MAYBE | ALWAYS
Warrant::couldEverHave(Document::class, 'update');
Warrant::alwaysHas(Document::class, 'view');
Warrant::neverHas(Document::class, 'delete');
Warrant::possibleAbilities(Document::class);
Warrant::guaranteedAbilities(Document::class);
Warrant::impossibleAbilities(Document::class);
```

## Middleware

```php
WarrantMiddleware::string('document', 'view');
WarrantMiddleware::canCreate('documents');
WarrantMiddleware::guard('documents', 'view', fn () => Route::get(...));
WarrantMiddleware::couldEver('documents', 'view');
WarrantMiddleware::always('documents', 'create');
WarrantMiddleware::never('documents', 'approve');
```

## Rules as data

```php
Warrant::parse(warrant($text, $bindings))->validate()->scopedTo('documents');
Warrant::parse('for documents { if is_mine they can view }')->validate()->ruleSet();
Warrant::parse('if is_mine they can view')->validate()->rule();
Warrant::parse('is_owner or is_admin')->validate()->conditionExpression();
Build::ruleSet('documents', fn ($rule) => $rule()->if('is_mine')->theyCan('view'));
Warrant::parse("for documents {\n{$text}\n}")->validate();
(new WarrantSyntax([$set]))->validate()->toSyntax();
(new WarrantSyntax([$set]))->validate()->toBoundSyntax();

$file = Warrant::parseFile(base_path('warrant/editor.warrant'))->validate();
$file->forSchema('documents');
$file->schemaKeys();

warrant($text, $bindings);                     // a BoundSyntax: text and its values, for rules() or Warrant::parse
warrant_file(base_path('warrant/editor'));     // the same, read from a file, .warrant optional
warrant_import('./rules/editor');              // an @import written in PHP, for rules() or the provider

return [$ruleA, $textB, $builder];             // rules() joins a list of any of these
```

## Builder

```php
Build::rule()
    ->if('is_mine')
    ->orIf(fn ($c) => $c->if('is_manager')->andIf('in_region'))
    ->andIfCan(Build::can('view')->for('folders', Ref::column('folder_id')))
    ->andIfCheck(Build::check('is_open')->for('pay_periods', Ref::context('period_id')))
    ->andIfNotRaw('is_archived or is_locked')
    ->when($isAdmin, fn ($r) => $r->theyCan('*'), fn ($r) => $r->theyCan('view'))
    ->theyCannotBecause('delete', 'Not allowed.');

$visible = Build::condition()->if('is_public')->orIf('is_mine');
Build::rule()->if($visible)->ifNot(Build::can('manage')->for('departments', Ref::context('department_id')))->theyCan('view');
Build::rule()->ifCheck(fn ($check) => $check->if('is_open')->andIfNot('is_locked')->for('pay_periods', Ref::column('pay_period_id')));
Build::rule()->ifCan(Build::can('view')->its('folder'))->theyCan('view');
Build::rule()->ifCan(Build::can('edit')->allOfIts('documents'))->theyCan('archive');
Build::rule()->ifCheck(Build::check('is_staffed')->forAllOf('shift_days', Ref::column('team_id')))->theyCan('publish');

Build::ruleSet('documents', function ($rule) {
    $rule()->if('is_mine')->theyCan('view');
    $rule->include('requires_approval', ['manager'])->for('publish');
});
Build::ruleSet(fn ($rule) => $rule()->if('is_owner')->theyCan());   // headless, for a template

Ref::context('year');
Ref::column('pay_period_id');
Ref::column('timesheets', 'pay_period_id');
Ref::sql('select 1');
new NoRow;
```

## Introspection

```php
(new WarrantSyntax(Warrant::forSchema(Document::class, $user)->expandedRuleSet()->ruleNodes()))->validateWithoutSchemas()->toSyntax();
Warrant::registry()->registeredSchemas();
Warrant::registry()->resolveSchemaKeyOrFail(Document::class);

$schema = new DocumentSchema;

$schema->abilityNames();
$schema->rowConditions();
$schema->globalConditions();
$schema->derivedConditions();
$schema->requiredContextKeys();
$schema instanceof IRowSchema;   // has rows
```

## Flushing

```php
Warrant::flush($user);   // one user
Warrant::flush();        // everyone
```

## Config

```php
'rule_provider' => App\Warrant\DatabaseRuleProvider::class,
'schemas'       => ['documents' => App\Warrant\DocumentSchema::class],
'global'        => [App\Warrant\TenancySchema::class],   // searched in this order, no keys
'register_gate' => true,
'imports'       => ['base_path' => base_path(), 'aliases' => ['@shared' => base_path('resources/rules/shared')]],
```
