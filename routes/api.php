<?php

declare(strict_types=1);

use App\Http\Controllers\Controls\AlertsController;
use App\Http\Controllers\Identity\AuthController;
use App\Http\Controllers\Catalog\FxRateController;
use App\Http\Controllers\Catalog\ItemCategoryController;
use App\Http\Controllers\Catalog\ItemController;
use App\Http\Controllers\Catalog\LocationController;
use App\Http\Controllers\Catalog\OrderTypeController;
use App\Http\Controllers\Catalog\PartyController;
use App\Http\Controllers\Catalog\TaxRuleController;
use App\Http\Controllers\Identity\Admin\AccessReviewController;
use App\Http\Controllers\Identity\Admin\PermissionController;
use App\Http\Controllers\Identity\Admin\RoleController;
use App\Http\Controllers\Identity\Admin\UserController;
use App\Http\Controllers\Identity\MeController;
use App\Http\Controllers\Identity\SignatureController;
use App\Http\Controllers\Ledger\AccountController;
use App\Http\Controllers\Ledger\JournalController;
use App\Http\Controllers\Inventory\DeliveryController;
use App\Http\Controllers\Inventory\StockController;
use App\Http\Controllers\Fulfillment\DeliveryNoteController;
use App\Http\Controllers\Fulfillment\GoodsReturnController;
use App\Http\Controllers\Payables\BillController;
use App\Http\Controllers\Payables\SupplierPaymentController;
use App\Http\Controllers\Procurement\GoodsReceiptController;
use App\Http\Controllers\Procurement\PurchaseOrderController;
use App\Http\Controllers\Procurement\RequisitionController;
use App\Http\Controllers\Procurement\RfqController;
use App\Http\Controllers\Receivables\InvoiceController;
use App\Http\Controllers\Receivables\ReceiptController;
use App\Http\Controllers\Sales\FinanceSalesController;
use App\Http\Controllers\Ledger\PeriodCloseController;
use App\Http\Controllers\Sales\QuotationController;
use App\Http\Controllers\Sales\PricingController;
use App\Http\Controllers\Sales\SalesOrderController;
use App\Http\Controllers\Payroll\EmployeeController;
use App\Http\Controllers\Payroll\LeaveController;
use App\Http\Controllers\Payroll\PayrollRunController;
use App\Http\Controllers\Assets\AssetController;
use App\Http\Controllers\Treasury\BankAccountController;
use App\Http\Controllers\Treasury\BankImportController;
use App\Http\Controllers\Treasury\BankLineController;
use App\Http\Controllers\Treasury\BankReconciliationController;
use App\Http\Controllers\Platform\CalendarController;
use App\Http\Controllers\Platform\DocumentController;
use App\Http\Controllers\Platform\ImportController;
use App\Http\Controllers\Treasury\ExpenseController;
use App\Http\Controllers\Treasury\TransferController;
use App\Http\Controllers\Logistics\CustomsController;
use App\Http\Controllers\Logistics\LogisticsSupportController;
use App\Http\Controllers\Logistics\ShipmentController;
use App\Http\Controllers\Quality\QualityController;
use App\Http\Controllers\Reporting\ReportController;
use App\Http\Controllers\Tax\GhanaTaxController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — /api/v1
|--------------------------------------------------------------------------
|
| All business routes live under the /api/v1 prefix.
| Module-specific route files may be required from here later.
|
| Architecture: 03-api.md, 04-folder-structure.md, 06-authn-authz.md
|
| Middleware stack (order):
|   ForceJsonResponse + EnsureRequestId   (api group prepend)
|   omnis.auth → omnis.company → omnis.idempotency  (authenticated group)
*/

