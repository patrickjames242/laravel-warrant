<?php

namespace Warrant\DSL\Imports;

/**
 * What an import of a directory brings in: the rule files in it, in the order
 * they are imported. The one the application uses is named in
 * `config/warrant.php`, under `imports.directory_importer`.
 */
interface IDirectoryImporter
{
    /**
     * The `.warrant` files an import of $directory brings in, in order. None
     * means the directory has nothing to import, which is reported against the
     * import.
     *
     * @param string $directory The directory's real path.
     * @return list<string>
     */
    public function filesIn(string $directory): array;
}
