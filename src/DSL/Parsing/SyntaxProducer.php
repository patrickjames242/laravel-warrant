<?php

namespace Warrant\DSL\Parsing;

use InvalidArgumentException;
use ReflectionException;
use ReflectionMethod;
use Warrant\DSL\Parsing\ASTNodes\ConditionNode;
use Warrant\DSL\Parsing\ASTNodes\ImportNode;
use Warrant\DSL\Parsing\ASTNodes\IncludeInvocationNode;
use Warrant\DSL\Parsing\Positions\SourcePosition;
use Warrant\DSL\Validation\GenericMode;

/**
 * What produced a block of rule syntax: what answered with it, and for what.
 * Only what parses the syntax knows this, so the code that writes rule syntax
 * never says it; the backend fills it in as it reads the syntax.
 *
 * Made only through a constructor for its {@see SyntaxProducerKind}, so each
 * kind carries exactly the details that identify it. What produced the syntax
 * also says what it is validated as: the schema its rules with no `for` header
 * belong to, whether they name their abilities, and where the names in it are
 * looked up.
 */
final readonly class SyntaxProducer
{
    /**
     * @param string|null $schemaKey The key of the schema the syntax is for: the
     *   one its rules or condition with no `for` header belong to. For a
     *   template, that is the schema whose `@include` placed it, whose abilities
     *   its rules take. For a derived condition, it is the schema whose rules
     *   reached it. Null when no schema is known.
     * @param string|null $schemaClass The schema whose method answered, which
     *   decides where the names in the syntax are looked up: in that schema and
     *   then the global schemas, or, when it is a global schema, in the global
     *   schemas alone. It is the class registered under $schemaKey unless a
     *   global schema answered, since a global has no key. Null for the kinds no
     *   schema answers for.
     * @param string|null $key The template or derived condition key.
     * @param string|null $methodName The schema method that answered.
     * @param string|null $providerClass The rule provider that answered, or the
     *   import middleware.
     * @param string|null $path The document the language server read, or the
     *   rule file an `@import` brought in.
     * @param ConditionNode|IncludeInvocationNode|ImportNode|null $invokedBy The
     *   `@include` or condition whose answer the syntax is, with the arguments it
     *   passed in, or the `@import` that brought the syntax's file in; null for
     *   the kinds nothing invokes.
     */
    private function __construct(
        public SyntaxProducerKind $kind,
        public ?string $schemaKey = null,
        public ?string $schemaClass = null,
        public ?string $key = null,
        public ?string $methodName = null,
        public ?string $providerClass = null,
        public ?string $path = null,
        public ConditionNode|IncludeInvocationNode|ImportNode|null $invokedBy = null,
    ) {}

    public static function schemaRules(string $schemaKey, string $schemaClass): self
    {
        return new self(SyntaxProducerKind::SchemaRules, $schemaKey, schemaClass: $schemaClass);
    }

    /**
     * @param string $schemaKey The schema the provider answered with rules for.
     */
    public static function ruleProvider(string $schemaKey, string $providerClass): self
    {
        return new self(SyntaxProducerKind::RuleProvider, $schemaKey, providerClass: $providerClass);
    }

    public static function ruleTemplate(
        string $schemaKey,
        string $schemaClass,
        string $templateKey,
        string $methodName,
        IncludeInvocationNode $invokedBy,
    ): self {
        return new self(
            SyntaxProducerKind::RuleTemplate,
            $schemaKey,
            $schemaClass,
            $templateKey,
            $methodName,
            invokedBy: $invokedBy,
        );
    }

    public static function derivedCondition(
        string $schemaKey,
        string $schemaClass,
        string $conditionKey,
        string $methodName,
        ConditionNode $invokedBy,
    ): self {
        return new self(
            SyntaxProducerKind::DerivedCondition,
            $schemaKey,
            $schemaClass,
            $conditionKey,
            $methodName,
            invokedBy: $invokedBy,
        );
    }

    /**
     * Text a template or derived condition answers with, read by the language
     * server from the method that answers with it, where nothing has invoked it.
     *
     * @param SyntaxProducerKind $kind {@see SyntaxProducerKind::RuleTemplate} or
     *   {@see SyntaxProducerKind::DerivedCondition}.
     * @param string $path The document the language server read.
     * @param string|null $schemaKey The key of the schema the method is on; null
     *   for a global schema, which has none, or a schema not known.
     * @param string $schemaClass The method's class.
     * @param string $methodName The method.
     */
    public static function editorAnswer(
        SyntaxProducerKind $kind,
        string $path,
        ?string $schemaKey,
        string $schemaClass,
        string $methodName,
    ): self {
        if (! in_array($kind, [SyntaxProducerKind::RuleTemplate, SyntaxProducerKind::DerivedCondition], true)) {
            throw new InvalidArgumentException(sprintf('Only a template or derived condition answers with text; got %s.', $kind->name));
        }

        return new self($kind, $schemaKey, $schemaClass, methodName: $methodName, path: $path);
    }

    /**
     * A rule file $importedBy brought in, for the expansion of schema
     * $schemaKey. Its rules are that schema's, and the names in them are looked
     * up in it.
     *
     * @param string $path The rule file's real path.
     */
    public static function import(string $schemaKey, string $path, ImportNode $importedBy): self
    {
        return new self(SyntaxProducerKind::Import, $schemaKey, path: $path, invokedBy: $importedBy);
    }

    /**
     * Text an import middleware wrote around the rule file at $path, for the
     * expansion of schema $schemaKey: a condition it puts the file's rules
     * under, whose names are looked up in that schema.
     *
     * @param string $middlewareClass The middleware.
     */
    public static function importMiddleware(string $schemaKey, string $middlewareClass, string $path): self
    {
        return new self(SyntaxProducerKind::ImportMiddleware, $schemaKey, providerClass: $middlewareClass, path: $path);
    }

    public static function rawCondition(): self
    {
        return new self(SyntaxProducerKind::RawCondition);
    }

    /**
     * @param string|null $schemaKey The schema the document places the syntax
     *   in, when it says; null for none.
     */
    public static function editor(string $path, ?string $schemaKey = null): self
    {
        return new self(SyntaxProducerKind::Editor, $schemaKey, path: $path);
    }

    /**
     * The nodes the `@include` or condition that invoked this passed in: its
     * arguments, as the caller wrote them. They are the caller's, placed where
     * the caller produced them. An `@import` passes none.
     *
     * @return list<\Warrant\DSL\Parsing\ASTNodes\INode>
     */
    public function callerArguments(): array
    {
        return match (true) {
            $this->invokedBy instanceof ConditionNode => $this->invokedBy->parameters,
            $this->invokedBy instanceof IncludeInvocationNode => $this->invokedBy->arguments,
            default => [],
        };
    }

    /**
     * The method whose answer the syntax is: a schema's or rule provider's
     * `rules()`, or the method of a rule template or derived condition. Null for
     * syntax no method answered with, or one that cannot be found.
     */
    public function answeringMethod(): ?ReflectionMethod
    {
        [$class, $method] = match ($this->kind) {
            SyntaxProducerKind::SchemaRules => [$this->schemaClass, 'rules'],
            SyntaxProducerKind::RuleProvider => [$this->providerClass, 'rules'],
            SyntaxProducerKind::RuleTemplate, SyntaxProducerKind::DerivedCondition => [$this->schemaClass, $this->methodName],
            default => [null, null],
        };

        if ($class === null || $method === null) {
            return null;
        }

        try {
            return new ReflectionMethod($class, $method);
        } catch (ReflectionException) {
            return null;
        }
    }

    /**
     * What answered with the syntax, in words, as an error message opens with it.
     */
    public function describe(): string
    {
        return match ($this->kind) {
            SyntaxProducerKind::SchemaRules => sprintf('The rules() of schema [%s]', $this->schemaClass),
            SyntaxProducerKind::RuleProvider => 'The rule provider',
            SyntaxProducerKind::RuleTemplate => sprintf('Rule template [%s::%s]', $this->schemaClass, $this->methodName),
            SyntaxProducerKind::DerivedCondition => sprintf('Derived condition [%s::%s]', $this->schemaClass, $this->methodName),
            SyntaxProducerKind::Import => sprintf('The rule file [%s], imported %s', $this->path, $this->importedAt()),
            SyntaxProducerKind::ImportMiddleware => sprintf('The import middleware [%s], on the rule file [%s]', $this->providerClass, $this->path),
            SyntaxProducerKind::RawCondition => 'A raw condition',
            SyntaxProducerKind::Editor => sprintf('The rule text in [%s]', $this->path),
        };
    }

    /**
     * Where the `@import` that brought this file in is written, and what brought
     * that text in, back to what handed the first text over: `at [b.warrant:2],
     * imported at [a.warrant:1] from the rules() of schema [X]`, or `on line 1
     * of the rules() of schema [X]` for an import in a string.
     */
    private function importedAt(): string
    {
        $source = $this->invokedBy->location->source;
        $span = $this->invokedBy->location->span;
        $line = $source->bound === null || $span === null ? 1 : SourcePosition::at($source->bound->syntax, $span->offset)->line;
        $importer = $source->producer();

        if ($source->bound?->path === null) {
            return sprintf('on line %d of %s', $line, $importer === null ? 'rule text' : lcfirst($importer->describe()));
        }

        $at = sprintf('at [%s:%d]', $source->bound->path, $line);

        return match (true) {
            $importer === null => $at,
            $importer->kind === SyntaxProducerKind::Import => $at.', imported '.$importer->importedAt(),
            default => $at.' from '.lcfirst($importer->describe()),
        };
    }

    /**
     * Whether the rules this answered with name their abilities, under a `for`
     * header or not: a template's leave them to the `@include` that places them, a
     * schema's rules, a rule provider's and a rule file's name them, and anything else may do
     * either, so long as all of them do the same.
     */
    public function genericMode(): GenericMode
    {
        return match ($this->kind) {
            SyntaxProducerKind::RuleTemplate => GenericMode::RequireGeneric,
            SyntaxProducerKind::SchemaRules, SyntaxProducerKind::RuleProvider, SyntaxProducerKind::Import => GenericMode::RequireNotGeneric,
            default => GenericMode::Either,
        };
    }
}
