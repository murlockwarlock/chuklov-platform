<?php

use App\Http\Controllers\AdminB2bSalesCallHostLaunchController;
use App\Http\Controllers\AdminBroadcastMediaController;
use App\Http\Controllers\AdminClientMedicalPdfController;
use App\Http\Controllers\AdminClientSessionPhotoArchiveController;
use App\Http\Controllers\AdminCompanionController;
use App\Http\Controllers\AdminFinanceReceiptController;
use App\Http\Controllers\AdminKnowledgeRevisionDownloadController;
use App\Http\Controllers\AdminMedicalAttachmentController;
use App\Http\Controllers\AdminNotificationTemplateMediaController;
use App\Http\Controllers\AiRunExportController;
use App\Http\Controllers\CompanionExportController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\LavaWebhookController;
use App\Http\Controllers\MedicalAudioDownloadController;
use App\Http\Controllers\Portal\AttributionController;
use App\Http\Controllers\Portal\AvailabilityController;
use App\Http\Controllers\Portal\B2bController;
use App\Http\Controllers\Portal\BookingController;
use App\Http\Controllers\Portal\ClientLogoutController;
use App\Http\Controllers\Portal\CompanionController;
use App\Http\Controllers\Portal\EmailAuthenticationController;
use App\Http\Controllers\Portal\FamilyController;
use App\Http\Controllers\Portal\FeedbackController;
use App\Http\Controllers\Portal\FinanceController;
use App\Http\Controllers\Portal\FinanceReceiptController;
use App\Http\Controllers\Portal\GiftCertificateClaimController;
use App\Http\Controllers\Portal\GiftCertificateController;
use App\Http\Controllers\Portal\HealthController as PortalHealthController;
use App\Http\Controllers\Portal\HomeController;
use App\Http\Controllers\Portal\LocaleController;
use App\Http\Controllers\Portal\MedicalAttachmentController;
use App\Http\Controllers\Portal\MedicalAttachmentUploadController;
use App\Http\Controllers\Portal\MedicalProfileController;
use App\Http\Controllers\Portal\MoreController;
use App\Http\Controllers\Portal\OnboardingController;
use App\Http\Controllers\Portal\PatientInvitationController;
use App\Http\Controllers\Portal\PortalCommerceController;
use App\Http\Controllers\Portal\ProfileCitiesController;
use App\Http\Controllers\Portal\ProfileController;
use App\Http\Controllers\Portal\ReferralController;
use App\Http\Controllers\Portal\ReferralPartnerController;
use App\Http\Controllers\Portal\ReferralPayoutController;
use App\Http\Controllers\Portal\ReferralRedirectController;
use App\Http\Controllers\Portal\SectionController;
use App\Http\Controllers\Portal\ServiceIndexController;
use App\Http\Controllers\Portal\SpecialistController;
use App\Http\Controllers\Portal\SpecialistsController;
use App\Http\Controllers\Portal\SurveyController;
use App\Http\Controllers\Portal\TelegramAuthenticationController;
use App\Http\Controllers\Portal\TelegramLinkController;
use App\Http\Controllers\Portal\TelegramMiniAppLaunchController;
use App\Http\Controllers\Portal\TelegramWebAuthenticationController;
use App\Http\Controllers\Portal\TrackerController;
use App\Http\Middleware\CapturePortalAttribution;
use App\Http\Middleware\EnsurePrivilegedSessionIsCurrent;
use App\Http\Middleware\PortalRequestForgery;
use App\Http\Middleware\RequireClientPortalSession;
use App\Http\Middleware\ResolveClientPortalSession;
use App\Http\Middleware\ResolveOrganization;
use Filament\Http\Middleware\Authenticate;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->name('health');
Route::post('/webhooks/lava', LavaWebhookController::class)
    ->withoutMiddleware([PreventRequestForgery::class, PortalRequestForgery::class])
    ->name('webhooks.lava');
