<?php

require_once __DIR__.'/Support/TestSupport.php';

use Warrant\DSL\Lexing\Lexer;
use Warrant\DSL\Lexing\Token;
use Warrant\DSL\Lexing\TokenType;
use Warrant\DSL\Parsing\ASTNodes\BindingNode;
use Warrant\DSL\Parsing\ASTNodes\ImportNode;
use Warrant\DSL\Parsing\ASTNodes\INode;
use Warrant\DSL\Parsing\ASTNodes\RuleNode;
use Warrant\DSL\Parsing\ASTNodes\RuleSetNode;
use Warrant\DSL\Parsing\ASTNodes\WhenBlockNode;
use Warrant\DSL\Parsing\Diagnostic;
use Warrant\DSL\Parsing\DiagnosticCode;
use Warrant\DSL\Parsing\WarrantParser;
use Warrant\DSL\Parsing\WarrantSyntaxException;

/**
 * The tokens of $source as their types and the text each covers.
 *
 * @return list<array{0: TokenType, 1: string}>
 */
function importTokens(string $source): array
{
    return array_map(
        static fn (Token $token): array => [$token->type, $token->lexeme],
        (new Lexer($source))->tokenize(),
    );
}

/**
 * A prelude as a nested list: each import as its path, each when block as its
 * bodies.
 *
 * @param list<INode> $entries
 * @return list<mixed>
 */
function preludeShape(array $entries): array
{
    return array_map(static fn (INode $entry): mixed => match (true) {
        $entry instanceof ImportNode => $entry->path instanceof BindingNode ? ':'.$entry->path->name : $entry->path->value,
        $entry instanceof WhenBlockNode => $entry->otherwiseEntries === null
            ? ['when' => preludeShape($entry->entries)]
            : ['when' => preludeShape($entry->entries), 'otherwise' => preludeShape($entry->otherwiseEntries)],
        default => $entry::class,
    }, $entries);
}

/**
 * The text $node was written as in $source.
 */
function textOfNode(string $source, INode $node): string
{
    $span = $node->location->span;

    return substr($source, $span->offset, $span->length());
}

function importParseError(string $source): WarrantSyntaxException
{
    try {
        WarrantParser::parse($source);
    } catch (WarrantSyntaxException $e) {
        return $e;
    }

    throw new LogicException('The source parsed without an error.');
}

// -- lexing ---------------------------------------------------------------------

it('reads an unquoted path whole, to the end of its line', function () {
    expect(importTokens("@import ./roles/admin rules  \nfor docs"))->toBe([
        [TokenType::IMPORT_REF, '@import'],
        [TokenType::IMPORT_PATH, './roles/admin rules'],
        [TokenType::FOR, 'for'],
        [TokenType::IDENTIFIER, 'docs'],
        [TokenType::EOF, ''],
    ]);
});

it('ends an unquoted path at a closing brace or a comment', function () {
    expect(importTokens('when a { @import @shared/x-1.v2 }'))->toBe([
        [TokenType::WHEN, 'when'],
        [TokenType::IDENTIFIER, 'a'],
        [TokenType::LBRACE, '{'],
        [TokenType::IMPORT_REF, '@import'],
        [TokenType::IMPORT_PATH, '@shared/x-1.v2'],
        [TokenType::RBRACE, '}'],
        [TokenType::EOF, ''],
    ])->and(importTokens("@import /documents # shared\n"))->toBe([
        [TokenType::IMPORT_REF, '@import'],
        [TokenType::IMPORT_PATH, '/documents'],
        [TokenType::COMMENT, '# shared'],
        [TokenType::EOF, ''],
    ]);
});

it('reads a quoted path as a string, so it may hold anything', function () {
    expect(importTokens('@import "./odd#name}" for'))->toBe([
        [TokenType::IMPORT_REF, '@import'],
        [TokenType::STRING, '"./odd#name}"'],
        [TokenType::FOR, 'for'],
        [TokenType::EOF, ''],
    ]);
});

it('reads no path when none is written on the line of the @import', function () {
    expect(importTokens("@import\nfor docs"))->toBe([
        [TokenType::IMPORT_REF, '@import'],
        [TokenType::FOR, 'for'],
        [TokenType::IDENTIFIER, 'docs'],
        [TokenType::EOF, ''],
    ]);
});

it('reads a binding after @import as a binding, not a path', function () {
    expect(importTokens("@import :roles\nfor docs"))->toBe([
        [TokenType::IMPORT_REF, '@import'],
        [TokenType::NAMED_BINDING, ':roles'],
        [TokenType::FOR, 'for'],
        [TokenType::IDENTIFIER, 'docs'],
        [TokenType::EOF, ''],
    ]);
});

it('reads a binding as an import\'s path', function () {
    $syntax = WarrantParser::parse("@import :roles\nwhen is_admin { @import :admin }\nfor docs { }");

    expect(preludeShape($syntax->prelude))->toBe([':roles', ['when' => [':admin']]]);
});

it('gives an unquoted path its text as its value', function () {
    $path = (new Lexer('@import ./roles/editor'))->tokenize()[1];

    expect($path->value)->toBe('./roles/editor')
        ->and($path->offset)->toBe(8);
});

