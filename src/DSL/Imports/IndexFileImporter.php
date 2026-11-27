<?php

namespace Warrant\DSL\Imports;

/**
 * Imports a directory as its `index.warrant`, which says what the directory
 * brings in, importing the rest of its files itself as it chooses.
 */
final class IndexFileImporter implements IDirectoryImporter
{
    public function filesIn(string $directory): array
    {
        $index = $directory.DIRECTORY_SEPARATOR.'index.warrant';

        return is_file($index) ? [$index] : [];
    }
}
