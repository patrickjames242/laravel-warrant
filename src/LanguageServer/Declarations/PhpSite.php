<?php

namespace Warrant\LanguageServer\Declarations;

/**
 * A place in a PHP file that names something the file declares, and the member
 * of the file that declares it.
 */
final readonly class PhpSite
{
    /**
     * @param PhpSiteKind $kind What the place is.
     * @param string $member The method or constant that declares what it names,
     *   or for a class, its fully qualified name: the member as
     *   {@see \Warrant\LanguageServer\Features\Usages::of()} takes it.
     * @param int $start Byte offset in the file where the name starts: for a
     *   string, its contents, after the opening quote.
     * @param int $end Byte offset just past where it ends.
     * @param string $text What is written there.
     */
    public function __construct(
        public PhpSiteKind $kind,
        public string $member,
        public int $start,
        public int $end,
        public string $text,
    ) {
    }
}
