<?php

namespace App\Http\Controllers;

use App\Services\TimeBlockSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TimeBlockSyncController extends Controller
{
    public function __construct(private TimeBlockSyncService $sync) {}

    public function snapshot(Request $request): JsonResponse
    {
        return response()->json([
            'ok' => true,
            ...$this->sync->snapshot($request->user()),
        ]);
    }

    public function sync(Request $request): JsonResponse
    {
        $data = $request->validate([
            'baseRevision' => ['required', 'integer', 'min:0'],
            'blocks' => ['present', 'array', 'max:5000'],
            'blocks.*.id' => ['required', 'string', 'max:64', 'distinct'],
            'blocks.*.date' => ['required', 'string', 'date_format:Y-m-d'],
            'blocks.*.start' => ['required', 'string', 'date_format:H:i'],
            'blocks.*.end' => ['nullable', 'string', 'date_format:H:i'],
            'blocks.*.durationMs' => ['required', 'integer', 'min:0', 'max:86400000'],
            'blocks.*.label' => ['nullable', 'string', 'max:500'],
            'blocks.*.category' => ['nullable', 'string', 'in:productive,wasted,neutral'],
            'blocks.*.customLabelId' => ['nullable', 'integer', 'min:1'],
            'blocks.*.categoryManual' => ['nullable', 'boolean'],
            'blocks.*.auto_filled' => ['nullable', 'boolean'],
            'blocks.*.status' => ['required', 'string', 'in:completed'],
            'blocks.*.source' => ['nullable', 'string', 'max:32'],
            'blocks.*.splitMigrated' => ['nullable', 'boolean'],
            'blocks.*.ambiguityPending' => ['nullable', 'boolean'],
            'deletedIds' => ['present', 'array', 'max:5000'],
            'deletedIds.*' => ['string', 'max:64', 'distinct'],
        ]);

        $records = $this->sync->normalizeBlocks($data['blocks'], $request->user());
        $result = $this->sync->apply(
            $request->user(),
            (int) $data['baseRevision'],
            $records,
            $data['deletedIds'],
        );

        if ($result === null) {
            return response()->json([
                'ok' => false,
                'error' => 'revision_conflict',
                'message' => 'Your changes conflict with newer activity on another device. Review the merged data and retry.',
                ...$this->sync->snapshot($request->user()->fresh()),
            ], 409);
        }

        return response()->json([
            'ok' => true,
            ...$result,
            'synced_at' => now()->toIso8601String(),
        ]);
    }
}