Route::middleware(ResolveOrganization::class)->group(function (): void {
    Route::get('/admin/finance/receipts/{receiptId}', AdminFinanceReceiptController::class)
        ->middleware(['auth', EnsurePrivilegedSessionIsCurrent::class])
        ->whereNumber('receiptId')
        ->name('admin.finance.receipt');
    Route::get('/admin/attachments/{uuid}', AdminMedicalAttachmentController::class)
        ->middleware([Authenticate::class, EnsurePrivilegedSessionIsCurrent::class])
        ->name('admin.attachments.download');
    Route::get('/admin/clients/{client}/medical-pdf', AdminClientMedicalPdfController::class)
        ->middleware([Authenticate::class, EnsurePrivilegedSessionIsCurrent::class])
        ->whereNumber('client')
        ->name('admin.clients.medical-pdf');
    Route::get('/admin/clients/{client}/session-photos.zip', AdminClientSessionPhotoArchiveController::class)
        ->middleware([Authenticate::class, EnsurePrivilegedSessionIsCurrent::class])
        ->whereNumber('client')
        ->name('admin.clients.session-photo-archive');
    Route::get('/portal/medical-audio/{uuid}', MedicalAudioDownloadController::class)
        ->name('portal.medical-audio.download');
    Route::get('/admin/broadcasts/{campaignId}/media/{mediaIndex}', AdminBroadcastMediaController::class)
        ->middleware([Authenticate::class, EnsurePrivilegedSessionIsCurrent::class])
        ->whereNumber(['campaignId', 'mediaIndex'])
        ->name('admin.broadcasts.media');
    Route::get('/admin/notification-templates/media/{versionId}/{mediaIndex}', AdminNotificationTemplateMediaController::class)
        ->middleware([Authenticate::class, EnsurePrivilegedSessionIsCurrent::class])
        ->whereNumber(['versionId', 'mediaIndex'])
        ->name('admin.notification-templates.media');
    Route::get('/knowledge/revisions/{knowledgeSourceId}/{knowledgeRevisionId}/download', AdminKnowledgeRevisionDownloadController::class)
        ->middleware([Authenticate::class, EnsurePrivilegedSessionIsCurrent::class])
        ->whereNumber(['knowledgeSourceId', 'knowledgeRevisionId'])
        ->name('admin.knowledge.revision.download');
    Route::post('/admin/clients/{client}/companion/reply', [AdminCompanionController::class, 'reply'])
        ->middleware(['auth', EnsurePrivilegedSessionIsCurrent::class])->whereNumber('client')->name('admin.clients.companion.reply');
    Route::post('/admin/clients/{client}/companion/reset', [AdminCompanionController::class, 'reset'])
        ->middleware(['auth', EnsurePrivilegedSessionIsCurrent::class])->whereNumber('client')->name('admin.clients.companion.reset');
    Route::get('/admin/b2b-sales-calls/{salesCallId}/host-launch', AdminB2bSalesCallHostLaunchController::class)
        ->middleware(['auth', EnsurePrivilegedSessionIsCurrent::class])->whereNumber('salesCallId')->name('admin.b2b.sales-call.host-launch');
    Route::get('/admin/clients/{client}/companion/export', [CompanionExportController::class, 'history'])
        ->middleware(['auth', EnsurePrivilegedSessionIsCurrent::class])->whereNumber('client')->name('admin.clients.companion.export');
    Route::get('/admin/clients/{client}/companion/metadata-export', [CompanionExportController::class, 'metadata'])
        ->middleware(['auth', EnsurePrivilegedSessionIsCurrent::class])->whereNumber('client')->name('admin.clients.companion.metadata-export');
    Route::get('/admin/ai-runs/{runId}/export', AiRunExportController::class)
        ->middleware(['auth', EnsurePrivilegedSessionIsCurrent::class])->whereNumber('runId')->name('admin.ai-runs.export');
    Route::post('/portal/telegram/auth', TelegramAuthenticationController::class)
        ->middleware('throttle:portal-telegram-auth')
        ->name('portal.telegram.auth');
    Route::post('/portal/auth/email/request', [EmailAuthenticationController::class, 'requestCode'])
        ->middleware('throttle:portal-email-request')
        ->name('portal.email.request');
    Route::post('/portal/auth/email/verify', [EmailAuthenticationController::class, 'verifyCode'])
        ->middleware('throttle:portal-email-verify')
        ->name('portal.email.verify');
    Route::post('/portal/auth/telegram/request', [TelegramWebAuthenticationController::class, 'request'])
        ->middleware('throttle:portal-telegram-web-request')
        ->name('portal.telegram.web.request');
    Route::get('/portal/auth/telegram/status', [TelegramWebAuthenticationController::class, 'status'])
        ->middleware('throttle:portal-telegram-web-status')
        ->name('portal.telegram.web.status');

    Route::middleware([ResolveClientPortalSession::class, CapturePortalAttribution::class])->group(function (): void {
        Route::get('/portal/telegram/launch/{entry}', TelegramMiniAppLaunchController::class)
            ->where('entry', '[A-Za-z0-9_-]+')
            ->name('portal.telegram.launch');
        Route::post('/portal/locale', LocaleController::class)->name('portal.locale.update');
        Route::get('/r/{referralCode}', ReferralRedirectController::class)
            ->where('referralCode', '[A-Za-z0-9_-]{16,128}')
            ->name('portal.referral');
        Route::get('/', HomeController::class)->name('portal.home');
        Route::get('/portal/services', ServiceIndexController::class)->name('portal.services.index');
        Route::get('/portal/specialists', SpecialistsController::class)->name('portal.specialists.index');
        Route::get('/gift-certificates/claim', [GiftCertificateClaimController::class, 'show'])
            ->name('gift-certificates.claim');
        Route::post('/gift-certificates/claim/preview', [GiftCertificateClaimController::class, 'preview'])
            ->name('gift-certificates.claim.preview');
        Route::post('/gift-certificates/claim', [GiftCertificateClaimController::class, 'claim'])
            ->name('gift-certificates.claim.submit');
        Route::get('/portal/b2b', B2bController::class)->name('portal.b2b');
        Route::get('/portal/sections/{section}', SectionController::class)->name('portal.section');

        Route::middleware(RequireClientPortalSession::class)->group(function (): void {
            Route::get('/portal/specialists/{specialist}', [SpecialistController::class, 'show'])
                ->whereNumber('specialist')
                ->name('portal.specialists.show');
            Route::get('/portal/availability', AvailabilityController::class)->name('portal.availability');
            Route::get('/portal/bookings/create', [BookingController::class, 'create'])->name('portal.bookings.create');
            Route::post('/portal/bookings', [BookingController::class, 'store'])->name('portal.bookings.store');
            Route::get('/portal/bookings', [BookingController::class, 'index'])->name('portal.bookings.index');
            Route::get('/portal/health', PortalHealthController::class)->name('portal.health');
            Route::get('/portal/medical-profile', [MedicalProfileController::class, 'show'])->name('portal.medical-profile');
            Route::post('/portal/medical-profile', [MedicalProfileController::class, 'update'])->name('portal.medical-profile.update');
            Route::get('/portal/medical-attachments/{uuid}', MedicalAttachmentController::class)->name('portal.medical-attachments.download');
            Route::post('/portal/medical-attachments', MedicalAttachmentUploadController::class)->name('portal.medical-attachments.upload');
            Route::get('/portal/more', MoreController::class)->name('portal.more');
            Route::get('/portal/finance', [FinanceController::class, 'index'])->name('portal.finance.index');
            Route::get('/portal/gift-certificates', [GiftCertificateController::class, 'index'])
                ->name('portal.gift-certificates.index');
            Route::post('/portal/gift-certificates/{certificateId}/transfer', [GiftCertificateController::class, 'transfer'])
                ->whereNumber('certificateId')
                ->name('portal.gift-certificates.transfer');
            Route::post('/portal/gift-certificates/{certificateId}/transfer/cancel', [GiftCertificateController::class, 'cancelTransfer'])
                ->whereNumber('certificateId')
                ->name('portal.gift-certificates.transfer.cancel');
            Route::post('/portal/gift-certificates/{certificateId}/apply/{obligationId}', [GiftCertificateController::class, 'apply'])
                ->whereNumber(['certificateId', 'obligationId'])
                ->name('portal.gift-certificates.apply');
            Route::post('/portal/finance/{obligationId}/lava/start', [FinanceController::class, 'startLavaPayment'])
                ->whereNumber('obligationId')
                ->name('portal.finance.lava.start');
            Route::post('/portal/finance/{obligationId}/referral-credit', [FinanceController::class, 'applyReferralCredit'])
                ->whereNumber('obligationId')
                ->name('portal.finance.referral-credit.apply');
            Route::post('/portal/services/{serviceId}/purchase', [PortalCommerceController::class, 'purchase'])
                ->whereNumber('serviceId')
                ->name('portal.services.purchase');
            Route::post('/portal/finance/fake/{obligationId}/start', [FinanceController::class, 'startDemoPayment'])
                ->whereNumber('obligationId')
                ->name('portal.finance.fake.start');
            Route::post('/portal/finance/fake/{transactionId}/{outcome}', [FinanceController::class, 'simulateDemoPayment'])
                ->whereNumber('transactionId')
                ->whereIn('outcome', ['success', 'fail', 'refund'])
                ->name('portal.finance.fake.simulate');
            Route::get('/portal/referrals', ReferralController::class)->name('portal.referrals');
            Route::post('/portal/referrals/links', [ReferralPartnerController::class, 'store'])->name('portal.referrals.links.store');
            Route::post('/portal/referrals/payouts', [ReferralPayoutController::class, 'store'])->name('portal.referrals.payouts.store');
            Route::post('/portal/referrals/payouts/{payoutRequestId}/cancel', [ReferralPayoutController::class, 'cancel'])
                ->whereNumber('payoutRequestId')
                ->name('portal.referrals.payouts.cancel');
            Route::get('/portal/feedback', [FeedbackController::class, 'index'])->name('portal.feedback');
            Route::post('/portal/feedback', [FeedbackController::class, 'store'])->name('portal.feedback.store');
            Route::get('/portal/attribution', [AttributionController::class, 'show'])->name('portal.attribution');
            Route::post('/portal/attribution', [AttributionController::class, 'update'])->name('portal.attribution.update');
            Route::get('/portal/surveys', [SurveyController::class, 'index'])->name('portal.surveys.index');
            Route::get('/portal/companion', [CompanionController::class, 'index'])->name('portal.companion');
            Route::get('/portal/tracker', [TrackerController::class, 'index'])->name('portal.tracker');
            Route::post('/portal/tracker/plans/{versionId}/purchase', [TrackerController::class, 'purchase'])
                ->whereNumber('versionId')
                ->name('portal.tracker.purchase');
            Route::post('/portal/tracker/check-in', [TrackerController::class, 'checkIn'])->name('portal.tracker.check-in');
            Route::post('/portal/tracker/tasks/{taskId}/entry', [TrackerController::class, 'taskEntry'])
                ->whereNumber('taskId')
                ->name('portal.tracker.task-entry');
            Route::post('/portal/companion/messages', [CompanionController::class, 'send'])
                ->middleware('throttle:portal-companion-send')
                ->name('portal.companion.send');
            Route::post('/portal/companion/feedback/{messageId}', [CompanionController::class, 'feedback'])
                ->whereNumber('messageId')
                ->name('portal.companion.feedback');
            Route::post('/portal/companion/retry/{messageId}', [CompanionController::class, 'retry'])
                ->whereNumber('messageId')
                ->middleware('throttle:portal-companion-send')
                ->name('portal.companion.retry');
            Route::post('/portal/companion/specialist/{messageId}', [CompanionController::class, 'specialist'])
                ->whereNumber('messageId')
                ->middleware('throttle:portal-companion-send')
                ->name('portal.companion.specialist');
            Route::post('/portal/companion/reset', [CompanionController::class, 'reset'])
                ->name('portal.companion.reset');
            Route::post('/portal/surveys/{definitionId}/start', [SurveyController::class, 'start'])->whereNumber('definitionId')->name('portal.surveys.start');
            Route::get('/portal/survey-attempts/{attemptId}', [SurveyController::class, 'show'])->whereNumber('attemptId')->name('portal.surveys.show');
            Route::post('/portal/survey-attempts/{attemptId}/save', [SurveyController::class, 'save'])->whereNumber('attemptId')->name('portal.surveys.save');
            Route::post('/portal/survey-attempts/{attemptId}/complete', [SurveyController::class, 'complete'])->whereNumber('attemptId')->name('portal.surveys.complete');
            Route::get('/portal/survey-reports/{reportId}', [SurveyController::class, 'report'])->whereNumber('reportId')->name('portal.surveys.report');
            Route::get('/portal/finance/receipts/{receiptId}', FinanceReceiptController::class)
                ->whereNumber('receiptId')
                ->name('portal.finance.receipt');
            Route::get('/portal/bookings/{bookingId}', [BookingController::class, 'show'])
                ->whereNumber('bookingId')
                ->name('portal.bookings.show');
            Route::post('/portal/bookings/{bookingId}/cancel', [BookingController::class, 'cancel'])
                ->whereNumber('bookingId')
                ->name('portal.bookings.cancel');
            Route::post('/portal/bookings/{bookingId}/reschedule', [BookingController::class, 'reschedule'])
                ->whereNumber('bookingId')
                ->name('portal.bookings.reschedule');
            Route::post('/portal/preferences/timezone', [BookingController::class, 'updateTimezone'])
                ->name('portal.preferences.timezone');
            Route::post('/portal/logout', ClientLogoutController::class)->name('portal.logout');
            Route::post('/portal/channels/telegram/link', TelegramLinkController::class)
                ->name('portal.telegram.link');
            Route::get('/portal/profile', [ProfileController::class, 'show'])->name('portal.profile');
            Route::get('/portal/family', [FamilyController::class, 'index'])->name('portal.family');
            Route::post('/portal/family', [FamilyController::class, 'store'])->middleware('throttle:30,1')->name('portal.family.store');
            Route::post('/portal/family/{patientId}/invite', [FamilyController::class, 'invite'])->whereNumber('patientId')->middleware('throttle:20,1')->name('portal.family.invite');
            Route::post('/portal/family/{patientId}/revoke', [FamilyController::class, 'revoke'])->whereNumber('patientId')->name('portal.family.revoke');
            Route::post('/portal/family/{patientId}', [FamilyController::class, 'update'])->whereNumber('patientId')->middleware('throttle:30,1')->name('portal.family.update');
            Route::get('/portal/family/invitation', [PatientInvitationController::class, 'show'])->name('portal.family.invitation');
            Route::post('/portal/family/invitation/accept', [PatientInvitationController::class, 'accept'])->middleware('throttle:20,1')->name('portal.family.invitation.accept');
            Route::post('/portal/profile/cities', ProfileCitiesController::class)->middleware('throttle:60,1')->name('portal.profile.cities');
            Route::post('/portal/profile', [ProfileController::class, 'update'])->name('portal.profile.update');
            Route::post('/portal/profile/avatar', [ProfileController::class, 'avatar'])->name('portal.profile.avatar');
            Route::post('/portal/profile/currency', [ProfileController::class, 'currency'])->name('portal.profile.currency');
            Route::post('/portal/profile/consents', [ProfileController::class, 'consents'])
                ->name('portal.profile.consents');
            Route::post('/portal/profile/b2b-answer', [ProfileController::class, 'b2bAnswer'])
                ->name('portal.profile.b2b-answer');
            Route::post('/portal/b2b/leads', [B2bController::class, 'submit'])
                ->name('portal.b2b.submit');
            Route::get('/portal/onboarding', [OnboardingController::class, 'show'])->name('portal.onboarding');
            Route::post('/portal/onboarding/{stage}', [OnboardingController::class, 'update'])
                ->name('portal.onboarding.update');
        });
    });
});
