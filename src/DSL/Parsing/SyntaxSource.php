<?php

namespace Warrant\DSL\Parsing;

/**
 * Where syntax came from: the {@see SyntaxProducer} that handed it over, and,
 * when it was written as rule text, that text as it was handed over. Every node
 * parsed from one block of text is placed in the same source.
 *
 * The producer is what the backend received the syntax from, so the backend
 * sets it, on the source of the syntax it is handed, and sets it again each
 * time it is handed it. Until then there is none: application code makes
 * syntax, by a builder or a parse, before anything knows who will hand it over.
 *
 * Only the source of what is handed over is set. Parsed text shares that
 * source, and so does everything one builder makes, so all of it says what
 * handed it over. A node with a source of its own and no producer, as
 * {@see \Warrant\Builders\Ref} makes, belongs to the syntax holding it, and
 * that syntax's producer is its. A node whose source has a producer of its own
 * keeps it: the text of a raw condition inside built rules, or the arguments a
 * caller passed into what answered it.
 *
 * Whether syntax was written as text or built in code is its source's text,
 * not its producer.
 */
final class SyntaxSource
{
    /**
     * @param BoundSyntax|null $bound The syntax as it was handed over, with the
     *   values for its bindings; null for nodes built in code.
     * @param SyntaxProducer|null $producer What handed the syntax over; null
     *   until it is.
     */
    public function __construct(
        public readonly ?BoundSyntax $bound,
        private ?SyntaxProducer $producer = null,
    ) {}

    public function producer(): ?SyntaxProducer
    {
        return $this->producer;
    }

    public function setProducer(SyntaxProducer $producer): void
    {
        $this->producer = $producer;
    }

    /**
     * The file the syntax belongs to, which a relative `@import` in it is
     * relative to: the `.warrant` file it was read from, the PHP file that called
     * `warrant()` with it, the document an editor read it from, or the file
     * declaring the method that answered with it. That last is a trait's file for
     * a method a class takes from a trait. Null when it belongs to none.
     *
     * A plain string resolves against the method that returned it, which is not
     * where it was typed when one class builds the string and another returns
     * it; `warrant()` records where it was written.
     */
    public function file(): ?string
    {
        $file = $this->bound?->path
            ?? $this->bound?->calledInFile
            ?? $this->producer?->path
            ?? $this->producer?->answeringMethod()?->getFileName();

        return $file === false ? null : $file;
    }
}
