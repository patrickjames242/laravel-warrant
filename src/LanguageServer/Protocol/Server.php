<?php

namespace Warrant\LanguageServer\Protocol;

use Closure;
use Throwable;
use Warrant\LanguageServer\Documents\Document;
use Warrant\LanguageServer\Documents\Uri;
use Warrant\LanguageServer\Features\CodeActions;
use Warrant\LanguageServer\Features\CodeLenses;
use Warrant\LanguageServer\Features\Completion;
use Warrant\LanguageServer\Features\Definition;
use Warrant\LanguageServer\Features\Diagnostics;
use Warrant\LanguageServer\Features\DocumentHighlights;
use Warrant\LanguageServer\Features\DocumentSymbols;
use Warrant\LanguageServer\Features\Formatting;
use Warrant\LanguageServer\Features\Hover;
use Warrant\LanguageServer\Features\InlayHints;
use Warrant\LanguageServer\Features\Occurrences;
use Warrant\LanguageServer\Features\References;
use Warrant\LanguageServer\Features\Rename;
use Warrant\LanguageServer\Features\SemanticTokens;
use Warrant\LanguageServer\Features\Usages;
use Warrant\LanguageServer\Vocabulary\ApplicationVocabularyProcess;
use Warrant\LanguageServer\Vocabulary\StaticSchemaScanner;
use Warrant\LanguageServer\Vocabulary\VocabularyIndex;
use Warrant\LanguageServer\VocabularyMode;
use Warrant\LanguageServer\Workspace;

/**
 * The Warrant language server: reads the editor's messages, keeps the open
 * documents and the project's schemas, and answers.
 *
 * Diagnostics are sent once the editor has gone quiet for a moment, so a burst
 * of typing is analysed once rather than at every keystroke. The schemas are read
 * from source straight away, and in `auto` mode also from the running
 * application in a child process, whose answer replaces the reading from source
 * whenever it arrives.
 */
final class Server
{
    /** How long the editor must be quiet before diagnostics are sent, in seconds. */
    private const QUIET = 0.15;

    private const METHOD_NOT_FOUND = -32601;
    private const INTERNAL_ERROR = -32603;
    private const SERVER_NOT_INITIALIZED = -32002;
    private const REQUEST_FAILED = -32803;

    /** The `FileChangeType` of a file changed in place, not created or deleted. */
    private const FILE_CHANGED = 2;

    private Workspace $workspace;

    /** @var array<string, true> The documents whose diagnostics are out of date, by URI. */
    private array $stale = [];

    private bool $vocabularyStale = false;

    /**
     * Whether a PHP file open in the editor has changed since the schemas were
     * last read from source, so they are read from source again, as the editor
     * has them, once it is quiet.
     */
    private bool $sourceStale = false;

    private ?ApplicationVocabularyProcess $application = null;

    /** The last reading from the running application, kept while the next is read. */
    private ?VocabularyIndex $applicationVocabulary = null;

    /** The last reading from source, which the application's reading is merged over. */
    private ?VocabularyIndex $latestFromSource = null;

    private bool $initialized = false;

    private bool $shutdown = false;

    private ?int $exitCode = null;

    private bool $canWatchFiles = false;

    /** Whether the editor takes formatting registered for `.warrant` files only. */
    private bool $canRegisterFormatting = false;

    /** Whether the editor takes completions written as snippets. */
    private bool $takesSnippets = false;

    /**
     * Whether the editor asked the server to answer the standard references,
     * rename, document highlight and code lens requests, with the
     * `usageRequests` initialization option. An editor that finds usages
     * through `warrant/usages` itself leaves it off.
     */
    private bool $usageRequests = false;

    /**
     * Whether the editor asked for every token of the rule text in a PHP file
     * as a semantic token, with the `ruleTextTokens` initialization option.
     */
    private bool $ruleTextTokens = false;

    /** Whether the editor takes change annotations in a workspace edit. */
    private bool $takesChangeAnnotations = false;

    /** Whether the editor can be asked to request its code lenses again. */
    private bool $canRefreshCodeLenses = false;

    /** Whether the schemas have changed since the editor last asked for code lenses. */
    private bool $codeLensesStale = false;

    private int $nextRequestId = 1;

