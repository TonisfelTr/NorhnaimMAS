<?php

use App\Http\Controllers\DoctorClinicMembershipController;
use App\Http\Controllers\DoctorClinicMembershipEndController;
use App\Http\Controllers\Doctors\AnalysesPanelController;
use App\Http\Controllers\Doctors\AnamnesisController;
use App\Http\Controllers\Doctors\CabinetController;
use App\Http\Controllers\Doctors\CertificatePrintContextController;
use App\Http\Controllers\Doctors\ClinicAffiliationController;
use App\Http\Controllers\Doctors\ClinicCertificateHeaderController;
use App\Http\Controllers\Doctors\ClinicTelemedicineSettingsController;
use App\Http\Controllers\Doctors\ConsiliumController;
use App\Http\Controllers\Doctors\ContactController;
use App\Http\Controllers\Doctors\DisabledPatientIdentityReviewController;
use App\Http\Controllers\Doctors\DoctorAppointmentTimezoneController;
use App\Http\Controllers\Doctors\DoctorDestinationController;
use App\Http\Controllers\Doctors\DoctorProfileController;
use App\Http\Controllers\Doctors\DocumentController;
use App\Http\Controllers\Doctors\DocumentPreviewController;
use App\Http\Controllers\Doctors\DriverCommissionController;
use App\Http\Controllers\Doctors\EpicrisisController;
use App\Http\Controllers\Doctors\EpicrisisFormContextController;
use App\Http\Controllers\Doctors\HospitalDepartmentController;
use App\Http\Controllers\Doctors\HospitalDischargeController;
use App\Http\Controllers\Doctors\HospitalDutyController;
use App\Http\Controllers\Doctors\HospitalImpersonationController;
use App\Http\Controllers\Doctors\HospitalInpatientRoomController;
use App\Http\Controllers\Doctors\HospitalRoomController;
use App\Http\Controllers\Doctors\HospitalizationReferralController;
use App\Http\Controllers\Doctors\IndexController as DoctorsIndexController;
use App\Http\Controllers\Doctors\InpatientAdmissionController;
use App\Http\Controllers\Doctors\InpatientSettingsWorkspaceController;
use App\Http\Controllers\Doctors\InstrumentalResearchController;
use App\Http\Controllers\Doctors\MedicalCardController;
use App\Http\Controllers\Doctors\MedicalComissionController;
use App\Http\Controllers\Doctors\MedicalDocumentAiTaskController;
use App\Http\Controllers\Doctors\MedicalEncounterController;
use App\Http\Controllers\Doctors\MedicalVisitConfirmationController;
use App\Http\Controllers\Doctors\MedicationAssignmentAiController;
use App\Http\Controllers\Doctors\MedicationAssignmentController;
use App\Http\Controllers\Doctors\MedicationAssignmentPrescriptionMetaController;
use App\Http\Controllers\Doctors\MilitaryCommissionDocumentController;
use App\Http\Controllers\Doctors\MseReferralController;
use App\Http\Controllers\Doctors\NeuralNetworkController;
use App\Http\Controllers\Doctors\PatientClinicDiagnosisController;
use App\Http\Controllers\Doctors\PatientDisabilityController;
use App\Http\Controllers\Doctors\PatientDisabilityVerificationController;
use App\Http\Controllers\Doctors\PatientDoctorTransferController;
use App\Http\Controllers\Doctors\PatientTestingController;
use App\Http\Controllers\Doctors\PatientUploadedDocumentReviewController;
use App\Http\Controllers\Doctors\PrescriptionsController;
use App\Http\Controllers\Doctors\ReceptionArrivalController;
use App\Http\Controllers\Doctors\ReceptionController;
use App\Http\Controllers\Doctors\ResearchController;
use App\Http\Controllers\Doctors\SettingsController;
use App\Http\Controllers\Doctors\DoctorPricelistController;
use App\Http\Controllers\Doctors\TelemedicineAvailableSlotsController;
use App\Http\Controllers\Doctors\TelemedicineEventIngestController;
use App\Http\Controllers\Doctors\TelemedicineJournalController;
use App\Http\Controllers\Doctors\TelemedicineJournalGateController;
use App\Http\Controllers\Doctors\TelemedicineProviderSessionController;
use App\Http\Controllers\Doctors\TelemedicineReminderInboxController;
use App\Http\Controllers\Doctors\TestPanelController;
use App\Http\Controllers\Doctors\TestSessionController;
use App\Http\Controllers\Doctors\TestsController;
use App\Http\Controllers\Laboratory\AuthController as LaboratoryAuthController;
use App\Http\Controllers\Laboratory\RealtimeFragmentController;
use App\Http\Controllers\Laboratory\WorkspaceController as LaboratoryWorkspaceController;
use App\Http\Controllers\LegacyVisitDocumentDraftController;
use App\Http\Controllers\Main\ArticleController;
use App\Http\Controllers\Main\BlogController;
use App\Http\Controllers\Main\ClinicController;
use App\Http\Controllers\Main\DoctorController;
use App\Http\Controllers\Main\FeedbackController;
use App\Http\Controllers\Main\IndexController as MainIndexController;
use App\Http\Controllers\Main\JurisprudenceController;
use App\Http\Controllers\Main\MedicineController;
use App\Http\Controllers\OrganizationSiteRegistrationController;
use App\Http\Controllers\Organizations\AdminOrganizationLicenseController;
use App\Http\Controllers\Organizations\OrganizationController;
use App\Http\Controllers\Organizations\OrganizationRegistrationController;
use App\Http\Controllers\PatientIdentityReviewGrantController;
use App\Http\Controllers\Patients\AppointmentBookingController;
use App\Http\Controllers\Patients\DashboardController as PatientDashboardController;
use App\Http\Controllers\Patients\IdentityController;
use App\Http\Controllers\Patients\MedicationAssignmentsController;
use App\Http\Controllers\Patients\PatientClinicAttachmentController;
use App\Http\Controllers\Patients\PatientDiagnosesController;
use App\Http\Controllers\Patients\PatientDocumentsController;
use App\Http\Controllers\Patients\PatientIdentityReviewPortalController;
use App\Http\Controllers\Patients\PatientNotificationsController;
use App\Http\Controllers\Patients\PatientRepresentativePortalController;
use App\Http\Controllers\Patients\PatientTelemedicineController;
use App\Http\Controllers\Patients\PatientTestsController;
use App\Http\Controllers\Patients\PatientVisitHistoryController;
use App\Http\Controllers\Patients\ProfileChangeRequestController;
use App\Http\Controllers\Patients\ProfileController;
use App\Http\Controllers\Patients\ResearchController as PatientResearchController;
use App\Http\Controllers\PrivatePracticeBookingController;
use App\Http\Controllers\PrivateTelemedicineController;
use App\Http\Controllers\PrivateTelemedicinePermissionController;
use App\Http\Controllers\PrivateTelemedicineProtocolController;
use App\Http\Controllers\PublicRegistrationController;
use App\Http\Controllers\RegisteredClinicalContextReviewController;
use App\Http\Controllers\RegisteredClinicalController;
use App\Http\Controllers\RegisteredClinicalOrdersController;
use App\Http\Controllers\RegisteredDoctorController;
use App\Http\Controllers\RegisteredLaboratoryController;
use App\Http\Controllers\RegisteredPrescriptionDraftController;
use App\Http\Controllers\RegisteredPrivateDoctorController;
use App\Http\Controllers\RegisteredRegistrarController;
use App\Http\Controllers\RegisteredVisitDocumentDraftController;
use App\Http\Controllers\RegistrationAccreditationRenewalController;
use App\Http\Controllers\RegistrationBookingHoldController;
use App\Http\Controllers\RegistrationClinicalHoldController;
use App\Http\Controllers\RegistrationLicenseRenewalController;
use App\Http\Controllers\RegistrationRegistryMonitoringController;
use App\Http\Controllers\RegistrationRegistryReviewController;
use App\Http\Controllers\RegistrationReviewController;
use App\Http\Controllers\TelemedicineInvitationController;
use App\Http\Controllers\TelemedicineShortSessionController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\ClinicSettingsAccessMiddleware;
use App\Http\Middleware\DoctorHardLockMiddleware;
use App\Http\Middleware\DoctorOrHospitalAdmin;
use App\Http\Middleware\EnsureClinicTelemedicineSettings;
use App\Http\Middleware\EnsureDoctorClinicMembershipPortalEnabled;
use App\Http\Middleware\EnsureLaboratoryAccess;
use App\Http\Middleware\EnsureOrganizationSitePortalEnabled;
use App\Http\Middleware\EnsurePatientAttachmentPortalEnabled;
use App\Http\Middleware\EnsurePatientIdentityReviewPortalEnabled;
use App\Http\Middleware\EnsurePatientRepresentativePortalEnabled;
use App\Http\Middleware\HospitalRoomContextMiddleware;
use App\Http\Middleware\LegacyClinicalWriteBoundary;
use App\Http\Middleware\LegacyMedicalRecordBoundary;
use App\Http\Middleware\LockClinicTypeMiddleware;
use App\Http\Middleware\ProtectRegisteredStaffWorkspace;
use App\Http\Middleware\VerifyCsrfToken as AppVerifyCsrfToken;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;

Route::get('/', MainIndexController::class)->name('main.index');
Route::middleware(['auth'])->prefix('balance')->name('balance.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Billing\BalanceController::class, 'index'])->name('index');
    Route::post('/topups', [\App\Http\Controllers\Billing\BalanceController::class, 'store'])->middleware('throttle:10,1')->name('topups.store');
    Route::post('/topups/{topup}/resume', [\App\Http\Controllers\Billing\BalanceController::class, 'resume'])->whereUuid('topup')->middleware('throttle:20,1')->name('topups.resume');
    Route::get('/topups/{topup}/status', [\App\Http\Controllers\Billing\BalanceController::class, 'status'])->whereUuid('topup')->middleware('throttle:40,1')->name('topups.status');
    Route::post('/topups/{topup}/refresh', [\App\Http\Controllers\Billing\BalanceController::class, 'refresh'])->whereUuid('topup')->middleware('throttle:20,1')->name('topups.refresh');
});
// Only the provider callback is exempted from CSRF, never the authenticated forms.
Route::post('/webhooks/yookassa', \App\Http\Controllers\Billing\YooKassaWebhookController::class)
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class])
    ->middleware('throttle:120,1')->name('billing.yookassa.webhook');
// NH_BALANCE_YOOKASSA_V1_END

Route::get('/medicines', MedicineController::class)->name('main.medicines');
Route::get('/privacy-policy', MedicineController::class)->name('main.policy');
Route::get('/feedback', FeedbackController::class)->name('main.feedback');

// NH_SECURITY_TRIAGE_20261201: no user-object dumps; runtime check also protects cached routes.
if (app()->environment('local', 'testing') && config('app.debug') === true) {
    Route::get('/test-user', function () {
        abort_unless(app()->environment('local', 'testing') && config('app.debug') === true, 404);
        return response()->json(['authenticated' => auth()->check()])->header('Cache-Control', 'no-store');
    });
}

Route::prefix('dictionary')->group(function (): void {
    Route::prefix('clinics')->group(function (): void {
        Route::get('/', [ClinicController::class, 'list'])->name('main.clinics');
        Route::get('/{clinic_id}', [ClinicController::class, 'index'])->name('main.clinics.form');
        Route::post('/feedback/{clinic_id}', [ClinicController::class, 'feedback'])
            ->name('main.clinics.form.feedback-create');
        Route::get('/filter/{city_name}', [ClinicController::class, 'list'])->name('main.clinics.filters.city');
    });

    Route::prefix('doctors')->group(function (): void {
        Route::get('/{doctor_id}', [DoctorController::class, 'index'])->whereNumber('doctor_id')->name('main.doctors.form');
    });
});

