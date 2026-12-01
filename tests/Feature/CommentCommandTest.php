<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::fake([
        '*/task/abc123/comment' => fn (Request $r) => $r->method() === 'POST'
            ? Http::response(['id' => '9003'])
            : Http::response(['comments' => [
                ['id' => '9002', 'comment_text' => 'Heather\'s', 'user' => ['id' => 7]],
                ['id' => '9001', 'comment_text' => 'Mine', 'user' => ['id' => 42]],
            ]]),
        '*/comment/*' => Http::response([]),
    ]);
});

it('posts Markdown as rich-text blocks', function () {
    $this->artisan('comment abc123 "### Fixed:"')
        ->expectsOutputToContain('Comment 9003 added')
        ->assertSuccessful();

    Http::assertSent(fn (Request $r) => $r->method() === 'POST'
        && $r['comment'][1] === ['text' => "\n", 'attributes' => ['header' => 3]]);
});

it('reads the comment from a file', function () {
    $file = tempnam(sys_get_temp_dir(), 'cu');
    file_put_contents($file, "- Paid \$446.00\n");

    $this->artisan("comment abc123 -f {$file}")->assertSuccessful();

    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['comment'][0]['text'] === 'Paid $446.00');
});

it('edits a comment by ID', function () {
    $this->artisan('comment abc123 "Updated" -e 8888')
        ->expectsOutputToContain('Comment 8888 updated')
        ->assertSuccessful();

    Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
        && str_ends_with($r->url(), '/comment/8888')
        && $r['comment'][0]['text'] === 'Updated');
});

it('edits my newest comment with --edit=last, skipping other people\'s', function () {
    $this->artisan('comment abc123 "Updated" --edit=last')->assertSuccessful();

    Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/comment/9001'));
});

it('tags @mentioned people who can see the task', function () {
    Http::fake([
        '*/task/abc123?*' => Http::response(fakeTask()),
        '*/list/1/member' => Http::response(['members' => [
            ['id' => 7, 'username' => 'Heather Worthan', 'email' => 'heather@example.com'],
            ['id' => 8, 'username' => 'Ravil Gainullov', 'email' => 'info@ifrond.com'],
        ]]),
    ]);

    $this->artisan('comment abc123 "@heather can you check? cc @ravil, not trevor@example.com or `@code`"')
        ->assertSuccessful();

    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && array_slice($r['comment'], 0, 4) === [
        ['type' => 'tag', 'user' => ['id' => 7], 'text' => '@Heather Worthan'],
        ['text' => ' can you check? cc ', 'attributes' => []],
        ['type' => 'tag', 'user' => ['id' => 8], 'text' => '@Ravil Gainullov'],
        ['text' => ', not trevor@example.com or ', 'attributes' => []],
    ]);
});

it('leaves unknown @handles as text and refuses ambiguous ones', function () {
    Http::fake([
        '*/task/abc123?*' => Http::response(fakeTask()),
        '*/list/1/member' => Http::response(['members' => [
            ['id' => 7, 'username' => 'Heather Worthan', 'email' => 'heather@example.com'],
            ['id' => 9, 'username' => 'Heather Lee', 'email' => 'hlee@example.com'],
        ]]),
    ]);

    $this->artisan('comment abc123 "@nobody hi"')
        ->expectsOutputToContain("@nobody doesn't match anyone")
        ->assertSuccessful();

    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['comment'][0] === ['text' => '@nobody', 'attributes' => []]);

    $this->artisan('comment abc123 "@heather hi"')
        ->expectsOutputToContain('@heather matches several people')
        ->assertFailed();

    $this->artisan('comment abc123 "@heatherlee hi"')->assertSuccessful();
});

it('skips the task lookup when there is nothing to mention', function () {
    $this->artisan('comment abc123 "Plain, no tags"')->assertSuccessful();

    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/task/abc123?'));
});

it('tags a typed full name once, without repeating the last name', function () {
    Http::fake([
        '*/task/abc123?*' => Http::response(fakeTask()),
        '*/list/1/member' => Http::response(['members' => [
            ['id' => 5, 'username' => 'Cameron Smith', 'email' => 'cameron@example.com'],
            ['id' => 6, 'username' => 'Cameron Diaz', 'email' => 'cd@example.com'],
            ['id' => 7, 'username' => 'Heather Worthan', 'email' => 'heather@example.com'],
        ]]),
    ]);

    // "@Cameron" alone is ambiguous here, but the full name settles it.
    $this->artisan('comment abc123 "@Cameron Smith updated it. @Heather Worthan, @heather and @Heather Smith"')->assertSuccessful();

    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && array_slice($r['comment'], 0, 7) === [
        ['type' => 'tag', 'user' => ['id' => 5], 'text' => '@Cameron Smith'],
        ['text' => ' updated it. ', 'attributes' => []],
        ['type' => 'tag', 'user' => ['id' => 7], 'text' => '@Heather Worthan'],
        ['text' => ', ', 'attributes' => []],
        ['type' => 'tag', 'user' => ['id' => 7], 'text' => '@Heather Worthan'],
        ['text' => ' and ', 'attributes' => []],
        ['type' => 'tag', 'user' => ['id' => 7], 'text' => '@Heather Worthan'],
    ]);
});

