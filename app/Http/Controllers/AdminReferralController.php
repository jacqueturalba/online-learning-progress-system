<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\PersonalReferralAttribution;
use App\Models\PromotionalCampaign;
use App\Services\ReportXlsxExporter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminReferralController extends Controller
{
    private const PAGE_SIZES = [25, 50, 100, 500];

    public function referrers()
    {
        return response()->json(['referrers' => User::query()->whereIn('role', ['member', 'admin', 'super_admin'])->where('is_active', true)
            ->orderBy('role')->orderBy('name')->get(['id', 'name', 'email', 'role', 'serial_no'])]);
    }

    public function campaignsForAssignment(Request $request)
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:120']]);
        $campaigns = PromotionalCampaign::query()->with('owner:id,name,email')
            ->when(trim($data['search'] ?? '') !== '', fn ($q) => $q->where('name', 'like', '%'.trim($data['search']).'%'))
            ->orderBy('name')->limit(500)->get()->map(fn (PromotionalCampaign $campaign) => [
                'id' => $campaign->id, 'name' => $campaign->name, 'category' => $campaign->category, 'source' => $campaign->source,
                'is_active' => (bool) $campaign->is_active, 'owner_name' => $campaign->owner?->name, 'owner_email' => $campaign->owner?->email,
                'referral_url' => url('/register?campaign='.rawurlencode($campaign->referral_code)),
                'short_url' => app(\App\Services\ReferralShortLinkService::class)->forCampaign($campaign),
            ])->values();
        return response()->json(['campaigns' => $campaigns]);
    }

    public function assignCampaign(Request $request, User $student)
    {
        abort_unless($student->is_learner, 404);
        $data = $request->validate(['campaign_id' => ['present', 'nullable', 'integer', Rule::exists('promotional_campaigns', 'id')]]);
        return DB::transaction(function () use ($request, $student, $data) {
            $student = User::query()->lockForUpdate()->findOrFail($student->id);
            $nextId = $data['campaign_id'] ?? null;
            if ((int) $student->student_referral_campaign_id === (int) $nextId) {
                return response()->json(['message' => 'This promotional link is already assigned.', 'student' => $this->referralData($student)]);
            }
            $old = $student->referralCampaign()->first();
            $next = $nextId ? PromotionalCampaign::query()->findOrFail($nextId) : null;
            $student->forceFill(['student_referral_campaign_id' => $next?->id])->save();
            DB::table('administrative_audits')->insert(['actor_user_id' => $request->user()->id, 'subject_user_id' => $student->id,
                'action' => 'student.referral_campaign.changed', 'subject_name' => $student->name, 'subject_email' => $student->email,
                'metadata' => json_encode(['previous_campaign_id' => $old?->id, 'previous_campaign_name' => $old?->name,
                    'new_campaign_id' => $next?->id, 'new_campaign_name' => $next?->name]), 'created_at' => now()]);
            return response()->json(['message' => 'Promotional link assignment updated. Registration attribution history was preserved.', 'student' => $this->referralData($student->fresh())]);
        });
    }

    public function mine(Request $request)
    {
        $owner = $request->user();
        $registrations = PersonalReferralAttribution::query()->with('student:id,name,is_active')
            ->where('referrer_user_id', $owner->id)->orderByDesc('registered_at')->orderByDesc('id')->limit(500)->get()
            ->map(fn (PersonalReferralAttribution $attribution) => [
                'name' => $attribution->student?->name ?? 'Account unavailable',
                'registered_at' => $attribution->registered_at,
                'status' => $attribution->student?->is_active ? 'Active' : 'Inactive',
            ])->values();
        return response()->json(['referral_url' => url('/register?ref='.rawurlencode((string) $owner->referral_code)),
            'short_url' => in_array($owner->role, ['student', 'member', 'admin', 'super_admin'], true) && filled($owner->referral_code)
                ? app(\App\Services\ReferralShortLinkService::class)->forUser($owner) : null,
            'registrations' => $registrations, 'registration_count' => $registrations->count()]);
    }

    public function assign(Request $request, User $student)
    {
        abort_unless($student->is_learner, 404);
        $data = $request->validate(['referrer_id' => ['present', 'nullable', 'integer', Rule::exists('users', 'id')->where(fn ($q) => $q->whereIn('role', ['admin', 'member', 'super_admin'])->where('is_active', true))]]);
        return DB::transaction(function () use ($request, $student, $data) {
            $student = User::query()->lockForUpdate()->findOrFail($student->id);
            $nextId = $data['referrer_id'] ?? null;
            if ((int) $student->referred_by_member_id === (int) $nextId) return response()->json(['message' => 'This student already has that referrer.', 'student' => $this->referralData($student)], 422);
            $old = $student->referredByMember()->first();
            $next = $nextId ? User::query()->whereKey($nextId)->whereIn('role', ['admin', 'member', 'super_admin'])->where('is_active', true)->firstOrFail() : null;
            $student->forceFill(['referred_by_member_id' => $next?->id])->save();
            $this->auditReferral($request, $student, $old, $next, 'student.referrer.changed');
            return response()->json(['message' => 'Student referrer updated.', 'student' => $this->referralData($student->fresh())]);
        });
    }

    public function bulkAssign(Request $request)
    {
        $data = $request->validate([
            'student_ids' => ['required', 'array', 'min:1', 'max:500'], 'student_ids.*' => ['required', 'integer', 'distinct'],
            'referrer_id' => ['present', 'nullable', 'integer', Rule::exists('users', 'id')->where(fn ($q) => $q->whereIn('role', ['admin', 'member', 'super_admin'])->where('is_active', true))],
        ]);
        return DB::transaction(function () use ($request, $data) {
            $students = User::query()->whereIn('id', $data['student_ids'])->where('is_learner', true)->orderBy('id')->lockForUpdate()->get();
            if ($students->count() !== count($data['student_ids'])) throw ValidationException::withMessages(['student_ids' => 'One or more selected accounts are no longer Students. No changes were made.']);
            $next = isset($data['referrer_id']) ? User::query()->whereKey($data['referrer_id'])->whereIn('role', ['admin', 'member', 'super_admin'])->where('is_active', true)->firstOrFail() : null;
            $changed = [];
            foreach ($students as $student) {
                $oldId = $student->referred_by_member_id;
                if ((int) $oldId === (int) $next?->id) continue;
                $old = $oldId ? User::query()->find($oldId) : null;
                $student->forceFill(['referred_by_member_id' => $next?->id])->save();
                $this->auditReferral($request, $student, $old, $next, 'student.referrer.changed');
                $changed[] = ['id' => $student->id, 'name' => $student->name, 'previous_referrer' => $old?->name, 'new_referrer' => $next?->name];
            }
            return response()->json(['message' => count($changed).' student referrer assignment(s) updated.', 'changed_count' => count($changed), 'unchanged_count' => $students->count() - count($changed), 'changed' => $changed]);
        });
    }

    public function report(Request $request)
    {
        $actor = $request->user();
        $data = $request->validate(['referrer_id' => ['nullable', 'string', 'max:32', function ($attribute, $value, $fail): void {
            if ($value === 'none') return;
            if (! ctype_digit((string) $value) || ! User::query()->whereKey($value)->whereIn('role', ['admin', 'member', 'super_admin'])->exists()) $fail('Choose a valid Member, Admin, or Super Admin referrer.');
        }], 'guide_group' => ['nullable', 'string', 'max:100'], 'guide_region' => ['nullable', 'string', 'max:100'], 'search' => ['nullable', 'string', 'max:120'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', Rule::in(self::PAGE_SIZES)], 'format' => ['nullable', 'in:xlsx,csv']]);
        $memberMode = $actor->role === 'member';
        if ($memberMode && ! empty($data['referrer_id']) && $data['referrer_id'] !== (string) $actor->id) abort(403, 'Members can only view their own referrals.');
        $categoryName = DB::table('student_category_progress as scp')->join('categories as c', 'c.id', '=', 'scp.category_id')
            ->whereColumn('scp.student_id', 'users.id')->orderByDesc('scp.updated_at')->orderByDesc('scp.id')->select('c.name')->limit(1);
        $query = User::query()->where('is_learner', true)->with('referredByMember:id,name,role,serial_no,user_group,region')->addSelect(['current_category_name' => $categoryName]);
        if ($memberMode) $query->where('referred_by_member_id', $actor->id);
        elseif (($data['referrer_id'] ?? '') === 'none') $query->whereNull('referred_by_member_id');
        elseif (! empty($data['referrer_id'])) $query->where('referred_by_member_id', (int) $data['referrer_id']);
        foreach (['guide_group' => 'user_group', 'guide_region' => 'region'] as $filterKey => $profileColumn) {
            if (! isset($data[$filterKey])) continue;
            if ($data[$filterKey] === 'unassigned') {
                $query->where(function (Builder $students) use ($profileColumn): void {
                    $students->whereNull('referred_by_member_id')->orWhereHas('referredByMember', fn (Builder $guide) => $guide->whereNull($profileColumn)->orWhere($profileColumn, ''));
                });
            } else {
                $query->whereHas('referredByMember', fn (Builder $guide) => $guide->where($profileColumn, $data[$filterKey]));
            }
        }
        if ($search = trim($data['search'] ?? '')) $query->where(fn (Builder $q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%')->orWhere('phone_number', 'like', '%'.$search.'%')->orWhere('address', 'like', '%'.$search.'%'));
        $categoryExpression = "COALESCE((SELECT c.name FROM student_category_progress scp JOIN categories c ON c.id = scp.category_id WHERE scp.student_id = users.id ORDER BY scp.updated_at DESC, scp.id DESC LIMIT 1), 'Not categorized')";
        $matchingIds = (clone $query)->reorder()->select('users.id');
        $categoryCounts = DB::table('users as report_students')->whereIn('report_students.id', $matchingIds)
            ->selectRaw("COALESCE((SELECT c.name FROM student_category_progress scp JOIN categories c ON c.id = scp.category_id WHERE scp.student_id = report_students.id ORDER BY scp.updated_at DESC, scp.id DESC LIMIT 1), 'Not categorized') as category_name")
            ->selectRaw('COUNT(*) as students')->groupBy('category_name')->get()->map(fn ($row) => ['category' => $row->category_name, 'students' => (int) $row->students])->values();
        if (in_array(($data['format'] ?? null), ['xlsx', 'csv'], true)) {
            $rows = (clone $query)->orderBy('name')->orderBy('id')->get()->map(fn (User $student) => ['name' => $student->name,
                'phone' => trim(($student->phone_country_code ?? '').' '.($student->phone_number ?? '')) ?: 'Not provided', 'email' => $student->email ?: 'Not provided',
                'address' => $student->address ?: 'Not provided', 'category' => $student->current_category_name ?: 'Not categorized', 'referrer_name' => $student->referredByMember?->name ?? 'Unassigned',
                'guide_group' => $student->referredByMember?->user_group ?: '—', 'guide_region' => $student->referredByMember?->region ?: '—']);
            $columns = [
            ['key' => 'name', 'label' => 'Student'], ['key' => 'phone', 'label' => 'Phone'], ['key' => 'email', 'label' => 'Email'], ['key' => 'address', 'label' => 'Address'], ['key' => 'category', 'label' => 'Student category'], ['key' => 'referrer_name', 'label' => 'Guide / Referrer'], ['key' => 'guide_group', 'label' => 'Guide Group'], ['key' => 'guide_region', 'label' => 'Guide Region'],
            ];
            return ($data['format'] ?? null) === 'csv'
                ? app(\App\Services\ReportCsvExporter::class)->download('guide-referrals.csv', $columns, $rows)
                : app(ReportXlsxExporter::class)->download('guide-referrals.xlsx', 'Guide Referral Report', $columns, $rows);
        }
        $applicableGuideIds = DB::table('users as referral_students')->where('is_learner', true)->whereNotNull('referred_by_member_id')
            ->when($memberMode, fn ($q) => $q->where('referred_by_member_id', $actor->id))->select('referred_by_member_id')->distinct();
        $guideProfiles = User::query()->whereIn('id', $applicableGuideIds)->whereIn('role', ['member', 'admin', 'super_admin']);
        $guideGroups = (clone $guideProfiles)->whereNotNull('user_group')->where('user_group', '<>', '')->distinct()->orderBy('user_group')->pluck('user_group')->values();
        $guideRegions = (clone $guideProfiles)->whereNotNull('region')->where('region', '<>', '')->distinct()->orderBy('region')->pluck('region')->values();
        $referrers = $memberMode ? [] : User::query()->whereIn('role', ['admin', 'member', 'super_admin'])->orderBy('role')->orderBy('name')->get(['id', 'name', 'role']);
        $page = $query->orderBy('name')->orderBy('id')->paginate((int) ($data['per_page'] ?? 25))->withQueryString();
        $rows = $page->getCollection()->map(fn (User $student) => ['id' => $student->id, 'name' => $student->name, 'phone_country_code' => $student->phone_country_code, 'phone_number' => $student->phone_number,
            'email' => $student->email, 'address' => $student->address, 'category' => $student->current_category_name,
            'guide_group' => $student->referredByMember?->user_group, 'guide_region' => $student->referredByMember?->region,
            'referrer' => $student->referredByMember ? ['id' => $student->referredByMember->id, 'name' => $student->referredByMember->name, 'role' => $student->referredByMember->role] : null])->values();
        return response()->json(['summary' => ['total_students' => $page->total(), 'categories' => $categoryCounts],
            'rows' => $rows->map(fn ($row) => $row + ['phone' => trim(($row['phone_country_code'] ?? '').' '.($row['phone_number'] ?? '')) ?: null, 'referrer_name' => $row['referrer']['name'] ?? null]),
            'pagination' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(), 'from' => $page->firstItem(), 'to' => $page->lastItem()],
            'filters' => ['referrers' => $referrers, 'guide_groups' => $guideGroups, 'guide_regions' => $guideRegions,
                'referrer_id' => $memberMode ? (string) $actor->id : ($data['referrer_id'] ?? '')]]);
    }

    public function accounts(Request $request)
    {
        $roles = $request->user()->role === 'super_admin' ? ['admin', 'member', 'student', 'super_admin', 'promotion'] : ['admin', 'member', 'student', 'promotion'];
        $data = $request->validate(['role' => ['required', Rule::in($roles)], 'search' => ['nullable', 'string', 'max:120'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', Rule::in(self::PAGE_SIZES)]]);
        $query = User::query()->when($data['role'] === 'promotion', fn ($q) => $q->where('promotion_access', true), fn ($q) => $q->where('role', $data['role']))
            ->when(trim($data['search'] ?? '') !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.trim($data['search']).'%')->orWhere('email', 'like', '%'.trim($data['search']).'%')->orWhere('serial_no', 'like', '%'.trim($data['search']).'%')))->orderBy('name')->orderBy('id');
        $page = $query->paginate((int) ($data['per_page'] ?? 25))->withQueryString();
        $page->getCollection()->transform(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'serial_no' => $user->serial_no, 'user_group' => $user->user_group, 'region' => $user->region, 'is_active' => (bool) $user->is_active, 'role' => $user->role, 'promotion_access' => (bool) $user->promotion_access, 'referral_url' => url('/register?ref='.rawurlencode((string) $user->referral_code)), 'short_url' => filled($user->referral_code) && in_array($user->role, ['student', 'member', 'admin', 'super_admin'], true) ? app(\App\Services\ReferralShortLinkService::class)->forUser($user) : null, 'can_reset_password' => $request->user()->role === 'super_admin' || $user->role === 'member']);
        return response()->json(['accounts' => $page, 'password_reset_enabled' => filled(config('bulk_users.default_password'))]);
    }

    public function updateProfileFields(Request $request, User $account)
    {
        abort_unless(in_array($account->role, ['member', 'admin', 'super_admin'], true), 404);
        abort_if($account->role === 'super_admin' && $request->user()->role !== 'super_admin', 403);
        $data = $request->validate([
            'user_group' => ['present', 'nullable', 'string', 'max:100'],
            'region' => ['present', 'nullable', 'string', 'max:100'],
        ]);
        $account->forceFill($data)->save();
        return response()->json(['message' => 'Account profile fields updated.', 'user_group' => $account->user_group, 'region' => $account->region]);
    }

    public function setPromotionAccess(Request $request, User $account)
    {
        $data = $request->validate(['promotion_access' => ['required', 'boolean']]);
        if ((bool) $account->promotion_access !== $data['promotion_access']) {
            DB::transaction(function () use ($request, $account, $data): void {
                User::query()->whereKey($account->id)->update(['promotion_access' => $data['promotion_access'], 'updated_at' => now()]);
                DB::table('administrative_audits')->insert(['actor_user_id' => $request->user()->id, 'subject_user_id' => $account->id,
                    'action' => $data['promotion_access'] ? 'account.promotion_access.granted' : 'account.promotion_access.removed',
                    'subject_name' => $account->name, 'subject_email' => $account->email,
                    'metadata' => json_encode(['role' => $account->role]), 'created_at' => now()]);
            });
        }
        return response()->json(['message' => $data['promotion_access'] ? 'Promotion workspace access granted.' : 'Promotion workspace access removed.', 'promotion_access' => (bool) $data['promotion_access']]);
    }

    public function changeRole(Request $request, User $account)
    {
        $data = $request->validate(['role' => ['required', Rule::in(['student', 'member', 'admin'])]]);
        abort_if($account->role === 'super_admin' || $account->id === $request->user()->id, 403);
        abort_unless(in_array([$account->role, $data['role']], [['student', 'member'], ['member', 'admin'], ['admin', 'member'], ['member', 'student']], true), 422, 'That role change is not available.');
        $previous = $account->role;
        if ($previous !== $data['role']) DB::transaction(function () use ($request, $account, $data, $previous): void {
            $account->forceFill(['role' => $data['role']])->save();
            DB::table('administrative_audits')->insert(['actor_user_id' => $request->user()->id, 'subject_user_id' => $account->id,
                'action' => 'account.role.changed', 'subject_name' => $account->name, 'subject_email' => $account->email,
                'metadata' => json_encode(['previous_role' => $previous, 'new_role' => $data['role']]), 'created_at' => now()]);
        });
        return response()->json(['message' => 'Account role updated. Existing learning and campaign history has been kept.', 'role' => $data['role']]);
    }

    public function resetAccountPassword(Request $request, User $account)
    {
        abort_unless(in_array($account->role, ['admin', 'member'], true), 404);
        abort_unless($request->user()->role === 'super_admin' || ($request->user()->role === 'admin' && $account->role === 'member'), 403);
        if (! filled(config('bulk_users.default_password'))) throw ValidationException::withMessages(['configuration' => 'Password reset is unavailable until BULK_USER_DEFAULT_PASSWORD is configured.']);
        DB::transaction(function () use ($request, $account): void {
            $account->forceFill(['password' => Hash::make((string) config('bulk_users.default_password')), 'must_change_password' => true, 'remember_token' => Str::random(60)])->save();
            DB::table('administrative_audits')->insert(['actor_user_id' => $request->user()->id, 'subject_user_id' => $account->id,
                'action' => 'account.password.reset', 'subject_name' => $account->name, 'subject_email' => $account->email,
                'metadata' => json_encode(['role' => $account->role]), 'created_at' => now()]);
        });
        return response()->json(['message' => 'Password reset. The account holder must choose a new password at next sign in.']);
    }

    private function referralData(User $student): array
    {
        $referrer = $student->referredByMember;
        $campaign = $student->referralCampaign;
        return ['id' => $student->id, 'name' => $student->name,
            'referrer' => $referrer ? ['id' => $referrer->id, 'name' => $referrer->name, 'email' => $referrer->email, 'role' => $referrer->role, 'serial_no' => $referrer->serial_no] : null,
            'referral_campaign' => $campaign ? ['id' => $campaign->id, 'name' => $campaign->name, 'category' => $campaign->category, 'source' => $campaign->source, 'is_active' => $campaign->is_active] : null];
    }

    private function auditReferral(Request $request, User $student, ?User $old, ?User $next, string $action): void
    {
        DB::table('administrative_audits')->insert(['actor_user_id' => $request->user()->id, 'subject_user_id' => $student->id,
            'action' => $action, 'previous_referrer_id' => $old?->id, 'new_referrer_id' => $next?->id,
            'subject_name' => $student->name, 'subject_email' => $student->email,
            'previous_referrer_name' => $old?->name, 'new_referrer_name' => $next?->name, 'created_at' => now()]);
    }
}
