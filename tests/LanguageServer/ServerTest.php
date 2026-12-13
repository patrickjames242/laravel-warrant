<?php

require_once __DIR__.'/Support.php';

use Warrant\LanguageServer\Documents\Uri;
use Warrant\LanguageServer\Protocol\Server;
use Warrant\LanguageServer\Protocol\StdioTransport;

/**
 * Run the server over $messages, as an editor that sends them all and then
 * closes the connection, and return what it sent back and its exit code.
 *
 * @param list<array<string, mixed>> $messages
 * @return array{0: list<array<string, mixed>>, 1: int}
 */
function serve(array $messages): array
{
    $input = fopen('php://temp', 'r+');
    $output = fopen('php://temp', 'r+');

    foreach ($messages as $message) {
        $body = json_encode(['jsonrpc' => '2.0', ...$message]);
        fwrite($input, 'Content-Length: '.strlen($body)."\r\n\r\n".$body);
    }

    rewind($input);

    $exitCode = (new Server(new StdioTransport($input, $output), dirname(__DIR__, 2).'/bin/warrant-language-server', canWait: false, log: fopen('php://memory', 'w')))->run();

    rewind($output);
    $reader = new StdioTransport($output, fopen('php://memory', 'w'));
    $reader->fill();
    $sent = [];

    while (($message = $reader->next()) !== null) {
        $sent[] = $message;
    }

    return [$sent, $exitCode];
}

/**
 * The messages an editor opens with: the handshake over the fixture project,
 * reading schemas from source only.
 *
 * @return list<array<string, mixed>>
 */
function handshake(): array
{
    return [
        ['id' => 1, 'method' => 'initialize', 'params' => [
            'rootUri' => Uri::fromPath(fixtureRoot()),
            'capabilities' => [],
            'initializationOptions' => ['vocabulary' => 'static'],
        ]],
        ['method' => 'initialized', 'params' => []],
    ];
}

/**
 * @param list<array<string, mixed>> $sent
 * @return array<string, mixed>|null
 */
function responseTo(array $sent, int $id): ?array
{
    foreach ($sent as $message) {
        if (($message['id'] ?? null) === $id && ! isset($message['method'])) {
            return $message;
        }
    }

    return null;
}

it('answers the handshake with what it can do', function () {
    [$sent] = serve(handshake());

    expect(responseTo($sent, 1)['result']['capabilities'])->toMatchArray([
        'positionEncoding' => 'utf-16',
        'textDocumentSync' => ['openClose' => true, 'change' => 1],
        'hoverProvider' => true,
        'definitionProvider' => true,
        'documentSymbolProvider' => true,
    ]);
});

it('sends diagnostics for the latest text of an open document once the editor is quiet', function () {
    $uri = Uri::fromPath(fixtureRoot().'/rules.warrant');

    [$sent] = serve([
        ...handshake(),
        ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $uri, 'languageId' => 'warrant', 'version' => 1, 'text' => 'for documents { they can edti }']]],
        ['method' => 'textDocument/didChange', 'params' => ['textDocument' => ['uri' => $uri, 'version' => 2], 'contentChanges' => [['text' => 'for documents { they can edit }']]]],
    ]);

    $published = array_values(array_filter($sent, static fn (array $message): bool => ($message['method'] ?? null) === 'textDocument/publishDiagnostics'));

    expect($published)->toHaveCount(1)
        ->and($published[0]['params']['version'])->toBe(2)
        ->and($published[0]['params']['diagnostics'])->toBe([]);
});

it('checks rule text against a schema as the editor has it, before it is saved', function () {
    $rules = Uri::fromPath(fixtureRoot().'/rules.warrant');
    $schemaPath = fixtureRoot().'/app/Schemas/DocumentSchema.php';
    $schema = Uri::fromPath($schemaPath);
    $renamed = str_replace('function isOwner(', 'function isAuthor(', (string) file_get_contents($schemaPath));

    [$sent] = serve([
        ...handshake(),
        ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $schema, 'languageId' => 'php', 'version' => 1, 'text' => (string) file_get_contents($schemaPath)]]],
        ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $rules, 'languageId' => 'warrant', 'version' => 1, 'text' => 'for documents { if is_author they can edit }']]],
        ['method' => 'textDocument/didChange', 'params' => ['textDocument' => ['uri' => $schema, 'version' => 2], 'contentChanges' => [['text' => $renamed]]]],
    ]);

    $published = array_values(array_filter(
        $sent,
        static fn (array $message): bool => ($message['method'] ?? null) === 'textDocument/publishDiagnostics' && $message['params']['uri'] === $rules,
    ));

    expect($published)->not->toBeEmpty()
        ->and($published[array_key_last($published)]['params']['diagnostics'])->toBe([]);
});

