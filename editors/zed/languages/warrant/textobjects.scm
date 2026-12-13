; Text objects, as vim mode's `af`/`if` and `ac`/`ic` select them: a rule is a
; function, its guard and clauses the inside; a braced block is a class, its
; body the inside.
(rule) @function.around

(schema_block
  body: (block_body
    "{"
    (_)* @class.inside
    "}")) @class.around

(ability_block
  body: (block_body
    "{"
    (_)* @class.inside
    "}")) @class.around

(when_block) @class.around

(comment)+ @comment.around
