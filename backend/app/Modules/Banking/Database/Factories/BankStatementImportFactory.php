<?php

declare(strict_types=1);

namespace App\Modules\Banking\Database\Factories;

use App\Modules\Banking\Models\BankStatementImport;
use App\Modules\Banking\StatementImportStatus;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A statement waiting for its job, on a new bank account's details, with no typed balances.
 *
 * @extends Factory<BankStatementImport>
 */
class BankStatementImportFactory extends Factory
{
    protected $model = BankStatementImport::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bank_account_id' => fn (): string => BankAccountFactory::new()->createOne()->id,
            'file_id' => fn (): string => StoredFile::factory()->createOne()->id,
            'file_sha256' => fn (): string => hash('sha256', (string) Str::uuid7()),
            'uploaded_by_user_id' => fn (): string => User::factory()->createOne()->id,
            'status' => StatementImportStatus::Queued,
            'errors' => [],
        ];
    }
}