it('answers a request against the schemas as the editor last sent them, though it has not gone quiet', function () {
    $schemaPath = fixtureRoot().'/app/Schemas/DocumentSchema.php';
    $schema = Uri::fromPath($schemaPath);
    $saved = (string) file_get_contents($schemaPath);
    $renamed = str_replace('function isOwner(', 'function isAuthor(', $saved);

    [$sent] = serve([
        ...handshake(),
        ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $schema, 'languageId' => 'php', 'version' => 1, 'text' => $saved]]],
        ['method' => 'textDocument/didChange', 'params' => ['textDocument' => ['uri' => $schema, 'version' => 2], 'contentChanges' => [['text' => $renamed]]]],
        ['id' => 2, 'method' => 'warrant/usages', 'params' => ['uri' => $schema, 'member' => 'isAuthor']],
        ['method' => 'textDocument/didChange', 'params' => ['textDocument' => ['uri' => $schema, 'version' => 3], 'contentChanges' => [['text' => $saved]]]],
        ['id' => 3, 'method' => 'warrant/usages', 'params' => ['uri' => $schema, 'member' => 'isOwner']],
    ]);

    expect(responseTo($sent, 2)['result']['name'])->toBe('is_author')
        ->and(responseTo($sent, 3)['result']['name'])->toBe('is_owner')
        ->and(responseTo($sent, 3)['result']['usages'])->not->toBeEmpty();
});

it('answers requests about an open document', function () {
    $uri = Uri::fromPath(fixtureRoot().'/rules.warrant');

    [$sent] = serve([
        ...handshake(),
        ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $uri, 'languageId' => 'warrant', 'version' => 1, 'text' => 'for documents { they can edit }']]],
        ['id' => 2, 'method' => 'textDocument/hover', 'params' => ['textDocument' => ['uri' => $uri], 'position' => ['line' => 0, 'character' => 26]]],
        ['id' => 3, 'method' => 'textDocument/completion', 'params' => ['textDocument' => ['uri' => $uri], 'position' => ['line' => 0, 'character' => 25]]],
        ['id' => 4, 'method' => 'textDocument/hover', 'params' => ['textDocument' => ['uri' => 'file:///not/open.warrant'], 'position' => ['line' => 0, 'character' => 0]]],
    ]);

    expect(responseTo($sent, 2)['result']['contents']['value'])->toStartWith('**ability `edit` on `documents`**')
        ->and(array_column(responseTo($sent, 3)['result']['items'], 'label'))->toContain('view', 'edit')
        ->and(responseTo($sent, 4)['result'])->toBeNull();
});

it('names the declaration at a position, and finds its uses in the project', function () {
    $uri = Uri::fromPath(fixtureRoot().'/rules.warrant');

    [$sent] = serve([
        ...handshake(),
        ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $uri, 'languageId' => 'warrant', 'version' => 1, 'text' => 'for documents { if is_owner they can edit }']]],
        ['id' => 2, 'method' => 'warrant/declaration', 'params' => ['textDocument' => ['uri' => $uri], 'position' => ['line' => 0, 'character' => 20]]],
        ['id' => 3, 'method' => 'warrant/usages', 'params' => ['uri' => Uri::fromPath(fixtureRoot().'/app/Schemas/DocumentSchema.php'), 'member' => 'isOwner']],
        ['id' => 4, 'method' => 'warrant/usages', 'params' => ['uri' => Uri::fromPath(fixtureRoot().'/app/Schemas/DocumentSchema.php'), 'member' => 'rules']],
    ]);

    expect(responseTo($sent, 2)['result'])->toMatchArray(['kind' => 'condition', 'name' => 'is_owner', 'member' => 'isOwner'])
        ->and(array_column(responseTo($sent, 3)['result']['usages'], 'uri'))->toContain($uri)
        ->and(responseTo($sent, 4)['result'])->toBeNull();
});

it('answers a request it does not know with an error, and ignores a notification it does not know', function () {
    [$sent] = serve([
        ...handshake(),
        ['method' => '$/setTrace', 'params' => ['value' => 'off']],
        ['id' => 2, 'method' => 'textDocument/rename', 'params' => []],
    ]);

    expect(responseTo($sent, 2)['error']['code'])->toBe(-32601)
        ->and(count($sent))->toBe(2);
});

it('refuses requests before the handshake', function () {
    [$sent] = serve([['id' => 1, 'method' => 'textDocument/hover', 'params' => []]]);

    expect(responseTo($sent, 1)['error']['code'])->toBe(-32002);
});