Route::prefix('blog')->middleware(\App\Http\Middleware\BlogSecurityHeaders::class)->group(function (): void {
    Route::get('/', [BlogController::class, 'list'])->name('main.blog');

    Route::middleware('auth')->group(function (): void {
        Route::get('/create', [BlogController::class, 'create'])->name('main.blog.create');
        Route::post('/', [BlogController::class, 'store'])->middleware('throttle:5,1')->name('main.blog.store');
        Route::get('/{topic_id}/edit', [BlogController::class, 'edit'])
            ->whereNumber('topic_id')->name('main.blog.edit');
        Route::put('/{topic_id}', [BlogController::class, 'update'])
            ->whereNumber('topic_id')->middleware('throttle:10,1')->name('main.blog.update');
        Route::delete('/{topic_id}', [BlogController::class, 'destroy'])
            ->whereNumber('topic_id')->middleware('throttle:10,1')->name('main.blog.destroy');
        Route::post('/{topic_id}/comments', [BlogController::class, 'comment'])
            ->whereNumber('topic_id')->middleware('throttle:10,1')->name('main.blog.comments.store');
        Route::post('/{topic_id}/ratings', [BlogController::class, 'rateTopic'])
            ->whereNumber('topic_id')->middleware('throttle:30,1')->name('main.blog.ratings.store');
        Route::post('/{topic_id}/comments/{comment}/vote', [BlogController::class, 'voteComment'])
            ->whereNumber(['topic_id', 'comment'])->middleware('throttle:30,1')->name('main.blog.comments.vote');
        Route::delete('/{topic_id}/comments/{comment}', [BlogController::class, 'destroyComment'])
            ->whereNumber(['topic_id', 'comment'])->middleware('throttle:10,1')->name('main.blog.comments.destroy');
    });

    Route::get('/category/{category_id}', [BlogController::class, 'list'])
        ->whereNumber('category_id')->name('main.blog.category');
    Route::get('/{topic_id}', [BlogController::class, 'index'])
        ->whereNumber('topic_id')->name('main.blog.topic');
});

Route::prefix('articles')->group(function (): void {
    Route::get('/', [ArticleController::class, 'list'])->name('main.articles');
    Route::get('/{article_id}', [ArticleController::class, 'index'])->name('main.articles.show');
});

Route::prefix('jurisprudence')->group(function (): void {
    Route::get('/', [JurisprudenceController::class, 'list'])->name('main.jurisprudence');
});

Route::prefix('log')->group(function (): void {
    Route::get('out', [UserController::class, 'logout'])->name('actions.logout');

    Route::post('in', [UserController::class, 'login'])
        ->middleware('throttle:10,1')
        ->name('actions.login');

    Route::post('register', [UserController::class, 'register'])
        ->middleware('throttle:5,1')
        ->name('actions.register');

    Route::post('forgot-password', [UserController::class, 'forgotPassword'])
        ->middleware('throttle:3,1')
        ->name('password.email');

    Route::get('reset-password/{token}', [UserController::class, 'showResetPassword'])
        ->name('password.reset');

    Route::post('reset-password', [UserController::class, 'resetPassword'])
        ->middleware('throttle:5,1')
        ->name('password.update');
});

Route::get('/registration/clinics', [PublicRegistrationController::class, 'options'])
    ->middleware('throttle:30,1')
    ->name('registration.options');
Route::get('/email/verify/{id}/{hash}', [PublicRegistrationController::class, 'verify'])
    ->whereNumber('id')
    ->middleware(['signed', 'throttle:10,1'])
    ->name('verification.verify');

Route::middleware(['auth', RoleMiddleware::class . ':patients'])
    ->prefix('patient')
    ->name('patients.')
    ->group(function (): void {
        Route::get('/', PatientDashboardController::class)->name('dashboard');
        Route::get('/profile', [ProfileController::class, 'index'])
            ->name('profile.index');

        Route::put('/profile', [ProfileController::class, 'update'])
            ->middleware('throttle:20,1')
            ->name('profile.update');

        Route::post('/profile/avatar', [ProfileController::class, 'avatar'])
            ->middleware('throttle:10,1')
            ->name('profile.avatar.store');

        Route::delete('/profile/avatar', [ProfileController::class, 'avatarDestroy'])
            ->middleware('throttle:10,1')
            ->name('profile.avatar.destroy');

        Route::put('/profile/password', [ProfileController::class, 'password'])
            ->middleware('throttle:5,1')
            ->name('profile.password.update');

        Route::get('/calendar', [AppointmentBookingController::class, 'index'])->name('calendar');
        Route::get('/calendar/clinics/search', [AppointmentBookingController::class, 'searchClinics'])
            ->middleware('throttle:30,1')
            ->name('calendar.clinics.search');
        Route::get('/calendar/availability', [AppointmentBookingController::class, 'availability'])
            ->middleware('throttle:60,1')
            ->name('calendar.availability');
        Route::post('/calendar', [AppointmentBookingController::class, 'store'])
            ->middleware('throttle:5,1')
            ->name('calendar.store');
        Route::get('/assignments', [MedicationAssignmentsController::class, 'index'])->name('assignments.index');
        Route::get('/research', [PatientResearchController::class, 'index'])->name('research.index');
        Route::post('/research/priority-clinic', [PatientResearchController::class, 'setPriorityClinic'])
            ->middleware('throttle:10,1')
            ->name('research.priority-clinic');
        Route::post('/assignments/priority-clinic', [MedicationAssignmentsController::class, 'setPriorityClinic'])
            ->middleware('throttle:10,1')
            ->name('assignments.priority-clinic');

        Route::get('/tests', [PatientTestsController::class, 'index'])->name('tests.index');
        Route::get('/telemedicine', [PatientTelemedicineController::class, 'index'])->name('telemedicine.index');
        Route::get('/telemedicine/short/{meeting}/{stamp}',
            [TelemedicineShortSessionController::class, 'patient'])
            ->whereUuid('meeting')->where('stamp', '[0-9a-f]{32}')
            ->middleware('throttle:20,1')->name('telemedicine.short');
        Route::get('/history', [PatientVisitHistoryController::class, 'index'])->name('history.index');
        Route::get('/diagnoses', [PatientDiagnosesController::class, 'index'])->name('diagnoses.index');
        Route::get('/notifications', [PatientNotificationsController::class, 'index'])->name('notifications.index');
        Route::get('/notifications/unread-count', [PatientNotificationsController::class, 'unreadCount'])
            ->name('notifications.unread-count');
        Route::get('/notifications/realtime-config', [PatientNotificationsController::class, 'realtimeConfig'])
            ->middleware('throttle:30,1')->name('notifications.realtime-config');
        Route::post('/notifications/broadcasting/auth', static function (\Illuminate\Http\Request $request) {
            return \Illuminate\Support\Facades\Broadcast::connection('reverb')->auth($request);
        })->middleware('throttle:120,1')->name('notifications.ws-auth');
        Route::patch('/notifications/{notification}/read', [PatientNotificationsController::class, 'markRead'])
            ->whereUuid('notification')
            ->name('notifications.read');
        Route::post('/notifications/read-all', [PatientNotificationsController::class, 'markAllRead'])
            ->name('notifications.read-all');
        Route::post('/telemedicine/{record}/join', [PatientTelemedicineController::class, 'join'])
            ->whereNumber('record')
            ->middleware('throttle:10,1')
            ->name('telemedicine.join');
        Route::get('/documents', [PatientDocumentsController::class, 'index'])->name('documents.index');
        Route::post('/documents', [PatientDocumentsController::class, 'upload'])
            ->middleware('throttle:20,1')
            ->name('documents.upload');
        Route::get('/documents/{document}/preview', [PatientDocumentsController::class, 'preview'])
            ->whereNumber('document')
            ->name('documents.preview');
        Route::get('/documents/{document}/download', [PatientDocumentsController::class, 'download'])
            ->whereNumber('document')
            ->name('documents.download');
        Route::delete('/documents/{document}', [PatientDocumentsController::class, 'destroy'])
            ->whereNumber('document')
            ->middleware('throttle:20,1')
            ->name('documents.destroy');

        Route::post('/tests/assignments/{assignment}/start', [PatientTestsController::class, 'startAssigned'])
            ->whereNumber('assignment')
            ->middleware('throttle:10,1')
            ->name('tests.assignments.start');
        Route::post('/tests/self/{test}/start', [PatientTestsController::class, 'startSelf'])
            ->whereNumber('test')
            ->middleware('throttle:10,1')
            ->name('tests.self.start');
        Route::get('/tests/sessions/{session}/run', [PatientTestsController::class, 'run'])
            ->whereNumber('session')
            ->name('tests.run');
        Route::get('/tests/sessions/{session}/payload', [PatientTestsController::class, 'payload'])
            ->whereNumber('session')
            ->middleware('throttle:60,1')
            ->name('tests.payload');
        Route::post('/tests/sessions/{session}/save', [PatientTestsController::class, 'saveAnswer'])
            ->whereNumber('session')
            ->middleware('throttle:120,1')
            ->name('tests.save');
        Route::post('/tests/sessions/{session}/finish', [PatientTestsController::class, 'finish'])
            ->whereNumber('session')
            ->middleware('throttle:10,1')
            ->name('tests.finish');
        Route::get('/tests/sessions/{session}/result', [PatientTestsController::class, 'result'])
            ->whereNumber('session')
            ->name('tests.result');

        Route::get(
            '/identity',
            [IdentityController::class, 'index']
        )->name('identity.index');

        Route::post(
            '/identity',
            [IdentityController::class, 'submit']
        )
            ->middleware('throttle:5,1')
            ->name('identity.submit');

        Route::post(
            '/identity/verify',
            [IdentityController::class, 'verify']
        )
            ->middleware('throttle:5,1')
            ->name('identity.verify');

        Route::post('/profile/change-requests', [ProfileChangeRequestController::class, 'store'])
            ->middleware('throttle:5,1')
            ->name('profile.change-requests.store');

        Route::prefix('private-booking')->name('private-booking.')->group(function (): void {
            Route::get('/', [PrivatePracticeBookingController::class, 'index'])
                ->middleware('throttle:30,1')
                ->name('index');
            Route::get('/{doctor}', [PrivatePracticeBookingController::class, 'show'])
                ->whereNumber('doctor')
                ->middleware('throttle:30,1')
                ->name('show');
            Route::post('/{doctor}', [PrivatePracticeBookingController::class, 'store'])
                ->whereNumber('doctor')
                ->middleware('throttle:5,1')
                ->name('store');
            Route::delete('/appointments/{record}', [PrivatePracticeBookingController::class, 'cancel'])
                ->whereNumber('record')
                ->middleware('throttle:10,1')
                ->name('cancel');
            Route::get('/appointments/{record}/video', [PrivateTelemedicineController::class, 'show'])
                ->whereNumber('record')
                ->middleware('throttle:30,1,private-video-patient-show-')
                ->name('video.show');
            Route::post('/appointments/{record}/video/join', [PrivateTelemedicineController::class, 'join'])
                ->whereNumber('record')
                ->middleware('throttle:15,1,private-video-patient-join-')
                ->name('video.join');
        });
    });

