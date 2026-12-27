<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\BudgetController;
use App\Http\Controllers\CategorizationRuleController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\ExchangeRateController;
use App\Http\Controllers\InvestmentController;
use App\Http\Controllers\InvestmentHoldingController;
use App\Http\Controllers\InvestmentTransactionController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NotificationPreferenceController;
use App\Http\Controllers\OmiQuotationController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\RecurringTransactionController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SavingsGoalController;
use App\Http\Controllers\ScenarioController;
use App\Http\Controllers\ScenarioItemController;
use App\Http\Controllers\TagController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\TransactionImportExportController;
use App\Http\Middleware\ScanNotificationsAfterWrite;
use Illuminate\Support\Facades\Route;

Route::get('/auth/registration', [AuthController::class, 'registrationStatus'])->name('auth.registration');
Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:5,1')->name('auth.register');
Route::get('/auth/invitations/{token}', [AuthController::class, 'invitation'])->middleware('throttle:10,1')->name('auth.invitation');
Route::post('/auth/login', [AuthController::class, 'login'])->name('auth.login');
Route::post('/auth/two-factor-challenge', [AuthController::class, 'twoFactorChallenge'])->middleware('throttle:5,1')->name('auth.two-factor.challenge');
Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1')->name('password.email');
Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1')->name('password.update');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me'])->name('auth.me');
    Route::put('/auth/preferences', [AuthController::class, 'updatePreferences'])->name('auth.preferences.update');
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    // Rotte che verificano la password attuale: senza limite diventano un oracolo per indovinarla.
    Route::middleware('throttle:5,1')->group(function () {
        Route::put('/auth/password', [AuthController::class, 'updatePassword'])->name('auth.password.update');
        Route::post('/auth/logout-other-devices', [AuthController::class, 'logoutOtherDevices'])->name('auth.logout-other-devices');
        Route::post('/auth/two-factor', [AuthController::class, 'enableTwoFactor'])->name('auth.two-factor.enable');
        Route::post('/auth/two-factor/confirm', [AuthController::class, 'confirmTwoFactor'])->name('auth.two-factor.confirm');
        Route::delete('/auth/two-factor', [AuthController::class, 'disableTwoFactor'])->name('auth.two-factor.disable');
        Route::post('/auth/two-factor/recovery-codes', [AuthController::class, 'regenerateRecoveryCodes'])->name('auth.two-factor.recovery-codes');
    });

    Route::apiResource('invitations', InvitationController::class)
        ->only(['index', 'store', 'destroy'])
        ->middleware('can:admin');

    Route::get('exchange-rates', [ExchangeRateController::class, 'index'])->name('exchange-rates.index');
    Route::get('exchange-rates/convert', [ExchangeRateController::class, 'convert'])->name('exchange-rates.convert');

    Route::get('notification-preferences', [NotificationPreferenceController::class, 'show'])->name('notification-preferences.show');
    Route::post('notification-preferences/test-email', [NotificationPreferenceController::class, 'testEmail'])
        ->middleware('throttle:5,1')->name('notification-preferences.test-email');
    // Verifica la password attuale quando cambia l'indirizzo: stesso limite delle rotte sopra.
    Route::put('notification-preferences', [NotificationPreferenceController::class, 'update'])->name('notification-preferences.update')
        ->middleware(['throttle:5,1', ScanNotificationsAfterWrite::class]);

    Route::get('push-subscriptions/key', [PushSubscriptionController::class, 'key'])->name('push-subscriptions.key');
    Route::post('push-subscriptions', [PushSubscriptionController::class, 'store'])->name('push-subscriptions.store');
    Route::delete('push-subscriptions', [PushSubscriptionController::class, 'destroy'])->name('push-subscriptions.destroy');
    Route::post('push-subscriptions/test', [PushSubscriptionController::class, 'test'])->name('push-subscriptions.test');

    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
    Route::post('notifications/{id}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::delete('notifications/{id}', [NotificationController::class, 'destroy'])->name('notifications.destroy');

    Route::get('investments/overview', [InvestmentController::class, 'overview'])->name('investments.overview');
    Route::get('investments/lookup', [InvestmentController::class, 'lookup'])->middleware('throttle:10,1,prices-lookup')->name('investments.lookup');
    Route::get('investments/history', [InvestmentController::class, 'history'])->name('investments.history');
    Route::post('investments/refresh-prices', [InvestmentController::class, 'refreshPrices'])->middleware('throttle:2,1,prices-refresh')->name('investments.refresh-prices');
    Route::get('omi-quotations', [OmiQuotationController::class, 'index'])->name('omi-quotations.index');
    Route::post('omi-quotations/import', [OmiQuotationController::class, 'import'])->middleware('throttle:60,1,omi-import')->name('omi-quotations.import');
    Route::delete('omi-quotations/{semester}', [OmiQuotationController::class, 'destroy'])->where('semester', '\d{4}-(01|07)-01')->name('omi-quotations.destroy');
    Route::get('omi-quotations/zones', [OmiQuotationController::class, 'zones'])->name('omi-quotations.zones');
    Route::apiResource('investment-holdings', InvestmentHoldingController::class)
        ->parameter('investment-holdings', 'investment_holding');
    Route::apiResource('investment-holdings.transactions', InvestmentTransactionController::class)
        ->parameter('investment-holdings', 'investment_holding')
        ->parameter('transactions', 'transaction')
        ->only(['index', 'store', 'update', 'destroy'])
        ->scoped();

    Route::apiResource('accounts', AccountController::class);
    Route::apiResource('categories', CategoryController::class);
    Route::apiResource('tags', TagController::class);
    Route::get('transactions/export', [TransactionImportExportController::class, 'export'])
        ->name('transactions.export');
    Route::post('transactions/import/preview', [TransactionImportExportController::class, 'importPreview'])
        ->name('transactions.import.preview');
    Route::post('transactions/import', [TransactionImportExportController::class, 'importCommit'])
        ->name('transactions.import.commit')
        ->middleware(ScanNotificationsAfterWrite::class);
    Route::get('transactions/summary', [TransactionController::class, 'summary'])->name('transactions.summary');
    Route::post('transactions/bulk', [TransactionController::class, 'bulk'])
        ->name('transactions.bulk')
        ->middleware(ScanNotificationsAfterWrite::class);
    Route::apiResource('transactions', TransactionController::class)->middleware(ScanNotificationsAfterWrite::class);
    Route::get('budgets/alerts', [BudgetController::class, 'alerts'])->name('budgets.alerts');
    Route::post('budgets/copy', [BudgetController::class, 'copy'])->name('budgets.copy')->middleware(ScanNotificationsAfterWrite::class);
    Route::apiResource('budgets', BudgetController::class)->middleware(ScanNotificationsAfterWrite::class);
    Route::apiResource('recurring-transactions', RecurringTransactionController::class)
        ->parameter('recurring-transactions', 'recurring_transaction');
    Route::post('categorization-rules/apply', [CategorizationRuleController::class, 'apply'])
        ->name('categorization-rules.apply')
        ->middleware(ScanNotificationsAfterWrite::class);
    Route::apiResource('categorization-rules', CategorizationRuleController::class)
        ->parameter('categorization-rules', 'categorization_rule');
    Route::post('transactions/import/preview-predictions', [TransactionImportExportController::class, 'importPreviewPredictions'])
        ->name('transactions.import.preview-predictions');

    Route::apiResource('savings-goals', SavingsGoalController::class)
        ->parameter('savings-goals', 'savings_goal')
        ->middleware(ScanNotificationsAfterWrite::class);

    Route::apiResource('scenarios', ScenarioController::class);
    Route::apiResource('scenarios.items', ScenarioItemController::class)
        ->parameter('items', 'item')
        ->scoped();

    Route::prefix('reports')->controller(ReportController::class)->group(function () {
        Route::get('summary', 'summary')->name('reports.summary');
        Route::get('by-category', 'byCategory')->name('reports.by-category');
        Route::get('by-tag', 'byTag')->name('reports.by-tag');
        Route::get('timeline', 'timeline')->name('reports.timeline');
        Route::get('net-worth', 'netWorth')->name('reports.net-worth');
        Route::get('period-comparison', 'periodComparison')->name('reports.period-comparison');
        Route::get('category-trend', 'categoryTrend')->name('reports.category-trend');
        Route::get('category-matrix', 'categoryMatrix')->name('reports.category-matrix');
        Route::get('top-transactions', 'topTransactions')->name('reports.top-transactions');
        Route::get('cash-flow-forecast', 'cashFlowForecast')->name('reports.cash-flow-forecast');
        Route::get('expense-forecast/compare', 'expenseForecastCompare')->name('reports.expense-forecast.compare');
        Route::get('expense-forecast', 'expenseForecast')->name('reports.expense-forecast');
    });
});
