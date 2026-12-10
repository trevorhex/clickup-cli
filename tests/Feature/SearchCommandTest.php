<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

function searchTasks(): array
{
    return [
        fakeTask(['id' => 'a1', 'name' => 'Fix booking calendar', 'date_updated' => '1700000000000']),
        fakeTask(['id' => 'b2', 'name' => 'Spa menu copy', 'text_content' => "Update the spa menu.\nThe gift card section needs new prices.", 'date_updated' => '1700000500000']),
        fakeTask(['id' => 'c3', 'name' => 'Gift card checkout', 'date_updated' => '1700000100000']),
        fakeTask(['id' => 'd4', 'name' => 'Refund flow', 'tags' => [['name' => 'payments']]]),
    ];
}

it('searches everyone\'s open tasks across the workspace', function () {
    Http::fake(['*' => Http::response(['tasks' => searchTasks(), 'last_page' => true])]);

    $this->artisan('search booking')
        ->expectsOutputToContain('Fix booking calendar')
        ->doesntExpectOutputToContain('Spa menu copy')
        ->assertSuccessful();

    Http::assertSent(function (Request $request) {
        $url = urldecode($request->url());

        return str_contains($url, '/team/900/task?')
            && ! str_contains($url, 'assignees[]')
            && str_contains($url, 'include_closed=false');
    });
});

it('matches descriptions and ranks name matches first', function () {
    Http::fake(['*' => Http::response(['tasks' => searchTasks(), 'last_page' => true])]);

    Artisan::call('search', ['keywords' => ['GIFT CARD']]);
    $output = Artisan::output();

    expect($output)
        ->toContain('Gift card checkout')
        ->toContain('Spa menu copy')
        ->toContain('gift card section')
        ->not->toContain('Fix booking calendar')
        ->and(strpos($output, 'Gift card checkout'))->toBeLessThan(strpos($output, 'Spa menu copy'));
});

it('requires every keyword to match', function () {
    Http::fake(['*' => Http::response(['tasks' => searchTasks(), 'last_page' => true])]);

    $this->artisan('search spa prices')
        ->expectsOutputToContain('Spa menu copy')
        ->doesntExpectOutputToContain('Gift card checkout')
        ->assertSuccessful();

    $this->artisan('search spa refund')
        ->expectsOutputToContain('No tasks match "spa" "refund". Add --closed')
        ->assertSuccessful();

    // Keywords are escaped, not read as console styles.
    Artisan::call('search', ['keywords' => ['<fg=red>x']]);

    expect(Artisan::output())->toContain('No tasks match "<fg=red>x".');
});

it('matches tags', function () {
    Http::fake(['*' => Http::response(['tasks' => searchTasks(), 'last_page' => true])]);

    Artisan::call('search', ['keywords' => ['payments']]);

    expect(Artisan::output())->toContain('Refund flow')->toContain('#payments');
});

it('passes --mine, --closed and a list ID to ClickUp', function () {
    Http::fake([...fakeHierarchy(), '*' => Http::response(['tasks' => [], 'last_page' => true])]);

    $this->artisan('search invoice --mine --closed -l 2')->assertSuccessful();

    Http::assertSent(function (Request $request) {
        $url = urldecode($request->url());

        return str_contains($url, 'assignees[]=42')
            && str_contains($url, 'include_closed=true')
            && str_contains($url, 'list_ids[]=2');
    });
});

it('turns a partial list name into list IDs for ClickUp', function () {
    Http::fake([...fakeHierarchy(), '*' => Http::response(['tasks' => [
        fakeTask(['id' => 'a1', 'name' => 'Fix invoice totals', 'list' => ['name' => 'Billing']]),
    ], 'last_page' => true])]);

    $this->artisan('search invoice -l bill')
        ->expectsOutputToContain('Fix invoice totals')
        ->assertSuccessful();

    Http::assertSent(fn (Request $r) => str_contains(urldecode($r->url()), '/team/900/task?')
        && str_contains(urldecode($r->url()), 'list_ids[]=2&list_ids[]=3'));
});

it('searches for the keyword 0', function () {
    Http::fake(['*' => Http::response(['tasks' => [
        fakeTask(['id' => 'a1', 'name' => 'Invoice 1042']),
        fakeTask(['id' => 'b2', 'name' => 'Invoice 913']),
    ], 'last_page' => true])]);

    $this->artisan('search invoice 0')
        ->expectsOutputToContain('Invoice 1042')
        ->doesntExpectOutputToContain('Invoice 913')
        ->assertSuccessful();
});

it('rejects a --limit below 1 before searching', function () {
    Http::fake();

    $this->artisan('search invoice --limit=-3')
        ->expectsOutputToContain('--limit must be a whole number')
        ->assertFailed();

    Http::assertNothingSent();
});

it('matches a phrase across odd spacing in a task name', function () {
    Http::fake(['*' => Http::response(['tasks' => [fakeTask(['name' => "Gift  card\tcheckout"])], 'last_page' => true])]);

    Artisan::call('search', ['keywords' => ['gift card']]);

    expect(Artisan::output())->toContain('Gift card checkout');
});

it('shows both the description snippet and the matching tags', function () {
    Http::fake(['*' => Http::response(['tasks' => [
        fakeTask(['name' => 'Menu update', 'text_content' => 'New spa prices for winter', 'tags' => [['name' => 'payments']]]),
    ], 'last_page' => true])]);

    Artisan::call('search', ['keywords' => ['spa', 'payments']]);

    expect(Artisan::output())->toContain('New spa prices')->toContain('#payments');
});

it('outputs matches as JSON', function () {
    Http::fake(['*' => Http::response(['tasks' => searchTasks(), 'last_page' => true])]);

    Artisan::call('search', ['keywords' => ['refund'], '--json' => true]);

    $tasks = json_decode(Artisan::output(), true);

    expect($tasks)->toHaveCount(1)->and($tasks[0]['id'])->toBe('d4');
});

it('escapes console markup in names and snippets', function () {
    Http::fake(['*' => Http::response(['tasks' => [
        fakeTask(['name' => '<error>Ops</error> cleanup', 'text_content' => 'Remove <info>stale</info> jobs']),
    ], 'last_page' => true])]);

    Artisan::call('search', ['keywords' => ['stale']]);

    expect(Artisan::output())->toContain('<error>Ops</error> cleanup')->toContain('<info>stale</info> jobs');
});

it('warns when the page limit cuts the search short', function () {
    Http::fake(['*' => Http::response(['tasks' => [fakeTask()], 'last_page' => false])]);

    $this->artisan('search booking')
        ->expectsOutputToContain('first 1,000 tasks')
        ->assertSuccessful();
});
