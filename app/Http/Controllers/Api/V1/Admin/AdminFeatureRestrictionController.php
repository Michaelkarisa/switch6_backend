<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\FeatureRestriction;
use App\Models\User;
use App\Services\ApiResponseService as Api;
use App\Services\FeatureRestrictionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Switch platform features off to stop misuse: for all broadcasters, one, or those who meet a criterion. */
class AdminFeatureRestrictionController extends Controller
{
    public function __construct(private FeatureRestrictionService $restrictions) {}

    /** GET /v1/admin/restrictions/options — what can be switched off and what criteria exist. */
    public function options(): JsonResponse
    {
        return Api::success([
            'features'  => collect(FeatureRestrictionService::FEATURES)->map(fn ($f, $k) => ['key' => $k] + $f)->values(),
            'platforms' => collect(FeatureRestrictionService::PLATFORMS)->map(fn ($label, $k) => ['key' => $k, 'label' => $label])->values(),
            'scopes'    => FeatureRestrictionService::SCOPES,
        ], 'Options fetched successfully');
    }

    /** GET /v1/admin/restrictions?status=active|lifted */
    public function index(Request $request): JsonResponse
    {
        $lifted = $request->query('status') === 'lifted';

        $page = FeatureRestriction::with(['user:id,name,email', 'creator:id,name', 'lifter:id,name'])
            ->where('is_active', ! $lifted)
            ->latest($lifted ? 'lifted_at' : 'created_at')
            ->paginate((int) $request->query('per_page', 15));

        $page->getCollection()->transform(fn (FeatureRestriction $r) => [
            'id' => $r->id, 'feature' => $r->feature, 'feature_label' => FeatureRestrictionService::FEATURES[$r->feature]['label'] ?? $r->feature,
            'group' => FeatureRestrictionService::FEATURES[$r->feature]['group'] ?? null,
            'scope' => $r->scope, 'user' => $r->user ? ['id' => $r->user->id, 'name' => $r->user->name, 'email' => $r->user->email] : null,
            // The first few names of a hand-picked group, so the list says who they are.
            'selected' => $r->scope === 'selected' ? User::whereIn('id', array_slice((array) ($r->criteria['user_ids'] ?? []), 0, 3))->pluck('name')->all() : [],
            'pilot' => $this->restrictions->pilotStats($r),
            'criteria' => $r->criteria, 'reason' => $r->reason, 'is_active' => $r->is_active,
            'created_by' => $r->creator?->name, 'created_at' => optional($r->created_at)->toIso8601String(),
            'lifted_by' => $r->lifter?->name, 'lifted_at' => optional($r->lifted_at)->toIso8601String(), 'lift_note' => $r->lift_note,
        ]);

        return Api::paginated($page, 'Restrictions fetched successfully');
    }

    /** POST /v1/admin/restrictions/preview — how many broadcasters (and how much money) this would touch. */
    public function preview(Request $request): JsonResponse
    {
        $d = $this->validated($request, withReason: false);

        return Api::success($this->restrictions->preview($d['feature'], $d['scope'], $d['user_id'] ?? null, (array) ($d['criteria'] ?? [])), 'Preview ready');
    }

    /** POST /v1/admin/restrictions */
    public function store(Request $request): JsonResponse
    {
        $r = $this->restrictions->create($this->validated($request), $request->user(), $request);

        return Api::created(['id' => $r->id], 'Feature switched off');
    }

    /** POST /v1/admin/restrictions/{restriction}/lift  { note } */
    public function lift(Request $request, FeatureRestriction $restriction): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']]);
        $this->restrictions->lift($restriction, $request->user(), $data['note'], $request);

        return Api::success(['id' => $restriction->id], 'Feature switched back on');
    }

    private function validated(Request $request, bool $withReason = true): array
    {
        return $request->validate([
            'feature'                => ['required', Rule::in(array_keys(FeatureRestrictionService::FEATURES))],
            'scope'                  => ['required', Rule::in(FeatureRestrictionService::SCOPES)],
            'user_id'                => ['required_if:scope,broadcaster', 'nullable', 'uuid', Rule::exists('users', 'id')->where('role', 'broadcaster')],
            'criteria'               => ['required_if:scope,criteria,selected,sample', 'nullable', 'array'],
            'criteria.streams_to'    => ['required_if:scope,criteria', 'array', 'min:1'],
            'criteria.streams_to.*'  => [Rule::in(array_keys(FeatureRestrictionService::PLATFORMS))],
            // A hand-picked group (up to 200) and an A/B split by percentage: both for piloting.
            'criteria.user_ids'      => ['required_if:scope,selected', 'array', 'min:1', 'max:200'],
            'criteria.user_ids.*'    => ['uuid', Rule::exists('users', 'id')->where('role', 'broadcaster')],
            'criteria.percent'       => ['required_if:scope,sample', 'integer', 'min:1', 'max:99'],
            'criteria.group'         => ['nullable', Rule::in(['A', 'B'])],
            'reason'                 => [$withReason ? 'required' : 'nullable', 'string', 'min:10', 'max:500'],
        ]);
    }
}
