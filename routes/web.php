<?php

use App\Http\Controllers\AcceptWorkspaceInvitationController;
use App\Http\Controllers\AccountAnalyticsController;
use App\Http\Controllers\Admin\AdminContentController;
use App\Http\Controllers\Admin\AdminContentEditController;
use App\Http\Controllers\Admin\AdminCustomDomainEditController;
use App\Http\Controllers\Admin\AdminCustomPageController;
use App\Http\Controllers\Admin\AdminFileController;
use App\Http\Controllers\Admin\AdminHomeController;
use App\Http\Controllers\Admin\AdminInsightsController;
use App\Http\Controllers\Admin\AdminLocalizationController;
use App\Http\Controllers\Admin\AdminNotificationController;
use App\Http\Controllers\Admin\AdminOperationLogController;
use App\Http\Controllers\Admin\AdminPayPalPlanController;
use App\Http\Controllers\Admin\AdminPlanController;
use App\Http\Controllers\Admin\AdminPlanPriceController;
use App\Http\Controllers\Admin\AdminRoleController;
use App\Http\Controllers\Admin\AdminSettingActionController;
use App\Http\Controllers\Admin\AdminSettingController;
use App\Http\Controllers\Admin\AdminSettingOptionController;
use App\Http\Controllers\Admin\AdminSubscriptionController;
use App\Http\Controllers\Admin\AdminUserActionController;
use App\Http\Controllers\Admin\AdminUserIndexController;
use App\Http\Controllers\Admin\AdminUserShowController;
use App\Http\Controllers\AnalyticsEventController;
use App\Http\Controllers\AnalyticsEventDefinitionController;
use App\Http\Controllers\AnalyticsExportController;
use App\Http\Controllers\ApiKeyController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Billing\CashierWebhookController;
use App\Http\Controllers\Billing\CheckoutController;
use App\Http\Controllers\Billing\CheckoutResultController;
use App\Http\Controllers\Billing\PaymentCheckoutController;
use App\Http\Controllers\Billing\PayPalCheckoutController;
use App\Http\Controllers\Billing\PayPalWebhookController;
use App\Http\Controllers\Billing\PortalController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\BioContentBlockController;
use App\Http\Controllers\BioContentMediaPreviewController;
use App\Http\Controllers\BioLinkController;
use App\Http\Controllers\BioPageController;
use App\Http\Controllers\BioPageInsightsController;
use App\Http\Controllers\ContentMediaController;
use App\Http\Controllers\CustomDomainController;
use App\Http\Controllers\CustomDomainVerificationController;
use App\Http\Controllers\DomainChallengeController;
use App\Http\Controllers\FolderController;
use App\Http\Controllers\HomePageController;
use App\Http\Controllers\LinkAccessController;
use App\Http\Controllers\LinkController;
use App\Http\Controllers\LinkCsvController;
use App\Http\Controllers\LinkInsightsController;
use App\Http\Controllers\LinkOverlayController;
use App\Http\Controllers\LinkPageBlockController;
use App\Http\Controllers\LinkPageController;
use App\Http\Controllers\LinkPageInsightsController;
use App\Http\Controllers\LinkPageItemController;
use App\Http\Controllers\LinkPageLeadController;
use App\Http\Controllers\LinkPageVariantController;
use App\Http\Controllers\LinkQrCodeController;
use App\Http\Controllers\LinkRevisionController;
use App\Http\Controllers\LinkTagController;
use App\Http\Controllers\NotificationCenterController;
use App\Http\Controllers\PlatformMediaController;
use App\Http\Controllers\PricingController;
use App\Http\Controllers\PublicBioContentBlockController;
use App\Http\Controllers\PublicBioContentMediaController;
use App\Http\Controllers\PublicBioLinkController;
use App\Http\Controllers\PublicBioPageController;
use App\Http\Controllers\PublicCustomPageController;
use App\Http\Controllers\PublicLinkController;
use App\Http\Controllers\PublicLinkOverlayController;
use App\Http\Controllers\PublicLinkPageController;
use App\Http\Controllers\PublicLinkPageItemController;
use App\Http\Controllers\PublicLinkPageLeadController;
use App\Http\Controllers\PublicQrCodeController;
use App\Http\Controllers\QrAccessController;
use App\Http\Controllers\QrCampaignController;
use App\Http\Controllers\QrCodeAssetController;
use App\Http\Controllers\QrCodeController;
use App\Http\Controllers\QrCodeCsvController;
use App\Http\Controllers\QrCodeInsightsController;
use App\Http\Controllers\TrackingConsentController;
use App\Http\Controllers\TrackingPixelController;
use App\Http\Controllers\WebhookController;
use App\Http\Controllers\WebhookDeliveryController;
use App\Http\Controllers\WorkspaceController;
use App\Http\Controllers\WorkspaceInvitationController;
use App\Http\Controllers\WorkspaceMemberController;
use App\Http\Controllers\WorkspaceSearchController;
use App\Http\Controllers\WorkspaceTransferController;
use App\Http\Middleware\EnsurePricingEnabled;
use App\Http\Middleware\ScopedAdminContent;
use App\Services\Settings\PlatformSettings;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Laravel\Cashier\Http\Controllers\PaymentController as CashierPaymentController;

Route::middleware('guest')->group(function (): void {
    Route::get('auth/google/redirect', [GoogleAuthController::class, 'redirect'])->name('google.redirect');
    Route::get('auth/google/callback', [GoogleAuthController::class, 'callback'])->name('google.callback');
});

Route::get('up', function (Request $request) {
    $exception = null;

    try {
        Event::dispatch(new DiagnosingHealth);
    } catch (Throwable $error) {
        if (app()->hasDebugModeEnabled()) {
            throw $error;
        }

        report($error);
        $exception = $error->getMessage();
    }

    $status = $exception === null ? 200 : 500;

    if ($request->expectsJson()) {
        return response()->json(['status' => $exception === null ? 'up' : 'down'], $status);
    }

    return response(View::file(base_path('vendor/laravel/framework/src/Illuminate/Foundation/resources/health-up.blade.php'), [
        'exception' => $exception,
    ]), status: $status);
})->name('health');

