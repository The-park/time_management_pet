<?php

use App\Models\ActivityLabel;
use App\Models\TimeBlock;
use App\Models\TimeBlockDeletion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function syncBlock(array $overrides = []): array
{
    return array_merge([
        'id' => 'block_1',
        'date' => '2026-05-09',
        'start' => '09:00',
        'end' => '10:00',
        'durationMs' => 3600000,
        'label' => 'studied for an hour',
        'category' => 'productive',
        'categoryManual' => false,
        'auto_filled' => false,
        'status' => 'completed',
        'source' => 'manual',
        'splitMigrated' => true,
        'ambiguityPending' => false,
    ], $overrides);
}

function syncRequest(int $revision, array $blocks = [], array $deletedIds = []): array
{
    return [
        'baseRevision' => $revision,
        'blocks' => $blocks,
        'deletedIds' => $deletedIds,
    ];
}

test('sync rejects unknown category values without changing data', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/time-blocks/sync', syncRequest(0, [syncBlock(['category' => 'mystery'])]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['blocks.0.category']);

    $this->assertDatabaseCount('time_blocks', 0);
    expect($user->fresh()->time_blocks_revision)->toBe(0);
});

test('sync accepts valid categories and increments revision for each mutation', function () {
    $user = User::factory()->create();

    foreach (['productive', 'wasted', 'neutral'] as $i => $category) {
        $block = syncBlock([
            'id' => "test_valid_{$category}",
            'category' => $category,
        ]);
        $this->actingAs($user)
            ->postJson('/time-blocks/sync', syncRequest($i, [$block]))
            ->assertOk()
            ->assertJsonPath('revision', $i + 1);
    }

    $this->assertDatabaseCount('time_blocks', 3);
});

test('a stale client receives a conflict and cannot delete newer work', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/time-blocks/sync', syncRequest(0, [syncBlock()]))->assertOk();
    $this->actingAs($user)->postJson('/time-blocks/sync', syncRequest(1, [syncBlock(['id' => 'new_from_b'])]))->assertOk();

    $staleEdit = syncBlock(['label' => 'edited on stale A']);
    $this->actingAs($user)
        ->postJson('/time-blocks/sync', syncRequest(1, [$staleEdit]))
        ->assertStatus(409)
        ->assertJsonPath('error', 'revision_conflict')
        ->assertJsonPath('revision', 2)
        ->assertJsonCount(2, 'blocks');

    $this->actingAs($user)
        ->postJson('/time-blocks/sync', syncRequest(2, [$staleEdit]))
        ->assertOk()
        ->assertJsonPath('revision', 3);

    $this->assertDatabaseHas('time_blocks', ['external_id' => 'new_from_b']);
    expect(TimeBlock::withoutGlobalScopes()->where('external_id', 'block_1')->first()->reason)
        ->toBe('edited on stale A');
});

test('empty snapshots are no-ops and deletion uses tombstones', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->postJson('/time-blocks/sync', syncRequest(0, [syncBlock()]))->assertOk();

    $this->actingAs($user)
        ->postJson('/time-blocks/sync', syncRequest(1))
        ->assertOk()
        ->assertJsonPath('changed', false)
        ->assertJsonPath('revision', 1);
    $this->assertDatabaseCount('time_blocks', 1);

    $this->actingAs($user)
        ->postJson('/time-blocks/sync', syncRequest(1, [], ['block_1']))
        ->assertOk()
        ->assertJsonPath('revision', 2);

    $this->assertDatabaseMissing('time_blocks', ['external_id' => 'block_1']);
    $this->assertDatabaseHas('time_block_deletions', [
        'user_id' => $user->id,
        'external_id' => 'block_1',
    ]);
    $this->actingAs($user)
        ->getJson('/time-blocks/snapshot')
        ->assertOk()
        ->assertJsonCount(0, 'blocks')
        ->assertJsonPath('deletions.0', 'block_1');
});

test('active and paused blocks are rejected from completed server history', function (string $status) {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/time-blocks/sync', syncRequest(0, [syncBlock(['status' => $status])]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['blocks.0.status']);

    $this->assertDatabaseCount('time_blocks', 0);
})->with(['active', 'paused']);

test('sync validates clock values and duration bounds', function (array $override, string $error) {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/time-blocks/sync', syncRequest(0, [syncBlock($override)]))
        ->assertStatus(422)
        ->assertJsonValidationErrors([$error]);

    $this->assertDatabaseCount('time_blocks', 0);
})->with([
    'invalid hour' => [['start' => '24:00'], 'blocks.0.start'],
    'negative duration' => [['durationMs' => -1], 'blocks.0.durationMs'],
    'excessive duration' => [['durationMs' => 86400001], 'blocks.0.durationMs'],
]);

test('sync accepts activity duration independent of the wall clock range', function () {
    $user = User::factory()->create();
    $block = syncBlock(['durationMs' => 7200000]);

    $this->actingAs($user)
        ->postJson('/time-blocks/sync', syncRequest(0, [$block]))
        ->assertOk()
        ->assertJsonPath('revision', 1);

    $this->assertDatabaseHas('time_blocks', [
        'user_id' => $user->id,
        'external_id' => 'block_1',
        'duration_seconds' => 7200,
    ]);
});

