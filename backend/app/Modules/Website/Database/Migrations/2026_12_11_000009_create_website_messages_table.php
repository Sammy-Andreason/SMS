<?php

declare(strict_types=1);

use App\Modules\Website\MessageKind;
use App\Platform\Identity\Phone;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `website_messages` (Master, audited): the admission enquiries and contact messages visitors send from the school's
     * website (website plan W11, N11, N24): the kind, who sent it and one way to reach them (an email or a phone, never
     * both: the form has one field), the child's name and grade (an enquiry's only), the message, whether an email
     * notice was queued, whether the honeypot was filled (possible spam, never noticed), and who marked it handled,
     * when, with their note. What the visitor sent never changes; once handled a row is frozen. Never deleted (N6).
     */
    public function up(): void
    {
        Schema::create('website_messages', function (Blueprint $table) {
            $table->tenant();
            $table->enum_check('kind', MessageKind::class);
            $table->text('name');
            $table->text('email')->nullable();
            $table->text('phone')->nullable();
            $table->text('child_name')->nullable();
            $table->text('grade')->nullable();
            $table->text('message');
            $table->boolean('noticed')->default(false);
            $table->boolean('suspected_spam')->default(false);
            $table->timestampTz('handled_at')->nullable();
            $table->foreignUuid('handled_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('handled_note')->nullable();
            // The FK to the global users table needs its own index; it cannot lead with school_id.
            $table->index('handled_by_user_id');
            $table->index(['school_id', 'created_at']);

            $table->checkConstraint('one_reach', 'num_nonnulls(email, phone) = 1');
            $table->checkConstraint('email_normalised', "email is null or (email = lower(email) and email !~ '\\s')");
            $table->checkConstraint('phone_any', "phone is null or phone ~ '".Phone::STORED_ANY_PATTERN."'");
            $table->checkConstraint('spam_not_noticed', 'not (suspected_spam and noticed)');
            $table->checkConstraint('child_fields', "kind = 'enquiry' or (child_name is null and grade is null)");
            $table->checkConstraint('handled_complete', '(handled_at is null) = (handled_by_user_id is null) and (handled_at is null) = (handled_note is null)');

            $table->immutableColumns(['kind', 'name', 'email', 'phone', 'child_name', 'grade', 'message', 'noticed', 'suspected_spam', 'created_at']);
            $table->freezeOnceSet('handled_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_messages');
    }
};
