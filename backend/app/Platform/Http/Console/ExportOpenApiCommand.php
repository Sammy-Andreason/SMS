<?php

declare(strict_types=1);

namespace App\Platform\Http\Console;

use Illuminate\Console\Command;
use JsonException;
use stdClass;

/**
 * `php artisan api:openapi`: writes the API description to docs/api/openapi-v1.json (or --path), through Scramble's
 * `scramble:export`, re-encoded so a diff shows only real changes: pretty JSON, object keys sorted at every depth
 * (lists keep their order), unescaped slashes and unicode, and a trailing newline. Every API task runs it and commits
 * the file; OpenApiSpecTest fails when the two differ.
 */
final class ExportOpenApiCommand extends Command
{
    /** @var string */
    protected $signature = 'api:openapi {--path= : Where to write the description (default docs/api/openapi-v1.json)}';

    /** @var string */
    protected $description = 'Write the generated OpenAPI description of the API';

    /**
     * @throws JsonException
     */
    public function handle(): int
    {
        $option = $this->option('path');
        $path = is_string($option) && $option !== '' ? $option : base_path('../docs/api/openapi-v1.json');
        $raw = tempnam(sys_get_temp_dir(), 'scramble-');

        if ($raw === false) {
            $this->error('Could not make a temporary file.');

            return self::FAILURE;
        }

        try {
            if ($this->callSilently('scramble:export', ['--path' => $raw]) !== self::SUCCESS) {
                $this->error('scramble:export failed.');

                return self::FAILURE;
            }

            $document = json_decode((string) file_get_contents($raw), false, 512, JSON_THROW_ON_ERROR);
        } finally {
            @unlink($raw);
        }

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, json_encode(self::sorted($document), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
        $this->info("API description written to {$path}.");

        return self::SUCCESS;
    }

    /** Objects (decoded as stdClass, so {} stays {}) with their keys sorted at every depth; lists keep their order. */
    private static function sorted(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::sorted(...), $value);
        }

        if (! $value instanceof stdClass) {
            return $value;
        }

        $properties = get_object_vars($value);
        ksort($properties, SORT_STRING);

        $sorted = new stdClass;
        foreach ($properties as $name => $property) {
            $sorted->{$name} = self::sorted($property);
        }

        return $sorted;
    }
}