Route::prefix('v1')->group(function () {

    // Public / unauthenticated endpoints
    Route::get('/health/live', fn () => response()->json(['status' => 'ok']));
    Route::get('/health/ready', fn () => response()->json(['status' => 'ok']));
    Route::get('/public/quotations/{id}/pdf', [PublicQuotationController::class, 'pdf']);

    Route::post('/auth/set-password', [AuthController::class, 'setPassword']);
    Route::post('/auth/verify-otp', [AuthController::class, 'verifyOtp']);
    Route::post('/auth/resend-otp', [AuthController::class, 'resendOtp']);
    Route::post('/auth/login', [AuthController::class, 'login']);

    Route::get('/openapi.json', function () {
        $path = base_path('docs/openapi.json');
        if (! file_exists($path)) {
            return response()->json([
                'error' => 'openapi_not_generated',
                'message' => 'OpenAPI document has not been generated yet.',
            ], 404);
        }

        return response()->file($path, ['Content-Type' => 'application/json']);
    });

    // Authenticated business surface
    Route::middleware(['omnis.auth', 'omnis.company'])->group(function () {

        // --- Identity: session ---
        Route::get('/me', MeController::class);
        Route::get('/me/signature', [SignatureController::class, 'show']);
        Route::get('/users/{id}/signature', [SignatureController::class, 'showForUser']);

        // --- System alerts (internal users only; empty for portal) ---
        Route::get('/alerts', [AlertsController::class, 'index']);

        // --- Identity: administration (queries) ---
        Route::get('/admin/permissions', [PermissionController::class, 'index']);
        Route::get('/admin/roles', [RoleController::class, 'index']);
        Route::get('/admin/users', [UserController::class, 'index']);
        Route::get('/admin/users/{id}/effective', [UserController::class, 'effective']);
        Route::get('/admin/access-review', AccessReviewController::class);

        // --- Ledger: queries ---
        Route::get('/accounts', [AccountController::class, 'index']);
        Route::get('/accounts/tree', [AccountController::class, 'tree']);
        Route::get('/accounts/group-lookups', [AccountController::class, 'groupLookups']);
        Route::get('/accounts/roles', [AccountController::class, 'roles']);
        Route::get('/journals', [JournalController::class, 'index']);
        Route::get('/journals/{id}', [JournalController::class, 'show']);

        // --- Catalog: queries ---
        Route::get('/parties', [PartyController::class, 'index']);
        Route::get('/parties/{id}/statement', [PartyController::class, 'statement']);
        Route::get('/parties/{id}', [PartyController::class, 'show']);
        Route::get('/locations', [LocationController::class, 'index']);
        Route::get('/item-categories', [ItemCategoryController::class, 'index']);
        Route::get('/items', [ItemController::class, 'index']);
        Route::get('/order-types', [OrderTypeController::class, 'index']);
        Route::get('/tax/rules', [TaxRuleController::class, 'index']);
        Route::get('/tax/wht', [TaxRuleController::class, 'wht']);
        Route::get('/tax/ghana', [GhanaTaxController::class, 'show']);
        Route::get('/fx/rates', [FxRateController::class, 'index']);
        Route::get('/document-templates', [DocumentTemplateController::class, 'index']);
        Route::get('/document-templates/{type}', [DocumentTemplateController::class, 'show']);

        // --- Receivables: queries ---
        Route::get('/invoices', [InvoiceController::class, 'index']);
        Route::get('/invoices/{id}', [InvoiceController::class, 'show']);
        Route::get('/receipts', [ReceiptController::class, 'index']);

        // --- Payables: queries ---
        Route::get('/bills', [BillController::class, 'index']);
        Route::get('/bills/{id}', [BillController::class, 'show']);
        Route::get('/supplier-payments', [SupplierPaymentController::class, 'index']);

        // --- Inventory / Stock: queries ---
        Route::get('/stock/on-hand', [StockController::class, 'onHand']);
        Route::get('/stock/low-stock', [StockController::class, 'lowStock']);
        Route::get('/stock/assignments', [StockController::class, 'assignments']);
        Route::get('/stock/movements', [StockController::class, 'movements']);
        Route::get('/stock/ledger', [StockController::class, 'ledger']);
        Route::get('/stock/traceability/{lot}', [StockController::class, 'traceability']);
        Route::get('/stock/transfers', [StockController::class, 'transfers']);
        Route::get('/stock/counts/template', [StockController::class, 'countTemplate']);
        Route::get('/stock/counts', [StockController::class, 'counts']);
        Route::get('/stock/counts/{id}', [StockController::class, 'showCount']);
        Route::get('/tracking', [StockController::class, 'tracking']);

        // --- Delivery workflow (15.5) ---
        Route::get('/delivery-notes', [DeliveryNoteController::class, 'index']);
        Route::get('/delivery-notes/{id}', [DeliveryNoteController::class, 'show']);

        // --- Goods returns (Delivery › Returns) ---
        Route::get('/returns/returnable-lines', [GoodsReturnController::class, 'returnable']);
        Route::get('/returns', [GoodsReturnController::class, 'index']);
        Route::get('/returns/{id}', [GoodsReturnController::class, 'show']);

        // --- Logistics (15.6 — jobs excluded) ---
        Route::get('/shipments', [ShipmentController::class, 'index']);
        Route::get('/shipments/{id}', [ShipmentController::class, 'show']);
        Route::get('/shipments/{id}/landed-cost', [ShipmentController::class, 'landedCost']);
        Route::get('/customs', [CustomsController::class, 'index']);
        Route::get('/customs/{id}', [CustomsController::class, 'show']);
        Route::get('/eta-revisions', [LogisticsSupportController::class, 'listEtas']);
        Route::get('/logistics/exceptions', [LogisticsSupportController::class, 'exceptions']);

        // --- Sales: queries ---
        Route::get('/quotations', [QuotationController::class, 'index']);
        Route::get('/quotations/{id}', [QuotationController::class, 'show']);
        Route::get('/quotations/{id}/print', [QuotationController::class, 'print']);
        Route::get('/sales-orders', [SalesOrderController::class, 'index']);
        Route::get('/sales-orders/{id}', [SalesOrderController::class, 'show']);

        // --- Finance sales workspace ---
        Route::get('/finance/sales-summary', [FinanceSalesController::class, 'summary']);
        Route::get('/finance/sales-activity', [FinanceSalesController::class, 'activity']);

        // --- Period close ---
        Route::get('/close/{month}', [PeriodCloseController::class, 'show']);

        // --- Overview (executive dashboard, first page after login) ---
        Route::get('/overview', [ReportController::class, 'overview']);

        // --- Reports (16.8 + 16.9) ---
        Route::get('/reports/quotations', [ReportController::class, 'quotations']);
        Route::get('/invoices/{id}/print', [ReportController::class, 'invoicePrint']);
        Route::get('/reports', [ReportController::class, 'index']);
        Route::get('/reports/saved', [ReportController::class, 'saved']);
        Route::get('/reports/favourites', [ReportController::class, 'favourites']);
        Route::get('/reports/trial-balance', [ReportController::class, 'trialBalance']);
        Route::get('/reports/general-ledger', [ReportController::class, 'generalLedger']);
        Route::get('/reports/stock', [ReportController::class, 'stock']);
        Route::get('/reports/logistics', [ReportController::class, 'logistics']);
        Route::get('/reports/management', [ReportController::class, 'management']);
        Route::get('/reports/performance', [ReportController::class, 'performance']);
        Route::get('/reports/{key}', [ReportController::class, 'show']);

        // --- Calendars + tax filing calendar (16.9) ---
        Route::get('/calendars', [CalendarController::class, 'show']);
        Route::get('/tax/filings', [CalendarController::class, 'filings']);

        // --- Pricing calculator (16.3) ---
        Route::get('/pricing/parameters', [PricingController::class, 'parameters']);

        // --- Procurement: queries ---
        Route::get('/purchase-orders', [PurchaseOrderController::class, 'index']);
        Route::get('/purchase-orders/{id}', [PurchaseOrderController::class, 'show']);
        Route::get('/purchase-orders/{id}/pdf', [PurchaseOrderController::class, 'pdf']);
        Route::get('/goods-receipts', [GoodsReceiptController::class, 'index']);
        Route::get('/goods-receipts/pending-qc', [GoodsReceiptController::class, 'pendingQc']);
        Route::get('/goods-receipts/{id}', [GoodsReceiptController::class, 'show']);
        Route::get('/requisitions', [RequisitionController::class, 'index']);
        Route::get('/rfqs', [RfqController::class, 'index']);
        Route::get('/rfqs/{id}', [RfqController::class, 'show']);

        // --- Documents ---
        Route::get('/documents/purchase-orders/{id}', [DocumentController::class, 'purchaseOrder']);

        // --- Payroll: queries ---
        Route::get('/employees', [EmployeeController::class, 'index']);
        Route::get('/leave/me', [LeaveController::class, 'me']);
        Route::get('/leave', [LeaveController::class, 'index']);
        Route::get('/quality/nonconformances', [QualityController::class, 'nonconformances']);
        Route::get('/quality/corrective-actions', [QualityController::class, 'correctiveActions']);
        Route::get('/payroll/runs', [PayrollRunController::class, 'index']);
        Route::get('/payroll/runs/{id}', [PayrollRunController::class, 'show']);

        // --- Assets: queries ---
        Route::get('/assets', [AssetController::class, 'index']);
        Route::get('/asset-classes', [AssetController::class, 'classes']);

        // --- Imports: templates ---
        Route::get('/imports/templates', [ImportController::class, 'templates']);
        Route::get('/imports/templates/{type}', [ImportController::class, 'template']);

        // --- Treasury: queries ---
        Route::get('/bank/imports', [BankImportController::class, 'index']);
        Route::get('/bank-accounts', [BankAccountController::class, 'index']);
        Route::get('/bank/lines', [BankLineController::class, 'index']);
        Route::get('/bank/lines/{id}/candidates', [BankLineController::class, 'candidates']);
        Route::get('/bank/reconciliation', [BankReconciliationController::class, 'workbench']);
        Route::get('/bank/reconciliations', [BankReconciliationController::class, 'index']);
        Route::get('/expenses', [ExpenseController::class, 'index']);

        // State-changing commands also require Idempotency-Key.
        Route::middleware(['omnis.idempotency'])->group(function () {
            // --- Identity: administration (commands) ---
            Route::post('/me/signature', [SignatureController::class, 'store']);
            Route::delete('/me/signature', [SignatureController::class, 'destroy']);
            Route::post('/admin/roles', [RoleController::class, 'store']);
            Route::put('/admin/roles/{code}', [RoleController::class, 'update']);
            Route::delete('/admin/roles/{code}', [RoleController::class, 'destroy']);

            Route::post('/admin/users', [UserController::class, 'store']);
            Route::patch('/admin/users/{id}', [UserController::class, 'update']);
            Route::put('/admin/users/{id}/overrides', [UserController::class, 'replaceOverrides']);

            // --- Ledger: commands ---
            Route::post('/accounts', [AccountController::class, 'store']);
            Route::post('/accounts/bulk', [AccountController::class, 'bulk']);
            Route::patch('/accounts/{id}', [AccountController::class, 'update']);
            Route::delete('/accounts/{id}', [AccountController::class, 'destroy']);
            Route::post('/accounts/{id}/lock', [AccountController::class, 'lock']);
            Route::post('/accounts/{id}/unlock', [AccountController::class, 'unlock']);
            Route::put('/accounts/roles/{roleKey}', [AccountController::class, 'mapRole']);
            Route::post('/journals', [JournalController::class, 'store']);
            Route::post('/journals/{id}/post', [JournalController::class, 'post']);
            Route::post('/journals/{id}/reverse', [JournalController::class, 'reverse']);

            // --- Catalog: commands ---
            Route::post('/parties', [PartyController::class, 'store']);
            Route::patch('/parties/{id}', [PartyController::class, 'update']);
            Route::post('/parties/{id}/opening-balance', [PartyController::class, 'openingBalance']);

            Route::post('/locations', [LocationController::class, 'store']);
            Route::delete('/locations/{id}', [LocationController::class, 'destroy']);

            Route::post('/item-categories', [ItemCategoryController::class, 'store']);
            Route::patch('/item-categories/{id}', [ItemCategoryController::class, 'update']);
            Route::post('/items', [ItemController::class, 'store']);
            Route::patch('/items/{id}', [ItemController::class, 'update']);
            Route::post('/items/{id}/opening-balance', [ItemController::class, 'openingBalance']);
            Route::post('/order-types', [OrderTypeController::class, 'store']);
            Route::patch('/order-types/{id}', [OrderTypeController::class, 'update']);

            Route::post('/tax/rules', [TaxRuleController::class, 'store']);
            Route::post('/tax/ghana', [GhanaTaxController::class, 'store']);
            Route::put('/fx/rates/{date}', [FxRateController::class, 'upsert']);
            Route::post('/fx/rates/fetch-xe', [FxRateController::class, 'fetchXe']);

            Route::put('/document-templates/{type}/draft', [DocumentTemplateController::class, 'saveDraft']);
            Route::delete('/document-templates/{type}/draft', [DocumentTemplateController::class, 'discardDraft']);
            Route::post('/document-templates/{type}/publish', [DocumentTemplateController::class, 'publish']);

            // --- Receivables: commands ---
            Route::post('/invoices', [InvoiceController::class, 'store']);
            Route::post('/invoices/{id}/send', [InvoiceController::class, 'send']);
            Route::post('/invoices/{id}/credit-notes', [InvoiceController::class, 'storeCreditNote']);
            Route::post('/receipts', [ReceiptController::class, 'store']);
            Route::post('/receipts/{id}/apply', [ReceiptController::class, 'apply']);
            Route::post('/receipts/{id}/refunds', [ReceiptController::class, 'refund']);

            // --- Payables: commands ---
            Route::post('/bills', [BillController::class, 'store']);
            Route::post('/bills/{id}/resolve', [BillController::class, 'resolve']);
            Route::post('/supplier-payments', [SupplierPaymentController::class, 'store']);
            Route::post('/supplier-payments/{id}/confirm', [SupplierPaymentController::class, 'confirm']);
            Route::post('/supplier-payments/{id}/cancel', [SupplierPaymentController::class, 'cancel']);

            // --- Inventory / Stock: commands ---
            Route::post('/stock/assignments', [StockController::class, 'storeAssignment']);
            Route::post('/stock/assignments/bulk', [StockController::class, 'storeAssignmentsBulk']);
            Route::post('/stock/assignments/{id}/decide', [StockController::class, 'decideAssignment']);
            Route::post('/stock/transfers', [StockController::class, 'storeTransfer']);
            Route::post('/stock/transfers/bulk', [StockController::class, 'storeTransfersBulk']);
            Route::post('/stock/counts/import', [StockController::class, 'importCount']);
            Route::post('/stock/counts', [StockController::class, 'storeCount']);
            Route::post('/stock/counts/{id}/submit', [StockController::class, 'submitCount']);
            Route::post('/stock/counts/{id}/approve', [StockController::class, 'approveCount']);
            Route::post('/deliveries', [DeliveryController::class, 'store']);

            // --- Delivery workflow (15.5) ---
            Route::post('/delivery-notes', [DeliveryNoteController::class, 'store']);
            Route::post('/delivery-notes/{id}/pick', [DeliveryNoteController::class, 'pick']);
            Route::post('/delivery-notes/{id}/pack', [DeliveryNoteController::class, 'pack']);
            Route::post('/delivery-notes/{id}/dispatch', [DeliveryNoteController::class, 'dispatch']);
            Route::post('/delivery-notes/{id}/confirm', [DeliveryNoteController::class, 'confirm']);
            Route::post('/delivery-notes/{id}/fail', [DeliveryNoteController::class, 'fail']);
            Route::post('/delivery-notes/{id}/reschedule', [DeliveryNoteController::class, 'reschedule']);

            Route::post('/returns', [GoodsReturnController::class, 'store']);
            Route::post('/returns/{id}/inspect', [GoodsReturnController::class, 'inspect']);
            Route::post('/returns/{id}/dispatch', [GoodsReturnController::class, 'dispatch']);

            // --- Logistics (15.6) ---
            Route::post('/shipments', [ShipmentController::class, 'store']);
            Route::post('/shipments/{id}/events', [ShipmentController::class, 'recordEvent']);
            Route::post('/shipments/{id}/consignments/{cid}/receive', [ShipmentController::class, 'receive']);
            Route::post('/customs', [CustomsController::class, 'store']);
            Route::post('/customs/{id}/release', [CustomsController::class, 'release']);
            Route::post('/landed-costs', [LogisticsSupportController::class, 'storeLandedCost']);
            Route::post('/eta-revisions', [LogisticsSupportController::class, 'storeEta']);

            // --- Sales: commands ---
            Route::post('/quotations', [QuotationController::class, 'store']);
            Route::put('/quotations/{id}', [QuotationController::class, 'update']);
            Route::post('/quotations/{id}/status', [QuotationController::class, 'status']);
            Route::post('/quotations/{id}/send', [QuotationController::class, 'send']);
            Route::post('/quotations/{id}/convert', [QuotationController::class, 'convert']);
            Route::post('/quotations/{id}/discount/approve', [QuotationController::class, 'approveDiscount']);
            Route::post('/quotations/{id}/discount/reject', [QuotationController::class, 'rejectDiscount']);
            Route::post('/sales-orders', [SalesOrderController::class, 'store']);
            Route::patch('/sales-orders/{id}', [SalesOrderController::class, 'update']);
            Route::post('/sales-orders/{id}/confirm', [SalesOrderController::class, 'confirm']);

            // --- Period close: commands ---
            Route::post('/close/{month}/waivers', [PeriodCloseController::class, 'waive']);
            Route::post('/close/{month}/lock', [PeriodCloseController::class, 'lock']);
            Route::post('/close/{month}/reopen', [PeriodCloseController::class, 'reopen']);

            Route::put('/pricing/parameters', [PricingController::class, 'updateParameters']);
            Route::post('/pricing/calculate', [PricingController::class, 'calculate']);

            // --- Procurement: commands ---
            Route::post('/purchase-orders', [PurchaseOrderController::class, 'store']);
            Route::post('/purchase-orders/{id}/approve', [PurchaseOrderController::class, 'approve']);
            Route::post('/purchase-orders/{id}/cancel', [PurchaseOrderController::class, 'cancel']);
            Route::post('/purchase-orders/{id}/close', [PurchaseOrderController::class, 'close']);
            Route::post('/goods-receipts', [GoodsReceiptController::class, 'store']);
            Route::post('/qc/{id}', [GoodsReceiptController::class, 'qc']);
            Route::post('/requisitions', [RequisitionController::class, 'store']);
            Route::post('/requisitions/{id}/approve', [RequisitionController::class, 'approve']);
            Route::post('/requisitions/{id}/reject', [RequisitionController::class, 'reject']);
            Route::post('/requisitions/{id}/convert', [RequisitionController::class, 'convert']);
            Route::post('/rfqs', [RfqController::class, 'store']);
            Route::post('/rfqs/{id}/bids', [RfqController::class, 'storeBid']);
            Route::post('/rfqs/{id}/award', [RfqController::class, 'award']);

            // --- Payroll: commands ---
            Route::post('/employees', [EmployeeController::class, 'store']);
            Route::post('/leave', [LeaveController::class, 'store']);
            Route::post('/leave/{id}/approve', [LeaveController::class, 'approve']);
            Route::post('/leave/{id}/reject', [LeaveController::class, 'reject']);

            // --- Quality: commands ---
            Route::post('/quality/nonconformances', [QualityController::class, 'storeNonconformance']);
            Route::post('/quality/nonconformances/{id}/send-to-corrective-action', [QualityController::class, 'sendToCorrectiveAction']);
            Route::post('/quality/nonconformances/{id}/close', [QualityController::class, 'closeNonconformance']);
            Route::post('/quality/quarantine/reject', [QualityController::class, 'rejectQuarantine']);
            Route::post('/payroll/runs', [PayrollRunController::class, 'store']);
            Route::post('/payroll/runs/{id}/cap-overtime', [PayrollRunController::class, 'capOvertime']);
            Route::post('/payroll/runs/{id}/approve', [PayrollRunController::class, 'approve']);
            Route::post('/payroll/runs/{id}/post', [PayrollRunController::class, 'post']);
            Route::post('/payroll/runs/{id}/pay', [PayrollRunController::class, 'pay']);

            // --- Assets: commands ---
            Route::post('/assets', [AssetController::class, 'store']);
            Route::post('/assets/depreciation/{month}', [AssetController::class, 'postDepreciation']);

            // --- Treasury: commands ---
            Route::post('/imports/{type}', [ImportController::class, 'store']);
            Route::post('/bank-accounts', [BankAccountController::class, 'store']);
            Route::patch('/bank-accounts/{id}', [BankAccountController::class, 'update']);
            Route::post('/bank-accounts/{id}/opening-balance', [BankAccountController::class, 'openingBalance']);
            Route::post("/bank/imports", [BankImportController::class, "store"]);
            Route::post('/bank/lines/{id}/match', [BankLineController::class, 'match']);
            Route::post('/bank/lines/{id}/exclude', [BankLineController::class, 'exclude']);
            Route::post('/bank/lines/{id}/unmatch', [BankLineController::class, 'unmatch']);
            Route::post('/bank/reconciliations', [BankReconciliationController::class, 'store']);
            Route::post('/bank/reconciliations/{id}/approve', [BankReconciliationController::class, 'approve']);
            Route::post('/expenses', [ExpenseController::class, 'store']);
            Route::post('/transfers', [TransferController::class, 'store']);

            // --- Calendars + reports (16.9) ---
            Route::put('/calendars', [CalendarController::class, 'update']);
            Route::post('/calendars/holidays', [CalendarController::class, 'storeHoliday']);
            Route::delete('/calendars/holidays/{id}', [CalendarController::class, 'destroyHoliday']);
            Route::post('/tax/filings/{id}/record', [CalendarController::class, 'recordFiling']);
            Route::post('/reports/saved', [ReportController::class, 'storeSaved']);
            Route::delete('/reports/saved/{id}', [ReportController::class, 'destroySaved']);
            Route::post('/reports/favourites', [ReportController::class, 'toggleFavourite']);
        });
    });
});

