<?php

namespace App\Livewire\Studio\Manuscripts;

use App\Jobs\AnalyseEditorialSection;
use App\Livewire\Forms\Studio\EditorialForm;
use App\Models\AssistantConnection;
use App\Models\AssistantRequest;
use App\Models\EditorialPass;
use App\Models\Manuscript;
use App\Services\EditorialAnalysis;
use App\Services\Exchange\AccountAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.studio')]
#[Title('Editorial pass')]
class Editorial extends Component
{
    public Manuscript $manuscript;

    public EditorialForm $form;

    #[Locked]
    public int $chapter;

    #[Locked]
    public ?array $selection = null;

    #[Locked]
    public ?int $opened = null;

    #[Locked]
    public ?string $batch = null;

    #[Locked]
    public int $draft;

    public string $notice = '';

    public bool $configure = true;

    #[Locked]
    public int $historyLimit = 10;

    public function mount(Manuscript $manuscript): void
    {
        $this->authorize('update', $manuscript);
        $this->manuscript = $manuscript;
        $this->draft = $manuscript->working_draft_number;
        $this->chooseChapter(request()->integer('chapter') ?: (int) $manuscript->chapters()->value('id'));
        if (request()->has('length')) {
            $this->selection = ['start' => request()->integer('start'), 'length' => request()->integer('length'), 'revision' => request()->integer('revision')];
            $this->form->scope = 'selection';
        }
        if (request()->integer('pass')) {
            $this->preview(request()->integer('pass'));
        }
    }

    private function passes()
    {
        $this->authorize('update', $this->manuscript);

        return EditorialPass::where('author_id', auth()->id())->where('manuscript_id', $this->manuscript->id);
    }

    public function chooseChapter(int $id): void
    {
        $this->authorize('update', $this->manuscript);
        $chapter = $this->manuscript->chapters()->findOrFail($id);
        $this->chapter = $id;
        $this->selection = null;
        $this->form->reset();
        $this->form->fill($chapter->editorial_settings ?? $this->manuscript->editorial_settings ?? []);
        $last = $this->passes()->latest('id')->first(['connection_id']);
        if ($last?->connection_id && $this->connections()->contains('id', $last->connection_id)) {
            $this->form->provider = (string) $last->connection_id;
        }
        $this->form->chapters = [$id];
        $this->configure = true;
        $this->opened = null;
        $this->notice = '';
    }

    public function updatedFormScope(string $scope): void
    {
        if (! in_array($scope, ['all', 'selected'], true)) {
            return;
        }
        $chapter = $this->manuscript->chapters()->findOrFail($this->chapter);
        // A narrator saved just for this chapter must never become the default for other chapters.
        if ($chapter->editorial_settings && $chapter->editorial_settings == $this->form->only(array_keys($chapter->editorial_settings))) {
            $this->form->reset(...array_keys($chapter->editorial_settings));
            $this->form->fill($this->manuscript->editorial_settings ?? []);
        }
    }

    public function saveSettings(bool $chapterOnly): void
    {
        $this->authorize('update', $this->manuscript);
        $target = $chapterOnly ? $this->manuscript->chapters()->findOrFail($this->chapter) : $this->manuscript;
        $target->forceFill(['editorial_settings' => $this->form->settings()])->save();
        $this->notice = $chapterOnly ? 'Saved for this chapter.' : 'Manuscript defaults saved.';
    }

    public function resetOverride(): void
    {
        $this->authorize('update', $this->manuscript);
        $this->manuscript->chapters()->findOrFail($this->chapter)->forceFill(['editorial_settings' => null])->save();
        $this->chooseChapter($this->chapter);
        $this->notice = 'Using manuscript defaults.';
    }

    public function run(): void
    {
        $this->authorize('update', $this->manuscript);
        $settings = $this->form->settings();
        $connection = $this->selectedConnection();
        $batch = Str::uuid()->toString();
        $passes = DB::transaction(fn () => $this->prepareChapters($batch, $settings, $connection));
        $this->batch = $batch;
        $this->opened = null;
        $this->configure = false;
        $this->notice = '';
        AnalyseEditorialSection::enqueue($passes[0]);
    }

