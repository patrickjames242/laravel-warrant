import assert from 'node:assert/strict'
import { test } from 'node:test'
import { keyedMethod } from '../out/attributeKeys.js'

/** The method the string `'<key>'` in `text` is the key of. */
function methodKeyedBy(text, key) {
  const start = text.indexOf(`'${key}'`)
  assert.notEqual(start, -1, `no '${key}' in the text`)

  return keyedMethod(text, start, start + key.length + 2)
}

/** A schema importing the relation attributes with `uses`, and declaring `body`. */
function schema(uses, body) {
  return `<?php\nnamespace App\\Schemas;\n\n${uses}\n\nclass S {\n${body}\n}\n`
}

const relations = `
    #[UR(T::class, 'my_tags')]
    public function tags() {}

    #[RR(T::class, 'parent_tag')]
    public function parent() {}
`

test('reads a relation key given second, by the attribute\'s own name, written in full or across lines', () => {
  const text = schema('use Warrant\\Schema\\Relations\\UserRelation;', `
    #[UserRelation(T::class, 'tags')]
    public function a() {}

    #[\\Warrant\\Schema\\Relations\\RowRelation(T::class, 'parent')]
    public function b() {}

    #[UserRelation(
        T::class,
        'others'
    )]
    public function c() {}
`)

  assert.equal(methodKeyedBy(text, 'tags'), 'a')
  assert.equal(methodKeyedBy(text, 'parent'), 'b')
  assert.equal(methodKeyedBy(text, 'others'), 'c')
})

test('reads a relation key given second to an attribute a use imports under another name', () => {
  const uses = [
    'one class to a use', 'use Warrant\\Schema\\Relations\\UserRelation as UR;\nuse \\Warrant\\Schema\\Relations\\RowRelation as RR;',
    'several classes in one use', 'use Warrant\\Schema\\Relations\\UserRelation as UR, Warrant\\Schema\\Relations\\RowRelation as RR;',
    'a group in braces', 'use Warrant\\Schema\\Relations\\{UserRelation as UR, UserRelationContext, RowRelation as RR};',
    'a group from further up', 'use Warrant\\Schema\\{Relations\\UserRelation as UR, Relations\\RowRelation as RR};',
    'other letter case', 'use warrant\\schema\\relations\\userrelation as UR;\nuse WARRANT\\SCHEMA\\RELATIONS\\ROWRELATION as RR;',
  ]

  for (let i = 0; i < uses.length; i += 2) {
    const text = schema(uses[i + 1], relations)

    assert.equal(methodKeyedBy(text, 'my_tags'), 'tags', uses[i])
    assert.equal(methodKeyedBy(text, 'parent_tag'), 'parent', uses[i])
  }
})

test('reads no key given second to an attribute that is not a relation, or under an alias of another class', () => {
  const text = schema('use App\\Attributes\\Tagged as UR;\nuse Warrant\\Schema\\Relations\\UserRelationContext as RR;', relations)

  assert.equal(methodKeyedBy(text, 'my_tags'), undefined)
  assert.equal(methodKeyedBy(text, 'parent_tag'), undefined)
})

test('reads a key given first, or by name, to any attribute, and none in a method\'s body', () => {
  const text = schema('use Warrant\\Schema\\Relations\\UserRelation as UR;', `
    #[RowCondition('in_folder')]
    public function a() {}

    #[UR(schema: T::class, key: 'my_tags')]
    public function b() {}

    public function c() { return 'in_body'; }
`)

  assert.equal(methodKeyedBy(text, 'in_folder'), 'a')
  assert.equal(methodKeyedBy(text, 'my_tags'), 'b')
  assert.equal(methodKeyedBy(text, 'in_body'), undefined)
})
