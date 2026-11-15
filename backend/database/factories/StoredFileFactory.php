<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Platform\Files\FileRetention;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Tests only: real files are stored by FileStore. A small PDF of the current school, its bytes written to the
 * files disk (which every test fakes), so a download of it answers like a real one.
 *
 * @extends Factory<StoredFile>
 */
class StoredFileFactory extends Factory
{
    protected $model = StoredFile::class;

    public const string CONTENTS = "%PDF-1.4\n% factory\n%%EOF\n";

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $id = (string) Str::uuid7();
        $school = app(CurrentSchool::class)->require();

        return [
            'id' => $id,
            'disk' => (string) config('files.disk'),
            'path' => "schools/{$school->id}/tests/2026/{$id}.pdf",
            'mime' => 'application/pdf',
            'size_bytes' => strlen(self::CONTENTS),
            'sha256' => hash('sha256', self::CONTENTS),
            'original_name' => 'document.pdf',
            'uploaded_by_user_id' => null,
            'retention' => FileRetention::Keep,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (StoredFile $file): void {
            Storage::disk($file->disk)->put($file->path, self::CONTENTS);
        });
    }
}
