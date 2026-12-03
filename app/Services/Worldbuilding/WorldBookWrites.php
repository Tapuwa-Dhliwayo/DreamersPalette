<?php

namespace App\Services\Worldbuilding;

use App\Models\ChapterReference;
use App\Models\MagicVariation;
use App\Models\MagicVariationMode;
use App\Models\Manuscript;
use App\Models\User;
use App\Models\World;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class WorldBookWrites
{
    public const ACTIONS = ['link_world', 'attach_reference', 'archive_reference', 'restore_reference', 'save_rule_adjustment', 'review_rule_source'];

    public static function rules(): array
    {
        return [
            'action' => 'required|in:'.implode(',', self::ACTIONS),
            'draft_number' => 'required|integer|min:1',
            'chapter_id' => 'required_if:action,attach_reference|integer|min:1',
            'source_revision' => 'required_if:action,attach_reference|integer|min:1',
            'wording' => 'required_if:action,attach_reference|string|max:2000',
            'prefix' => 'present_if:action,attach_reference|string|max:256',
            'suffix' => 'present_if:action,attach_reference|string|max:256',
            'target_key' => ['required_if:action,attach_reference', 'string', 'regex:/^(entry|person|system):[1-9][0-9]{0,17}$/D'],
            'reference_id' => 'required_if:action,archive_reference,restore_reference|integer|min:1',
            'system_id' => 'required_if:action,save_rule_adjustment,review_rule_source|integer|min:1',
            'rule_id' => 'required_if:action,save_rule_adjustment,review_rule_source|integer|min:1',
            'system_revision' => 'required_if:action,save_rule_adjustment|integer|min:1',
            'variation_revision' => 'required_if:action,save_rule_adjustment,review_rule_source|integer|min:0',
            'rule_revision' => 'required_if:action,review_rule_source|integer|min:1',
            'mode_id' => 'required_if:action,save_rule_adjustment|integer|min:0',
            'text_md' => 'present_if:action,save_rule_adjustment|string|max:12000',
            'reason_md' => 'sometimes|string|max:12000',
        ];
    }

    public function available(World $world, User $author): array
    {
        return $this->query($world, $author, true)->orderBy('title')->get()
            ->filter(fn (Manuscript $book) => Gate::forUser($author)->allows(['view', 'update'], $book))
            ->map(fn (Manuscript $book) => [
                'id' => 'manuscript:'.$book->id, 'target' => 'book:'.$book->id, 'title' => $book->title,
                'revision' => $book->revision, 'draft_number' => $book->working_draft_number,
                'linked' => (int) $book->world_id === $world->id,
            ])->values()->all();
    }

    public function target(World $world, User $author, int $id, bool $lock = false, bool $shared = true): Manuscript
    {
        $book = $this->query($world, $author, $shared)->when($lock, fn (Builder $query) => $query->lockForUpdate())->findOrFail($id);
        $gate = Gate::forUser($author);
        if ($gate->denies('update', $book) || ($shared && $gate->denies('view', $book))) {
            ProposalTypes::invalid('The book is unavailable for editing.');
        }

        return $book;
    }

    public function save(World $world, User $author, Manuscript $book, array $input): Manuscript
    {
        $fields = Validator::validate($input, self::rules());
        $draft = (int) $fields['draft_number'];
        $book->requireActiveDraft($draft);
        $action = $fields['action'];
        if ($action === 'link_world') {
            $book->linkWorld($world, $book->revision, $draft);

            return $book->refresh();
        }

        if ((int) $book->world_id !== $world->id) {
            ProposalTypes::invalid('Link the book to this world before editing its world references or rules.');
        }
        match ($action) {
            'attach_reference' => $this->attachReference($book, $author, $fields),
            'archive_reference', 'restore_reference' => $this->archiveReference($book, $author, (int) $fields['reference_id'], $action === 'archive_reference'),
            'save_rule_adjustment', 'review_rule_source' => $this->writeAdjustment($world, $book, $author, $fields),
        };

        return $book->refresh();
    }

    public function snapshot(World $world, Manuscript $book): array
    {
        return [
            'world_id' => $book->world_id, 'title' => $book->title, 'revision' => $book->revision,
            'draft_number' => $book->working_draft_number,
            'references' => $this->references($world, $book)->orderBy('id')->get()->toArray(),
            'variations' => $this->variations($world, $book)->orderBy('system_id')->orderBy('rule_id')->get()->toArray(),
        ];
    }

    public function undo(World $world, User $author, Manuscript $book, array $before): void
    {
        $book->requireActiveDraft($before['draft_number']);
        $previousReferences = collect($before['references'])->keyBy('id');
        foreach ($this->references($world, $book)->lockForUpdate()->get() as $reference) {
            $reference->setArchived(empty($previousReferences[$reference->id]) || filled($previousReferences[$reference->id]['deleted_at']), $author->id);
        }

        $priorAdjustments = collect($before['variations'])->keyBy(fn (array $variation) => $variation['system_id'].':'.$variation['rule_id']);
        foreach ($this->variations($world, $book)->lockForUpdate()->get() as $variation) {
            $key = $variation->system_id.':'.$variation->rule_id;
            $prior = $priorAdjustments->pull($key);
            if (! $prior) {
                $variation->delete();

                continue;
            }
            $variation->forceFill(Arr::except($prior, ['id', 'revision', 'updated_at']));
            if ($variation->isDirty()) {
                $variation->revision++;
                $variation->save();
            }
        }
        foreach ($priorAdjustments as $adjustment) {
            $variation = new MagicVariation;
            $variation->forceFill(Arr::except($adjustment, ['id', 'updated_at']));
            $variation->revision++;
            $variation->save();
        }
        $book->forceFill(['world_id' => $before['world_id'], 'revision' => $book->revision + 1])->save();
    }

    private function query(World $world, User $author, bool $shared): Builder
    {
        return Manuscript::where('author_id', $author->id)
            ->where(fn (Builder $query) => $query->whereNull('world_id')->orWhere('world_id', $world->id))
            ->when($shared, fn (Builder $query) => $query->whereIn('id', $author->externalGrants()->where('resource_type', 'manuscript')->select('resource_id')));
    }

    private function references(World $world, Manuscript $book): Builder
    {
        return ChapterReference::withTrashed()->where('world_id', $world->id)->where('manuscript_id', $book->id);
    }

    private function variations(World $world, Manuscript $book): Builder
    {
        return MagicVariation::where('manuscript_id', $book->id)->whereIn('system_id', $world->systems()->withTrashed()->reorder()->select('id'));
    }

    private function attachReference(Manuscript $book, User $author, array $fields): void
    {
        [$kind, $id] = explode(':', $fields['target_key']);
        ChapterReference::attach($book, [
            ...$fields,
            'chapter_id' => (int) $fields['chapter_id'],
            'source_revision' => (int) $fields['source_revision'],
            'draft_number' => (int) $fields['draft_number'],
            'target_kind' => $kind,
            'target_id' => (int) $id,
        ], $author);
    }

    private function archiveReference(Manuscript $book, User $author, int $id, bool $archive): void
    {
        $reference = $this->references($book->world, $book)->lockForUpdate()->findOrFail($id);
        $book->chapters()->whereKey($reference->chapter_id)->firstOrFail();
        if ($reference->trashed() !== $archive) {
            $reference->setArchived($archive, $author->id);
            $book->increment('revision');
        }
    }

    private function writeAdjustment(World $world, Manuscript $book, User $author, array $fields): void
    {
        $system = $world->systems()->lockForUpdate()->findOrFail($fields['system_id']);
        $ruleId = (int) $fields['rule_id'];
        $revision = (int) $fields['variation_revision'];
        if ($fields['action'] === 'review_rule_source') {
            $system->reviewSource($book, $ruleId, $revision, (int) $fields['rule_revision']);

            return;
        }

        $mode = (int) $fields['mode_id'];
        if ($mode) {
            $variationMode = MagicVariationMode::findOrFail($mode);
            if (! filled($fields['reason_md'] ?? null) || (! filled($fields['text_md']) && $variationMode->key !== 'exclude')) {
                throw ValidationException::withMessages(['reason_md' => 'Set a reason and supply adjustment text unless excluding the rule.']);
            }
        }
        $system->saveVariation($book, $ruleId, [
            'mode_id' => $mode, 'text_md' => $fields['text_md'], 'reason_md' => $fields['reason_md'] ?? '',
            'revision' => $revision, 'system_revision' => (int) $fields['system_revision'],
            'manuscript_revision' => $book->revision, 'draft_number' => (int) $fields['draft_number'],
        ], $author);
    }
}
