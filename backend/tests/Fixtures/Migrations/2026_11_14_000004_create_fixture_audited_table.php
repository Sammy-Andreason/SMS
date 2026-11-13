<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A test-only master table for the Auditable trait: a status that can mean archived, archived_at, and the
// classified columns (cid*) the real People tables will gain, which must be redacted in the audit log.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_audited', function (Blueprint $table) {
            $table->tenant();
            $table->text('name');
            $table->text('status')->default('open');
            $table->text('cid')->nullable();
            $table->text('cid_encrypted')->nullable();
            $table->text('cid_hash')->nullable();
            $table->timestampTz('archived_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_audited');
    }
};