Route::prefix('api')->group(function (): void {
    require __DIR__ . '/api.php';
});

Route::middleware(['auth', DoctorOrHospitalAdmin::class])
    ->prefix('doctors')
    ->name('doctors.')
    ->group(function (): void {
        Route::get(
            '/patient-profile-change-requests',
            [DisabledPatientIdentityReviewController::class, 'index']
        )->name('patient-profile-change-requests.index');

        Route::post(
            '/patient-profile-change-requests/{changeRequest}/approve',
            [DisabledPatientIdentityReviewController::class, 'approve']
        )->whereNumber('changeRequest')
            ->middleware('throttle:20,1')
            ->name('patient-profile-change-requests.approve');

        Route::post(
            '/patient-profile-change-requests/{changeRequest}/reject',
            [DisabledPatientIdentityReviewController::class, 'reject']
        )->whereNumber('changeRequest')
            ->middleware('throttle:20,1')
            ->name('patient-profile-change-requests.reject');

        Route::post(
            '/patient-link-requests/{linkRequest}/approve',
            [DisabledPatientIdentityReviewController::class, 'approveLink']
        )->whereNumber('linkRequest')
            ->middleware('throttle:10,1')
            ->name('patient-link-requests.approve');

        Route::post(
            '/patient-link-requests/{linkRequest}/reject',
            [DisabledPatientIdentityReviewController::class, 'rejectLink']
        )->whereNumber('linkRequest')
            ->middleware('throttle:10,1')
            ->name('patient-link-requests.reject');

        Route::get('/', [DoctorsIndexController::class, 'index'])->name('main');
        Route::get('/telemedicine-reminders',
            [TelemedicineReminderInboxController::class, 'index'])
            ->name('telemedicine-reminders.index');
        Route::post('/telemedicine-reminders/{id}/read',
            [TelemedicineReminderInboxController::class, 'markRead'])
            ->whereUuid('id')->middleware('throttle:60,1')
            ->name('telemedicine-reminders.read');
        Route::get('/patients/{patient:id}', [MedicalCardController::class, 'index'])
            ->whereNumber('patient')
            ->name('patients.medical_card');
        Route::get('/patients/{patient:id}/diagnoses/search',
            [PatientClinicDiagnosisController::class, 'search'])
            ->whereNumber('patient')->middleware('throttle:60,1')
            ->name('patients.diagnosis.search');
        Route::post('/patients/{patient:id}/diagnosis',
            [PatientClinicDiagnosisController::class, 'store'])
            ->whereNumber('patient')->middleware('throttle:12,1')
            ->name('patients.diagnosis.store');

        Route::get('/patients/{patient:id}/doctor-transfer/candidates', [PatientDoctorTransferController::class, 'candidates'])
            ->whereNumber('patient')->middleware('throttle:60,1')
            ->name('patients.doctor-transfer.candidates');
        Route::post('/patients/{patient:id}/doctor-transfer', [PatientDoctorTransferController::class, 'store'])
            ->whereNumber('patient')->middleware('throttle:10,1')
            ->name('patients.doctor-transfer.store');

        Route::post('/patients/{patient:id}/disability', [PatientDisabilityController::class, 'save'])
            ->whereNumber('patient')->middleware('throttle:20,1')
            ->name('patients.disability.save');

        Route::post('/patients/{patient:id}/disability/verification', [PatientDisabilityController::class, 'verification'])
            ->whereNumber('patient')->middleware('throttle:10,1')
            ->name('patients.disability.verification');

        Route::post('/patients/{patient:id}/visits/{registryRecord}/encounter', [MedicalEncounterController::class, 'save'])
            ->whereNumber('registryRecord')
            ->middleware('throttle:30,1')
            ->name('patients.visits.encounter.save');

        Route::get('/patients/{patient:id}/visits/{registryRecord}/protocol', [MedicalEncounterController::class, 'printProtocol'])
            ->whereNumber('registryRecord')
            ->name('patients.visits.protocol.print');

        Route::post(
            '/patients/{patient:id}/disability/verify-document',
            [PatientDisabilityVerificationController::class, 'verify']
        )
            ->whereNumber('patient')
            ->middleware('throttle:10,1')
            ->name('patients.disability.verify-document');

        Route::get(
            '/patients/{patient:id}/telemedicine/available-slots',
            TelemedicineAvailableSlotsController::class
        )
            ->whereNumber('patient')
            ->middleware('throttle:60,1')
            ->name('patients.telemedicine.available-slots');

        Route::post('/workbench/assignments/{assignment}/attending', [DoctorsIndexController::class, 'updateAttendingDoctor'])
            ->whereNumber('assignment')
            ->name('workbench.attending.update');

        Route::prefix('patients/{patient:id}/ai-document-tasks')
            ->name('patients.ai-document-tasks.')
            ->group(function (): void {
                Route::post('/', [MedicalDocumentAiTaskController::class, 'store'])->name('store');
                Route::get('/{task}', [MedicalDocumentAiTaskController::class, 'show'])
                    ->whereUuid('task')
                    ->name('show');
                Route::post('/{task}/cancel', [MedicalDocumentAiTaskController::class, 'cancel'])
                    ->whereUuid('task')
                    ->name('cancel');
                Route::post('/{task}/anamneses/confirm', [MedicalDocumentAiTaskController::class, 'confirmAnamneses'])
                    ->whereUuid('task')
                    ->name('anamneses.confirm');
            });

        Route::get(
            'patients/{patient:id}/epicrisis-form-context',
            [EpicrisisFormContextController::class, 'show']
        )
            ->whereNumber('patient')
            ->name('patients.epicrisis.form-context');

        Route::get(
            'patients/{patient:id}/certificate/print-context',
            [CertificatePrintContextController::class, 'show']
        )
            ->whereNumber('patient')
            ->name('patients.certificate.print-context');

        Route::prefix('profile')->name('profile.')->group(function (): void {
            Route::get('/', [DoctorProfileController::class, 'index'])->name('index');
            Route::post('/photo', [DoctorProfileController::class, 'photo'])->name('photo');
            Route::post('/credentials', [DoctorProfileController::class, 'credentialStore'])->name('credentials.store');
            Route::post('/credentials/{credential}/verify', [DoctorProfileController::class, 'credentialVerify'])
                ->whereNumber('credential')
                ->name('credentials.verify');
            Route::get('/credentials/{credential}/download', [DoctorProfileController::class, 'credentialDownload'])
                ->whereNumber('credential')
                ->name('credentials.download');
            Route::patch('/', [DoctorProfileController::class, 'update'])->name('update');
            Route::delete('/photo', [DoctorProfileController::class, 'photoDestroy'])->name('photo.destroy');
        });
    });