Route::get('/', HomePageController::class)->name('home');
Route::get('stripe/payment/{id}', [CashierPaymentController::class, 'show'])->name('cashier.payment');
Route::post('stripe/webhook', [CashierWebhookController::class, 'handleWebhook'])->name('cashier.webhook');
Route::post('paypal/webhook', PayPalWebhookController::class)->name('billing.paypal.webhook');
Route::get('pricing', PricingController::class)->middleware(EnsurePricingEnabled::class)->name('pricing');

Route::middleware(['auth', 'verified', 'active-account'])->group(function (): void {
    Route::get('dashboard', function (): RedirectResponse {
        $home = app(PlatformSettings::class)->resolved()['general']['dashboard_home'] ?? 'links';

        return to_route($home === 'analytics' ? 'analytics.index' : 'links.index');
    })->name('dashboard');
    Route::get('search', WorkspaceSearchController::class)->name('search.index');
    Route::get('notifications', [NotificationCenterController::class, 'index'])
        ->name('notifications.index');
    Route::post('notifications/{notification}/read', [NotificationCenterController::class, 'read'])
        ->name('notifications.read');
    Route::post('notifications/read-all', [NotificationCenterController::class, 'readAll'])
        ->name('notifications.read-all');
    Route::patch('notifications/preferences', [NotificationCenterController::class, 'updatePreferences'])
        ->name('notifications.preferences.update');
    Route::get('dashboard/links', [LinkController::class, 'index'])->name('links.index');
    Route::get('account-settings/workspaces', [WorkspaceController::class, 'index'])
        ->name('account-settings.workspaces');
    Route::post('workspaces', [WorkspaceController::class, 'store'])->name('workspaces.store');
    Route::post('workspaces/{workspace}/switch', [WorkspaceController::class, 'switch'])
        ->name('workspaces.switch');
    Route::get('workspaces/{workspace}/invitations', [WorkspaceInvitationController::class, 'index'])
        ->name('workspaces.invitations.index');
    Route::post('workspaces/{workspace}/invitations', [WorkspaceInvitationController::class, 'store'])
        ->name('workspaces.invitations.store');
    Route::post('workspaces/{workspace}/invitations/{invitation}/resend', [WorkspaceInvitationController::class, 'resend'])
        ->name('workspaces.invitations.resend');
    Route::delete('workspaces/{workspace}/invitations/{invitation}', [WorkspaceInvitationController::class, 'destroy'])
        ->name('workspaces.invitations.destroy');
    Route::patch('workspaces/{workspace}/members/{member}', [WorkspaceMemberController::class, 'update'])
        ->name('workspaces.members.update');
    Route::delete('workspaces/{workspace}/members/{member}', [WorkspaceMemberController::class, 'destroy'])
        ->name('workspaces.members.destroy');
    Route::post('workspaces/{workspace}/transfer', WorkspaceTransferController::class)
        ->name('workspaces.transfer');
    Route::get('dashboard/qr-codes', [QrCodeController::class, 'index'])->name('qr-codes.index');
    Route::get('dashboard/qr-codes/draft-preview.svg', [QrCodeAssetController::class, 'draftPreview'])
        ->name('qr-codes.draft-preview');
    Route::post('dashboard/qr-codes', [QrCampaignController::class, 'store'])->name('qr-codes.store');
    Route::patch('dashboard/qr-codes/{qrCode}', [QrCampaignController::class, 'update'])
        ->name('qr-codes.update');
    Route::delete('dashboard/qr-codes/{qrCode}', [QrCampaignController::class, 'destroy'])
        ->name('qr-codes.destroy');
    Route::get('dashboard/qr-codes/export', QrCodeCsvController::class)->name('qr-codes.export');
    Route::get('dashboard/qr-codes/insights', [QrCodeInsightsController::class, 'workspace'])
        ->name('qr-codes.insights');
    Route::get('dashboard/qr-codes/{qrCode}/preview.svg', [QrCodeAssetController::class, 'preview'])
        ->name('qr-codes.preview');
    Route::get('dashboard/qr-codes/{qrCode}/download/{format}', [QrCodeAssetController::class, 'download'])
        ->name('qr-codes.download');
    Route::get('dashboard/qr-codes/{qrCode}/insights', [QrCodeInsightsController::class, 'campaign'])
        ->name('qr-codes.campaign-insights');
    Route::get('account-settings/billing', [BillingController::class, 'index'])->name('billing.index');
    Route::patch('account-settings/billing/plan', [BillingController::class, 'selectFree'])->name('billing.plan.update');
    Route::get('billing/checkout/{plan:code}/{interval}', CheckoutController::class)
        ->whereIn('interval', ['month', 'year'])
        ->name('billing.checkout');
    Route::get('billing/checkout/success', [CheckoutResultController::class, 'success'])
        ->name('billing.checkout.success');
    Route::get('billing/checkout/cancel', [CheckoutResultController::class, 'cancel'])
        ->name('billing.checkout.cancel');
    Route::post('billing/checkout/abandon', [PaymentCheckoutController::class, 'abandon'])->name('billing.checkout.abandon');
    Route::post('billing/paypal/checkout/{plan:code}/{interval}', [PayPalCheckoutController::class, 'checkout'])
        ->whereIn('interval', ['month', 'year'])->name('billing.paypal.checkout');
    Route::get('billing/paypal/success', [CheckoutResultController::class, 'paypalSuccess'])->name('billing.paypal.success');
    Route::get('billing/paypal/cancelled', [CheckoutResultController::class, 'paypalCancelled'])->name('billing.paypal.cancelled');
    Route::post('billing/paypal/cancel', [PayPalCheckoutController::class, 'cancel'])->name('billing.paypal.cancel');
    Route::post('billing/paypal/refresh', [PayPalCheckoutController::class, 'refresh'])->name('billing.paypal.refresh');
    Route::get('billing/portal', PortalController::class)->name('billing.portal');
    Route::get('dashboard/custom-domains', [CustomDomainController::class, 'index'])->name('custom-domains.index');
    Route::get('dashboard/insights/custom-events', [AnalyticsEventDefinitionController::class, 'index'])
        ->name('analytics.custom-events.index');
    Route::post('dashboard/insights/custom-events', [AnalyticsEventDefinitionController::class, 'store'])
        ->name('analytics.custom-events.store');
    Route::patch('dashboard/insights/custom-events/{definition}/disable', [AnalyticsEventDefinitionController::class, 'disable'])
        ->name('analytics.custom-events.disable');
    Route::get('dashboard/insights/events', AnalyticsEventController::class)->name('analytics.events');
    Route::get('dashboard/insights/export', AnalyticsExportController::class)->name('analytics.export');
    Route::get('dashboard/insights', AccountAnalyticsController::class)->name('analytics.index');

    Route::get('account-settings/api-keys', [ApiKeyController::class, 'index'])->name('api-keys.index');
    Route::post('account-settings/api-keys', [ApiKeyController::class, 'store'])->name('api-keys.store');
    Route::delete('account-settings/api-keys/{token}', [ApiKeyController::class, 'destroy'])->name('api-keys.destroy');

    Route::get('account-settings/webhooks', [WebhookController::class, 'index'])->name('webhooks.index');
    Route::post('account-settings/webhooks', [WebhookController::class, 'store'])->name('webhooks.store');
    Route::patch('account-settings/webhooks/{webhook}', [WebhookController::class, 'update'])->name('webhooks.update');
    Route::post('account-settings/webhooks/{webhook}/rotate', [WebhookController::class, 'rotate'])->name('webhooks.rotate');
    Route::delete('account-settings/webhooks/{webhook}', [WebhookController::class, 'destroy'])->name('webhooks.destroy');
    Route::get('account-settings/webhooks/{webhook}/deliveries', [WebhookDeliveryController::class, 'index'])
        ->name('webhooks.deliveries.index');
    Route::post('account-settings/webhooks/{webhook}/deliveries/{delivery}/redeliver', [WebhookDeliveryController::class, 'redeliver'])
        ->name('webhooks.deliveries.redeliver');
    Route::get('dashboard/pixels', [TrackingPixelController::class, 'index'])->name('tracking-pixels.index');
    Route::post('dashboard/pixels', [TrackingPixelController::class, 'store'])->name('tracking-pixels.store');
    Route::patch('dashboard/pixels/{trackingPixel}', [TrackingPixelController::class, 'update'])
        ->name('tracking-pixels.update');
    Route::delete('dashboard/pixels/{trackingPixel}', [TrackingPixelController::class, 'destroy'])
        ->name('tracking-pixels.destroy');
    Route::post('dashboard/pixels/{trackingPixel}/rules', [TrackingPixelController::class, 'storeRule'])
        ->name('tracking-pixels.rules.store');
    Route::delete('dashboard/pixels/{trackingPixel}/rules/{trackingPixelRule}', [TrackingPixelController::class, 'destroyRule'])
        ->name('tracking-pixels.rules.destroy');
    Route::post('dashboard/custom-domains', [CustomDomainController::class, 'store'])->name('custom-domains.store');
    Route::post('dashboard/custom-domains/{customDomain}/verify', [CustomDomainVerificationController::class, 'verify'])
        ->name('custom-domains.verify');
    Route::post('dashboard/custom-domains/{customDomain}/reissue', [CustomDomainVerificationController::class, 'reissue'])
        ->name('custom-domains.reissue');
    Route::delete('dashboard/custom-domains/{customDomain}', [CustomDomainController::class, 'destroy'])
        ->name('custom-domains.destroy');

    Route::post('dashboard/links', [LinkController::class, 'store'])->name('links.store');

    Route::get('dashboard/links/export', [LinkCsvController::class, 'export'])->name('links.export');
    Route::post('dashboard/links/import', [LinkCsvController::class, 'import'])->name('links.import');
    Route::patch('dashboard/links/bulk', [LinkController::class, 'bulkAction'])->name('links.bulk-action');
    Route::get('dashboard/links/{link}/revisions', [LinkRevisionController::class, 'index'])
        ->name('links.revisions.index');
    Route::post('dashboard/links/{link}/revisions/{revision}/approve', [LinkRevisionController::class, 'approve'])
        ->name('links.revisions.approve');
    Route::post('dashboard/links/{link}/revisions/{revision}/reject', [LinkRevisionController::class, 'reject'])
        ->name('links.revisions.reject');
    Route::post('dashboard/link-tags', [LinkTagController::class, 'store'])->name('link-tags.store');
    Route::get('dashboard/links/{link}/insights', LinkInsightsController::class)->name('links.insights');
    Route::get('dashboard/links/{link}/qr-code.svg', LinkQrCodeController::class)->name('links.qr-code');
    Route::patch('dashboard/links/{link}', [LinkController::class, 'update'])->name('links.update');
    Route::get('dashboard/folders', [FolderController::class, 'index'])->name('folders.index');
    Route::post('dashboard/folders', [FolderController::class, 'store'])->name('folders.store');
    Route::delete('dashboard/folders', [FolderController::class, 'bulkDestroy'])->name('folders.bulk-destroy');
    Route::patch('dashboard/folders/{folder}', [FolderController::class, 'update'])->name('folders.update');
    Route::delete('dashboard/folders/{folder}', [FolderController::class, 'destroy'])->name('folders.destroy');
    Route::delete('dashboard/links/{link}', [LinkController::class, 'destroy'])->name('links.destroy');

    Route::get('dashboard/biolinks', [BioPageController::class, 'index'])->name('bio-pages.index');
    Route::post('dashboard/biolinks', [BioPageController::class, 'store'])->name('bio-pages.store');
    Route::get('dashboard/biolinks/{bioPage}', [BioPageController::class, 'show'])->name('bio-pages.show');
    Route::get('dashboard/biolinks/{bioPage}/insights', BioPageInsightsController::class)
        ->name('bio-pages.insights');
    Route::patch('dashboard/biolinks/{bioPage}', [BioPageController::class, 'update'])->name('bio-pages.update');
    Route::delete('dashboard/biolinks/{bioPage}', [BioPageController::class, 'destroy'])->name('bio-pages.destroy');
    Route::post('dashboard/biolinks/{bioPage}/links', [BioLinkController::class, 'store'])->name('bio-pages.links.store');
    Route::patch('dashboard/biolinks/{bioPage}/content/reorder', [BioContentBlockController::class, 'reorder'])->name('bio-pages.content.reorder');
    Route::patch('dashboard/biolinks/{bioPage}/links/{bioLink}', [BioLinkController::class, 'update'])->name('bio-pages.links.update');
    Route::delete('dashboard/biolinks/{bioPage}/links/{bioLink}', [BioLinkController::class, 'destroy'])->name('bio-pages.links.destroy');
    Route::post('dashboard/biolinks/{bioPage}/blocks', [BioContentBlockController::class, 'store'])->name('bio-pages.blocks.store');
    Route::patch('dashboard/biolinks/{bioPage}/blocks/{bioBlock}', [BioContentBlockController::class, 'update'])->name('bio-pages.blocks.update');
    Route::delete('dashboard/biolinks/{bioPage}/blocks/{bioBlock}', [BioContentBlockController::class, 'destroy'])->name('bio-pages.blocks.destroy');
    Route::get('dashboard/biolinks/{bioPage}/blocks/{bioBlock}/image', BioContentMediaPreviewController::class)
        ->name('bio-pages.blocks.preview-image');

    Route::get('dashboard/link-pages', [LinkPageController::class, 'index'])->name('link-pages.index');
    Route::post('dashboard/link-pages', [LinkPageController::class, 'store'])->name('link-pages.store');
    Route::get('dashboard/link-pages/{linkPage}', [LinkPageController::class, 'show'])->name('link-pages.show');
    Route::get('dashboard/link-pages/{linkPage}/insights', LinkPageInsightsController::class)
        ->name('link-pages.insights');
    Route::post('dashboard/link-pages/{linkPage}/variants', [LinkPageVariantController::class, 'store'])
        ->name('link-pages.variants.store');
    Route::patch('dashboard/link-pages/{linkPage}/variants/{linkPageVariant}', [LinkPageVariantController::class, 'update'])
        ->name('link-pages.variants.update');
    Route::delete('dashboard/link-pages/{linkPage}/variants/{linkPageVariant}', [LinkPageVariantController::class, 'destroy'])
        ->name('link-pages.variants.destroy');
    Route::patch('dashboard/link-pages/{linkPage}', [LinkPageController::class, 'update'])->name('link-pages.update');
    Route::delete('dashboard/link-pages/{linkPage}', [LinkPageController::class, 'destroy'])->name('link-pages.destroy');
    Route::get('dashboard/link-pages/{linkPage}/leads', [LinkPageLeadController::class, 'index'])
        ->name('link-pages.leads.index');
    Route::get('dashboard/link-pages/{linkPage}/leads/export', [LinkPageLeadController::class, 'export'])
        ->name('link-pages.leads.export');
    Route::post('dashboard/link-pages/{linkPage}/blocks', [LinkPageBlockController::class, 'store'])
        ->name('link-pages.blocks.store');
    Route::patch('dashboard/link-pages/{linkPage}/blocks/{linkPageBlock}', [LinkPageBlockController::class, 'update'])
        ->name('link-pages.blocks.update');
    Route::delete('dashboard/link-pages/{linkPage}/blocks/{linkPageBlock}', [LinkPageBlockController::class, 'destroy'])
        ->name('link-pages.blocks.destroy');
    Route::get('dashboard/link-pages/{linkPage}/blocks/{linkPageBlock}/image', [LinkPageBlockController::class, 'imagePreview'])
        ->name('link-pages.blocks.preview-image');
    Route::post('dashboard/link-pages/{linkPage}/items', [LinkPageItemController::class, 'store'])
        ->name('link-pages.items.store');
    Route::patch('dashboard/link-pages/{linkPage}/items/reorder', [LinkPageItemController::class, 'reorder'])
        ->name('link-pages.items.reorder');
    Route::patch('dashboard/link-pages/{linkPage}/items/{linkPageItem}', [LinkPageItemController::class, 'update'])
        ->name('link-pages.items.update');
    Route::delete('dashboard/link-pages/{linkPage}/items/{linkPageItem}', [LinkPageItemController::class, 'destroy'])
        ->name('link-pages.items.destroy');

    Route::get('dashboard/link-overlays', [LinkOverlayController::class, 'index'])->name('overlays.index');
    Route::post('dashboard/link-overlays', [LinkOverlayController::class, 'store'])->name('overlays.store');
    Route::get('dashboard/link-overlays/{linkOverlay}', [LinkOverlayController::class, 'show'])->name('overlays.show');
    Route::patch('dashboard/link-overlays/{linkOverlay}', [LinkOverlayController::class, 'update'])->name('overlays.update');
    Route::delete('dashboard/link-overlays/{linkOverlay}', [LinkOverlayController::class, 'destroy'])->name('overlays.destroy');

    Route::prefix('admin')->name('admin.')->middleware('platform:admin.access')->group(function (): void {
        Route::get('/', AdminHomeController::class)->name('index');

        Route::get('users', AdminUserIndexController::class)
            ->middleware('platform:admin.users.view')
            ->name('users.index');
        Route::get('users/{user}', AdminUserShowController::class)
            ->middleware('platform:admin.users.view')
            ->name('users.show');
        Route::patch('users/{user}/profile', [AdminUserActionController::class, 'updateProfile'])
            ->middleware('platform:admin.users.manage_profile')
            ->name('users.profile.update');
        Route::patch('users/{user}/suspension', [AdminUserActionController::class, 'updateSuspension'])
            ->middleware('platform:admin.users.manage_status')
            ->name('users.suspension.update');
        Route::patch('users/{user}/verification', [AdminUserActionController::class, 'updateVerification'])
            ->middleware('platform:admin.users.manage_verification')
            ->name('users.verification.update');
        Route::post('users/{user}/verification/resend', [AdminUserActionController::class, 'resendVerification'])
            ->middleware('platform:admin.users.manage_verification')
            ->name('users.verification.resend');
        Route::delete('users/{user}/sessions', [AdminUserActionController::class, 'revokeSessions'])
            ->middleware('platform:admin.users.manage_status')
            ->name('users.sessions.destroy');
        Route::delete('users/{user}/tokens', [AdminUserActionController::class, 'revokeTokens'])
            ->middleware('platform:admin.users.manage_status')
            ->name('users.tokens.destroy');
        Route::patch('users/{user}/roles', [AdminUserActionController::class, 'updateRole'])
            ->middleware('platform:admin.users.manage_roles')
            ->name('users.roles.update');
        Route::patch('users/{user}/deletion', [AdminUserActionController::class, 'scheduleDeletion'])
            ->middleware('platform:admin.users.schedule_deletion')
            ->name('users.deletion.schedule');
        Route::patch('users/{user}/deletion/restore', [AdminUserActionController::class, 'restoreDeletion'])
            ->middleware('platform:admin.users.schedule_deletion')
            ->name('users.deletion.restore');
        Route::patch('users/{user}/plan', [AdminUserActionController::class, 'updatePlan'])
            ->middleware('platform:admin.billing.manage')
            ->name('users.plan.update');

        Route::get('insights', [AdminInsightsController::class, 'index'])
            ->middleware('platform:admin.insights.view')
            ->name('insights.index');
        Route::get('insights/visitors', [AdminInsightsController::class, 'visitors'])
            ->middleware('platform:admin.insights.view')
            ->name('insights.visitors');

        Route::get('links', [AdminContentController::class, 'links'])
            ->middleware('platform:admin.content.links.view')
            ->name('content.links');
        Route::get('biolinks', [AdminContentController::class, 'bioLinks'])
            ->middleware('platform:admin.content.biolinks.view')
            ->name('content.biolinks');
        Route::get('qr-codes', [AdminContentController::class, 'qrCodes'])
            ->middleware('platform:admin.content.qr_codes.view')
            ->name('content.qr-codes');
        Route::get('folders', [AdminContentController::class, 'folders'])
            ->middleware('platform:admin.content.folders.view')
            ->name('content.folders');
        Route::get('custom-domains', [AdminContentController::class, 'domains'])
            ->middleware('platform:admin.content.domains.view')
            ->name('content.domains');
        Route::get('link-overlays', [AdminContentController::class, 'overlays'])
            ->middleware('platform:admin.content.overlays.view')
            ->name('content.overlays');
        Route::get('link-pages', [AdminContentController::class, 'pages'])
            ->middleware('platform:admin.content.link_pages.view')
            ->name('content.pages');
        Route::get('pixels', [AdminContentController::class, 'pixels'])
            ->middleware('platform:admin.content.pixels.view')
            ->name('content.pixels');

        Route::middleware(['platform:admin.content.links.manage', ScopedAdminContent::class])->group(function (): void {
            Route::get('links/{link}', [AdminContentEditController::class, 'link'])
                ->middleware('platform:admin.content.links.view')
                ->name('content.links.edit');
            Route::get('links/{link}/insights', LinkInsightsController::class)
                ->middleware('platform:admin.content.links.view')
                ->name('content.links.insights');
            Route::patch('links/{link}', [LinkController::class, 'update'])->name('content.links.update');
        });

        Route::middleware(['platform:admin.content.biolinks.manage', ScopedAdminContent::class])->group(function (): void {
            Route::get('biolinks/{bioPage}', [BioPageController::class, 'show'])->name('content.biolinks.edit');
            Route::get('biolinks/{bioPage}/insights', BioPageInsightsController::class)
                ->middleware('platform:admin.content.biolinks.view')
                ->name('content.biolinks.insights');
            Route::patch('biolinks/{bioPage}', [BioPageController::class, 'update'])->name('content.biolinks.update');
            Route::post('biolinks/{bioPage}/links', [BioLinkController::class, 'store'])->name('content.biolinks.links.store');
            Route::patch('biolinks/{bioPage}/links/{bioLink}', [BioLinkController::class, 'update'])->name('content.biolinks.links.update');
            Route::delete('biolinks/{bioPage}/links/{bioLink}', [BioLinkController::class, 'destroy'])->name('content.biolinks.links.destroy');
            Route::patch('biolinks/{bioPage}/content/reorder', [BioContentBlockController::class, 'reorder'])->name('content.biolinks.content.reorder');
            Route::post('biolinks/{bioPage}/blocks', [BioContentBlockController::class, 'store'])->name('content.biolinks.blocks.store');
            Route::patch('biolinks/{bioPage}/blocks/{bioBlock}', [BioContentBlockController::class, 'update'])->name('content.biolinks.blocks.update');
            Route::delete('biolinks/{bioPage}/blocks/{bioBlock}', [BioContentBlockController::class, 'destroy'])->name('content.biolinks.blocks.destroy');
            Route::get('biolinks/{bioPage}/blocks/{bioBlock}/image', BioContentMediaPreviewController::class)->name('content.biolinks.blocks.preview-image');
        });

        Route::middleware(['platform:admin.content.qr_codes.manage', ScopedAdminContent::class])->group(function (): void {
            Route::get('qr-codes/{qrCode}', [AdminContentEditController::class, 'qrCode'])
                ->middleware('platform:admin.content.qr_codes.view')
                ->name('content.qr-codes.edit');
            Route::get('qr-codes/{qrCode}/insights', [QrCodeInsightsController::class, 'campaign'])
                ->middleware('platform:admin.content.qr_codes.view')
                ->name('content.qr-codes.insights');
            Route::patch('qr-codes/{qrCode}', [QrCampaignController::class, 'update'])->name('content.qr-codes.update');
            Route::get('qr-codes/{qrCode}/preview.svg', [QrCodeAssetController::class, 'preview'])->name('content.qr-codes.preview');
            Route::get('qr-codes/{qrCode}/draft-preview.svg', [QrCodeAssetController::class, 'draftPreview'])->name('content.qr-codes.draft-preview');
        });

        Route::middleware(['platform:admin.content.folders.manage', ScopedAdminContent::class])->group(function (): void {
            Route::get('folders/{folder}', [AdminContentEditController::class, 'folder'])
                ->middleware('platform:admin.content.folders.view')
                ->name('content.folders.edit');
            Route::patch('folders/{folder}', [FolderController::class, 'update'])->name('content.folders.update');
        });

        Route::middleware(['platform:admin.content.domains.manage', ScopedAdminContent::class])->group(function (): void {
            Route::get('custom-domains/{customDomain}', [AdminContentEditController::class, 'domain'])
                ->middleware('platform:admin.content.domains.view')
                ->name('content.domains.edit');
            Route::patch('custom-domains/{customDomain}', [AdminCustomDomainEditController::class, 'update'])->name('content.domains.update');
            Route::post('custom-domains/{customDomain}/verify', [CustomDomainVerificationController::class, 'verify'])->name('content.domains.verify');
            Route::post('custom-domains/{customDomain}/reissue', [CustomDomainVerificationController::class, 'reissue'])->name('content.domains.reissue');
        });

        Route::middleware(['platform:admin.content.overlays.manage', ScopedAdminContent::class])->group(function (): void {
            Route::get('link-overlays/{linkOverlay}', [AdminContentEditController::class, 'overlay'])
                ->middleware('platform:admin.content.overlays.view')
                ->name('content.overlays.edit');
            Route::patch('link-overlays/{linkOverlay}', [LinkOverlayController::class, 'update'])->name('content.overlays.update');
        });

        Route::middleware(['platform:admin.content.link_pages.manage', ScopedAdminContent::class])->group(function (): void {
            Route::get('link-pages/{linkPage}', [LinkPageController::class, 'show'])->name('content.link-pages.edit');
            Route::get('link-pages/{linkPage}/insights', LinkPageInsightsController::class)
                ->middleware('platform:admin.content.link_pages.view')
                ->name('content.link-pages.insights');
            Route::patch('link-pages/{linkPage}', [LinkPageController::class, 'update'])->name('content.link-pages.update');
            Route::post('link-pages/{linkPage}/items', [LinkPageItemController::class, 'store'])->name('content.link-pages.items.store');
            Route::patch('link-pages/{linkPage}/items/reorder', [LinkPageItemController::class, 'reorder'])->name('content.link-pages.items.reorder');
            Route::patch('link-pages/{linkPage}/items/{linkPageItem}', [LinkPageItemController::class, 'update'])->name('content.link-pages.items.update');
            Route::delete('link-pages/{linkPage}/items/{linkPageItem}', [LinkPageItemController::class, 'destroy'])->name('content.link-pages.items.destroy');
            Route::post('link-pages/{linkPage}/blocks', [LinkPageBlockController::class, 'store'])->name('content.link-pages.blocks.store');
            Route::patch('link-pages/{linkPage}/blocks/{linkPageBlock}', [LinkPageBlockController::class, 'update'])->name('content.link-pages.blocks.update');
            Route::delete('link-pages/{linkPage}/blocks/{linkPageBlock}', [LinkPageBlockController::class, 'destroy'])->name('content.link-pages.blocks.destroy');
            Route::get('link-pages/{linkPage}/blocks/{linkPageBlock}/image', [LinkPageBlockController::class, 'imagePreview'])->name('content.link-pages.blocks.preview-image');
            Route::post('link-pages/{linkPage}/variants', [LinkPageVariantController::class, 'store'])->name('content.link-pages.variants.store');
            Route::patch('link-pages/{linkPage}/variants/{linkPageVariant}', [LinkPageVariantController::class, 'update'])->name('content.link-pages.variants.update');
            Route::delete('link-pages/{linkPage}/variants/{linkPageVariant}', [LinkPageVariantController::class, 'destroy'])->name('content.link-pages.variants.destroy');
        });

        Route::middleware(['platform:admin.content.pixels.manage', ScopedAdminContent::class])->group(function (): void {
            Route::get('pixels/{trackingPixel}', [AdminContentEditController::class, 'pixel'])
                ->middleware('platform:admin.content.pixels.view')
                ->name('content.pixels.edit');
            Route::patch('pixels/{trackingPixel}', [TrackingPixelController::class, 'update'])->name('content.pixels.update');
            Route::post('pixels/{trackingPixel}/rules', [TrackingPixelController::class, 'storeRule'])->name('content.pixels.rules.store');
            Route::delete('pixels/{trackingPixel}/rules/{trackingPixelRule}', [TrackingPixelController::class, 'destroyRule'])->name('content.pixels.rules.destroy');
        });

        Route::delete('links/{link}', [LinkController::class, 'destroy'])
            ->middleware(['platform:admin.content.links.delete', ScopedAdminContent::class])
            ->name('content.links.destroy');
        Route::delete('biolinks/{bioPage}', [BioPageController::class, 'destroy'])
            ->middleware(['platform:admin.content.biolinks.delete', ScopedAdminContent::class])
            ->name('content.biolinks.destroy');
        Route::delete('qr-codes/{qrCode}', [QrCampaignController::class, 'destroy'])
            ->middleware(['platform:admin.content.qr_codes.delete', ScopedAdminContent::class])
            ->name('content.qr-codes.destroy');
        Route::delete('folders/{folder}', [FolderController::class, 'destroy'])
            ->middleware(['platform:admin.content.folders.delete', ScopedAdminContent::class])
            ->name('content.folders.destroy');
        Route::delete('custom-domains/{customDomain}', [CustomDomainController::class, 'destroy'])
            ->middleware(['platform:admin.content.domains.delete', ScopedAdminContent::class])
            ->name('content.domains.destroy');
        Route::delete('link-overlays/{linkOverlay}', [LinkOverlayController::class, 'destroy'])
            ->middleware(['platform:admin.content.overlays.delete', ScopedAdminContent::class])
            ->name('content.overlays.destroy');
        Route::delete('link-pages/{linkPage}', [LinkPageController::class, 'destroy'])
            ->middleware(['platform:admin.content.link_pages.delete', ScopedAdminContent::class])
            ->name('content.link-pages.destroy');
        Route::delete('pixels/{trackingPixel}', [TrackingPixelController::class, 'destroy'])
            ->middleware(['platform:admin.content.pixels.delete', ScopedAdminContent::class])
            ->name('content.pixels.destroy');

        Route::get('files', [AdminFileController::class, 'index'])
            ->middleware('platform:admin.files.view')
            ->name('files.index');
        Route::patch('files/{media}', [AdminFileController::class, 'update'])
            ->middleware('platform:admin.files.manage')
            ->name('files.update');
        Route::delete('files/{media}', [AdminFileController::class, 'destroy'])
            ->middleware('platform:admin.files.manage')
            ->name('files.destroy');
        Route::patch('files/{media}/restore', [AdminFileController::class, 'restore'])
            ->middleware('platform:admin.files.manage')
            ->name('files.restore');

        Route::get('custom-pages', [AdminCustomPageController::class, 'index'])
            ->middleware('platform:admin.pages.manage')
            ->name('pages.index');
        Route::get('custom-pages/assets/options', [AdminCustomPageController::class, 'assetOptions'])
            ->middleware('platform:admin.pages.manage')
            ->name('pages.assets.options');
        Route::get('custom-pages/create', [AdminCustomPageController::class, 'create'])
            ->middleware('platform:admin.pages.manage')
            ->name('pages.create');
        Route::post('custom-pages', [AdminCustomPageController::class, 'store'])
            ->middleware('platform:admin.pages.manage')
            ->name('pages.store');
        Route::get('custom-pages/{customPage}/edit', [AdminCustomPageController::class, 'edit'])
            ->middleware('platform:admin.pages.manage')
            ->name('pages.edit');
        Route::patch('custom-pages/{customPage}', [AdminCustomPageController::class, 'update'])
            ->middleware('platform:admin.pages.manage')
            ->name('pages.update');
        Route::delete('custom-pages/{customPage}', [AdminCustomPageController::class, 'destroy'])
            ->middleware('platform:admin.pages.manage')
            ->name('pages.destroy');
        Route::patch('custom-pages/{customPage}/publish', [AdminCustomPageController::class, 'publish'])
            ->middleware('platform:admin.pages.manage')
            ->name('pages.publish');
        Route::get('custom-pages/{customPage}/preview', [AdminCustomPageController::class, 'preview'])
            ->middleware('platform:admin.pages.manage')
            ->name('pages.preview');

        Route::get('logs', [AdminOperationLogController::class, 'index'])
            ->middleware('platform:admin.logs.view')
            ->name('logs.index');
        Route::get('logs/export', [AdminOperationLogController::class, 'export'])
            ->middleware('platform:admin.logs.export')
            ->name('logs.export');

        Route::get('localizations', [AdminLocalizationController::class, 'index'])
            ->middleware('platform:admin.localizations.manage')
            ->name('localizations.index');
        Route::post('localizations', [AdminLocalizationController::class, 'storeLocale'])
            ->middleware('platform:admin.localizations.manage')
            ->name('localizations.store');
        Route::patch('localizations/{locale:code}', [AdminLocalizationController::class, 'updateLocale'])
            ->middleware('platform:admin.localizations.manage')
            ->name('localizations.update');
        Route::delete('localizations/{locale:code}', [AdminLocalizationController::class, 'destroyLocale'])
            ->middleware('platform:admin.localizations.manage')
            ->name('localizations.destroy');
        Route::put('localizations/{locale:code}/translations', [AdminLocalizationController::class, 'updateTranslation'])
            ->middleware('platform:admin.localizations.manage')
            ->name('localizations.translations.update');
        Route::delete('localizations/{locale:code}/translations', [AdminLocalizationController::class, 'resetTranslation'])
            ->middleware('platform:admin.localizations.manage')
            ->name('localizations.translations.reset');
        Route::post('localizations/{locale:code}/import', [AdminLocalizationController::class, 'import'])
            ->middleware('platform:admin.localizations.manage')
            ->name('localizations.import');
        Route::get('localizations/{locale:code}/export', [AdminLocalizationController::class, 'export'])
            ->middleware('platform:admin.localizations.manage')
            ->name('localizations.export');

        Route::get('settings', fn () => redirect()->route('admin.settings.show', ['section' => 'general']))
            ->middleware('platform:admin.settings.view')
            ->name('settings.index');
        Route::get('settings/options/{source}', AdminSettingOptionController::class)
            ->whereIn('source', ['platform-assets', 'published-pages', 'locales', 'timezones', 'storage-disks'])
            ->middleware('platform:admin.settings.view')
            ->name('settings.options');
        Route::delete('settings/{section}/secrets/{key}', [AdminSettingActionController::class, 'clearSecret'])
            ->middleware('platform:admin.settings.manage')
            ->name('settings.secrets.destroy');
        Route::post('settings/{section}/assets/{key}', [AdminSettingActionController::class, 'uploadAsset'])
            ->middleware('platform:admin.settings.manage')
            ->name('settings.assets.store');
        Route::post('settings/email/test', [AdminSettingActionController::class, 'testEmail'])
            ->middleware('platform:admin.settings.manage')
            ->name('settings.email.test');
        Route::post('settings/payment-gateways/test', [AdminSettingActionController::class, 'testStripe'])
            ->middleware('platform:admin.settings.manage')
            ->name('settings.payment-gateways.test');
        Route::post('settings/uploading/test', [AdminSettingActionController::class, 'testStorage'])
            ->middleware('platform:admin.settings.manage')
            ->name('settings.uploading.test');
        Route::get('settings/{section}', [AdminSettingController::class, 'show'])
            ->middleware('platform:admin.settings.view')
            ->name('settings.show');
        Route::patch('settings/{section}', [AdminSettingController::class, 'update'])
            ->middleware('platform:admin.settings.manage')
            ->name('settings.update');

        Route::get('plans', [AdminPlanController::class, 'index'])
            ->middleware('platform:admin.billing.view')
            ->name('plans.index');
        Route::post('plans', [AdminPlanController::class, 'store'])
            ->middleware('platform:admin.billing.manage')
            ->name('plans.store');
        Route::patch('plans/{plan:code}', [AdminPlanController::class, 'update'])
            ->middleware('platform:admin.billing.manage')
            ->name('plans.update');
        Route::delete('plans/{plan:code}', [AdminPlanController::class, 'destroy'])
            ->middleware('platform:admin.billing.manage')
            ->name('plans.destroy');
        Route::post('plans/{plan:code}/prices/{interval}', [AdminPlanPriceController::class, 'sync'])
            ->whereIn('interval', ['month', 'year'])
            ->middleware('platform:admin.billing.manage')
            ->name('plans.prices.sync');
        Route::delete('plans/{plan:code}/prices/{interval}', [AdminPlanPriceController::class, 'destroy'])
            ->whereIn('interval', ['month', 'year'])
            ->middleware('platform:admin.billing.manage')
            ->name('plans.prices.destroy');
        Route::post('plans/{plan:code}/paypal/{interval}', [AdminPayPalPlanController::class, 'sync'])
            ->whereIn('interval', ['month', 'year'])
            ->middleware('platform:admin.billing.manage')
            ->name('plans.paypal.sync');
        Route::delete('plans/{plan:code}/paypal/{interval}', [AdminPayPalPlanController::class, 'destroy'])
            ->whereIn('interval', ['month', 'year'])
            ->middleware('platform:admin.billing.manage')
            ->name('plans.paypal.destroy');

        Route::get('subscriptions', [AdminSubscriptionController::class, 'index'])
            ->middleware('platform:admin.billing.view')
            ->name('subscriptions.index');
        Route::post('subscriptions/accounts/{user}/cancel', [AdminSubscriptionController::class, 'cancel'])
            ->middleware('platform:admin.billing.manage')
            ->name('subscriptions.cancel');
        Route::post('subscriptions/accounts/{user}/resume', [AdminSubscriptionController::class, 'resume'])
            ->middleware('platform:admin.billing.manage')
            ->name('subscriptions.resume');
        Route::post('subscriptions/accounts/{user}/overrides', [AdminSubscriptionController::class, 'storeOverride'])
            ->middleware('platform:admin.billing.manage')
            ->name('subscriptions.overrides.store');
        Route::patch('subscriptions/accounts/{user}/overrides/{override}/revoke', [AdminSubscriptionController::class, 'revokeOverride'])
            ->middleware('platform:admin.billing.manage')
            ->name('subscriptions.overrides.revoke');

        Route::get('roles', AdminRoleController::class)
            ->middleware('platform:admin.users.manage_roles')
            ->name('roles.index');
        Route::post('roles', [AdminRoleController::class, 'store'])
            ->middleware('platform:admin.users.manage_roles')
            ->name('roles.store');
        Route::patch('roles/{platformRole:code}', [AdminRoleController::class, 'update'])
            ->middleware('platform:admin.users.manage_roles')
            ->name('roles.update');
        Route::delete('roles/{platformRole:code}', [AdminRoleController::class, 'destroy'])
            ->middleware('platform:admin.users.manage_roles')
            ->name('roles.destroy');

        Route::post('notifications/broadcast', [AdminNotificationController::class, 'store'])
            ->middleware('platform:admin.notifications.broadcast')
            ->name('notifications.broadcast');
    });
});

