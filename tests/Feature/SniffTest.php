<?php

use App\Console\Commands\Sniff;
use App\Enums\Location;
use App\Enums\SniffRunStatus;
use App\Jobs\SniffFilterJob;
use App\Mail\NewEntriesFound;
use App\Mail\SniffFailed;
use App\Models\Entry;
use App\Models\Filter;
use App\Models\SniffRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;

uses(RefreshDatabase::class);

beforeEach(function () {
    Filter::query()->delete();

    Sleep::fake();
});

/**
 * @param  array<int, array{internal_id?: string, title?: string, rooms?: int, area?: int}>  $listings
 */
function resultsPage(array $listings = [[]], ?string $canonicalUrl = null): string
{
    $html = collect($listings)->map(function (array $listing): string {
        $listing = [
            'internal_id' => 'JuAbc123',
            'title' => 'Pekný 4-izbový byt',
            'rooms' => 4,
            'area' => 82,
            ...$listing,
        ];

        return <<<HTML
            <div class="MuiGrid-root MuiGrid-direction-xs-row MuiGrid-grid-xs-12 MuiGrid-grid-md-8">
                <a class="MuiBox-root" href="https://www.nehnutelnosti.sk/detail/{$listing['internal_id']}/byt">Detail</a>
                <h2 class="MuiTypography-root MuiTypography-body2 MuiTypography-noWrap">{$listing['title']}</h2>
                <div class="MuiStack-root">
                    <p class="MuiTypography-root MuiTypography-body3 MuiTypography-noWrap">Trnavská cesta, Bratislava-Ružinov, okres Bratislava II</p>
                    <p class="MuiTypography-root MuiTypography-body3 MuiTypography-noWrap">{$listing['rooms']} izbový byt</p>
                    <p class="MuiTypography-root MuiTypography-body3">{$listing['area']}.40 m²</p>
                </div>
                <a class="MuiStack-root">
                    <p class="MuiTypography-root MuiTypography-h5">265&nbsp;000 €</p>
                    <p class="MuiTypography-root MuiTypography-label1">3&nbsp;232,15&nbsp;€/m²</p>
                </a>
            </div>
            HTML;
    })->implode('');

    $head = $canonicalUrl !== null ? '<link rel="canonical" href="'.htmlspecialchars($canonicalUrl).'"/>' : '';

    return '<html><head>'.$head.'</head><body>'.$html.'</body></html>';
}

it('sniffs every active filter', function () {
    Http::fake(['*' => Http::response('<html><body></body></html>')]);

    $first = Filter::factory()->create();
    $second = Filter::factory()->create();
    $inactive = Filter::factory()->inactive()->create();

    $this->artisan(Sniff::class)->assertSuccessful();

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->url() === $first->url());
    Http::assertSent(fn (Request $request): bool => $request->url() === $second->url());
    Http::assertNotSent(fn (Request $request): bool => $request->url() === $inactive->url());
});

it('does nothing without active filters', function () {
    Http::fake();

    Filter::factory()->inactive()->create();

    $this->artisan(Sniff::class)
        ->expectsOutput('No active filters, nothing to sniff.')
        ->assertSuccessful();

    Http::assertNothingSent();
});

it('saves entries from every results page until an empty one', function () {
    Http::fake(['*' => Http::sequence()->push(resultsPage())->push('<html><body></body></html>')]);

    $filter = Filter::factory()->create();

    $this->artisan(Sniff::class)->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => $request->url() === $filter->url(2));

    expect(Entry::sole())
        ->internal_id->toBe('JuAbc123')
        ->title->toBe('Pekný 4-izbový byt')
        ->street->toBe('Trnavská cesta')
        ->district->toBe('Ružinov')
        ->rooms->toBe(4)
        ->area->toBe(82)
        ->price->toBe(265000)
        ->price_per_sqm->toBe(3232);

    Sleep::assertSleptTimes(1);
    Sleep::assertSlept(fn ($duration): bool => $duration->totalSeconds >= 1 && $duration->totalSeconds <= 3);
});

it('emails the entries created during the run', function () {
    Mail::fake();
    config(['mail.notification_recipient' => 'me@example.com']);
    Http::fake(['*' => Http::sequence()->push(resultsPage())->push('<html><body></body></html>')]);

    Filter::factory()->create();
    $this->travel(-1)->days();
    $oldEntry = Entry::factory()->create();
    $this->travelBack();

    $this->artisan(Sniff::class)->assertSuccessful();

    Mail::assertSent(NewEntriesFound::class, fn (NewEntriesFound $mail): bool => $mail->hasTo('me@example.com')
        && $mail->entries->pluck('internal_id')->all() === ['JuAbc123']
        && ! $mail->entries->contains($oldEntry));
});

