<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Application\Money\CurrencyMinorUnits;
use App\Enums\CampaignStatus;
use App\Features\Admin\Support\CurrencyCatalog;
use App\Models\Admin;
use App\Models\App as StoreApp;
use App\Models\AppReviewCampaign;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\ModerationDecision;
use App\Models\Region;
use App\Models\ReviewQuestion;
use App\Models\ReviewSubmission;
use App\Models\ReviewTemplateVersion;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Features\Admin\Support\AdminPermissions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Standalone review-campaign workspace, replacing the generic
 * `/admin/modules/review-campaigns` CRUD screen.
 *
 * The index is a card grid where each campaign opens a comprehensive report in a
 * jQuery/AJAX dialog, and every review inside that report opens its own detail
 * dialog. Create and edit are real pages (not dialogs) that load the app, the
 * owner, the published questionnaire version, the system currencies and the
 * supported countries instead of asking an administrator for raw ids.
 */
final class ReviewCampaignAdminController
{
    /** Content staff run the review programme; moderators and finance never did. */
    private const AREA = 'review-campaigns';

    private const PER_PAGE = [12, 24, 48];

    /** Statuses the form may set. The rest are written by the domain actions. */
    private const EDITABLE_STATUSES = [
        'draft' => 'Draft',
        'active' => 'Active',
        'paused' => 'Paused',
        'ended' => 'Ended',
        'archived' => 'Archived',
    ];

    /** Statuses the availability switch can flip between. */
    private const TOGGLEABLE = ['draft', 'active', 'paused'];

    private const REPORTS_PER_PAGE = 50;

    public function index(): View
    {
        $this->authorizeAccess();

        return view('admin.review-campaigns.index', [
            'title' => 'Review campaigns',
            'admin' => Auth::guard('admin')->user(),
            'apps' => $this->appOptions(),
            'statuses' => $this->statusOptions(),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $filters = $this->filters($request);
        $query = AppReviewCampaign::query()
            ->with([
                'app:id,name,store,developer,app_icon,status',
                'owner:id,full_name,username,email',
                'reviewTemplateVersion:id,review_template_id,version,status',
                'reviewTemplateVersion.template:id,name',
            ])
            ->withCount([
                'tasks',
                'tasks as reserved_tasks_count' => fn ($q) => $q->whereIn('status', ['reserved', 'assigned', 'in_progress']),
                'tasks as submissions_count' => fn ($q) => $q->whereHas('submission'),
            ]);

        if ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }
        if ($filters['currency'] !== '') {
            $query->whereRaw('UPPER(currency) = ?', [$filters['currency']]);
        }
        if ($filters['app_id'] !== null) {
            $query->where('app_id', $filters['app_id']);
        }
        if ($filters['q'] !== '') {
            $term = '%'.$filters['q'].'%';
            $query->where(function ($nested) use ($term): void {
                $nested->where('campaign_key', 'like', $term)
                    ->orWhere('location', 'like', $term)
                    ->orWhere('currency', 'like', $term)
                    ->orWhereHas('app', fn ($app) => $app->where('name', 'like', $term)->orWhere('developer', 'like', $term))
                    ->orWhereHas('owner', fn ($owner) => $owner->where('full_name', 'like', $term)->orWhere('username', 'like', $term));
            });
        }

        match ($filters['sort']) {
            'oldest' => $query->orderBy('created_at')->orderBy('id'),
            'app' => $query->orderBy(
                StoreApp::query()->select('name')->whereColumn('apps.id', 'app_review_campaigns.app_id'),
            )->orderByDesc('id'),
            'budget' => $query->orderByDesc('paid_amount_minor'),
            'reward' => $query->orderByDesc('review_reward_minor'),
            'slots' => $query->orderByDesc('completed_reviews'),
            default => $query->orderByDesc('created_at')->orderByDesc('id'),
        };

        $perPage = $filters['per_page'];
        $total = (clone $query)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $filters['page']), $lastPage);

        $campaigns = $query->forPage($page, $perPage)->get();
        $rows = $campaigns->map(fn (AppReviewCampaign $campaign): array => $this->row($campaign))->values()->all();

        $from = $rows === [] ? null : (($page - 1) * $perPage) + 1;