Route::middleware([
    RoleMiddleware::class . (config('app.debug') ? ':admins|doctors' : ':doctors'),
    DoctorHardLockMiddleware::class,
])->prefix('doctors')->name('doctors.')->group(function (): void {
    Route::prefix('referrals/hospital')->name('referrals.hospital.')->group(function (): void {
        Route::get('/', [HospitalizationReferralController::class, 'index'])->name('index');
        Route::get('/create', [HospitalizationReferralController::class, 'create'])->name('create');
        Route::get('/planned', [HospitalizationReferralController::class, 'planned'])->name('planned');
        Route::get('/emergency', [HospitalizationReferralController::class, 'emergency'])->name('emergency');
        Route::get('/patient/{patient}/context', [HospitalizationReferralController::class, 'patientContext'])
            ->whereNumber('patient')
            ->name('patient_context');
        Route::get('/print/blank', [HospitalizationReferralController::class, 'printBlank'])->name('print_blank');
        Route::post('/print/preview', [HospitalizationReferralController::class, 'printPreview'])
            ->name('print_preview');
        Route::get('/print/{referral}', [HospitalizationReferralController::class, 'printFilled'])
            ->whereNumber('referral')
            ->name('print_filled');
        Route::post('/', [HospitalizationReferralController::class, 'store'])->name('store');
        Route::post('/analyze', [HospitalizationReferralController::class, 'analyze'])
            ->middleware('throttle:6,1')
            ->name('analyze');
    });
    Route::prefix('prescriptions')->name('prescriptions.')->group(function (): void {
        Route::get('/', [PrescriptionsController::class, 'index'])->name('index');
        Route::get('/create', [PrescriptionsController::class, 'create'])->name('new');
        Route::post('/store', [PrescriptionsController::class, 'store'])->name('store');
        Route::get('/drugs', [PrescriptionsController::class, 'base'])->name('base');
        Route::post('/print', [PrescriptionsController::class, 'print'])->name('print');
        Route::get('/print/{id}', [PrescriptionsController::class, 'printForTable'])->name('print.from_table');
        Route::post('/repeat/{prescription}', [PrescriptionsController::class, 'repeatPrescription'])
            ->name('repeat');
    });

    Route::prefix('reception')->name('reception.')->group(function (): void {
        Route::get('/', [ReceptionController::class, 'index'])->name('index');
        Route::get('/create', [ReceptionController::class, 'create'])->name('create');
        Route::get('/availability', [ReceptionController::class, 'availability'])->name('availability');
        Route::post('/store', [ReceptionController::class, 'store'])->name('store');
        Route::get('/archives', [ReceptionController::class, 'archives'])->name('archives');
        Route::get('/edit/{registryRecord}', [ReceptionController::class, 'edit'])->name('edit');
        Route::post('/edit/{id}', [ReceptionController::class, 'update'])->name('update');
        Route::post('/delete/{id}', [ReceptionController::class, 'destroy'])->name('destroy');
        Route::prefix('tests')->name('tests.')->group(function (): void {
            Route::get('/run/{session}', [TestSessionController::class, 'run'])->name('run');
            Route::get('/{session}/payload', [TestSessionController::class, 'payload'])->name('payload');
            Route::post('/{session}/submit', [TestSessionController::class, 'submit'])->name('submit');
            Route::post('/{session}/finish', [TestSessionController::class, 'finish'])->name('finish');
            Route::post('/{session}/force-finish', [TestSessionController::class, 'forceFinish'])
                ->name('force-finish');
        });
    });

    Route::prefix('patients')->name('patients.')->group(function (): void {
        Route::post('/analyze-anamnesis', [NeuralNetworkController::class, 'analyzeAnamnesis'])
            ->name('analyze.anamnesis');

        Route::prefix('{patient:id}')->where(['patient' => '\d+'])->group(function (): void {
            Route::post('/', [MedicalCardController::class, 'update'])->name('medical_card.update');

            Route::post('/anamneses/store', [AnamnesisController::class, 'store'])
                ->middleware(LegacyClinicalWriteBoundary::class)
                ->name('anamneses.store');
            Route::get('/anamneses/{anamnesis:id}', [AnamnesisController::class, 'show'])
                ->middleware(LegacyMedicalRecordBoundary::class . ':anamnesis,read')
                ->name('anamneses.show');

            Route::post('/documents/store', [DocumentController::class, 'upload'])
                ->middleware(LegacyClinicalWriteBoundary::class)
                ->name('documents.upload');
            Route::middleware(LegacyMedicalRecordBoundary::class . ':document,read')->group(function (): void {
                Route::get('/documents/{document:id}', [DocumentController::class, 'download'])
                    ->name('documents.download');
                Route::get('/documents/{document:id}/preview', DocumentPreviewController::class)
                    ->name('documents.preview');
            });
            Route::post('/documents/{document:id}/delete', [DocumentController::class, 'delete'])
                ->middleware(LegacyMedicalRecordBoundary::class . ':document,author')
                ->name('documents.delete');
            Route::post('/documents/{document:id}/review', [PatientUploadedDocumentReviewController::class, 'store'])
                ->middleware(LegacyMedicalRecordBoundary::class . ':document,read')
                ->name('documents.review');

            Route::post('/medication-assignments', [MedicationAssignmentController::class, 'store'])
                ->middleware(LegacyClinicalWriteBoundary::class)
                ->name('medication-assignments.store');
            Route::patch('/medication-assignments/{assignment}', [MedicationAssignmentController::class, 'updateStatus'])
                ->whereNumber('assignment')
                ->middleware(LegacyMedicalRecordBoundary::class . ':assignment,author')
                ->name('medication-assignments.status');
            Route::get('/medication-assignments/drugs/{drug}/reference', [MedicationAssignmentController::class, 'reference'])
                ->whereNumber('drug')
                ->name('medication-assignments.reference');

            Route::post('/epicrisis/store', [EpicrisisController::class, 'store'])
                ->middleware(LegacyClinicalWriteBoundary::class)
                ->name('epicrisis.store');
            Route::get('/epicrisis/{epicrisis:id}', [EpicrisisController::class, 'show'])
                ->middleware(LegacyMedicalRecordBoundary::class . ':epicrisis,read')
                ->name('epicrisis.show');
            Route::middleware(LegacyMedicalRecordBoundary::class . ':epicrisis,author')->group(function (): void {
                Route::post('/epicrisis/{epicrisis:id}/delete', [EpicrisisController::class, 'delete'])
                    ->name('epicrisis.delete');
                Route::get('/epicrisis/{epicrisis:id}/edit', [EpicrisisController::class, 'edit'])
                    ->name('epicrisis.edit');
                Route::post('/epicrisis/{epicrisis:id}/update', [EpicrisisController::class, 'update'])
                    ->name('epicrisis.update');
            });
        });

        Route::post('/researches/{patient:id}/store', [ResearchController::class, 'store'])
            ->middleware(LegacyClinicalWriteBoundary::class)
            ->name('researches.store');
        Route::middleware(LegacyMedicalRecordBoundary::class . ':labResearch,author')->group(function (): void {
            Route::post('/researches/{patient:id}/{labResearch:id}/update', [ResearchController::class, 'update'])
                ->name('researches.update');
            Route::post('/researches/{labResearch:id}/delete', [ResearchController::class, 'delete'])
                ->name('researches.delete');
        });
        Route::middleware(LegacyMedicalRecordBoundary::class . ':labResearch,read')->group(function (): void {
            Route::get('/researches/{labResearch:id}/patient/{patient:id}/print', [ResearchController::class, 'print'])
                ->withoutScopedBindings()
                ->name('researches.print');
            Route::post('/researches/{labResearch:id}/show', [ResearchController::class, 'markAsRead'])
                ->name('researches.show');
        });
        Route::patch(
            '/researches/{labResearch:id}/results/{parameter}/fill-missing',
            [ResearchController::class, 'fillMissingResultValue']
        )
            ->whereNumber('parameter')
            ->middleware(LegacyMedicalRecordBoundary::class . ':labResearch,author')
            ->name('researches.result.fill-missing');
        Route::patch('/researches/{labResearch:id}/results/{parameter}/value', [ResearchController::class, 'changeResultValue'])
            ->whereNumber('parameter')
            ->middleware(PermissionMiddleware::class . ':doctor.analyses.change')
            ->middleware(LegacyMedicalRecordBoundary::class . ':labResearch,author')
            ->name('researches.result.change');

        Route::prefix('instrumentals')->group(function (): void {
            Route::post('/{patient}/store', [InstrumentalResearchController::class, 'store'])
                ->middleware(LegacyClinicalWriteBoundary::class)
                ->name('instrumentals.store');
            Route::middleware(LegacyMedicalRecordBoundary::class . ':instrumentalResearch,author')
                ->group(function (): void {
                    Route::post('/{instrumentalResearch}/update', [InstrumentalResearchController::class, 'update'])
                        ->name('instrumentals.update');
                    Route::post('/{patient}/{instrumentalResearch}/result', [InstrumentalResearchController::class, 'result'])
                        ->name('instrumentals.result');
                    Route::post('/{patient}/{instrumentalResearch}/delete', [InstrumentalResearchController::class, 'destroy'])
                        ->name('instrumentals.delete');
                });
            Route::middleware(LegacyMedicalRecordBoundary::class . ':instrumentalResearch,read')
                ->group(function (): void {
                    Route::get('/{patient}/{instrumentalResearch}/view', [InstrumentalResearchController::class, 'viewed'])
                        ->name('instrumentals.view');
                    Route::get('/{patient}/{instrumentalResearch}/media/{media}', [InstrumentalResearchController::class, 'viewMedia'])
                        ->scopeBindings()
                        ->name('instrumentals.media.view');
                });
        });

        Route::get('/tests/list', [TestsController::class, 'listTests'])->name('tests.list');
        Route::get('/{patient}/tests/assignments', [TestsController::class, 'listAssignments'])
            ->name('tests.assignments');
        Route::post('/{patient}/tests/assign', [TestsController::class, 'assignTest'])->name('tests.assign');

        Route::post('/sessions/{session}/cancel', [TestsController::class, 'cancelSession'])
            ->name('sessions.cancel');
        Route::get('/sessions/{session}/result', [TestsController::class, 'sessionResult'])
            ->name('sessions.result');
        Route::get('/sessions/{session}/results', [TestsController::class, 'resultsPage'])
            ->name('sessions.results.page');
        Route::get('/sessions/{session}', [TestsController::class, 'show'])->name('sessions.show');
        Route::post('/responses/{response}/code', [TestsController::class, 'saveResponseCode'])
            ->name('responses.code');
        Route::post('/responses/{response}/rubric', [TestsController::class, 'saveRubricScore'])
            ->name('responses.rubric');
        Route::post('/sessions/{session}/finish', [TestsController::class, 'finish'])->name('sessions.finish');
        Route::post('/sessions/{session}/submit', [TestsController::class, 'submit'])
            ->name('sessions.session.submit');
        Route::post('/sessions/{session}/restart', [TestsController::class, 'restart'])->name('sessions.restart');

        Route::get('/testing/session/{token}', [PatientTestingController::class, 'form'])->name('session.form');

        Route::post('/tests/{assignment}/start', [TestSessionController::class, 'start'])->name('tests.start');

        Route::post('/ts/{token?}/unlock', [TestSessionController::class, 'unlock'])->name('ts.unlock');

        Route::prefix('contacts')->group(function (): void {
            Route::post('/', [ContactController::class, 'store'])->name('contacts.store');
            Route::put('/{contact}', [ContactController::class, 'update'])->name('contacts.update');
            Route::delete('/{contact}', [ContactController::class, 'destroy'])->name('contacts.destroy');
        });
    });

    Route::prefix('tests')->name('tests.')->group(function (): void {
        Route::get('/', [TestPanelController::class, 'index'])->name('index');
        Route::get('/mine', [TestPanelController::class, 'mine'])->name('mine');
        Route::post('/store/images', [TestPanelController::class, 'storeImageTest'])->name('store-image-test');
        Route::post('/store/questionnaire', [TestPanelController::class, 'storeQuestionnaireTest'])
            ->name('store-questionnaire-test');
        Route::post('/store/cardsort', [TestPanelController::class, 'storeSortTest'])->name('store-card-sort-test');
        Route::post('/delete/{test}', [TestPanelController::class, 'destroy'])->name('destroy');
    });

    Route::get('/tests/{assignment}/pin', [TestSessionController::class, 'form'])->name('tests.pin.form');
    Route::post('/tests/{assignment}/pin', [TestSessionController::class, 'verify'])->name('tests.pin.verify');
    Route::get('/tests/{session}/final-pin', [TestSessionController::class, 'finalPinForm'])
        ->name('tests.final_pin.form');
    Route::post('/tests/{session}/final-pin', [TestSessionController::class, 'finalPinVerify'])
        ->name('tests.final_pin.verify');

    Route::prefix('analyses')->name('analyses.')->group(function (): void {
        Route::get('/', [AnalysesPanelController::class, 'overview'])->name('index');
        Route::get('/journal', [AnalysesPanelController::class, 'journal'])->name('journal');
        Route::get('/critical', [AnalysesPanelController::class, 'critical'])->name('critical');
        Route::get('/dynamics', [AnalysesPanelController::class, 'dynamics'])->name('dynamics');

        Route::get('/assignments/patients/search', [AnalysesPanelController::class, 'assignmentSearchPatients'])
            ->name('assignments.patients.search');
        Route::get('/assignments/parameters/search', [AnalysesPanelController::class, 'assignmentSearchParameters'])
            ->name('assignments.parameters.search');
        Route::get('/assignments', [AnalysesPanelController::class, 'assignments'])->name('assignments');
        Route::post('/assignments', [AnalysesPanelController::class, 'assignmentsStore'])
            ->name('assignments.store');
        Route::get('/assignments/{labResearch}/print', [AnalysesPanelController::class, 'assignmentPrint'])
            ->whereNumber('labResearch')
            ->middleware(LegacyMedicalRecordBoundary::class . ':labResearch,author')
            ->name('assignments.print');
    });

    Route::prefix('destinations')->name('destinations.')->group(function (): void {
        Route::post('/preview', [DoctorDestinationController::class, 'preview'])->name('destination.preview');
        Route::post('/store', [DoctorDestinationController::class, 'store'])->name('destination.store');
        Route::get('/print/{doctor_destination}', [DoctorDestinationController::class, 'print'])
            ->name('destination.print');
    });

    Route::prefix('consiliums')->name('consiliums.')->group(function (): void {
        Route::post('/store', [ConsiliumController::class, 'store'])->name('store');
    });

    Route::prefix('commissions')->name('commissions.')->group(function (): void {
        Route::get('/', [MedicalComissionController::class, 'index'])->name('index');
        Route::get('/create', [MedicalComissionController::class, 'create'])->name('create');
        Route::post('/', [MedicalComissionController::class, 'store'])->name('store');

        Route::prefix('military')->name('military.')->group(function (): void {
            Route::get('/', [MilitaryCommissionDocumentController::class, 'index'])->name('index');
            Route::get('/create', [MilitaryCommissionDocumentController::class, 'create'])->name('create');
            Route::post('/', [MilitaryCommissionDocumentController::class, 'store'])->name('store');
            Route::get('/{militaryDocument}', [MilitaryCommissionDocumentController::class, 'show'])
                ->whereNumber('militaryDocument')
                ->name('show');
            Route::get('/{militaryDocument}/edit', [MilitaryCommissionDocumentController::class, 'edit'])
                ->whereNumber('militaryDocument')
                ->name('edit');
            Route::put('/{militaryDocument}', [MilitaryCommissionDocumentController::class, 'update'])
                ->whereNumber('militaryDocument')
                ->name('update');
            Route::delete('/{militaryDocument}', [MilitaryCommissionDocumentController::class, 'destroy'])
                ->whereNumber('militaryDocument')
                ->name('destroy');
            Route::get('/{militaryDocument}/print', [MilitaryCommissionDocumentController::class, 'print'])
                ->whereNumber('militaryDocument')
                ->name('print');
        });

        Route::prefix('mse')->name('mse.')->group(function (): void {
            Route::get('/', [MseReferralController::class, 'index'])->name('index');
            Route::get('/create', [MseReferralController::class, 'create'])->name('create');
            Route::post('/', [MseReferralController::class, 'store'])->name('store');
            Route::post('/consent/preview', [MseReferralController::class, 'consentPreview'])
                ->name('consent-preview');
            Route::get('/{mseReferral}', [MseReferralController::class, 'show'])
                ->whereNumber('mseReferral')
                ->name('show');
            Route::get('/{mseReferral}/edit', [MseReferralController::class, 'edit'])
                ->whereNumber('mseReferral')
                ->name('edit');
            Route::put('/{mseReferral}', [MseReferralController::class, 'update'])
                ->whereNumber('mseReferral')
                ->name('update');
            Route::delete('/{mseReferral}', [MseReferralController::class, 'destroy'])
                ->whereNumber('mseReferral')
                ->name('destroy');
            Route::get('/{mseReferral}/print', [MseReferralController::class, 'print'])
                ->whereNumber('mseReferral')
                ->name('print');
            Route::get('/{mseReferral}/consent/print', [MseReferralController::class, 'consentPrint'])
                ->whereNumber('mseReferral')
                ->name('consent-print');
            Route::get('/{mseReferral}/consent-document', [MseReferralController::class, 'consentDocument'])
                ->whereNumber('mseReferral')
                ->name('consent-document');
        });

        Route::prefix('driver')->name('driver.')->group(function (): void {
            Route::get('/', [DriverCommissionController::class, 'index'])->name('index');
            Route::get('/create', [DriverCommissionController::class, 'create'])->name('create');
            Route::post('/', [DriverCommissionController::class, 'store'])->name('store');
            Route::get('/print/blank', [DriverCommissionController::class, 'printBlank'])->name('print-blank');
            Route::get('/{driverCommission}', [DriverCommissionController::class, 'show'])
                ->whereNumber('driverCommission')
                ->name('show');
            Route::get('/{driverCommission}/edit', [DriverCommissionController::class, 'edit'])
                ->whereNumber('driverCommission')
                ->name('edit');
            Route::put('/{driverCommission}', [DriverCommissionController::class, 'update'])
                ->whereNumber('driverCommission')
                ->name('update');
            Route::delete('/{driverCommission}', [DriverCommissionController::class, 'destroy'])
                ->whereNumber('driverCommission')
                ->name('destroy');
            Route::get('/{driverCommission}/print', [DriverCommissionController::class, 'print'])
                ->whereNumber('driverCommission')
                ->name('print');
        });
    });

    Route::prefix('inpatient/admissions')->name('inpatient.admissions.')->group(function (): void {
        Route::get('/', [InpatientAdmissionController::class, 'index'])->name('index');
        Route::get('/options', [InpatientAdmissionController::class, 'options'])->name('options');
        Route::get('/patients/search', [InpatientAdmissionController::class, 'searchPatients'])
            ->name('patients.search');
        Route::post('/', [InpatientAdmissionController::class, 'store'])->name('store');
    });

    Route::get('/inpatient/discharges', [HospitalDischargeController::class, 'index'])
        ->name('inpatient.discharges.index');

    Route::get('/inpatient/rooms', [HospitalInpatientRoomController::class, 'index'])
        ->name('inpatient.rooms.index');

    Route::get('/inpatient/rooms/patients/search', [HospitalRoomController::class, 'patientSearch'])
        ->name('inpatient.rooms.patients.search');

    Route::post('/inpatient/rooms/beds/{bed}/assign', [HospitalRoomController::class, 'assignBed'])
        ->whereNumber('bed')
        ->name('inpatient.rooms.beds.assign');

    Route::post('/inpatient/rooms/beds/{bed}/release', [HospitalRoomController::class, 'releaseBed'])
        ->whereNumber('bed')
        ->name('inpatient.rooms.beds.release');
});

