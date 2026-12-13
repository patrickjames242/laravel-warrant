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
  const text = schema('use Warrant\\Schema\\Relations\\UserRelationToMany;\nuse Warrant\\Schema\\Relations\\RowRelationToMany;', `
    #[UserRelationToMany(T::class, 'tags')]
    public function a() {}

    #[\\Warrant\\Schema\\Relations\\RowRelationToOne(T::class, 'parent')]
    public function b() {}

    #[UserRelationToOne(
        T::class,
        'home'
    )]
    public function c() {}

    #[RowRelationToMany(T::class, 'children')]
    public function d() {}
`)

  assert.equal(methodKeyedBy(text, 'tags'), 'a')
  assert.equal(methodKeyedBy(text, 'parent'), 'b')
  assert.equal(methodKeyedBy(text, 'home'), 'c')
  assert.equal(methodKeyedBy(text, 'children'), 'd')
})

test('reads no key given second to the abstract RowRelation or UserRelation, which no relation is declared with', () => {
  const text = schema('', `
    #[UserRelation(T::class, 'tags')]
    public function a() {}

    #[RowRelation(T::class, 'parent')]
    public function b() {}
`)

  assert.equal(methodKeyedBy(text, 'tags'), undefined)
  assert.equal(methodKeyedBy(text, 'parent'), undefined)
})

test('reads a relation key given second to an attribute a use imports under another name', () => {
  const uses = [
    'one class to a use', 'use Warrant\\Schema\\Relations\\UserRelationToMany as UR;\nuse \\Warrant\\Schema\\Relations\\RowRelationToOne as RR;',
    'several classes in one use', 'use Warrant\\Schema\\Relations\\UserRelationToOne as UR, Warrant\\Schema\\Relations\\RowRelationToMany as RR;',
    'a group in braces', 'use Warrant\\Schema\\Relations\\{UserRelationToMany as UR, UserRelationContext, RowRelationToMany as RR};',
    'a group from further up', 'use Warrant\\Schema\\{Relations\\UserRelationToOne as UR, Relations\\RowRelationToOne as RR};',
    'other letter case', 'use warrant\\schema\\relations\\userrelationtomany as UR;\nuse WARRANT\\SCHEMA\\RELATIONS\\ROWRELATIONTOONE as RR;',
  ]

  for (let i = 0; i < uses.length; i += 2) {
    const text = schema(uses[i + 1], relations)

    assert.equal(methodKeyedBy(text, 'my_tags'), 'tags', uses[i])
    assert.equal(methodKeyedBy(text, 'parent_tag'), 'parent', uses[i])
  }
})

test('reads no key given second to an attribute that is not a relation, or under an alias of another class', () => {
  const text = schema('use App\\Attributes\\Tagged as UR;\nuse Warrant\\Schema\\Relations\\UserRelation as RR;', relations)

  assert.equal(methodKeyedBy(text, 'my_tags'), undefined)
  assert.equal(methodKeyedBy(text, 'parent_tag'), undefined)
})

test('reads a key given first, or by name, to any attribute, and none in a method\'s body', () => {
  const text = schema('use Warrant\\Schema\\Relations\\UserRelationToMany as UR;', `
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
