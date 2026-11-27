/** `plain` leaves every token uncoloured, for text such as an error message. */
export type Language = 'rule' | 'php' | 'sql' | 'plain'

export type TokenKind =
  | 'keyword'
  | 'variable'
  | 'property'
  | 'function'
  | 'class'
  | 'string'
  | 'comment'
  | 'punctuation'
  | 'number'
  | 'text'

export interface Token {
  text: string
  kind: TokenKind
  weight: 400 | 500 | 600
}

export interface Line {
  tokens: Token[]
}

const RULE_KEYWORDS = new Set(['if', 'when', 'otherwise', 'they', 'can', 'cannot', 'because', 'check', 'and', 'or', 'not', 'for', 'with', 'as', 'its', 'any', 'all', 'of'])
const RULE_CONSTANTS = new Set(['true', 'false', 'null'])
const PHP_KEYWORDS = new Set([
  'public',
  'function',
  'return',
  'if',
  'fn',
  'use',
  'new',
  'true',
  'false',
  'null',
  'static',
  'class',
  'extends',
  'const',
  'bool',
  'match',
  'implements',
  'unless',
  'private',
  'protected',
  'abstract',
  'final',
  'readonly',
  'interface',
  'trait',
  'enum',
  'case',
  'default',
  'else',
  'foreach',
  'as',
  'throw',
  'self',
  'parent',
  'string',
  'int',
  'float',
  'array',
  'mixed',
  'void',
  'iterable',
  'callable',
  'object',
])
const SQL_KEYWORDS = new Set([
  'select',
  'from',
  'where',
  'and',
  'or',
  'not',
  'in',
  'exists',
  'as',
  'true',
  'false',
  'null',
  'limit',
])

const TOKEN = /(\/\/.*|--.*|'[^']*'|"[^"]*"|@\w+|\$\w+|->|::|#\[|\w+|\s+|[^\w\s])/g

/**
 * A PHP token, read across lines: a heredoc or nowdoc whole (its label in group
 * 3), a block or line comment, a quoted string with its escapes, or one of the
 * shapes {@link TOKEN} reads.
 */
