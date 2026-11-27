<?php

namespace Warrant\DSL\Validation;

use Warrant\DSL\Imports\ImportResolver;
use Warrant\DSL\ISchemaCatalog;
use Warrant\DSL\Parsing\SyntaxProducer;

/**
 * What rule text is validated against, beyond the text itself: the schemas it
 * can name, whether its bindings' values are checked, where its imports are
 * looked for, and what produced it. The
 * producer says which schema the text's rules with no `for` header belong to and
 * whether they name their abilities; it is the one the text's source had when
 * the text was validated, which {@see \Warrant\DSL\Parsing\ASTNodes\ValidSyntax}
 * fills in, since a source's producer is set again each time the text is handed
 * over.
 *
 * Two inputs that are {@see isSameAs()} the same validate any text alike.
 *
 * @internal
 */
final readonly class ValidationInput
{
    /**
     * @param ISchemaCatalog|null $catalog Where the schema each `for` header
     *   names is found, and the schemas cross-schema references name; null when
     *   no schema can be known, so the text is held only to the rules of the
     *   language that need none, and no header is reported as unknown.
     * @param bool $checkBindingValues Whether each binding is checked against
     *   the value its source gives it: that it has one, that every value given
     *   is used, and that it can stand where it was written. Off where the text
     *   was read without its values, as an editor reads it.
     * @param SyntaxProducer|null $producer What produced the text when it was
     *   validated; null when nothing had handed it over.
     * @param ImportResolver|null $imports Where each import's path is looked
     *   for, so one naming no rule file is a mistake; null not to look, where
     *   there is no application to say where rule files are.
     */
    public function __construct(
        public ?ISchemaCatalog $catalog,
        public bool $checkBindingValues = true,
        public ?SyntaxProducer $producer = null,
        public ?ImportResolver $imports = null,
    ) {
    }

    /**
     * This input, with $producer as what produced the text.
     */
    public function withProducer(?SyntaxProducer $producer): self
    {
        return new self($this->catalog, $this->checkBindingValues, $producer, $this->imports);
    }

    /**
     * Whether $other validates any text as this does: an equal catalog, the same
     * binding checks and the same import resolver, and the same producer object,
     * since the arguments its invoking node passed in are skipped by identity.
     */
    public function isSameAs(self $other): bool
    {
        return $this->catalog == $other->catalog
            && $this->checkBindingValues === $other->checkBindingValues
            && $this->imports === $other->imports
            && $this->producer === $other->producer;
    }
}
