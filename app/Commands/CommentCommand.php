<?php

namespace App\Commands;

use App\ClickUp\Client;
use App\Support\CommentMarkup;
use RuntimeException;

use function Laravel\Prompts\textarea;

class CommentCommand extends ClickUpCommand
{
    protected $signature = 'comment
        {id : Task ID}
        {message? : Comment text in Markdown (omit to type it in an editor prompt)}
        {--f|file= : Read the comment text from a file}
        {--e|edit= : Replace an existing comment instead: its ID (see `cu show`), or "last" for your newest one}';

    /** Where relative "![caption](path)" files are found: the comment file's folder, else the current one. */
    private ?string $baseDir = null;

    protected $description = 'Add a comment to a task, or edit one';

    protected function perform(): int
    {
        $id = $this->argument('id');
        $message = $this->message();
        $listId = null;

        // Check every file before uploading any, so a typo doesn't leave half the files on the task.
        $files = $this->localFiles($message);
        $refs = CommentMarkup::attachments($message);

        // The comment endpoints need the real task ID, @mentions need the task's list,
        // and "attachment:" lines need the files already on the task.
        if (Client::isCustomId($id) || CommentMarkup::mentions($message) !== [] || $refs !== []) {
            $task = $this->clickup->task($id, $this->config->get('workspace_id'));
            [$id, $listId] = [$task['id'], (string) $task['list']['id']];
        }

        $uploads = $refs === [] ? [] : $this->existingAttachments($refs, $this->attachments($task));
        foreach ($files as $written => $path) {
            $uploads[$written] = $this->clickup->uploadAttachment($id, $path);
            $this->line('  <fg=green>✔</> Uploaded <fg=gray>'.basename($path).'</>');
        }

        $blocks = $listId ? $this->commentBlocks($message, $listId, $uploads) : CommentMarkup::toBlocks($message, [], $uploads);

        if ($edit = $this->option('edit')) {
            $commentId = $edit === 'last' ? $this->lastOwnComment($id) : $edit;
            $this->clickup->updateComment($commentId, $blocks);
            $this->line("  <fg=green>✔</> Comment <fg=gray>{$commentId}</> updated on <fg=gray>{$this->argument('id')}</>");

            return self::SUCCESS;
        }

        $comment = $this->clickup->addComment($id, $blocks);
        $this->line("  <fg=green>✔</> Comment <fg=gray>{$comment['id']}</> added to <fg=gray>{$this->argument('id')}</>");

        return self::SUCCESS;
    }

    private function message(): string
    {
        if ($file = $this->option('file')) {
            $text = is_readable($file) ? file_get_contents($file) : throw new RuntimeException("Can't read {$file}.");
            $this->baseDir = dirname(realpath($file));
        }

        $text ??= $this->argument('message')
            ?? ($this->input->isInteractive() ? textarea('Comment', required: true) : null);

        return trim((string) $text) !== '' ? $text : throw new RuntimeException('No comment text given.');
    }

    /**
     * Each "![caption](path)" file as written => its full path. "~/" is the home folder;
     * other relative paths are read from the comment file's folder.
     *
     * @return array<string, string>
     */
    private function localFiles(string $message): array
    {
        $files = [];

        foreach (CommentMarkup::files($message) as $written) {
            $path = match (true) {
                str_starts_with($written, '~/') => rtrim((string) getenv('HOME'), '/').substr($written, 1),
                str_starts_with($written, '/') => $written,
                default => ($this->baseDir ?? getcwd()).'/'.$written,
            };

            $files[$written] = is_file($path) && is_readable($path) ? $path : throw new RuntimeException("Can't read {$written} (looked for {$path}).");
        }

        return $files;
    }

    /**
     * Each "attachment:…" reference => the task attachment it names, with the signed
     * query string dropped from its links, as ClickUp's editor stores them.
     *
     * @param  list<string>  $refs
     * @param  array<int, array>  $attachments
     * @return array<string, array>
     */
    private function existingAttachments(array $refs, array $attachments): array
    {
        if ($attachments === []) {
            throw new RuntimeException('This task has no attachments to show.');
        }

        $found = [];
        foreach ($refs as $ref) {
            $a = $this->findAttachment(trim(substr($ref, strlen(CommentMarkup::ATTACHMENT))), $attachments);
            foreach (['url', 'thumbnail_large', 'thumbnail_medium', 'thumbnail_small'] as $key) {
                if (isset($a[$key])) {
                    $a[$key] = strtok((string) $a[$key], '?');
                }
            }
            $found[$ref] = $a;
        }

        return $found;
    }

    private function lastOwnComment(string $taskId): string
    {
        $mine = collect($this->clickup->comments($taskId))
            ->first(fn ($c) => (int) ($c['user']['id'] ?? 0) === $this->userId());

        return (string) ($mine['id'] ?? throw new RuntimeException('You have no recent comments on this task.'));
    }
}
