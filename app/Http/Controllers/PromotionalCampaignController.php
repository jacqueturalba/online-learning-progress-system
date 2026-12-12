<?php

namespace App\Http\Controllers;

use App\Models\PromotionalAttribution;
use App\Models\PromotionalCampaign;
use App\Models\User;
use App\Services\ReportXlsxExporter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PromotionalCampaignController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'campaign_id' => ['nullable', 'integer', 'min:1'], 'search' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', Rule::in(PromotionalCampaign::CATEGORIES)], 'source' => ['nullable', Rule::in(PromotionalCampaign::SOURCES)],
            'status' => ['nullable', Rule::in(['active', 'inactive'])], 'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'], 'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', Rule::in([25, 50, 100])], 'format' => ['nullable', Rule::in(['xlsx', 'csv'])],
        ]);
        $query = $this->campaignQuery($request->user())->with('owner:id,name,email')
            ->withCount('attributions')->when($filters['campaign_id'] ?? null, fn (Builder $q, $id) => $q->whereKey($id))
            ->when($filters['search'] ?? null, fn (Builder $q, $term) => $q->where('name', 'like', '%'.trim($term).'%'))
            ->when($filters['category'] ?? null, fn (Builder $q, $value) => $q->where('category', $value))
            ->when($filters['source'] ?? null, fn (Builder $q, $value) => $q->where('source', $value))
            ->when(isset($filters['status']), fn (Builder $q) => $q->where('is_active', $filters['status'] === 'active'))
            ->when($filters['date_from'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '>=', $date))
            ->when($filters['date_to'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '<=', $date));

        if (($filters['format'] ?? null) === 'xlsx') {
            $rows = (clone $query)->orderByDesc('created_at')->get()->map(fn (PromotionalCampaign $campaign) => $this->campaignRow($campaign, $request));
            return app(ReportXlsxExporter::class)->download('promotional-campaigns.xlsx', 'Promotional Campaigns', [
                ['key' => 'owner_name', 'label' => 'Promotion account'], ['key' => 'name', 'label' => 'Campaign'], ['key' => 'category', 'label' => 'Category'],
                ['key' => 'source', 'label' => 'Source'], ['key' => 'referral_url', 'label' => 'Referral URL'], ['key' => 'is_active', 'label' => 'Status'],
                ['key' => 'registration_count', 'label' => 'Registrations', 'type' => 'number'], ['key' => 'created_at', 'label' => 'Created', 'type' => 'date'],
            ], $rows, ['Campaign' => $filters['campaign_id'] ?? 'All', 'Category' => $filters['category'] ?? 'All', 'Source' => $filters['source'] ?? 'All', 'Status' => $filters['status'] ?? 'All']);
        }
        if (($filters['format'] ?? null) === 'csv') {
            $rows = (clone $query)->orderByDesc('created_at')->get()->map(fn (PromotionalCampaign $campaign) => $this->campaignRow($campaign, $request));
            return $this->csv('promotional-campaigns.csv', ['Promotion account','Campaign','Category','Source','Referral URL','Status','Registrations','Created'], $rows->map(fn ($row) => [$row['owner_name'],$row['name'],$row['category'],$row['source'],$row['referral_url'],$row['is_active']?'Active':'Inactive',$row['registration_count'],$row['created_at']?->toIso8601String()]));
        }

        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 25))->withQueryString();
        $campaignRows = $page->getCollection()->map(fn (PromotionalCampaign $campaign) => $this->campaignRow($campaign, $request))->values();
        $summaryQuery = clone $query;
        $summaryQuery->getQuery()->limit = null;
        $summaryQuery->getQuery()->offset = null;
        $summary = [
            'total_links' => (clone $summaryQuery)->count(),
            'registrations' => PromotionalAttribution::query()->whereIn('campaign_id', (clone $summaryQuery)->select('id'))->count(),
            'completed_registrations' => PromotionalAttribution::query()->whereIn('campaign_id', (clone $summaryQuery)->select('id'))->count(),
            'categories' => PromotionalAttribution::query()->whereIn('campaign_id', (clone $summaryQuery)->select('id'))->select('campaign_category')->selectRaw('COUNT(*) as registrations')->groupBy('campaign_category')->pluck('registrations', 'campaign_category'),
        ];
        $campaignOptions = $this->campaignQuery($request->user())->orderBy('name')->get(['id', 'name'])->map(fn ($item) => ['id' => $item->id, 'name' => $item->name])->values();
        return response()->json(['campaigns' => ['data' => $campaignRows, 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $page->perPage()],
            'campaign_options' => $campaignOptions,
            'summary' => $summary, 'filters' => ['categories' => PromotionalCampaign::CATEGORIES, 'sources' => PromotionalCampaign::SOURCES,
                'owners' => $request->user()->role === 'admin' || $request->user()->role === 'super_admin' ? User::query()->where('promotion_access', true)->orderBy('name')->get(['id', 'name']) : []]]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:160'], 'category' => ['required', Rule::in(PromotionalCampaign::CATEGORIES)],
            'source' => ['required', Rule::in(PromotionalCampaign::SOURCES)], 'description' => ['nullable', 'string', 'max:2000']]);
        $campaign = DB::transaction(function () use ($request, $data): PromotionalCampaign {
            do { $code = Str::upper(Str::random(20)); } while (PromotionalCampaign::query()->where('referral_code', $code)->exists());
            return PromotionalCampaign::query()->create($data + ['owner_user_id' => $request->user()->id, 'referral_code' => $code]);
        });
        return response()->json(['campaign' => $this->campaignRow($campaign, $request)], 201);
    }

    public function status(Request $request, PromotionalCampaign $campaign)
    {
        $this->authorizeCampaign($request->user(), $campaign);
        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        $campaign->forceFill(['is_active' => $data['is_active']])->save();
        return response()->json(['campaign' => $this->campaignRow($campaign->fresh(), $request)]);
    }

    public function registrations(Request $request, PromotionalCampaign $campaign)
    {
        $this->authorizeCampaign($request->user(), $campaign);
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:120'], 'date_from' => ['nullable', 'date_format:Y-m-d'], 'date_to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', Rule::in([25, 50, 100])], 'format' => ['nullable', Rule::in(['xlsx', 'csv'])]]);
        $query = PromotionalAttribution::query()->with('student:id,name,email,pseudocode,is_active')->where('campaign_id', $campaign->id)
            ->when($filters['search'] ?? null, fn (Builder $q, $term) => $q->whereHas('student', fn (Builder $s) => $s->where('name', 'like', '%'.trim($term).'%')->orWhere('pseudocode', 'like', '%'.trim($term).'%')))
            ->when($filters['date_from'] ?? null, fn (Builder $q, $date) => $q->whereDate('registered_at', '>=', $date))
            ->when($filters['date_to'] ?? null, fn (Builder $q, $date) => $q->whereDate('registered_at', '<=', $date));
        $rowMap = fn ($attribution) => ['student_name' => $attribution->student?->name ?? 'Account unavailable', 'student_id' => $attribution->student_id,
            'pseudocode' => $attribution->student?->pseudocode, 'registered_at' => $attribution->registered_at, 'status' => $attribution->student?->is_active ? 'Active' : 'Inactive',
            'campaign_name' => $campaign->name, 'category' => $attribution->campaign_category, 'source' => $attribution->campaign_source];
        if (($filters['format'] ?? null) === 'xlsx') return app(ReportXlsxExporter::class)->download('campaign-registrations.xlsx', 'Campaign Registrations', [
            ['key' => 'student_name', 'label' => 'Student'], ['key' => 'student_id', 'label' => 'Student ID', 'type' => 'number'], ['key' => 'pseudocode', 'label' => 'Student identifier'],
            ['key' => 'registered_at', 'label' => 'Registration date', 'type' => 'date'], ['key' => 'status', 'label' => 'Registration status'], ['key' => 'campaign_name', 'label' => 'Campaign'],
            ['key' => 'category', 'label' => 'Category'], ['key' => 'source', 'label' => 'Source'],
        ], $query->orderByDesc('registered_at')->get()->map($rowMap), ['Campaign' => $campaign->name, 'From' => $filters['date_from'] ?? 'All', 'To' => $filters['date_to'] ?? 'All']);
        if (($filters['format'] ?? null) === 'csv') return $this->csv('campaign-registrations.csv', ['Student','Student ID','Student identifier','Registration date','Registration status','Campaign','Category','Source'], $query->orderByDesc('registered_at')->get()->map($rowMap)->map(fn ($row) => [$row['student_name'],$row['student_id'],$row['pseudocode'],$row['registered_at']?->toIso8601String(),$row['status'],$row['campaign_name'],$row['category'],$row['source']]));
        $page = $query->orderByDesc('registered_at')->paginate((int) ($filters['per_page'] ?? 25))->withQueryString();
        return response()->json(['registrations' => $page->through($rowMap)]);
    }

    private function campaignQuery(User $actor): Builder
    {
        return PromotionalCampaign::query()->when(! in_array($actor->role, ['admin', 'super_admin'], true), fn (Builder $q) => $q->where('owner_user_id', $actor->id));
    }

    private function authorizeCampaign(User $actor, PromotionalCampaign $campaign): void
    {
        abort_unless(in_array($actor->role, ['admin', 'super_admin'], true) || (bool) $actor->promotion_access && $campaign->owner_user_id === $actor->id, 404);
    }

    private function campaignRow(PromotionalCampaign $campaign, Request $request): array
    {
        return ['id' => $campaign->id, 'owner_user_id' => $campaign->owner_user_id, 'owner_name' => $campaign->owner?->name,
            'name' => $campaign->name, 'category' => $campaign->category, 'source' => $campaign->source, 'description' => $campaign->description,
            'referral_code' => $campaign->referral_code, 'referral_url' => url('/register?campaign='.rawurlencode($campaign->referral_code)),
            'short_url' => app(\App\Services\ReferralShortLinkService::class)->forCampaign($campaign),
            'is_active' => (bool) $campaign->is_active, 'registration_count' => (int) ($campaign->attributions_count ?? $campaign->attributions()->count()),
            'created_at' => $campaign->created_at, 'can_manage' => in_array($request->user()->role, ['admin', 'super_admin'], true) || $campaign->owner_user_id === $request->user()->id];
    }

    private function csv(string $filename, array $headers, iterable $rows)
    {
        return response()->streamDownload(function () use ($headers, $rows): void {
            $stream = fopen('php://output', 'w');
            fputcsv($stream, $headers);
            foreach ($rows as $row) fputcsv($stream, $row);
            fclose($stream);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