    private function selectedConnection(): ?AssistantConnection
    {
        if ($this->form->provider === 'mcp') {
            if (! app(AccountAccess::class)->canReviewManuscript(auth()->user(), $this->manuscript)) {
                throw ValidationException::withMessages(['pass' => 'Share this manuscript with your connected assistant first or select an API account.']);
            }

            return null;
        }
        $connection = $this->connections()->firstWhere('id', (int) $this->form->provider);
        if (! $connection || (string) $connection->id !== $this->form->provider) {
            throw ValidationException::withMessages(['pass' => 'Choose an enabled API account.']);
        }

        return $connection;
    }

    private function prepareChapters(string $batch, array $settings, ?AssistantConnection $connection): array
    {
        $book = Manuscript::lockForUpdate()->findOrFail($this->manuscript->id);
        $this->authorize('update', $book);
        $book->requireActiveDraft($this->draft);
        $ids = match ($this->form->scope) {
            'selected' => $this->form->chapters,
            'all' => null,
            'chapter','selection' => [$this->chapter],
        };
        $chapters = $book->chapters()->when($ids !== null, fn ($query) => $query->whereKey($ids))->get();
        if ($ids !== null && count($ids) !== $chapters->count()) {
            throw ValidationException::withMessages(['pass' => 'Chapter selection changed. Reload the editor.']);
        }
        $passes = [];
        foreach ($chapters as $chapter) {
            if (blank($chapter->content_md)) {
                continue;
            }
            $selection = $this->form->scope === 'selection' ? $this->selection : null;
            if ($this->form->scope === 'selection' && (! $selection || $selection['revision'] !== $chapter->revision ||
                $selection['start'] < 0 || $selection['length'] < 1 || mb_strlen($chapter->content_md) < $selection['start'] + $selection['length'])) {
                throw ValidationException::withMessages(['pass' => 'Select text again in the latest chapter.']);
            }
            $override = in_array($this->form->scope, ['all', 'selected'], true) && $this->form->overrides;
            $profile = $override ? ($chapter->editorial_settings ?? $settings) : $settings;
            $passes[] = EditorialPass::prepare($book, $chapter, $profile, $selection, $connection, $batch);
        }
        if (! $passes) {
            throw ValidationException::withMessages(['pass' => 'Choose a chapter containing writing.']);
        }

        return $passes;
    }

    public function overview(): void
    {
        $this->opened = null;
    }

    public function moreHistory(): void
    {
        $this->historyLimit += 20;
    }

    public function preview(int $id): void
    {
        $pass = $this->passes()->findOrFail($id);
        $this->batch = $pass->batch;
        $this->opened = in_array($pass->status, ['ready', 'applied', 'undone'], true) ? $id : null;
        $this->configure = false;
        $this->notice = '';
    }

    public function adjust(int $id): void
    {
        $pass = $this->passes()->findOrFail($id);
        $this->chooseChapter($pass->chapter_id);
        $this->form->fill($pass->settings);
        $this->form->provider = (string) ($pass->connection_id ?? 'mcp');
        $this->selection = $pass->selection;
        $this->form->scope = $this->selection ? 'selection' : 'chapter';
    }

    public function changeStatus(int $id, string $action): void
    {
        $pass = DB::transaction(function () use ($id, $action) {
            $pass = $this->passes()->lockForUpdate()->findOrFail($id);
            $next = match ($action) {
                'stop' => in_array($pass->status, ['waiting', 'queued', 'running'], true) ? 'paused' : null,
                'resume' => in_array($pass->status, ['paused', 'failed'], true) ? ($pass->connection_id ? 'queued' : 'waiting') : null,
                'discard' => in_array($pass->status, ['ready', 'failed', 'paused', 'waiting', 'queued', 'running'], true) ? 'discarded' : null,
                default => null,
            };
            if (! $next || $pass->applied_revision) {
                throw ValidationException::withMessages(['pass' => 'The pass changed. Refresh before trying again.']);
            }
            AnalyseEditorialSection::transition($pass, $next);

            return $pass;
        });
        if ($this->opened === $id) {
            $this->opened = null;
        }
        AnalyseEditorialSection::enqueue($pass);
    }

