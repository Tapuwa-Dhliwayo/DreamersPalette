<?php

namespace App\Models;

use App\Services\EditorialAnalysis;
use App\Services\MechanicalCorrection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EditorialPass extends Model
{
    protected $table = 'studio_editorial_passes';

    protected $guarded = ['id'];

    protected $casts = ['decisions' => 'array', 'applications' => 'array', 'settings' => 'array', 'selection' => 'array', 'accepted' => 'array', 'findings' => 'array'];

    public static function prepare(Manuscript $book, ManuscriptChapter $chapter, array $settings, ?array $selection, ?AssistantConnection $connection, string $batch): self
    {
        $pass = new self([
            'author_id' => $book->author_id, 'manuscript_id' => $book->id, 'chapter_id' => $chapter->id,
            'title' => $chapter->title, 'draft_number' => $book->working_draft_number, 'revision' => $chapter->revision,
            'settings' => $settings, 'selection' => $selection, 'source' => $chapter->content_md, 'findings' => [],
            'connection_id' => $connection?->id, 'connection_revision' => $connection?->revision,
            'provider' => $connection?->provider ?? 'mcp', 'model' => $connection?->model,
            'completed' => 0, 'batch' => $batch, 'run_uuid' => Str::uuid()->toString(), 'status' => $connection ? 'queued' : 'waiting',
        ]);
        $pass->total = count(app(EditorialAnalysis::class)->chunks($pass));
        if (! $pass->total) {
            throw ValidationException::withMessages(['pass' => 'This scope has no editable writing.']);
        }
        $pass->save();

        return $pass;
    }

    public function isCurrent(): bool
    {
        return ManuscriptChapter::whereKey($this->chapter_id)->where('manuscript_id', $this->manuscript_id)
            ->whereHas('manuscript', fn ($query) => $query
                ->where('author_id', $this->author_id)->where('working_draft_number', $this->draft_number))->exists();
    }

    // A response belongs to one attempt and section, even if the author stopped and resumed mid-request.
    public function receive(int $section, array $proposals): void
    {
        $engine = app(EditorialAnalysis::class);
        $chunk = $engine->chunks($this)[$section] ?? null;
        if (! $chunk || $this->completed !== $section) {
            throw ValidationException::withMessages(['pass' => 'The source or section changed. Open the current pass or rerun on the latest draft.']);
        }
        $changes = $engine->validate($this, $chunk, $proposals);
        DB::transaction(function () use ($changes, $section, $proposals) {
            $pass = self::lockForUpdate()->findOrFail($this->id);
            if ($pass->run_uuid !== $this->run_uuid || $pass->completed !== $section ||
                ! in_array($pass->status, ['running', 'waiting'], true)) {
                throw ValidationException::withMessages(['pass' => 'This section is closed or has already been received.']);
            }
            $matched = count($changes);
            $pass->rejected += max(0, count($proposals) - $matched);
            $pass->findings = collect([...$pass->findings, ...$changes])->sortBy('start')->values()->all();
            $pass->completed++;
            $pass->status = match (true) {
                $pass->completed === $pass->total => 'ready',
                $pass->provider === 'mcp' => 'waiting',
                default => 'queued',
            };
            if ($pass->status === 'ready') {
                $pass->summarise();
            }
            $pass->save();
        });
        $this->refresh();
    }

    private function summarise(): void
    {
        $changes = $this->findings;
        $end = 0;
        foreach ($changes as $change) {
            if ($change['start'] < $end) {
                throw ValidationException::withMessages(['pass' => 'Overlapping suggestions were rejected. Rerun this pass.']);
            }
            $end = $change['start'] + $change['length'];
        }
        $counts = array_count_values(array_column($changes, 'kind'));
        $this->corrections = $counts['correction'] ?? 0;
        $this->reviews = $counts['review'] ?? 0;
        $this->concerns = $counts['concern'] ?? 0;
        $index = 0;
        $offset = 0;
        foreach (preg_split('/(\R\h*\R+)/u', $this->source, -1, PREG_SPLIT_DELIM_CAPTURE) as $paragraph) {
            $offset += mb_strlen($paragraph);
            if (trim($paragraph) === '') {
                continue;
            }
            $this->paragraphs++;
            if (isset($changes[$index]) && $changes[$index]['start'] < $offset) {
                $this->affected++;
            }
            while (isset($changes[$index]) && $changes[$index]['start'] < $offset) {
                $index++;
            }
        }
    }

    private function requireReview(int $version): void
    {
        if ($this->review_version !== $version || ! in_array($this->status, ['ready', 'applied'], true)) {
            throw ValidationException::withMessages(['pass' => 'Review changed. Reopen the preview for the latest decisions.']);
        }
    }

    // Keep old applications intact for undo. Never present unverified legacy
    // replacement text as a new choice, even on a previously opened pass.
    public function reviewFindings(): array
    {
        $findings = $this->findings;
        foreach ($findings as $index => $finding) {
            if ($finding['kind'] === 'concern' || in_array($index, $this->accepted ?? [], true)
                || MechanicalCorrection::verified($this->source, $finding)) {
                continue;
            }
            $findings[$index]['kind'] = 'concern';
            $findings[$index]['replacement'] = '';
            $findings[$index]['reason'] = 'This older suggestion needs a manual edit. Review the original wording in your book.';
        }

        return $findings;
    }

    private function requireMechanicalCorrections(array $indices): void
    {
        $findings = $this->findings;
        foreach ($indices as $index) {
            if (! is_int($index) || ! isset($findings[$index]) || ! MechanicalCorrection::verified($this->source, $findings[$index])) {
                throw ValidationException::withMessages(['pass' => 'Only verified mechanical corrections can be applied. Edit the wording yourself in the book.']);
            }
        }
    }

    public function decide(User $author, int $version, array $selected, array $declined): int
    {
        return DB::transaction(function () use ($author, $version, $selected, $declined) {
            $pass = self::where('author_id', $author->id)->lockForUpdate()->findOrFail($this->id);
            $pass->requireReview($version);
            $pass->requireMechanicalCorrections($selected);
            $findings = $pass->findings;
            $seen = array_fill_keys($pass->accepted ?? [], true);
            foreach ([...$selected, ...$declined] as $index) {
                if (! is_int($index) || isset($seen[$index]) || ! isset($findings[$index]) || $findings[$index]['kind'] === 'concern') {
                    throw ValidationException::withMessages(['pass' => 'Review only pending changes.']);
                }
                $seen[$index] = true;
            }
            $pass->update(['decisions' => ['selected' => array_values($selected), 'declined' => array_values($declined)], 'review_version' => $version + 1]);

            return $version + 1;
        });
    }

    // Reconstruct each line from the immutable offsets, including earlier applications.
    private function lines(array $indices): array
    {
        $lines = explode("\n", $this->source);
        $selected = array_fill_keys($indices, true);
        $line = 0;
        $start = 0;
        $length = mb_strlen($lines[0]);
        $offsets = [];
        $groups = [];
        foreach ($this->findings as $index => $change) {
            while ($change['start'] > $start + $length) {
                $start += $length + 1;
                $length = mb_strlen($lines[++$line]);
            }
            if ($start + $length < $change['start'] + $change['length'] || str_contains($change['replacement'], "\n")) {
                continue;
            }
            $groups[$index] = $line;
            if (isset($selected[$index])) {
                $offsets[$line][] = [$change['start'] - $start, $change];
            }
        }
        foreach ($offsets as $number => $edits) {
            foreach (array_reverse($edits) as [$position,$edit]) {
                $lines[$number] = mb_substr($lines[$number], 0, $position).$edit['replacement'].mb_substr($lines[$number], $position + $edit['length']);
            }
        }

        return [$lines, $groups];
    }

    // Once writing diverges, only a unique, byte-identical line can be targeted.
    public function locations(string $current): array
    {
        [$expected,$groups] = $this->lines($this->accepted ?? []);
        $live = explode("\n", $current);
        if ($live === $expected) {
            return $groups;
        }
        $counts = array_count_values($expected);
        $occurrences = array_count_values($live);
        $positions = array_flip($live);
        $locations = [];
        foreach ($groups as $index => $line) {
            $text = $expected[$line];
            if (trim($text) !== '' && $counts[$text] === 1 && ($occurrences[$text] ?? 0) === 1) {
                $locations[$index] = $positions[$text];
            }
        }

        return $locations;
    }

    public function commitWriting(User $author, int $version, bool $undo): void
    {
        DB::transaction(function () use ($author, $version, $undo) {
            $book = Manuscript::lockForUpdate()->findOrFail($this->manuscript_id);
            Gate::forUser($author)->authorize('update', $book);
            $chapter = $book->chapters()->lockForUpdate()->findOrFail($this->chapter_id);
            $pass = self::where('author_id', $author->id)->lockForUpdate()->findOrFail($this->id);
            $book->requireActiveDraft($pass->draft_number);
            $pass->requireReview($version);
            $history = $pass->applications ?? ($pass->accepted ? [$pass->accepted] : []);
            $indices = $undo ? array_pop($history) : ($pass->decisions['selected'] ?? []);
            $locations = $pass->locations((string) $chapter->content_md);
            if (! $indices || array_diff($indices, array_keys($locations))) {
                throw ValidationException::withMessages(['pass' => 'A selected line has changed or repeats. Reopen the preview and review the remaining changes.']);
            }
            if (! $undo) {
                $pass->requireMechanicalCorrections($indices);
                $history[] = $indices;
            }
            $accepted = array_merge([], ...$history);
            [$revised,$groups] = $pass->lines($accepted);
            $live = explode("\n", $chapter->content_md);
            foreach ($indices as $index) {
                $live[$locations[$index]] = $revised[$groups[$index]];
            }
            $writing = implode("\n", $live);
            if (strlen($writing) > 1048576 || trim($writing) === '' || $writing === $chapter->content_md) {
                throw ValidationException::withMessages(['pass' => 'Select changes that leave a nonempty, changed chapter within the editor size limit.']);
            }
            $saved = $chapter->saveWriting([
                'draft_number' => $pass->draft_number, 'revision' => $chapter->revision, 'request_uuid' => Str::uuid()->toString(),
                'title' => $chapter->title, 'summary_md' => $chapter->summary_md, 'content_md' => $writing,
            ], $author);
            $pass->update(['accepted' => $accepted, 'applications' => $history, 'applied_revision' => $accepted ? $saved->revision : null,
                'review_version' => $version + 1, 'decisions' => ['selected' => $undo ? ($pass->decisions['selected'] ?? []) : [], 'declined' => $pass->decisions['declined'] ?? []],
                'status' => count($accepted) === ($pass->corrections + $pass->reviews) ? 'applied' : 'ready']);
        });
    }
}