        return response()->json([
            'rows' => $rows,
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
                'from' => $from,
                'to' => $rows === [] ? null : $from + count($rows) - 1,
            ],
            'stats' => $this->stats(),
            'status_counts' => $this->statusCounts(),
            'filters' => [
                'q' => $filters['q'],
                'status' => $filters['status'],
                'currency' => $filters['currency'],
                'app_id' => $filters['app_id'],
                'sort' => $filters['sort'],
                'per_page' => $perPage,
            ],
            'currencies' => CurrencyCatalog::options(),
            'apps' => $this->appOptions(),
            'statuses' => $this->statusOptions(),
        ]);
    }

    // -----------------------------------------------------------------------
    // Create / edit pages
    // -----------------------------------------------------------------------

    public function create(): View
    {
        $this->authorizeAccess();

        return view('admin.review-campaigns.form', [
            'title' => 'New review campaign',
            'admin' => Auth::guard('admin')->user(),
            'campaign' => null,
            'form' => $this->formOptions(),
            'defaults' => [
                'status' => CampaignStatus::Draft->value,
                'currency' => 'USD',
                'paid_amount' => 0,
                'review_reward' => 0,
                'maximum_review' => 0,
            ],
        ]);
    }

    public function edit(int $campaign): View
    {
        $this->authorizeAccess();

        $record = AppReviewCampaign::query()
            ->with([
                'app:id,name,store,developer,app_icon,currency',
                'owner:id,full_name,username,email',
                'reviewTemplateVersion:id,review_template_id,version,status',
                'reviewTemplateVersion.template:id,name',
            ])
            ->findOrFail($campaign);

        $app = $record->app;
        $selectedApp = $app ? [
            'id' => (int) $app->id,
            'name' => (string) $app->name,
            'developer' => (string) $app->developer,
            'store' => (string) $app->store,
            'icon' => (string) ($app->app_icon ?? ''),
        ] : null;

        $owner = $record->owner;
        $selectedOwner = $owner ? [
            'id' => (int) $owner->id,
            'name' => (string) ($owner->full_name ?: $owner->username),
            'username' => (string) $owner->username,
            'email' => (string) $owner->email,
        ] : null;

        return view('admin.review-campaigns.form', [
            'title' => 'Edit '.($app?->name ? $app->name.' campaign' : 'review campaign'),
            'admin' => Auth::guard('admin')->user(),
            'campaign' => $record,
            'form' => $this->formOptions(),
            'selected' => [
                'app' => $selectedApp,
                'owner' => $selectedOwner,
            ],
            'defaults' => [
                'status' => $record->status?->value ?? 'draft',
                'currency' => strtoupper((string) $record->currency),
                'paid_amount' => CurrencyMinorUnits::fromMinor((int) $record->paid_amount_minor, strtoupper((string) $record->currency)),
                'review_reward' => CurrencyMinorUnits::fromMinor((int) $record->review_reward_minor, strtoupper((string) $record->currency)),
                'maximum_review' => (int) ($record->maximum_review ?? 0),
                'review_template_version_id' => $record->review_template_version_id,
                'location' => (string) ($record->location ?? ''),
                'starts_at' => $record->starts_at?->format('Y-m-d\TH:i'),
                'ends_at' => $record->ends_at?->format('Y-m-d\TH:i'),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $data = $this->validated($request);

        $campaign = DB::transaction(function () use ($data): AppReviewCampaign {
            $campaign = AppReviewCampaign::query()->create([
                ...$data,
                'campaign_key' => 'admin-review-'.Str::lower(Str::random(20)),
            ]);
            $this->syncAppListing($campaign);
            $this->audit('app_review_campaign.created', (int) $campaign->id, null, $campaign->only([
                'campaign_key', 'app_id', 'owner_id', 'paid_amount_minor', 'currency', 'location',
                'review_reward_minor', 'maximum_review', 'status', 'review_template_version_id',
            ]));

            return $campaign;
        });

        Cache::forget('api:spotlight:v2');

        return response()->json([
            'message' => ($campaign->app?->name ?? 'The campaign').' review campaign created.',
            'redirect' => route('admin.review-campaigns.index'),
            'record' => $this->row($campaign->loadMissing(['app:id,name,store,developer,app_icon', 'owner:id,full_name,username,email'])),
        ], 201);
    }

    public function update(Request $request, int $campaign): JsonResponse
    {
        $this->authorizeAccess();

        $record = AppReviewCampaign::query()->findOrFail($campaign);
        $data = $this->validated($request, $record);

        if ($record->completed_reviews + $record->reserved_reviews > 0
            && ($data['currency'] !== strtoupper((string) $record->currency)
                || $data['review_reward_minor'] !== (int) $record->review_reward_minor)) {
            throw ValidationException::withMessages([
                'review_reward' => 'The currency and reward cannot change after review slots have been claimed.',
            ]);
        }

        if ($data['maximum_review'] < $record->completed_reviews + $record->reserved_reviews) {
            throw ValidationException::withMessages([
                'maximum_review' => 'The maximum cannot be lower than the '.($record->completed_reviews + $record->reserved_reviews).' slots already claimed.',
            ]);
        }

        DB::transaction(function () use ($record, $data): void {
            $before = $record->only(array_keys($data));
            $record->fill($data)->save();
            $this->syncAppListing($record);
            $this->audit('app_review_campaign.updated', (int) $record->id, $before, $record->only(array_keys($data)));
        });

        Cache::forget('api:spotlight:v2');

        return response()->json([
            'message' => ($record->app?->name ?? 'The campaign').' review campaign updated.',
            'redirect' => route('admin.review-campaigns.index'),
            'record' => $this->row($record->refresh()->loadMissing(['app:id,name,store,developer,app_icon', 'owner:id,full_name,username,email'])),
        ]);
    }

    public function toggle(int $campaign): JsonResponse
    {
        $this->authorizeAccess();

        $record = AppReviewCampaign::query()->with('app:id,name')->findOrFail($campaign);
        $current = $record->status?->value ?? 'draft';

        if (! in_array($current, self::TOGGLEABLE, true)) {
            return response()->json([
                'message' => 'Only draft, active or paused campaigns can be switched. This one is '.str_replace('_', ' ', $current).'.',
            ], 422);
        }

        if ($current === 'active') {
            DB::transaction(function () use ($record): void {
                $record->status = CampaignStatus::Paused;
                $record->save();
                $this->audit('app_review_campaign.toggled', (int) $record->id, ['status' => 'active'], ['status' => 'paused']);
            });

            return response()->json([
                'message' => ($record->app?->name ?? 'The campaign').' is paused — reviewers can no longer claim it.',
                'record' => $this->row($record->refresh()),
            ]);
        }

        $problem = $this->activationProblem($record);
        if ($problem !== null) {
            return response()->json(['message' => $problem], 422);
        }

        DB::transaction(function () use ($record, $current): void {
            $record->status = CampaignStatus::Active;
            $record->save();
            $this->audit('app_review_campaign.toggled', (int) $record->id, ['status' => $current], ['status' => 'active']);
        });

        return response()->json([
            'message' => ($record->app?->name ?? 'The campaign').' is live — reviewers can claim it again.',
            'record' => $this->row($record->refresh()),
        ]);
    }

    // -----------------------------------------------------------------------
    // Report dialogs (HTML fragments for jQuery/AJAX)
    // -----------------------------------------------------------------------

    public function report(int $campaign): View
    {
        $this->authorizeAccess();

        $record = AppReviewCampaign::query()
            ->with([
                'app:id,name,store,developer,app_icon,category,rating',
                'owner:id,full_name,username,email',
                'reviewTemplateVersion:id,review_template_id,version,status',
                'reviewTemplateVersion.template:id,name',
            ])
            ->findOrFail($campaign);

        $submissions = ReviewSubmission::query()
            ->with([
                'reviewer:id,full_name,username,email',
                'task:id,app_review_campaign_id,status,reserved_reward_minor,reward_currency,claimed_at,completed_at',
                'moderationDecisions',
                'riskSignals',
            ])
            ->whereHas('task', fn ($query) => $query->where('app_review_campaign_id', $record->id))
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->limit(self::REPORTS_PER_PAGE)
            ->get();

        $decisions = ModerationDecision::query()
            ->with('adminModerator:id,full_name')
            ->whereIn('review_submission_id', $submissions->pluck('id'))
            ->get()
            ->keyBy('review_submission_id');

        return view('admin.review-campaigns.partials.report', [
            'campaign' => $record,
            'report' => $this->reportPayload($record, $submissions),
            'reviews' => $submissions->map(fn (ReviewSubmission $submission): array => $this->reviewRow(
                $submission,
                $decisions->get($submission->id),
            ))->values()->all(),
            'truncated' => $submissions->count() >= self::REPORTS_PER_PAGE,
        ]);
    }

    public function review(int $campaign, int $submission): View
    {
        $this->authorizeAccess();

        $record = AppReviewCampaign::query()->with('app:id,name')->findOrFail($campaign);

        $review = ReviewSubmission::query()
            ->with([
                'reviewer:id,full_name,username,email,country_code',
                'task:id,app_review_campaign_id,status,reserved_reward_minor,reward_currency,claimed_at,expires_at,completed_at',
                'templateVersion.template:id,name',
                'templateVersion.questions',
                'answers.question',
                'moderationDecisions.adminModerator:id,full_name',
                'riskSignals',
            ])
            ->whereHas('task', fn ($query) => $query->where('app_review_campaign_id', $record->id))
            ->findOrFail($submission);

        $answers = $review->answers->keyBy('review_question_id');
        $questions = $review->templateVersion?->questions ?? collect();

        $steps = [];
        foreach ($questions as $question) {
            $stepName = (string) ($question->pivot->step_name ?? $question->step_name ?? 'Questions');
            $stepOrder = (int) ($question->pivot->step_order ?? $question->step_order ?? 0);
            $steps[$stepOrder.'|'.$stepName][] = $this->answerPayload($question, $answers->get($question->id));
        }

        return view('admin.review-campaigns.partials.review', [
            'campaign' => $record,
            'review' => $this->reviewRow($review, $review->moderationDecisions->first()),
            'reviewer' => $review->reviewer,
            'steps' => array_map(
                static fn (array $answers, string $key): array => [
                    'name' => explode('|', $key, 2)[1] ?? 'Questions',
                    'answers' => $answers,
                ],
                $steps,
                array_keys($steps),
            ),
            'decision' => $review->moderationDecisions->first(),
            'riskSignals' => $review->riskSignals,
        ]);
    }

    // -----------------------------------------------------------------------
    // Lookups for the create/edit pickers
    // -----------------------------------------------------------------------

    public function lookupApps(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $term = trim((string) $request->query('q', ''));
        $query = StoreApp::query()
            ->where('status', 'active')
            ->orderBy('name')
            ->limit(20);

        if ($term !== '') {
            $like = '%'.$term.'%';
            $query->where(function ($nested) use ($like): void {
                $nested->where('name', 'like', $like)
                    ->orWhere('developer', 'like', $like)
                    ->orWhere('short_code', 'like', $like)
                    ->orWhere('store', 'like', $like);
            });
        }

        return response()->json([
            'apps' => $query->get(['id', 'name', 'developer', 'store', 'app_icon', 'currency', 'status'])
                ->map(static fn (StoreApp $app): array => [
                    'id' => (int) $app->id,
                    'name' => (string) $app->name,
                    'developer' => (string) $app->developer,
                    'store' => (string) $app->store,
                    'icon' => (string) ($app->app_icon ?? ''),
                    'currency' => strtoupper((string) ($app->currency ?? '')),
                ])->values()->all(),
            'term' => $term,
            'message' => $term === ''
                ? 'Showing the available app listings.'
                : 'Results for “'.$term.'”.',
        ]);
    }

    public function lookupOwners(Request $request): JsonResponse
    {
        $this->authorizeAccess();

        $term = trim((string) $request->query('q', ''));

        if ($term === '') {
            return response()->json([
                'users' => [],
                'term' => '',
                'message' => 'Type a name, username or email, then press Search. Owners are only looked up on demand.',
            ]);
        }

        $like = '%'.$term.'%';
        $users = User::query()
            ->where(function ($nested) use ($like): void {
                $nested->where('full_name', 'like', $like)
                    ->orWhere('username', 'like', $like)
                    ->orWhere('email', 'like', $like);
            })
            ->orderBy('full_name')
            ->limit(20)
            ->get(['id', 'full_name', 'username', 'email', 'country_code', 'status']);

        return response()->json([
            'users' => $users->map(static fn (User $user): array => [
                'id' => (int) $user->id,
                'name' => (string) ($user->full_name ?: $user->username),
                'username' => (string) $user->username,
                'email' => (string) $user->email,
                'country' => (string) ($user->country_code ?? ''),
                'status' => $user->status?->value ?? '',
            ])->values()->all(),
            'term' => $term,
            'message' => $users->isEmpty()
                ? 'No registered user matches “'.$term.'”.'
                : $users->count().' registered user(s) match “'.$term.'”.',
        ]);
    }

    // -----------------------------------------------------------------------
    // Validation, payloads, helpers
    // -----------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?AppReviewCampaign $campaign = null): array
    {
        // The picker posts upper-case ISO codes; normalise anything else that
        // reaches the endpoint (scripts, the API habit of lower-case codes).
        if (is_string($request->input('currency'))) {
            $request->merge(['currency' => strtoupper(trim((string) $request->input('currency')))]);
        }

        $codes = CurrencyCatalog::codes();

        $data = $request->validate([
            'app_id' => ['required', 'integer', 'exists:apps,id'],
            'owner_id' => ['nullable', 'integer', 'exists:users,id'],
            'review_template_version_id' => ['nullable', 'integer', 'exists:review_template_versions,id'],
            'currency' => ['required', 'string', 'size:3', 'in:'.implode(',', $codes)],
            'location' => ['nullable', 'string', 'max:32'],
            'paid_amount' => ['required', 'numeric', 'min:0.01', 'max:100000000'],
            'review_reward' => ['required', 'numeric', 'min:0.01', 'max:100000000'],
            'maximum_review' => ['required', 'integer', 'min:1', 'max:1000000'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'status' => ['required', 'string', 'in:'.implode(',', $this->allowedStatuses($campaign))],
        ]);

        $currency = strtoupper((string) $data['currency']);
        $location = $this->normalizeLocation($data['location'] ?? null);

        if ($location === false) {
            throw ValidationException::withMessages([
                'location' => 'Choose a supported country, a region, or Global.',
            ]);
        }

        if (! empty($data['review_template_version_id'])
            && ! ReviewTemplateVersion::query()->whereKey($data['review_template_version_id'])->where('status', 'published')->exists()) {
            throw ValidationException::withMessages([
                'review_template_version_id' => 'Choose a published questionnaire version.',
            ]);
        }

        $paidMinor = CurrencyMinorUnits::toMinor((float) $data['paid_amount'], $currency);
        $rewardMinor = CurrencyMinorUnits::toMinor((float) $data['review_reward'], $currency);
        $maximum = (int) $data['maximum_review'];

        if ($paidMinor < $rewardMinor * $maximum) {
            throw ValidationException::withMessages([
                'paid_amount' => 'The budget must cover '.$maximum.' reviews at '.$this->money($rewardMinor, $currency).'.',
            ]);
        }

        $payload = [
            'app_id' => (int) $data['app_id'],
            'owner_id' => $data['owner_id'] ?? null,
            'review_template_version_id' => $data['review_template_version_id'] ?? null,
            'currency' => $currency,
            'location' => $location,
            'paid_amount_minor' => $paidMinor,
            'review_reward_minor' => $rewardMinor,
            'maximum_review' => $maximum,
            'starts_at' => $data['starts_at'] ?? null,
            'ends_at' => $data['ends_at'] ?? null,
            'status' => (string) $data['status'],
        ];

        if ($campaign === null) {
            $payload['campaign_key'] = 'admin-review-'.Str::lower(Str::random(20));
        }

        return $payload;
    }

    /**
     * The form's status list plus whatever the record already is, so editing a
     * campaign the domain parked in another status never fails validation.
     *
     * @return array<int, string>
     */
    private function allowedStatuses(?AppReviewCampaign $campaign): array
    {
        $statuses = array_keys(self::EDITABLE_STATUSES);
        $current = $campaign?->status?->value;

        if ($current !== null && ! in_array($current, $statuses, true)) {
            $statuses[] = $current;
        }

        return $statuses;
    }

    /**
     * null = global, a country code, a region code, or false when unsupported.
     */
    private function normalizeLocation(?string $location): string|null|bool
    {
        $location = trim((string) $location);

        if ($location === '' || strtoupper($location) === 'GLOBAL') {
            return null;
        }

        $countryCode = strtoupper($location);
        if (Country::query()->where('code', $countryCode)->exists()) {
            return $countryCode;
        }

        if (Region::query()->where('code', $location)->exists()) {
            return $location;
        }

        return false;
    }

    /**
     * Keep the app listing's denormalised campaign fields in step, exactly as
     * the API's create/update do — the storefront reads them.
     */
    private function syncAppListing(AppReviewCampaign $campaign): void
    {
        $currency = strtoupper((string) $campaign->currency);

        StoreApp::query()->whereKey($campaign->app_id)->update([
            'paid_amount' => CurrencyMinorUnits::fromMinor((int) $campaign->paid_amount_minor, $currency),
            'location' => $campaign->location,
            'currency' => $currency,
            'review_reward' => CurrencyMinorUnits::fromMinor((int) $campaign->review_reward_minor, $currency),
            'maximum_review' => $campaign->maximum_review,
        ]);
    }

    private function activationProblem(AppReviewCampaign $campaign): ?string
    {
        if ($campaign->ends_at && $campaign->ends_at->isPast()) {
            return 'The end date has already passed. Move it forward before making this campaign live.';
        }

        if ($campaign->maximum_review !== null
            && $campaign->completed_reviews + $campaign->reserved_reviews >= $campaign->maximum_review) {
            return 'Every review slot has been claimed. Raise the maximum before making this campaign live.';
        }

        $claimed = $campaign->completed_reviews + $campaign->reserved_reviews;
        if (($claimed + 1) * (int) $campaign->review_reward_minor > (int) $campaign->paid_amount_minor) {
            return 'The budget cannot cover another review. Top it up before making this campaign live.';
        }

        if (! $campaign->review_template_version_id
            && ! ReviewTemplateVersion::query()->where('status', 'published')->exists()) {
            return 'Publish a questionnaire version first — reviewers need questions to answer.';
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(AppReviewCampaign $campaign): array
    {
        $currency = strtoupper((string) $campaign->currency);
        $status = $campaign->status?->value ?? 'draft';
        $maximum = $campaign->maximum_review !== null ? (int) $campaign->maximum_review : null;
        $completed = (int) $campaign->completed_reviews;
        $reserved = (int) $campaign->reserved_reviews;
        $claimed = $completed + $reserved;

        $progress = $maximum && $maximum > 0 ? min(100, (int) round(($claimed / $maximum) * 100)) : 0;

        $app = $campaign->app;
        $owner = $campaign->owner;
        $version = $campaign->reviewTemplateVersion;

        return [
            'id' => (int) $campaign->id,
            'campaign_key' => (string) $campaign->campaign_key,
            'app_id' => (int) $campaign->app_id,
            'app_name' => (string) ($app?->name ?? 'Removed app'),
            'app_icon' => (string) ($app?->app_icon ?? ''),
            'app_store' => (string) ($app?->store ?? ''),
            'developer' => (string) ($app?->developer ?? ''),
            'owner' => $owner ? [
                'id' => (int) $owner->id,
                'name' => (string) ($owner->full_name ?: $owner->username),
                'username' => (string) $owner->username,
            ] : null,
            'template' => $version ? [
                'id' => (int) $version->id,
                'name' => (string) ($version->template?->name ?? 'Questionnaire'),
                'version' => (int) $version->version,
                'label' => ($version->template?->name ?? 'Questionnaire').' · v'.$version->version,
            ] : null,
            'status' => $status,
            'status_label' => Str::headline($status),
            'status_tone' => $this->statusTone($status),
            'live' => $status === 'active',
            'currency' => $currency,
            'currency_precision' => CurrencyMinorUnits::precision($currency),
            'budget_minor' => (int) $campaign->paid_amount_minor,
            'budget' => $this->money((int) $campaign->paid_amount_minor, $currency),
            'reward_minor' => (int) $campaign->review_reward_minor,
            'reward' => $this->money((int) $campaign->review_reward_minor, $currency),
            'maximum_review' => $maximum,
            'completed_reviews' => $completed,
            'reserved_reviews' => $reserved,
            'slots_left' => $maximum === null ? null : max(0, $maximum - $claimed),
            'progress_pct' => $progress,
            'progress_label' => $maximum === null ? $completed.' completed · unlimited' : $claimed.' / '.$maximum.' claimed',
            'spent_minor' => $completed * (int) $campaign->review_reward_minor,
            'spent' => $this->money($completed * (int) $campaign->review_reward_minor, $currency),
            'location' => $campaign->location,
            'location_label' => $this->locationLabel($campaign->location),
            'starts_at' => $campaign->starts_at?->format('d M Y H:i'),
            'ends_at' => $campaign->ends_at?->format('d M Y H:i'),
            'schedule_label' => $this->scheduleLabel($campaign),
            'tasks_count' => (int) ($campaign->tasks_count ?? 0),
            'reviews_count' => (int) ($campaign->submissions_count ?? 0),
            'can_toggle' => in_array($status, self::TOGGLEABLE, true),
            'can_edit' => ! in_array($status, ['archived'], true),
            'updated_at' => $campaign->updated_at?->format('d M Y H:i'),
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ReviewSubmission>  $submissions
     * @return array<string, mixed>
     */
    private function reportPayload(AppReviewCampaign $campaign, $submissions): array
    {
        $currency = strtoupper((string) $campaign->currency);
        $reward = (int) $campaign->review_reward_minor;
        $completed = (int) $campaign->completed_reviews;
        $reserved = (int) $campaign->reserved_reviews;
        $maximum = $campaign->maximum_review !== null ? (int) $campaign->maximum_review : null;
        $claimed = $completed + $reserved;

        $counts = [
            'total' => $submissions->count(),
            'approved' => 0,
            'rejected' => 0,
            'pending' => 0,
            'needs_information' => 0,
        ];
        $durations = [];
        $attentionFlags = 0;

        foreach ($submissions as $submission) {
            $status = $submission->status?->value ?? (string) $submission->status;
            if ($status === 'approved') {
                $counts['approved']++;
            } elseif ($status === 'rejected') {
                $counts['rejected']++;
            } elseif ($status === 'needs_information') {
                $counts['needs_information']++;
            } else {
                $counts['pending']++;
            }

            if ($submission->duration_seconds !== null) {
                $durations[] = (int) $submission->duration_seconds;
            }

            if ($submission->riskSignals->isNotEmpty()) {
                $attentionFlags++;
            }
        }

        $decided = $counts['approved'] + $counts['rejected'];

        return [
            'currency' => $currency,
            'budget_minor' => (int) $campaign->paid_amount_minor,
            'budget' => $this->money((int) $campaign->paid_amount_minor, $currency),
            'reward' => $this->money($reward, $currency),
            'spent_minor' => $completed * $reward,
            'spent' => $this->money($completed * $reward, $currency),
            'reserved_minor' => $reserved * $reward,
            'reserved' => $this->money($reserved * $reward, $currency),
            'remaining_minor' => max(0, (int) $campaign->paid_amount_minor - ($completed * $reward)),
            'remaining' => $this->money(max(0, (int) $campaign->paid_amount_minor - ($completed * $reward)), $currency),
            'maximum' => $maximum,
            'completed' => $completed,
            'reserved_reviews' => $reserved,
            'claimed' => $claimed,
            'slots_left' => $maximum === null ? null : max(0, $maximum - $claimed),
            'progress_pct' => $maximum && $maximum > 0 ? min(100, (int) round(($claimed / $maximum) * 100)) : 0,
            'submissions' => $counts,
            'approval_rate' => $decided > 0 ? (int) round(($counts['approved'] / $decided) * 100) : null,
            'avg_duration' => $durations === [] ? null : (int) round(array_sum($durations) / count($durations)),
            'attention_flags' => $attentionFlags,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function reviewRow(ReviewSubmission $submission, ?ModerationDecision $decision): array
    {
        $status = $submission->status?->value ?? (string) $submission->status;
        $task = $submission->task;
        $currency = strtoupper((string) ($task?->reward_currency ?: 'USD'));
        $rewardMinor = (int) ($task?->reserved_reward_minor ?? 0);

        $reviewer = $submission->reviewer;
        $name = trim((string) ($reviewer?->full_name ?? '')) ?: (string) ($reviewer?->username ?? 'Reviewer');

        return [
            'id' => (int) $submission->id,
            'reviewer' => $name,
            'username' => (string) ($reviewer?->username ?? ''),
            'email' => (string) ($reviewer?->email ?? ''),
            'initials' => $this->initials($name),
            'status' => $status,
            'status_label' => Str::headline($status),
            'status_tone' => match ($status) {
                'approved' => 'green',
                'rejected' => 'red',
                'needs_information' => 'gold',
                default => 'gold',
            },
            'submitted_at' => $submission->submitted_at?->format('d M Y H:i'),
            'decided_at' => $submission->decided_at?->format('d M Y H:i'),
            'duration' => $this->duration($submission->duration_seconds),
            'duration_seconds' => $submission->duration_seconds !== null ? (int) $submission->duration_seconds : null,
            'reward' => $this->money($rewardMinor, $currency),
            'reward_minor' => $rewardMinor,
            'reward_currency' => $currency,
            'task_status' => $task?->status?->value ?? null,
            'claimed_at' => $task?->claimed_at?->format('d M Y H:i'),
            'risk_signals' => $submission->riskSignals->count(),
            'risk_severity' => $submission->riskSignals->map(fn ($signal) => $signal->severity?->value ?? (string) $signal->severity)->unique()->values()->all(),
            'decision' => $decision ? [
                'decision' => (string) $decision->decision,
                'reason_code' => (string) ($decision->reason_code ?? ''),
                'reason' => (string) ($decision->reason ?? ''),
                'decided_at' => $decision->decided_at?->format('d M Y H:i'),
                'admin' => (string) ($decision->adminModerator?->full_name ?? ''),
            ] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function answerPayload(ReviewQuestion $question, $answer): array
    {
        $raw = $answer?->answer_value;
        $value = is_array($raw) && array_key_exists('value', $raw) ? $raw['value'] : $raw;

        $options = array_values(array_map(
            static fn ($option): string => is_array($option) ? (string) ($option['label'] ?? $option['value'] ?? '') : (string) $option,
            (array) ($question->options ?? []),
        ));

        $display = $this->displayAnswer($question, $value, $options);

        $risk = false;
        $riskIndexes = array_map('intval', (array) data_get($question->settings, 'risk_option_indexes', []));
        if ($riskIndexes !== []) {
            $chosen = $this->chosenIndexes($value, $options);
            $risk = array_intersect($chosen, $riskIndexes) !== [];
        }

        $attention = null;
        if ((bool) $question->is_attention_check) {
            $expected = $question->attention_check_answer;
            $expectedArray = is_array($expected) ? $expected : json_decode((string) $expected, true);
            $passed = $this->attentionPassed($value, $expectedArray);
            $attention = [
                'passed' => $passed,
                'expected' => is_array($expectedArray)
                    ? (string) ($expectedArray['phrase'] ?? json_encode($expectedArray, JSON_UNESCAPED_UNICODE))
                    : (string) ($expected ?? ''),
            ];
        }

        return [
            'prompt' => (string) $question->prompt,
            'hint' => (string) ($question->hint ?? ''),
            'type' => (string) ($question->type?->value ?? $question->type ?? ''),
            'type_label' => Str::headline((string) ($question->type?->value ?? $question->type ?? 'question')),
            'key' => (string) $question->question_key,
            'display' => $display,
            'empty' => $answer === null,
            'risk' => $risk,
            'attention' => $attention,
        ];
    }

    private function displayAnswer(ReviewQuestion $question, mixed $value, array $options): string
    {
        if ($value === null) {
            return 'No answer recorded';
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        if (is_array($value)) {
            if ($value === []) {
                return 'No answer recorded';
            }
            $parts = [];
            foreach ($value as $item) {
                $parts[] = is_scalar($item) ? (string) $item : json_encode($item, JSON_UNESCAPED_UNICODE);
            }

            return implode(', ', $parts);
        }

        if (is_numeric($value) && $options !== []) {
            // Some questionnaires store the option index instead of its label.
            $index = (int) $value;
            if ((string) $index === (string) $value && $index >= 0 && $index < count($options) && ! in_array((string) $value, $options, true)) {
                return $options[$index].' (option '.$index.')';
            }
        }

        $type = $question->type?->value ?? '';
        if ($type === 'rating') {
            $scale = (int) data_get($question->settings, 'scale', 5);

            return $value.' / '.$scale;
        }

        return trim((string) $value) !== '' ? (string) $value : 'No answer recorded';
    }

    /**
     * @return array<int, int>
     */
    private function chosenIndexes(mixed $value, array $options): array
    {
        $values = is_array($value) ? $value : [$value];
        $indexes = [];

        foreach ($values as $item) {
            if (is_numeric($item)) {
                $indexes[] = (int) $item;
                continue;
            }
            $position = array_search((string) $item, $options, true);
            if ($position !== false) {
                $indexes[] = (int) $position;
            }
        }

        return $indexes;
    }

    private function attentionPassed(mixed $value, mixed $expected): bool
    {
        if (is_array($expected) && ($expected['mode'] ?? null) === 'contains') {
            $phrase = (string) ($expected['phrase'] ?? '');
            $haystack = is_array($value) ? implode(' ', array_map('strval', $value)) : (string) $value;

            return $phrase !== '' && (($expected['case_sensitive'] ?? false) === true
                ? str_contains($haystack, $phrase)
                : str_contains(Str::lower($haystack), Str::lower($phrase)));
        }

        $normalise = static fn (mixed $input): string => Str::lower(trim(is_bool($input) ? ($input ? 'yes' : 'no') : (string) (is_array($input) ? json_encode($input) : $input)));

        return $normalise($value) === $normalise($expected);
    }

    /**
     * @return array<string, string>
     */
    private function statusOptions(): array
    {
        $options = [];
        foreach (CampaignStatus::cases() as $case) {
            $options[$case->value] = Str::headline($case->value);
        }

        return $options;
    }

    /**
     * @return array<string, int>
     */
    private function statusCounts(): array
    {
        $counts = ['all' => AppReviewCampaign::query()->count()];
        foreach (array_keys($this->statusOptions()) as $status) {
            $counts[$status] = AppReviewCampaign::query()->where('status', $status)->count();
        }

        return $counts;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function stats(): array
    {
        $all = AppReviewCampaign::query();
        $active = AppReviewCampaign::query()->where('status', CampaignStatus::Active->value);
        $completed = (int) AppReviewCampaign::query()->sum('completed_reviews');
        $maximum = (int) AppReviewCampaign::query()->whereNotNull('maximum_review')->sum('maximum_review');
        $reserved = (int) AppReviewCampaign::query()->sum('reserved_reviews');
        $pendingReviews = ReviewSubmission::query()
            ->whereHas('task.campaign')
            ->whereIn('status', ['submitted', 'pending_review', 'under_review'])
            ->count();

        $paid = [];
        foreach (AppReviewCampaign::query()->get(['completed_reviews', 'review_reward_minor', 'currency']) as $campaign) {
            if ((int) $campaign->completed_reviews === 0) {
                continue;
            }
            $currency = strtoupper((string) $campaign->currency);
            $paid[$currency] = ($paid[$currency] ?? 0) + ((int) $campaign->completed_reviews * (int) $campaign->review_reward_minor);
        }
        arsort($paid);
        $paidHint = [];
        foreach (array_slice($paid, 0, 2, true) as $currency => $minor) {
            $paidHint[] = $currency.' '.$this->money($minor, (string) $currency);
        }

        return [
            [
                'key' => 'campaigns',
                'label' => 'Campaigns',
                'value' => number_format((clone $all)->count()),
                'hint' => (clone $all)->where('status', 'draft')->count().' in draft',
                'icon' => '◈',
            ],
            [
                'key' => 'live',
                'label' => 'Live campaigns',
                'value' => number_format((clone $active)->count()),
                'hint' => (clone $all)->where('status', CampaignStatus::Paused->value)->count().' paused',
                'icon' => '▶',
            ],
            [
                'key' => 'slots',
                'label' => 'Slots filled',
                'value' => $maximum > 0 ? number_format($completed).' / '.number_format($maximum) : number_format($completed),
                'hint' => number_format($reserved).' reserved · '.number_format($pendingReviews).' awaiting moderation',
                'icon' => '✓',
            ],
            [
                'key' => 'paid',
                'label' => 'Rewards paid',
                'value' => $paidHint === [] ? '0.00' : $paidHint[0],
                'hint' => count($paidHint) > 1 ? $paidHint[1] : 'Approved reviews, all time',
                'icon' => '₦',
            ],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function formOptions(): array
    {
        $versions = ReviewTemplateVersion::query()
            ->with('template:id,name')
            ->withCount('questions')
            ->where('status', 'published')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get()
            ->map(static fn (ReviewTemplateVersion $version): array => [
                'id' => (int) $version->id,
                'label' => ($version->template?->name ?? 'Questionnaire').' · v'.$version->version
                    .' ('.$version->questions_count.' question'.($version->questions_count === 1 ? '' : 's').')'
                    .($version->published_at ? ' · '.$version->published_at->format('d M Y') : ''),
                'questions' => (int) $version->questions_count,
            ])->values()->all();

        $countries = Country::query()
            ->where('is_available', true)
            ->orderBy('name')
            ->get(['code', 'name', 'default_currency'])
            ->map(static fn (Country $country): array => [
                'value' => strtoupper((string) $country->code),
                'label' => $country->name.' ('.strtoupper((string) $country->code).')',
                'group' => 'Countries',
                'currency' => strtoupper((string) ($country->default_currency ?? '')),
            ])->values()->all();

        $regions = Region::query()
            ->where('is_available', true)
            ->orderBy('name')
            ->get(['code', 'name'])
            ->map(static fn (Region $region): array => [
                'value' => (string) $region->code,
                'label' => $region->name.' · region',
                'group' => 'Regions',
                'currency' => '',
            ])->values()->all();

        return [
            'templates' => $versions,
            'currencies' => CurrencyCatalog::options(),
            'locations' => array_merge($countries, $regions),
            'statuses' => self::EDITABLE_STATUSES,
            'apps' => $this->appOptions(),
        ];
    }

    /**
     * The available app listings (live apps), should the picker need a starting list.
     *
     * @return array<int, array<string, mixed>>
     */
    private function appOptions(): array
    {
        return StoreApp::query()
            ->where('status', 'active')
            ->orderBy('name')
            ->limit(20)
            ->get(['id', 'name', 'developer', 'store', 'app_icon', 'currency'])
            ->map(static fn (StoreApp $app): array => [
                'id' => (int) $app->id,
                'name' => (string) $app->name,
                'developer' => (string) $app->developer,
                'store' => (string) $app->store,
                'icon' => (string) ($app->app_icon ?? ''),
                'currency' => strtoupper((string) ($app->currency ?? '')),
            ])->values()->all();
    }

    /**
     * @return array{q: string, status: string, currency: string, app_id: int|null, sort: string, page: int, per_page: int}
     */
    private function filters(Request $request): array
    {
        $status = (string) $request->query('status', 'all');
        $sort = (string) $request->query('sort', 'newest');
        $perPage = (int) $request->query('per_page', self::PER_PAGE[0]);
        $appId = $request->query('app_id');

        return [
            'q' => trim((string) $request->query('q', '')),
            'status' => $status === 'all' || array_key_exists($status, $this->statusOptions()) ? $status : 'all',
            'currency' => strtoupper(trim((string) $request->query('currency', ''))),
            'app_id' => is_numeric($appId) && (int) $appId > 0 ? (int) $appId : null,
            'sort' => in_array($sort, ['newest', 'oldest', 'app', 'budget', 'reward', 'slots'], true) ? $sort : 'newest',
            'page' => max(1, (int) $request->query('page', 1)),
            'per_page' => in_array($perPage, self::PER_PAGE, true) ? $perPage : self::PER_PAGE[0],
        ];
    }

    private function locationLabel(?string $location): string
    {
        if ($location === null || $location === '') {
            return 'Global';
        }

        $country = Country::query()->where('code', strtoupper($location))->value('name');
        if ($country) {
            return $country.' ('.strtoupper($location).')';
        }

        $region = Region::query()->where('code', $location)->value('name');

        return $region ? $region.' · region' : (string) $location;
    }

    private function scheduleLabel(AppReviewCampaign $campaign): string
    {
        $starts = $campaign->starts_at;
        $ends = $campaign->ends_at;

        if (! $starts && ! $ends) {
            return 'Runs until paused';
        }
        if ($starts && $ends) {
            return $starts->format('d M').' → '.$ends->format('d M Y');
        }
        if ($starts) {
            return 'Starts '.$starts->format('d M Y H:i');
        }

        return 'Ends '.$ends?->format('d M Y H:i');
    }

    private function statusTone(string $status): string
    {
        return match ($status) {
            'active' => 'green',
            'paused', 'draft', 'pending', 'pending_review', 'under_review' => 'gold',
            'rejected', 'ended' => 'red',
            default => 'muted',
        };
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $initials = '';
        foreach (array_slice($parts, 0, 2) as $part) {
            $initials .= mb_strtoupper(mb_substr($part, 0, 1));
        }

        return $initials !== '' ? $initials : '?';
    }

    private function duration(?int $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }
        if ($seconds < 60) {
            return $seconds.'s';
        }
        $minutes = intdiv($seconds, 60);
        $rest = $seconds % 60;

        return $minutes.'m'.($rest > 0 ? ' '.$rest.'s' : '');
    }

    private function money(int $minor, string $currency): string
    {
        $currency = strtoupper($currency !== '' ? $currency : 'USD');

        return number_format(CurrencyMinorUnits::fromMinor($minor, $currency), CurrencyMinorUnits::precision($currency));
    }

    private function audit(string $action, int $id, ?array $before, array $after): void
    {
        /** @var Admin|null $admin */
        $admin = Auth::guard('admin')->user();

        AuditLog::query()->create([
            'actor_admin_id' => $admin?->id,
            'action' => $action,
            'entity_type' => 'app_review_campaign',
            'entity_id' => (string) $id,
            'before_values' => $before,
            'after_values' => $after,
            'created_at' => now(),
        ]);
    }

    private function authorizeAccess(): void
    {
        $role = Auth::guard('admin')->user()?->role;
        abort_unless(AdminPermissions::allows($role, self::AREA), 403);
    }
}