    /**
     * @param StdioTransport $transport How messages are read and written.
     * @param string $script The server's entry script, run again with
     *   `--vocabulary` to read the running application.
     * @param bool $canWait Whether the platform can wait on several streams at
     *   once; without it, input is read as it comes and the application is read
     *   to the end before going on.
     * @param resource|null $log Where the server notes what it is doing, which an
     *   editor shows in its output for the server; standard error when null.
     */
    public function __construct(
        private readonly StdioTransport $transport,
        private readonly string $script,
        private readonly bool $canWait = PHP_OS_FAMILY !== 'Windows',
        private $log = null,
    ) {
        $this->workspace = new Workspace;
    }

    /**
     * Serve until the editor says to exit or closes the connection, and return
     * the exit code: 0 after a shutdown, 1 otherwise.
     */
    public function run(): int
    {
        while (true) {
            while (($message = $this->transport->next()) !== null) {
                $this->handle($message);

                if ($this->exitCode !== null) {
                    $this->application?->stop();

                    return $this->exitCode;
                }
            }

            if (! $this->canWait) {
                $this->catchUp();

                if (! $this->transport->fill()) {
                    return $this->shutdown ? 0 : 1;
                }

                continue;
            }

            $read = [$this->transport->input(), ...($this->application?->streams() ?? [])];
            $write = null;
            $except = null;
            $waiting = $this->stale !== [] || $this->vocabularyStale || $this->sourceStale;
            $timeout = $waiting ? self::QUIET : ($this->application !== null ? 0.5 : null);

            $ready = @stream_select($read, $write, $except, $timeout === null ? null : 0, $timeout === null ? null : (int) ($timeout * 1_000_000));

            if ($ready === false) {
                $this->catchUp();

                if (! $this->transport->fill()) {
                    return $this->shutdown ? 0 : 1;
                }

                continue;
            }

            if ($this->application !== null) {
                $this->readApplication();
            }

            if (in_array($this->transport->input(), $read, true)) {
                if (! $this->transport->fill()) {
                    $this->application?->stop();

                    return $this->shutdown ? 0 : 1;
                }

                continue;
            }

            if ($ready === 0) {
                $this->catchUp();
            }
        }
    }

    /**
     * Answer one message from the editor.
     *
     * @param array<string, mixed> $message A JSON-RPC request, notification or
     *   response.
     */
    public function handle(array $message): void
    {
        $method = $message['method'] ?? null;
        $id = $message['id'] ?? null;

        // A response to a request the server sent; nothing waits on it.
        if (! is_string($method)) {
            return;
        }

        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        try {
            if (! $this->initialized && $method !== 'initialize' && $method !== 'exit') {
                if ($id !== null) {
                    $this->transport->send(['id' => $id, 'error' => ['code' => self::SERVER_NOT_INITIALIZED, 'message' => 'The server has not been initialized.']]);
                }

                return;
            }

            $result = $this->dispatch($method, $params, $id !== null);

            if ($id !== null) {
                $this->transport->send(['id' => $id, 'result' => $result]);
            }
        } catch (MethodNotFound) {
            if ($id !== null) {
                $this->transport->send(['id' => $id, 'error' => ['code' => self::METHOD_NOT_FOUND, 'message' => "Unhandled method {$method}."]]);
            }
        } catch (RequestFailed $failure) {
            if ($id !== null) {
                $this->transport->send(['id' => $id, 'error' => ['code' => self::REQUEST_FAILED, 'message' => $failure->getMessage()]]);
            }
        } catch (Throwable $error) {
            $this->log("{$method} failed: {$error->getMessage()} at {$error->getFile()}:{$error->getLine()}");

            if ($id !== null) {
                $this->transport->send(['id' => $id, 'error' => ['code' => self::INTERNAL_ERROR, 'message' => $error->getMessage()]]);
            }
        }
    }

