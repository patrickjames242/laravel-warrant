; The outline of rule text: its schema blocks, and inside them the ability
; blocks, when blocks and template includes that group its rules.
(schema_block
  (schema_header
    "for" @context
    schema: (identifier) @name)) @item

(ability_block
  "can" @context
  "they" @context
  abilities: (ability_list) @name) @item

(when_block
  "when" @context
  condition: (_) @name) @item

(include
  "@include" @context
  template: (identifier) @name) @item
