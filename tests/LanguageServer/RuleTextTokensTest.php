<?php

require_once __DIR__.'/Support.php';

use Warrant\LanguageServer\Features\SemanticTokens;

/*
 * The semantic tokens an editor with no grammar for the Warrant inside a PHP
 * string asks for with the `ruleTextTokens` initialization option: every token
 * of the rule text in a PHP file.
 */

/**
 * $data decoded against the rule-text legend, each token as
 * `<line>:<character> <text> <type>[.<modifier>...]`.
 *
 * @param list<int> $data
 * @return list<string>
 */
function decodeTokens(array $data, string $text): array
{
    $legend = SemanticTokens::legend(ruleText: true);
    $lines = explode("\n", $text);
    $decoded = [];
    $line = 0;
    $character = 0;

    foreach (array_chunk($data, 5) as [$deltaLine, $deltaCharacter, $length, $type, $modifiers]) {
        $line += $deltaLine;
        $character = $deltaLine === 0 ? $character + $deltaCharacter : $deltaCharacter;
        $names = [$legend['tokenTypes'][$type]];

        foreach ($legend['tokenModifiers'] as $bit => $modifier) {
            if (($modifiers & (1 << $bit)) !== 0) {
                $names[] = $modifier;
            }
        }

        $decoded[] = "{$line}:{$character} ".substr($lines[$line], $character, $length).' '.implode('.', $names);
    }

    return $decoded;
}

it('announces the standard token types an editor has colours for, keeping the default legend first', function () {
    expect(SemanticTokens::legend())->toBe(['tokenTypes' => ['variable', 'namespace'], 'tokenModifiers' => ['readonly']])
        ->and(SemanticTokens::legend(ruleText: true))->toBe([
            'tokenTypes' => ['variable', 'namespace', 'keyword', 'string', 'number', 'comment', 'operator', 'function', 'type', 'property', 'parameter'],
            'tokenModifiers' => ['readonly', 'constant', 'defaultLibrary'],
        ]);
});

it('colours every token of rule text in a PHP file, each name as what it names', function () {
    $text = "<?php\nwarrant('if is_owner and in_team(:team, @context org, 2, true) they can view, * because \"no\"');\n";
    [$workspace, $document] = openInFixture('app/Http/Check.php', $text);

    expect(decodeTokens(SemanticTokens::of($workspace, $document, ruleText: true), $text))->toBe([
        '1:9 if keyword',
        '1:12 is_owner function',
        '1:21 and keyword',
        '1:25 in_team function',
        '1:33 :team parameter',
        '1:40 @context variable.defaultLibrary',
        '1:49 org property',
        '1:54 2 number',
        '1:57 true variable.constant.defaultLibrary',
        '1:63 they keyword',
        '1:68 can keyword',
        '1:72 view function',
        '1:78 * operator',
        '1:80 because keyword',
        '1:88 "no" string',
    ]);
});

it('colours schemas, relations and frames as types, columns as properties and constants as constants', function () {
    $text = "<?php\n\$rules = Warrant::parse(<<<'RULES'\n    for documents {\n        if check(is_shared for its folder as f) and in_folder(@column f.id, PAGE_SIZE) # same folder\n        they can view\n    }\n    RULES);\n";
    [$workspace, $document] = openInFixture('app/Http/Check.php', $text);

    $tokens = decodeTokens(SemanticTokens::of($workspace, $document, ruleText: true), $text);

    expect($tokens)->toBe([
        '2:4 for keyword',
        '2:8 documents type',
        '3:8 if keyword',
        '3:11 check keyword',
        '3:17 is_shared function',
        '3:27 for keyword',
        '3:31 its keyword',
        '3:35 folder type',
        '3:42 as keyword',
        '3:45 f type',
        '3:48 and keyword',
        '3:52 in_folder function',
        '3:62 @column variable.defaultLibrary',
        '3:70 f type',
        '3:72 id property',
        '3:76 PAGE_SIZE variable.readonly.constant',
        '3:87 # same folder comment',
        '4:8 they keyword',
        '4:13 can keyword',
        '4:17 view function',
    ]);
});

it('colours their as a keyword and the user relation after it as a type', function () {
    $text = "<?php\nwarrant('if can(view for their own_folders) they can view');\n";
    [$workspace, $document] = openInFixture('app/Schemas/DocumentSchema.php', $text);

    expect(array_slice(decodeTokens(SemanticTokens::of($workspace, $document, ruleText: true), $text), 3, 3))->toBe([
        '1:21 for keyword',
        '1:25 their keyword',
        '1:31 own_folders type',
    ]);
});

it('colours a string over several lines one line at a time', function () {
    $text = "<?php\nwarrant(\"if is_owner they cannot edit because 'one\n  two'\");\n";
    [$workspace, $document] = openInFixture('app/Http/Check.php', $text);

    expect(array_slice(decodeTokens(SemanticTokens::of($workspace, $document, ruleText: true), $text), -2))
        ->toBe(["1:46 'one string", "2:0   two' string"]);
});

it('colours only the constants of a .warrant file, which an editor has a grammar for', function () {
    $text = 'for documents { if in_team(tenant_source) they can view }';
    [$workspace, $document] = openInFixture('rules.warrant', $text);

    expect(decodeTokens(SemanticTokens::of($workspace, $document, ruleText: true), $text))->toBe(['0:27 tenant_source variable.readonly.constant']);
});

it('colours only the constants without the option, as the default legend reads them', function () {
    $text = "<?php\nwarrant('if is_owner and in_team(tenant_source) they can view');\n";
    [$workspace, $document] = openInFixture('app/Http/Check.php', $text);

    expect(SemanticTokens::of($workspace, $document))->toBe([1, 33, 13, 0, 1]);
});

it('leaves the PHP around rule text, and PHP that holds none, uncoloured', function () {
    $text = "<?php\n\$x = 'if is_owner they can view';\nfunction rules() { return 1; }\n";
    [$workspace, $document] = openInFixture('app/Http/Check.php', $text);

    expect(SemanticTokens::of($workspace, $document, ruleText: true))->toBe([]);
});

it('colours an @include as a keyword and the template it expands as a function', function () {
    $text = "<?php\nwarrant('@include owner_edits for view');\n";
    [$workspace, $document] = openInFixture('app/Http/Check.php', $text);

    expect(decodeTokens(SemanticTokens::of($workspace, $document, ruleText: true), $text))->toContain('1:9 @include keyword', '1:18 owner_edits function');
});