    /**
     * @param string $method The message's method.
     * @param array<string, mixed> $params Its parameters.
     * @param bool $isRequest Whether it expects an answer.
     *
     * @throws MethodNotFound For a request the server does not answer.
     */
    private function dispatch(string $method, array $params, bool $isRequest): mixed
    {
        /* A request is answered against the editor's latest text, so a PHP file
           changed just before it is read now rather than once the editor is
           quiet: a rename puts a method's old name back just before it asks
           where that name is used. */
        if ($isRequest) {
            $this->catchUpOnSource();
        }

        $document = $this->documentOf($params);
        $position = is_array($params['position'] ?? null) ? $params['position'] : [];

        return match ($method) {
            'initialize' => $this->initialize($params),
            'initialized' => $this->afterInitialized(),
            'shutdown' => $this->shutDown(),
            'exit' => $this->exit(),
            'textDocument/didOpen' => $this->open($params),
            'textDocument/didChange' => $this->change($params),
            'textDocument/didClose' => $this->close($params),
            'workspace/didChangeWatchedFiles' => $this->filesChanged($params),
            'textDocument/hover' => $document === null ? null : Hover::at($this->workspace, $document, $position),
            'textDocument/definition' => $document === null ? null : Definition::at($this->workspace, $document, $position),
            'textDocument/completion' => ['isIncomplete' => false, 'items' => $document === null ? [] : Completion::at($this->workspace, $document, $position, $this->takesSnippets)],
            'textDocument/inlayHint' => $document === null ? [] : InlayHints::in($this->workspace, $document, is_array($params['range'] ?? null) ? $params['range'] : []),
            'textDocument/documentSymbol' => $document === null ? [] : DocumentSymbols::of($this->workspace, $document),
            'textDocument/semanticTokens/full' => ['data' => $document === null ? [] : SemanticTokens::of($this->workspace, $document, $this->ruleTextTokens)],
            'textDocument/codeAction' => $document === null ? [] : [
                ...CodeActions::for($this->workspace, $document, is_array($params['context'] ?? null) ? $params['context'] : []),
                ...Formatting::codeActions($document, is_array($params['context'] ?? null) ? $params['context'] : [], $this->workspace->root),
            ],
            'textDocument/formatting' => $document === null ? null : Formatting::edits($document, $this->workspace->root),
            'warrant/declaration' => $document === null ? null : Usages::declarationAt($this->workspace, $document, $position),
            'warrant/usages' => $this->usages($params),
            'warrant/occurrences' => $document === null ? null : Occurrences::at($this->workspace, $document, $position),
            'textDocument/references' => $this->usageRequest(static fn (Workspace $workspace, Document $document): ?array => References::at($workspace, $document, $position, (bool) ($params['context']['includeDeclaration'] ?? false)), $document),
            'textDocument/prepareRename' => $this->usageRequest(static fn (Workspace $workspace, Document $document): ?array => Rename::prepare($workspace, $document, $position), $document),
            'textDocument/rename' => $this->usageRequest(fn (Workspace $workspace, Document $document): ?array => Rename::edits($workspace, $document, $position, (string) ($params['newName'] ?? ''), $this->takesChangeAnnotations), $document),
            'textDocument/documentHighlight' => $this->usageRequest(static fn (Workspace $workspace, Document $document): ?array => DocumentHighlights::at($workspace, $document, $position), $document),
            'textDocument/codeLens' => $this->usageRequest(fn (Workspace $workspace, Document $document): array => $this->codeLenses($document), $document) ?? [],
            default => $isRequest ? throw new MethodNotFound : null,
        };
    }

    /**
     * The answer $answer gives for $document to one of the standard usage
     * requests, when the editor asked the server to answer those.
     *
     * @param Closure(Workspace, Document): mixed $answer
     *
     * @throws MethodNotFound When the editor did not ask for them.
     */
    private function usageRequest(Closure $answer, ?Document $document): mixed
    {
        if (! $this->usageRequests) {
            throw new MethodNotFound;
        }

        if ($document === null) {
            return null;
        }

        // Without hearing of files changed, created and deleted, the project is searched afresh each time.
        if (! $this->canWatchFiles) {
            $this->workspace->forgetProjectFiles();
        }

        return $answer($this->workspace, $document);
    }

    /**
     * The code lenses of $document, which count the uses of the schemas as they
     * are known now.
     *
     * @return list<array<string, mixed>>
     */
    private function codeLenses(Document $document): array
    {
        $this->codeLensesStale = false;

        return CodeLenses::of($this->workspace, $document);
    }

    private function shutDown(): null
    {
        $this->shutdown = true;

        return null;
    }

    private function exit(): null
    {
        $this->exitCode = $this->shutdown ? 0 : 1;

        return null;
    }