test('same minute start and end do not become an overnight block', function () {
    $user = User::factory()->create();
    $block = syncBlock(['start' => '09:00', 'end' => '09:00', 'durationMs' => 45000]);

    $this->actingAs($user)
        ->postJson('/time-blocks/sync', syncRequest(0, [$block]))
        ->assertOk();

    $stored = TimeBlock::withoutGlobalScopes()->where('external_id', 'block_1')->first();
    expect($stored->start_time->toDateTimeString())->toBe('2026-05-09 09:00:00')
        ->and($stored->end_time->toDateTimeString())->toBe('2026-05-09 09:00:00')
        ->and($stored->duration_seconds)->toBe(45);
});

test('sync accepts duration precision lost when clock values are truncated to minutes', function () {
    $user = User::factory()->create();
    $block = syncBlock(['durationMs' => 3650000]); // 1h 50s vs 1h shown by HH:MM

    $this->actingAs($user)
        ->postJson('/time-blocks/sync', syncRequest(0, [$block]))
        ->assertOk()
        ->assertJsonPath('revision', 1);

    $this->assertDatabaseHas('time_blocks', [
        'user_id' => $user->id,
        'external_id' => 'block_1',
        'duration_seconds' => 3650,
    ]);
    $this->actingAs($user)
        ->getJson('/time-blocks/snapshot')
        ->assertOk()
        ->assertJsonPath('blocks.0.durationMs', 3650000);
});

test('metadata survives round trips and an identical retry is idempotent', function () {
    $user = User::factory()->create();
    $block = syncBlock([
        'source' => 'countdown-gap',
        'splitMigrated' => true,
        'ambiguityPending' => true,
        'categoryManual' => true,
    ]);

    $this->actingAs($user)->postJson('/time-blocks/sync', syncRequest(0, [$block]))->assertOk();
    $createdAt = TimeBlock::withoutGlobalScopes()->first()->created_at;

    $this->actingAs($user)
        ->postJson('/time-blocks/sync', syncRequest(1, [$block]))
        ->assertOk()
        ->assertJsonPath('changed', false)
        ->assertJsonPath('revision', 1);

    $this->actingAs($user)
        ->getJson('/time-blocks/snapshot')
        ->assertOk()
        ->assertJsonPath('blocks.0.source', 'countdown-gap')
        ->assertJsonPath('blocks.0.splitMigrated', true)
        ->assertJsonPath('blocks.0.ambiguityPending', true)
        ->assertJsonPath('blocks.0.categoryManual', true);
    expect(TimeBlock::withoutGlobalScopes()->first()->created_at->equalTo($createdAt))->toBeTrue();
});

test('a later upsert restores an id and clears its tombstone', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->postJson('/time-blocks/sync', syncRequest(0, [syncBlock()]))->assertOk();
    $this->actingAs($user)->postJson('/time-blocks/sync', syncRequest(1, [], ['block_1']))->assertOk();
    expect(TimeBlockDeletion::where('external_id', 'block_1')->exists())->toBeTrue();

    $this->actingAs($user)
        ->postJson('/time-blocks/sync', syncRequest(2, [syncBlock()]))
        ->assertOk()
        ->assertJsonPath('revision', 3);

    $this->assertDatabaseHas('time_blocks', ['external_id' => 'block_1']);
    expect(TimeBlockDeletion::where('external_id', 'block_1')->exists())->toBeFalse();
});

test('sync assigns an owned activity label and snapshots its category and name', function () {
    $user = User::factory()->create();
    $label = ActivityLabel::create([
        'user_id' => $user->id,
        'name' => 'Helping at home',
        'category' => 'neutral',
        'color' => '#64748b',
    ]);

    $this->actingAs($user)
        ->postJson('/time-blocks/sync', syncRequest(0, [syncBlock([
            'customLabelId' => $label->id,
            'category' => 'productive',
        ])]))
        ->assertOk()
        ->assertJsonPath('revision', 1);

    $this->assertDatabaseHas('time_blocks', [
        'user_id' => $user->id,
        'external_id' => 'block_1',
        'custom_label_id' => $label->id,
        'custom_label_name' => 'Helping at home',
        'category' => 'neutral',
        'category_manual' => true,
    ]);
    $this->actingAs($user)
        ->getJson('/time-blocks/snapshot')
        ->assertOk()
        ->assertJsonPath('blocks.0.customLabelId', $label->id)
        ->assertJsonPath('blocks.0.customLabelName', 'Helping at home')
        ->assertJsonPath('blocks.0.category', 'neutral');
});

test('sync rejects an activity label owned by another user', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $label = ActivityLabel::create([
        'user_id' => $owner->id,
        'name' => 'Private label',
        'category' => 'productive',
        'color' => '#0f766e',
    ]);

    $this->actingAs($other)
        ->postJson('/time-blocks/sync', syncRequest(0, [syncBlock(['customLabelId' => $label->id])]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['blocks.0.customLabelId']);

    $this->assertDatabaseCount('time_blocks', 0);
});

test('sync cannot modify another users blocks or revision', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $this->actingAs($owner)->postJson('/time-blocks/sync', syncRequest(0, [syncBlock()]))->assertOk();

    $this->actingAs($other)
        ->postJson('/time-blocks/sync', syncRequest(0, [], ['block_1']))
        ->assertOk()
        ->assertJsonPath('revision', 1);

    $this->assertDatabaseHas('time_blocks', [
        'user_id' => $owner->id,
        'external_id' => 'block_1',
    ]);
    expect($owner->fresh()->time_blocks_revision)->toBe(1);
    expect($other->fresh()->time_blocks_revision)->toBe(1);
    $this->assertDatabaseHas('time_block_deletions', [
        'user_id' => $other->id,
        'external_id' => 'block_1',
    ]);
});
