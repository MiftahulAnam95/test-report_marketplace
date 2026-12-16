<?php

namespace App\Services\Import;

use App\Imports\BaseImportParser;

class ParserRegistry
{
    /** @var array<string, BaseImportParser> */
    private array $parsers = [];

    public function for(string $fileType): BaseImportParser
    {
        if (! isset($this->parsers[$fileType])) {
            $class = config('marketplace.file_types.'.$fileType.'.parser');
            if (! is_string($class) || ! class_exists($class)) {
                throw new \InvalidArgumentException("Jenis file tidak dikenal: {$fileType}");
            }
            $this->parsers[$fileType] = new $class();
        }

        return $this->parsers[$fileType];
    }

    /** @return array<int, string> */
    public function types(): array
    {
        return array_keys((array) config('marketplace.file_types', []));
    }
}
