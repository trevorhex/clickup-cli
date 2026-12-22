# cu: a ClickUp CLI

A small [Laravel Zero](https://laravel-zero.com) app for working with ClickUp from the terminal. Built for macOS: the token lives in the Keychain and `--open` uses `open`. Elsewhere, set `CLICKUP_TOKEN` and skip `--open`.

## Setup

1. In ClickUp, generate a personal token under **Settings → Apps → API Token** (it starts with `pk_`).
2. Store it in the macOS Keychain (you'll be prompted for it):

   ```bash
   security add-generic-password -a "$USER" -s clickup-cli -w
   ```

   To replace a saved token, add `-U` to that command. `CLICKUP_TOKEN` in the environment takes precedence, which is useful for CI.
3. `composer install`, then `php cu me` to verify and save your default workspace.
4. Optional: put `cu` on your PATH, e.g. `ln -s "$PWD/cu" ~/.local/bin/cu` (or `/opt/homebrew/bin`; `/usr/local/bin` may not exist on Apple Silicon)

Settings (workspace, default list) live in `~/.config/cu/config.json`, and a list cache lives next to them. The token is never written to disk by `cu`.

## Commands

| Command | Purpose |
|---|---|
| `cu me [--switch]` | Verify the token and pick a default workspace |
| `cu tasks [search]` | Your open tasks. `-s status` (repeatable), `-l list`, `-d today\|overdue\|week\|YYYY-MM-DD`, `--closed`, `--everyone`, `--sort=due\|priority\|status\|updated\|list`, `--limit`, `--json` |
| `cu search <keywords>...` | Find tasks anywhere in the workspace whose name, description, tags or custom ID contain every keyword (quote a phrase to match it whole). Name matches rank first, then the most recently updated. `--mine`, `--closed`, `-l list`, `--limit` (default 25), `--json` |
| `cu show <id>` | Details, description, subtasks, checklists, attachments and the last 5 comments. `-c N` (up to 25), `--open`, `--json` |
| `cu update <id>...` | `-s status`, `--done`, `-p priority`, `-d due`, `--name`, `--desc`, `-a`/`-u` assignee (repeatable), `-c comment`. With one ID and no flags, prompts for a new status |
| `cu comment <id> [msg]` | Add a comment in Markdown (prompts if there's no message). `-f file` reads it from a file, `-e comment-id` (or `-e last` for your newest) edits an existing comment instead |
| `cu download <id> [files]...` | Save attachments. Pick them by number (from `cu show`), part of the file name, or attachment ID; with none given you're asked (a lone attachment just downloads). `--all`, `-o dir` (default: current directory), `--force` to overwrite instead of saving as `name (2).ext` |
| `cu create [name]` | `-l list`, `-s`, `-p`, `-d`, `-a` (default: you), `--unassigned`, `--desc`, `--parent` (the subtask goes in the parent's list, as ClickUp requires), `--open` |
| `cu lists [search]` | Space › Folder › List tree, optionally only paths containing `search`. `--default` picks the list for `cu create`, `--refresh` skips the cache |

Note that `-c` means a comment count in `show` but comment text in `update`.

### Comment formatting

Comments (`cu comment` and `cu update -c`) are sent as ClickUp rich text, converted from a little Markdown: `### Heading` (`#` and `##` work too), `- item` or `* item` bullets, `1. item` numbered lists (indent an item, e.g. two spaces, to make it a sub-item), `**bold**`, `` `code` `` and `[text](url)` links. Everything else is plain text.

`@name` tags (and notifies) a person who's a member of the task's list, matched like assignees: `@heather` finds Heather Worthan, as does part of their email. If two people match, use more of the name with the spaces dropped (`@heatherw`). A handle that matches nobody stays plain text with a warning, and an email address like `a@b.com` is never treated as a mention. `@` inside `` `code` ``, `**bold**` or a link isn't a tag either.

A line that is only `![caption](path)` uploads that file to the task and shows it in the comment: images inline, other files (PDFs…) as a link named by the caption. Paths may contain spaces; `~/` is your home folder, and a relative path is read from the `-f` file's folder (or the current one). Every file is checked before anything is uploaded. Web addresses in `![…](https://…)` are left as text.

`![caption](attachment:name)` shows a file that's already on the task instead, without uploading it again: name it by its number in `cu show`, its file name (or part of it) or its attachment ID. Use it when editing a comment that has images, since editing replaces the whole comment.

Editing replaces the whole comment. `cu show` prints each comment's ID next to its date. Writing the comment in a file and passing `-f` avoids the shell expanding `$` amounts in double quotes.

### Fuzzy input

Matching ignores case, spaces, dashes and underscores, and prefers an exact match, then a prefix, then a substring.

- **Statuses**: `-s prog` finds "in progress" and `-s todo` finds "to do".
  - In `cu create`/`cu update`, if several statuses match you're asked to pick (or shown the options with `--no-interaction`).
  - In `cu tasks`, every matching status is included. Closed tasks are only fetched with `--closed`, so `-s done` needs it too. If nothing matches, `cu tasks` lists the statuses it found.
- **Lists**: in `cu create -l`, a partial name or path (`-l "spa book"`), or an ID. If several match, you're asked to pick. In `cu tasks -l` and `cu search -l`, every list whose name contains the text is included (a list ID picks just that list), and ClickUp only sends tasks from those lists.
- **Priority**: `urgent`, `high`, `normal`, `low`, any prefix of those (`u`, `h`…), `1`–`4`, or `none`
- **Dates** (`create`/`update -d`): `today`, `tomorrow`, `fri`, `next monday`, `+3d`, `+2w`, `2026-11-05`, or `none` to clear. `cu tasks -d` only takes `today`, `overdue`, `week` or `YYYY-MM-DD`. `week` and a date mean "due on or before", so they include overdue tasks.
- **Assignees**: `me`, part of a username or email, or a user ID. A partial name has to match exactly one person in the list.
- **IDs**: plain task IDs (`868hyw6e4`) or custom IDs (`UAT-20`)

### Guest access

If you're a guest in a workspace, ClickUp hides its spaces from you. `cu lists` falls back to the folders and lists shared with you and groups them under **Shared with me**. Every other command works the same way.

### Examples

```bash
cu tasks -d overdue --sort=priority
cu tasks booking -l reserv -s todo
cu search "gift card" refund --closed
cu show 868hyw6e4
cu update 868hyw6e4 868hyw6e2 --done -c "Verified on staging"
cu update 868hyw6e4 -s review -a heather -d fri
cu comment 868hyw6e4 -f notes.md
cu comment 868hyw6e4 -f notes.md -e last
cu comment 868hyw6e4 -f evidence.md   # with lines like ![](~/Desktop/after.png)
cu download 868hyw6e4 2 invoice -o ~/Downloads
cu create "Gift card checkout" -l "spa book" -p high -d +3d
```

## Development

```bash
./vendor/bin/pest      # tests (HTTP is faked; in Feature tests, stray real requests fail the test)
./vendor/bin/pint      # code style
php cu app:build       # optional: single-file PHAR in builds/
```

| Path | What's there |
|---|---|
| `app/ClickUp/Client.php` | ClickUp v2 API wrapper (auth header, `key[]=` query encoding, pagination capped at 10 pages / ~1,000 tasks, one retry on 429) |
| `app/ClickUp/TokenStore.php` | Reads the token from `CLICKUP_TOKEN` or the Keychain |
| `app/ClickUp/Hierarchy.php` | Space › Folder › List index plus shared items, cached for an hour |
| `app/Commands/ClickUpCommand.php` | Base command: error handling and list/status/user lookups |
| `app/Support/Parse.php` | Priority, date and fuzzy-match parsing |
| `app/Support/Format.php` | Colored status, priority and due-date output |
| `app/Support/CommentMarkup.php` | Markdown subset → ClickUp rich-text comment blocks |
