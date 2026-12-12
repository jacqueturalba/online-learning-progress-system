<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\LearningController;
use Illuminate\Support\Facades\Route;

/*Route::get('/', fn () => view('app'));*/
Route::redirect('/', '/login');
Route::get('/r/{shortCode}', [App\Http\Controllers\ReferralShortLinkController::class, 'redirect'])
    ->where('shortCode', '[a-z0-9]{12}')->name('referrals.short');
Route::get('/r/{shortCode}', [App\Http\Controllers\ReferralShortLinkController::class, 'redirect'])
    ->where('shortCode', '[a-z0-9]{12}')->name('referrals.short');
Route::get('/login', fn () => view('app'))->name('login');
Route::get('/register', function (Illuminate\Http\Request $request) {
    if ($request->exists('ref')) {
        $request->session()->forget(['registration_referrer_id', 'registration_referral_code']);
        $code = $request->query('ref');
        if (is_string($code) && $code !== '') {
            $referrer = App\Models\User::query()->whereIn('role', ['student', 'member', 'admin', 'super_admin'])->where('referral_code', $code)->first();
            if ($referrer) $request->session()->put(['registration_referrer_id' => $referrer->id, 'registration_referral_code' => $referrer->referral_code]);
        }
    }
    if ($request->exists('campaign')) {
        $campaignCode = $request->query('campaign');
        if (! $request->session()->has('registration_campaign_id') && is_string($campaignCode) && $campaignCode !== '') {
            $campaign = App\Models\PromotionalCampaign::query()->where('referral_code', $campaignCode)->where('is_active', true)->first();
            if ($campaign) $request->session()->put('registration_campaign_id', $campaign->id);
        }
    }
    return view('app');
})->name('register');
Route::get('/promotion', fn () => view('app'))->middleware(['auth', App\Http\Middleware\EnsurePromotionAccess::class])->name('promotion.workspace');
Route::get('/reset-password/{token}', fn () => view('app'))->middleware('guest')->name('password.reset');
Route::get('/change-password', fn () => view('app'))->middleware('auth')->name('password.required-change');
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
Route::post('/login', [AuthController::class, 'login'])->middleware(['guest', 'throttle:5,1']);
Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth');
Route::get('/api/me', [AuthController::class, 'me'])->middleware('auth');
Route::get('/api/referrals/mine', [App\Http\Controllers\AdminReferralController::class, 'mine'])->middleware('auth');
Route::put('/api/profile/first-password', [AuthController::class, 'updateRequiredPassword'])->middleware(['auth', 'throttle:5,1']);
Route::get('/api/branding', [App\Http\Controllers\BrandingController::class, 'show']);
Route::put('/api/profile/password', [AuthController::class, 'updatePassword'])->middleware(['auth', 'role:student', 'throttle:5,1']);
Route::put('/api/profile/contact', [AuthController::class, 'updateContact'])->middleware(['auth', 'role:student']);
Route::get('/api/enrollment-form', [App\Http\Controllers\StudentEnrollmentController::class, 'show'])->middleware(['auth', 'role:student']);
Route::post('/api/enrollment-form', [App\Http\Controllers\StudentEnrollmentController::class, 'save'])->middleware(['auth', 'role:student', 'throttle:20,1']);
Route::get('/api/enrollment-forms/{form}/documents/{kind}', [App\Http\Controllers\StudentEnrollmentController::class, 'document'])->middleware('auth')->name('enrollment-form.document');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware(['guest', 'throttle:5,1']);
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware(['guest', 'throttle:5,1']);
Route::get('/api/learning', [LearningController::class, 'index'])->middleware(['auth', 'role:student']);
Route::get('/api/my-zoom', [LearningController::class, 'myZoom'])->middleware(['auth', 'role:student']);
Route::post('/api/lessons/{lesson}/playback-session', [LearningController::class, 'startPlayback'])->middleware(['auth', 'role:student', 'throttle:30,1']);
Route::post('/api/lessons/{lesson}/playback-session/renew', [LearningController::class, 'renewPlayback'])->middleware(['auth', 'role:student', 'throttle:30,1']);
Route::post('/api/lessons/{lesson}/playback-session/revoke', [LearningController::class, 'revokePlayback'])->middleware(['auth', 'role:student', 'throttle:30,1']);
Route::get('/api/lessons/{lesson}/video', [LearningController::class, 'video'])->middleware(['auth', 'role:student', 'throttle:120,1'])->name('lessons.video');
Route::get('/api/lessons/{lesson}/subtitles', [App\Http\Controllers\StudentSubtitleController::class, 'index'])->middleware(['auth', 'role:student', 'throttle:60,1'])->name('lessons.subtitles.index');
Route::get('/api/lessons/{lesson}/subtitles/{language}', [App\Http\Controllers\StudentSubtitleController::class, 'track'])->whereIn('language', ['en', 'fil'])->middleware(['auth', 'role:student', 'throttle:120,1'])->name('lessons.subtitles.track');
Route::get('/api/lessons/{lesson}/subtitle-tracks/{track}', [App\Http\Controllers\StudentSubtitleController::class, 'uploadedTrack'])->whereNumber('track')->middleware(['auth', 'role:student', 'throttle:120,1'])->name('lessons.subtitle-tracks.track');
Route::put('/api/lessons/{lesson}/progress', [LearningController::class, 'saveProgress'])->middleware(['auth', 'role:student', 'throttle:60,1']);
Route::post('/api/lessons/{lesson}/realizations', [App\Http\Controllers\StudentRealizationController::class, 'store'])->middleware(['auth', 'role:student', 'throttle:10,1,student-realizations:']);
Route::put('/api/lessons/{lesson}/realizations', [App\Http\Controllers\StudentRealizationController::class, 'update'])->middleware(['auth', 'role:student', 'throttle:10,1,student-realizations:']);
Route::put('/api/lessons/{lesson}/realization-questions', [App\Http\Controllers\StudentRealizationController::class, 'updateQuestions'])->middleware(['auth', 'role:student', 'throttle:10,1']);
Route::post('/api/lesson-milestone-response', [LearningController::class, 'submitMilestoneResponse'])->middleware(['auth', 'role:student', 'throttle:5,1']);
Route::prefix('/admin')->middleware(['auth', 'role:admin'])->group(function () {
    Route::get('/{section?}', fn () => view('app'))
        ->whereIn('section', ['dashboard', 'students', 'users', 'accounts', 'categories', 'lessons', 'zoom', 'progress', 'realizations', 'reports', 'access-log', 'settings'])
        ->name('admin.section');
});
Route::prefix('/api/admin')->middleware(['auth', 'role:admin'])->group(function () {
    Route::get('/access-logs', [App\Http\Controllers\AdminUserAccessLogController::class, 'index']);
    Route::get('/lessons/{lesson}/subtitle-tracks', [App\Http\Controllers\AdminSubtitleTrackController::class, 'index']);
    Route::post('/lessons/{lesson}/subtitle-tracks', [App\Http\Controllers\AdminSubtitleTrackController::class, 'upload']);
    Route::post('/lessons/{lesson}/subtitle-tracks/finalize/{language}', [App\Http\Controllers\AdminSubtitleTrackController::class, 'finalizeAI'])->whereIn('language', ['en', 'fil']);
    Route::post('/lessons/{lesson}/subtitle-tracks/{track}/cues/initialize', [App\Http\Controllers\AdminSubtitleTrackController::class, 'initializeCues'])->whereNumber('track');
    Route::get('/lessons/{lesson}/subtitle-tracks/{track}/cues', [App\Http\Controllers\AdminSubtitleTrackController::class, 'listCues'])->whereNumber('track');
    Route::patch('/lessons/{lesson}/subtitle-tracks/{track}/cues/{cue}/timing', [App\Http\Controllers\AdminSubtitleTrackController::class, 'correctCue'])->whereNumber('track')->whereUuid('cue');
    Route::get('/lessons/{lesson}/subtitle-tracks/{track}/cues/{cue}/history', [App\Http\Controllers\AdminSubtitleTrackController::class, 'cueHistory'])->whereNumber('track')->whereUuid('cue');
    Route::post('/lessons/{lesson}/subtitle-tracks/{track}/cues/aggregate', [App\Http\Controllers\AdminSubtitleTrackController::class, 'aggregateCues'])->whereNumber('track');
    Route::post('/lessons/{lesson}/subtitle-tracks/{track}/approve', [App\Http\Controllers\AdminSubtitleTrackController::class, 'approve'])->whereNumber('track');
    Route::put('/lessons/{lesson}/subtitle-tracks/{track}/settings', [App\Http\Controllers\AdminSubtitleTrackController::class, 'settings'])->whereNumber('track');
    Route::get('/lessons/{lesson}/subtitles', [App\Http\Controllers\AdminSubtitleController::class, 'index'])->name('admin.subtitles.index');
    Route::get('/lessons/{lesson}/subtitle-workflow', [App\Http\Controllers\AdminSubtitleWorkflowController::class, 'show'])->name('admin.subtitles.workflow');
    Route::get('/lessons/{lesson}/subtitle-generations/{generation}/review', [App\Http\Controllers\AdminSubtitleGenerationController::class, 'review'])->whereUuid('generation')->name('admin.subtitles.generation-review');
    Route::get('/lessons/{lesson}/subtitle-generations/{generation}/timestamp-review', [App\Http\Controllers\AdminSubtitleGenerationController::class, 'timestampReview'])->whereUuid('generation')->name('admin.subtitles.generation-timestamp-review');
    Route::put('/lessons/{lesson}/subtitle-generations/{generation}/chunks/{chunk}/words/{sourceWord}/timestamp-correction', [App\Http\Controllers\AdminSubtitleGenerationController::class, 'saveTimestampCorrection'])->whereUuid('generation')->whereNumber('chunk')->whereNumber('sourceWord')->name('admin.subtitles.generation-timestamp-correction');
    Route::post('/lessons/{lesson}/subtitle-generations/{generation}/aggregate', [App\Http\Controllers\AdminSubtitleGenerationController::class, 'retryAggregation'])->whereUuid('generation')->name('admin.subtitles.generation-aggregate');
    Route::post('/lessons/{lesson}/subtitle-generations/{generation}/cues/initialize', [App\Http\Controllers\AdminSubtitleCueController::class, 'initialize'])->whereUuid('generation')->name('admin.subtitles.cues.initialize');
    Route::get('/lessons/{lesson}/subtitle-generations/{generation}/cues', [App\Http\Controllers\AdminSubtitleCueController::class, 'index'])->whereUuid('generation')->name('admin.subtitles.cues.index');
    Route::get('/lessons/{lesson}/subtitle-generations/{generation}/cues/{cue}', [App\Http\Controllers\AdminSubtitleCueController::class, 'showCue'])->whereUuid('generation')->whereUuid('cue')->name('admin.subtitles.cues.show');
    Route::get('/lessons/{lesson}/subtitle-generations/{generation}/cues/{cue}/history', [App\Http\Controllers\AdminSubtitleCueController::class, 'history'])->whereUuid('generation')->whereUuid('cue')->name('admin.subtitles.cues.history');
    Route::patch('/lessons/{lesson}/subtitle-generations/{generation}/cues/{cue}/timing', [App\Http\Controllers\AdminSubtitleCueController::class, 'timing'])->whereUuid('generation')->whereUuid('cue')->name('admin.subtitles.cues.timing');
    Route::post('/lessons/{lesson}/subtitle-generations/{generation}/cues/aggregate', [App\Http\Controllers\AdminSubtitleCueController::class, 'aggregate'])->whereUuid('generation')->name('admin.subtitles.cues.aggregate');
    Route::get('/lessons/{lesson}/subtitle-generations/{generation}/video-preview', [App\Http\Controllers\AdminSubtitleCueController::class, 'video'])->whereUuid('generation')->name('admin.subtitles.generation-video');
    Route::get('/lessons/{lesson}/subtitle-generations/{generation}/waveform', [App\Http\Controllers\AdminSubtitleCueController::class, 'waveform'])->whereUuid('generation')->name('admin.subtitles.generation-waveform');
    Route::put('/lessons/{lesson}/subtitle-generations/{generation}/draft', [App\Http\Controllers\AdminSubtitleGenerationController::class, 'saveDraft'])->whereUuid('generation')->name('admin.subtitles.generation-draft');
    Route::post('/lessons/{lesson}/subtitle-generations/{generation}/approve', [App\Http\Controllers\AdminSubtitleGenerationController::class, 'approve'])->whereUuid('generation')->name('admin.subtitles.generation-approve');
    Route::get('/lessons/{lesson}/subtitle-generations/{generation}/versions/{version}/download', [App\Http\Controllers\AdminSubtitleGenerationController::class, 'download'])->whereUuid('generation')->whereUuid('version')->name('admin.subtitles.generation-download');
      Route::post('/lessons/{lesson}/subtitle-generations/{generation}/filipino-translations', [App\Http\Controllers\AdminSubtitleGenerationFilipinoController::class, 'queue'])->whereUuid('generation')->name('admin.subtitles.generation-filipino-queue');
      Route::get('/lessons/{lesson}/subtitle-generations/{generation}/filipino-translations/{operation}', [App\Http\Controllers\AdminSubtitleGenerationFilipinoController::class, 'review'])->whereUuid('generation')->whereNumber('operation')->name('admin.subtitles.generation-filipino-review');
      Route::put('/lessons/{lesson}/subtitle-generations/{generation}/filipino-translations/{operation}/draft', [App\Http\Controllers\AdminSubtitleGenerationFilipinoController::class, 'saveDraft'])->whereUuid('generation')->whereNumber('operation')->name('admin.subtitles.generation-filipino-draft');
      Route::post('/lessons/{lesson}/subtitle-generations/{generation}/filipino-translations/{operation}/approve', [App\Http\Controllers\AdminSubtitleGenerationFilipinoController::class, 'approve'])->whereUuid('generation')->whereNumber('operation')->name('admin.subtitles.generation-filipino-approve');
      Route::get('/lessons/{lesson}/subtitle-generations/{generation}/filipino-versions/{version}/download', [App\Http\Controllers\AdminSubtitleGenerationFilipinoController::class, 'download'])->whereUuid('generation')->whereUuid('version')->name('admin.subtitles.generation-filipino-download');
    Route::get('/lessons/{lesson}/subtitle-audio/{preparation}', [App\Http\Controllers\AdminSubtitleWorkflowController::class, 'audio'])->name('admin.subtitles.audio');
    Route::post('/lessons/{lesson}/subtitle-workflow/transcribe', [App\Http\Controllers\AdminSubtitleWorkflowController::class, 'transcribe']);
    Route::put('/lessons/{lesson}/transcripts/{transcript}/draft', [App\Http\Controllers\AdminSubtitleWorkflowController::class, 'saveTranscript']);
    Route::post('/lessons/{lesson}/transcripts/{transcript}/translate', [App\Http\Controllers\AdminSubtitleWorkflowController::class, 'translate']);
    Route::put('/lessons/{lesson}/translations/{translation}/draft', [App\Http\Controllers\AdminSubtitleWorkflowController::class, 'saveTranslation']);
    Route::post('/lessons/{lesson}/subtitles/{operation}/{language}/approve', [App\Http\Controllers\AdminSubtitleController::class, 'approve'])->whereIn('language', ['en', 'fil'])->name('admin.subtitles.approve');
    Route::get('/lessons/{lesson}/subtitles/{language}/{operation}/{version}/download', [App\Http\Controllers\AdminSubtitleController::class, 'download'])->whereIn('language', ['en', 'fil'])->name('admin.subtitles.download');
    Route::get('/lessons/{lesson}/transcripts/{transcript}', [App\Http\Controllers\AdminWhisperxAlignmentController::class, 'transcript']);
    Route::post('/lessons/{lesson}/transcripts/{transcript}/approve', [App\Http\Controllers\AdminWhisperxAlignmentController::class, 'approveTranscript']);
    Route::post('/lessons/{lesson}/whisperx-alignments', [App\Http\Controllers\AdminWhisperxAlignmentController::class, 'queue']);
    Route::get('/whisperx-alignments/{operation}', [App\Http\Controllers\AdminWhisperxAlignmentController::class, 'show']);
    Route::get('/whisperx-alignments/{operation}/preview', [App\Http\Controllers\AdminSubtitleController::class, 'previewAlignment']);
    Route::put('/lessons/{lesson}/whisperx-alignments/{operation}/draft', [App\Http\Controllers\AdminSubtitleController::class, 'saveAlignmentDraft']);
    Route::get('/whisperx-alignments/{operation}/srt', [App\Http\Controllers\AdminWhisperxAlignmentController::class, 'srt']);
    Route::get('/dashboard', App\Http\Controllers\AdminDashboardController::class);
    Route::get('/students', [App\Http\Controllers\AdminStudentController::class, 'index']);
    Route::get('/referrers', [App\Http\Controllers\AdminReferralController::class, 'referrers']);
    Route::get('/referral-campaigns', [App\Http\Controllers\AdminReferralController::class, 'campaignsForAssignment']);
    Route::put('/students/{student}/referrer', [App\Http\Controllers\AdminReferralController::class, 'assign'])->whereNumber('student');
    Route::put('/students/{student}/referral-campaign', [App\Http\Controllers\AdminReferralController::class, 'assignCampaign'])->whereNumber('student');
    Route::put('/students/referrers/bulk', [App\Http\Controllers\AdminReferralController::class, 'bulkAssign']);
    Route::get('/accounts', [App\Http\Controllers\AdminReferralController::class, 'accounts']);
    Route::put('/accounts/{account}/profile-fields', [App\Http\Controllers\AdminReferralController::class, 'updateProfileFields'])->whereNumber('account');
    Route::patch('/accounts/{account}/promotion-access', [App\Http\Controllers\AdminReferralController::class, 'setPromotionAccess'])->whereNumber('account');
    Route::patch('/accounts/{account}/role', [App\Http\Controllers\AdminReferralController::class, 'changeRole'])->whereNumber('account');
    Route::post('/accounts/{account}/password/reset', [App\Http\Controllers\AdminReferralController::class, 'resetAccountPassword'])->whereNumber('account');
    Route::get('/referral-report', [App\Http\Controllers\AdminReferralController::class, 'report']);
    Route::get('/users/bulk/template', [App\Http\Controllers\AdminBulkUserController::class, 'template']);
    Route::post('/users/bulk/preview', [App\Http\Controllers\AdminBulkUserController::class, 'preview']);
    Route::post('/users/bulk/resolve', [App\Http\Controllers\AdminBulkUserController::class, 'resolve']);
    Route::post('/users/bulk/confirm', [App\Http\Controllers\AdminBulkUserController::class, 'confirm']);
    Route::get('/users/bulk/results/{token}', [App\Http\Controllers\AdminBulkUserController::class, 'downloadResults'])->whereUuid('token');
    Route::get('/students/{student}', [App\Http\Controllers\AdminStudentController::class, 'show']);
    Route::put('/students/{student}', [App\Http\Controllers\AdminStudentController::class, 'update']);
    Route::patch('/students/{student}/archive', [App\Http\Controllers\AdminStudentController::class, 'archive']);
    Route::delete('/students/{student}/permanent', [App\Http\Controllers\AdminStudentController::class, 'destroyPermanently']);
    Route::delete('/students/{student}', [App\Http\Controllers\AdminStudentController::class, 'destroy']);
    Route::get('/lesson-milestone', [App\Http\Controllers\AdminLessonMilestoneController::class, 'show']);
    Route::put('/lesson-milestone', [App\Http\Controllers\AdminLessonMilestoneController::class, 'update']);
    Route::get('/lesson-milestone/responses', [App\Http\Controllers\AdminLessonMilestoneController::class, 'responses']);
    Route::get('/enrollment-settings', [App\Http\Controllers\AdminEnrollmentController::class, 'settings']);
    Route::put('/enrollment-settings', [App\Http\Controllers\AdminEnrollmentController::class, 'saveSettings']);
    Route::get('/students/{student}/enrollment', [App\Http\Controllers\AdminEnrollmentController::class, 'show']);
    Route::put('/students/{student}/enrollment-settings', [App\Http\Controllers\AdminEnrollmentController::class, 'saveStudentSettings']);
    Route::post('/students/{student}/enrollment/review', [App\Http\Controllers\AdminEnrollmentController::class, 'review']);
    Route::post('/students/enrollment/export', [App\Http\Controllers\AdminEnrollmentController::class, 'export']);
    Route::post('/students/enrollment/print', [App\Http\Controllers\AdminEnrollmentController::class, 'print']);
    Route::put('/students/{student}/password', [App\Http\Controllers\AdminStudentController::class, 'updatePassword']);
    Route::post('/students/{student}/password/reset', [App\Http\Controllers\AdminStudentController::class, 'resetPassword']);
    Route::get('/branding', [App\Http\Controllers\BrandingController::class, 'show']);
    Route::put('/branding', [App\Http\Controllers\BrandingController::class, 'update']);
    Route::get('/ai-integrations', [App\Http\Controllers\AdminAiIntegrationController::class, 'index'])->can('viewAny', App\Models\AiIntegration::class);
    Route::get('/subtitle-processing-method', [App\Http\Controllers\AdminSubtitleProcessingMethodController::class, 'show']);
    Route::put('/subtitle-processing-method', [App\Http\Controllers\AdminSubtitleProcessingMethodController::class, 'update']);
    Route::post('/ai-integrations', [App\Http\Controllers\AdminAiIntegrationController::class, 'store'])->can('create', App\Models\AiIntegration::class);
    Route::put('/ai-integrations/{integration}', [App\Http\Controllers\AdminAiIntegrationController::class, 'update'])->can('update', 'integration');
    Route::patch('/ai-integrations/{integration}/status', [App\Http\Controllers\AdminAiIntegrationController::class, 'setStatus'])->can('update', 'integration');
    Route::delete('/ai-integrations/{integration}', [App\Http\Controllers\AdminAiIntegrationController::class, 'destroy'])->can('delete', 'integration');
    Route::post('/ai-integrations/{integration}/test', [App\Http\Controllers\AdminAiIntegrationController::class, 'testConnection'])->can('testConnection', 'integration')->middleware('throttle:10,1');
    Route::put('/ai-services/{service}', [App\Http\Controllers\AdminAiIntegrationController::class, 'assign'])->can('assign', App\Models\AiServiceAssignment::class);
    Route::put('/pace-groups', [App\Http\Controllers\AdminPaceGroupController::class, 'update']);
    Route::get('/progress', App\Http\Controllers\AdminProgressController::class);
    Route::get('/realizations', App\Http\Controllers\AdminRealizationController::class);
    Route::get('/reports', App\Http\Controllers\AdminReportController::class);
    Route::get('/promotion/campaigns', [App\Http\Controllers\PromotionalCampaignController::class, 'index']);
    Route::post('/promotion/campaigns', [App\Http\Controllers\PromotionalCampaignController::class, 'store']);
    Route::patch('/promotion/campaigns/{campaign}/status', [App\Http\Controllers\PromotionalCampaignController::class, 'status'])->whereNumber('campaign');
    Route::get('/promotion/campaigns/{campaign}/registrations', [App\Http\Controllers\PromotionalCampaignController::class, 'registrations'])->whereNumber('campaign');
    Route::get('/insights/data', App\Http\Controllers\AdminInsightsController::class);
    Route::post('/transfers', [App\Http\Controllers\AdminTransferAnalysisController::class, 'store']);
    Route::get('/batch-attendance', [App\Http\Controllers\AdminBatchAttendanceController::class, 'index']);
    Route::get('/batch-attendance/settings', [App\Http\Controllers\AdminBatchAttendanceController::class, 'settings']);
    Route::put('/batch-attendance/settings', [App\Http\Controllers\AdminBatchAttendanceController::class, 'updateSettings']);
    Route::post('/batch-attendance/recalculate', [App\Http\Controllers\AdminBatchAttendanceController::class, 'recalculate']);
    Route::put('/batch-attendance/{occurrence}/students/{student}', [App\Http\Controllers\AdminBatchAttendanceController::class, 'updateManual']);
    Route::get('/zoom', [App\Http\Controllers\AdminZoomController::class, 'index']);
    Route::put('/zoom/assignments/{student}', [App\Http\Controllers\AdminZoomController::class, 'saveAssignment']);
    Route::get('/zoom/batches/{batch}/start', [App\Http\Controllers\AdminZoomBatchController::class, 'startMeeting'])->name('admin.zoom.batch.start');
    Route::post('/zoom/batches/{batch}/start', [App\Http\Controllers\AdminZoomBatchController::class, 'startMeeting']);
    Route::get('/zoom/batches', [App\Http\Controllers\AdminZoomBatchController::class, 'index']);
    Route::post('/zoom/batches', [App\Http\Controllers\AdminZoomBatchController::class, 'store']);
    Route::get('/zoom/batches/students', [App\Http\Controllers\AdminZoomBatchController::class, 'students']);
    Route::get('/zoom/batches/hosts', [App\Http\Controllers\AdminZoomBatchController::class, 'hosts']);
    Route::get('/zoom/batches/{batch}', [App\Http\Controllers\AdminZoomBatchController::class, 'show']);
    Route::put('/zoom/batches/{batch}', [App\Http\Controllers\AdminZoomBatchController::class, 'update']);
    Route::post('/zoom/batches/{batch}/students', [App\Http\Controllers\AdminZoomBatchController::class, 'addStudent']);
    Route::delete('/zoom/batches/{batch}/students/{membership}', [App\Http\Controllers\AdminZoomBatchController::class, 'removeStudent']);
    Route::post('/zoom/batches/{batch}/students/{membership}/transfer', [App\Http\Controllers\AdminZoomBatchController::class, 'transferStudent']);
    Route::post('/zoom/batches/{batch}/meeting', [App\Http\Controllers\AdminZoomBatchController::class, 'createMeeting']);
    Route::post('/zoom/batches/{batch}/registrations', [App\Http\Controllers\AdminZoomBatchController::class, 'registerStudents']);
    Route::post('/zoom/batches/{batch}/sessions/{session}/attendance/sync', [App\Http\Controllers\AdminZoomBatchController::class, 'syncAttendance']);
    Route::get('/zoom/batches/{batch}/sessions/{session}/attendance', [App\Http\Controllers\AdminZoomBatchController::class, 'attendance']);
    Route::post('/categories/{category}/restore', [App\Http\Controllers\AdminCatalogController::class, 'restore']);
    Route::apiResource('categories', App\Http\Controllers\AdminCatalogController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::post('/lessons/{lesson}/restore', [App\Http\Controllers\AdminLessonController::class, 'restore']);
    Route::patch('/lessons/{lesson}/move', [App\Http\Controllers\AdminLessonController::class, 'move']);
    Route::apiResource('lessons', App\Http\Controllers\AdminLessonController::class)->only(['index', 'store', 'update', 'destroy']);
});

Route::prefix('/api/promotion')->middleware(['auth', App\Http\Middleware\EnsurePromotionAccess::class])->group(function (): void {
    Route::get('/campaigns', [App\Http\Controllers\PromotionalCampaignController::class, 'index']);
    Route::post('/campaigns', [App\Http\Controllers\PromotionalCampaignController::class, 'store']);
    Route::patch('/campaigns/{campaign}/status', [App\Http\Controllers\PromotionalCampaignController::class, 'status'])->whereNumber('campaign');
    Route::get('/campaigns/{campaign}/registrations', [App\Http\Controllers\PromotionalCampaignController::class, 'registrations'])->whereNumber('campaign');
});

Route::prefix('/member')->middleware(['auth', 'role:member'])->group(function (): void {
    Route::redirect('/student-view', '/member/learning');
    Route::get('/learning', fn () => view('app'))->name('member.learning');
    Route::get('/{section?}', fn () => view('app'))
        ->whereIn('section', ['dashboard', 'realizations', 'reports'])
        ->name('member.section');
});
Route::prefix('/api/member')->middleware(['auth', 'role:member'])->group(function (): void {
    Route::get('/dashboard', [App\Http\Controllers\MemberPortalController::class, 'dashboard']);
    Route::get('/learning', [App\Http\Controllers\MemberLearningExperienceController::class, 'index']);
    Route::put('/lessons/{lesson}/progress', [App\Http\Controllers\MemberLearningExperienceController::class, 'saveProgress'])->whereNumber('lesson')->middleware('throttle:60,1');
    Route::post('/lessons/{lesson}/realizations', [App\Http\Controllers\MemberLearningExperienceController::class, 'saveRealization'])->whereNumber('lesson')->middleware('throttle:10,1');
    Route::put('/lessons/{lesson}/realizations', [App\Http\Controllers\MemberLearningExperienceController::class, 'saveRealization'])->whereNumber('lesson')->middleware('throttle:10,1');
    Route::get('/students/{student}', [App\Http\Controllers\MemberPortalController::class, 'studentContext'])->whereNumber('student');
    Route::get('/reports', [App\Http\Controllers\MemberReportController::class, '__invoke']);
    Route::get('/referral-report', [App\Http\Controllers\AdminReferralController::class, 'report']);
    Route::get('/realizations', [App\Http\Controllers\AdminRealizationController::class, '__invoke']);
    Route::post('/lessons/{lesson}/experience-session', [App\Http\Controllers\LearningController::class, 'startMemberExperience'])->whereNumber('lesson');
    Route::get('/lessons/{lesson}/experience-video', [App\Http\Controllers\LearningController::class, 'memberExperienceVideo'])->whereNumber('lesson');
    Route::get('/lessons/{lesson}/experience-subtitles', [App\Http\Controllers\StudentSubtitleController::class, 'memberExperienceTracks'])->whereNumber('lesson');
    Route::get('/lessons/{lesson}/experience-subtitle-tracks/{track}', [App\Http\Controllers\StudentSubtitleController::class, 'memberExperienceTrack'])->whereNumber('lesson')->whereNumber('track');
});
Route::prefix('/api/admin/zoom')->middleware(['auth', 'role:super_admin'])->group(function () {
    Route::post('/credentials', [App\Http\Controllers\AdminZoomController::class, 'saveCredentials']);
    Route::delete('/credentials', [App\Http\Controllers\AdminZoomController::class, 'deleteCredentials']);
    Route::post('/test-connection', [App\Http\Controllers\AdminZoomController::class, 'testConnection']);
    Route::post('/refresh-token', [App\Http\Controllers\AdminZoomController::class, 'refreshToken']);
    Route::post('/diagnostics', [App\Http\Controllers\AdminZoomController::class, 'diagnoseConnection']);
});