Route::middleware(['auth', 'active-account'])->group(function (): void {
    Route::get('invitations/{token}', [AcceptWorkspaceInvitationController::class, 'show'])
        ->name('invitations.show');
    Route::post('invitations/{token}/accept', [AcceptWorkspaceInvitationController::class, 'accept'])
        ->name('invitations.accept');
});

require __DIR__.'/settings.php';

Route::post('tracking-consent', TrackingConsentController::class)
    ->name('tracking-consent.store');
Route::get('platform-media/{media}', PlatformMediaController::class)
    ->whereNumber('media')
    ->name('platform.media');

Route::get('content/{slug}', PublicCustomPageController::class)
    ->where('slug', '[a-z0-9-]{3,80}')
    ->name('custom-pages.show');

Route::get('content-media/{publicId}', ContentMediaController::class)
    ->whereUuid('publicId')
    ->name('content-media.show');

Route::post('pages/{slug}/blocks/{linkPageBlock}/leads', PublicLinkPageLeadController::class)
    ->where('slug', '[a-z0-9-]{3,32}')
    ->name('link-pages.leads.submit');

Route::get('pages/{slug}/items/{linkPageItem}', PublicLinkPageItemController::class)
    ->where('slug', '[a-z0-9-]{3,32}')
    ->name('link-pages.items.public');