    /**
     * A schema is a PHP file, so a changed PHP file means reading the schemas
     * again, once the editor is quiet. A file created or deleted changes which
     * files the project's rule text is searched in.
     *
     * @param array<string, mixed> $params The notification's parameters.
     */
    private function filesChanged(array $params): null
    {
        $this->workspace->forgetProjectAnswers();

        foreach (is_array($params['changes'] ?? null) ? $params['changes'] : [] as $change) {
            $uri = is_array($change) ? (string) ($change['uri'] ?? '') : '';

            if (! str_ends_with($uri, '.warrant')) {
                $this->vocabularyStale = true;
            }

            if (is_array($change) && ($change['type'] ?? null) !== self::FILE_CHANGED) {
                $this->workspace->forgetProjectFiles();
            }
        }

        return null;
    }

    /**
     * The handshake: what the server can do.
     *
     * @param array<string, mixed> $params The `initialize` request's parameters.
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $root = null;

        if (is_string($params['rootUri'] ?? null)) {
            $root = Uri::toPath($params['rootUri']);
        } elseif (is_array($params['workspaceFolders'] ?? null) && is_string($params['workspaceFolders'][0]['uri'] ?? null)) {
            $root = Uri::toPath($params['workspaceFolders'][0]['uri']);
        } elseif (is_string($params['rootPath'] ?? null)) {
            $root = $params['rootPath'];
        }

        $mode = VocabularyMode::tryFrom((string) ($params['initializationOptions']['vocabulary'] ?? 'auto')) ?? VocabularyMode::Auto;

        $this->workspace = new Workspace($root === null ? null : rtrim($root, '/\\'), $mode);
        $this->canWatchFiles = (bool) ($params['capabilities']['workspace']['didChangeWatchedFiles']['dynamicRegistration'] ?? false);
        $this->canRegisterFormatting = (bool) ($params['capabilities']['textDocument']['formatting']['dynamicRegistration'] ?? false);
        $this->takesSnippets = (bool) ($params['capabilities']['textDocument']['completion']['completionItem']['snippetSupport'] ?? false);
        $this->takesChangeAnnotations = (bool) ($params['capabilities']['workspace']['workspaceEdit']['changeAnnotationSupport'] ?? false);
        $this->canRefreshCodeLenses = (bool) ($params['capabilities']['workspace']['codeLens']['refreshSupport'] ?? false);
        $this->usageRequests = (bool) ($params['initializationOptions']['usageRequests'] ?? false);
        $this->ruleTextTokens = (bool) ($params['initializationOptions']['ruleTextTokens'] ?? false);
        $this->initialized = true;

        return [
            'capabilities' => [
                'positionEncoding' => 'utf-16',
                'textDocumentSync' => ['openClose' => true, 'change' => 1],
                'hoverProvider' => true,
                'definitionProvider' => true,
                'documentSymbolProvider' => true,
                'inlayHintProvider' => true,
                'semanticTokensProvider' => ['legend' => SemanticTokens::legend($this->ruleTextTokens), 'full' => true],
                'completionProvider' => ['triggerCharacters' => [' ', '(', '@', '.', ',']],
                'codeActionProvider' => ['codeActionKinds' => ['quickfix', Formatting::KIND]],
                /* Registered later for `.warrant` files only when the editor can
                   take that, so it is never offered as a PHP formatter. */
                'documentFormattingProvider' => ! $this->canRegisterFormatting,
                ...($this->usageRequests ? [
                    'referencesProvider' => true,
                    'renameProvider' => ['prepareProvider' => true],
                    'documentHighlightProvider' => true,
                    'codeLensProvider' => ['resolveProvider' => false],
                ] : []),
            ],
            'serverInfo' => ['name' => 'warrant-language-server'],
        ];
    }

    /**
     * Once the editor is ready: read the schemas, ask to hear when PHP files
     * change, since a schema is a PHP file, and offer formatting for `.warrant`
     * files.
     */
    private function afterInitialized(): null
    {
        $this->readVocabulary();
        $registrations = [];

        if ($this->canWatchFiles) {
            $registrations[] = [
                'id' => 'warrant-php-files',
                'method' => 'workspace/didChangeWatchedFiles',
                'registerOptions' => ['watchers' => [['globPattern' => '**/*.php'], ['globPattern' => '**/*.warrant'], ['globPattern' => '**/composer.lock']]],
            ];
        }

        if ($this->canRegisterFormatting) {
            $registrations[] = [
                'id' => 'warrant-formatting',
                'method' => 'textDocument/formatting',
                'registerOptions' => ['documentSelector' => [['language' => 'warrant'], ['pattern' => '**/*.warrant']]],
            ];
        }

        if ($registrations !== []) {
            $this->transport->send([
                'id' => 'warrant-'.$this->nextRequestId++,
                'method' => 'client/registerCapability',
                'params' => ['registrations' => $registrations],
            ]);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $params The `didOpen` parameters.
     */
    private function open(array $params): null
    {
        $item = is_array($params['textDocument'] ?? null) ? $params['textDocument'] : [];
        $uri = (string) ($item['uri'] ?? '');
        $path = Uri::toPath($uri);

        if ($path !== null) {
            $this->workspace->open(new Document($uri, $path, (string) ($item['text'] ?? ''), (int) ($item['version'] ?? 0)));
            $this->stale[$uri] = true;
            $this->sourceStale = $this->sourceStale || self::isPhp($path);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $params The `didChange` parameters.
     */
    private function change(array $params): null
    {
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $document = $this->workspace->document($uri);
        $changes = is_array($params['contentChanges'] ?? null) ? $params['contentChanges'] : [];
        $last = $changes === [] ? null : $changes[array_key_last($changes)];

        if ($document !== null && is_array($last) && is_string($last['text'] ?? null)) {
            $this->workspace->open($document->withText($last['text'], (int) ($params['textDocument']['version'] ?? $document->version + 1)));
            $this->stale[$uri] = true;
            $this->sourceStale = $this->sourceStale || self::isPhp($document->path);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $params The `didClose` parameters.
     */
    private function close(array $params): null
    {
        $uri = (string) ($params['textDocument']['uri'] ?? '');
        $this->sourceStale = $this->sourceStale || self::isPhp($this->workspace->document($uri)?->path ?? '');
        $this->workspace->close($uri);
        unset($this->stale[$uri]);
        $this->transport->send(['method' => 'textDocument/publishDiagnostics', 'params' => ['uri' => $uri, 'diagnostics' => []]]);

        return null;
    }

    /**
     * The uses of a declaration, for `warrant/usages`, whose parameters name it by
     * the `uri` of its file and the `member` of it that declares it.
     *
     * @param array<string, mixed> $params The request's parameters.
     * @return array<string, mixed>|null
     */
    private function usages(array $params): ?array
    {
        $path = is_string($params['uri'] ?? null) ? Uri::toPath($params['uri']) : null;
        $member = $params['member'] ?? null;

        // Without hearing of files changed, created and deleted, the project is searched afresh each time.
        if (! $this->canWatchFiles) {
            $this->workspace->forgetProjectFiles();
        }

        return $path === null || ! is_string($member) ? null : Usages::of($this->workspace, $path, $member);
    }

    /**
     * @param array<string, mixed> $params A request's parameters.
     */
    private function documentOf(array $params): ?Document
    {
        $uri = $params['textDocument']['uri'] ?? null;

        return is_string($uri) ? $this->workspace->document($uri) : null;
    }

    /**
     * Do what waits for a quiet moment: read the schemas again if a PHP file
     * changed, on disk or in the editor, and send the diagnostics that are out
     * of date.
     */
    private function catchUp(): void
    {
        if ($this->vocabularyStale) {
            $this->vocabularyStale = false;
            $this->sourceStale = false;
            /* A file saved may change which classes provide rules, which every
               analysis read, whether or not it changes the schemas. */
            $this->workspace->forgetAnalyses();
            $this->markEveryDocumentStale();
            $this->readVocabulary();
        } else {
            $this->catchUpOnSource();
        }

        foreach (array_keys($this->stale) as $uri) {
            $document = $this->workspace->document((string) $uri);

            if ($document !== null) {
                $this->transport->send([
                    'method' => 'textDocument/publishDiagnostics',
                    'params' => ['uri' => $document->uri, 'version' => $document->version, 'diagnostics' => Diagnostics::of($this->workspace, $document)],
                ]);
            }
        }

        $this->stale = [];

        /* The lenses count uses as the schemas say, so the editor asks for them
           again once the schemas have changed. */
        if ($this->codeLensesStale && $this->usageRequests && $this->canRefreshCodeLenses) {
            $this->codeLensesStale = false;
            $this->transport->send(['id' => 'warrant-'.$this->nextRequestId++, 'method' => 'workspace/codeLens/refresh']);
        }
    }

    /**
     * Read the project's schemas from source, and in `auto` mode start reading
     * them from the running application too.
     */
    private function readVocabulary(): void
    {
        $root = $this->workspace->root;

        if ($root === null || $this->workspace->mode === VocabularyMode::Off) {
            return;
        }

        $fromSource = $this->readSource();
        $this->log(sprintf('Read %d schema(s) and %d global schema(s) from source.', count($fromSource->schemas), count($fromSource->globals)));

        if ($this->workspace->mode !== VocabularyMode::Auto) {
            return;
        }

        $this->application?->stop();
        $this->application = ApplicationVocabularyProcess::start(PHP_BINARY, $this->script, $root);

        if ($this->application !== null && ! $this->canWait) {
            $this->application->wait();
            $this->readApplication();
        }
    }

    /**
     * Read the schemas from source again if a PHP file open in the editor has
     * changed since they were last read.
     */
    private function catchUpOnSource(): void
    {
        if (! $this->sourceStale) {
            return;
        }

        $this->sourceStale = false;

        if ($this->workspace->root !== null && $this->workspace->mode !== VocabularyMode::Off) {
            $this->readSource();
        }
    }

    /**
     * Read the project's schemas from source, the files open in the editor as
     * it has them, and use that reading.
     */
    private function readSource(): VocabularyIndex
    {
        $root = (string) $this->workspace->root;
        $fromSource = (new StaticSchemaScanner($root, $this->workspace->classFiles(), $this->openPhpFiles()))->scan();
        $this->latestFromSource = $fromSource;
        $this->useVocabulary($this->combined($fromSource));

        return $fromSource;
    }

    /**
     * The schemas to check rule text against: the reading from the running
     * application, with $fromSource filling in what it lacks. The application
     * reads only what is saved, so while a PHP file open in the editor differs
     * from what is saved, $fromSource, which reads the editor's text, is
     * preferred instead.
     *
     * @param VocabularyIndex $fromSource The latest reading from source.
     */
    private function combined(VocabularyIndex $fromSource): VocabularyIndex
    {
        if ($this->applicationVocabulary === null) {
            return $fromSource;
        }

        return $this->openPhpFiles(unsavedOnly: true) === []
            ? VocabularyIndex::merge($this->applicationVocabulary, $fromSource)
            : VocabularyIndex::merge($fromSource, $this->applicationVocabulary);
    }

    /**
     * The text of each PHP file open in the editor, by path.
     *
     * @param bool $unsavedOnly Only those whose text differs from what is saved.
     * @return array<string, string>
     */
    private function openPhpFiles(bool $unsavedOnly = false): array
    {
        $files = [];

        foreach ($this->workspace->documents() as $document) {
            if (self::isPhp($document->path) && (! $unsavedOnly || @file_get_contents($document->path) !== $document->text)) {
                $files[$document->path] = $document->text;
            }
        }

        return $files;
    }

    private static function isPhp(string $path): bool
    {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'php';
    }

    /**
     * Read what the application process has written, and once it has finished,
     * use its schemas.
     */
    private function readApplication(): void
    {
        if ($this->application === null || ! $this->application->read()) {
            return;
        }

        $read = $this->application->result();
        $error = $this->application->error();
        $this->application->stop();
        $this->application = null;

        if ($read === null) {
            $this->log('Could not read the schemas from the running application'.($error === null ? '.' : ": {$error}"));

            return;
        }

        $this->applicationVocabulary = $read;
        $this->useVocabulary($this->combined($this->latestFromSource ?? new VocabularyIndex));
        $this->log(sprintf('Read %d schema(s) and %d global schema(s) from the running application.', count($read->schemas), count($read->globals)));
    }

    /**
     * Check every open document against $vocabulary, when it differs from the
     * schemas known.
     *
     * @param VocabularyIndex $vocabulary The schemas.
     */
    private function useVocabulary(VocabularyIndex $vocabulary): void
    {
        if ($this->workspace->useVocabulary($vocabulary)) {
            $this->markEveryDocumentStale();
            $this->codeLensesStale = true;
        }
    }

    private function markEveryDocumentStale(): void
    {
        foreach (array_keys($this->workspace->documents()) as $uri) {
            $this->stale[$uri] = true;
        }
    }

    /**
     * @param string $message What to note, one line.
     */
    private function log(string $message): void
    {
        fwrite($this->log ?? STDERR, "[warrant] {$message}\n");
    }
}
