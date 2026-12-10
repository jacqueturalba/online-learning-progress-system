<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Lesson;
use App\Models\PaceGroup;
use App\Models\StudentCategoryProgress;
use App\Models\StudentLessonProgress;
use App\Models\User;
use App\Models\PromotionalCampaign;
use App\Models\StudentZoomAssignment;
use App\Models\ZoomBatchMembership;
use App\Services\StudentPaceGroupAssigner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;

class AdminStudentController extends Controller
{
    public function index(Request $request, StudentPaceGroupAssigner $assigner)
    {
        $assigner->recalculateAll();
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'pace_group' => ['nullable', Rule::in(['A', 'B', 'C', 'D', 'not_grouped'])],
            'batch_id' => ['nullable', 'string', 'regex:/^(none|[1-9][0-9]*)$/'],
            'guide_group' => ['nullable', 'string', 'max:100'],
            'guide_region' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', Rule::in([25, 50, 100, 500])],
        ]);

        $query = User::query()->where('is_learner', true)->with(['paceGroup', 'referredByMember:id,name,email,role,serial_no,user_group,region', 'referralCampaign'])->with(['enrollmentForms' => fn ($forms) => $forms->orderByDesc('revision')->limit(1)])
            ->with(['categoryProgress' => fn ($progress) => $progress->with('category')->orderByDesc('updated_at')->orderByDesc('id')]);

        if ($search = trim($filters['search'] ?? '')) {
            $query->where(fn (Builder $students) => $students
                ->where('name', 'like', '%'.$search.'%')
                ->orWhere('email', 'like', '%'.$search.'%')
                ->orWhere('pseudocode', 'like', '%'.$search.'%'));
        }

        if (isset($filters['category_id'])) {
            $query->whereHas('categoryProgress', fn (Builder $progress) => $progress->where('category_id', $filters['category_id']));
        }

        if (isset($filters['pace_group'])) {
            if ($filters['pace_group'] === 'not_grouped') $query->whereNull('pace_group');
            else $query->where('pace_group', $filters['pace_group']);
        }

        foreach (['guide_group' => 'user_group', 'guide_region' => 'region'] as $filterKey => $profileColumn) {
            if (! isset($filters[$filterKey])) continue;
            if ($filters[$filterKey] === 'unassigned') {
                $query->where(function (Builder $students) use ($profileColumn): void {
                    $students->whereNull('referred_by_member_id')->orWhereHas('referredByMember', fn (Builder $guide) => $guide->whereNull($profileColumn)->orWhere($profileColumn, ''));
                });
            } else {
                $query->whereHas('referredByMember', fn (Builder $guide) => $guide->where($profileColumn, $filters[$filterKey]));
            }
        }

        if (isset($filters['batch_id'])) {
            if ($filters['batch_id'] === 'none') {
                $query->whereNotExists(fn ($membership) => $membership->selectRaw('1')->from('zoom_batch_memberships as unassigned_student_batch')
                    ->whereColumn('unassigned_student_batch.student_id', 'users.id')->where('unassigned_student_batch.status', 'active'));
            } else {
                $query->whereExists(function ($membership) use ($filters): void {
                    $membership->selectRaw('1')->from('zoom_batch_memberships as active_student_batch')
                        ->whereColumn('active_student_batch.student_id', 'users.id')->where('active_student_batch.status', 'active')
                        ->where('active_student_batch.zoom_batch_id', (int) $filters['batch_id'])
                        ->whereNotExists(function ($newer) {
                            $newer->selectRaw('1')->from('zoom_batch_memberships as newer_student_batch')
                                ->whereColumn('newer_student_batch.student_id', 'active_student_batch.student_id')
                                ->where('newer_student_batch.status', 'active')->whereColumn('newer_student_batch.id', '>', 'active_student_batch.id');
                        });
                });
            }
        }

        $students = $query->orderByDesc('created_at')->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 25))->withQueryString();
        $studentIds = $students->getCollection()->modelKeys();
        $paceSummaries = $assigner->summariesFor($studentIds);
        $currentCategoryIds = $students->getCollection()->map(fn (User $student) => $student->categoryProgress->first()?->category_id)
            ->filter()->unique()->values();
        $lessonTotals = $currentCategoryIds->isEmpty() ? collect() : Lesson::query()->whereIn('category_id', $currentCategoryIds)
            ->where('is_published', true)->select('category_id')->selectRaw('COUNT(*) as lessons_count')->groupBy('category_id')->pluck('lessons_count', 'category_id');
        $completedCounts = empty($studentIds) || $currentCategoryIds->isEmpty() ? collect() : DB::table('student_lesson_progress as progress')
            ->join('lessons', 'lessons.id', '=', 'progress.lesson_id')
            ->whereIn('progress.student_id', $studentIds)
            ->whereIn('lessons.category_id', $currentCategoryIds)
            ->where('progress.is_completed', true)
            ->select('progress.student_id', 'lessons.category_id')
            ->selectRaw('COUNT(*) as lessons_count')
            ->groupBy('progress.student_id', 'lessons.category_id')
            ->get()->keyBy(fn ($row) => $row->student_id.':'.$row->category_id);

        $students->getCollection()->transform(function (User $student) use ($lessonTotals, $completedCounts, $paceSummaries): array {
            $categoryProgress = $student->categoryProgress->first();
            $category = $categoryProgress?->category;
            $total = (int) ($lessonTotals[$categoryProgress?->category_id] ?? 0);
            $completed = (int) ($completedCounts[$student->id.':'.$categoryProgress?->category_id]->lessons_count ?? 0);

            return [
                'id' => $student->id,
                'name' => $student->name,
                'email' => $student->email,
                'who_invited' => $student->who_invited,
                'referrer' => $student->referredByMember ? ['id' => $student->referredByMember->id, 'name' => $student->referredByMember->name, 'email' => $student->referredByMember->email, 'role' => $student->referredByMember->role, 'user_group' => $student->referredByMember->user_group, 'region' => $student->referredByMember->region] : null,
                'referral_campaign' => $this->referralCampaignData($student->referralCampaign),
                'pseudocode' => $student->pseudocode,
                'pace_group' => $student->pace_group,
                'weekly_target' => $student->paceGroup?->weekly_target ?? 0,
                'pace_completed_count' => $paceSummaries->get($student->id)['completed_count'] ?? 0,
                'measurement_period' => $paceSummaries->get($student->id)['measurement_period'] ?? 'weekly',
                'is_active' => $student->is_active,
                'registered_at' => $student->created_at,
                'enrollment_status' => $student->enrollmentForms->first()?->status ?? 'not_started',
                'enrollment_submitted_at' => $student->enrollmentForms->first()?->submitted_at,
                'current_category' => $category ? ['id' => $category->id, 'name' => $category->name, 'is_active' => $category->is_active, 'is_archived' => $category->trashed()] : null,
                'progress' => ['completed_lessons' => $completed, 'total_lessons' => $total, 'percentage' => $total ? round($completed / $total * 100, 1) : 0],
            ];
        });

        return response()->json([
            'students' => $students,
            'categories' => Category::withTrashed()->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'is_active', 'deleted_at']),
            'pace_groups' => app(AdminPaceGroupController::class)->options(),
            'referrers' => User::query()->whereIn('role', ['member', 'admin', 'super_admin'])->where('is_active', true)->orderBy('role')->orderBy('name')->get(['id', 'name', 'email', 'role', 'serial_no']),
            'guide_groups' => DB::table('users as student_guides')->join('users as students', 'students.referred_by_member_id', '=', 'student_guides.id')
                ->where('students.is_learner', true)->whereIn('student_guides.role', ['member', 'admin', 'super_admin'])->whereNotNull('student_guides.user_group')->where('student_guides.user_group', '<>', '')
                ->distinct()->orderBy('student_guides.user_group')->pluck('student_guides.user_group')->values(),
            'guide_regions' => DB::table('users as student_guides')->join('users as students', 'students.referred_by_member_id', '=', 'student_guides.id')
                ->where('students.is_learner', true)->whereIn('student_guides.role', ['member', 'admin', 'super_admin'])->whereNotNull('student_guides.region')->where('student_guides.region', '<>', '')
                ->distinct()->orderBy('student_guides.region')->pluck('student_guides.region')->values(),
            'campaigns' => $this->campaignOptions(),
            'batches' => \App\Models\ZoomBatch::withTrashed()->orderBy('name')->get(['id', 'name', 'deleted_at']),
        ]);
    }

    public function show(User $student, StudentPaceGroupAssigner $assigner)
    {
        abort_unless($student->is_learner, 404);
        $paceSummary = $assigner->recalculateStudent($student->id);
        $student->refresh()->load('paceGroup');

        $history = StudentCategoryProgress::query()->where('student_id', $student->id)
            ->with(['category' => fn ($category) => $category->with(['lessons' => fn ($lessons) => $lessons->withTrashed()
                ->where(fn ($query) => $query->where('is_published', true)
                    ->orWhereHas('progress', fn ($progress) => $progress->where('student_id', $student->id)))
                ->with([
                    'progress' => fn ($progress) => $progress->where('student_id', $student->id),
                    'realizations' => fn ($realizations) => $realizations->where('student_id', $student->id)->orderByDesc('id'),
                ])])])
            ->orderByDesc('updated_at')->orderByDesc('id')->get()
            ->map(function (StudentCategoryProgress $progress) use ($student): array {
                $lessons = $progress->category->lessons->map(function (Lesson $lesson): array {
                    $lessonProgress = $lesson->progress->first();
                    $realization = $lesson->realizations->first();
                    return [
                        'id' => $lesson->id,
                        'title' => $lesson->title,
                        'is_published' => $lesson->is_published,
                        'is_completed' => (bool) $lessonProgress?->is_completed,
                        'progress_percentage' => (float) ($lessonProgress?->progress_percentage ?? 0),
                        'last_watched_at' => $lessonProgress?->last_watched_at,
                        'started_at' => $lessonProgress?->started_at,
                        'completed_at' => $lessonProgress?->completed_at,
                        'realization' => $realization?->realization,
                        'questions' => $realization?->questions,
                        'realization_submitted_at' => $realization?->submitted_at,
                    ];
                });
                $completed = $lessons->where('is_completed', true)->count();

                return [
                    'id' => $progress->category->id,
                    'name' => $progress->category->name,
                    'is_active' => $progress->category->is_active,
                    'is_archived' => $progress->category->trashed(),
                    'completed_at' => $progress->completed_at,
                    'completed_lessons' => $completed,
                    'total_lessons' => $lessons->count(),
                    'progress_percentage' => $lessons->count() ? round($completed / $lessons->count() * 100, 1) : 0,
                    'lessons' => $lessons->values(),
                ];
            })->values();

        $currentCategory = $history->first();
        $membership = ZoomBatchMembership::query()->where('student_id', $student->id)->where('status', 'active')->with('zoomBatch')->orderByDesc('id')->first();
        $batchZoom = null;
        if ($membership) {
            $session = $membership->zoomBatch->zoomSessions()->whereNotNull('zoom_meeting_id')->orderByDesc('id')->first();
            $registration = $session ? StudentZoomAssignment::query()->where('student_id', $student->id)->where('zoom_session_id', $session->id)->first() : null;
            $batchZoom = ['batch_id' => $membership->zoomBatch->id, 'batch_name' => $membership->zoomBatch->name,
                'topic' => $session?->title, 'scheduled_at' => $session?->scheduled_at, 'recurrence' => $session?->recurrence_config,
                'registration_status' => $registration?->registration_status ?? 'pending',
                'join_url' => $registration?->registration_status === 'registered' ? $registration->zoom_url : null,
                'registration_error' => $registration?->registration_error];
        }

        return response()->json([
            'student' => [
                'id' => $student->id,
                'real_name' => $student->name,
                'email' => $student->email,
                'who_invited' => $student->who_invited,
                'referrer' => $student->referredByMember ? ['id' => $student->referredByMember->id, 'name' => $student->referredByMember->name, 'email' => $student->referredByMember->email, 'role' => $student->referredByMember->role, 'serial_no' => $student->referredByMember->serial_no] : null,
                'referral_campaign' => $this->referralCampaignData($student->referralCampaign),
                'country' => $student->country, 'address' => $student->address, 'phone_country_code' => $student->phone_country_code, 'phone_number' => $student->phone_number,
                'personal_information' => ['real_name' => $student->name, 'email' => $student->email, 'country'=>$student->country, 'address'=>$student->address, 'phone_country_code'=>$student->phone_country_code, 'phone_number'=>$student->phone_number],
                'pseudocode' => $student->pseudocode,
                'pace_group' => $student->pace_group,
                'weekly_target' => $student->paceGroup?->weekly_target ?? 0,
                'pace_completed_count' => $paceSummary['completed_count'],
                'measurement_period' => $paceSummary['measurement_period'],
                'is_active' => $student->is_active,
                'registered_at' => $student->created_at,
                'current_category' => $currentCategory,
                'zoom_batch' => $batchZoom,
                'learning_history' => $history,
            ],
            'pace_groups' => app(AdminPaceGroupController::class)->options(),
            'referrers' => User::query()->whereIn('role', ['member', 'admin', 'super_admin'])->orderBy('role')->orderBy('name')->get(['id', 'name', 'email', 'role', 'serial_no']),
            'campaigns' => $this->campaignOptions(),
        ]);
    }

    private function campaignOptions()
    {
        return PromotionalCampaign::query()->with('owner:id,name,email')->orderBy('name')->limit(500)->get()
            ->map(fn (PromotionalCampaign $campaign) => $this->referralCampaignData($campaign))->values();
    }

    private function referralCampaignData(?PromotionalCampaign $campaign): ?array
    {
        return $campaign ? ['id' => $campaign->id, 'name' => $campaign->name, 'category' => $campaign->category, 'source' => $campaign->source,
            'is_active' => (bool) $campaign->is_active, 'owner_name' => $campaign->owner?->name, 'owner_email' => $campaign->owner?->email] : null;
    }

    public function update(Request $request, User $student)
    {
        abort_unless($student->is_learner, 404);
        $data = $request->validate([
            'name' => ['required','string','max:120'], 'email' => ['required','email','max:255', Rule::unique('users','email')->ignore($student->id)],
            'country' => ['nullable','string','max:100'], 'address' => ['nullable','string','max:500'],
            'phone_country_code' => ['nullable','regex:/^\\+[1-9][0-9]{0,3}$/'], 'phone_number' => ['nullable','regex:/^[0-9 ()-]{4,24}$/'],
            'who_invited' => ['nullable','string','max:191'],
        ]);
        $student->update($data);
        return response()->json(['student' => ['id'=>$student->id,'real_name'=>$student->name,'email'=>$student->email,'country'=>$student->country,'address'=>$student->address,'phone_country_code'=>$student->phone_country_code,'phone_number'=>$student->phone_number,'who_invited'=>$student->who_invited]]);
    }

    public function archive(Request $request, User $student)
    {
        abort_unless($student->is_learner, 404);
        $data = $request->validate(['is_active' => ['required','boolean']]);
        $student->update(['is_active' => $data['is_active']]);
        return response()->json(['is_active' => $student->is_active]);
    }

    public function destroy(User $student)
    {
        abort_unless($student->is_learner, 404);
        $hasHistory = $student->lessonProgress()->exists() || $student->categoryProgress()->exists()
            || $student->realizations()->exists() || $student->zoomAssignments()->exists()
            || $student->zoomBatchMemberships()->exists() || $student->zoomAttendanceRecords()->exists()
            || DB::table('zoom_attendance_occurrence_students')->where('student_id', $student->id)->exists()
            || $student->enrollmentForms()->exists()
            || DB::table('student_enrollment_settings')->where('student_id', $student->id)->exists()
            || DB::table('student_category_transfers')->where('student_id', $student->id)->exists()
            || DB::table('student_milestone_responses')->where('student_id', $student->id)->exists()
            || DB::table('lesson_progress_sync_updates')->where('student_id', $student->id)->exists()
            || DB::table('personal_referral_attributions')->where('student_id', $student->id)->exists()
            || DB::table('promotional_attributions')->where('student_id', $student->id)->exists();
        abort_if($hasHistory, 422, 'This student has learning or Zoom history. Archive the account to preserve its records.');
        $student->delete();
        return response()->json(['message' => 'Student account deleted.']);
    }

    public function destroyPermanently(Request $request, User $student)
    {
        abort_unless($student->is_learner, 404);
        $data = $request->validate([
            'confirmation_phrase' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail): void {
                if (trim($value) !== 'permanently delete') $fail('Type the exact phrase permanently delete to confirm.');
            }],
        ]);
        abort_unless(in_array($request->user()->role, ['admin', 'super_admin'], true), 403);

        $studentId = (int) $student->id;
        $actorId = (int) $request->user()->id;

        try {
            DB::transaction(function () use ($student, $studentId, $actorId): void {
                DB::table('administrative_audits')->insert([
                    'actor_user_id' => $actorId,
                    'subject_user_id' => null,
                    'action' => 'student.permanently_deleted',
                    'metadata' => json_encode(['deleted_student_id' => $studentId], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);

                foreach ([
                    'student_lesson_progress', 'student_category_progress', 'lesson_progress_sync_updates',
                    'student_realizations', 'student_category_transfers', 'student_milestone_responses',
                    'student_zoom_assignments', 'zoom_batch_memberships', 'zoom_attendance_records',
                    'zoom_attendance_occurrence_students', 'student_enrollment_settings', 'student_enrollment_forms',
                    'personal_referral_attributions', 'promotional_attributions',
                ] as $table) {
                    if (Schema::hasTable($table) && Schema::hasColumn($table, 'student_id')) {
                        DB::table($table)->where('student_id', $studentId)->delete();
                    }
                }

                if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
                    DB::table('sessions')->where('user_id', $studentId)->delete();
                }

                $student->delete();
            });
        } catch (\Throwable $exception) {
            report($exception);
            return response()->json(['message' => 'Permanent deletion failed. No account or database records were removed. Resolve the related-record issue and try again.'], 409);
        }

        Storage::disk('local')->deleteDirectory('enrollment/'.$studentId);

        return response()->json(['message' => 'Student account and associated records were permanently deleted.']);
    }

    public function updatePassword(Request $request, User $student)
    {
        abort_unless($student->is_learner, 404);

        $data = $request->validate([
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
        ]);
        $student->forceFill(['password' => $data['password']])->save();

        return response()->json(['message' => 'Student password updated.']);
    }

    public function resetPassword(User $student)
    {
        abort_unless($student->is_learner, 404);

        $student->forceFill(['password' => config('student.default_password')])->save();

        return response()->json(['message' => 'Student password reset to the configured default.']);
    }
}
