<?php

declare(strict_types=1);

use App\Modules\Website\Http\Preview\PreviewEvent;
use App\Modules\Website\Http\Preview\PreviewPage;
use App\Modules\Website\Http\Preview\PreviewPages;
use App\Modules\Website\Http\Preview\PreviewPost;
use App\Modules\Website\Livewire\Events;
use App\Modules\Website\Livewire\Gallery;
use App\Modules\Website\Livewire\Messages;
use App\Modules\Website\Livewire\Pages;
use App\Modules\Website\Livewire\People;
use App\Modules\Website\Livewire\Posts;
use App\Modules\Website\Livewire\Start;
use Illuminate\Support\Facades\Route;

// Website staff screens, inside the /s/{school:slug} group (auth, school.web), all under website.manage. Each Action
// checks it again. Every other staff route of the module goes in a group with prefix `website`, names `website.*` and
// middleware ['can:website.manage', 'module:website'] (later tasks).

// The start route (switch.startRoute): it is how the website gets switched on, so it has no `module:website`.
Route::livewire('/website/start', Start::class)->middleware('can:website.manage')->name('website.start');

Route::prefix('website')->name('website.')->middleware(['can:website.manage', 'module:website'])->group(function (): void {
    // The preview of the public pages (PreviewPages): each content task adds its page here.
    Route::get('/preview', [PreviewPages::class, 'home'])->name('preview.home');
    Route::get('/preview/posts/{post}', PreviewPost::class)->name('preview.post');
    Route::get('/preview/events/{event}', PreviewEvent::class)->name('preview.event');
    Route::get('/preview/pages/{page}', PreviewPage::class)->name('preview.page');

    // Page text (W9): the pages (each one's row made on opening the list) and one page's boxes, with Save draft,
    // Preview, Publish and Discard. {page} is the page's row id.
    Route::livewire('/pages', Pages\Index::class)->name('pages');
    Route::livewire('/pages/{page}', Pages\Form::class)->name('pages.edit');

    // News & Updates (W6): the list (publish, unpublish, delete) and the form.
    Route::livewire('/posts', Posts\Index::class)->name('posts');
    Route::livewire('/posts/new', Posts\Form::class)->name('posts.create');
    Route::livewire('/posts/{post}/edit', Posts\Form::class)->name('posts.edit');

    // Events (W7): the list (publish, unpublish, delete) and the form with its photo panel and write-up.
    Route::livewire('/events', Events\Index::class)->name('events');
    Route::livewire('/events/new', Events\Form::class)->name('events.create');
    Route::livewire('/events/{event}/edit', Events\Form::class)->name('events.edit');

    // The gallery (W8): the albums (add, order, delete) and one album's screen (rename, its photo panel).
    Route::livewire('/gallery', Gallery\Index::class)->name('gallery');
    Route::livewire('/gallery/{album}', Gallery\Album::class)->name('gallery.album');

    // Our People (W10): the groups and people of the About page, on one screen.
    Route::livewire('/people', People::class)->name('people');

    // Messages (W11): the enquiries and contact messages from the public forms, newest first; Mark handled with a note.
    Route::livewire('/messages', Messages\Index::class)->name('messages');
});