Route::middleware('auth')->prefix('doctors')->name('doctors.')->group(function (): void {
    Route::middleware([ClinicSettingsAccessMiddleware::class, DoctorHardLockMiddleware::class])->group(function (): void {
        Route::post(
            'settings/clinic-affiliations/hospitals/{hospital}/login-as',
            [HospitalImpersonationController::class, 'enter']
        )
            ->whereNumber('hospital')
            ->name('hospital-impersonation.enter');

        Route::middleware(HospitalRoomContextMiddleware::class)
            ->prefix('hospital-impersonation/hospitals/{hospital}/rooms')
            ->name('hospital-impersonation.rooms.')
            ->group(function (): void {
                Route::get('/', [HospitalRoomController::class, 'index'])->name('index');
                Route::get('/data', [HospitalRoomController::class, 'data'])->name('data');
                Route::post('/', [HospitalRoomController::class, 'store'])->name('store');
                Route::post('/{room}/layout', [HospitalRoomController::class, 'saveLayout'])
                    ->whereNumber('room')
                    ->name('layout');
                Route::post('/{room}/delete', [HospitalRoomController::class, 'destroy'])
                    ->whereNumber('room')
                    ->name('delete');
                Route::post('/{room}', [HospitalRoomController::class, 'update'])
                    ->whereNumber('room')
                    ->name('update');
            });

        Route::prefix('settings')->name('settings.')->group(function (): void {
            Route::get('clinic-affiliations', [ClinicAffiliationController::class, 'index'])
                ->name('clinic-affiliations.index');

            Route::post('clinic-affiliations', [ClinicAffiliationController::class, 'update'])
                ->name('clinic-affiliations.update');

            Route::post('clinic-affiliations/create', [ClinicAffiliationController::class, 'store'])
                ->name('clinic-affiliations.store');

            Route::get('/', [SettingsController::class, 'index'])->name('index');
            Route::post('/', [SettingsController::class, 'update'])
                ->middleware(LockClinicTypeMiddleware::class)
                ->name('index.update');
            Route::post('/employees/update', [SettingsController::class, 'updateEmployee'])
                ->name('employees.update');

            Route::get('/pricelist', [DoctorPricelistController::class, 'index'])
                ->name('pricelist');
            Route::post('/pricelist', [DoctorPricelistController::class, 'save'])
                ->middleware('throttle:30,1')
                ->name('pricelist.save');
            Route::post('/pricelist/mode', [DoctorPricelistController::class, 'updateMode'])
                ->middleware('throttle:10,1')
                ->name('pricelist.mode');

            Route::prefix('/certificate-header')->name('certificate-header.')->group(function (): void {
                Route::get('/', [ClinicCertificateHeaderController::class, 'index'])->name('index');
                Route::post('/', [ClinicCertificateHeaderController::class, 'store'])->name('store');
                Route::delete('/', [ClinicCertificateHeaderController::class, 'destroy'])->name('destroy');
                Route::get('/image', [ClinicCertificateHeaderController::class, 'settingsImage'])->name('image');
            });

            Route::middleware(EnsureClinicTelemedicineSettings::class)
                ->prefix('/telemedicine')
                ->name('telemedicine.')
                ->group(function (): void {
                    Route::get('/', [ClinicTelemedicineSettingsController::class, 'index'])->name('index');
                    Route::post('/', [ClinicTelemedicineSettingsController::class, 'update'])->name('update');
                });

            Route::prefix('/offices')->group(function (): void {
                Route::get('/', [CabinetController::class, 'index'])->name('offices');
                Route::post('/store', [CabinetController::class, 'store'])->name('offices.store');
                Route::post('/update', [CabinetController::class, 'clinicDoctorUpdate'])->name('offices.update');
                Route::post('/delete', [CabinetController::class, 'deleteCabinet'])->name('offices.delete');
                Route::post('/buildings', [CabinetController::class, 'storeBuilding'])
                    ->name('offices.buildings.store');
                Route::post('/buildings/update', [CabinetController::class, 'updateBuilding'])
                    ->name('offices.buildings.update');
                Route::post('/buildings/delete', [CabinetController::class, 'deleteBuilding'])
                    ->name('offices.buildings.delete');
            });

            Route::get('/districts', [CabinetController::class, 'districts'])->name('districts');
            Route::post('/districts', [CabinetController::class, 'storeDistrict'])->name('districts.store');
            Route::post('/districts/{district}', [CabinetController::class, 'updateDistrict'])
                ->whereNumber('district')
                ->name('districts.update');
            Route::post('/districts/{district}/transfer', [CabinetController::class, 'transferDistrict'])
                ->whereNumber('district')
                ->name('districts.transfer');
            Route::post('/districts/{district}/separate', [CabinetController::class, 'separateDistrict'])
                ->whereNumber('district')
                ->name('districts.separate');
            Route::post('/districts/{district}/delete', [CabinetController::class, 'deleteDistrict'])
                ->whereNumber('district')
                ->name('districts.delete');
            Route::get('/districts/clinic-schedule', [CabinetController::class, 'clinicSchedule'])
                ->name('clinic-schedule');
            Route::post('/districts/clinic-schedule/update', [CabinetController::class, 'clinicScheduleUpdate'])
                ->name('clinic-schedule.update');

            Route::post('/districts/clinic-schedule/exceptions', [CabinetController::class, 'clinicScheduleExceptionStore'])
                ->name('clinic-schedule.exceptions.store');

            Route::post(
                '/districts/clinic-schedule/exceptions/{exception}',
                [CabinetController::class, 'clinicScheduleExceptionUpdate']
            )
                ->whereNumber('exception')
                ->name('clinic-schedule.exceptions.update');

            Route::post(
                '/districts/clinic-schedule/exceptions/{exception}/delete',
                [CabinetController::class, 'clinicScheduleExceptionDelete']
            )
                ->whereNumber('exception')
                ->name('clinic-schedule.exceptions.delete');

            Route::get('/districts/doctors', [CabinetController::class, 'indexDoctorScheduleTable'])
                ->name('doctors-schedule');

            Route::get('/vacation-schedule', [CabinetController::class, 'vacationSchedule'])
                ->name('vacation-schedule');
            Route::post('/vacation-schedule', [CabinetController::class, 'vacationScheduleStore'])
                ->name('vacation-schedule.store');
            Route::post('/vacation-schedule/{vacation}', [CabinetController::class, 'vacationScheduleUpdate'])
                ->whereNumber('vacation')
                ->name('vacation-schedule.update');
            Route::post('/vacation-schedule/{vacation}/delete', [CabinetController::class, 'vacationScheduleDelete'])
                ->whereNumber('vacation')
                ->name('vacation-schedule.delete');

            Route::get('/duty-schedule', [HospitalDutyController::class, 'index'])->name('duty-schedule');
            Route::post('/duty-schedule', [HospitalDutyController::class, 'store'])->name('duty-schedule.store');
            Route::post('/duty-schedule/{duty}', [HospitalDutyController::class, 'update'])
                ->whereNumber('duty')
                ->name('duty-schedule.update');
            Route::post('/duty-schedule/{duty}/delete', [HospitalDutyController::class, 'destroy'])
                ->whereNumber('duty')
                ->name('duty-schedule.delete');

            Route::prefix('/departments')->group(function (): void {
                Route::get('/', [HospitalDepartmentController::class, 'index'])->name('departments');

                Route::post('/buildings', [HospitalDepartmentController::class, 'storeBuilding'])
                    ->name('departments.buildings.store');

                Route::post('/buildings/update', [HospitalDepartmentController::class, 'updateBuilding'])
                    ->name('departments.buildings.update');

                Route::post('/buildings/delete', [HospitalDepartmentController::class, 'deleteBuilding'])
                    ->name('departments.buildings.delete');

                Route::post('/', [HospitalDepartmentController::class, 'store'])->name('departments.store');

                Route::post('/{department}', [HospitalDepartmentController::class, 'update'])
                    ->whereNumber('department')
                    ->name('departments.update');

                Route::post('/{department}/delete', [HospitalDepartmentController::class, 'destroy'])
                    ->whereNumber('department')
                    ->name('departments.delete');
            });

            Route::prefix('/rooms')->group(function (): void {
                Route::get('/', [HospitalRoomController::class, 'index'])->name('rooms');

                Route::get('/data', [HospitalRoomController::class, 'data'])->name('rooms.data');

                Route::get('/patients/search', [HospitalRoomController::class, 'patientSearch'])
                    ->name('rooms.patients.search');

                Route::post('/', [HospitalRoomController::class, 'store'])->name('rooms.store');

                Route::post('/beds/{bed}/assign', [HospitalRoomController::class, 'assignBed'])
                    ->whereNumber('bed')
                    ->name('rooms.beds.assign');

                Route::post('/beds/{bed}/release', [HospitalRoomController::class, 'releaseBed'])
                    ->whereNumber('bed')
                    ->name('rooms.beds.release');

                Route::post('/{room}/layout', [HospitalRoomController::class, 'saveLayout'])
                    ->whereNumber('room')
                    ->name('rooms.layout');

                Route::post('/{room}/delete', [HospitalRoomController::class, 'destroy'])
                    ->whereNumber('room')
                    ->name('rooms.delete');

                Route::post('/{room}', [HospitalRoomController::class, 'update'])
                    ->whereNumber('room')
                    ->name('rooms.update');
            });
        });
    });

    Route::prefix('patients/{patient}/benefit-prescriptions')
        ->name('prescriptions.benefit.')
        ->group(function (): void {
            Route::get('drug', [PrescriptionsController::class, 'benefitDrug'])->name('drug');
            Route::post('/', [PrescriptionsController::class, 'storeBenefit'])->name('store');
            Route::get('{benefit}/edit', [PrescriptionsController::class, 'editBenefit'])
                ->whereUuid('benefit')
                ->name('edit');
            Route::get('{benefit}/print', [PrescriptionsController::class, 'printBenefit'])
                ->whereUuid('benefit')
                ->name('print');
            Route::post('{benefit}/void', [PrescriptionsController::class, 'voidBenefit'])
                ->whereUuid('benefit')
                ->name('void');
        });

    Route::post(
        'reception/records/{registryRecord}/arrived',
        [ReceptionArrivalController::class, 'confirm']
    )
        ->whereNumber('registryRecord')
        ->name('reception.arrival.confirm');

    Route::post(
        'patients/{patient}/visits/{registryRecord}/confirm',
        [MedicalVisitConfirmationController::class, 'store']
    )
        ->whereNumber('registryRecord')
        ->name('patients.visits.confirm');

    Route::middleware('throttle:30,1')->group(function (): void {
        Route::post(
            'patients/{patient}/telemedicine-journal',
            [TelemedicineJournalController::class, 'store']
        )
            ->whereNumber('patient')
            ->name('patients.telemedicine-journal.store');

        Route::delete(
            'patients/{patient}/telemedicine-journal/{registryRecord}',
            [TelemedicineJournalController::class, 'destroy']
        )
            ->whereNumber(['patient', 'registryRecord'])
            ->name('patients.telemedicine-journal.destroy');
    });

    Route::put(
        'settings/doctors/{doctor}/appointment-timezone',
        [DoctorAppointmentTimezoneController::class, 'update']
    )
        ->whereNumber('doctor')
        ->middleware('throttle:30,1')
        ->name('settings.doctor-appointment-timezone.update');

    Route::get(
        'patients/{patient:id}/certificate-header',
        [ClinicCertificateHeaderController::class, 'patientImage']
    )
        ->whereNumber('patient')
        ->name('patients.certificate-header.image');

    Route::get('hospital-impersonation/bridge', [HospitalImpersonationController::class, 'bridge'])
        ->name('hospital-impersonation.bridge');

    Route::post('hospital-impersonation/leave', [HospitalImpersonationController::class, 'leave'])
        ->name('hospital-impersonation.leave');

    Route::get(
        'hospital-impersonation/hospitals/{hospital}/settings',
        [InpatientSettingsWorkspaceController::class, 'show']
    )
        ->whereNumber('hospital')
        ->name('hospital-impersonation.workspace');

    Route::post(
        'hospital-impersonation/hospitals/{hospital}/settings',
        [InpatientSettingsWorkspaceController::class, 'save']
    )
        ->whereNumber('hospital')
        ->name('hospital-impersonation.workspace.save');

    Route::middleware([DoctorHardLockMiddleware::class, 'throttle:30,1'])->group(function (): void {
        $telemedicineConnectionPath = 'patients/{patient}/telemedicine-connection/{recordId}';
        Route::get('telemedicine/short/{meeting}/{stamp}',
            [TelemedicineShortSessionController::class, 'doctor'])
            ->whereUuid('meeting')->where('stamp', '[0-9a-f]{32}')
            ->name('telemedicine-session.short');

        Route::get($telemedicineConnectionPath, [TelemedicineProviderSessionController::class, 'show'])
            ->whereNumber(['patient', 'recordId'])
            ->name('telemedicine-session.show');

        Route::post($telemedicineConnectionPath . '/prepare', [TelemedicineProviderSessionController::class, 'prepare'])
            ->whereNumber(['patient', 'recordId'])
            ->name('telemedicine-session.prepare');

        Route::post($telemedicineConnectionPath . '/recover', [TelemedicineProviderSessionController::class, 'recover'])
            ->whereNumber(['patient', 'recordId'])
            ->name('telemedicine-session.recover');

        Route::post($telemedicineConnectionPath . '/doctor-join', [TelemedicineProviderSessionController::class, 'doctorJoin'])
            ->whereNumber(['patient', 'recordId'])
            ->name('telemedicine-session.doctor-join');
    });

    Route::prefix('patients/{patient}/medication-assignments')
        ->name('patients.medication-assignments.')
        ->group(function (): void {
            Route::post('/medgemma', [MedicationAssignmentAiController::class, 'generate'])
                ->name('medgemma');
            Route::post('/medgemma/start', [MedicationAssignmentAiController::class, 'start'])
                ->middleware('throttle:5,1,legacy-medgemma-start-')
                ->name('medgemma.start');
            Route::get('/medgemma/{task}', [MedicationAssignmentAiController::class, 'status'])
                ->middleware('throttle:120,1,legacy-medgemma-status-')
                ->name('medgemma.status');
            Route::get('/prescription-meta', [MedicationAssignmentPrescriptionMetaController::class, 'show'])
                ->name('prescription-meta');
        });
});

