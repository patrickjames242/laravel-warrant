/**
 * Parses every ```warrant block in the documentation and every .warrant file in
 * the playground and the language server's test project, and fails when any of
 * them parses with an error. The corpus tests pin the trees of chosen shapes;
 * this checks the grammar against the rule text the project actually writes.
 *
 * Some blocks in the docs are not whole rule text: a list of `if` guards, or the
 * mistakes a page says are rejected. Those are named in FRAGMENTS, by the page
 * and the block's first line, and are left out.
 */
import { execFileSync } from 'node:child_process'
import { mkdtempSync, readFileSync, readdirSync, statSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, relative } from 'node:path'

const repo = join(import.meta.dirname, '..', '..', '..')
const grammar = join(import.meta.dirname, '..')

/** Blocks that are not whole rule text, as `<page>: <first line>`. */
const FRAGMENTS = new Set([
  'docs/content/concepts/context/across-boundaries.md: if can(read)                                  # same schema, same row, context kept',
  'docs/content/diagnosis/wrong-query.md: if is_mine or not is_manager and is_owner',
  'docs/content/rules/ability-blocks.md: can they view { if x they can edit }   # a can/cannot clause naming its own abilities',
  'docs/content/rules/combining.md: if is_mine or is_manager',
  'docs/content/rules/combining.md: if is_mine or not is_manager and is_owner',
  'docs/content/rules/combining.md: if is_mine or ((not is_manager) and is_owner)',
  'docs/content/rules/when-blocks.md: when is_published if is_member they can view   # braces are always required',
])

function walk(directory, extension, found = []) {
  for (const entry of readdirSync(directory)) {
    if (entry === 'node_modules' || entry.startsWith('.')) continue
    const path = join(directory, entry)
    if (statSync(path).isDirectory()) walk(path, extension, found)
    else if (path.endsWith(extension)) found.push(path)
  }
  return found
}

const samples = []

for (const file of walk(join(repo, 'docs', 'content'), '.md')) {
  const lines = readFileSync(file, 'utf8').split('\n')
  for (let i = 0; i < lines.length; i++) {
    if (lines[i].trim() !== '```warrant') continue
    const start = i + 1
    let end = start
    while (end < lines.length && lines[end].trim() !== '```') end++
    if (!FRAGMENTS.has(`${relative(repo, file)}: ${lines[start]}`)) {
      samples.push({ where: `${relative(repo, file)}:${start + 1}`, text: lines.slice(start, end).join('\n') })
    }
    i = end
  }
}

for (const directory of ['playground', join('tests', 'LanguageServer', 'Fixtures')]) {
  for (const file of walk(join(repo, directory), '.warrant')) {
    samples.push({ where: relative(repo, file), text: readFileSync(file, 'utf8') })
  }
}

const scratch = mkdtempSync(join(tmpdir(), 'warrant-parse-'))
const paths = samples.map((sample, index) => {
  const path = join(scratch, `${index}.warrant`)
  writeFileSync(path, sample.text)
  return path
})
writeFileSync(join(scratch, 'paths.txt'), paths.join('\n'))

let output = ''
try {
  output = execFileSync('npx', ['tree-sitter', 'parse', '--quiet', '--paths', join(scratch, 'paths.txt')], { cwd: grammar, encoding: 'utf8', stdio: 'pipe' })
} catch (error) {
  output = String(error.stdout ?? '')
}

/* With --quiet the parser prints a line only for a file it parsed with an error,
   naming the file first. */
const failures = samples.filter((_, index) => output.split('\n').some((line) => line.startsWith(`${paths[index]}\t`) || line.startsWith(`${paths[index]} `)))

console.log(`Parsed ${samples.length} samples, ${failures.length} with errors.`)
for (const failure of failures) {
  console.log(`\n${failure.where}\n${failure.text}`)
}
process.exit(failures.length > 0 ? 1 : 0)
