<?php

namespace App\Support;

/**
 * Turns a small Markdown subset into ClickUp's rich comment blocks.
 *
 * ClickUp stores comments as Quill-style deltas: inline text runs carry
 * bold/code/link attributes, and the "\n" that ends each line carries the
 * line's format (header level, bullet or numbered list). Plain `comment_text`
 * shows Markdown literally, so comments are sent as blocks instead.
 *
 * Supported: "# " to "### " headings, "- " / "* " bullets, "1. " numbered
 * items (indent them for sub-items, any consistent width), **bold**, `code`,
 * [text](url) links and @mentions. A line that is only
 * ![caption](path) shows an uploaded file: inline for an image, as a link
 * otherwise; ![caption](attachment:name) shows a file already on the task.
 * Anything else is plain text.
 */
class CommentMarkup
{
    /** A line that is only "![caption](path)"; the path may contain spaces. */
    private const FILE_LINE = '/^!\[([^\]]*)\]\((.+)\)$/u';

    /** Prefix of a "![caption](attachment:…)" line: a file already on the task, not a path. */
    public const ATTACHMENT = 'attachment:';

    /** "@heather" or "@heather.w", but not the "@" in an email address. */
    private const MENTION = '(?<![\w.@])@\w(?:[\w.-]*\w)?';

    /**
     * @param  array<string, array{id: int, username: string}>  $people  lowercase name as typed after "@" => user, from resolving mentions()
     * @param  array<string, array>  $uploads  path as written in files() or attachments() => the task attachment it shows
     * @return list<array>
     */
    public static function toBlocks(string $markdown, array $people = [], array $uploads = []): array
    {
        $blocks = [];
        // The indent width of each open list level, outermost first
        $levels = [];

        foreach (self::lines($markdown) as $line) {
            if (preg_match(self::FILE_LINE, trim($line), $m) && isset($uploads[$m[2]])) {
                $blocks[] = self::fileBlock($uploads[$m[2]], $m[1]);
                $blocks[] = ['text' => "\n", 'attributes' => []];
                $levels = [];

                continue;
            }

            [$format, $content, $width] = self::lineFormat($line);

            if (isset($format['list'])) {
                $depth = self::depth($levels, $width);
                if ($depth > 0) {
                    // ClickUp nests a list item with "indent" on its line break, as its editor does
                    $format['indent'] = $depth;
                }
            } elseif (trim($line) !== '') {
                // Text between items ends the list; a blank line doesn't
                $levels = [];
            }

            array_push($blocks, ...self::inline($content, $people));
            $blocks[] = ['text' => "\n", 'attributes' => $format];
        }

        return $blocks;
    }

    /**
     * Each @mention in a comment, as the names it could stand for, longest first and
     * lowercase: "@Cameron Smith thanks" gives ["cameron smith thanks", "cameron smith",
     * "cameron"], so a full name can be matched. Mentions inside `code`, **bold** or
     * links are left as text, so they aren't returned.
     *
     * @return list<list<string>>
     */
    public static function mentions(string $markdown): array
    {
        $mentions = [];

        foreach (self::lines($markdown) as $line) {
            $parts = self::split(self::lineFormat($line)[1]);

            foreach ($parts as $i => $part) {
                if (! preg_match('/^'.self::MENTION.'$/u', $part)) {
                    continue;
                }

                $names = [mb_strtolower(substr($part, 1))];
                preg_match_all("/\\G\\s+([\\p{L}\\p{M}'’-]+)/u", $parts[$i + 1] ?? '', $words);
                foreach (array_slice($words[1], 0, 2) as $word) {
                    $names[] = end($names).' '.mb_strtolower($word);
                }

                $mentions[] = array_reverse($names);
            }
        }

        return array_values(array_unique($mentions, SORT_REGULAR));
    }

