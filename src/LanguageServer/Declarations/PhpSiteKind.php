<?php

namespace Warrant\LanguageServer\Declarations;

/**
 * What a place in a PHP file that names a declaration is.
 */
enum PhpSiteKind
{
    /** The name a method is declared with. */
    case Method;

    /** The name a constant is declared with. */
    case Constant;

    /** The name a class or enum is declared with. */
    case ClassName;

    /**
     * The string an attribute is given as a condition's, template's or row
     * relation's key: `#[RowCondition(key: 'in_folder')]`.
     */
    case Key;

    /** The string a constant is given as its value: `const EDIT = 'edit'`. */
    case Value;

    /** Whether this is a name PHP itself declares, which PHP renames. */
    public function isPhpName(): bool
    {
        return $this === self::Method || $this === self::Constant || $this === self::ClassName;
    }
}
