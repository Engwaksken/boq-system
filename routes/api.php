<?php

use App\Http\Controllers\Api\AiProviderController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BoqController;
use App\Http\Controllers\Api\BoqPricingJobController;
use App\Http\Controllers\Api\BoqSignatureController;
use App\Http\Controllers\Api\BoqSignedDocumentController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\ExpenseReceiptController;
use App\Http\Controllers\Api\FaqController;
use App\Http\Controllers\Api\HardwareCategoryController;
use App\Http\Controllers\Api\HardwarePriceController;
use App\Http\Controllers\Api\InvitationController;
use App\Http\Controllers\Api\Mcp\McpToolController;
use App\Http\Controllers\Api\MobileConfigController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PlanController;
use App\Http\Controllers\Api\PriceInsightsController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ProxySubscriptionController;
use App\Http\Controllers\Api\QuotationController;
use App\Http\Controllers\Api\RateController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\TopupController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and assigned to the "api"
| middleware group. Enjoy building your API!
|
*/

Route::prefix('v1')->group(function () {

    // Public routes
    Route::post('auth/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
    Route::post('auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');

    // Public configuration consumed by the Flutter app (splash, login, legal).
    Route::get('mobile-config', MobileConfigController::class)->middleware('throttle:60,1');

    // Public plans listing
    Route::get('plans', [PlanController::class, 'index'])->middleware('throttle:60,1');

    // Provider callbacks are never trusted as payment proof; the controller re-queries the configured provider.
    Route::post('payment-webhooks/{gatewayCode}', [PaymentController::class, 'webhook'])->middleware('throttle:120,1');

    // Authenticated routes
    Route::middleware('auth:sanctum')->group(function () {

        // Dedicated service-token boundary for MCP. Only whitelisted read/calculation tools are dispatched.
        Route::post('mcp/tools/{tool}', McpToolController::class)->middleware('throttle:60,1');

        // Auth
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('api.v1.auth.logout');
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::get('faqs', [\App\Http\Controllers\Api\PublishedFaqController::class, 'index'])->middleware('throttle:60,1');
        Route::get('company-profile', [\App\Http\Controllers\Api\CompanyProfileController::class, 'show']);
        Route::post('company-profile', [\App\Http\Controllers\Api\CompanyProfileController::class, 'update'])->middleware('throttle:20,1');
        Route::put('auth/profile', [AuthController::class, 'updateProfile']);
        Route::post('auth/avatar', [AuthController::class, 'updateAvatar'])->middleware('throttle:20,1');
        Route::delete('auth/avatar', [AuthController::class, 'deleteAvatar']);

        // Invitation acceptance is available to authenticated, unverified invitees.
        Route::post('invitations/accept', [InvitationController::class, 'accept'])
            ->middleware('throttle:5,1')
            ->name('api.v1.invitations.accept');

        // Organisation business routes require a verified account.
        Route::middleware('verified')->group(function () {
            Route::prefix('project-assignments')->group(function () {
                Route::get('options', [\App\Http\Controllers\Api\ProjectAssignmentController::class, 'options']);
                Route::get('/', [\App\Http\Controllers\Api\ProjectAssignmentController::class, 'index']);
                Route::post('/', [\App\Http\Controllers\Api\ProjectAssignmentController::class, 'store'])->middleware('throttle:10,1');
                Route::delete('{assignment}', [\App\Http\Controllers\Api\ProjectAssignmentController::class, 'destroy'])->middleware('throttle:10,1');
            });
            Route::prefix('invitations')->name('api.v1.invitations.')->group(function () {
                Route::get('/roles', [InvitationController::class, 'roles'])->middleware('throttle:60,1')->name('roles');
                Route::get('/', [InvitationController::class, 'index'])->name('index');
                Route::post('/', [InvitationController::class, 'store'])->middleware('throttle:10,1')->name('store');
                Route::get('/{invitation}', [InvitationController::class, 'show'])->name('show');
                Route::put('/{invitation}', [InvitationController::class, 'update'])->middleware('throttle:10,1')->name('update');
                Route::delete('/{invitation}', [InvitationController::class, 'destroy'])->middleware('throttle:10,1')->name('destroy');
            });

            Route::prefix('expenses')->name('api.v1.expenses.')->group(function () {
                Route::get('/projects', [ExpenseController::class, 'projects'])->middleware('throttle:60,1')->name('projects');
                Route::get('/', [ExpenseController::class, 'index'])->name('index');
                Route::post('/', [ExpenseController::class, 'store'])->middleware('throttle:10,1')->name('store');
                Route::post('/extract', [ExpenseController::class, 'extract'])->middleware('throttle:10,1')->name('extract');
                Route::get('/{expense}', [ExpenseController::class, 'show'])->name('show');
                Route::put('/{expense}', [ExpenseController::class, 'update'])->middleware('throttle:10,1')->name('update');
                Route::post('/{expense}/receipts', [ExpenseReceiptController::class, 'store'])
                    ->middleware('throttle:10,1')
                    ->name('receipts.store');
            });

            // Follow-ups and site notes (project comments with photos) from the phone.
            Route::get('follow-ups', [\App\Http\Controllers\Api\FieldController::class, 'followUps'])->middleware('throttle:120,1,field-read')->name('api.v1.follow-ups.index');
            Route::post('follow-ups/{followUp}/status', [\App\Http\Controllers\Api\FieldController::class, 'followUpStatus'])->middleware('throttle:60,1,field-write')->name('api.v1.follow-ups.status');
            Route::get('projects/{project}/follow-up-options', [\App\Http\Controllers\Api\FieldController::class, 'followUpOptions'])->middleware('throttle:120,1,field-read')->name('api.v1.follow-ups.options');
            Route::post('projects/{project}/follow-ups', [\App\Http\Controllers\Api\FieldController::class, 'storeFollowUp'])->middleware('throttle:60,1,field-write')->name('api.v1.follow-ups.store');
            Route::get('projects/{project}/notes', [\App\Http\Controllers\Api\FieldController::class, 'notes'])->middleware('throttle:120,1,field-read')->name('api.v1.notes.index');
            Route::post('projects/{project}/notes', [\App\Http\Controllers\Api\FieldController::class, 'storeNote'])->middleware('throttle:60,1,field-write')->name('api.v1.notes.store');
            Route::post('notes/{comment}/photos', [\App\Http\Controllers\Api\FieldController::class, 'storeNotePhoto'])->middleware('throttle:60,1,field-write')->name('api.v1.notes.photos.store');
            Route::get('note-photos/{photo}', [\App\Http\Controllers\Api\FieldController::class, 'notePhoto'])->middleware('throttle:120,1,field-read')->name('api.v1.note-photos.show');

            Route::get('expense-receipts/{receipt}/download', [ExpenseReceiptController::class, 'download'])
                ->middleware('throttle:30,1')
                ->name('api.v1.expense-receipts.download');
        });

        // Notifications
        Route::get('notifications', [NotificationController::class, 'index']);
        Route::post('notifications/{notification}/read', [NotificationController::class, 'markAsRead']);

        // Dashboard
        Route::get('dashboard', [DashboardController::class, 'index'])
            ->middleware('verified')
            ->name('api.v1.dashboard');

        // FAQ administration (also authorized by FaqPolicy in the controller).
        Route::middleware('role:super-admin')->prefix('admin/faqs')->name('api.v1.admin.faqs.')->group(function () {
            Route::get('/', [FaqController::class, 'index'])->name('index');
            Route::post('/', [FaqController::class, 'store'])->middleware('throttle:10,1')->name('store');
            Route::put('/{faq}', [FaqController::class, 'update'])->middleware('throttle:10,1')->name('update');
        });

        Route::middleware(['permission:boq.edit', 'entitlement:boq.management'])->group(function () {
            Route::post('boqs', [BoqController::class, 'store'])
                ->middleware('throttle:10,1')
                ->name('api.v1.boqs.store');
            Route::post('boqs/{boq}/estimates', [BoqController::class, 'uploadEstimates'])
                ->middleware('throttle:10,1')
                ->name('api.v1.boqs.estimates.upload');
            Route::post('boqs/{boq}/items/bulk-review', [BoqController::class, 'bulkReview'])
                ->middleware('throttle:30,1')
                ->name('api.v1.boqs.items.bulk-review');
            Route::post('boqs/{boq}/locations/use', [BoqController::class, 'useLocation'])
                ->middleware('throttle:30,1')
                ->name('api.v1.boqs.locations.use');
            Route::patch('boqs/{boq}', [BoqController::class, 'update'])
                ->middleware('throttle:30,1')
                ->name('api.v1.boqs.update');
            Route::delete('boqs/{boq}', [BoqController::class, 'destroy'])
                ->middleware('throttle:10,1')
                ->name('api.v1.boqs.destroy');
        });

        Route::middleware(['permission:boq.view', 'entitlement:boq.management'])->group(function () {
            Route::get('boqs', [BoqController::class, 'index'])->name('api.v1.boqs.index');
            Route::get('boqs/{boq}', [BoqController::class, 'show'])->name('api.v1.boqs.show');
            Route::get('boqs/{boq}/items', [BoqController::class, 'items'])->name('api.v1.boqs.items');
            Route::get('boqs/{boq}/locations', [BoqController::class, 'locations'])->name('api.v1.boqs.locations');
            Route::get('boqs/{boq}/locations/compare', [BoqController::class, 'compareLocations'])->name('api.v1.boqs.locations.compare');
            Route::get('boqs/{boq}/estimates/template', [BoqController::class, 'estimatesTemplate'])->name('api.v1.boqs.estimates.template');
            Route::get('boqs/{boq}/pdf', [BoqController::class, 'pdf'])
                ->middleware('throttle:10,1')
                ->name('api.v1.boqs.pdf');
            Route::post('boqs/{boq}/share/email', [BoqController::class, 'shareEmail'])->middleware('throttle:10,1')->name('api.v1.boqs.share.email');
            Route::get('boqs/{boq}/share/link', [BoqController::class, 'shareLink'])->middleware('throttle:30,1')->name('api.v1.boqs.share.link');
            Route::get('boq-items/{boqItem}', [BoqController::class, 'item'])
                ->name('api.v1.boq-items.show');
            Route::get('boq-items/{boqItem}/price-history', [BoqController::class, 'priceHistory'])
                ->name('api.v1.boq-items.price-history');
            Route::get('boqs/{boq}/price-check', [PriceInsightsController::class, 'boqPriceCheck'])
                ->name('api.v1.boqs.price-check');
        });

        Route::middleware(['permission:boq.edit', 'entitlement:boq.management', 'entitlement:boq.import.excel,boq_imports'])
            ->group(function () {
                Route::post('boqs/{boq}/process', [BoqController::class, 'process'])
                    ->middleware('throttle:5,1')
                    ->name('api.v1.boqs.process');
            });
        // AI pricing spends provider credit: paid feature, rate limited.
        Route::middleware(['permission:boq.edit', 'entitlement:boq.management'])->group(function () {
            Route::post('boqs/{boq}/price-all', [BoqController::class, 'priceAll'])->middleware('throttle:5,1')->name('api.v1.boqs.price-all');
            Route::post('boqs/{boq}/pricing-batches', [BoqController::class, 'startPricingBatch'])->middleware('throttle:5,1')->name('api.v1.boqs.pricing-batches.store');
            Route::post('boq-items/{boqItem}/price', [BoqController::class, 'price'])->middleware('throttle:30,1')->name('api.v1.boq-items.price');
        });
        Route::get('pricing-batches/{batch}', [BoqController::class, 'pricingBatch'])->name('api.v1.pricing-batches.show');
        Route::get('boqs/{boq}/pricing-history/{location}', [BoqController::class, 'pricingHistory'])->name('api.v1.boqs.pricing-history.location');
        Route::get('boqs/{boq}/pricing-history', [BoqController::class, 'pricingHistory'])->name('api.v1.boqs.pricing-history');

        // BOQ signatures and signed copies (authorised per BOQ with BoqPolicy view/update).
        Route::middleware('entitlement:boq.management')->group(function () {
            Route::get('boqs/{boq}/signatures', [BoqSignatureController::class, 'index'])->name('api.v1.boqs.signatures.index');
            Route::post('boqs/{boq}/signatures', [BoqSignatureController::class, 'store'])
                ->middleware('throttle:20,1')
                ->name('api.v1.boqs.signatures.store');
            Route::post('boqs/{boq}/signatures/client-request', [BoqSignatureController::class, 'requestClient'])
                ->middleware('throttle:10,1')
                ->name('api.v1.boqs.signatures.client-request');
            Route::delete('boqs/{boq}/signatures/client-request', [BoqSignatureController::class, 'cancelClientRequest'])
                ->name('api.v1.boqs.signatures.client-request.cancel');
            Route::delete('boqs/{boq}/signatures/{role}', [BoqSignatureController::class, 'destroy'])
                ->whereIn('role', \App\Models\BoqSignature::ROLES)
                ->name('api.v1.boqs.signatures.destroy');

            Route::get('boqs/{boq}/signed-documents', [BoqSignedDocumentController::class, 'index'])->name('api.v1.boqs.signed-documents.index');
            Route::post('boqs/{boq}/signed-documents', [BoqSignedDocumentController::class, 'store'])
                ->middleware('throttle:10,1')
                ->name('api.v1.boqs.signed-documents.store');
            Route::get('boqs/{boq}/signed-documents/{document}/download', [BoqSignedDocumentController::class, 'download'])
                ->middleware('throttle:30,1')
                ->name('api.v1.boqs.signed-documents.download');
            Route::delete('boqs/{boq}/signed-documents/{document}', [BoqSignedDocumentController::class, 'destroy'])
                ->name('api.v1.boqs.signed-documents.destroy');
        });

        // BOQ Pricing Jobs
        Route::middleware(['permission:boq.edit', 'entitlement:boq.management'])->group(function () {
            Route::post('boqs/{boq}/pricing-jobs', [BoqPricingJobController::class, 'store'])
                ->middleware('throttle:10,1')
                ->name('api.v1.boqs.pricing-jobs.store');
        });

        Route::middleware(['permission:boq.view', 'entitlement:boq.management'])->group(function () {
            Route::get('pricing-jobs/{job}', [BoqPricingJobController::class, 'show'])
                ->name('api.v1.pricing-jobs.show');
            Route::get('pricing-jobs/{job}/progress', [BoqPricingJobController::class, 'progress'])
                ->name('api.v1.pricing-jobs.progress');
        });

        Route::middleware(['permission:boq.edit', 'entitlement:boq.management'])->group(function () {
            Route::post('pricing-jobs/{job}/start', [BoqPricingJobController::class, 'start'])
                ->name('api.v1.pricing-jobs.start');
            Route::post('pricing-jobs/{job}/next-batch', [BoqPricingJobController::class, 'nextBatch'])
                ->name('api.v1.pricing-jobs.next-batch');
            Route::post('pricing-jobs/{job}/pause', [BoqPricingJobController::class, 'pause'])
                ->name('api.v1.pricing-jobs.pause');
            Route::post('pricing-jobs/{job}/resume', [BoqPricingJobController::class, 'resume'])
                ->name('api.v1.pricing-jobs.resume');
            Route::post('pricing-jobs/{job}/cancel', [BoqPricingJobController::class, 'cancel'])
                ->name('api.v1.pricing-jobs.cancel');
            Route::post('pricing-jobs/{job}/retry-failed', [BoqPricingJobController::class, 'retryFailed'])
                ->name('api.v1.pricing-jobs.retry-failed');
            Route::post('pricing-jobs/{job}/lock', [BoqPricingJobController::class, 'lock'])
                ->name('api.v1.pricing-jobs.lock');
            Route::post('pricing-jobs/{job}/unlock', [BoqPricingJobController::class, 'unlock'])
                ->name('api.v1.pricing-jobs.unlock');
        });

        // Supplier & factory ratings (top 10, performance charts, rating)
        Route::middleware('permission:hardware-prices.view')->prefix('supplier-ratings')->group(function () {
            Route::get('leaderboard', [\App\Http\Controllers\Api\SupplierRatingController::class, 'leaderboard'])->name('api.v1.supplier-ratings.leaderboard');
            Route::get('summary', [\App\Http\Controllers\Api\SupplierRatingController::class, 'summary'])->name('api.v1.supplier-ratings.summary');
            Route::get('mine', [\App\Http\Controllers\Api\SupplierRatingController::class, 'mine'])->name('api.v1.supplier-ratings.mine');
            Route::get('suppliers', [\App\Http\Controllers\Api\SupplierRatingController::class, 'suppliers'])->name('api.v1.supplier-ratings.suppliers');
            Route::get('suppliers/{supplier}', [\App\Http\Controllers\Api\SupplierRatingController::class, 'show'])->name('api.v1.supplier-ratings.show');
            Route::post('suppliers/{supplier}', [\App\Http\Controllers\Api\SupplierRatingController::class, 'store'])->middleware('throttle:30,1')->name('api.v1.supplier-ratings.store');
            Route::patch('{rating}/visibility', [\App\Http\Controllers\Api\SupplierRatingController::class, 'visibility'])->name('api.v1.supplier-ratings.visibility');
        });

        // Hardware Prices
        // Category filter is available to any authenticated user (mobile client filter dropdown).
        Route::get('hardware-prices/categories', [HardwarePriceController::class, 'categories']);
        Route::get('categories', [\App\Http\Controllers\Api\CategoryController::class, 'index']);
        // Before hardware-prices/{hardwarePrice}, which would otherwise catch it.
        Route::get('hardware-prices/fetch-status', [HardwarePriceController::class, 'fetchStatus'])
            ->middleware('permission:hardware-prices.manage');
        Route::middleware('permission:hardware-prices.view')->group(function () {
            Route::get('hardware-prices', [HardwarePriceController::class, 'index']);
            Route::get('hardware-prices/statistics', [HardwarePriceController::class, 'statistics']);
            Route::get('hardware-prices/filters', [HardwarePriceController::class, 'filters']);
            Route::get('hardware-prices/recommendations', [HardwarePriceController::class, 'recommendations']);
            Route::post('hardware-prices/compare', [HardwarePriceController::class, 'compare']);
            // Latest change of every visible price (before {hardwarePrice}, which would catch it).
            Route::get('hardware-prices/changes', [PriceInsightsController::class, 'changes'])->name('api.v1.hardware-prices.changes');
            Route::get('hardware-prices/{hardwarePrice}', [HardwarePriceController::class, 'show']);
            Route::get('hardware-prices/{hardwarePrice}/history', [HardwarePriceController::class, 'history']);
            Route::get('hardware-prices/{hardwarePrice}/monthly', [PriceInsightsController::class, 'monthly'])->name('api.v1.hardware-prices.monthly');
            Route::get('boq-items/{boqItem}/matches', [HardwarePriceController::class, 'matchBoqItem']);
            Route::post('boq-items/{boqItem}/apply-price', [HardwarePriceController::class, 'applyPrice']);
        });

        Route::middleware('permission:hardware-prices.manage')->group(function () {
            Route::post('hardware-prices/fetch', [HardwarePriceController::class, 'fetchNow'])
                ->middleware('throttle:5,1')
                ->name('api.v1.hardware-prices.fetch');
        });

        // AI Providers
        Route::middleware('permission:hardware-prices.view')->group(function () {
            Route::get('ai-providers', [AiProviderController::class, 'index'])->name('api.v1.ai-providers.index');
            Route::get('ai-providers/{provider}', [AiProviderController::class, 'show'])->name('api.v1.ai-providers.show');
        });

        Route::middleware('permission:hardware-prices.manage')->group(function () {
            Route::post('ai-providers', [AiProviderController::class, 'store'])->middleware('throttle:10,1')->name('api.v1.ai-providers.store');
            Route::put('ai-providers/{provider}', [AiProviderController::class, 'update'])->middleware('throttle:10,1')->name('api.v1.ai-providers.update');
            Route::delete('ai-providers/{provider}', [AiProviderController::class, 'destroy'])->middleware('throttle:10,1')->name('api.v1.ai-providers.destroy');
            Route::post('ai-providers/{provider}/test', [AiProviderController::class, 'test'])->middleware('throttle:30,1')->name('api.v1.ai-providers.test');
            Route::post('ai-providers/{provider}/set-default', [AiProviderController::class, 'setDefault'])->middleware('throttle:10,1')->name('api.v1.ai-providers.set-default');
        });

        // Hardware Categories
        Route::middleware('permission:hardware-prices.view')->group(function () {
            Route::get('hardware-categories', [HardwareCategoryController::class, 'index'])->name('api.v1.hardware-categories.index');
            Route::get('hardware-categories/{category}', [HardwareCategoryController::class, 'show'])->name('api.v1.hardware-categories.show');
        });

        Route::middleware('permission:hardware-prices.manage')->group(function () {
            Route::post('hardware-categories', [HardwareCategoryController::class, 'store'])->middleware('throttle:10,1')->name('api.v1.hardware-categories.store');
            Route::put('hardware-categories/{category}', [HardwareCategoryController::class, 'update'])->middleware('throttle:10,1')->name('api.v1.hardware-categories.update');
            Route::delete('hardware-categories/{category}', [HardwareCategoryController::class, 'destroy'])->middleware('throttle:10,1')->name('api.v1.hardware-categories.destroy');
            Route::post('hardware-categories/{category}/toggle-active', [HardwareCategoryController::class, 'toggleActive'])->middleware('throttle:10,1')->name('api.v1.hardware-categories.toggle-active');
        });

        // Plans
        Route::get('plans/{plan}', [PlanController::class, 'show']);

        // Rate Library
        Route::middleware('permission:rates.view')->group(function () {
            Route::get('rates', [RateController::class, 'index'])->name('api.v1.rates.index');
            Route::get('rates/{rate}', [RateController::class, 'show'])->name('api.v1.rates.show');
            Route::get('boq-items/{boqItem}/rate-suggestions', [RateController::class, 'suggestions'])
                ->name('api.v1.boq-items.rate-suggestions');
        });

        Route::middleware('permission:rates.manage')->group(function () {
            Route::post('rates', [RateController::class, 'store'])->middleware('throttle:10,1')->name('api.v1.rates.store');
            Route::put('rates/{rate}', [RateController::class, 'update'])->middleware('throttle:10,1')->name('api.v1.rates.update');
            Route::post('rates/{rate}/approve', [RateController::class, 'approve'])->name('api.v1.rates.approve');
            Route::post('rates/{rate}/reject', [RateController::class, 'reject'])->name('api.v1.rates.reject');
        });

        // Suppliers
        Route::middleware('permission:suppliers.view')->group(function () {
            Route::get('suppliers', [SupplierController::class, 'index'])->name('api.v1.suppliers.index');
            Route::get('suppliers/{supplier}', [SupplierController::class, 'show'])->name('api.v1.suppliers.show');
        });

        Route::middleware('permission:suppliers.manage')->group(function () {
            Route::post('suppliers', [SupplierController::class, 'store'])->middleware('throttle:10,1')->name('api.v1.suppliers.store');
            Route::put('suppliers/{supplier}', [SupplierController::class, 'update'])->middleware('throttle:10,1')->name('api.v1.suppliers.update');
            Route::delete('suppliers/{supplier}', [SupplierController::class, 'destroy'])->name('api.v1.suppliers.destroy');
        });

        // Quotations
        Route::middleware('permission:quotations.view')->group(function () {
            Route::get('quotations', [QuotationController::class, 'index'])->name('api.v1.quotations.index');
            Route::get('quotations/{quotation}', [QuotationController::class, 'show'])->name('api.v1.quotations.show');
        });

        Route::middleware('permission:quotations.manage')->group(function () {
            Route::post('quotations', [QuotationController::class, 'store'])->middleware('throttle:10,1')->name('api.v1.quotations.store');
            Route::put('quotations/{quotation}', [QuotationController::class, 'store'])->middleware('throttle:10,1')->name('api.v1.quotations.update');
            Route::post('quotations/{quotation}/review', [QuotationController::class, 'review'])->name('api.v1.quotations.review');
            Route::post('quotations/{quotation}/items/{item}/approve', [QuotationController::class, 'approveLine'])
                ->name('api.v1.quotations.items.approve');
            Route::post('quotations/{quotation}/accept', [QuotationController::class, 'accept'])->name('api.v1.quotations.accept');
            Route::post('quotations/{quotation}/reject', [QuotationController::class, 'reject'])->name('api.v1.quotations.reject');
        });

        // Payments
        Route::get('payment-gateways', [PaymentController::class, 'gateways']);
        Route::post('subscriptions/{subscription}/payments', [PaymentController::class, 'initiate'])->middleware('throttle:10,1');
        Route::post('transactions/{transaction}/verify', [PaymentController::class, 'verify'])->middleware('throttle:20,1');
        Route::get('transactions/{transaction}', [PaymentController::class, 'show']);
        Route::get('transactions/{transaction}/receipt', [PaymentController::class, 'receipt']);

        // Top-ups
        Route::get('topups', [TopupController::class, 'index'])->name('api.v1.topups.index');
        Route::get('topups/{topup}', [TopupController::class, 'show'])->name('api.v1.topups.show');
        Route::post('topups/{topup}/payments', [TopupController::class, 'initiate'])->middleware('throttle:10,1')->name('api.v1.topups.payments.initiate');

        // Subscriptions
        Route::get('subscriptions', [SubscriptionController::class, 'index']);
        Route::post('subscriptions', [SubscriptionController::class, 'store']);
        Route::get('subscriptions/current', [SubscriptionController::class, 'current']);
        Route::get('subscriptions/{subscription}', [SubscriptionController::class, 'show']);

        // Proxy Subscriptions (Admin only - Super Admin/Admin roles)
        Route::middleware('permission:subscriptions.view')->group(function () {
            Route::get('subscriptions/proxy/beneficiaries', [ProxySubscriptionController::class, 'searchBeneficiaries'])
                ->middleware('throttle:30,1')
                ->name('api.v1.proxy-subscriptions.beneficiaries');
            Route::get('subscriptions/proxy', [ProxySubscriptionController::class, 'index'])
                ->name('api.v1.proxy-subscriptions.index');
            Route::get('subscriptions/proxy/{subscription}', [ProxySubscriptionController::class, 'show'])
                ->name('api.v1.proxy-subscriptions.show');
        });

        Route::middleware('permission:subscriptions.manage')->group(function () {
            Route::post('subscriptions/proxy', [ProxySubscriptionController::class, 'store'])
                ->middleware('throttle:10,1')
                ->name('api.v1.proxy-subscriptions.store');
            Route::post('subscriptions/proxy/{subscription}/payments', [ProxySubscriptionController::class, 'initiatePayment'])
                ->middleware('throttle:10,1')
                ->name('api.v1.proxy-subscriptions.payments.initiate');
            Route::post('transactions/proxy/{transaction}/verify', [ProxySubscriptionController::class, 'verifyPayment'])
                ->middleware('throttle:20,1')
                ->name('api.v1.proxy-transactions.verify');
            Route::post('subscriptions/proxy/{subscription}/cancel', [ProxySubscriptionController::class, 'cancel'])
                ->middleware('throttle:10,1')
                ->name('api.v1.proxy-subscriptions.cancel');
        });

        // Projects (requires project.view permission)
        Route::middleware('permission:projects.view')->group(function () {
            Route::get('projects', [ProjectController::class, 'index']);
            Route::get('projects/{project}', [ProjectController::class, 'show']);
        });

        // Project creation (requires project.create permission)
        Route::middleware('permission:projects.create')->group(function () {
            Route::post('projects', [ProjectController::class, 'store']);
        });

        // Project management (requires project.edit permission)
        Route::middleware('permission:projects.edit')->group(function () {
            Route::put('projects/{project}', [ProjectController::class, 'update']);
            Route::delete('projects/{project}', [ProjectController::class, 'destroy']);
        });
    });
});