    #[Renderless]
    public function explain(int $index): string
    {
        $pass = $this->passes()->findOrFail($this->opened);
        $change = $pass->reviewFindings()[$index] ?? null;
        abort_unless($change && $pass->connection_id && in_array($pass->status, ['ready', 'applied'], true), 403);
        [$connection,$usage] = DB::transaction(function () use ($pass) {
            $connection = AssistantConnection::where('user_id', auth()->id())->lockForUpdate()->findOrFail($pass->connection_id);
            $this->authorize('update', $connection);
            $requests = AssistantRequest::where('connection_id', $connection->id);
            if ($pass->connection_revision !== $connection->revision || ! EditorialAnalysis::supportsConnection($connection)
                || (clone $requests)->where('created_at', '>=', now()->utc()->startOfDay())->count() >= $connection->daily_request_limit
                || (clone $requests)->where('run_uuid', $pass->run_uuid)->count() >= $connection->turn_request_limit) {
                throw ValidationException::withMessages(['provider' => 'Check the saved account and its remaining request allowance.']);
            }
            $usage = AssistantRequest::create([
                'user_id' => auth()->id(), 'connection_id' => $connection->id, 'editorial_pass_id' => $pass->id, 'run_uuid' => $pass->run_uuid,
                'provider' => $connection->provider, 'model' => $connection->model, 'purpose' => 'editorial_explanation',
                'pricing' => isset($connection->input_rate_usd,$connection->output_rate_usd) ? $connection->only(['input_rate_usd', 'output_rate_usd']) : null,
            ]);

            return [$connection, $usage];
        });
        try {
            $reason = app(EditorialAnalysis::class)->explain($pass, $connection, $usage, $change);
            $usage->finish('completed');

            return $reason;
        } catch (\Throwable $failure) {
            $usage->finish('failed');
            throw $failure;
        }
    }

    #[Renderless]
    public function decide(int $id, int $version, array $selected, array $declined): int
    {
        abort_unless($this->opened === $id, 403);

        return $this->passes()->findOrFail($id)->decide(auth()->user(), $version, $selected, $declined);
    }

    public function applyPass(int $id, int $version, bool $undo = false): void
    {
        abort_unless($this->opened === $id, 403);
        $this->passes()->findOrFail($id)->commitWriting(auth()->user(), $version, $undo);
        $this->notice = $undo ? 'Last application undone.' : 'Selected changes saved to the working draft.';
    }

    private function connections()
    {
        return AssistantConnection::where('user_id', auth()->id())->where('enabled', true)->get()
            ->filter(fn ($connection) => auth()->user()->can('update', $connection) && EditorialAnalysis::supportsConnection($connection));
    }

    public function render()
    {
        $query = $this->passes()->select(['id', 'chapter_id', 'title', 'applied_revision', 'batch', 'status', 'provider', 'model', 'draft_number', 'completed', 'total', 'notice', 'corrections', 'reviews', 'concerns', 'affected', 'paragraphs', 'created_at', 'updated_at']);
        $passes = $this->batch ? (clone $query)->where('batch', $this->batch)->orderBy('id')->get() : collect();
        $pass = $this->opened ? $this->passes()->findOrFail($this->opened) : null;
        $preview = $pass?->only(['id', 'source', 'settings', 'status', 'accepted', 'decisions', 'review_version', 'applied_revision']);
        if ($pass) {
            $preview['changes'] = $pass->reviewFindings();
            $preview['decisions']['selected'] = array_values(array_filter($preview['decisions']['selected'] ?? [],
                fn ($index) => ($preview['changes'][$index]['kind'] ?? 'concern') !== 'concern'));
            $current = $this->manuscript->chapters()->find($pass->chapter_id, ['id', 'content_md', 'revision']);
            if (! $current || $pass->draft_number !== $this->manuscript->working_draft_number) {
                $preview['status'] = 'stale';
            }
            $preview['blocked'] = array_values(array_diff(array_keys($pass->findings), array_keys($pass->locations((string) $current?->content_md))));
            $preview['changed'] = $current?->revision !== ($pass->applied_revision ?? $pass->revision);
        }

        return view('livewire.studio.manuscripts.editorial', [
            'chapters' => $this->manuscript->chapters()->get(['id', 'title', 'editorial_settings', 'word_count']),
            'connections' => $this->configure ? $this->connections() : collect(),
            'history' => $query->latest('id')->limit($this->historyLimit)->get(),
            'newerWriting' => ($preview['changed'] ?? false) ? $current?->content_md : null,
            'passes' => $passes, 'pass' => $pass, 'preview' => $preview,
        ]);
    }
}
