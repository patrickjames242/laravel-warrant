<?php

namespace Warrant\LanguageServer\Features;

use Warrant\DSL\Lexing\Token;
use Warrant\DSL\Lexing\TokenType;
use Warrant\DSL\Parsing\ASTNodes\ConstantRef;
use Warrant\DSL\Parsing\ASTNodes\NameNode;
use Warrant\LanguageServer\Documents\AnalyzedFragment;
use Warrant\LanguageServer\Documents\Document;
use Warrant\LanguageServer\Positions\CursorContext;
use Warrant\LanguageServer\Positions\SlotKind;
use Warrant\LanguageServer\Workspace;

/**
 * The colours the editor gives rule text from the language server.
 *
 * By default these are only the names a grammar cannot tell apart by their
 * shape: the constants. A bare constant in an argument looks like a condition's
 * name to a grammar, so the server says which names are constants: every
 * constant written in an argument, and the schema prefix of one.
 *
 * An editor that has no grammar for the Warrant inside a PHP string asks for
 * the rule text's tokens too, with the `ruleTextTokens` initialization option:
 * then every token of the rule text in a PHP file is coloured, its keywords,
 * literals, bindings and references, and each name as what it names. The
 * types are the standard ones an editor already has colours for. A `.warrant`
 * file gets the constants alone either way, since an editor that reads it has
 * a grammar for it.
 */
final class SemanticTokens
{
    /**
     * The token types, in the order their indexes in the data stand for. The
     * first two are all the default legend has.
     */
    private const TYPES = ['variable', 'namespace', 'keyword', 'string', 'number', 'comment', 'operator', 'function', 'type', 'property', 'parameter'];

    /** The token modifiers, in the order their bits in the data stand for. */
    private const MODIFIERS = ['readonly', 'constant', 'defaultLibrary'];

    private const VARIABLE = 0;
    private const NAMESPACE = 1;
    private const KEYWORD = 2;
    private const STRING = 3;
    private const NUMBER = 4;
    private const COMMENT = 5;
    private const OPERATOR = 6;
    private const FUNCTION = 7;
    private const TYPE = 8;
    private const PROPERTY = 9;
    private const PARAMETER = 10;

    private const READONLY = 1;
    private const CONSTANT = 2;
    private const DEFAULT_LIBRARY = 4;

    /** The keywords of the language, as the lexer reads them. */
    private const KEYWORDS = [
        TokenType::IF, TokenType::THEY, TokenType::CAN, TokenType::CANNOT, TokenType::BECAUSE,
        TokenType::CHECK, TokenType::FOR, TokenType::WITH, TokenType::AS, TokenType::ITS, TokenType::THEIR,
        TokenType::ANY, TokenType::ALL, TokenType::OF, TokenType::WHEN, TokenType::OTHERWISE,
        TokenType::AND, TokenType::OR, TokenType::NOT,
    ];

    /**
     * The LSP legend the data of {@see of()} is read with.
     *
     * @param bool $ruleText Whether the tokens of the rule text in a PHP file
     *   are asked for.
     * @return array{tokenTypes: list<string>, tokenModifiers: list<string>}
     */
    public static function legend(bool $ruleText = false): array
    {
        return $ruleText
            ? ['tokenTypes' => self::TYPES, 'tokenModifiers' => self::MODIFIERS]
            : ['tokenTypes' => array_slice(self::TYPES, 0, 2), 'tokenModifiers' => array_slice(self::MODIFIERS, 0, 1)];
    }