it('does not email when nothing new was found', function () {
    Mail::fake();
    config(['mail.notification_recipient' => 'me@example.com']);
    Http::fake(['*' => Http::response('<html><body></body></html>')]);

    Filter::factory()->create();

    $this->artisan(Sniff::class)->assertSuccessful();

    Mail::assertNothingSent();
});

it('does not email without a notification address', function () {
    Mail::fake();
    config(['mail.notification_recipient' => null]);
    Http::fake(['*' => Http::sequence()->push(resultsPage())->push('<html><body></body></html>')]);

    Filter::factory()->create();

    $this->artisan(Sniff::class)
        ->expectsOutput('Found 1 new entries, but MAIL_NOTIFICATION_RECIPIENT is not set.')
        ->assertSuccessful();

    Mail::assertNothingSent();
});

it('lists the new entries in the notification email', function () {
    $entry = Entry::factory()->create(['title' => 'Pekný byt', 'district' => 'Rača', 'price' => 265000]);

    $mail = new NewEntriesFound(Entry::all());

    $mail->assertHasSubject('1 new apartment found');
    $mail->assertSeeInHtml('Pekný byt');
    $mail->assertSeeInHtml('Rača');
    $mail->assertSeeInHtml('€ 265 000');
    $mail->assertSeeInHtml(route('entries.show', $entry));
});

it('skips a listing similar to an existing entry', function (array $listing) {
    Http::fake(['*' => Http::sequence()->push(resultsPage([$listing]))->push('<html><body></body></html>')]);

    Filter::factory()->create();
    $existing = Entry::factory()->create(['title' => 'Pekný 4-izbový byt na predaj', 'rooms' => 4, 'area' => 82]);

    $this->artisan(Sniff::class)
        ->expectsOutputToContain('Skipping duplicate of entry #'.$existing->id)
        ->assertSuccessful();

    expect(Entry::count())->toBe(1);
})->with([
    'same title' => [['internal_id' => 'Other1', 'title' => 'Pekný 4-izbový byt na predaj']],
    'nearly the same title' => [['internal_id' => 'Other1', 'title' => 'Pekny 4-izbovy byt  na PREDAJ']],
    'area 2 m2 bigger' => [['internal_id' => 'Other1', 'title' => 'Pekný 4-izbový byt na predaj', 'area' => 84]],
    'area 2 m2 smaller' => [['internal_id' => 'Other1', 'title' => 'Pekný 4-izbový byt na predaj', 'area' => 80]],
]);

it('imports a listing that is not similar enough to any existing entry', function (array $listing) {
    Http::fake(['*' => Http::sequence()->push(resultsPage([$listing]))->push('<html><body></body></html>')]);

    Filter::factory()->create();
    Entry::factory()->create(['title' => 'Pekný 4-izbový byt na predaj', 'rooms' => 4, 'area' => 82]);

    $this->artisan(Sniff::class)->assertSuccessful();

    expect(Entry::where('internal_id', 'Other1')->exists())->toBeTrue();
})->with([
    'different title' => [['internal_id' => 'Other1', 'title' => 'Slnečný byt s balkónom pri parku']],
    'different rooms' => [['internal_id' => 'Other1', 'title' => 'Pekný 4-izbový byt na predaj', 'rooms' => 3]],
    'area 3 m2 different' => [['internal_id' => 'Other1', 'title' => 'Pekný 4-izbový byt na predaj', 'area' => 85]],
]);

it('updates a listing that is already imported instead of treating it as a duplicate', function () {
    Http::fake(['*' => Http::sequence()->push(resultsPage([['internal_id' => 'JuAbc123', 'title' => 'Pekný 4-izbový byt, nová cena']]))->push('<html><body></body></html>')]);

    Filter::factory()->create();
    $existing = Entry::factory()->create(['internal_id' => 'JuAbc123', 'title' => 'Pekný 4-izbový byt', 'rooms' => 4, 'area' => 82]);

    $this->artisan(Sniff::class)->assertSuccessful();

    expect(Entry::count())->toBe(1)
        ->and($existing->refresh()->title)->toBe('Pekný 4-izbový byt, nová cena');
});

it('skips duplicates found in the same run and leaves them out of the email', function () {
    Mail::fake();
    config(['mail.notification_recipient' => 'me@example.com']);
    Http::fake(['*' => Http::sequence()->push(resultsPage([
        ['internal_id' => 'First1', 'title' => 'Pekný 4-izbový byt v Ružinove, novostavba'],
        ['internal_id' => 'Second2', 'title' => 'Pekný 4-izbový byt v Ružinove - novostavba'],
    ]))->push('<html><body></body></html>')]);

    Filter::factory()->create();

    $this->artisan(Sniff::class)->assertSuccessful();

    expect(Entry::pluck('internal_id')->all())->toBe(['First1']);

    Mail::assertSent(NewEntriesFound::class, fn (NewEntriesFound $mail): bool => $mail->entries->pluck('internal_id')->all() === ['First1']);
});

