<?php

namespace App\Services;

use App\Models\TimeBlock;
use App\Models\ActivityLabel;
use App\Models\TimeBlockDeletion;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class TimeBlockSyncService
{
    public function snapshot(User $user): array
    {
        $blocks = TimeBlock::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->orderBy('start_time')
            ->get()
            ->map(fn (TimeBlock $block) => $this->serializeBlock($block))
            ->values()
            ->all();

        return [
            'revision' => (int) ($user->time_blocks_revision ?? 0),
            'count' => count($blocks),
            'blocks' => $blocks,
            'deletions' => TimeBlockDeletion::where('user_id', $user->id)
                ->pluck('external_id')
                ->values()
                ->all(),
        ];
    }

    public function serializeBlock(TimeBlock $block): array
    {
        return [
            'id' => $block->external_id ?: ('srv_'.$block->id),
            'date' => $block->start_time->toDateString(),
            'start' => $block->start_time->format('H:i'),
            'end' => $block->end_time?->format('H:i'),
            'durationMs' => (int) $block->duration_seconds * 1000,
            'label' => (string) ($block->reason ?? ''),
            'category' => $block->category,
            'customLabelId' => $block->custom_label_id,
            'customLabelName' => $block->custom_label_name,
            'categoryManual' => (bool) $block->category_manual,
            'auto_filled' => (bool) $block->auto_filled,
            'status' => 'completed',
            'source' => $block->source,
            'splitMigrated' => (bool) $block->split_migrated,
            'ambiguityPending' => (bool) $block->ambiguity_pending,
        ];
    }

    public function normalizeBlocks(array $blocks, User $user): array
    {
        $records = [];
        $labels = ActivityLabel::withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->get()
            ->keyBy('id');

        foreach ($blocks as $index => $block) {
            try {
                $start = Carbon::createFromFormat('!Y-m-d H:i', $block['date'].' '.$block['start'], 'UTC');
                $durationMs = (int) $block['durationMs'];
                $durationSeconds = (int) round($durationMs / 1000);

                if (! empty($block['end'])) {
                    $end = Carbon::createFromFormat('!Y-m-d H:i', $block['date'].' '.$block['end'], 'UTC');
                    // Only an earlier end suggests an overnight block. Equal
                    // times are valid for short activities, not a 24h wrap.
                    if ($end->lt($start)) {
                        $end->addDay();
                    }
                    // durationMs is independent of the wall-clock range:
                    // paused timers and activity gaps make them differ.
                } else {
                    $end = $start->copy()->addSeconds($durationSeconds);
                }
            } catch (ValidationException $e) {
                throw $e;
            } catch (Throwable $e) {
                throw ValidationException::withMessages([
                    "blocks.$index.date" => 'The block contains an invalid calendar date or time.',
                ]);
            }

            $customLabel = null;
            $customLabelId = $block['customLabelId'] ?? null;
            if ($customLabelId !== null) {
                $customLabel = $labels->get((int) $customLabelId);
                if (! $customLabel) {
                    throw ValidationException::withMessages([
                        "blocks.$index.customLabelId" => 'The selected activity label is invalid or no longer available.',
                    ]);
                }
            }

            $records[] = [
                'external_id' => $block['id'],
                'start_time' => $start,
                'end_time' => $end,
                'duration_seconds' => $durationSeconds,
                'reason' => (string) ($block['label'] ?? ''),
                'source' => $block['source'] ?? null,
                'category' => $customLabel?->category ?? ($block['category'] ?? null),
                'custom_label_id' => $customLabel?->id,
                'custom_label_name' => $customLabel?->name,
                'category_manual' => $customLabel ? true : $this->boolean($block['categoryManual'] ?? false),
                'split_migrated' => $this->boolean($block['splitMigrated'] ?? false),
                'ambiguity_pending' => $this->boolean($block['ambiguityPending'] ?? false),
                'auto_filled' => $this->boolean($block['auto_filled'] ?? false),
            ];
        }

        return $records;
    }

    public function apply(User $user, int $baseRevision, array $records, array $deletedIds): ?array
    {
        $blockIds = array_column($records, 'external_id');
        $overlap = array_intersect($blockIds, $deletedIds);
        if ($overlap !== []) {
            throw ValidationException::withMessages([
                'deletedIds' => 'A block cannot be updated and deleted in the same mutation.',
            ]);
        }

        return DB::transaction(function () use ($user, $baseRevision, $records, $deletedIds) {
            $lockedUser = User::withoutGlobalScopes()
                ->whereKey($user->id)
                ->lockForUpdate()
                ->firstOrFail();
            $currentRevision = (int) ($lockedUser->time_blocks_revision ?? 0);

            if ($currentRevision !== $baseRevision) {
                return null;
            }

            $changed = false;

            foreach ($deletedIds as $externalId) {
                $deleted = TimeBlock::withoutGlobalScopes()
                    ->where('user_id', $user->id)
                    ->where('external_id', $externalId)
                    ->delete();
                $tombstone = TimeBlockDeletion::firstOrCreate([
                    'user_id' => $user->id,
                    'external_id' => $externalId,
                ]);
                $changed = $changed || $deleted > 0 || $tombstone->wasRecentlyCreated;
            }

            foreach ($records as $record) {
                $existing = TimeBlock::withoutGlobalScopes()
                    ->where('user_id', $user->id)
                    ->where('external_id', $record['external_id'])
                    ->first();

                if ($existing) {
                    if (! $this->matches($existing, $record)) {
                        $existing->fill($record);
                        $existing->save();
                        $changed = true;
                    }
                } else {
                    TimeBlock::create([
                        ...$record,
                        'user_id' => $user->id,
                    ]);
                    $changed = true;
                }

                $changed = TimeBlockDeletion::where('user_id', $user->id)
                    ->where('external_id', $record['external_id'])
                    ->delete() > 0 || $changed;
            }

            if ($changed) {
                $currentRevision++;
                $lockedUser->forceFill(['time_blocks_revision' => $currentRevision])->saveQuietly();
            }

            return [
                'revision' => $currentRevision,
                'count' => count($records) + count($deletedIds),
                'changed' => $changed,
            ];
        });
    }

    private function matches(TimeBlock $block, array $record): bool
    {
        return $block->start_time->eq($record['start_time'])
            && $block->end_time->eq($record['end_time'])
            && (int) $block->duration_seconds === (int) $record['duration_seconds']
            && (string) ($block->reason ?? '') === (string) $record['reason']
            && $block->source === $record['source']
            && $block->category === $record['category']
            && $block->custom_label_id === $record['custom_label_id']
            && (string) $block->custom_label_name === (string) $record['custom_label_name']
            && (bool) $block->category_manual === (bool) $record['category_manual']
            && (bool) $block->split_migrated === (bool) $record['split_migrated']
            && (bool) $block->ambiguity_pending === (bool) $record['ambiguity_pending']
            && (bool) $block->auto_filled === (bool) $record['auto_filled'];
    }

    private function boolean(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