it('exits with 0 after a shutdown and 1 without one', function () {
    [, $afterShutdown] = serve([...handshake(), ['id' => 2, 'method' => 'shutdown'], ['method' => 'exit']]);
    [, $withoutShutdown] = serve([...handshake(), ['method' => 'exit']]);

    expect($afterShutdown)->toBe(0)
        ->and($withoutShutdown)->toBe(1);
});

it('starts without loading the project\'s Composer autoloader, so the project\'s platform check never stops it', function () {
    // The package laid out as Composer installs it, in a project whose autoloader
    // throws as Composer's platform check does on a PHP the project does not accept.
    $project = sys_get_temp_dir().'/warrant-server-'.bin2hex(random_bytes(4));
    $package = $project.'/vendor/patrickhanna/laravel-warrant';
    mkdir($package.'/bin', recursive: true);
    copy(dirname(__DIR__, 2).'/bin/warrant-language-server', $package.'/bin/warrant-language-server');
    symlink(dirname(__DIR__, 2).'/src', $package.'/src');
    file_put_contents($project.'/vendor/autoload.php', "<?php\nthrow new RuntimeException('Composer detected issues in your platform.');\n");

    $input = '';

    foreach ([
        ['id' => 1, 'method' => 'initialize', 'params' => ['rootUri' => Uri::fromPath($project), 'capabilities' => [], 'initializationOptions' => ['vocabulary' => 'static']]],
        ['id' => 2, 'method' => 'shutdown'],
        ['method' => 'exit'],
    ] as $message) {
        $body = json_encode(['jsonrpc' => '2.0', ...$message]);
        $input .= 'Content-Length: '.strlen($body)."\r\n\r\n".$body;
    }

    $process = proc_open([PHP_BINARY, $package.'/bin/warrant-language-server'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $project);
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    $exitCode = proc_close($process);

    unlink($package.'/src');
    unlink($package.'/bin/warrant-language-server');
    unlink($project.'/vendor/autoload.php');

    foreach ([$package.'/bin', $package, $project.'/vendor/patrickhanna', $project.'/vendor', $project] as $directory) {
        rmdir($directory);
    }

    expect($errors)->toBe('')
        ->and($output)->toContain('"serverInfo":{"name":"warrant-language-server"}')
        ->and($exitCode)->toBe(0);
});

it('formats a whole .warrant file, and the rule text in a PHP file only as a code action', function () {
    $warrant = Uri::fromPath(fixtureRoot().'/rules.warrant');
    $php = Uri::fromPath(fixtureRoot().'/app/Unsaved.php');
    $phpText = "<?php\n\nwarrant('if is_self   they can edit,view');\n";

    [$sent] = serve([
        ...handshake(),
        ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $warrant, 'languageId' => 'warrant', 'version' => 1, 'text' => "for documents{ they can   edit }\n"]]],
        ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $php, 'languageId' => 'php', 'version' => 1, 'text' => $phpText]]],
        ['id' => 2, 'method' => 'textDocument/formatting', 'params' => ['textDocument' => ['uri' => $warrant], 'options' => ['tabSize' => 4, 'insertSpaces' => true]]],
        ['id' => 3, 'method' => 'textDocument/codeAction', 'params' => ['textDocument' => ['uri' => $php], 'range' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 0, 'character' => 0]], 'context' => ['diagnostics' => [], 'only' => ['source']]]],
        ['id' => 4, 'method' => 'textDocument/codeAction', 'params' => ['textDocument' => ['uri' => $php], 'range' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 0, 'character' => 0]], 'context' => ['diagnostics' => []]]],
    ]);

    expect(responseTo($sent, 2)['result'])->toBe([[
        'range' => ['start' => ['line' => 0, 'character' => 0], 'end' => ['line' => 1, 'character' => 0]],
        'newText' => "for documents { they can edit }\n",
    ]])
        ->and(responseTo($sent, 3)['result'][0]['kind'])->toBe('source.format.warrant')
        ->and(responseTo($sent, 3)['result'][0]['edit']['changes'][$php])->toBe([[
            'range' => ['start' => ['line' => 2, 'character' => 9], 'end' => ['line' => 2, 'character' => 40]],
            'newText' => 'if is_self they can edit, view',
        ]])
        ->and(responseTo($sent, 4)['result'])->toBe([]);
});