it('skips a listing it cannot parse and saves the rest', function () {
    Http::fake(['*' => Http::sequence()->push(str_replace(
        '<h2 class="MuiTypography-root MuiTypography-body2 MuiTypography-noWrap">Broken listing</h2>',
        '',
        resultsPage([
            ['internal_id' => 'Broken1', 'title' => 'Broken listing'],
            ['internal_id' => 'Fine2', 'title' => 'Slnečný 4-izbový byt pri parku'],
        ]),
    ))->push('<html><body></body></html>')]);

    Filter::factory()->create();

    $this->artisan(Sniff::class)
        ->expectsOutputToContain('Entry could not be parsed')
        ->assertSuccessful();

    expect(Entry::pluck('internal_id')->all())->toBe(['Fine2']);
});

it('counts a listing whose link has no href as failed and saves the rest', function () {
    Http::fake(['*' => Http::sequence()->push(str_replace(
        '<a class="MuiBox-root" href="https://www.nehnutelnosti.sk/detail/Broken1/byt">',
        '<a class="MuiBox-root">',
        resultsPage([
            ['internal_id' => 'Broken1', 'title' => 'Broken listing'],
            ['internal_id' => 'Fine2', 'title' => 'Slnečný 4-izbový byt pri parku'],
        ]),
    ))->push('<html><body></body></html>')]);

    Filter::factory()->create();

    $this->artisan(Sniff::class)
        ->expectsOutputToContain('Entry could not be parsed: The entry link has no href.')
        ->assertSuccessful();

    expect(Entry::pluck('internal_id')->all())->toBe(['Fine2'])
        ->and(SniffRun::sole())
        ->saved_count->toBe(1)
        ->failed_count->toBe(1);
});

it('sniffs a single filter from the job, even an inactive one', function () {
    Http::fake(['*' => Http::response('<html><body></body></html>')]);

    $filter = Filter::factory()->inactive()->create();
    Filter::factory()->create();

    SniffFilterJob::dispatchSync($filter);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === $filter->url());
});

it('records a successful run with its listing counts', function () {
    Mail::fake();
    Http::fake(['*' => Http::sequence()->push(resultsPage([
        ['internal_id' => 'First1', 'title' => 'Slnečný 4-izbový byt pri parku'],
        ['internal_id' => 'Second2', 'title' => 'Tehlový byt s loggiou na Kramároch', 'area' => 95],
    ]))->push('<html><body></body></html>')]);

    Filter::factory()->create();

    $this->artisan(Sniff::class)->assertSuccessful();

    expect(SniffRun::sole())
        ->status->toBe(SniffRunStatus::Succeeded)
        ->filters_count->toBe(1)
        ->saved_count->toBe(2)
        ->skipped_count->toBe(0)
        ->failed_count->toBe(0)
        ->new_entries_count->toBe(2)
        ->error->toBeNull()
        ->finished_at->not->toBeNull();

    Mail::assertNotSent(SniffFailed::class);
});

it('records a warning when some listings could not be parsed', function () {
    Mail::fake();
    config(['mail.notification_recipient' => 'me@example.com']);
    Http::fake(['*' => Http::sequence()->push(str_replace(
        '<h2 class="MuiTypography-root MuiTypography-body2 MuiTypography-noWrap">Broken listing</h2>',
        '',
        resultsPage([
            ['internal_id' => 'Broken1', 'title' => 'Broken listing'],
            ['internal_id' => 'Fine2', 'title' => 'Slnečný 4-izbový byt pri parku'],
        ]),
    ))->push('<html><body></body></html>')]);

    Filter::factory()->create();

    $this->artisan(Sniff::class)->assertSuccessful();

    expect(SniffRun::sole())
        ->status->toBe(SniffRunStatus::Warning)
        ->saved_count->toBe(1)
        ->failed_count->toBe(1)
        ->error->toBe('1 listings could not be parsed or saved.');

    Mail::assertNotSent(SniffFailed::class);
});

it('records a warning when no listings were found at all', function () {
    Http::fake(['*' => Http::response('<html><body></body></html>')]);

    Filter::factory()->create();

    $this->artisan(Sniff::class)->assertSuccessful();

    expect(SniffRun::sole())
        ->status->toBe(SniffRunStatus::Warning)
        ->error->toBe('No listings found, the listing markup may have changed.');
});

