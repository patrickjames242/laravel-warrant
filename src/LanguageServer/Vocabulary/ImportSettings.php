<?php

namespace Warrant\LanguageServer\Vocabulary;

use Warrant\DSL\Imports\ImportResolver;
use Warrant\DSL\Imports\IndexFileImporter;
use Warrant\DSL\Parsing\DiagnosticCode;

/**
 * How a project's imports find their files, as the language server learns it:
 * read from `config/warrant.php`, or from the running application.
 *
 * What is read from source may be only part of it: an alias whose path is
 * worked out by code, or one a package adds with `Warrant::importAlias()`, is
 * not in the text, and neither is what a directory importer of the project's
 * own finds. So a mistake that such a part could make right is not reported:
 * no alias matching a path, when not every alias is known, and a directory
 * with no `index.warrant`, when another importer reads directories.
 */
final readonly class ImportSettings
{
    /**
     * @param string $basePath What a path starting with `/` is relative to.
     * @param array<string, string> $aliases Each alias known, and the file or
     *   directory it stands for.
     * @param bool $everyAliasKnown Whether $aliases are all the project has.
     * @param bool $readsDirectoryIndexes Whether a directory is imported as its
     *   `index.warrant`, as the default directory importer does.
     */
    public function __construct(
        public string $basePath,
        public array $aliases = [],
        public bool $everyAliasKnown = true,
        public bool $readsDirectoryIndexes = true,
    ) {
    }

    /**
     * The settings of $resolver, the application's own.
     */
    public static function of(ImportResolver $resolver): self
    {
        return new self(
            $resolver->basePath(),
            $resolver->aliases(),
            readsDirectoryIndexes: $resolver->directoryImporter() instanceof IndexFileImporter,
        );
    }

    /**
     * A resolver finding files as the project does, as far as these settings
     * know it.
     */
    public function resolver(): ImportResolver
    {
        return new ImportResolver($this->basePath, $this->aliases, new IndexFileImporter);
    }

    /**
     * Whether a mistake of kind $code may be one these settings cannot see is
     * none, so is not reported.
     */
    public function mayBeWrongAbout(DiagnosticCode $code): bool
    {
        return ($code === DiagnosticCode::UnknownImportAlias && ! $this->everyAliasKnown)
            || ($code === DiagnosticCode::ImportDirectoryWithoutIndex && ! $this->readsDirectoryIndexes);
    }

    /**
     * The settings as the application process writes them.
     *
     * @return array{base_path: string, aliases: array<string, string>, every_alias_known: bool, reads_directory_indexes: bool}
     */
    public function toArray(): array
    {
        return [
            'base_path' => $this->basePath,
            'aliases' => $this->aliases,
            'every_alias_known' => $this->everyAliasKnown,
            'reads_directory_indexes' => $this->readsDirectoryIndexes,
        ];
    }

    /**
     * The settings the application process wrote, or null when it wrote none
     * that can be read.
     *
     * @param mixed $data What the process wrote under `imports`.
     */
    public static function fromArray(mixed $data): ?self
    {
        if (! is_array($data) || ! is_string($data['base_path'] ?? null) || ! is_array($data['aliases'] ?? null)) {
            return null;
        }

        return new self(
            $data['base_path'],
            array_filter($data['aliases'], 'is_string'),
            (bool) ($data['every_alias_known'] ?? true),
            (bool) ($data['reads_directory_indexes'] ?? true),
        );
    }
}
