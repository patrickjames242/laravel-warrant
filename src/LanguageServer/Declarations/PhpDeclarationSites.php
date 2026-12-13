<?php

namespace Warrant\LanguageServer\Declarations;

/**
 * Where a PHP file writes the names of the conditions, templates, row
 * relations, abilities, constants and schemas it declares, read from its text.
 *
 * Each place found names a member as {@see \Warrant\LanguageServer\Features\Usages}
 * knows it, by the method or constant or the schema's class, and Usages says
 * whether that member declares anything. So a place found here that names a
 * member declaring nothing costs one lookup that finds nothing, never a wrong
 * answer.
 */
final class PhpDeclarationSites
{
    /** A PHP name, as a byte pattern. */
    private const IDENTIFIER = '/[A-Za-z_\x80-\xff][\w\x80-\xff]*/';

    /** A single- or double-quoted PHP string on one line. */
    private const STRING = '/\'(?:[^\'\\\\\n]|\\\\.)*\'|"(?:[^"\\\\\n]|\\\\.)*"/';

    /** A constant's declaration up to its name, with the type PHP 8.3 lets it have. */
    private const CONST_BEFORE_NAME = '/\bconst\s+(?:[\w\\\\?|]+\s+)?$/';

    /** A constant's declaration up to its value, naming the constant. */
    private const CONST_BEFORE_VALUE = '/\bconst\s+(?:[\w\\\\?|]+\s+)?([A-Za-z_]\w*)\s*=\s*$/';

    /** The method the attribute ending before this text belongs to. */
    private const METHOD_AFTER_ATTRIBUTE = '/^[^;{}]*?\bfunction\s+&?\s*([A-Za-z_]\w*)\s*\(/';

    /** How far around a string, in bytes, an attribute and the method it belongs to are looked for. */
    private const REACH = 600;

    /**
     * The place at byte $offset of $text that names a member, or null when the
     * offset is on none: the name of a method, constant or class, a key given
     * to an attribute, or a constant's value.
     *
     * @param string $text A PHP file.
     * @param int $offset A byte offset in it.
     */
    public static function at(string $text, int $offset): ?PhpSite
    {
        $lineStart = self::lineStart($text, $offset);
        $lineEnd = strpos($text, "\n", $offset);
        $line = substr($text, $lineStart, ($lineEnd === false ? strlen($text) : $lineEnd) - $lineStart);
        $column = $offset - $lineStart;

        preg_match_all(self::STRING, $line, $strings, PREG_OFFSET_CAPTURE);

        foreach ($strings[0] as [$string, $start]) {
            if ($column > $start && $column < $start + strlen($string)) {
                return self::stringSite($text, $lineStart + $start + 1, $lineStart + $start + strlen($string) - 1);
            }
        }

        preg_match_all(self::IDENTIFIER, $line, $words, PREG_OFFSET_CAPTURE);

        foreach ($words[0] as [$word, $start]) {
            if ($column < $start || $column > $start + strlen($word)) {
                continue;
            }

            $before = substr($line, 0, $start);
            $wordStart = $lineStart + $start;
            $wordEnd = $wordStart + strlen($word);

            if (preg_match('/\bfunction\s+&?\s*$/', $before) === 1) {
                return new PhpSite(PhpSiteKind::Method, $word, $wordStart, $wordEnd, $word);
            }

            if (preg_match(self::CONST_BEFORE_NAME, $before) === 1) {
                return new PhpSite(PhpSiteKind::Constant, $word, $wordStart, $wordEnd, $word);
            }

            if (self::declaresClassAfter($before)) {
                return new PhpSite(PhpSiteKind::ClassName, self::qualified($text, $word), $wordStart, $wordEnd, $word);
            }

            return null;
        }

        return null;
    }

