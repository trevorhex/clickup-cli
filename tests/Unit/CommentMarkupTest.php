<?php

use App\Support\CommentMarkup;

it('turns headings, bullets and numbered items into line formats', function () {
    expect(CommentMarkup::toBlocks("### Fixed:\n- One\n* Two\n1. First\n\nPlain"))->toBe([
        ['text' => 'Fixed:', 'attributes' => []],
        ['text' => "\n", 'attributes' => ['header' => 3]],
        ['text' => 'One', 'attributes' => []],
        ['text' => "\n", 'attributes' => ['list' => ['list' => 'bullet']]],
        ['text' => 'Two', 'attributes' => []],
        ['text' => "\n", 'attributes' => ['list' => ['list' => 'bullet']]],
        ['text' => 'First', 'attributes' => []],
        ['text' => "\n", 'attributes' => ['list' => ['list' => 'ordered']]],
        ['text' => "\n", 'attributes' => []],
        ['text' => 'Plain', 'attributes' => []],
        ['text' => "\n", 'attributes' => []],
    ]);
});

it('nests indented bullets and numbered items as ClickUp sub-items', function () {
    $markdown = "- Rows show:\n  - guest\n  - the ride\n    - add-on\n  - the flight\n- Three views:\n    1. Needs action\n\n    2. Done\n- Last";
    $formats = array_values(array_map(
        fn (array $block) => $block['attributes'],
        array_filter(CommentMarkup::toBlocks($markdown), fn (array $block) => $block['text'] === "\n"),
    ));

    expect($formats)->toBe([
        ['list' => ['list' => 'bullet']],
        ['list' => ['list' => 'bullet'], 'indent' => 1],
        ['list' => ['list' => 'bullet'], 'indent' => 1],
        ['list' => ['list' => 'bullet'], 'indent' => 2],
        ['list' => ['list' => 'bullet'], 'indent' => 1],
        ['list' => ['list' => 'bullet']],
        // Four-space indent is one level too, and a blank line keeps the list going
        ['list' => ['list' => 'ordered'], 'indent' => 1],
        [],
        ['list' => ['list' => 'ordered'], 'indent' => 1],
        ['list' => ['list' => 'bullet']],
    ]);
});

it('starts a new list after text, and reads a tab as an indent', function () {
    $formats = array_values(array_map(
        fn (array $block) => $block['attributes'],
        array_filter(CommentMarkup::toBlocks("- One\n\t- Sub\nText\n  - Fresh"), fn (array $block) => $block['text'] === "\n"),
    ));

    expect($formats)->toBe([
        ['list' => ['list' => 'bullet']],
        ['list' => ['list' => 'bullet'], 'indent' => 1],
        [],
        ['list' => ['list' => 'bullet']],
    ]);
});

it('formats bold, code and links inline, leaving dollar amounts alone', function () {
    expect(CommentMarkup::toBlocks('**Res 83437**: $177.00 via `recalc` in [PR](https://github.com/x/pull/1)'))->toBe([
        ['text' => 'Res 83437', 'attributes' => ['bold' => true]],
        ['text' => ': $177.00 via ', 'attributes' => []],
        ['text' => 'recalc', 'attributes' => ['code' => true]],
        ['text' => ' in ', 'attributes' => []],
        ['text' => 'PR', 'attributes' => ['link' => 'https://github.com/x/pull/1']],
        ['text' => "\n", 'attributes' => []],
    ]);
});