it('registers formatting for .warrant files only when the editor can take a registration', function () {
    [$sent] = serve([
        ['id' => 1, 'method' => 'initialize', 'params' => [
            'rootUri' => Uri::fromPath(fixtureRoot()),
            'capabilities' => ['textDocument' => ['formatting' => ['dynamicRegistration' => true]]],
            'initializationOptions' => ['vocabulary' => 'static'],
        ]],
        ['method' => 'initialized', 'params' => []],
    ]);

    $registration = array_values(array_filter($sent, static fn (array $message): bool => ($message['method'] ?? null) === 'client/registerCapability'));

    expect(responseTo($sent, 1)['result']['capabilities']['documentFormattingProvider'])->toBeFalse()
        ->and($registration[0]['params']['registrations'][0]['method'])->toBe('textDocument/formatting')
        ->and($registration[0]['params']['registrations'][0]['registerOptions']['documentSelector'])->toContain(['pattern' => '**/*.warrant']);
});

it('completes a condition into its parentheses for an editor that takes snippets', function () {
    $uri = Uri::fromPath(fixtureRoot().'/rules.warrant');
    $initialize = static fn (bool $snippets): array => ['id' => 1, 'method' => 'initialize', 'params' => [
        'rootUri' => Uri::fromPath(fixtureRoot()),
        'capabilities' => ['textDocument' => ['completion' => ['completionItem' => ['snippetSupport' => $snippets]]]],
        'initializationOptions' => ['vocabulary' => 'static'],
    ]];
    $insertOf = static function (array $sent): array {
        foreach (responseTo($sent, 2)['result']['items'] as $item) {
            if ($item['label'] === 'in_folder') {
                return [$item['textEdit']['newText'], $item['insertTextFormat'] ?? null];
            }
        }

        return [];
    };
    $messages = [
        ['method' => 'initialized', 'params' => []],
        ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $uri, 'languageId' => 'warrant', 'version' => 1, 'text' => 'for documents { if  }']]],
        ['id' => 2, 'method' => 'textDocument/completion', 'params' => ['textDocument' => ['uri' => $uri], 'position' => ['line' => 0, 'character' => 19]]],
    ];

    expect($insertOf(serve([$initialize(true), ...$messages])[0]))->toBe(['in_folder($0)', 2])
        ->and($insertOf(serve([$initialize(false), ...$messages])[0]))->toBe(['in_folder', null]);
});

it('answers semantic token requests with the legend it announced, and none for a document not open', function () {
    $uri = Uri::fromPath(fixtureRoot().'/rules.warrant');

    [$sent] = serve([
        ...handshake(),
        ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $uri, 'languageId' => 'warrant', 'version' => 1, 'text' => 'for documents { if in_team(tenant_source) they can view }']]],
        ['id' => 2, 'method' => 'textDocument/semanticTokens/full', 'params' => ['textDocument' => ['uri' => $uri]]],
        ['id' => 3, 'method' => 'textDocument/semanticTokens/full', 'params' => ['textDocument' => ['uri' => 'file:///not/open.warrant']]],
    ]);

    expect(responseTo($sent, 1)['result']['capabilities']['semanticTokensProvider'])->toBe(['legend' => ['tokenTypes' => ['variable', 'namespace'], 'tokenModifiers' => ['readonly']], 'full' => true])
        ->and(responseTo($sent, 2)['result'])->toBe(['data' => [0, 27, 13, 0, 1]])
        ->and(responseTo($sent, 3)['result'])->toBe(['data' => []]);
});

/**
 * The handshake of an editor that asks the server to answer the standard usage
 * requests and colour all its rule text, as Zed does.
 *
 * @param array<string, mixed> $capabilities The editor's capabilities.
 * @return list<array<string, mixed>>
 */
function usageHandshake(array $capabilities = []): array
{
    return [
        ['id' => 1, 'method' => 'initialize', 'params' => [
            'rootUri' => Uri::fromPath(fixtureRoot()),
            'capabilities' => $capabilities,
            'initializationOptions' => ['vocabulary' => 'static', 'usageRequests' => true, 'ruleTextTokens' => true],
        ]],
        ['method' => 'initialized', 'params' => []],
    ];
}

