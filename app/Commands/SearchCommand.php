<?php

namespace App\Commands;

use App\Support\Format;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;

class SearchCommand extends ClickUpCommand
{
    protected $signature = 'search
        {keywords* : Words to find (all must match). Quote a phrase to match it whole}
        {--mine : Only tasks assigned to you}
        {--closed : Include closed tasks}
        {--l|list= : List name (partial match) or list ID}
        {--limit=25 : Max rows to show}
        {--json : Output raw JSON}';

    protected $description = 'Find tasks by keyword in their name, description or tags';

    protected function perform(): int
    {
        $terms = collect($this->argument('keywords'))
            ->map(fn ($k) => trim(preg_replace('/\s+/', ' ', $k)))
            ->filter()
            ->unique(fn ($k) => mb_strtolower($k))
            ->values();

        if ($terms->isEmpty()) {
            throw new RuntimeException('Give at least one keyword, e.g. `cu search invoice`.');
        }

        $result = $this->clickup->workspaceTasks($this->workspaceId(), $this->apiFilters());

        $matches = collect($result['tasks'])
            ->when(
                ($list = $this->option('list')) && ! ctype_digit($list),
                fn ($tasks) => $tasks->filter(fn ($t) => Str::contains($t['list']['name'] ?? '', $list, ignoreCase: true)),
            )
            ->filter(fn ($t) => $terms->every(fn ($term) => Str::contains($this->haystack($t), $term, ignoreCase: true)))
            ->sortBy([
                // Tasks with more of the keywords in their name first, then the most recently updated.
                fn ($a, $b) => $this->nameHits($b, $terms) <=> $this->nameHits($a, $terms),
                fn ($a, $b) => (int) $b['date_updated'] <=> (int) $a['date_updated'],
            ])
            ->values();

        $total = $matches->count();
        $shown = $matches->take((int) $this->option('limit'));

        if ($this->option('json')) {
            $this->line($shown->toJson(JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            if (! $result['complete']) {
                $this->output->getErrorStyle()->writeln('<comment>Only searched ClickUp\'s first 1,000 tasks; some are missing.</comment>');
            }

            return self::SUCCESS;
        }

        if ($shown->isEmpty()) {
            $closed = $this->option('closed') ? '' : ' Add --closed to search closed tasks too.';
            $this->info("  No tasks match \"{$terms->implode('" "')}\".{$closed}");
            $this->truncationWarning($result['complete']);

            return self::SUCCESS;
        }

        $this->table(
            ['ID', 'Task', 'Status', 'List', 'Match'],
            $shown->map(fn ($t) => [
                '<fg=gray>'.Format::taskId($t).'</>',
                $this->highlight(Str::limit($t['name'], 50), $terms),
                Format::status($t['status']),
                OutputFormatter::escape(Str::limit($t['list']['name'] ?? '', 22)),
                $this->matchContext($t, $terms),
            ])->all(),
        );

        $count = $shown->count() < $total ? "{$shown->count()} of {$total}" : $total;
        $this->line("  <fg=gray>{$count} task(s). `cu show <id>` for details.</>");
        $this->truncationWarning($result['complete']);

        return self::SUCCESS;
    }

    private function apiFilters(): array
    {
        $filters = [
            'subtasks' => 'true',
            'include_closed' => $this->option('closed') ? 'true' : 'false',
        ];

        if ($this->option('mine')) {
            $filters['assignees'] = [$this->userId()];
        }

        if (($list = $this->option('list')) && ctype_digit($list)) {
            $filters['list_ids'] = [$list];
        }

        return $filters;
    }

    private function truncationWarning(bool $complete): void
    {
        if (! $complete) {
            $this->warn('  Only searched ClickUp\'s first 1,000 tasks, so some matches may be missing. Narrow it down with -l or --mine.');
        }
    }

    /** Everything a keyword can match: ID, name, description and tags. */
    private function haystack(array $task): string
    {
        return implode("\n", [
            $task['custom_id'] ?? '',
            $task['name'],
            preg_replace('/\s+/u', ' ', $this->description($task)),
            ...array_map(fn ($tag) => '#'.$tag['name'], $task['tags'] ?? []),
        ]);
    }

    private function description(array $task): string
    {
        return (string) (($task['text_content'] ?? '') ?: ($task['description'] ?? ''));
    }

    private function nameHits(array $task, Collection $terms): int
    {
        return $terms->filter(fn ($term) => Str::contains($task['name'], $term, ignoreCase: true))->count();
    }

    /**
     * Where the keywords the name doesn't show were found: a snippet of the
     * description, or the matching tags.
     */
    private function matchContext(array $task, Collection $terms): string
    {
        $missing = $terms->reject(fn ($term) => Str::contains($task['name'], $term, ignoreCase: true));

        if ($missing->isEmpty()) {
            return '';
        }

        $description = trim(preg_replace('/\s+/u', ' ', $this->description($task)));
        $positions = $missing
            ->map(fn ($term) => mb_stripos($description, $term))
            ->filter(fn ($pos) => $pos !== false);

        if ($positions->isNotEmpty()) {
            $start = max(0, $positions->min() - 20);
            $snippet = mb_substr($description, $start, 60);
            $snippet = ($start > 0 ? '…' : '').$snippet.($start + 60 < mb_strlen($description) ? '…' : '');

            return '<fg=gray>'.$this->highlight($snippet, $terms, '</><options=bold>', '</><fg=gray>').'</>';
        }

        $tags = collect($task['tags'] ?? [])
            ->pluck('name')
            ->filter(fn ($tag) => $missing->contains(fn ($term) => Str::contains('#'.$tag, $term, ignoreCase: true)))
            ->map(fn ($tag) => '#'.$tag);

        return $tags->isNotEmpty()
            ? '<fg=magenta>'.OutputFormatter::escape($tags->implode(' ')).'</>'
            : '<fg=gray>ID</>';
    }

    /** Escape $text for the console and bold each keyword in it. */
    private function highlight(string $text, Collection $terms, string $open = '<options=bold>', string $close = '</>'): string
    {
        $pattern = '/('.$terms->sortByDesc(fn ($t) => mb_strlen($t))->map(fn ($t) => preg_quote($t, '/'))->implode('|').')/iu';
        $parts = preg_split($pattern, $text, flags: PREG_SPLIT_DELIM_CAPTURE);

        return collect($parts)
            ->map(fn ($part, $i) => $i % 2 ? $open.OutputFormatter::escape($part).$close : OutputFormatter::escape($part))
            ->implode('');
    }
}