Route::middleware(['signed', 'throttle:30,1'])
    ->prefix('telemedicine')
    ->name('telemedicine.')
    ->group(function (): void {
        Route::get('invitation/{meeting}', [TelemedicineInvitationController::class, 'show'])
            ->whereUuid('meeting')
            ->name('invitation.show');

        Route::post('invitation/{meeting}/join', [TelemedicineInvitationController::class, 'join'])
            ->whereUuid('meeting')
            ->name('invitation.join');
    });

Route::prefix('internal/telemedicine')
    ->middleware('throttle:120,1')
    ->group(function (): void {
        Route::post('audit/events', [TelemedicineEventIngestController::class, 'store'])
            ->withoutMiddleware([
                ValidateCsrfToken::class,
                VerifyCsrfToken::class,
                AppVerifyCsrfToken::class,
            ])
            ->name('internal.telemedicine.audit.events');

        Route::post('journal/authorize', [TelemedicineJournalGateController::class, 'check'])
            ->withoutMiddleware([
                ValidateCsrfToken::class,
                VerifyCsrfToken::class,
                AppVerifyCsrfToken::class,
            ])
            ->name('internal.telemedicine.journal.authorize');
    });

Route::prefix('laboratory')->name('laboratory.')->group(function (): void {
    Route::middleware('guest')->group(function (): void {
        Route::get('/login', [LaboratoryAuthController::class, 'create'])
            ->name('login');

        Route::post('/login', [LaboratoryAuthController::class, 'store'])
            ->middleware('throttle:5,1')
            ->name('login.submit');
    });

    Route::middleware(['auth', EnsureLaboratoryAccess::class])
        ->group(function (): void {
            Route::get('/', [LaboratoryWorkspaceController::class, 'index'])
                ->name('index');

            Route::get('/researches/fragment', RealtimeFragmentController::class)
                ->middleware('throttle:120,1')
                ->name('researches.fragment');

            Route::post('/broadcasting/auth', static function (Request $request) {
                return Broadcast::auth($request);
            })
                ->middleware('throttle:120,1')
                ->name('broadcasting.auth');

            Route::get(
                '/researches/{research}',
                [LaboratoryWorkspaceController::class, 'edit']
            )
                ->whereNumber('research')
                ->name('researches.edit');

            Route::put(
                '/researches/{research}',
                [LaboratoryWorkspaceController::class, 'update']
            )
                ->whereNumber('research')
                ->middleware('throttle:30,1')
                ->name('researches.update');

            Route::post('/logout', [LaboratoryAuthController::class, 'destroy'])
                ->name('logout');
        });
});