// -- the prelude ------------------------------------------------------------------

it('reads the imports before a text\'s for blocks as its prelude', function () {
    $syntax = WarrantParser::parse(<<<'WARRANT'
        @import ./roles/editor
        # shared rules
        @import '@shared/tenancy'

        for docs { they can view }
        WARRANT);

    expect(preludeShape($syntax->prelude))->toBe(['./roles/editor', '@shared/tenancy'])
        ->and($syntax->children)->toHaveCount(1)
        ->and($syntax->children[0])->toBeInstanceOf(RuleSetNode::class)
        ->and($syntax->isRuleSets())->toBeTrue();
});

it('reads the imports before rules with no for header as their prelude', function () {
    $syntax = WarrantParser::parse("@import /documents\nif is_owner they can view");

    expect(preludeShape($syntax->prelude))->toBe(['/documents'])
        ->and($syntax->isSingleRule())->toBeTrue()
        ->and($syntax->children[0])->toBeInstanceOf(RuleNode::class);
});

it('reads when blocks holding imports into the prelude, nested and with otherwise', function () {
    $syntax = WarrantParser::parse(<<<'WARRANT'
        when is_admin {
            @import ./documents.admin
            when is_owner { @import ./owned }
        } otherwise {
            @import ./documents.member
        }
        @import ./last
        for docs { }
        WARRANT);

    expect(preludeShape($syntax->prelude))->toBe([
        ['when' => ['./documents.admin', ['when' => ['./owned']]], 'otherwise' => ['./documents.member']],
        './last',
    ]);
});

it('reads a when block whose body starts with a rule as a rule entry, not the prelude', function () {
    $syntax = WarrantParser::parse('when is_admin { they can view }');

    expect($syntax->prelude)->toBe([])
        ->and($syntax->children[0])->toBeInstanceOf(WhenBlockNode::class);
});

it('reads a prelude when block that goes on to rules whole, for the validator to report', function () {
    $syntax = WarrantParser::parse("when is_admin {\n    @import ./x\n    they can view\n}\nfor docs { }");

    expect(preludeShape($syntax->prelude))->toBe([['when' => ['./x', RuleNode::class]]]);
});

it('reads a text that is only a prelude as one with no children', function () {
    $syntax = WarrantParser::parse('@import ./x');

    expect(preludeShape($syntax->prelude))->toBe(['./x'])
        ->and($syntax->isEmpty())->toBeTrue();
});

it('places an import over its directive and path, and the path over the path alone', function () {
    $source = "@import ./roles/editor   \n@import \"quoted\"";
    [$unquoted, $quoted] = WarrantParser::parse($source)->prelude;

    expect(textOfNode($source, $unquoted))->toBe('@import ./roles/editor')
        ->and(textOfNode($source, $unquoted->path))->toBe('./roles/editor')
        ->and(textOfNode($source, $quoted))->toBe('@import "quoted"')
        ->and(textOfNode($source, $quoted->path))->toBe('"quoted"');
});

// -- mistakes -------------------------------------------------------------------

it('reports an @import with no path at the @import', function () {
    $error = importParseError("@import\nfor docs { }");

    expect($error->getMessage())->toContain("Expected a path after '@import'")
        ->and($error->diagnosticCode)->toBe(DiagnosticCode::ImportPathMissing);
});

it('keeps an import with no path in a tolerant read, its path empty where it should be', function () {
    $analysis = WarrantParser::analyze("@import\nfor docs { }");
    [$import] = $analysis->syntax->prelude;

    expect(array_map(static fn (Diagnostic $d): array => [$d->code, $d->offset, $d->endOffset], $analysis->diagnostics))
        ->toBe([[DiagnosticCode::ImportPathMissing, 0, 7]])
        ->and($import->path->value)->toBe('')
        ->and($import->path->location->span->length())->toBe(0)
        ->and($analysis->syntax->children)->toHaveCount(1);
});

it('reports an @import written after the prelude', function (string $source, int $offset) {
    $error = importParseError($source);
    $analysis = WarrantParser::analyze($source);

    expect($error->diagnosticCode)->toBe(DiagnosticCode::ImportOutsidePrelude)
        ->and($error->getMessage())->toContain('An @import comes before every rule and `for` block')
        ->and(array_map(static fn (Diagnostic $d): array => [$d->code, $d->offset], $analysis->diagnostics))
        ->toBe([[DiagnosticCode::ImportOutsidePrelude, $offset]]);
})->with([
    'after a for block' => ["for docs { they can view }\n@import ./x\nfor folders { }", 27],
    'inside a for block' => ['for docs { @import ./x they can view }', 11],
    'after rules with no header' => ["they can view\n@import ./x", 14],
    'in a when block among rules' => ['for docs { when a { they can view @import ./x } }', 34],
]);

it('reads on past an @import after the prelude in a tolerant read', function () {
    $syntax = WarrantParser::analyze("for docs { they can view }\n@import ./x\nfor folders { they can list }")->syntax;

    expect($syntax->children)->toHaveCount(2)
        ->and($syntax->prelude)->toBe([]);
});