    /**
     * The files a comment shows, as written in its "![caption](path)" lines.
     * Web addresses are left alone: only local files are uploaded.
     *
     * @return list<string>
     */
    public static function files(string $markdown): array
    {
        $paths = [];

        foreach (self::lines($markdown) as $line) {
            if (preg_match(self::FILE_LINE, trim($line), $m)
                && ! preg_match('#^[a-z][a-z0-9+.-]*://#i', $m[2]) && ! str_starts_with($m[2], self::ATTACHMENT)) {
                $paths[] = $m[2];
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * The task attachments a comment shows again, as written in its
     * "![caption](attachment:…)" lines (prefix included).
     *
     * @return list<string>
     */
    public static function attachments(string $markdown): array
    {
        $refs = [];

        foreach (self::lines($markdown) as $line) {
            if (preg_match(self::FILE_LINE, trim($line), $m) && str_starts_with($m[2], self::ATTACHMENT)) {
                $refs[] = $m[2];
            }
        }

        return array_values(array_unique($refs));
    }

    /**
     * An uploaded attachment as a comment block, shaped like the ones ClickUp's
     * editor makes: an image shows inline, any other file as a link to it.
     */
    private static function fileBlock(array $attachment, string $caption): array
    {
        $title = $attachment['title'] ?? basename((string) ($attachment['url'] ?? 'file'));
        $extension = strtolower((string) ($attachment['extension'] ?? pathinfo($title, PATHINFO_EXTENSION)));

        if (! in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
            return ['text' => $caption !== '' ? $caption : $title, 'attributes' => ['link' => $attachment['url']]];
        }

        $image = [
            'id' => $attachment['id'],
            'name' => $title,
            'title' => $title,
            'type' => $extension,
            'extension' => 'image/'.($extension === 'jpg' ? 'jpeg' : $extension),
            'thumbnail_large' => $attachment['thumbnail_large'] ?? $attachment['url'],
            'thumbnail_medium' => $attachment['thumbnail_medium'] ?? $attachment['thumbnail_large'] ?? $attachment['url'],
            'thumbnail_small' => $attachment['thumbnail_small'] ?? $attachment['url'],
            'url' => $attachment['url'],
            'uploaded' => true,
        ];

        return ['type' => 'image', 'text' => $caption !== '' ? $caption : $title, 'image' => $image, 'attributes' => ['data-id' => $attachment['id']]];
    }

    /** @return list<string> */
    private static function lines(string $markdown): array
    {
        return explode("\n", str_replace("\r\n", "\n", trim($markdown)));
    }

    /** @return list<string> */
    private static function split(string $text): array
    {
        return preg_split('/(\*\*.+?\*\*|`[^`]+`|\[[^\]]+\]\([^)\s]+\)|'.self::MENTION.')/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
    }

    /**
     * @return array{0: array, 1: string, 2: int} the "\n" attributes, the line without its marker, and a
     *                                            list item's indent width (a tab counts as four spaces)
     */
    private static function lineFormat(string $line): array
    {
        $width = fn (string $indent): int => strlen(str_replace("\t", '    ', $indent));

        return match (true) {
            (bool) preg_match('/^(#{1,3})\s+(.*)$/', $line, $m) => [['header' => strlen($m[1])], $m[2], 0],
            (bool) preg_match('/^([ \t]*)[-*]\s+(.*)$/', $line, $m) => [['list' => ['list' => 'bullet']], $m[2], $width($m[1])],
            (bool) preg_match('/^([ \t]*)\d+[.)]\s+(.*)$/', $line, $m) => [['list' => ['list' => 'ordered']], $m[2], $width($m[1])],
            default => [[], $line, 0],
        };
    }

    /**
     * How deep a list item sits, from its indent and the levels open above it: more indent than the
     * item before opens a level, less closes levels back to the one it lines up with. Any consistent
     * width works (two spaces, four, a tab).
     *
     * @param  list<int>  $levels  indent width of each open level, outermost first; updated in place
     */
    private static function depth(array &$levels, int $width): int
    {
        while (count($levels) > 1 && end($levels) > $width) {
            array_pop($levels);
        }
        if ($levels === [] || $width > end($levels)) {
            $levels[] = $width;
        }

        return count($levels) - 1;
    }

    /** @return list<array> */
    private static function inline(string $text, array $people): array
    {
        $parts = self::split($text);
        $blocks = [];

        for ($i = 0; $i < count($parts); $i++) {
            $part = $parts[$i];

            $hit = preg_match('/^'.self::MENTION.'$/u', $part) ? self::mentioned($part, $parts[$i + 1] ?? '', $people) : null;

            if ($hit) {
                [$person, $length] = $hit;
                $blocks[] = ['type' => 'tag', 'user' => ['id' => $person['id']], 'text' => '@'.$person['username']];

                // The rest of a typed full name ("@Cameron| Smith") is part of the tag.
                if (isset($parts[$i + 1]) && ($parts[$i + 1] = substr($parts[$i + 1], $length)) === '') {
                    $i++;
                }

                continue;
            }

            $blocks[] = match (true) {
                (bool) preg_match('/^\*\*(.+)\*\*$/', $part, $m) => ['text' => $m[1], 'attributes' => ['bold' => true]],
                (bool) preg_match('/^`(.+)`$/', $part, $m) => ['text' => $m[1], 'attributes' => ['code' => true]],
                (bool) preg_match('/^\[(.+)\]\((.+)\)$/', $part, $m) => ['text' => $m[1], 'attributes' => ['link' => $m[2]]],
                default => ['text' => $part, 'attributes' => []],
            };
        }

        return $blocks;
    }

    /**
     * Who a "@handle" refers to, preferring the longest resolved name that the
     * following text continues ("@cameron" + " smith…" → "cameron smith").
     *
     * @return array{0: array, 1: int}|null the person, and how many bytes of $next the name used
     */
    private static function mentioned(string $part, string $next, array $people): ?array
    {
        $handle = mb_strtolower(substr($part, 1));
        $best = null;

        foreach ($people as $name => $person) {
            $name = (string) $name;
            if ($name !== $handle && ! str_starts_with($name, "{$handle} ")) {
                continue;
            }

            $rest = substr($name, strlen($handle));
            $pattern = '/^'.implode('\s+', array_map(fn ($w) => preg_quote($w, '/'), explode(' ', $rest))).'(?![\p{L}\p{M}\w])/iu';

            if ($rest === '' || preg_match($pattern, $next, $m)) {
                $length = $rest === '' ? 0 : strlen($m[0]);
                if ($best === null || $length > $best[1]) {
                    $best = [$person, $length];
                }
            }
        }

        return $best;
    }
}
