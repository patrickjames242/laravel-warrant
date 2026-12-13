/**
 * Runs each of the Zed extension's queries against a sample of rule text and
 * fails when a query does not compile against this grammar or misses a capture
 * it is meant to make. The highlight query has its own tests, under
 * test/highlight, which assert a colour at a time.
 */
import { execFileSync } from 'node:child_process'
import { mkdtempSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'

const grammar = join(import.meta.dirname, '..')
const queries = join(grammar, '..', 'zed', 'languages', 'warrant')

const SAMPLE = `# The documents.
for documents {
    can they edit, archive {
        when is_locked {
            they cannot because 'Locked'
        } otherwise {
            if is_owner and in_team('sales') they can
        }
    }
    if matches(@sql "status = 'open'") they can view
    @include owner_edits for view
}
`

/** Each query, and the captures it must make, as `<capture> <text>`. */
const EXPECTED = {
  'outline.scm': [
    'context for', 'name documents',
    'context can', 'context they', 'name edit, archive',
    'context when', 'name is_locked',
    'context @include', 'name owner_edits',
  ],
  'brackets.scm': ['open (', 'close )', 'open {', 'close }', "open '", "close '", 'open "', 'close "'],
  'indents.scm': ['end }', 'end )'],
  'overrides.scm': ["string 'Locked'", 'string "status = \'open\'"', 'comment # The documents.'],
  'textobjects.scm': [
    'function.around if is_owner and in_team(\'sales\') they can',
    'comment.around # The documents.',
    'class.inside when is_locked {',
  ],
  'injections.scm': ["injection.content status = 'open'"],
  'highlights.scm': ['keyword for', 'type documents', 'function is_owner'],
}

const scratch = mkdtempSync(join(tmpdir(), 'warrant-queries-'))
const sample = join(scratch, 'sample.warrant')
writeFileSync(sample, SAMPLE)

const failures = []

for (const [file, expected] of Object.entries(EXPECTED)) {
  let output
  try {
    output = execFileSync('npx', ['tree-sitter', 'query', join(queries, file), sample], { cwd: grammar, encoding: 'utf8', stdio: 'pipe' })
  } catch (error) {
    failures.push(`${file} does not run: ${String(error.stderr ?? error.message).trim()}`)
    continue
  }

  /* Each capture is printed as `capture: [<index> - ]<name>, start: …, end: …[, text: \`<text>\`]`;
     a capture spanning lines is printed without its text, so its first line is
     read from the sample. */
  const lines = SAMPLE.split('\n')
  const captures = [...output.matchAll(/capture: (?:\d+ - )?([\w.]+), start: \((\d+), (\d+)\), end: \((\d+), (\d+)\)(?:, text: `([^`]*)`)?/g)]
    .map(([, name, startLine, startColumn, , , text]) => `${name} ${text ?? lines[Number(startLine)].slice(Number(startColumn))}`)

  for (const capture of expected) {
    if (!captures.includes(capture)) {
      failures.push(`${file} does not capture "${capture}". It captured:\n  ${captures.join('\n  ')}`)
    }
  }
}

const count = Object.values(EXPECTED).flat().length
console.log(`Checked ${Object.keys(EXPECTED).length} queries for ${count} captures, ${failures.length} missing.`)
for (const failure of failures) console.log(`\n${failure}`)
process.exit(failures.length > 0 ? 1 : 0)