it('fails and emails when the listing markup changed for every listing', function () {
    Mail::fake();
    config(['mail.notification_recipient' => 'me@example.com']);
    Http::fake(['*' => Http::sequence()->push(str_replace(
        '<h2 class',
        '<h3 class',
        resultsPage([['internal_id' => 'First1'], ['internal_id' => 'Second2', 'title' => 'Iný byt', 'area' => 95]]),
    ))->push('<html><body></body></html>')]);

    Filter::factory()->create();

    $this->artisan(Sniff::class)->assertFailed();

    $error = 'None of the 2 listings could be parsed or saved, the listing markup has probably changed.';

    expect(SniffRun::sole())
        ->status->toBe(SniffRunStatus::Failed)
        ->failed_count->toBe(2)
        ->error->toBe($error);

    Mail::assertSent(SniffFailed::class, fn (SniffFailed $mail): bool => $mail->hasTo('me@example.com') && $mail->error === $error);
});

it('fails and emails when a results page cannot be loaded', function () {
    Mail::fake();
    config(['mail.notification_recipient' => 'me@example.com']);
    Http::fake(['*' => Http::response('Forbidden', 403)]);

    Filter::factory()->create();

    $this->artisan(Sniff::class)->assertFailed();

    expect(SniffRun::sole())
        ->status->toBe(SniffRunStatus::Failed)
        ->error->toContain('403')
        ->finished_at->not->toBeNull();

    Mail::assertSent(SniffFailed::class, fn (SniffFailed $mail): bool => str_contains($mail->error, '403'));
});

it('saves listings from a results page whose canonical URL is the requested one', function () {
    $filter = Filter::factory()->create(['locations' => [Location::NoveMesto, Location::Ruzinov]]);

    Http::fake(['*' => Http::sequence()->push(resultsPage(canonicalUrl: $filter->url()))->push('<html><body></body></html>')]);

    $this->artisan(Sniff::class)->assertSuccessful();

    expect(Entry::pluck('internal_id')->all())->toBe(['JuAbc123']);
});

it('fails without saving anything when the site redirects the filter elsewhere', function () {
    Mail::fake();
    config(['mail.notification_recipient' => 'me@example.com']);
    Http::fake(['*' => Http::sequence()
        ->push('', 301, ['Location' => 'https://www.nehnutelnosti.sk/vysledky'])
        ->push(resultsPage())]);

    Filter::factory()->create();

    $this->artisan(Sniff::class)
        ->expectsOutputToContain('Results page does not match the filter')
        ->assertFailed();

    Http::assertSentCount(1);

    expect(Entry::count())->toBe(0)
        ->and(SniffRun::sole())
        ->status->toBe(SniffRunStatus::Failed)
        ->failed_count->toBe(1);

    Mail::assertNotSent(NewEntriesFound::class);
});

it('fails without saving anything when the results page is not the requested one', function () {
    Mail::fake();
    config(['mail.notification_recipient' => 'me@example.com']);
    Http::fake(['*' => Http::response(resultsPage(canonicalUrl: 'https://www.nehnutelnosti.sk/vysledky'))]);

    Filter::factory()->create();

    $this->artisan(Sniff::class)
        ->expectsOutputToContain('canonical URL is https://www.nehnutelnosti.sk/vysledky')
        ->assertFailed();

    Http::assertSentCount(1);

    expect(Entry::count())->toBe(0)
        ->and(SniffRun::sole()->failed_count)->toBe(1);

    Mail::assertNotSent(NewEntriesFound::class);
});

it('stops without parsing a next results page that is not found', function () {
    Http::fake(['*' => Http::sequence()
        ->push(resultsPage())
        ->push(resultsPage([['internal_id' => 'Other1', 'title' => 'Kancelárie na prenájom']]), 404)]);

    Filter::factory()->create();

    $this->artisan(Sniff::class)->assertSuccessful();

    expect(Entry::pluck('internal_id')->all())->toBe(['JuAbc123'])
        ->and(SniffRun::sole()->failed_count)->toBe(0);
});

it('emails the failure even when the run cannot be recorded', function () {
    Mail::fake();
    config(['mail.notification_recipient' => 'me@example.com']);
    Http::fake();

    Schema::drop('sniff_runs');

    $this->artisan(Sniff::class)->assertFailed();

    Mail::assertSent(SniffFailed::class, fn (SniffFailed $mail): bool => str_contains($mail->error, 'sniff_runs'));
});

it('shows the error in the failure email', function () {
    $mail = new SniffFailed('Something broke', now());

    $mail->assertHasSubject('Sniff failed');
    $mail->assertSeeInHtml('Something broke');
});