Route::get('pages/{slug}', PublicLinkPageController::class)
    ->where('slug', '[a-z0-9-]{3,32}')
    ->name('link-pages.public');

Route::get('bio/{handle}/blocks/{bioBlock}/image', PublicBioContentMediaController::class)
    ->where('handle', '[a-z0-9-]{3,32}')
    ->name('bio-pages.blocks.image');
Route::get('bio/{handle}/blocks/{bioBlock}', PublicBioContentBlockController::class)
    ->where('handle', '[a-z0-9-]{3,32}')
    ->name('bio-pages.blocks.public');

Route::get('bio/{handle}/links/{bioLink}', PublicBioLinkController::class)
    ->where('handle', '[a-z0-9-]{3,32}')
    ->name('bio-pages.links.public');

Route::get('bio/{handle}', PublicBioPageController::class)
    ->where('handle', '[a-z0-9-]{3,32}')
    ->name('bio-pages.public');
Route::get('q/{code}', [PublicQrCodeController::class, 'show'])
    ->where('code', '[a-z0-9]{12,24}')
    ->name('qr-codes.public');

Route::post('q/{code}/unlock', QrAccessController::class)
    ->where('code', '[a-z0-9]{12,24}')
    ->name('qr-codes.unlock');

Route::get('.well-known/linkpilot-domain/{token}', DomainChallengeController::class)
    ->name('custom-domains.challenge');

Route::post('{slug}/continue', [PublicLinkOverlayController::class, 'continue'])
    ->where('slug', '[a-z0-9-]{4,32}')
    ->name('links.continue');

Route::post('{slug}/unlock', LinkAccessController::class)
    ->where('slug', '[a-z0-9-]{4,32}')
    ->name('links.unlock');

Route::get('{slug}', PublicLinkController::class)
    ->where('slug', '[a-z0-9-]{4,32}')
    ->name('links.redirect');
