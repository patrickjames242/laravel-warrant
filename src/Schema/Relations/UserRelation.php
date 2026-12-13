<?php

namespace Warrant\Schema\Relations;

use InvalidArgumentException;

/**
 * What every user relation attribute is: how the user a check is for reaches
 * rows of another schema. Rule text follows it by name, as in
 * `can(edit for their role)`.
 *
 * A relation says how many rows it reaches by which attribute declares it,
 * {@see UserRelationToOne} or {@see UserRelationToMany}, because rule text must
 * say `any of` or `all of` before one that reaches many and must not before one
 * that reaches one. This class only holds what the two share, and is never
 * written as an attribute itself.
 *
 * A user relation starts from the user, not from a row, so any schema may
 * declare one, a global schema included.
 */
abstract class UserRelation
{
    /**
     * @param class-string $schema The row schema whose rows the relation reaches.
     * @param string|null $key The name rule text uses after `their`: the method's
     *   name in snake case when omitted.
     */
    public function __construct(public string $schema, public ?string $key = null)
    {
        if ($this->key === '') {
            throw new InvalidArgumentException(sprintf('#[%s] key cannot be empty.', class_basename(static::class)));
        }
    }
}
