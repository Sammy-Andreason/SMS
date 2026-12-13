<?php

declare(strict_types=1);

use App\Modules\Discipline\DisciplinePermission as P;
use App\Modules\Discipline\Http\Api\V1\ChildNotesController;
use App\Modules\Discipline\Http\Api\V1\NotesController;
use Illuminate\Support\Facades\Route;

// Discipline's v1 API, under /api/v1 (routes/api.php). Always on (no switch), so its routes carry no `module:`
// middleware. A note is never edited (S35): there is no PUT, PATCH or DELETE. The staff routes take
// discipline.note.create; who sees which note is NoteVisibility's (S211).
Route::middleware(['auth:sanctum', 'school'])->prefix('schools/{school}')->group(function (): void {
    Route::post('discipline/notes', [NotesController::class, 'store'])->can(P::NOTE_CREATE);
    Route::get('discipline/notes', [NotesController::class, 'index'])->can(P::NOTE_CREATE);
    Route::get('discipline/students/{student}/notes', [NotesController::class, 'forStudent'])->can(P::NOTE_CREATE);
    Route::post('discipline/notes/{note}/withdraw', [NotesController::class, 'withdraw'])->can(P::NOTE_CREATE)->middleware('idempotent');

    Route::get('children/{student}/discipline-notes', [ChildNotesController::class, 'index'])->can(P::NOTE_VIEW_CHILD);
    Route::post('children/{student}/discipline-notes/{note}/acknowledge', [ChildNotesController::class, 'acknowledge'])->can(P::NOTE_VIEW_CHILD)->middleware('idempotent');

    Route::get('student/me/discipline-notes', [ChildNotesController::class, 'mine'])->can(P::NOTE_VIEW_SELF);
});
