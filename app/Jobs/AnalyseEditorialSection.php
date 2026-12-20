<?php

namespace App\Jobs;

use App\Models\AssistantConnection;
use App\Models\AssistantRequest;
use App\Models\EditorialPass;
use App\Models\Manuscript;
use App\Models\User;
use App\Services\EditorialAnalysis;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AnalyseEditorialSection implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $account) {}

    public static function enqueue(EditorialPass $pass): void
    {
        if ($pass->status === 'queued' && $pass->connection_id) {
            self::dispatch($pass->connection_id)->onConnection('background');
        }
    }

    public static function transition(EditorialPass $pass, string $next): void
    {
        if ($pass->status === 'running' && $next === 'paused') {
            $pass->update(['pause_requested' => true, 'notice' => 'Pausing after this response is saved.']);

            return;
        }
        if ($next === 'queued' && ! $pass->completed && ! $pass->pending_reply) {
            // Older failed passes used different section boundaries.
            $pass->total = count(app(EditorialAnalysis::class)->chunks($pass));
        }
        if ($next === 'discarded') {
            AssistantRequest::find($pass->active_request_id)?->finish('cancelled');
            $pass->pending_reply = null;
            $pass->active_request_id = null;
        }
        $pass->update(['status' => $next, 'notice' => null, 'retry_at' => null, 'retry_count' => 0,
            'acknowledged_at' => null, 'run_uuid' => (string) Str::uuid()]);
    }

    public static function recover(): void
    {
        EditorialPass::whereNotNull('connection_id')->whereIn('status', ['queued', 'running'])
            ->whereNotIn('connection_id', EditorialPass::select('connection_id')->whereNotNull('connection_id')
                ->whereIn('status', ['running', 'queued'])
                ->where(fn ($q) => $q->where('lease_until', '>', now())->orWhere('retry_at', '>', now())))
            ->distinct()->pluck('connection_id')->each(fn ($id) => self::dispatch($id)->onConnection('background'));
    }

    public function handle(EditorialAnalysis $engine): void
    {
        while ($work = DB::transaction(fn () => $this->claim(), 3)) {
            [$pass,$connection,$request] = $work;
            try {
                if (! $pass->pending_reply) {
                    $chunk = $engine->chunks($pass)[$pass->completed];
                    $reply = $engine->analyse($pass, $connection, $chunk, $request);
                    $pass->pending_reply = encrypt($reply);
                    if (! $this->owned($pass)->update(['pending_reply' => $pass->pending_reply, 'lease_until' => now()->addMinutes(4)])) {
                        return;
                    }
                }
                DB::transaction(function () use ($pass, $request) {
                    $current = $this->owned($pass)->lockForUpdate()->first();
                    if (! $current) {
                        return;
                    }
                    $current->receive($current->completed, decrypt($current->pending_reply));
                    if ($current->pause_requested && $current->status === 'queued') {
                        $current->status = 'paused';
                    }
                    $current->update(['pending_reply' => null, 'active_request_id' => null, 'lease_until' => null, 'pause_requested' => false, 'retry_count' => 0, 'notice' => null]);
                    $request->finish('completed');
                });
            } catch (Throwable $failure) {
                $this->failure($pass, $request, $failure);

                return;
            }
        }
    }

    private function owned(EditorialPass $pass)
    {
        return EditorialPass::whereKey($pass->id)->where('run_uuid', $pass->run_uuid)
            ->where('active_request_id', $pass->active_request_id)->where('status', 'running');
    }

    private function claim(): ?array
    {
        // All launch paths serialize on the same account, including scheduler recovery.
        $connection = AssistantConnection::lockForUpdate()->find($this->account);
        $work = EditorialPass::where('connection_id', $this->account);
        $pass = (clone $work)->where('status', 'running')->lockForUpdate()->first();
        if ($pass && $pass->lease_until > now()->toDateTimeString()) {
            return null;
        }
        if ($pass && ! $pass->pending_reply) {
            AssistantRequest::find($pass->active_request_id)?->finish('interrupted');
            $this->stop($pass, 'The worker stopped before saving the reply. Check provider usage before resuming. A retry may be charged.');

            return null;
        }
        $pass ??= $work->where('status', 'queued')->orderBy('id')->lockForUpdate()->first();
        if (! $pass || $pass->retry_at > now()->toDateTimeString()) {
            return null;
        }
        if ($pass->pending_reply) {
            $pass->update(['status' => 'running', 'lease_until' => now()->addMinutes(4)]);

            return [$pass, $connection, AssistantRequest::findOrFail($pass->active_request_id)];
        }
        $user = User::find($pass->author_id);
        $book = Manuscript::find($pass->manuscript_id);
        if (! $book || ! $user || ! $connection || $user->id !== $connection->user_id ||
            ! Gate::forUser($user)->allows('update', $book) || ! Gate::forUser($user)->allows('update', $connection) ||
            $connection->revision !== $pass->connection_revision || ! EditorialAnalysis::supportsConnection($connection) ||
            $book->working_draft_number !== $pass->draft_number || ! $book->chapters()->whereKey($pass->chapter_id)->exists()) {
            $this->stop($pass, 'The active draft, permissions or provider changed. Check the connection and start a fresh pass.');

            return null;
        }
        $daily = AssistantRequest::where('connection_id', $connection->id)->where('created_at', '>=', now()->utc()->startOfDay())->count();
        if ($daily >= $connection->daily_request_limit) {
            $pass->update(['retry_at' => now()->utc()->addDay()->startOfDay(), 'notice' => 'Daily request limit reached. Processing resumes at midnight UTC.']);

            return null;
        }
        if (AssistantRequest::where('run_uuid', $pass->run_uuid)->count() >= $connection->turn_request_limit) {
            $pass->update(['status' => 'paused', 'notice' => 'Request allowance used. Resume for another allowance.']);

            return null;
        }
        $request = AssistantRequest::create([
            'user_id' => $user->id, 'connection_id' => $connection->id, 'editorial_pass_id' => $pass->id, 'run_uuid' => $pass->run_uuid,
            'provider' => $connection->provider, 'model' => $connection->model, 'purpose' => 'editorial',
            'pricing' => isset($connection->input_rate_usd, $connection->output_rate_usd) ? $connection->only(['input_rate_usd', 'output_rate_usd']) : null,
        ]);
        // One 150-second request per lease, renewed at the encrypted checkpoint.
        $pass->update(['status' => 'running', 'lease_until' => now()->addMinutes(4), 'active_request_id' => $request->id, 'notice' => null, 'retry_at' => null]);

        return [$pass, $connection, $request];
    }

    private function failure(EditorialPass $pass, AssistantRequest $request, Throwable $failure): void
    {
        Log::warning('Editorial section failed', ['run' => $pass->run_uuid, 'section' => $pass->completed, 'exception' => $failure::class]);
        DB::transaction(function () use ($pass, $request, $failure) {
            $current = $this->owned($pass)->lockForUpdate()->first();
            if (! $current) {
                return;
            }
            $errors = $failure instanceof ValidationException ? $failure->errors() : [];
            $request->finish('failed');
            if (! $current->pending_reply && ($errors['retryable'][0] ?? null) === 'yes' && $current->retry_count < 3) {
                $minutes = 2 ** $current->retry_count;
                $current->update(['status' => $current->pause_requested ? 'paused' : 'queued', 'pause_requested' => false, 'active_request_id' => null, 'lease_until' => null,
                    'retry_count' => $current->retry_count + 1, 'retry_at' => now()->addMinutes($minutes),
                    'notice' => $current->pause_requested ? 'Provider unavailable. Paused as requested.' : "Provider unavailable. Next attempt in $minutes min."]);

                return;
            }
            if (isset($errors['proposals'])) {
                $current->update(['pending_reply' => null, 'active_request_id' => null]);
                $this->stop($current, 'The response did not follow the feedback-only format. Resume to request a new review. A retry may be charged.');

                return;
            }
            $this->stop($current, $errors['provider'][0] ?? $errors['pass'][0] ?? ($current->pending_reply ? 'The saved response could not be processed. Resume to retry locally.' : 'Worker interrupted. Check provider usage before retrying.'));
        });
    }

    private function stop(EditorialPass $pass, string $notice): void
    {
        $pass->update(['status' => 'failed', 'notice' => mb_substr($notice, 0, 255), 'lease_until' => null, 'pause_requested' => false]);
        EditorialPass::where('batch', $pass->batch)->where('status', 'queued')->update(['status' => 'paused', 'notice' => 'Another chapter failed. Check the failure before resuming.']);
    }
}
