<?php

declare(strict_types=1);

use App\Modules\People\Models\Staff;
use App\Platform\Authorization\Role;
use App\Platform\Ui\Livewire\SchoolHome;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Website;

/*
 * The staff web's 403 and 404 pages and the home a facilitator sees (Stage 2 browser test M20): the school's look, the
 * school's name only to someone who may be in it, and a way back.
 */

afterEach(function (): void {
    ActsInSchool::none();
});

it('answers a refused page with the school\'s look, its name and a way back (M20)', function (): void {
    [$a] = twoSchools();
    $facilitator = ActsInSchool::userWithRole($a, Role::Facilitator);

    $page = http()->actingAs($facilitator, 'web')->get("/s/{$a->slug}/staff")->assertForbidden();
    $page->assertSee(__('ui.error.403_title'))->assertSee(__('ui.error.403_body'))
        ->assertSee($a->name)
        ->assertSee(route('school.home', ['school' => $a]), escape: false)
        ->assertSee(route('schools'), escape: false)
        ->assertSee('ui-btn', escape: false);
});

it('answers a page that is not there with the same look and a way back, saying nothing of another school (M20)', function (): void {
    [$a, $b] = twoSchools();
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    $elsewhere = inSchool($b, fn (): Staff => Staff::factory()->create(['name' => 'Elsewhere Person']));

    // Another school's record, and an id that is no one's: the same page, naming only the viewer's own school.
    $other = http()->actingAs($admin, 'web')->get("/s/{$a->slug}/staff/{$elsewhere->id}")->assertNotFound();
    $none = http()->actingAs($admin, 'web')->get("/s/{$a->slug}/staff/01a2893a-b0c5-78bc-95e3-7086a387903d")->assertNotFound();
    foreach ([$other, $none] as $page) {
        $page->assertSee(__('ui.error.404_title'))->assertSee($a->name)->assertDontSee($b->name)->assertDontSee('Elsewhere Person')
            ->assertSee(route('school.home', ['school' => $a]), escape: false);
    }
    expect(str_replace($elsewhere->id, 'ID', (string) $other->getContent()))
        ->toBe(str_replace('01a2893a-b0c5-78bc-95e3-7086a387903d', 'ID', (string) $none->getContent()));

    // Outside any school: no school named, and the way back is the school chooser, or sign-in for a guest.
    http()->actingAs($admin, 'web')->get('/no-such-page')->assertNotFound()->assertSee(route('schools'), escape: false)->assertDontSee($a->name);
});

it('sends a guest who meets a missing page to sign in (M20)', function (): void {
    http()->get('/no-such-page')->assertNotFound()->assertSee(__('ui.error.404_title'))->assertSee(route('login'), escape: false);
});

it('tells a facilitator with nothing on the web home that their screens are in the phone app (M20)', function (): void {
    [$a] = twoSchools();
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Facilitator));

    Livewire::test(SchoolHome::class)->assertSee(__('ui.home.facilitator_title'))->assertSee(__('ui.home.facilitator_body'))
        ->assertDontSee(__('ui.home.empty_title'));

    // Someone else with nothing to show keeps the general words.
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Librarian));
    Livewire::test(SchoolHome::class)->assertSee(__('ui.home.empty_title'))->assertDontSee(__('ui.home.facilitator_title'));
});

it('gives a missing public website page no staff sign-in link (B8)', function (): void {
    $a = Website::school('hillview.test');

    foreach (['host', 'slug'] as $mode) {
        foreach (['/no-such-page', '/news/no-such-post'] as $path) {
            http()->get(siteUrl($a, $mode, $path))->assertNotFound()
                ->assertDontSee(__('ui.error.sign_in'))
                ->assertDontSee(route('login'), escape: false)
                ->assertDontSee(__('ui.error.404_title'));
        }
    }

    // A refusal before the school is known (an unknown site slug) is the plain public page too.
    http()->get('/site/no-such-school/news')->assertNotFound()->assertSee(__('website.public.refused.not_found'))
        ->assertDontSee(__('ui.error.sign_in'));
});

it('keeps the staff 404 page, with its sign-in way back, for a missing staff page (B8)', function (): void {
    http()->get('/no-such-page')->assertNotFound()->assertSee(__('ui.error.404_title'))->assertSee(__('ui.error.sign_in'))
        ->assertSee(route('login'), escape: false);
});
