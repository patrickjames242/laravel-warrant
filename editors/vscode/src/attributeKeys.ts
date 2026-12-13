/**
 * Which method an attribute's string key names, read from the PHP text alone.
 * It takes no editor types, so it runs, and is tested, outside VS Code.
 */

/** The method the attribute ending before this text belongs to. */
const METHOD_AFTER_ATTRIBUTE = /^[^;{}]*?\bfunction\s+&?\s*([A-Za-z_]\w*)\s*\(/

/** How far around a string an attribute and the method it belongs to are looked for. */
export const REACH = 600

/** The relation attributes, by the full names a `use` imports them by. */
const RELATION_ATTRIBUTES = ['RowRelationToOne', 'RowRelationToMany', 'UserRelationToOne', 'UserRelationToMany']
  .map((name) => `warrant\\schema\\relations\\${name.toLowerCase()}`)

/**
 * The method whose attribute is given the string between `start`, its opening
 * quote, and `end`, just past its closing quote, as its key; undefined when the
 * string is no attribute's key.
 *
 * A key is an attribute's first argument, or its `key:`. A row or user relation's
 * attribute, such as `#[RowRelationToOne]` or `#[UserRelationToMany]`, names its
 * schema first, so its key by position is the second argument, after the
 * `::class`.
 */
export function keyedMethod(text: string, start: number, end: number): string | undefined {
  const before = text.slice(Math.max(0, start - REACH), start)

  if (!before.includes('#[')) {
    return undefined
  }

  const attribute = before.slice(before.lastIndexOf('#['))
  const isKey = !/[;{}\]]/.test(attribute.slice(2)) &&
    (/^#\[\s*\\?[\w\\]+\s*\(\s*$/.test(attribute) || /[(,]\s*key\s*:\s*$/.test(attribute) ||
      new RegExp(`^#\\[\\s*\\\\?(?:[\\w\\\\]*\\\\)?(?:${relationAttributeNames(text)})\\s*\\(\\s*\\\\?[\\w\\\\]+::class\\s*,\\s*$`, 'i').test(attribute))

  return isKey ? METHOD_AFTER_ATTRIBUTE.exec(text.slice(end, end + REACH))?.[1] : undefined
}

/**
 * The names `text` may write a row or user relation's attribute by, as a
 * pattern's alternatives: their own, and any alias a `use` gives one, in a `use`
 * of one class, of several, or of a group in braces.
 */
export function relationAttributeNames(text: string): string {
  const names = ['RowRelationToOne', 'RowRelationToMany', 'UserRelationToOne', 'UserRelationToMany']

  for (const statement of text.matchAll(/\buse\s+([^;{]*)(?:\{([^}]*)\})?\s*;/g)) {
    const group = statement.at(2)
    const [prefix, imports] = group === undefined ? ['', statement[1]] : [statement[1].trim(), group]

    for (const imported of imports.split(',')) {
      const named = /^\s*\\?([\w\\]+)\s+as\s+(\w+)\s*$/i.exec(imported)

      if (named !== null && RELATION_ATTRIBUTES.includes((prefix + named[1]).replace(/^\\/, '').toLowerCase())) {
        names.push(named[2])
      }
    }
  }

  return names.join('|')
}