const PHP_TOKEN =
  /<<<[ \t]*(['"]?)([A-Za-z_]\w*)\1\r?\n[\s\S]*?\r?\n[ \t]*\2\b|\/\*[\s\S]*?\*\/|\/\/[^\n]*|'(?:\\[\s\S]|[^'\\])*'|"(?:\\[\s\S]|[^"\\])*"|@\w+|\$\w+|->|::|#\[|\w+|\s+|[^\w\s]/g

/** The calls whose rule-text argument is rule text, as the editor plugins read them. */
const PARSING_CLASSES = new Set(['Warrant', 'WarrantSyntax', 'WarrantParser'])
const RAW_BUILDER_METHOD = /^(?:if|andIf|orIf)(?:Not)?Raw$/

/** Attributes on a PHP method whose returned string is rule text. */
const RULE_TEXT_ATTRIBUTES = new Set(['RuleTemplate', 'DerivedCondition'])

/**
 * A small tokenizer for the languages the site shows. PHP and SQL are coloured
 * by shape, which is enough for short, hand-written snippets and keeps the page
 * free of a full highlighter. Rule text is coloured by {@link highlightRule},
 * and so is rule text inside PHP wherever the editor plugins colour it: see
 * {@link highlightPhp}.
 */
export function highlight(source: string, language: Language): Line[] {
  const trimmed = source.replace(/^\n/, '').replace(/\s+$/, '')

  if (language === 'php') return intoLines(highlightPhp(trimmed))

  const lines = trimmed.split('\n')

  if (language === 'rule') return lines.map((line) => ({ tokens: highlightRule(line) }))

  return lines.map((line) => {
    let previous = ''

    const tokens = (line.match(TOKEN) ?? []).map((text): Token => {
      const token = classify(text, language, previous)
      if (!/^\s+$/.test(text)) previous = text
      return token
    })

    return { tokens }
  })
}

/**
 * PHP source as tokens, read as a whole so a string, heredoc or comment may run
 * over several lines. Rule text inside it is coloured as rule text where the
 * editor plugins colour it (docs/content/editors/heredocs.md): a heredoc
 * labelled `WARRANT`; the rule-text argument of `warrant()`, `Warrant::parse()`,
 * `WarrantSyntax::parse()`, `WarrantParser::parse()` or a builder's raw
 * methods, `ifRaw()` to `orIfNotRaw()`, passed first or as `syntax:`; and a
 * string returned from `rules()` or from a `#[RuleTemplate]` or
 * `#[DerivedCondition]` method, alone or inside a returned array.
 */
function highlightPhp(source: string): Token[] {
  const tokens: Token[] = []
  // The significant tokens read so far, latest last.
  const before: string[] = []
  const back = (distance: number): string => before[before.length - distance] ?? ''

  let markedForRuleText = false
  let methodReturnsRuleText = false
  let openBrackets = 0
  // How many brackets were open inside the array a rule-text method returns, or null outside one.
  let returnedArrayDepth: number | null = null

  for (const match of source.matchAll(PHP_TOKEN)) {
    const text = match[0]
    const label = match[2]

    if (/^\s+$/.test(text)) {
      tokens.push({ text, kind: 'text', weight: 400 })
      continue
    }

    const isLiteral = label !== undefined || /^['"]/.test(text)

    if (isLiteral && (label === 'WARRANT' || isRuleTextArgument(back) || (methodReturnsRuleText && isReturned(back, openBrackets, returnedArrayDepth)))) {
      tokens.push(...(label === undefined ? ruleString(text) : ruleHeredoc(text)))
    } else {
      tokens.push(label !== undefined ? { text, kind: 'string', weight: 400 } : classify(text, 'php', back(1)))
    }

    if (back(1) === '#[' && RULE_TEXT_ATTRIBUTES.has(text)) markedForRuleText = true

    /* A named method starts a new scope for what a return means; a closure does not. */
    if (back(1) === 'function' && /^\w+$/.test(text)) {
      methodReturnsRuleText = markedForRuleText || text === 'rules'
      markedForRuleText = false
    }

    if (text === '[') {
      openBrackets++
      if (back(1) === 'return' && methodReturnsRuleText) returnedArrayDepth = openBrackets
    } else if (text === ']') {
      if (returnedArrayDepth === openBrackets) returnedArrayDepth = null
      openBrackets--
    }

    before.push(text)
  }

  return tokens
}

/**
 * Whether a string after the significant tokens `back` reads is the rule-text
 * argument of a parsing call: passed first, or as `syntax:`.
 */
function isRuleTextArgument(back: (distance: number) => string): boolean {
  const opensCallAt = back(1) === '(' ? 2 : back(1) === ':' && back(2) === 'syntax' && back(3) === '(' ? 4 : 0
  if (opensCallAt === 0) return false

  const name = back(opensCallAt)
  const via = back(opensCallAt + 1)

  if (name === 'warrant') return via !== '->' && via !== '::'
  if (name === 'parse') return via === '::' && PARSING_CLASSES.has(back(opensCallAt + 2))
  return RAW_BUILDER_METHOD.test(name) && (via === '->' || via === '::')
}

/**
 * Whether a string after the significant tokens `back` reads is what a method
 * returns: right after `return`, or an item of the array it returns.
 */
function isReturned(back: (distance: number) => string, openBrackets: number, returnedArrayDepth: number | null): boolean {
  if (back(1) === 'return') return true
  return returnedArrayDepth === openBrackets && (back(1) === '[' || back(1) === ',')
}

/** A PHP string literal holding rule text: its quotes as a string, its content as rule text. */
function ruleString(literal: string): Token[] {
  const quote: Token = { text: literal.charAt(0), kind: 'string', weight: 400 }
  return [quote, ...ruleLines(literal.slice(1, -1)), { ...quote }]
}

/** A heredoc holding rule text: its opening and closing labels as a string, its body as rule text. */
function ruleHeredoc(heredoc: string): Token[] {
  const opener = heredoc.slice(0, heredoc.indexOf('\n'))
  const closerStart = heredoc.lastIndexOf('\n') + 1
  const body = heredoc.slice(opener.length + 1, closerStart - 1)

  return [
    { text: opener, kind: 'string', weight: 400 },
    { text: '\n', kind: 'text', weight: 400 },
    ...ruleLines(body),
    { text: '\n', kind: 'text', weight: 400 },
    { text: heredoc.slice(closerStart), kind: 'string', weight: 400 },
  ]
}

/** Rule text that may run over several lines, each coloured by {@link highlightRule}. */
function ruleLines(text: string): Token[] {
  return text.split('\n').flatMap((line, n): Token[] => [
    ...(n === 0 ? [] : [{ text: '\n', kind: 'text' as const, weight: 400 as const }]),
    ...highlightRule(line),
  ])
}

/** Tokens whose text may hold line breaks, as lines of tokens that do not. */
function intoLines(tokens: Token[]): Line[] {
  let current: Line = { tokens: [] }
  const lines: Line[] = [current]

  for (const token of tokens) {
    token.text.split('\n').forEach((part, n) => {
      if (n > 0) {
        current = { tokens: [] }
        lines.push(current)
      }
      if (part !== '') current.tokens.push({ ...token, text: part })
    })
  }

  return lines
}

const RULE_TOKEN =
  /(#.*|'(?:\\.|[^'\\])*'?|"(?:\\.|[^"\\])*"?|@[A-Za-z_][\w-]*|:[A-Za-z_][\w-]*|(?<![\w-])-?\d+(?:\.\d+)?|[A-Za-z_][\w-]*|\s+|.)/g

const IDENTIFIER = /^[A-Za-z_][\w-]*$/

/** `@import`, the spaces after it, and a path written without quotes, which holds characters the other rules would split. */
const UNQUOTED_IMPORT = /(@import)([ \t]+)((?!['":])[^#}]*[^#}\s])/

/**
 * One line of rule text, coloured as the VS Code grammar
 * (editors/vscode/syntaxes/warrant.tmLanguage.json) and the PhpStorm lexer
 * (editors/phpstorm/.../WarrantLexer.kt) colour it, so a rule on the site looks
 * the way it does in an editor:
 *
 * - keywords, `@include`, `@import`, and the `! * =` operators as keywords;
 * - the path after `@import` written without quotes, which runs to a `#`, a
 *   `}` or the end of the line, as a string;
 * - the schema or relation after `for`, past any `any of`, `all of` or `its`
 *   (except an `@include`'s, which lists abilities), the frame in
 *   `@column <frame>.<column>`, and the ability list of a
 *   `can they <abilities> {` header as names of a type;
 * - `@context`, `@column`, `@sql`, `:name` and `?` as variables, and the column
 *   a `@column` names as a property;
 * - the schema in a `<schema>.<name>` constant as the name of a type, and the
 *   name after its dot, like `true`, `false`, `null`, numbers and string
 *   escapes, as a constant;
 * - every other name, condition and ability alike, as a function.
 *
 * Like the VS Code grammar, the patterns that read more than one token match
 * within a line only.
 */
function highlightRule(line: string): Token[] {
  const importPath = UNQUOTED_IMPORT.exec(line)

  if (importPath !== null) {
    const [whole, directive = '', spaces = '', path = ''] = importPath

    return [
      ...highlightRule(line.slice(0, importPath.index)),
      { text: directive, kind: 'keyword', weight: 600 },
      { text: spaces, kind: 'text', weight: 400 },
      { text: path, kind: 'string', weight: 400 },
      ...highlightRule(line.slice(importPath.index + whole.length)),
    ]
  }

  const tokens: Token[] = []

  for (const text of line.match(RULE_TOKEN) ?? []) {
    if (/^['"]/.test(text)) tokens.push(...stringTokens(text))
    else tokens.push(ruleToken(text))
  }

  const significant = tokens.filter((token) => token.kind !== 'text')
  const isName = (token: Token | undefined): token is Token => token?.kind === 'function'

  significant.forEach((token, n) => {
    const [next, second, third] = significant.slice(n + 1, n + 4)

    /* The `for` of an `@include` lists abilities, not a schema. */
    const inInclude = significant.slice(0, n).some((before) => before.text === '@include')
    if (token.text === 'for' && !inInclude) {
      const target = handleTarget(significant.slice(n + 1))
      if (isName(target)) retag(target, 'class', 500)
    }

    if (token.text === '@column' && isName(next)) {
      if (second?.text === '.' && isName(third)) {
        retag(next, 'class', 500)
        retag(third, 'property')
      } else {
        retag(next, 'property')
      }
    }

    if (token.text === '@context' && isName(next)) retag(next, 'property')

    /* `<schema>.<name>` is a constant of that schema, unless a `@column` claims the dot. */
    if (isName(token) && next?.text === '.' && isName(second) && significant[n - 1]?.text !== '@column') {
      retag(token, 'class', 500)
      retag(second, 'number')
    }

    if (token.text === 'can' && next?.text === 'they') abilityBlockHeader(significant.slice(n + 2))
  })

  return tokens
}

/**
 * The token naming what a handle reaches, given the significant tokens after its
 * `for`: the first, or the one after an `any of` or `all of` quantifier and an
 * `its`, when they are written.
 */
function handleTarget(rest: Token[]): Token | undefined {
  let n = 0
  if ((rest[n]?.text === 'any' || rest[n]?.text === 'all') && rest[n + 1]?.text === 'of') n += 2
  if (rest[n]?.text === 'its') n += 1
  return rest[n]
}

/**
 * The ability list of a `can they <abilities> {` header, retagged as names of a
 * type. `rest` is the significant tokens after `they`; nothing changes unless the
 * list runs to a `{` on the same line.
 */
function abilityBlockHeader(rest: Token[]) {
  const list: Token[] = []

  for (const token of rest) {
    if (token.text === '{') {
      for (const name of list) {
        if (name.text !== ',') retag(name, 'class', 500)
      }
      return
    }

    const expectsName = list.length % 2 === 0
    const fits = expectsName ? token.kind === 'function' || token.text === '*' : token.text === ','
    if (!fits) return
    list.push(token)
  }
}

function ruleToken(text: string): Token {
  const token = (kind: TokenKind, weight: Token['weight'] = 400): Token => ({ text, kind, weight })

  if (/^\s+$/.test(text)) return token('text')
  if (text.startsWith('#')) return token('comment')
  if (text === '@include' || text === '@import') return token('keyword', 600)
  if (text.startsWith('@') || text.startsWith(':') || text === '?') return token('variable', 500)
  if (RULE_KEYWORDS.has(text)) return token('keyword', 600)
  if (RULE_CONSTANTS.has(text)) return token('number')
  if (/^-?\d/.test(text)) return token('number')
  if (IDENTIFIER.test(text)) return token('function')
  if (text === '!' || text === '*' || text === '=') return token('keyword', 500)
  return token('punctuation')
}

/** A string literal, with each `\'`, `\"` and `\\` escape in it set apart. */
function stringTokens(text: string): Token[] {
  return text
    .split(/(\\['"\\])/)
    .filter((part) => part !== '')
    .map((part): Token => ({ text: part, kind: /^\\['"\\]$/.test(part) ? 'number' : 'string', weight: 400 }))
}

function retag(token: Token, kind: TokenKind, weight: Token['weight'] = 400) {
  token.kind = kind
  token.weight = weight
}

function classify(text: string, language: Exclude<Language, 'rule'>, previous: string): Token {
  const token = (kind: TokenKind, weight: Token['weight'] = 400): Token => ({ text, kind, weight })

  if (language === 'plain' || /^\s+$/.test(text)) return token('text')
  if (text.startsWith('//') || text.startsWith('--') || text.startsWith('/*')) return token('comment')
  if (/^['"]/.test(text)) return token('string')

  switch (language) {
    case 'php':
      if (text.startsWith('$')) return token('variable')
      if (text.startsWith('@')) return token('keyword', 600)
      if (text === '->' || text === '::' || text === '#[') return token('punctuation')
      if (previous === '->' || previous === '::') return token('function')
      if (PHP_KEYWORDS.has(text)) return token('keyword')
      if (/^[A-Z]/.test(text)) return token('class')
      if (/^\d/.test(text)) return token('number')
      if (/^\w+$/.test(text)) return token('function')
      return token('punctuation')

    case 'sql':
      if (SQL_KEYWORDS.has(text.toLowerCase())) return token('keyword', 500)
      if (/^\d/.test(text)) return token('number')
      if (/^\w+$/.test(text)) return token('text')
      return token('punctuation')
  }
}