Route::middleware('auth')->group(function (): void {
    Route::post('/dictionary/doctors/{doctor_id}/reviews', [\App\Http\Controllers\Main\DoctorController::class, 'storeDirectoryReview'])
        ->whereNumber('doctor_id')->middleware('throttle:12,1')
        ->name('directory.doctors.reviews.store');

    Route::prefix('organizations')->name('organizations.')->group(function (): void {
        Route::get('/', [OrganizationController::class, 'index'])
            ->name('index');

        Route::get('/create', [OrganizationRegistrationController::class, 'create'])
            ->name('create');

        Route::post('/', [OrganizationRegistrationController::class, 'store'])
            ->middleware('throttle:5,1')
            ->name('store');

        Route::get('/{organization}', [OrganizationController::class, 'show'])
            ->whereNumber('organization')
            ->name('show');

        Route::get('/{organization}/licenses/{license}/document', [
            OrganizationController::class,
            'downloadLicense',
        ])
            ->whereNumber('organization')
            ->whereNumber('license')
            ->middleware('throttle:20,1')
            ->name('licenses.document');
    });

    Route::middleware('can:adminpanel_see')
        ->prefix('platform/organizations')
        ->name('platform.organizations.')
        ->group(function (): void {
            Route::get('/{organization}/licenses/{license}/document', [
                AdminOrganizationLicenseController::class,
                '__invoke',
            ])
                ->whereNumber('organization')
                ->whereNumber('license')
                ->middleware('throttle:20,1')
                ->name('licenses.document');
        });

    Route::prefix('registration')->name('registration.')->group(function (): void {
        Route::middleware(EnsureOrganizationSitePortalEnabled::class)
            ->prefix('sites')
            ->name('sites.')
            ->group(function (): void {
                Route::get('/', [OrganizationSiteRegistrationController::class, 'index'])
                    ->middleware('throttle:30,1,org-site-index-')
                    ->name('index');
                Route::post('/', [OrganizationSiteRegistrationController::class, 'submit'])
                    ->middleware('throttle:5,1,org-site-submit-')
                    ->name('submit');
                Route::post('/{application}/withdraw', [OrganizationSiteRegistrationController::class, 'withdraw'])
                    ->whereNumber('application')
                    ->middleware('throttle:10,1,org-site-withdraw-')
                    ->name('withdraw');
                Route::get('/review', [OrganizationSiteRegistrationController::class, 'review'])
                    ->middleware('throttle:30,1,org-site-review-')
                    ->name('review');
                Route::post('/{application}/decide', [OrganizationSiteRegistrationController::class, 'decide'])
                    ->whereNumber('application')
                    ->middleware('throttle:10,1,org-site-decide-')
                    ->name('decide');
            });

        Route::middleware(EnsureDoctorClinicMembershipPortalEnabled::class)
            ->prefix('memberships')
            ->name('memberships.')
            ->group(function (): void {
                Route::get('/', [DoctorClinicMembershipController::class, 'index'])
                    ->middleware('throttle:30,1,doctor-membership-index-')
                    ->name('index');
                Route::post('/', [DoctorClinicMembershipController::class, 'submit'])
                    ->middleware('throttle:5,1,doctor-membership-submit-')
                    ->name('submit');
                Route::post('/{application}/withdraw', [DoctorClinicMembershipController::class, 'withdraw'])
                    ->whereNumber('application')
                    ->middleware('throttle:10,1,doctor-membership-withdraw-')
                    ->name('withdraw');
                Route::get('/review', [DoctorClinicMembershipController::class, 'review'])
                    ->middleware('throttle:30,1,doctor-membership-review-')
                    ->name('review');
                Route::post('/{application}/decide', [DoctorClinicMembershipController::class, 'decide'])
                    ->whereNumber('application')
                    ->middleware('throttle:10,1,doctor-membership-decide-')
                    ->name('decide');
                Route::post('/{application}/end', [DoctorClinicMembershipEndController::class, 'owner'])
                    ->whereNumber('application')
                    ->middleware('throttle:10,1,doctor-membership-end-')
                    ->name('end');
                Route::post('/{application}/staff-end', [DoctorClinicMembershipEndController::class, 'staff'])
                    ->whereNumber('application')
                    ->middleware('throttle:10,1,doctor-membership-staff-end-')
                    ->name('staff-end');
            });

        Route::get('/legacy-visits/{patient}/{record}/document-drafts', [LegacyVisitDocumentDraftController::class, 'index'])
            ->whereNumber('patient')
            ->whereNumber('record')
            ->middleware('throttle:30,1,legacy-visit-drafts-')
            ->name('legacy-document-drafts.index');

        Route::prefix('private')->name('private.')->group(function (): void {
            Route::post('/details', [RegisteredPrivateDoctorController::class, 'details'])
                ->middleware('throttle:10,1')
                ->name('details');
            Route::get('/', [RegisteredPrivateDoctorController::class, 'index'])->name('index');
            Route::put('/schedule', [RegisteredPrivateDoctorController::class, 'schedule'])
                ->middleware('throttle:20,1')
                ->name('schedule');
            Route::put('/booking-settings', [RegisteredPrivateDoctorController::class, 'bookingSettings'])
                ->middleware('throttle:10,1')
                ->name('booking-settings');

            Route::middleware(RoleMiddleware::class . ':doctors')->group(function (): void {
                Route::prefix('video/{record}')->name('video.')->where(['record' => '[0-9]+'])->group(function (): void {
                    Route::get('/', [PrivateTelemedicineController::class, 'show'])
                        ->middleware('throttle:30,1,private-video-doctor-show-')
                        ->name('show');
                    Route::post('/prepare', [PrivateTelemedicineController::class, 'prepare'])
                        ->middleware('throttle:10,1,private-video-doctor-prepare-')
                        ->name('prepare');
                    Route::post('/join', [PrivateTelemedicineController::class, 'join'])
                        ->middleware('throttle:15,1,private-video-doctor-join-')
                        ->name('join');
                });

                Route::prefix('protocols')->name('protocol.')->group(function (): void {
                    Route::get('/', [PrivateTelemedicineProtocolController::class, 'index'])
                        ->middleware('throttle:30,1,private-protocol-list-')
                        ->name('index');
                    Route::get('/{record}', [PrivateTelemedicineProtocolController::class, 'show'])
                        ->whereNumber('record')
                        ->middleware('throttle:30,1,private-protocol-show-')
                        ->name('show');
                    Route::post('/{record}', [PrivateTelemedicineProtocolController::class, 'store'])
                        ->whereNumber('record')
                        ->middleware('throttle:10,1,private-protocol-store-')
                        ->name('store');
                });
            });
        });

        Route::prefix('registrar')->name('registrar.')->group(function (): void {
            Route::get('/', [RegisteredRegistrarController::class, 'index'])
                ->middleware('throttle:60,1')
                ->middleware(ProtectRegisteredStaffWorkspace::class)
                ->name('index');

            Route::middleware(['throttle:20,1', ProtectRegisteredStaffWorkspace::class])->group(function (): void {
                Route::post('/appointments', [RegisteredRegistrarController::class, 'store'])->name('store');
                Route::delete('/appointments/{record}', [RegisteredRegistrarController::class, 'cancel'])
                    ->whereNumber('record')
                    ->name('cancel');
            });
        });

        Route::get('/doctor', [RegisteredDoctorController::class, 'index'])->name('doctor.index');

        Route::prefix('clinical/{clinic}/patients/{patient}')
            ->name('clinical.')
            ->where(['clinic' => '[0-9]+', 'patient' => '[0-9]+', 'record' => '[0-9]+'])
            ->group(function (): void {
                Route::get('/', [RegisteredClinicalController::class, 'show'])->name('patients.show');
                Route::get('/card', [RegisteredClinicalController::class, 'card'])->name('card');
                Route::get('/card/laboratory/{research}', [RegisteredClinicalController::class, 'labResult'])
                    ->whereNumber('research')
                    ->name('lab-result');

                Route::prefix('encounters/{record}')->group(function (): void {
                    Route::prefix('document-drafts')->name('document-drafts.')->group(function (): void {
                        Route::get('/', [RegisteredVisitDocumentDraftController::class, 'index'])
                            ->middleware('throttle:30,1,registered-visit-drafts-')
                            ->name('index');
                        Route::post('/ai', [RegisteredVisitDocumentDraftController::class, 'ai'])
                            ->middleware('throttle:3,1,registered-visit-drafts-ai-')
                            ->name('ai');
                    });

                    Route::prefix('context-review')->name('context-review.')->group(function (): void {
                        Route::get('/', [RegisteredClinicalContextReviewController::class, 'index'])->name('index');
                        Route::post('/ai', [RegisteredClinicalContextReviewController::class, 'ai'])
                            ->middleware('throttle:3,1,registered-context-review-ai-')
                            ->name('ai');
                        Route::post('/medication', [RegisteredClinicalContextReviewController::class, 'medication'])
                            ->middleware('throttle:15,1,registered-medication-review-')
                            ->name('medication');
                        Route::post('/medication-ai', [RegisteredClinicalContextReviewController::class, 'medication'])
                            ->middleware('throttle:3,1,registered-medication-review-ai-')
                            ->name('medication-ai');
                    });

                    Route::prefix('prescription-drafts')->name('prescription-drafts.')->group(function (): void {
                        Route::get('/', [RegisteredPrescriptionDraftController::class, 'index'])->name('index');
                        Route::post('/reference-ai', [RegisteredPrescriptionDraftController::class, 'referenceAi'])
                            ->middleware('throttle:3,1,registered-reference-ai-')
                            ->name('reference-ai');
                        Route::post('/{assignment}', [RegisteredPrescriptionDraftController::class, 'store'])
                            ->whereNumber('assignment')
                            ->middleware('throttle:15,1')
                            ->name('store');
                        Route::post('/{assignment}/confirm', [RegisteredPrescriptionDraftController::class, 'confirm'])
                            ->whereNumber('assignment')
                            ->middleware('throttle:15,1,registered-rx-confirm-')
                            ->name('confirm');
                        Route::post('/{assignment}/print-preview', [RegisteredPrescriptionDraftController::class, 'printPreview'])
                            ->whereNumber('assignment')
                            ->middleware('throttle:15,1,registered-rx-print-preview-')
                            ->name('print-preview');
                        Route::post('/{assignment}/paper-issue', [RegisteredPrescriptionDraftController::class, 'recordPaperIssue'])
                            ->whereNumber('assignment')
                            ->middleware('throttle:10,1,registered-paper-rx-record-')
                            ->name('paper-issue.store');
                        Route::post('/{assignment}/paper-form', [RegisteredPrescriptionDraftController::class, 'preparePaperForm'])
                            ->whereNumber('assignment')
                            ->middleware('throttle:10,1,registered-paper-rx-prepare-')
                            ->name('paper-form');
                        Route::post('/{assignment}/paper-issue/prepared', [RegisteredPrescriptionDraftController::class, 'recordPaperIssue'])
                            ->whereNumber('assignment')
                            ->middleware('throttle:10,1,registered-paper-rx-prepared-')
                            ->name('paper-issue.prepared');
                        Route::get('/{assignment}/paper-issue', [RegisteredPrescriptionDraftController::class, 'showPaperIssue'])
                            ->whereNumber('assignment')
                            ->middleware('throttle:30,1,registered-paper-rx-show-')
                            ->name('paper-issue.show');
                        Route::delete('/{assignment}', [RegisteredPrescriptionDraftController::class, 'withdraw'])
                            ->whereNumber('assignment')
                            ->middleware('throttle:15,1')
                            ->name('withdraw');
                    });

                    Route::prefix('orders')->name('orders.')->group(function (): void {
                        Route::get('/', [RegisteredClinicalOrdersController::class, 'index'])->name('index');
                        Route::post('/{kind}', [RegisteredClinicalOrdersController::class, 'store'])
                            ->whereIn('kind', ['medication', 'laboratory', 'instrumental'])
                            ->middleware('throttle:15,1')
                            ->name('store');
                        Route::patch('/medication/{assignment}', [RegisteredClinicalOrdersController::class, 'status'])
                            ->whereNumber('assignment')
                            ->middleware('throttle:15,1')
                            ->name('status');
                    });

                    Route::get('/', [RegisteredClinicalController::class, 'edit'])->name('encounters.edit');
                    Route::post('/', [MedicalEncounterController::class, 'saveRegistered'])
                        ->middleware('throttle:30,1')
                        ->name('encounters.save');
                });
            });

        Route::get('/status', [PublicRegistrationController::class, 'status'])->name('status');
        Route::post('/resend', [PublicRegistrationController::class, 'resend'])
            ->middleware('throttle:3,5')
            ->name('resend');

        Route::prefix('laboratory')->name('laboratory.')->group(function (): void {
            Route::middleware([ProtectRegisteredStaffWorkspace::class, 'throttle:60,1,registered-lab-read-'])
                ->group(function (): void {
                    Route::get('/', [RegisteredLaboratoryController::class, 'index'])->name('index');
                    Route::get('/{research}', [RegisteredLaboratoryController::class, 'edit'])
                        ->whereNumber('research')
                        ->name('edit');
                });

            Route::put('/{research}', [RegisteredLaboratoryController::class, 'update'])
                ->whereNumber('research')
                ->middleware('throttle:30,1')
                ->middleware(ProtectRegisteredStaffWorkspace::class)
                ->name('update');
        });

        Route::prefix('review')->name('review.')->group(function (): void {
            Route::post('/laboratories', [RegistrationReviewController::class, 'createLaboratory'])
                ->middleware('throttle:20,1')
                ->name('laboratories.store');

            Route::middleware(RoleMiddleware::class . ':admins')->group(function (): void {
                Route::prefix('private-telemedicine')->name('private-telemedicine.')->group(function (): void {
                    Route::get('/', [PrivateTelemedicinePermissionController::class, 'index'])
                        ->middleware('throttle:30,1,private-tm-permission-list-')
                        ->name('index');
                    Route::post('/{doctor}', [PrivateTelemedicinePermissionController::class, 'decide'])
                        ->whereNumber('doctor')
                        ->middleware('throttle:20,1,private-tm-permission-decide-')
                        ->name('decide');
                });

                Route::prefix('registry')->name('registry.')->group(function (): void {
                    Route::get('/', [RegistrationRegistryReviewController::class, 'index'])
                        ->middleware('throttle:30,1,registration-registry-list-')
                        ->name('index');

                    Route::prefix('monitoring')->group(function (): void {
                        Route::get('/doctors/{doctor}/accreditation', [RegistrationAccreditationRenewalController::class, 'show'])
                            ->whereNumber('doctor')
                            ->middleware('throttle:30,1,registry-accreditation-show-')
                            ->name('accreditation.show');
                        Route::post('/doctors/{doctor}/accreditation', [RegistrationAccreditationRenewalController::class, 'store'])
                            ->whereNumber('doctor')
                            ->middleware('throttle:10,1,registry-accreditation-store-')
                            ->name('accreditation.store');
                        Route::get('/organizations/{organization}/license', [RegistrationLicenseRenewalController::class, 'show'])
                            ->whereNumber('organization')
                            ->middleware('throttle:30,1,registry-license-show-')
                            ->name('license.show');
                        Route::post('/organizations/{organization}/license', [RegistrationLicenseRenewalController::class, 'store'])
                            ->whereNumber('organization')
                            ->middleware('throttle:10,1,registry-license-store-')
                            ->name('license.store');
                        Route::get('/booking-holds/{type}/{target}', [RegistrationBookingHoldController::class, 'show'])
                            ->whereIn('type', ['doctor', 'organization'])
                            ->whereNumber('target')
                            ->middleware('throttle:30,1,registry-booking-hold-show-')
                            ->name('booking-holds.show');
                        Route::post('/booking-holds/{type}/{target}', [RegistrationBookingHoldController::class, 'decide'])
                            ->whereIn('type', ['doctor', 'organization'])
                            ->whereNumber('target')
                            ->middleware('throttle:10,1,registry-booking-hold-decide-')
                            ->name('booking-holds.decide');
                        Route::get('/clinical-holds/{type}/{target}', [RegistrationClinicalHoldController::class, 'show'])
                            ->whereIn('type', ['doctor', 'organization'])
                            ->whereNumber('target')
                            ->middleware('throttle:30,1,registry-clinical-hold-show-')
                            ->name('clinical-holds.show');
                        Route::post('/clinical-holds/{type}/{target}', [RegistrationClinicalHoldController::class, 'decide'])
                            ->whereIn('type', ['doctor', 'organization'])
                            ->whereNumber('target')
                            ->middleware('throttle:10,1,registry-clinical-hold-decide-')
                            ->name('clinical-holds.decide');
                        Route::get('/', [RegistrationRegistryMonitoringController::class, 'index'])
                            ->middleware('throttle:30,1,registration-registry-monitoring-')
                            ->name('monitoring');
                    });

                    Route::get('/{type}/{target}', [RegistrationRegistryReviewController::class, 'show'])
                        ->whereIn('type', ['application', 'organization'])
                        ->whereNumber('target')
                        ->middleware('throttle:30,1,registration-registry-show-')
                        ->name('show');
                    Route::post('/{type}/{target}/manual', [RegistrationRegistryReviewController::class, 'manual'])
                        ->whereIn('type', ['application', 'organization'])
                        ->whereNumber('target')
                        ->middleware('throttle:10,1,registration-registry-manual-')
                        ->name('manual');
                    Route::post('/{type}/{target}/xml', [RegistrationRegistryReviewController::class, 'xml'])
                        ->whereIn('type', ['application', 'organization'])
                        ->whereNumber('target')
                        ->middleware('throttle:5,1,registration-registry-xml-')
                        ->name('xml');
                    Route::post('/{type}/{target}/archive', [RegistrationRegistryReviewController::class, 'archive'])
                        ->whereIn('type', ['application', 'organization'])
                        ->whereNumber('target')
                        ->middleware('throttle:3,1,registration-registry-archive-')
                        ->name('archive');
                });
            });

            Route::get('/', [RegistrationReviewController::class, 'index'])->name('index');
            Route::post('/{application}', [RegistrationReviewController::class, 'decide'])
                ->whereNumber('application')
                ->middleware('throttle:30,1')
                ->name('decide');
        });
    });

    Route::middleware(EnsurePatientAttachmentPortalEnabled::class)->group(function (): void {
        Route::middleware(RoleMiddleware::class . ':patients')
            ->prefix('patient/attachments')
            ->name('patients.attachments.')
            ->group(function (): void {
                Route::get('/', [PatientClinicAttachmentController::class, 'index'])->name('index');
                Route::post('/requests', [PatientClinicAttachmentController::class, 'submit'])
                    ->middleware('throttle:10,1,norhnaim-attachment-requests:')
                    ->name('submit');
                Route::post('/requests/{requestId}/withdraw', [PatientClinicAttachmentController::class, 'withdraw'])
                    ->whereNumber('requestId')
                    ->middleware('throttle:10,1,norhnaim-attachment-requests:')
                    ->name('withdraw');
                Route::get('/clinics/{clinicId}/detach', [PatientClinicAttachmentController::class, 'preview'])
                    ->whereNumber('clinicId')
                    ->middleware('throttle:15,1,norhnaim-attachment-preview:')
                    ->name('preview');
                Route::post('/clinics/{clinicId}/detach', [PatientClinicAttachmentController::class, 'detach'])
                    ->whereNumber('clinicId')
                    ->middleware('throttle:5,1,norhnaim-attachment-detach:')
                    ->name('detach');
            });

        Route::middleware(RoleMiddleware::class . ':clinic_admin')
            ->prefix('registration/attachments')
            ->name('registration.attachments.')
            ->group(function (): void {
                Route::get('/', [PatientClinicAttachmentController::class, 'review'])->name('index');
                Route::post('/{requestId}/approve', [PatientClinicAttachmentController::class, 'approve'])
                    ->whereNumber('requestId')
                    ->middleware('throttle:30,1,norhnaim-attachment-review:')
                    ->name('approve');
                Route::post('/{requestId}/reject', [PatientClinicAttachmentController::class, 'reject'])
                    ->whereNumber('requestId')
                    ->middleware('throttle:30,1,norhnaim-attachment-review:')
                    ->name('reject');
            });
    });

    Route::middleware(EnsurePatientIdentityReviewPortalEnabled::class)->group(function (): void {
        Route::prefix('patient/identity-review')->name('patients.identity-review.')->group(function (): void {
            Route::get('/', [PatientIdentityReviewPortalController::class, 'patientIndex'])
                ->middleware('throttle:30,1,nh-identity-patient-read')
                ->name('index');
            Route::post('/start', [PatientIdentityReviewPortalController::class, 'start'])
                ->middleware('throttle:5,1,nh-identity-start')
                ->name('start');
            Route::post('/withdraw-link', [PatientIdentityReviewPortalController::class, 'withdrawLink'])
                ->middleware('throttle:10,1,nh-identity-withdraw')
                ->name('withdraw-link');
            Route::post('/withdraw-profile', [PatientIdentityReviewPortalController::class, 'withdrawProfile'])
                ->middleware('throttle:10,1,nh-identity-withdraw')
                ->name('withdraw-profile');
        });

        Route::prefix('registration/identity-review')->name('registration.identity-review.')->group(function (): void {
            Route::get('/', [PatientIdentityReviewPortalController::class, 'staffIndex'])
                ->middleware('throttle:30,1,nh-identity-staff-read')
                ->name('index');
            Route::post('/link/preview', [PatientIdentityReviewPortalController::class, 'linkPreview'])
                ->middleware('throttle:15,1,nh-identity-link-preview')
                ->name('link-preview');
            Route::post('/link/decide', [PatientIdentityReviewPortalController::class, 'linkDecide'])
                ->middleware('throttle:5,1,nh-identity-link-decide')
                ->name('link-decide');
            Route::post('/profile/preview', [PatientIdentityReviewPortalController::class, 'profilePreview'])
                ->middleware('throttle:30,1,nh-identity-profile-preview')
                ->name('profile-preview');
            Route::post('/profile/decide', [PatientIdentityReviewPortalController::class, 'profileDecide'])
                ->middleware('throttle:10,1,nh-identity-profile-decide')
                ->name('profile-decide');
        });
    });

    Route::prefix('registration/identity-review-permissions')
        ->name('registration.identity-review-permissions.')
        ->group(function (): void {
            Route::get('/', [PatientIdentityReviewGrantController::class, 'index'])
                ->middleware('throttle:30,1,nh-identity-grant-read')
                ->name('index');
            Route::post('/', [PatientIdentityReviewGrantController::class, 'decide'])
                ->middleware('throttle:10,1,nh-identity-grant-write')
                ->name('decide');
        });

    Route::middleware(EnsurePatientRepresentativePortalEnabled::class)->group(function (): void {
        Route::prefix('patient/representatives')->name('patients.representatives.')->group(function (): void {
            Route::get('/', [PatientRepresentativePortalController::class, 'patientIndex'])
                ->middleware('throttle:30,1,nh-representative-owner-read')
                ->name('index');
            Route::post('/cabinet', [PatientRepresentativePortalController::class, 'cabinet'])
                ->middleware('throttle:30,1,nh-representative-cabinet')
                ->name('cabinet');
            Route::post('/submit', [PatientRepresentativePortalController::class, 'submit'])
                ->middleware('throttle:5,1,nh-representative-submit')
                ->name('submit');
            Route::post('/withdraw', [PatientRepresentativePortalController::class, 'withdraw'])
                ->middleware('throttle:10,1,nh-representative-withdraw')
                ->name('withdraw');
            Route::post('/revoke', [PatientRepresentativePortalController::class, 'revoke'])
                ->middleware('throttle:10,1,nh-representative-revoke')
                ->name('revoke');
        });

        Route::prefix('registration/representatives')->name('registration.representatives.')->group(function (): void {
            Route::get('/', [PatientRepresentativePortalController::class, 'staffIndex'])
                ->middleware('throttle:30,1,nh-representative-staff-read')
                ->name('index');
            Route::post('/preview', [PatientRepresentativePortalController::class, 'preview'])
                ->middleware('throttle:15,1,nh-representative-preview')
                ->name('preview');
            Route::post('/approve', [PatientRepresentativePortalController::class, 'approve'])
                ->middleware('throttle:5,1,nh-representative-approve')
                ->name('approve');
            Route::post('/revoke/preview', [PatientRepresentativePortalController::class, 'revokePreview'])
                ->middleware('throttle:10,1,nh-representative-staff-revoke-preview')
                ->name('revoke-preview');
            Route::post('/revoke', [PatientRepresentativePortalController::class, 'revokeDecision'])
                ->middleware('throttle:5,1,nh-representative-staff-revoke')
                ->name('revoke');
        });
    });
});
