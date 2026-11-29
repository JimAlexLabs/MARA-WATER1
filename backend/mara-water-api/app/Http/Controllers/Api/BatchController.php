<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Batch;
use App\Models\PackagingRun;
use App\Models\Sku;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ProductionCapacityService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BatchController extends Controller
{
    /**
     * Display a listing of batches
     */
    public function index(Request $request)
    {
        try {
            $query = Batch::with(['sku', 'openedBy', 'closedBy'])
                ->whereNull('deleted_at');

            // Apply filters
            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            if ($request->filled('sku_id')) {
                $query->where('sku_id', $request->sku_id);
            }

            if ($request->filled('date_from')) {
                $query->whereDate('manufacture_date', '>=', $request->date_from);
            }

            if ($request->filled('date_to')) {
                $query->whereDate('manufacture_date', '<=', $request->date_to);
            }

            if ($request->filled('opened_by')) {
                $query->where('opened_by', $request->opened_by);
            }

            // Apply sorting
            $sortBy = $request->get('sort_by', 'manufacture_date');
            $sortOrder = $request->get('sort_order', 'desc');
            $query->orderBy($sortBy, $sortOrder);

            // Pagination
            $perPage = $request->get('limit', 15);
            $batches = $query->paginate($perPage);

            return response()->json([
                'success' => true,
                'data' => $batches->items()
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve batches',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Store a newly created batch.
     *
     * Ops brief §4 / Round 5B: Production Lead enters SKU + bales +
     * manufacture date only. Expiry is derived from the SKU shelf life.
     * A packaging run is auto-created/completed (good_qty = bales) so
     * warehouse finished-goods + BOM FIFO still update.
     */
    public function store(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'sku_id' => 'required|exists:skus,id',
                'manufacture_date' => 'required|date',
                'expiry_date' => 'nullable|date|after:manufacture_date',
                'planned_qty' => 'required|integer|min:1',
                'warehouse_id' => 'nullable|exists:warehouses,id',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $sku = Sku::findOrFail($request->sku_id);
            if ($sku->isRefill()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Refills are not produced into stock. Log them as sales only — the customer owns the jerrican.',
                ], 422);
            }

            // Round 7 QA: production day needs a water test with pH + baseline TDS.
            $requireQa = (bool) (\App\Models\Setting::allAsMap()['qa_require_daily_for_production'] ?? true);
            if ($requireQa) {
                $qa = \App\Models\WaterTest::whereNull('deleted_at')
                    ->whereDate('recorded_at', $request->manufacture_date)
                    ->whereNotNull('ph')
                    ->where(function ($q) {
                        $q->whereNotNull('baseline_tds')->orWhereNotNull('tds');
                    })
                    ->exists();
                if (!$qa) {
                    return response()->json([
                        'success' => false,
                        'message' => 'QA required: record pH and baseline TDS for '.$request->manufacture_date.' before logging production.',
                        'qa_missing' => true,
                    ], 422);
                }
            }

            $expiryDate = $request->expiry_date
                ?: Carbon::parse($request->manufacture_date)
                    ->addDays((int) ($sku->expiry_days ?: 365))
                    ->toDateString();

            $warehouseId = $request->warehouse_id
                ?: \App\Services\MainWarehouse::id();

            DB::beginTransaction();

            // Soft-deleted rows still occupy uk_batches_code. Re-entering
            // reconciled production for the same SKU/date used to collide
            // on BATCH-…-001 and return a generic 500 forever.
            $batch = null;
            $lastCodeError = null;
            for ($attempt = 0; $attempt < 8; $attempt++) {
                $batchCode = $this->generateBatchCode(
                    $request->sku_id,
                    $request->manufacture_date,
                    $attempt
                );
                try {
                    $batch = Batch::create([
                        'code' => $batchCode,
                        'sku_id' => $request->sku_id,
                        'manufacture_date' => $request->manufacture_date,
                        'expiry_date' => $expiryDate,
                        'planned_qty' => $request->planned_qty,
                        // in_progress so the auto packaging run can complete it
                        'status' => 'in_progress',
                        'opened_by' => Auth::id(),
                        'created_by' => Auth::id(),
                        'updated_by' => Auth::id(),
                    ]);
                    break;
                } catch (\Illuminate\Database\QueryException $qe) {
                    $lastCodeError = $qe;
                    // Duplicate code only — retry with next sequence.
                    if (! str_contains(strtolower($qe->getMessage()), 'duplicate')
                        && ! str_contains(strtolower($qe->getMessage()), 'uk_batches_code')) {
                        throw $qe;
                    }
                }
            }
            if (! $batch) {
                throw $lastCodeError ?: new \RuntimeException('Could not allocate a unique batch code');
            }

            $materialWarnings = [];
            $packagingRun = null;

            if ($warehouseId) {
                $result = app(PackagingRunController::class)->createCompletedForBatch(
                    $batch,
                    (int) $request->planned_qty,
                    $warehouseId,
                    'Auto-created from New Batch'
                );
                $packagingRun = $result['packaging_run'] ?? null;
                $materialWarnings = $result['material_warnings'] ?? [];
            } else {
                // No warehouse configured yet — still close the production record.
                $batch->update([
                    'actual_qty' => (int) $request->planned_qty,
                    'status' => 'closed',
                    'closed_by' => Auth::id(),
                    'updated_by' => Auth::id(),
                ]);
            }

            DB::commit();

            $batch->refresh()->load(['sku', 'openedBy', 'closedBy']);

            return response()->json([
                'success' => true,
                'message' => 'Batch created successfully',
                'data' => [
                    'batch' => $batch,
                    'packaging_run' => $packagingRun,
                    'material_warnings' => $materialWarnings,
                ]
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('batch_create_failed', [
                'error' => $e->getMessage(),
                'sku_id' => $request->sku_id ?? null,
                'manufacture_date' => $request->manufacture_date ?? null,
            ]);
            $detail = $e->getMessage();
            // Keep the toast actionable — hide raw SQL noise but keep the cause.
            if (str_contains(strtolower($detail), 'duplicate') || str_contains($detail, 'uk_batches_code')) {
                $detail = 'A batch code for this product and date already exists (including deleted). Try again — a new code will be allocated.';
            }
            return response()->json([
                'success' => false,
                'message' => $detail ?: 'Failed to create batch',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * What can still be baled/sold from on-hand bottles, labels, caps, seals, bailing.
     * Includes depletion alerts (stock left + production left until binding material depletes).
     */
    public function capacity(Request $request)
    {
        $snapshot = app(ProductionCapacityService::class)->snapshot($request->get('warehouse_id'));

        return response()->json([
            'success' => true,
            'message' => 'Based on current on-hand packaging (pending purchase orders not counted until landed).',
            'data' => $snapshot['rows'],
            'alerts' => $snapshot['alerts'],
            'summary' => $snapshot['summary'],
        ]);
    }

    /**
     * Daily production aggregation.
     *
     * GET without ?date= → list of days with totals (for the calendar/list).
     * GET ?date=YYYY-MM-DD → every SKU produced that day + grand total.
     */
    public function daily(Request $request)
    {
        try {
            if ($request->filled('date')) {
                $date = $request->date;

                $batches = Batch::with(['sku', 'openedBy'])
                    ->whereNull('deleted_at')
                    ->whereDate('manufacture_date', $date)
                    ->orderBy('code')
                    ->get();

                $skus = $batches->groupBy('sku_id')->map(function ($group) {
                    $sku = $group->first()->sku;
                    $qty = (int) $group->sum(fn ($b) => $b->actual_qty ?? $b->planned_qty);

                    $finished = app(\App\Services\FinishedGoodsService::class);

                    return [
                        'sku_id' => $sku?->id,
                        'sku_code' => $sku?->code,
                        'sku_name' => $sku?->name,
                        'brand' => $sku?->brand,
                        'size_liters' => $sku?->size_liters,
                        'qty_bales' => $qty,
                        'unsold_bales' => $sku ? $finished->unsoldFor($sku->id) : 0,
                        'batch_count' => $group->count(),
                        'batches' => $group->map(fn ($b) => [
                            'id' => $b->id,
                            'code' => $b->code,
                            'planned_qty' => $b->planned_qty,
                            'actual_qty' => $b->actual_qty,
                            'status' => $b->status,
                            'opened_by' => $b->openedBy ? [
                                'first_name' => $b->openedBy->first_name,
                                'last_name' => $b->openedBy->last_name,
                            ] : null,
                        ])->values(),
                    ];
                })->values();

                return response()->json([
                    'success' => true,
                    'data' => [
                        'date' => $date,
                        'total_bales' => (int) $skus->sum('qty_bales'),
                        'sku_count' => $skus->count(),
                        'batch_count' => $batches->count(),
                        'skus' => $skus,
                    ],
                ]);
            }

            $limit = (int) $request->get('limit', 60);

            $days = Batch::whereNull('deleted_at')
                ->selectRaw('DATE(manufacture_date) as date')
                ->selectRaw('COUNT(*) as batch_count')
                ->selectRaw('COUNT(DISTINCT sku_id) as sku_count')
                ->selectRaw('SUM(COALESCE(actual_qty, planned_qty)) as total_bales')
                ->groupBy(DB::raw('DATE(manufacture_date)'))
                ->orderByDesc(DB::raw('DATE(manufacture_date)'))
                ->limit($limit)
                ->get()
                ->map(fn ($row) => [
                    'date' => $row->date,
                    'batch_count' => (int) $row->batch_count,
                    'sku_count' => (int) $row->sku_count,
                    'total_bales' => (int) $row->total_bales,
                ]);

            // Lifetime produced tally (all non-deleted batches) — per SKU + grand total.
            $producedRows = Batch::whereNull('deleted_at')
                ->selectRaw('sku_id')
                ->selectRaw('SUM(COALESCE(actual_qty, planned_qty)) as total_bales')
                ->selectRaw('COUNT(*) as batch_count')
                ->groupBy('sku_id')
                ->get();

            $skuMap = \App\Models\Sku::whereIn('id', $producedRows->pluck('sku_id')->filter())
                ->get(['id', 'code', 'name', 'brand', 'size_liters'])
                ->keyBy('id');

            $producedBySku = $producedRows
                ->map(function ($row) use ($skuMap) {
                    $sku = $skuMap->get($row->sku_id);

                    return [
                        'sku_id' => $row->sku_id,
                        'sku_code' => $sku?->code,
                        'sku_name' => $sku?->name ?? 'SKU',
                        'brand' => $sku?->brand,
                        'size_liters' => $sku?->size_liters,
                        'total_bales' => (int) $row->total_bales,
                        'batch_count' => (int) $row->batch_count,
                    ];
                })
                ->filter(function ($row) {
                    $code = strtoupper((string) ($row['sku_code'] ?? ''));
                    $size = round((float) ($row['size_liters'] ?? 0), 2);
                    if (str_starts_with($code, 'REFILL') || $code === 'PREM-5L' || abs($size - 5) < 0.011) {
                        return false;
                    }

                    return true;
                })
                ->values();

            $custom = $producedBySku->first(fn ($row) => strtoupper((string) $row['sku_code']) === 'PREM-CUSTOM-0.5L');
            if ($custom) {
                $producedBySku = $producedBySku
                    ->reject(fn ($row) => strtoupper((string) $row['sku_code']) === 'PREM-CUSTOM-0.5L')
                    ->map(function ($row) use ($custom) {
                        if (strtoupper((string) $row['sku_code']) === 'PREM-0.5L') {
                            $row['total_bales'] += (int) $custom['total_bales'];
                            $row['batch_count'] += (int) $custom['batch_count'];
                        }

                        return $row;
                    })
                    ->values();
            }

            $producedBySku = $producedBySku->sortByDesc('total_bales')->values();

            $producedBySize = $producedBySku
                ->groupBy(function ($row) {
                    $size = round((float) ($row['size_liters'] ?? 0), 2);
                    if (abs($size - (int) $size) < 0.011) {
                        return ((int) $size).'L';
                    }

                    return rtrim(rtrim(number_format($size, 2, '.', ''), '0'), '.').'L';
                })
                ->map(fn ($rows, $size) => [
                    'size' => $size,
                    'total_bales' => (int) $rows->sum('total_bales'),
                    'sku_count' => $rows->count(),
                ])
                ->sortBy(fn ($row) => (float) $row['size'])
                ->values();

            return response()->json([
                'success' => true,
                'data' => $days,
                'unsold' => collect(app(\App\Services\FinishedGoodsService::class)->balances())
                    ->reject(function ($row) {
                        $code = strtoupper((string) ($row['sku_code'] ?? ''));
                        return $code === 'PREM-5L' || str_starts_with($code, 'REFILL');
                    })
                    ->values(),
                'produced_totals' => [
                    'by_sku' => $producedBySku,
                    'by_size' => $producedBySize,
                    'grand_total_bales' => (int) $producedBySku->sum('total_bales'),
                    'sku_count' => $producedBySku->count(),
                    'batch_count' => (int) $producedBySku->sum('batch_count'),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve daily production',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Display the specified batch
     */
    public function show($id)
    {
        try {
            $batch = Batch::with(['sku', 'openedBy', 'closedBy'])
                ->whereNull('deleted_at')
                ->findOrFail($id);

            return response()->json([
                'success' => true,
                'data' => [
                    'batch' => $batch
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Batch not found',
                'error' => $e->getMessage()
            ], 404);
        }
    }

    /**
     * Update the specified batch
     */
    public function update(Request $request, $id)
    {
        try {
            $batch = Batch::whereNull('deleted_at')->findOrFail($id);

            // Admin sets the bales on a closed batch. Finished stock and
            // the materials for that batch move by the difference.
            if ($request->exists('bales')) {
                $user = Auth::user();
                if (! $user || (! $user->isDirector() && $user->accessTier() !== 'director')) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Only an admin can change production quantities.',
                    ], 403);
                }
                $baleCheck = Validator::make($request->all(), [
                    'bales' => 'required|integer|min:0',
                ]);
                if ($baleCheck->fails()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Enter a whole number of bales, 0 or more.',
                        'errors' => $baleCheck->errors(),
                    ], 422);
                }

                try {
                    DB::beginTransaction();
                    app(PackagingRunController::class)->setBatchBales($batch, (int) $request->bales);
                    DB::commit();
                } catch (\Throwable $e) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => $e->getMessage() ?: 'Failed to update production',
                    ], 422);
                }

                $batch->refresh()->load(['sku', 'openedBy', 'closedBy']);

                return response()->json([
                    'success' => true,
                    'message' => 'Production updated. Finished stock and materials moved with it.',
                    'data' => ['batch' => $batch],
                ]);
            }

            $validator = Validator::make($request->all(), [
                'planned_qty' => 'nullable|integer|min:1',
                'expiry_date' => 'nullable|date|after:manufacture_date',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            // Only allow updates if batch is still open
            if ($batch->status !== 'open') {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot update batch that is not in open status'
                ], 422);
            }

            $batch->update([
                'planned_qty' => $request->planned_qty ?? $batch->planned_qty,
                'expiry_date' => $request->expiry_date ?? $batch->expiry_date,
                'updated_by' => Auth::id(),
            ]);

            $batch->load(['sku', 'openedBy', 'closedBy']);

            return response()->json([
                'success' => true,
                'message' => 'Batch updated successfully',
                'data' => [
                    'batch' => $batch
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update batch',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Remove the specified batch
     */
    public function destroy($id)
    {
        try {
            $user = Auth::user();
            if (! $user || (! $user->isDirector() && $user->accessTier() !== 'director')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only an admin can delete production records.',
                ], 403);
            }

            $batch = Batch::whereNull('deleted_at')->findOrFail($id);

            DB::beginTransaction();
            app(PackagingRunController::class)->reverseAndDeleteForBatch($batch);
            $batch->update(['updated_by' => Auth::id()]);
            $batch->delete();
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Batch deleted successfully'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => $e->getMessage() ?: 'Failed to delete batch',
                'error' => $e->getMessage()
            ], 422);
        }
    }

    /** Soft-deleted production batches (director trash / undo). */
    public function trashed(Request $request)
    {
        $tier = $request->user()?->role?->access_tier;
        if ($tier !== 'director' && $request->user()?->role?->code !== 'ADMIN') {
            return response()->json(['success' => false, 'message' => 'Only a Director can view deleted batches.'], 403);
        }

        $rows = Batch::withTrashed()
            ->whereNotNull('deleted_at')
            ->with(['sku', 'openedBy'])
            ->orderByDesc('deleted_at')
            ->limit(50)
            ->get();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    /** Restore a soft-deleted production batch. */
    public function restore(Request $request, $id)
    {
        $tier = $request->user()?->role?->access_tier;
        if ($tier !== 'director' && $request->user()?->role?->code !== 'ADMIN') {
            return response()->json(['success' => false, 'message' => 'Only a Director can restore a deleted batch.'], 403);
        }

        $batch = Batch::withTrashed()->find($id);
        if (! $batch || ! $batch->trashed()) {
            return response()->json(['success' => false, 'message' => 'Deleted batch not found'], 404);
        }

        try {
            DB::beginTransaction();
            $batch->restore();
            PackagingRun::onlyTrashed()->where('batch_id', $batch->id)->get()->each->restore();
            $batch->update(['updated_by' => Auth::id()]);
            app(PackagingRunController::class)->repostBatch($batch);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json(['success' => false, 'message' => $e->getMessage() ?: 'Failed to restore batch'], 422);
        }
        $batch->load(['sku', 'openedBy', 'closedBy']);

        return response()->json([
            'success' => true,
            'message' => 'Batch restored.',
            'data' => $batch,
        ]);
    }

    /**
     * Update batch status
     */
    public function updateStatus(Request $request, $id)
    {
        try {
            $batch = Batch::whereNull('deleted_at')->findOrFail($id);

            $validator = Validator::make($request->all(), [
                'status' => 'required|in:open,in_progress,closed',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $newStatus = $request->status;
            $currentStatus = $batch->status;

            // Validate status transitions
            if (!$this->isValidStatusTransition($currentStatus, $newStatus)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid status transition from ' . $currentStatus . ' to ' . $newStatus
                ], 422);
            }

            $updateData = [
                'status' => $newStatus,
                'updated_by' => Auth::id(),
            ];

            // Set closed_by when closing batch
            if ($newStatus === 'closed') {
                $updateData['closed_by'] = Auth::id();
            }

            $batch->update($updateData);

            $batch->load(['sku', 'openedBy', 'closedBy']);

            return response()->json([
                'success' => true,
                'message' => 'Batch status updated successfully',
                'data' => [
                    'batch' => $batch
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update batch status',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get batch statistics
     */
    public function statistics(Request $request)
    {
        try {
            $dateFrom = $request->get('date_from', now()->subDays(30)->toDateString());
            $dateTo = $request->get('date_to', now()->toDateString());

            $stats = Batch::whereNull('deleted_at')
                ->whereBetween('manufacture_date', [$dateFrom, $dateTo])
                ->selectRaw('
                    COUNT(*) as total_batches,
                    COUNT(CASE WHEN status = "open" THEN 1 END) as open_batches,
                    COUNT(CASE WHEN status = "in_progress" THEN 1 END) as in_progress_batches,
                    COUNT(CASE WHEN status = "closed" THEN 1 END) as closed_batches,
                    SUM(planned_qty) as total_planned_qty,
                    SUM(CASE WHEN status = "closed" THEN planned_qty ELSE 0 END) as completed_qty
                ')
                ->first();

            $efficiencyRate = $stats->total_planned_qty > 0 
                ? round(($stats->completed_qty / $stats->total_planned_qty) * 100, 2) 
                : 0;

            return response()->json([
                'success' => true,
                'data' => [
                    'period' => [
                        'from' => $dateFrom,
                        'to' => $dateTo
                    ],
                    'statistics' => [
                        'total_batches' => $stats->total_batches,
                        'open_batches' => $stats->open_batches,
                        'in_progress_batches' => $stats->in_progress_batches,
                        'closed_batches' => $stats->closed_batches,
                        'total_planned_qty' => $stats->total_planned_qty,
                        'completed_qty' => $stats->completed_qty,
                        'efficiency_rate' => $efficiencyRate,
                    ]
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve statistics',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get batches by SKU
     */
    public function bySku(Request $request, $skuId)
    {
        try {
            $query = Batch::with(['sku', 'openedBy', 'closedBy'])
                ->where('sku_id', $skuId)
                ->whereNull('deleted_at');

            // Apply filters
            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            if ($request->filled('date_from')) {
                $query->whereDate('manufacture_date', '>=', $request->date_from);
            }

            if ($request->filled('date_to')) {
                $query->whereDate('manufacture_date', '<=', $request->date_to);
            }

            // Apply sorting
            $sortBy = $request->get('sort_by', 'manufacture_date');
            $sortOrder = $request->get('sort_order', 'desc');
            $query->orderBy($sortBy, $sortOrder);

            // Pagination
            $perPage = $request->get('limit', 15);
            $batches = $query->paginate($perPage);

            return response()->json([
                'success' => true,
                'data' => [
                    'batches' => $batches->items(),
                    'pagination' => [
                        'current_page' => $batches->currentPage(),
                        'per_page' => $batches->perPage(),
                        'total' => $batches->total(),
                        'last_page' => $batches->lastPage(),
                    ]
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to retrieve batches for SKU',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Generate unique batch code.
     * Soft-deleted batches still hold uk_batches_code, so sequence must
     * consider withTrashed() and the highest existing suffix — not only
     * the live row count.
     */
    private function generateBatchCode($skuId, $manufactureDate, int $extra = 0)
    {
        $sku = Sku::find($skuId);
        $skuCode = $sku ? $sku->code : 'SKU';
        $date = date('Ymd', strtotime($manufactureDate));
        $prefix = "BATCH-{$skuCode}-{$date}-";

        $maxSeq = 0;
        // Soft-deleted rows still own uk_batches_code — must include them.
        $codes = Batch::withTrashed()
            ->where(function ($q) use ($skuId, $manufactureDate, $prefix) {
                $q->where(function ($q2) use ($skuId, $manufactureDate) {
                    $q2->where('sku_id', $skuId)
                        ->whereDate('manufacture_date', $manufactureDate);
                })->orWhere('code', 'like', $prefix . '%');
            })
            ->pluck('code');

        foreach ($codes as $code) {
            if (! is_string($code) || ! str_starts_with($code, $prefix)) {
                continue;
            }
            $suffix = substr($code, strlen($prefix));
            if (ctype_digit($suffix)) {
                $maxSeq = max($maxSeq, (int) $suffix);
            }
        }

        $sequence = str_pad($maxSeq + 1 + max(0, $extra), 3, '0', STR_PAD_LEFT);

        return $prefix . $sequence;
    }

    /**
     * Validate status transitions
     */
    private function isValidStatusTransition($currentStatus, $newStatus)
    {
        $validTransitions = [
            'open' => ['in_progress', 'closed'],
            'in_progress' => ['closed'],
            'closed' => [], // Cannot transition from closed
        ];

        return in_array($newStatus, $validTransitions[$currentStatus] ?? []);
    }
}