    /**
     * The places in $text that may name a declaration: the name of each method
     * and constant carrying an attribute, and of each class.
     *
     * @param string $text A PHP file.
     * @return list<PhpSite>
     */
    public static function in(string $text): array
    {
        $found = [];

        preg_match_all('/\bfunction\s+&?\s*([A-Za-z_]\w*)\s*\(/', $text, $methods, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

        foreach ($methods as $match) {
            if (self::hasAttribute($text, $match[0][1])) {
                $found[] = new PhpSite(PhpSiteKind::Method, $match[1][0], $match[1][1], $match[1][1] + strlen($match[1][0]), $match[1][0]);
            }
        }

        preg_match_all('/\bconst\s+(?:[\w\\\\?|]+\s+)?([A-Za-z_]\w*)\s*=/', $text, $constants, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

        foreach ($constants as $match) {
            if (self::hasAttribute($text, $match[0][1])) {
                $found[] = new PhpSite(PhpSiteKind::Constant, $match[1][0], $match[1][1], $match[1][1] + strlen($match[1][0]), $match[1][0]);
            }
        }

        preg_match_all('/\bclass\s+([A-Za-z_]\w*)/', $text, $classes, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

        foreach ($classes as $match) {
            $name = $match[1][0];

            if (! in_array($name, ['extends', 'implements'], true) && self::declaresClassAfter(substr($text, max(0, $match[0][1] - self::REACH), min(self::REACH, $match[0][1])).'class ')) {
                $found[] = new PhpSite(PhpSiteKind::ClassName, self::qualified($text, $name), $match[1][1], $match[1][1] + strlen($name), $name);
            }
        }

        usort($found, static fn (PhpSite $a, PhpSite $b): int => $a->start <=> $b->start);

        return $found;
    }

    /**
     * Where $text writes the name of the $kind that $member declares and rule
     * text calls $name: an ability constant's value, or failing that the
     * constant; a constant's constant; a condition's, template's, row
     * relation's or user relation's key, when its attribute gives one, or else its method; a
     * schema's class. Null when $member is not found.
     *
     * @param string $text The PHP file that declares it.
     * @param string $kind What it is, as {@see \Warrant\LanguageServer\Features\Usages} names it.
     * @param string $member The method or constant that declares it, or the
     *   schema's fully qualified class.
     * @param string $name Its name in rule text.
     */
    public static function of(string $text, string $kind, string $member, string $name): ?PhpSite
    {
        if ($kind === 'schema') {
            $short = substr($member, (int) strrpos('\\'.$member, '\\'));

            return preg_match('/\bclass\s+('.preg_quote($short, '/').')\b/', $text, $match, PREG_OFFSET_CAPTURE) === 1
                ? new PhpSite(PhpSiteKind::ClassName, $member, $match[1][1], $match[1][1] + strlen($short), $short)
                : null;
        }

        if ($kind === 'constant') {
            return preg_match('/\bconst\s+(?:[\w\\\\?|]+\s+)?('.preg_quote($member, '/').')\s*=/', $text, $match, PREG_OFFSET_CAPTURE) === 1
                ? new PhpSite(PhpSiteKind::Constant, $member, $match[1][1], $match[1][1] + strlen($member), $member)
                : null;
        }

        if ($kind === 'ability') {
            if (preg_match('/\bconst\s+(?:[\w\\\\?|]+\s+)?('.preg_quote($member, '/').')\s*=\s*([\'"])((?:(?!\2)[^\\\\]|\\\\.)*)\2/', $text, $match, PREG_OFFSET_CAPTURE) !== 1) {
                return null;
            }

            return $match[3][0] === $name
                ? new PhpSite(PhpSiteKind::Value, $member, $match[3][1], $match[3][1] + strlen($name), $name)
                : new PhpSite(PhpSiteKind::Constant, $member, $match[1][1], $match[1][1] + strlen($member), $member);
        }

        if (preg_match('/\bfunction\s+&?\s*('.preg_quote($member, '/').')\s*\(/i', $text, $method, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $segmentStart = self::segmentStart($text, $method[0][1]);
        $attributes = substr($text, $segmentStart, $method[0][1] - $segmentStart);

        if (preg_match('/([\'"])'.preg_quote($name, '/').'\1/', $attributes, $key, PREG_OFFSET_CAPTURE) === 1) {
            $keyStart = $segmentStart + $key[0][1] + 1;
            $site = self::stringSite($text, $keyStart, $keyStart + strlen($name));

            if ($site?->kind === PhpSiteKind::Key) {
                return $site;
            }
        }

        return new PhpSite(PhpSiteKind::Method, $method[1][0], $method[1][1], $method[1][1] + strlen($method[1][0]), $method[1][0]);
    }

    /**
     * What the string whose contents run from $start to $end is: a condition's,
     * template's, row relation's or user relation's key, or an ability
     * constant's value. Null for any other string.
     *
     * A key is an attribute's first argument, or its `key:`. A relation attribute
     * names its schema first, so its key by position is the second argument,
     * after the `::class`.
     */
    private static function stringSite(string $text, int $start, int $end): ?PhpSite
    {
        $value = substr($text, $start, $end - $start);
        $quote = $start - 1;
        $before = substr($text, max(0, $quote - self::REACH), min(self::REACH, $quote));
        $lastLine = substr($before, (int) strrpos("\n".$before, "\n"));

        if (preg_match(self::CONST_BEFORE_VALUE, $lastLine, $constant) === 1) {
            return new PhpSite(PhpSiteKind::Value, $constant[1], $start, $end, $value);
        }

        $attributeStart = strrpos($before, '#[');

        if ($attributeStart === false) {
            return null;
        }

        $attribute = substr($before, $attributeStart);
        $isKey = preg_match('/[;{}\]]/', substr($attribute, 2)) !== 1 && (
            preg_match('/^#\[\s*\\\\?[\w\\\\]+\s*\(\s*$/', $attribute) === 1
            || preg_match('/[(,]\s*key\s*:\s*$/', $attribute) === 1
            || preg_match('/^#\[\s*\\\\?(?:[\w\\\\]*\\\\)?(?:'.self::relationAttributeNames($text).')\s*\(\s*\\\\?[\w\\\\]+::class\s*,\s*$/i', $attribute) === 1
        );

        if (! $isKey || preg_match(self::METHOD_AFTER_ATTRIBUTE, substr($text, $end + 1, self::REACH), $method) !== 1) {
            return null;
        }

        return new PhpSite(PhpSiteKind::Key, $method[1], $start, $end, $value);
    }

    /**
     * The names $text may write a relation attribute by, as a pattern's
     * alternatives: their own, and any alias a `use` gives one, in a `use` of one
     * class, of several, or of a group in braces.
     */
    private static function relationAttributeNames(string $text): string
    {
        $names = ['RowRelationToOne', 'RowRelationToMany', 'UserRelationToOne', 'UserRelationToMany'];
        $attributes = array_map(static fn (string $name): string => strtolower('warrant\\schema\\relations\\'.$name), $names);

        preg_match_all('/\buse\s+([^;{]*)(?:\{([^}]*)\})?\s*;/', $text, $statements, PREG_SET_ORDER);

        foreach ($statements as $statement) {
            [$prefix, $imports] = isset($statement[2]) ? [trim($statement[1]), $statement[2]] : ['', $statement[1]];

            foreach (explode(',', $imports) as $imported) {
                if (preg_match('/^\s*\\\\?([\w\\\\]+)\s+as\s+(\w+)\s*$/i', $imported, $named) === 1
                    && in_array(strtolower(ltrim($prefix.$named[1], '\\')), $attributes, true)) {
                    $names[] = $named[2];
                }
            }
        }

        return implode('|', $names);
    }

    /**
     * Whether a name written after $before is declared as a class or an enum:
     * not `Foo::class`, and not an anonymous `new class`.
     */
    private static function declaresClassAfter(string $before): bool
    {
        return preg_match('/\b(?:class|enum)\s+$/', $before) === 1
            && preg_match('/::\s*(?:class|enum)\s+$/', $before) !== 1
            && preg_match('/\bnew\s+class\s+$/', $before) !== 1;
    }

    /** Whether attributes are written between the member at $offset and the statement before it. */
    private static function hasAttribute(string $text, int $offset): bool
    {
        $start = self::segmentStart($text, $offset);

        return str_contains(substr($text, $start, $offset - $start), '#[');
    }

    /** Where the statement holding $offset starts: after the last `;`, `{` or `}` before it. */
    private static function segmentStart(string $text, int $offset): int
    {
        $from = max(0, $offset - self::REACH);
        $before = substr($text, $from, $offset - $from);
        $last = max(
            ($position = strrpos($before, ';')) === false ? -1 : $position,
            ($position = strrpos($before, '{')) === false ? -1 : $position,
            ($position = strrpos($before, '}')) === false ? -1 : $position,
        );

        return $from + $last + 1;
    }

    /** Where the line holding $offset starts. */
    private static function lineStart(string $text, int $offset): int
    {
        $break = $offset === 0 ? false : strrpos($text, "\n", $offset - strlen($text) - 1);

        return $break === false ? 0 : $break + 1;
    }

    /** $name qualified by the namespace $text declares. */
    private static function qualified(string $text, string $name): string
    {
        return preg_match('/^\s*namespace\s+([\w\\\\]+)\s*[;{]/m', $text, $namespace) === 1 ? $namespace[1].'\\'.$name : $name;
    }
}