it('answers the standard usage requests only for an editor that asks it to', function () {
    $uri = Uri::fromPath(fixtureRoot().'/rules.warrant');
    $requests = [
        ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $uri, 'languageId' => 'warrant', 'version' => 1, 'text' => 'for documents { if is_owner they can view }']]],
        ['id' => 2, 'method' => 'textDocument/references', 'params' => ['textDocument' => ['uri' => $uri], 'position' => ['line' => 0, 'character' => 21], 'context' => ['includeDeclaration' => true]]],
        ['id' => 3, 'method' => 'textDocument/prepareRename', 'params' => ['textDocument' => ['uri' => $uri], 'position' => ['line' => 0, 'character' => 21]]],
        ['id' => 4, 'method' => 'textDocument/documentHighlight', 'params' => ['textDocument' => ['uri' => $uri], 'position' => ['line' => 0, 'character' => 21]]],
        ['id' => 5, 'method' => 'textDocument/codeLens', 'params' => ['textDocument' => ['uri' => $uri]]],
    ];

    [$without] = serve([...handshake(), ...$requests]);
    [$with] = serve([...usageHandshake(), ...$requests]);

    expect(responseTo($without, 1)['result']['capabilities'])->not->toHaveKeys(['referencesProvider', 'renameProvider', 'documentHighlightProvider', 'codeLensProvider'])
        ->and(responseTo($without, 2)['error']['code'])->toBe(-32601)
        ->and(responseTo($without, 5)['error']['code'])->toBe(-32601)
        ->and(responseTo($with, 1)['result']['capabilities'])->toMatchArray([
            'referencesProvider' => true,
            'renameProvider' => ['prepareProvider' => true],
            'documentHighlightProvider' => true,
            'codeLensProvider' => ['resolveProvider' => false],
        ])
        ->and(responseTo($with, 2)['result'])->toHaveCount(6)
        ->and(responseTo($with, 3)['result']['placeholder'])->toBe('is_owner')
        ->and(responseTo($with, 4)['result'])->toBeNull()
        ->and(responseTo($with, 5)['result'])->toBe([]);
});

it('announces the rule-text legend to an editor that asks for every token', function () {
    [$sent] = serve(usageHandshake());

    expect(responseTo($sent, 1)['result']['capabilities']['semanticTokensProvider']['legend']['tokenTypes'])->toContain('keyword', 'function', 'property');
});

it('fails a refused rename with the reason, as a request that failed', function () {
    $uri = Uri::fromPath(fixtureRoot().'/rules.warrant');

    [$sent] = serve([
        ...usageHandshake(),
        ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $uri, 'languageId' => 'warrant', 'version' => 1, 'text' => 'for documents { they can archive }']]],
        ['id' => 2, 'method' => 'textDocument/prepareRename', 'params' => ['textDocument' => ['uri' => $uri], 'position' => ['line' => 0, 'character' => 27]]],
        ['id' => 3, 'method' => 'textDocument/rename', 'params' => ['textDocument' => ['uri' => $uri], 'position' => ['line' => 0, 'character' => 27], 'newName' => 'store']],
    ]);

    expect(responseTo($sent, 2)['error'])->toBe(['code' => -32803, 'message' => 'An ability is not renamed with its uses in rule text.'])
        ->and(responseTo($sent, 3)['error']['code'])->toBe(-32803);
});

it('renames with change annotations only for an editor that takes them', function () {
    $uri = Uri::fromPath(fixtureRoot().'/rules.warrant');
    $requests = [
        ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $uri, 'languageId' => 'warrant', 'version' => 1, 'text' => 'for documents { if is_owner they can view }']]],
        ['id' => 2, 'method' => 'textDocument/rename', 'params' => ['textDocument' => ['uri' => $uri], 'position' => ['line' => 0, 'character' => 21], 'newName' => 'is_author']],
    ];

    [$plain] = serve([...usageHandshake(), ...$requests]);
    [$annotated] = serve([...usageHandshake(['workspace' => ['workspaceEdit' => ['changeAnnotationSupport' => ['groupsOnLabel' => true]]]]), ...$requests]);

    expect(responseTo($plain, 2)['result'])->toHaveKey('changes')
        ->and(responseTo($annotated, 2)['result'])->toHaveKey('documentChanges');
});

it('asks an editor that can be asked to request its code lenses again once the schemas are read', function () {
    $refreshes = static fn (array $sent): int => count(array_filter($sent, static fn (array $message): bool => ($message['method'] ?? null) === 'workspace/codeLens/refresh'));
    $uri = Uri::fromPath(fixtureRoot().'/rules.warrant');
    $open = ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => ['uri' => $uri, 'languageId' => 'warrant', 'version' => 1, 'text' => '']]];

    [$refreshing] = serve([...usageHandshake(['workspace' => ['codeLens' => ['refreshSupport' => true]]]), $open]);
    [$notRefreshing] = serve([...usageHandshake(), $open]);
    [$notAsked] = serve([...handshake(), $open]);

    expect($refreshes($refreshing))->toBe(1)
        ->and($refreshes($notRefreshing))->toBe(0)
        ->and($refreshes($notAsked))->toBe(0);
});