    /**
     * The semantic tokens of $document, as the LSP's relative integer data:
     * for each token in order, its line and start character relative to the
     * token before it, its length, its type and its modifiers.
     *
     * @param Workspace $workspace What the server knows.
     * @param Document $document An open document.
     * @param bool $ruleText Whether every token of the rule text in a PHP file
     *   is asked for, as {@see legend()} announced.
     * @return list<int>
     */
    public static function of(Workspace $workspace, Document $document, bool $ruleText = false): array
    {
        $everyToken = $ruleText && ! str_ends_with($document->path, '.warrant');
        $tokens = [];

        foreach ($workspace->analyze($document) as $fragment) {
            $kinds = $everyToken ? self::everyTokenIn($workspace, $fragment) : [];

            foreach (self::constantsIn($fragment, $ruleText) as $offset => $kind) {
                $kinds[$offset] = $kind;
            }

            foreach ($kinds as [$start, $end, $type, $modifiers]) {
                foreach (self::linesOf($document, $fragment, $start, $end) as [$line, $character, $length]) {
                    $tokens[] = [$line, $character, $length, $type, $modifiers];
                }
            }
        }

        usort($tokens, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $data = [];
        $line = 0;
        $character = 0;

        foreach ($tokens as [$tokenLine, $tokenCharacter, $length, $type, $modifiers]) {
            array_push($data, $tokenLine - $line, $tokenLine === $line ? $tokenCharacter - $character : $tokenCharacter, $length, $type, $modifiers);
            $line = $tokenLine;
            $character = $tokenCharacter;
        }

        return $data;
    }

    /**
     * Every name in $fragment's text that is a constant or a constant's schema
     * prefix, by its offset in the text, each as its start and end offsets, its
     * token type and its modifiers. With $ruleText a constant carries the
     * `constant` modifier as well as `readonly`.
     *
     * @return array<int, array{0: int, 1: int, 2: int, 3: int}>
     */
    private static function constantsIn(AnalyzedFragment $fragment, bool $ruleText): array
    {
        $found = [];

        foreach (self::nodesIn($fragment) as $node) {
            if (! $node instanceof ConstantRef) {
                continue;
            }

            if ($node->schema !== null) {
                self::place($found, $node->schema, self::NAMESPACE, 0);
            }

            self::place($found, $node->name, self::VARIABLE, $ruleText ? self::READONLY | self::CONSTANT : self::READONLY);
        }

        return $found;
    }

    /**
     * Every token of $fragment's text the editor colours, by its offset in the
     * text: each keyword, literal, comment, binding and reference as the lexer
     * read it, and each name as what it names. A name that names nothing known
     * is left as it is.
     *
     * @return array<int, array{0: int, 1: int, 2: int, 3: int}>
     */
    private static function everyTokenIn(Workspace $workspace, AnalyzedFragment $fragment): array
    {
        $found = [];

        foreach ($fragment->analysis->tokens as $token) {
            $kind = self::kindOfToken($token);

            if ($kind !== null && $token->lexeme !== '') {
                $found[$token->offset] = [$token->offset, $token->endOffset(), ...$kind];
            }
        }

        foreach (self::nodesIn($fragment) as $node) {
            if (! $node instanceof NameNode || $node->location->span === null) {
                continue;
            }

            // A name the lexer read as something else, as the wildcard `*` is, keeps the lexer's colour.
            if (isset($found[$node->location->span->offset])) {
                continue;
            }

            $context = CursorContext::at($fragment->analysis->syntax, $node->location->span->offset, $workspace->catalog(), $fragment->fragment->schemaKey);
            $type = $context->name === $node->name ? self::typeOfName($context->slot) : null;

            if ($type !== null) {
                self::place($found, $node, $type, 0);
            }
        }

        return $found;
    }

    /**
     * The token type and modifiers of $token, or null for one that is coloured
     * by what it names, or not at all.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function kindOfToken(Token $token): ?array
    {
        return match (true) {
            in_array($token->type, self::KEYWORDS, true), $token->type === TokenType::INCLUDE_REF => [self::KEYWORD, 0],
            $token->type === TokenType::STRING => [self::STRING, 0],
            $token->type === TokenType::INT, $token->type === TokenType::FLOAT => [self::NUMBER, 0],
            $token->type === TokenType::BOOL, $token->type === TokenType::NULL => [self::VARIABLE, self::CONSTANT | self::DEFAULT_LIBRARY],
            $token->type === TokenType::COMMENT => [self::COMMENT, 0],
            $token->type === TokenType::NAMED_BINDING => [self::PARAMETER, 0],
            in_array($token->type, [TokenType::CONTEXT_REF, TokenType::COLUMN_REF, TokenType::SQL_REF], true) => [self::VARIABLE, self::DEFAULT_LIBRARY],
            $token->type === TokenType::STAR, $token->type === TokenType::EQUALS => [self::OPERATOR, 0],
            default => null,
        };
    }

    /**
     * The token type of a name in $slot, or null for a name that is no known
     * kind of thing, or a constant, which {@see constantsIn()} colours.
     */
    private static function typeOfName(?SlotKind $slot): ?int
    {
        return match ($slot) {
            SlotKind::Condition, SlotKind::Ability, SlotKind::Template => self::FUNCTION,
            SlotKind::Schema, SlotKind::RowRelation, SlotKind::UserRelation, SlotKind::Alias => self::TYPE,
            SlotKind::ContextKey, SlotKind::Column => self::PROPERTY,
            default => null,
        };
    }

    /**
     * Records $name's span in $found as a token of $type with $modifiers.
     *
     * @param array<int, array{0: int, 1: int, 2: int, 3: int}> $found
     */
    private static function place(array &$found, NameNode $name, int $type, int $modifiers): void
    {
        $span = $name->location->span;

        if ($span !== null && $span->length() > 0) {
            $found[$span->offset] = [$span->offset, $span->endOffset, $type, $modifiers];
        }
    }

    /**
     * Every node of $fragment's tree.
     *
     * @return list<object>
     */
    private static function nodesIn(AnalyzedFragment $fragment): array
    {
        $found = [];
        $pending = $fragment->analysis->syntax->children;

        while ($pending !== []) {
            $node = array_pop($pending);
            $found[] = $node;
            array_push($pending, ...$node->children());
        }

        return $found;
    }

    /**
     * Where the text from $start to $end of $fragment is in $document, one
     * piece for each line it is on, as LSP tokens take no line breaks: each
     * piece's line, start character and length.
     *
     * @return list<array{0: int, 1: int, 2: int}>
     */
    private static function linesOf(Document $document, AnalyzedFragment $fragment, int $start, int $end): array
    {
        $pieces = [];
        $text = $fragment->fragment->text;

        while ($start < $end) {
            $break = strpos($text, "\n", $start);
            $pieceEnd = $break === false || $break >= $end ? $end : $break;

            if ($pieceEnd > $start) {
                $range = $document->rangeOf(
                    $fragment->fragment->fileOffsetOf($start),
                    $fragment->fragment->fileOffsetOf($pieceEnd, isEnd: true),
                );

                if ($range['start']['line'] === $range['end']['line'] && $range['end']['character'] > $range['start']['character']) {
                    $pieces[] = [$range['start']['line'], $range['start']['character'], $range['end']['character'] - $range['start']['character']];
                }
            }

            $start = $pieceEnd + 1;
        }

        return $pieces;
    }
}
