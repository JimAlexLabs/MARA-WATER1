<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\WaterTestController;
use App\Http\Controllers\Api\BatchController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\PriceListController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\PackagingRunController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\VehicleController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\PayrollController;
use App\Http\Controllers\Api\ProductionWageController;
use App\Http\Controllers\Api\StaffLoanController;
use App\Http\Controllers\Api\SalaryTemplateController;
use App\Http\Controllers\Api\RefillTallyController;
use App\Http\Controllers\Api\ReportsController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\FileUploadController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\IssueController;
use App\Http\Controllers\Api\MaterialBatchController;
use App\Http\Controllers\Api\LocationController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\DriverTripController;
use App\Http\Controllers\Api\DiscrepancyController;
use App\Http\Controllers\Api\FuelLogController;
use App\Http\Controllers\Api\MaterialController;
use App\Http\Controllers\Api\BomController;
use App\Http\Controllers\Api\SkuController;
use App\Http\Controllers\Api\ChartOfAccountController;
use App\Http\Controllers\Api\PettyCashController;
use App\Http\Controllers\Api\DebtorLedgerController;
use App\Http\Controllers\Api\DebtTicketController;
use App\Http\Controllers\Api\CopController;
use App\Http\Controllers\Api\SupplierLedgerController;
use App\Http\Controllers\Api\CostingController;
use App\Http\Controllers\Api\FinanceController;
use App\Http\Controllers\Api\HrSecureController;
use App\Http\Controllers\Api\WarehouseAuditController;
use App\Http\Controllers\Api\EquipmentController;
use App\Http\Controllers\Api\OperationsOverviewController;
use App\Http\Controllers\Api\CompetitorPriceController;
use App\Http\Controllers\Api\VehicleRepairController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\ReceiptController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// Public routes
Route::prefix('v1')->group(function () {
    // Authentication routes
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');
    Route::get('/auth/me', [AuthController::class, 'me'])->middleware('auth:sanctum');
    Route::get('/auth/profile', [AuthController::class, 'me'])->middleware('auth:sanctum');
    Route::match(['put', 'patch'], '/auth/profile', [AuthController::class, 'updateProfile'])->middleware('auth:sanctum');
    Route::post('/auth/refresh', [AuthController::class, 'refresh'])->middleware('auth:sanctum');
    Route::get('/auth/sessions', [AuthController::class, 'activeSessions'])->middleware(['auth:sanctum', 'tier:director']);

    // Safaricom / AfriGig callbacks — no MARA login. Signature / CheckoutRequestID verified in controller.
    Route::post('/payments/daraja/callback', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'darajaCallback']);
    Route::post('/payments/daraja/c2b', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'c2b']);
    Route::post('/payments/daraja/c2b/validate', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'c2bValidate']);
    Route::post('/payments/webhook', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'webhook']);

    // Protected routes
    Route::middleware('auth:sanctum')->group(function () {
        // Dashboard health check -- harmless, no business data, open to
        // any authenticated tier.
        Route::get('/dashboard/health', [DashboardController::class, 'health']);

        // Round 2 Phase 11: every route below now carries a real,
        // server-side access_tier check (EnsureAccessTier / 'tier:...'
        // middleware) -- "not just hiding UI elements client-side, a
        // hidden button is not real security." Manager here means the
        // spec's "Manager / Accountant / Financier" bucket, which in
        // this app's existing role catalog is every job-title role
        // except Director and Driver (QA, RIC, BP, SMM, SO, FO, STK,
        // AUD -- see the access_tier migration).

        // The full company dashboard/analytics/search surface financial,
        // debtor, and staff detail -- Manager/Director only. Drivers get
        // their own dedicated summary instead (see /driver below);
        // Investors get their own deliberately limited one (/investor).
        Route::middleware('tier:manager,director')->group(function () {
            Route::get('/dashboard/overview', [DashboardController::class, 'overview']);
            Route::get('/analytics/overview', [AnalyticsController::class, 'overview']);
            Route::get('/search', [SearchController::class, 'index']);
        });

        // Round 2 Phase 11: Investor's own deliberately limited, read-
        // only summary -- explicitly not line-level detail (no
        // individual salaries, debtor names, or petty cash lines).
        Route::middleware('tier:investor,director')->group(function () {
            Route::get('/investor/summary', [\App\Http\Controllers\Api\InvestorController::class, 'summary']);
            Route::get('/investor/operations-overview', [OperationsOverviewController::class, 'investorOverview']);
            Route::get('/investor/pricing-overview', [\App\Http\Controllers\Api\InvestorController::class, 'pricingOverview']);
        });

        // Director supply-chain Operations Overview + template Excel pack.
        Route::middleware('tier:director')->prefix('operations')->group(function () {
            Route::get('/overview', [OperationsOverviewController::class, 'overview']);
            Route::get('/skus', [OperationsOverviewController::class, 'listSkus']);
            Route::post('/conversions', [OperationsOverviewController::class, 'upsertConversion']);
            Route::get('/exports/inventory-control', [OperationsOverviewController::class, 'exportInventoryControl']);
            Route::get('/exports/raw-materials', [OperationsOverviewController::class, 'exportRawMaterials']);
            Route::get('/exports/warehouse-stock', [OperationsOverviewController::class, 'exportWarehouseStock']);
            Route::get('/exports/refills', [OperationsOverviewController::class, 'exportRefills']);
            Route::get('/exports/driver-worksheet', [OperationsOverviewController::class, 'exportDriverWorksheet']);
            Route::get('/exports/sales-control', [OperationsOverviewController::class, 'exportSalesControl']);

            // Editable Premium restart / what-if plan (Director daily ops foresight).
            Route::get('/restart-plan', [\App\Http\Controllers\Api\DirectorRestartPlanController::class, 'show']);
            Route::put('/restart-plan', [\App\Http\Controllers\Api\DirectorRestartPlanController::class, 'update']);
            Route::post('/restart-plan/reset', [\App\Http\Controllers\Api\DirectorRestartPlanController::class, 'reset']);

            // MARA WATER Hypothesis Model (Assumptions / Cost Build / SKU Margins / Trip P&L /
            // Profit Split / Funding & Startup) — application prices, admin-only.
            Route::get('/accounts/export', [\App\Http\Controllers\Api\OperationsModelController::class, 'exportAccounts']);
            Route::get('/transaction-logs', [\App\Http\Controllers\Api\OperationsModelController::class, 'transactionLogs']);
            Route::get('/transaction-logs/export', [\App\Http\Controllers\Api\OperationsModelController::class, 'exportTransactionLogs']);
            Route::get('/transaction-logs/paybill.pdf', [\App\Http\Controllers\Api\OperationsModelController::class, 'exportPaybillPdf']);
            Route::get('/transaction-logs/expenses.pdf', [\App\Http\Controllers\Api\OperationsModelController::class, 'exportExpensesPdf']);
            Route::get('/transaction-logs/full.pdf', [\App\Http\Controllers\Api\OperationsModelController::class, 'exportMoneyTrailPdf']);
            Route::post('/accounts/entries', [\App\Http\Controllers\Api\OperationsModelController::class, 'storeLedgerEntry']);
            Route::delete('/accounts/entries/{id}', [\App\Http\Controllers\Api\OperationsModelController::class, 'destroyLedgerEntry']);
            Route::get('/accounts', [\App\Http\Controllers\Api\OperationsModelController::class, 'accounts']);
            Route::get('/model', [\App\Http\Controllers\Api\OperationsModelController::class, 'show']);
            Route::put('/model', [\App\Http\Controllers\Api\OperationsModelController::class, 'update']);
            Route::post('/model/reset', [\App\Http\Controllers\Api\OperationsModelController::class, 'reset']);
            Route::get('/model/export', [\App\Http\Controllers\Api\OperationsModelController::class, 'export']);

            // Reorder alerts + auto-advice + bottle-trip cash trigger, and the supply orders ledger.
            Route::get('/advisor', [\App\Http\Controllers\Api\OperationsModelController::class, 'advisor']);
            Route::get('/supply-orders', [\App\Http\Controllers\Api\SupplyOrderController::class, 'index']);
            Route::post('/supply-orders', [\App\Http\Controllers\Api\SupplyOrderController::class, 'store']);
            Route::patch('/supply-orders/{id}', [\App\Http\Controllers\Api\SupplyOrderController::class, 'update']);
            Route::delete('/supply-orders/{id}', [\App\Http\Controllers\Api\SupplyOrderController::class, 'destroy']);
        });

        Route::middleware('tier:driver,manager,director')->prefix('payments')->group(function () {
            Route::get('/meta', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'meta']);
            Route::post('/stk', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'stk'])->middleware('throttle:8,1');
            Route::get('/paybill', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'paybill']);
            Route::get('/paybill/watches', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'watches']);
            Route::post('/paybill/watch', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'watch'])->middleware('throttle:20,1');
            Route::post('/verify-receipt', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'verifyReceipt'])->middleware('throttle:20,1');
            Route::post('/{id}/claim', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'claim']);
            Route::get('/{id}/status', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'status']);
            Route::post('/{id}/recheck', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'recheck']);
            Route::post('/{id}/cash', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'cash']);
        });

        Route::middleware('tier:manager,director')->prefix('payments')->group(function () {
            Route::get('/export', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'export']);
            Route::get('/unmatched', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'unmatched']);
            Route::get('/', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'index']);
            Route::post('/paybill/log', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'logPaybill']);
            Route::post('/{id}/retry', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'retry']);
            Route::post('/{id}/assign', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'assign']);
            Route::post('/unmatched/{id}/assign', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'assign']);
        });

        Route::middleware('tier:director')->prefix('payments')->group(function () {
            Route::post('/paybill/register-urls', [\App\Http\Controllers\Api\MpesaPaymentController::class, 'registerC2bUrls']);
        });

        // Round 2 Phase 11: a driver's own dashboard -- their own trip
        // history and stats only (DriverTripController enforces the
        // "own trips only" scoping itself once tier=driver).
        Route::middleware('tier:driver,manager,director')->group(function () {
            Route::get('/driver/summary', [\App\Http\Controllers\Api\DriverSummaryController::class, 'summary']);
            // Round 3 Phase 4: a driver/salesperson's own analytics.
            Route::get('/driver/analytics', [\App\Http\Controllers\Api\DriverSummaryController::class, 'analytics']);
            // Round 3 Phase 12: "Invoices"/"Debtors Ledger" scoped to
            // their own sales -- Petty Cash and Costing & P&L are
            // deliberately NOT exposed here at all (spec default: a
            // driver-tier user doesn't see either).
            Route::get('/driver/sales', [\App\Http\Controllers\Api\DriverSummaryController::class, 'mySales']);
            // Ops brief §2.5: customer base + ops KPIs for driver/sales exec.
            Route::get('/driver/customers', [\App\Http\Controllers\Api\DriverSummaryController::class, 'myCustomers']);
            Route::get('/driver/customers/{id}', [\App\Http\Controllers\Api\DriverSummaryController::class, 'customerDetail']);
            Route::get('/driver/ops-kpis', [\App\Http\Controllers\Api\DriverSummaryController::class, 'opsKpis']);
            Route::get('/driver/employment-letter', [\App\Http\Controllers\Api\EmploymentLetterController::class, 'show']);
        });

        // Round 2 Phase 11: a plain staff directory (name/role/department,
        // sensitive fields already redacted in-controller for non-
        // directors) -- Manager needs this to pick a driver/officer on the
        // Fleet trip form and staff on the HR page, not just Director.
        // Registered before the Director-only /users/{id} wildcard below --
        // Laravel matches routes in registration order, so /users/roles
        // and /users/departments have to come first or they'd match
        // /users/{id} (with id="roles") instead, under the wrong middleware.
        // Round 5B Phase 6: ALL employee record access is Director-only
        // (list/show/statistics as well as mutate). Manager keeps
        // Attendance via /hr/attendance — not raw employee records.
        Route::middleware('tier:manager,director')->prefix('users')->group(function () {
            Route::get('/roles', [UserController::class, 'roles']);
            Route::get('/departments', [UserController::class, 'departments']);
        });

        // System settings -- Director only, per the spec's own suggested
        // default (flagged in the Phase 11 report if Manager should get
        // this too).
        // Managers need effective UI locks without full settings access.
        Route::middleware('tier:manager,director')->group(function () {
            Route::get('/settings/ui-locks', [SettingsController::class, 'uiLocks']);
        });

        Route::middleware('tier:director')->group(function () {
            Route::get('/settings', [SettingsController::class, 'index']);
            Route::put('/settings', [SettingsController::class, 'update']);

            // Admin: backups + danger-zone reset. AdminController already
            // checks isDirector() itself (Phase 1) -- the middleware here
            // is just the same declarative gate every other route now
            // has, not a replacement for that check.
            Route::prefix('admin')->group(function () {
                Route::get('/danger-zone/tables', [AdminController::class, 'tableGroups']);
                Route::get('/backups', [AdminController::class, 'listBackups']);
                Route::post('/backups', [AdminController::class, 'createBackup']);
                Route::get('/backups/{id}/download', [AdminController::class, 'downloadBackup']);
                Route::post('/backups/{id}/restore', [AdminController::class, 'restoreBackup']);
                Route::post('/reset', [AdminController::class, 'resetAllData']);
                Route::get('/reset-logs', [AdminController::class, 'listResetLogs']);
                Route::get('/deletion-logs', [AdminController::class, 'listDeletionLogs']);
            });

            // Users routes -- user management, role assignment, salary/
            // bank detail editing, deletion, and password resets are
            // explicitly Director-only in the spec. Round 5B Phase 6
            // also moves list/show/statistics here (Manager must not
            // reach raw employee records).
            Route::prefix('users')->group(function () {
                Route::get('/', [UserController::class, 'index']);
                Route::get('/statistics', [UserController::class, 'statistics']);
                Route::post('/', [UserController::class, 'store']);
                Route::post('/bulk', [UserController::class, 'bulkStore']);
                Route::get('/{id}', [UserController::class, 'show']);
                Route::put('/{id}', [UserController::class, 'update']);
                Route::delete('/{id}', [UserController::class, 'destroy']);
                Route::post('/{id}/change-password', [UserController::class, 'changePassword']);
                Route::post('/{id}/admin-reset-password', [UserController::class, 'adminResetPassword']);
                Route::put('/{id}/status', [UserController::class, 'updateStatus']);
            });
        });

        // QA routes -- Manager/Director operational access.
        Route::middleware('tier:manager,director')->prefix('qa')->group(function () {
            // Fixed-segment routes (statistics, etc.) must be registered
            // before /{id} wildcards of the same length, or e.g.
            // "GET /water-tests/statistics" matches show('statistics')
            // and 404s looking for a water test literally named that.
            Route::get('/water-tests/statistics', [WaterTestController::class, 'statistics']);
            Route::get('/water-tests', [WaterTestController::class, 'index']);
            Route::post('/water-tests', [WaterTestController::class, 'store']);
            Route::get('/water-tests/{id}', [WaterTestController::class, 'show']);
            Route::put('/water-tests/{id}', [WaterTestController::class, 'update']);
            Route::delete('/water-tests/{id}', [WaterTestController::class, 'destroy']);
            Route::post('/water-tests/{id}/verify', [WaterTestController::class, 'verify']);

            Route::get('/batches/statistics', [BatchController::class, 'statistics']);
            Route::get('/batches/daily', [BatchController::class, 'daily']);
            Route::get('/batches/sku/{skuId}', [BatchController::class, 'bySku']);
            Route::get('/batches/trashed', [BatchController::class, 'trashed']);
            Route::get('/batches', [BatchController::class, 'index']);
            Route::post('/batches', [BatchController::class, 'store']);
            Route::post('/batches/{id}/restore', [BatchController::class, 'restore']);
            Route::get('/batches/{id}', [BatchController::class, 'show']);
            Route::put('/batches/{id}', [BatchController::class, 'update']);
            Route::delete('/batches/{id}', [BatchController::class, 'destroy']);
            Route::put('/batches/{id}/status', [BatchController::class, 'updateStatus']);

            // Warehouse & Equipment Audit (Phase 10).
            Route::get('/audit/packaging', [WarehouseAuditController::class, 'packagingWatch']);
            Route::get('/audit/stationery', [WarehouseAuditController::class, 'stationeryWatch']);
            Route::get('/audit/chemicals', [WarehouseAuditController::class, 'chemicalsWatch']);
            Route::get('/audit/ppe', [WarehouseAuditController::class, 'ppeWatch']);
            Route::get('/audit/equipment', [WarehouseAuditController::class, 'equipmentStatus']);
            Route::get('/audit/test-equipment', [WarehouseAuditController::class, 'testEquipmentStatus']);
            Route::get('/audit/critical-gaps', [WarehouseAuditController::class, 'criticalGaps']);
            Route::get('/audit/receipts', [WarehouseAuditController::class, 'receiptQuality']);

            Route::get('/equipment', [EquipmentController::class, 'index']);
            Route::post('/equipment', [EquipmentController::class, 'store']);
            Route::put('/equipment/{id}', [EquipmentController::class, 'update']);
            Route::delete('/equipment/{id}', [EquipmentController::class, 'destroy']);
        });

        // Production routes -- Manager/Director operational access.
        Route::middleware('tier:manager,director')->prefix('production')->group(function () {
            // Ops brief §4: daily production rollup (date list + date drill-down).
            Route::get('/daily', [BatchController::class, 'daily']);
            // Packaging runway: labels/caps/seals/bailing/bottles → bales left + alerts.
            Route::get('/capacity', [BatchController::class, 'capacity']);
            Route::get('/refills', [RefillTallyController::class, 'index']);
            Route::post('/refills', [RefillTallyController::class, 'store']);
            Route::delete('/refills/{id}', [RefillTallyController::class, 'destroy']);

            Route::get('/packaging-runs/statistics', [PackagingRunController::class, 'statistics']);
            Route::get('/packaging-runs/batch/{batchId}', [PackagingRunController::class, 'byBatch']);
            Route::get('/packaging-runs/trashed', [PackagingRunController::class, 'trashed']);
            Route::get('/packaging-runs', [PackagingRunController::class, 'index']);
            Route::post('/packaging-runs', [PackagingRunController::class, 'store']);
            Route::post('/packaging-runs/{id}/restore', [PackagingRunController::class, 'restore']);
            Route::get('/packaging-runs/{id}', [PackagingRunController::class, 'show']);
            Route::put('/packaging-runs/{id}', [PackagingRunController::class, 'update']);
            Route::delete('/packaging-runs/{id}', [PackagingRunController::class, 'destroy']);
            Route::post('/packaging-runs/{id}/complete', [PackagingRunController::class, 'complete']);

            // SKU catalog (Phase 8) -- fixed segments before /{id}.
            Route::get('/skus', [SkuController::class, 'index']);
            Route::post('/skus', [SkuController::class, 'store']);
            Route::put('/skus/{id}', [SkuController::class, 'update']);

            // Raw materials (Phase 8) -- fixed segments before /{id}.
            Route::get('/materials', [MaterialController::class, 'index']);
            Route::post('/materials', [MaterialController::class, 'store']);
            Route::get('/materials/{id}', [MaterialController::class, 'show']);
            Route::put('/materials/{id}', [MaterialController::class, 'update']);
            Route::delete('/materials/{id}', [MaterialController::class, 'destroy']);

            // Bill of materials (Phase 8) -- what production auto-deducts.
            Route::get('/bom', [BomController::class, 'index']);
            Route::post('/bom', [BomController::class, 'store']);
            Route::put('/bom/{id}', [BomController::class, 'update']);
            Route::delete('/bom/{id}', [BomController::class, 'destroy']);
        });

        // Inventory routes -- Manager/Director operational access.
        Route::middleware('tier:manager,director')->prefix('inventory')->group(function () {
            Route::get('/warehouses', [InventoryController::class, 'warehouses']);
            Route::get('/stock-items', [InventoryController::class, 'stockItems']);
            Route::get('/stock-moves', [InventoryController::class, 'stockMoves']);
            Route::post('/stock-moves', [InventoryController::class, 'createStockMove']);
            Route::get('/corrections', [InventoryController::class, 'corrections']);
            Route::post('/corrections/{id}/approve', [InventoryController::class, 'approveCorrection']);
            Route::post('/corrections/{id}/reject', [InventoryController::class, 'rejectCorrection']);
            Route::get('/statistics', [InventoryController::class, 'statistics']);
            Route::get('/warehouse/{warehouseId}/stock', [InventoryController::class, 'stockByWarehouse']);
            Route::get('/low-stock', [InventoryController::class, 'lowStock']);

            // Phase 8 reports -- live views recreating the old Excel sheets.
            Route::get('/stock-card', [InventoryController::class, 'stockCard']);
            // Round 3 Phase 9: exact-format export.
            Route::get('/stock-reconciliation-export', [InventoryController::class, 'stockReconciliationExport']);
            Route::get('/reconciliation', [InventoryController::class, 'reconciliation']);
            Route::get('/materials-usage', [InventoryController::class, 'materialsUsage']);
            Route::get('/refills', [InventoryController::class, 'refills']);

            // Round 3 Phase 10: material purchase batches (traceability --
            // see MaterialBatchController docblock).
            Route::get('/material-batches', [MaterialBatchController::class, 'index']);
            Route::post('/material-batches', [MaterialBatchController::class, 'store']);
            Route::post('/material-batches/{id}/quality', [MaterialBatchController::class, 'completeQuality']);

            // Round 5B Phase 3: scheduled/on-demand reconciliation reports
            Route::get('/reconciliation-reports', [InventoryController::class, 'listReconciliationReports']);
            Route::post('/reconciliation-reports', [InventoryController::class, 'createReconciliationReport']);
            Route::get('/reconciliation-reports/{id}/download', [InventoryController::class, 'downloadReconciliationReport']);

            // Round 5B seam for Discrepancies (Claude Code): stable inventory/production figures
            Route::get('/figures', [InventoryController::class, 'figures']);
        });

        // Sales routes -- Manager/Director operational access.
        Route::middleware('tier:manager,director')->prefix('sales')->group(function () {
            Route::get('/orders/statistics', [OrderController::class, 'statistics']);
            Route::get('/orders/customer/{customerId}', [OrderController::class, 'byCustomer']);
            Route::get('/orders/trashed', [OrderController::class, 'trashed']);
            Route::post('/orders/log-sale', [OrderController::class, 'logSale']);
            Route::get('/orders', [OrderController::class, 'index']);
            Route::get('/field-sales', [OrderController::class, 'fieldSales']);
            Route::post('/orders', [OrderController::class, 'store']);
            Route::post('/orders/{id}/restore', [OrderController::class, 'restore']);
            Route::get('/orders/{id}', [OrderController::class, 'show']);
            Route::put('/orders/{id}', [OrderController::class, 'update']);
            Route::delete('/orders/{id}', [OrderController::class, 'destroy']);
            Route::post('/field-sales/{id}/restore', [OrderController::class, 'restoreFieldSale']);
            Route::put('/field-sales/{id}', [OrderController::class, 'updateFieldSale']);
            Route::delete('/field-sales/{id}', [OrderController::class, 'destroyFieldSale']);
            Route::put('/orders/{id}/status', [OrderController::class, 'updateStatus']);

            // Reference lists the Log-a-Sale form reads from. Fixed
            // segments before /{id}, same reason as everywhere else here.
            // ('/prices/current' itself now lives in the driver-accessible
            // /sales group above -- see Round 5A Phase 5's comment there.)
            Route::get('/price-lists', [PriceListController::class, 'index']);
            Route::get('/price-lists/{id}/items', [PriceListController::class, 'items']);
            Route::get('/price-lists/{id}/export', [PriceListController::class, 'export']);
            Route::put('/price-lists/{id}/items/{skuId}', [PriceListController::class, 'upsertItem']);

            // Ops brief §5: competitive comparison (named competitors × SKU).
            Route::get('/competitive/companies', [CompetitorPriceController::class, 'companies']);
            Route::get('/competitive/matrix', [CompetitorPriceController::class, 'matrix']);
            Route::get('/competitive/export', [CompetitorPriceController::class, 'export']);
            Route::put('/competitive/prices', [CompetitorPriceController::class, 'upsert']);

            Route::get('/customers/statistics', [CustomerController::class, 'statistics']);
            Route::get('/customers/route/{routeId}', [CustomerController::class, 'byRoute']);
            Route::get('/customers/trashed', [CustomerController::class, 'trashed']);
            Route::post('/customers/bulk-assign-route', [CustomerController::class, 'bulkAssignRoute']);
            Route::get('/customers', [CustomerController::class, 'index']);
        });

        // Round 3 Phase 3: a driver logging a trip sale needs to search
        // for/add a customer too ("typing a name/phone searches existing
        // customers first, with add new customer as a fallback") -- this
        // also fixes a real pre-existing bug where DriverPage's customer
        // picker called the Manager/Director-only /sales/customers index
        // and silently degraded to an empty list for every driver.
        // Registered before the Manager/Director-only /customers/{id}
        // wildcard below, same route-registration-order reasoning as
        // every other fixed-segment-before-wildcard fix in this file --
        // /customers/search would otherwise match /customers/{id} with
        // id="search" first.
        Route::middleware('tier:driver,manager,director')->prefix('sales')->group(function () {
            Route::get('/customers/search', [CustomerController::class, 'search']);
            Route::post('/customers', [CustomerController::class, 'store']);
            // Round 5A Phase 5: moved here (not duplicated) from the
            // manager/director-only /sales group below -- Log a Sale is
            // filled in by driver-tier accounts, and a duplicate route at
            // the same URI would never be reached anyway since Laravel
            // matches in registration order and the stricter group is
            // registered first.
            Route::get('/prices/current', [PriceListController::class, 'currentPrice']);
            // Driver-accessible receipt for their own trip sale.
            Route::get('/receipts/driver-trip-sale/{id}', [ReceiptController::class, 'driverTripSale']);
        });

        Route::middleware('tier:manager,director')->prefix('sales')->group(function () {
            Route::post('/customers/{id}/restore', [CustomerController::class, 'restore']);
            Route::get('/customers/{id}', [CustomerController::class, 'show']);
            Route::get('/customers/{id}/purchase-history', [CustomerController::class, 'purchaseHistory']);
            Route::put('/customers/{id}', [CustomerController::class, 'update']);
            Route::delete('/customers/{id}', [CustomerController::class, 'destroy']);
            // Round 5A Phase 5: the counter/warehouse-sale (Order)
            // equivalent of the driver-accessible receipt route above.
            Route::get('/receipts/order/{id}', [ReceiptController::class, 'order']);
        });

        // Finance routes -- Manager/Director operational access (Petty
        // Cash, Debtors -- explicitly Manager's per the spec).
        Route::middleware('tier:manager,director')->prefix('finance')->group(function () {
            Route::get('/invoices/statistics', [InvoiceController::class, 'statistics']);
            Route::get('/invoices/customer/{customerId}', [InvoiceController::class, 'byCustomer']);
            Route::get('/invoices/overdue', [InvoiceController::class, 'overdue']);
            Route::get('/invoices', [InvoiceController::class, 'index']);
            Route::post('/invoices', [InvoiceController::class, 'store']);
            Route::get('/invoices/{id}', [InvoiceController::class, 'show']);
            Route::put('/invoices/{id}', [InvoiceController::class, 'update']);
            Route::delete('/invoices/{id}', [InvoiceController::class, 'destroy']);
            Route::post('/invoices/{id}/send', [InvoiceController::class, 'send']);
            Route::post('/invoices/{id}/mark-paid', [InvoiceController::class, 'markAsPaid']);

            // Chart of Accounts (Phase 9) -- reference table petty cash codes against.
            Route::get('/accounts', [ChartOfAccountController::class, 'index']);
            Route::post('/accounts', [ChartOfAccountController::class, 'store']);
            Route::put('/accounts/{id}', [ChartOfAccountController::class, 'update']);

            // Debtors ledger (Phase 9).
            Route::get('/debtors/export', [DebtorLedgerController::class, 'export']);
            Route::get('/debtors/{customerId}/ledger', [DebtorLedgerController::class, 'index']);
            Route::get('/debtors/{customerId}/open-debts', [DebtorLedgerController::class, 'openDebts']);
            Route::post('/debtors/ledger', [DebtorLedgerController::class, 'store']);
            Route::post('/debtors/debts/{debtId}/pay', [DebtorLedgerController::class, 'recordPayment']);

            // Round 7: Debt Sales tickets (separate from Sales Report).
            Route::get('/debt-tickets/summary', [DebtTicketController::class, 'openBalanceSummary']);
            Route::post('/debt-tickets/compensation', [DebtTicketController::class, 'recordCompensation']);
            Route::get('/debt-tickets', [DebtTicketController::class, 'index']);
            Route::post('/debt-tickets', [DebtTicketController::class, 'store']);
            Route::get('/debt-tickets/{id}', [DebtTicketController::class, 'show']);
            Route::post('/debt-tickets/{id}/pay', [DebtTicketController::class, 'recordPayment']);
            Route::post('/debt-tickets/{id}/archive', [DebtTicketController::class, 'archive']);

            // Round 7 COP (Admin/Manager).
            Route::get('/cop', [CopController::class, 'index']);
            Route::post('/cop/backfill', [CopController::class, 'backfill']);
            Route::put('/cop/min-bale-price', [CopController::class, 'setMinPrice']);

            // Costing & P&L (Phase 9).
            Route::get('/costing/per-bottle', [CostingController::class, 'perBottleCost']);
            Route::get('/costing/profit-loss', [CostingController::class, 'profitAndLoss']);

            // Round 5B Phase 5: shared Manager/Director ledger summary
            Route::get('/ledger-summary', [FinanceController::class, 'ledgerSummary']);
        });

        // Petty cash and payables are admin-only. Managers must not see the figures.
        Route::middleware('tier:director')->prefix('finance')->group(function () {
            Route::get('/petty-cash/utilization', [PettyCashController::class, 'utilization']);
            Route::get('/petty-cash/export', [PettyCashController::class, 'export']);
            Route::get('/tokens/export', [PettyCashController::class, 'exportTokens']);
            Route::get('/petty-cash', [PettyCashController::class, 'index']);
            Route::post('/petty-cash', [PettyCashController::class, 'store']);
            Route::delete('/petty-cash/{id}', [PettyCashController::class, 'destroy']);
            Route::get('/payables', [SupplierLedgerController::class, 'summary']);
            Route::get('/payables/supplier/{supplierName}', [SupplierLedgerController::class, 'bySupplier']);
            Route::post('/payables', [SupplierLedgerController::class, 'store']);
            Route::delete('/payables/{id}', [SupplierLedgerController::class, 'destroy']);
        });


        // System design v4.7: director books (double entry, Paybill import, stock lots).
        Route::middleware('tier:director')->prefix('books')->group(function () {
            Route::get('/today', [\App\Http\Controllers\Api\BooksController::class, 'today']);
            Route::get('/statements', [\App\Http\Controllers\Api\BooksController::class, 'statements']);
            Route::get('/accounts', [\App\Http\Controllers\Api\BooksController::class, 'accounts']);
            Route::get('/ledger/{code}', [\App\Http\Controllers\Api\BooksController::class, 'ledger']);
            Route::get('/journals', [\App\Http\Controllers\Api\BooksController::class, 'journals']);
            Route::post('/journals', [\App\Http\Controllers\Api\BooksController::class, 'manualJournal']);
            Route::post('/journals/{id}/reverse', [\App\Http\Controllers\Api\BooksController::class, 'reverse']);
            Route::post('/expenses', [\App\Http\Controllers\Api\BooksController::class, 'addExpense']);
            Route::get('/classify', [\App\Http\Controllers\Api\BooksController::class, 'classify']);
            Route::get('/paybill', [\App\Http\Controllers\Api\BooksController::class, 'paybill']);
            Route::get('/paybill/daily', [\App\Http\Controllers\Api\BooksController::class, 'paybillDaily']);
            Route::post('/paybill/import', [\App\Http\Controllers\Api\BooksController::class, 'paybillImport'])->middleware('throttle:10,1');
            Route::get('/paybill/lines/{id}/candidates', [\App\Http\Controllers\Api\BooksController::class, 'paybillCandidates']);
            Route::post('/paybill/lines/{id}/link', [\App\Http\Controllers\Api\BooksController::class, 'paybillAssign']);
            Route::post('/paybill/lines/{id}/splits', [\App\Http\Controllers\Api\BooksController::class, 'paybillSplits']);
            Route::get('/lots', [\App\Http\Controllers\Api\BooksController::class, 'lots']);
            Route::post('/lots', [\App\Http\Controllers\Api\BooksController::class, 'lotCreate']);
            Route::post('/lots/{lotId}/items', [\App\Http\Controllers\Api\BooksController::class, 'lotItem']);
            Route::put('/lots/{lotId}/items/{itemId}', [\App\Http\Controllers\Api\BooksController::class, 'lotItem']);
            Route::get('/records', [\App\Http\Controllers\Api\BooksController::class, 'records']);
            Route::get('/records/{table}', [\App\Http\Controllers\Api\BooksController::class, 'recordRows'])->where('table', '[a-z_]+');
            Route::get('/settings', [\App\Http\Controllers\Api\BooksController::class, 'settings']);
            Route::put('/settings', [\App\Http\Controllers\Api\BooksController::class, 'saveSettings']);
            Route::post('/sync', [\App\Http\Controllers\Api\BooksController::class, 'sync']);
        });

        // Ops brief §9: Director live profit — tier:director + HR unlock.
        Route::middleware(['tier:director', 'hr.unlocked'])->prefix('finance')->group(function () {
            Route::get('/profit-summary', [FinanceController::class, 'profitSummary']);
        });

        // Fleet routes -- vehicle management is Manager/Director; the
        // route/SKU reference lists and driver trips themselves are also
        // open to Driver (their own trip logging), with DriverTripController
        // itself enforcing "own trips only" once tier=driver.
        Route::middleware('tier:manager,director')->prefix('fleet')->group(function () {
            Route::get('/vehicles/statistics', [VehicleController::class, 'statistics']);
            Route::get('/vehicles/expiring-documents', [VehicleController::class, 'expiringDocuments']);
            Route::get('/vehicles/search', [VehicleController::class, 'search']);
            Route::get('/vehicles', [VehicleController::class, 'index']);
            Route::post('/vehicles', [VehicleController::class, 'store']);
            Route::get('/vehicles/{id}', [VehicleController::class, 'show']);
            Route::put('/vehicles/{id}', [VehicleController::class, 'update']);
            Route::delete('/vehicles/{id}', [VehicleController::class, 'destroy']);
            Route::post('/vehicles/{id}/assign-driver', [VehicleController::class, 'assignDriver']);
            Route::post('/vehicles/{id}/unassign-driver', [VehicleController::class, 'unassignDriver']);

            // Fleet-wide trip statistics/trend/export -- aggregate across
            // every driver, so Manager/Director only (a driver's own trip
            // list below is scoped to just their own trips).
            Route::get('/trips/statistics', [DriverTripController::class, 'statistics']);
            Route::get('/trips/field-sales-by-sku', [DriverTripController::class, 'fieldSalesBySku']);
            Route::get('/trips/mileage-trend', [DriverTripController::class, 'mileageTrend']);
            Route::get('/trips/export', [DriverTripController::class, 'export']);

            // Round 4 Phase 7: Mileage Logs -- fleet-wide, reachable from
            // the Fleet section (and each vehicle's own detail page, same
            // endpoint filtered by vehicle_id).
            Route::get('/mileage-logs', [DriverTripController::class, 'mileageLogs']);

            // Round 4 Phase 8: Fuel Logs -- Manager/Director only, no
            // driver-facing entry point anywhere. Fixed segments (export)
            // before the /{id} wildcard.
            Route::get('/fuel-logs/export', [FuelLogController::class, 'export']);
            Route::get('/fuel-logs', [FuelLogController::class, 'index']);
            Route::post('/fuel-logs', [FuelLogController::class, 'store']);
            Route::delete('/fuel-logs/{id}', [FuelLogController::class, 'destroy']);

            // Ops brief §2.5: vehicle repair costs (major/minor).
            Route::get('/repairs/export', [VehicleRepairController::class, 'export']);
            Route::get('/repairs', [VehicleRepairController::class, 'index']);
            Route::post('/repairs', [VehicleRepairController::class, 'store']);
            Route::delete('/repairs/{id}', [VehicleRepairController::class, 'destroy']);

            // Round 4 Phase 6: Discrepancies page -- Manager/Director
            // only, never surfaced on the Driver dashboard.
            Route::get('/discrepancies/export', [DiscrepancyController::class, 'export']);
            Route::get('/discrepancies', [DiscrepancyController::class, 'index']);
            Route::put('/discrepancies/{id}', [DiscrepancyController::class, 'updateStatus']);
        });

        Route::middleware('tier:driver,manager,director')->prefix('fleet')->group(function () {
            // Route/zone reference list drivers pick from on Sales/Customer
            // forms -- unrelated to Phase 2's free-text trip route below.
            Route::get('/routes', [DriverTripController::class, 'routes']);
            Route::post('/routes', [DriverTripController::class, 'storeRoute']);
            Route::get('/skus', [DriverTripController::class, 'skus']);
            Route::get('/vehicles-list', [DriverTripController::class, 'vehicles']);
            Route::get('/warehouses', [DriverTripController::class, 'warehouses']);
            Route::get('/authorizing-officers', [DriverTripController::class, 'authorizingOfficers']);
            // Round 3 Phase 9: KDN/KDQ/Warehouse picker for the trip form.
            Route::get('/locations', [LocationController::class, 'index']);

            // Fixed segments before the /trips/{id} wildcard group below --
            // same route-registration-order lesson as Round 2 Phase 11's
            // /users/roles bug: a wildcard registered first silently
            // swallows a same-shaped fixed segment registered after it.
            Route::get('/fuel-forecast', [FuelLogController::class, 'forecast']);
            Route::put('/fuel-forecast', [FuelLogController::class, 'updateRate']);
            Route::get('/trips/recent-routes', [DriverTripController::class, 'recentRoutes']);

            // Driver trips (the worksheet replacement) -- index/show/update/
            // destroy/start/end/sales/sheets are scoped to "own trips only"
            // inside the controller itself when tier=driver, so a driver
            // can't see or touch another driver's trip just by knowing its
            // id. Round 3 Phase 2: the trip is now a staged workflow --
            // store() only creates stage 1+2 (pending_departure); start()/
            // addSale()/end() below are the stage 3/4/5 transitions.
            Route::get('/trips', [DriverTripController::class, 'index']);
            Route::post('/trips', [DriverTripController::class, 'store']);
            Route::get('/trips/{id}', [DriverTripController::class, 'show']);
            Route::put('/trips/{id}', [DriverTripController::class, 'update']);
            Route::delete('/trips/{id}', [DriverTripController::class, 'destroy']);
            Route::post('/trips/{id}/start', [DriverTripController::class, 'start']);
            Route::post('/trips/{id}/sales', [DriverTripController::class, 'addSale']);
            Route::post('/trips/{id}/end', [DriverTripController::class, 'end']);
            Route::get('/trips/{id}/dispatch-sheet', [DriverTripController::class, 'dispatchSheet']);
            Route::get('/trips/{id}/return-sheet', [DriverTripController::class, 'returnSheet']);
            // Round 4 Phase 4: Sales panel, downloadable as Excel.
            Route::get('/trips/{id}/sales-sheet', [DriverTripController::class, 'salesSheet']);
        });

        // Director-only unlock -- controller double-checks this too (same
        // "declarative gate, not a replacement for the real check" pattern
        // as every other Director-only route in this file).
        Route::middleware('tier:director')->prefix('fleet')->group(function () {
            Route::post('/trips/{id}/unlock', [DriverTripController::class, 'unlock']);
            Route::delete('/discrepancies/{id}', [DiscrepancyController::class, 'destroy']);
            Route::delete('/trips/{tripId}/sales/{saleId}', [DriverTripController::class, 'deleteSale']);
        });

        // HR routes -- clock-in/out is every employee's own action
        // (Driver included, per the spec's explicit "check-in/check-out"
        // grant); everything else here (viewing/managing attendance
        // records, payroll, loans, salary templates) is Manager/Director
        // "HR/Payroll entry and processing".
        Route::middleware('tier:driver,manager,director')->prefix('hr')->group(function () {
            Route::post('/attendance/clock-in', [AttendanceController::class, 'clockIn']);
            Route::post('/attendance/clock-out', [AttendanceController::class, 'clockOut']);
            // Round 4 Phase 9: the roster the shared Driver/Sales/Field-
            // Work dashboard's three check-in/out controls are built
            // from -- who the Director has assigned to those roles.
            Route::get('/field-team', [AttendanceController::class, 'fieldTeam']);
        });

        Route::middleware('tier:manager,director')->prefix('hr')->group(function () {
            Route::get('/attendance/employees', [AttendanceController::class, 'attendanceEmployees']);
            Route::get('/attendance/export', [AttendanceController::class, 'export']);
            Route::get('/attendance/statistics', [AttendanceController::class, 'statistics']);
            Route::get('/attendance/user/{userId}', [AttendanceController::class, 'byUser']);
            Route::get('/attendance/today', [AttendanceController::class, 'today']);
            Route::get('/attendance', [AttendanceController::class, 'index']);
            Route::post('/attendance', [AttendanceController::class, 'store']);
            Route::get('/attendance/{id}', [AttendanceController::class, 'show']);
            Route::put('/attendance/{id}', [AttendanceController::class, 'update']);
            Route::delete('/attendance/{id}', [AttendanceController::class, 'destroy']);
        });

        // Ops brief §9: password re-auth unlock (Director's own password).
        Route::middleware('tier:director')->prefix('hr')->group(function () {
            Route::post('/secure-unlock', [HrSecureController::class, 'unlock']);
            Route::get('/secure-status', [HrSecureController::class, 'status']);
            Route::post('/secure-lock', [HrSecureController::class, 'lock']);
        });

        // Round 3 Phase 8: Payroll, Loans & Advances, and Salary Templates
        // are Director-only + HR unlock (ops brief §9 secondary gate).
        Route::middleware(['tier:director', 'hr.unlocked'])->prefix('hr')->group(function () {
            // Round 2 Phase 4: Payroll
            Route::get('/payroll/runs', [PayrollController::class, 'index']);
            Route::post('/payroll/runs', [PayrollController::class, 'store']);
            Route::get('/payroll/runs/{id}', [PayrollController::class, 'show']);
            Route::delete('/payroll/runs/{id}', [PayrollController::class, 'destroy']);
            Route::post('/payroll/runs/{id}/finalize', [PayrollController::class, 'finalize']);
            Route::get('/payroll/runs/{id}/bank-transfer-file', [PayrollController::class, 'bankTransferFile']);
            // Round 3 Phase 9: exact-format Payroll/Payslips exports.
            Route::get('/payroll/runs/{id}/payroll-export', [PayrollController::class, 'payrollSheetExport']);
            Route::get('/payroll/runs/{id}/payslips-export', [PayrollController::class, 'payslipsExport']);
            Route::put('/payroll/runs/{runId}/payslips/{payslipId}', [PayrollController::class, 'updatePayslip']);
            Route::get('/payroll/payslips/{id}', [PayrollController::class, 'payslip']);

            // Advances & Loans
            Route::get('/loans', [StaffLoanController::class, 'index']);
            Route::post('/loans', [StaffLoanController::class, 'store']);
            Route::put('/loans/{id}', [StaffLoanController::class, 'update']);
            Route::delete('/loans/{id}', [StaffLoanController::class, 'destroy']);

            // Salary/role templates
            Route::get('/production-wages/export', [ProductionWageController::class, 'export']);
            Route::get('/production-wages/month', [ProductionWageController::class, 'month']);
            Route::get('/production-wages', [ProductionWageController::class, 'day']);
            Route::put('/production-wages', [ProductionWageController::class, 'save']);

            Route::get('/salary-templates', [SalaryTemplateController::class, 'index']);
            Route::post('/salary-templates', [SalaryTemplateController::class, 'store']);
            Route::put('/salary-templates/{id}', [SalaryTemplateController::class, 'update']);
            Route::delete('/salary-templates/{id}', [SalaryTemplateController::class, 'destroy']);
        });

        // Reports routes (legacy -- Round 2 Phase 9's report noted most of
        // these are still placeholder scaffolding) -- Manager/Director.
        Route::middleware('tier:manager,director')->prefix('reports')->group(function () {
            Route::get('/dashboard', [ReportsController::class, 'dashboard']);
            Route::get('/sales', [ReportsController::class, 'salesReport']);
            Route::get('/production', [ReportsController::class, 'productionReport']);
            // Round 3 Phase 9: exact-format exports.
            Route::get('/production-export', [ReportsController::class, 'productionReportExport']);
            Route::get('/daily-sales-debt-export', [ReportsController::class, 'dailySalesDebtExport']);
            Route::get('/qa', [ReportsController::class, 'qaReport']);
            Route::get('/inventory', [ReportsController::class, 'inventoryReport']);
            Route::get('/attendance', [ReportsController::class, 'attendanceReport']);
            Route::get('/financial', [ReportsController::class, 'financialReport']);
            // Round 5B Phase 7: full metric set + revenue/tax forecast
            Route::get('/analytics', [ReportsController::class, 'analytics']);
        });

        // File upload routes. Round 3 Phase 5: now actually called from the
        // frontend for the first time -- a Driver attaching an optional
        // photo to an issue report -- so this widens from
        // tier:manager,director to include driver.
        Route::middleware('tier:driver,manager,director')->prefix('files')->group(function () {
            Route::post('/upload', [FileUploadController::class, 'upload']);
            Route::delete('/{id}', [FileUploadController::class, 'delete']);
            Route::get('/by-entity', [FileUploadController::class, 'getByEntity']);
        });

        // Notification routes -- personal to whoever's logged in, so open
        // to every tier. 'send' is unused by the frontend today; kept
        // Manager/Director-only rather than open to every tier for
        // something that currently lets you notify arbitrary users.
        Route::prefix('notifications')->group(function () {
            Route::get('/', [NotificationController::class, 'index']);
            Route::post('/mark-read', [NotificationController::class, 'markAsRead']);
            Route::post('/mark-all-read', [NotificationController::class, 'markAllAsRead']);
            Route::delete('/{id}', [NotificationController::class, 'delete']);
            Route::get('/unread-count', [NotificationController::class, 'getUnreadCount']);
        });
        Route::middleware('tier:manager,director')->prefix('notifications')->group(function () {
            Route::post('/send', [NotificationController::class, 'send']);
        });

        // Round 3 Phase 5: in-app issue reporting. Driver raises + views
        // + replies to their own; Manager/Director see and reply to all;
        // only Manager/Director can move status (open/acknowledged/
        // resolved) -- reply-triggered auto-acknowledge is handled inside
        // IssueController::reply(), not here.
        Route::middleware('tier:driver,manager,director')->prefix('issues')->group(function () {
            Route::get('/', [IssueController::class, 'index']);
            Route::post('/', [IssueController::class, 'store']);
            Route::get('/{id}', [IssueController::class, 'show']);
            Route::post('/{id}/reply', [IssueController::class, 'reply']);
        });
        Route::middleware('tier:manager,director')->prefix('issues')->group(function () {
            Route::put('/{id}/status', [IssueController::class, 'updateStatus']);
        });
    });
});
