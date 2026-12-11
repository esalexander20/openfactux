<?php

namespace App\Services\Dte;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/** Validates a DTE against Hacienda's official JSON schema (draft-07). */
class SchemaValidator
{
    /** @return list<array{path:string,message:string}> */
    public function errors(array $dte, string $schemaFile): array
    {
        $schema = json_decode(file_get_contents(config('hacienda.schemas_path').'/'.basename($schemaFile)));
        unset($schema->{'$schema'}, $schema->{'$id'}); // validate as plain draft-07, no remote refs

        $validator = new Validator();
        $validator->setMaxErrors(50)->setStopAtFirstError(false); // report every problem at once
        // Round-trip so PHP assoc arrays become JSON objects (and lists stay arrays).
        $result = $validator->validate(json_decode(json_encode($dte, JSON_PRESERVE_ZERO_FRACTION)), $schema);

        if ($result->isValid()) {
            return [];
        }

        $out = [];
        foreach ((new ErrorFormatter())->format($result->error(), true) as $path => $messages) {
            foreach ($messages as $m) {
                $out[] = ['path' => $path === '/' ? '/' : $path, 'message' => $m];
            }
        }

        return $out;
    }
}
