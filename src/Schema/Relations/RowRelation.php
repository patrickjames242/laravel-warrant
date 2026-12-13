<?php

namespace Warrant\Schema\Relations;

use InvalidArgumentException;

/**
 * What every row relation attribute is: how a row of this schema reaches rows of
 * another. Rule text follows it by name, as in `can(view for its folder)`.
 *
 * A relation says how many rows it reaches by which attribute declares it,
 * {@see RowRelationToOne} or {@see RowRelationToMany}, because rule text must
 * say `any of` or `all of` before one that reaches many and must not before one
 * that reaches one. This class only holds what the two share, and is never
 * written as an attribute itself.
 */
abstract class RowRelation
{
    /**
     * @param class-string $schema The row schema whose rows the relation reaches.
     * @param string|null $key The name rule text uses after `its`: the method's
     *   name in snake case when omitted.
     */
    public function __construct(public string $schema, public ?string $key = null)
    {
        if ($this->key === '') {
            throw new InvalidArgumentException(sprintf('#[%s] key cannot be empty.', class_basename(static::class)));
        }
    }
}