it('uploads files written as ![caption](path) and shows images inline, other files as links', function () {
    $dir = sys_get_temp_dir().'/cu-files-'.uniqid();
    mkdir($dir);
    file_put_contents("{$dir}/Screen shot 1.png", 'PNG');
    file_put_contents("{$dir}/folio.pdf", 'PDF');
    file_put_contents("{$dir}/note.md", "### Step 1\n![](Screen shot 1.png)\n![Printed folio](folio.pdf)\nDone, cost \$5.00");

    Http::fake([
        '*/task/abc123/attachment' => function (Request $r) {
            $name = str_contains($r->body(), 'folio.pdf') ? 'folio.pdf' : 'Screen shot 1.png';

            return Http::response([
                'id' => $name === 'folio.pdf' ? 'b2.pdf' : 'a1.png',
                'title' => $name,
                'extension' => pathinfo($name, PATHINFO_EXTENSION),
                'url' => 'https://t1.p.clickup-attachments.com/t1/x/'.rawurlencode($name),
                'thumbnail_large' => 'https://t1.p.clickup-attachments.com/t1/x/large.png',
            ]);
        },
    ]);

    $this->artisan("comment abc123 -f \"{$dir}/note.md\"")
        ->expectsOutputToContain('Uploaded Screen shot 1.png')
        ->expectsOutputToContain('Uploaded folio.pdf')
        ->assertSuccessful();

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/task/abc123/attachment') && $r->isMultipart());
    Http::assertSent(function (Request $r) {
        if ($r->method() !== 'POST' || ! str_ends_with($r->url(), '/task/abc123/comment')) {
            return false;
        }

        $blocks = $r['comment'];

        return $blocks[2]['type'] === 'image'
            && $blocks[2]['image']['id'] === 'a1.png'
            && $blocks[2]['image']['extension'] === 'image/png'
            && $blocks[2]['text'] === 'Screen shot 1.png'
            && $blocks[4] === ['text' => 'Printed folio', 'attributes' => ['link' => 'https://t1.p.clickup-attachments.com/t1/x/folio.pdf']]
            && $blocks[6]['text'] === 'Done, cost $5.00';
    });
});

it('refuses before uploading anything when a file is missing', function () {
    Http::fake(['*/task/abc123/attachment' => Http::response(['id' => 'x'])]);

    $this->artisan('comment abc123 "![](/nope/missing.png)"')
        ->expectsOutputToContain("Can't read /nope/missing.png")
        ->assertFailed();

    Http::assertNothingSent();
});

it('shows files already on the task from ![caption](attachment:…) without uploading them again', function () {
    $signed = fn (string $id, string $file) => "https://t1.p.clickup-attachments.com/t1/{$id}/{$file}?authz=signed-token";
    Http::fake([
        '*/task/abc123?*' => Http::response(fakeTask(['attachments' => [
            ['id' => 'a1.png', 'title' => 'Screen shot 1.png', 'extension' => 'png', 'url' => $signed('a1', 'Screen%20shot%201.png'),
                'thumbnail_large' => $signed('a1', 'a1_large.png'), 'thumbnail_small' => $signed('a1', 'a1_small.png')],
            ['id' => 'a2.png', 'title' => 'Screen shot 1.png (2).png', 'extension' => 'png', 'url' => $signed('a2', 'x.png')],
            ['id' => 'b3.pdf', 'title' => 'folio.pdf', 'extension' => 'pdf', 'url' => $signed('b3', 'folio.pdf')],
        ]])),
    ]);

    $this->artisan('comment abc123 "Before\n![](attachment:Screen shot 1.png)\n![Printed folio](attachment:3)" -e 8888')
        ->expectsOutputToContain('Comment 8888 updated')
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/attachment'));
    Http::assertSent(function (Request $r) {
        if ($r->method() !== 'PUT' || ! str_ends_with($r->url(), '/comment/8888')) {
            return false;
        }

        $blocks = $r['comment'];

        return $blocks[2]['type'] === 'image'
            && $blocks[2]['image']['id'] === 'a1.png'
            && $blocks[2]['image']['url'] === 'https://t1.p.clickup-attachments.com/t1/a1/Screen%20shot%201.png'
            && $blocks[2]['image']['thumbnail_large'] === 'https://t1.p.clickup-attachments.com/t1/a1/a1_large.png'
            && ! str_contains(json_encode($blocks), 'authz')
            && $blocks[4] === ['text' => 'Printed folio', 'attributes' => ['link' => 'https://t1.p.clickup-attachments.com/t1/b3/folio.pdf']];
    });
});

it('refuses before uploading or posting when an attachment: reference matches nothing', function () {
    $file = sys_get_temp_dir().'/cu-ref-'.uniqid().'.png';
    file_put_contents($file, 'PNG');
    Http::fake([
        '*/task/abc123?*' => Http::response(fakeTask(['attachments' => [
            ['id' => 'a1.png', 'title' => 'one.png', 'extension' => 'png', 'url' => 'https://x/one.png'],
        ]])),
        '*/task/abc123/attachment' => Http::response(['id' => 'x']),
    ]);

    $this->artisan("comment abc123 \"![]({$file})\n![](attachment:missing.png)\"")
        ->expectsOutputToContain('No attachment matches "missing.png"')
        ->assertFailed();

    Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
});
