<?php

namespace App\Features\Admin\Http\Controllers\Web;

use App\Features\Admin\Support\AdminAuditLogger;
use App\Models\AdShareEvent;
use App\Features\Admin\Support\AdminPermissions;
use App\Features\AppUsage\Application\AppUsageReport;
use App\Models\Admin;
use App\Models\AppReport;
use App\Models\AuditLog;
use App\Models\ManualDepositSubmission;
use App\Models\ReviewSubmission;
use App\Models\ReviewQuestion;
use App\Models\ReviewTemplate;
use App\Models\ReviewTemplateVersion;
use App\Models\ReviewTemplateVersionQuestion;
use App\Models\User;
use App\Models\UserCampaignOrder;
use App\Models\WithdrawalRequest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

final class AdminConsoleController
{
    public function loginForm(): View|RedirectResponse
    {
        if (Auth::guard('admin')->check()) {
            return redirect()->route('admin.dashboard');
        }

        return view('admin.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email:rfc', 'max:191'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        if (! Auth::guard('admin')->attempt($credentials, $request->boolean('remember'))) {
            return back()->withErrors(['email' => 'These credentials do not match an active administrator account.'])
                ->onlyInput('email');
        }

        $request->session()->regenerate();
        $admin = Auth::guard('admin')->user();
        if (! $admin || $admin->status !== 'active') {
            Auth::guard('admin')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return back()->withErrors(['email' => 'This administrator account is inactive.']);
        }

        $admin->forceFill(['last_login_at' => now()])->save();

        return redirect()->intended(route('admin.dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('admin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    }

    public function templateVersions(int $template): View
    {
        $this->authorizeModule('review-templates');
        $questionnaire = ReviewTemplate::query()->with(['versions.questions'])->findOrFail($template);

        return view('admin.review_templates.versions', [
            'title' => 'Questionnaire versions',
            'questionnaire' => $questionnaire,
            'questions' => ReviewQuestion::query()->orderBy('step_order')->orderBy('question_order')->get(),
        ]);
    }

    public function createTemplateVersion(Request $request, int $template): RedirectResponse
    {
        $this->authorizeModule('review-templates');
        $questionnaire = ReviewTemplate::query()->findOrFail($template);
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1', Rule::unique('review_template_versions', 'version')->where('review_template_id', $template)],
            'question_ids' => ['required', 'array', 'min:1'],
            'question_ids.*' => ['required', 'integer', 'distinct', 'exists:review_questions,id'],
        ]);

        DB::transaction(function () use ($questionnaire, $data): void {
            $version = $questionnaire->versions()->create(['version' => $data['version'], 'status' => 'draft']);
            $questions = ReviewQuestion::query()->whereIn('id', $data['question_ids'])
                ->orderBy('step_order')->orderBy('question_order')->get();
            foreach ($questions as $question) {
                $version->questionLinks()->create([
                    'review_question_id' => $question->id,
                    'step_order' => $question->step_order,
                    'step_name' => $question->step_name,
                    'question_order' => $question->question_order,
                ]);
            }
            $this->audit('review_template_version.created', $version, null, [
                'template_id' => $questionnaire->id,
                'version' => $version->version,
                'question_ids' => $questions->modelKeys(),
            ]);
        });

        return back()->with('success', 'Draft questionnaire version created with the selected questions.');
    }

    public function publishTemplateVersion(int $template, int $version): RedirectResponse
    {
        $this->authorizeModule('review-templates');
        $questionnaire = ReviewTemplate::query()->findOrFail($template);
        $versionRecord = $questionnaire->versions()->withCount('questions')->findOrFail($version);
        abort_if($versionRecord->status === 'published', 409, 'Published questionnaire versions are immutable. Create a new version to change questions.');
        abort_if($versionRecord->questions_count < 1, 422, 'Add questions before publishing this version.');

        DB::transaction(function () use ($questionnaire, $versionRecord): void {
            $versionRecord->update(['status' => 'published', 'published_at' => now()]);
            $questionnaire->update(['status' => 'published']);
            $this->audit('review_template_version.published', $versionRecord, ['status' => 'draft'], [
                'status' => 'published', 'template_id' => $questionnaire->id,
            ]);
        });

        return back()->with('success', 'Questionnaire version published.');
    }

    public function dashboard(): View
    {
        $admin = Auth::guard('admin')->user();
        $role = $admin?->role;

        // The overview only shows queues and counts the signed-in role may
        // actually open; the policy lives in config/admin_permissions.php.
        $can = static fn (string $area): bool => AdminPermissions::allows($role, $area);

        $metrics = [];
        if ($can('users')) {
            $metrics[] = ['label' => 'Users', 'value' => User::query()->count(), 'icon' => 'people', 'url' => route('admin.users.index')];
        }
        if ($can('content')) {
            $metrics[] = ['label' => 'Active subscriptions', 'value' => DB::table('user_subscriptions')->where('status', 'active')->count(), 'icon' => 'subscriptions', 'url' => route('admin.subscription-groups.index')];
        }
        if ($can('moderation.reviews')) {
            $metrics[] = ['label' => 'Review approvals', 'value' => ReviewSubmission::query()->where('status', 'pending_review')->count(), 'icon' => 'reviews', 'url' => route('admin.reviews.index')];
        }
        if ($can('moderation.social')) {
            $metrics[] = ['label' => 'Ad shares', 'value' => AdShareEvent::query()->where('status', 'pending_validation')->count(), 'icon' => 'campaign', 'url' => route('admin.ad-shares.index')];
        }
        if ($can('moderation.deposits')) {
            $metrics[] = ['label' => 'Manual deposits', 'value' => ManualDepositSubmission::query()->where('status', 'submitted')->count(), 'icon' => 'deposits', 'url' => route('admin.deposits.index')];
        }
        if ($can('withdrawals')) {
            $metrics[] = ['label' => 'Withdrawals', 'value' => WithdrawalRequest::query()->where('status', 'pending')->count(), 'icon' => 'withdrawals'];
        }
        if ($can('campaigns')) {
            $metrics[] = ['label' => 'User campaign orders', 'value' => UserCampaignOrder::query()->where('status', 'pending')->count(), 'icon' => 'orders'];
        }
        if ($can('moderation.reports')) {
            $metrics[] = ['label' => 'Open app reports', 'value' => AppReport::query()->whereIn('status', ['pending', 'open', 'new'])->count(), 'icon' => 'reports'];
        }

        // Reach at a glance: the dashboard is where an operator asks "are people
        // actually using this?", so the 30-day app-users tile and a link to the
        // full report sit here rather than two clicks away.
        $appUsage = null;
        if ($can('app-usage')) {
            $usage = AppUsageReport::make(30)->summary();
            $metrics[] = [
                'label' => 'App users (30d)',
                'value' => $usage['app_users'],
                'icon' => 'usage',
                'url' => route('admin.app-usage.index'),
            ];
            $appUsage = [
                'url' => route('admin.app-usage.index'),
                'mobile' => $usage['mobile_users'],
                'web' => $usage['web_users'],
                'today' => $usage['app_users_today'],
                'logins' => $usage['logins'],
                'members' => $usage['members'],
            ];
        }

        $canViewAudit = $can('operations');
        $recentAudit = $canViewAudit
            ? AuditLog::query()->with('adminActor:id,full_name,email')->latest()->limit(12)->get()
            : collect();

        $pendingModules = [];
        if ($can('moderation.reviews')) {
            $pendingModules[] = ['label' => 'App reviews', 'url' => route('admin.reviews.index')];
        }
        if ($can('moderation.social')) {
            $pendingModules[] = ['label' => 'Ad shares', 'url' => route('admin.ad-shares.index')];
        }
        if ($can('moderation.deposits')) {
            $pendingModules[] = ['label' => 'Manual deposits', 'url' => route('admin.deposits.index')];
        }
        if ($can('withdrawals')) {
            $pendingModules[] = ['label' => 'Withdrawals', 'url' => route('admin.withdrawals.index')];
        }
        if ($can('campaigns')) {
            $pendingModules[] = ['label' => 'Campaign requests', 'url' => route('admin.campaigns.index')];
        }
        if ($can('moderation.reports')) {
            $pendingModules[] = ['label' => 'App reports', 'url' => route('admin.modules.index', 'app-reports')];
        }

        return view('admin.dashboard', [
            'title' => 'Overview',
            'admin' => $admin,
            'metrics' => $metrics,
            'appUsage' => $appUsage,
            'recentAudit' => $recentAudit,
            'pendingModules' => $pendingModules,
            'canViewAudit' => $canViewAudit,
        ]);
    }

    public function index(Request $request, string $module): View
    {
        $definition = $this->module($module);
        $this->authorizeModule($module);
        $modelClass = $definition['model'];
        /** @var Model $prototype */
        $prototype = new $modelClass;
        $query = $modelClass::query();
        if (! empty($definition['with'])) {
            $query->with($definition['with']);
        }
        if (! empty($definition['with_count'])) {
            $query->withCount($definition['with_count']);
        }
        $searchable = $definition['search'] ?? [];
        if ($request->filled('q') && $searchable !== []) {
            $needle = '%'.trim((string) $request->query('q')).'%';
            $query->where(function ($builder) use ($searchable, $needle): void {
                foreach ($searchable as $index => $column) {
                    $index === 0
                        ? $builder->where($column, 'like', $needle)
                        : $builder->orWhere($column, 'like', $needle);
                }
            });
        }
        if ($request->filled('status') && in_array('status', $definition['columns'], true)) {
            $query->where('status', $request->query('status'));
        }
        $records = $query->orderByDesc($prototype->getKeyName())->paginate(30)->withQueryString();

        return view('admin.modules.index', [
            'title' => $definition['label'],
            'module' => $module,
            'definition' => $definition,
            'records' => $records,
        ]);
    }

    public function create(string $module): View
    {
        $definition = $this->module($module);
        $this->authorizeModule($module);
        abort_unless($definition['can_create'], 403);
        abort_if($definition['fields'] === [], 403);

        return view('admin.modules.form', [
            'title' => 'Create '.$definition['label'],
            'module' => $module,
            'definition' => $definition,
            'record' => null,
        ]);
    }

    public function store(Request $request, string $module): RedirectResponse
    {
        $definition = $this->module($module);
        $this->authorizeModule($module);
        abort_unless($definition['can_create'], 403);
        abort_if($definition['fields'] === [], 403);

        $values = $this->validatedValues($request, $definition);
        $modelClass = $definition['model'];
        if ($module === 'template-question-links') {
            abort_unless(ReviewTemplateVersion::query()->whereKey($values['review_template_version_id'] ?? null)->where('status', 'draft')->exists(), 422, 'Questions can only be added to a draft questionnaire version.');
        }
        $record = DB::transaction(function () use ($modelClass, $values, $module, $request): Model {
            $record = new $modelClass;
            $record->fill($values)->save();
            $this->saveAppScreenshots($module, $record, $request);
            $this->audit('admin.record_created', $record, null, $record->only(array_keys($values)));

            return $record;
        });

        return redirect()->route('admin.modules.index', $module)->with('success', $definition['label'].' record created.');
    }

    public function edit(string $module, string $record): View
    {
        $definition = $this->module($module);
        $this->authorizeModule($module);
        abort_unless($definition['can_create'], 403);
        abort_if($definition['fields'] === [], 403);
        $recordModel = $definition['model']::query()->findOrFail($record);
        if ($recordModel instanceof User) {
            $recordModel->loadMissing('country');
        }
        if ($module === 'apps') {
            $recordModel->loadMissing('screenshots');
        }

        return view('admin.modules.form', [
            'title' => 'Edit '.$definition['label'],
            'module' => $module,
            'definition' => $definition,
            'record' => $recordModel,
        ]);
    }

    public function update(Request $request, string $module, string $record): RedirectResponse
    {
        $definition = $this->module($module);
        $this->authorizeModule($module);
        abort_if($definition['fields'] === [], 403);
        $modelClass = $definition['model'];
        $recordModel = $modelClass::query()->findOrFail($record);
        if ($recordModel instanceof ReviewQuestion && $recordModel->templateVersionLinks()->whereHas('templateVersion', fn ($query) => $query->where('status', 'published'))->exists()) {
            abort(409, 'Questions assigned to a published questionnaire are immutable. Create a new question for the next version.');
        }
        if ($recordModel instanceof ReviewTemplateVersionQuestion && $recordModel->templateVersion()->where('status', 'published')->exists()) {
            abort(409, 'Published questionnaire assignments are immutable. Create a new version.');
        }
        $values = $this->validatedValues($request, $definition, $recordModel);

        DB::transaction(function () use ($request, $module, $recordModel, $values): void {
            $before = $recordModel->only(array_keys($values));
            $recordModel->fill($values)->save();
            if ($recordModel instanceof Admin && array_key_exists('password', $values)) {
                $recordModel->tokens()->delete();
            }
            $this->saveAppScreenshots($module, $recordModel, $request);
            $this->audit('admin.record_updated', $recordModel, $before, $recordModel->only(array_keys($values)));
        });

        return redirect()->route('admin.modules.index', $module)->with('success', $definition['label'].' record updated.');
    }

    public function destroy(Request $request, string $module, string $record): RedirectResponse
    {
        $definition = $this->module($module);
        $this->authorizeModule($module);
        abort_unless($definition['deletable'], 403);
        $modelClass = $definition['model'];
        $instance = $modelClass::query()->findOrFail($record);
        if ($instance instanceof ReviewQuestion && $instance->templateVersionLinks()->exists()) {
            abort(409, 'A question assigned to a questionnaire version cannot be deleted.');
        }
        if ($instance instanceof ReviewTemplateVersionQuestion && $instance->templateVersion()->where('status', 'published')->exists()) {
            abort(409, 'Published questionnaire assignments are immutable.');
        }
        $reason = trim((string) $request->input('reason', 'Removed in admin console'));
        DB::transaction(function () use ($instance, $reason): void {
            $before = $instance->getAttributes();
            $instance->delete();
            $this->audit('admin.record_deleted', $instance, $before, ['reason' => $reason]);
        });

        return back()->with('success', $definition['label'].' record removed.');
    }

    public function moduleAction(Request $request, string $module, string $record, string $action): RedirectResponse
    {
        $definition = $this->module($module);
        $this->authorizeModule($module);
        $data = $request->validate([
            'decision' => ['required', 'string', Rule::in(['approved', 'rejected'])],
            'reason_code' => ['nullable', 'string', 'max:80'],
            'reason' => ['nullable', 'string', 'max:2000'],
            'provider_reference' => ['nullable', 'string', 'max:191'],
        ]);
        $admin = Auth::guard('admin')->user();

        try {
            match ($module) {
                'app-reports' => $this->decideAppReport($admin, $record, $data),
                default => abort(404),
            };
        } catch (Throwable $exception) {
            report($exception);

            return back()->withErrors(['decision' => $exception instanceof ValidationException
                ? $exception->getMessage()
                : 'The moderation action could not be completed.']);
        }

        return back()->with('success', 'The moderation decision was recorded.');
    }

    private function decideAppReport(Admin $admin, int $id, array $data): AppReport
    {
        $report = AppReport::query()->findOrFail($id);
        $before = $report->only(['status', 'admin_notes', 'reviewed_by_admin_id']);
        $report->fill([
            'status' => $data['decision'],
            'admin_notes' => $data['reason'] ?? null,
            'reviewed_by_admin_id' => $admin->id,
            'reviewed_at' => now(),
        ])->save();
        $this->audit('app_report.'.$data['decision'], $report, $before, $report->only(['status', 'admin_notes', 'reviewed_by_admin_id']));

        return $report;
    }

    private function module(string $key): array
    {
        $module = config('admin.modules.'.$key);
        abort_unless(is_array($module), 404);

        return $module;
    }

    private function authorizeModule(string $module): void
    {
        /** @var Admin|null $admin */
        $admin = Auth::guard('admin')->user();

        abort_unless(AdminPermissions::allowsModule($admin?->role, $module), 403);
    }

    private function validatedValues(Request $request, array $definition, ?Model $record = null): array
    {
        $rules = [];
        $modelClass = $definition['model'];
        $table = $record?->getTable() ?? (new $modelClass)->getTable();
        foreach ($definition['fields'] as $field) {
            if (in_array($field['type'], ['images', 'file'], true)) {
                $rules[$field['name']] = $field['type'] === 'images'
                    ? ['sometimes', 'array', 'max:12']
                    : ['sometimes', 'nullable', 'image', 'max:10240'];
                if ($field['type'] === 'images') {
                    $rules[$field['name'].'.*'] = ['image', 'max:10240'];
                }
                continue;
            }
            if ($field['type'] === 'password') {
                $rules[$field['name']] = $record ? ['sometimes', 'nullable', 'string', 'min:8', 'max:255'] : ['required', 'string', 'min:8', 'max:255'];
                continue;
            }
            if ($field['type'] === 'sections') {
                // A repeatable list of {heading, body, items} rows (legal pages).
                // Bullets are typed one per line, so `items` arrives as text; the
                // optional `extra` hidden field carries keys the editor does not
                // model, so re-saving never drops them.
                $rules[$field['name']] = ['sometimes', 'array'];
                $rules[$field['name'].'.*'] = ['array'];
                $rules[$field['name'].'.*.heading'] = ['nullable', 'string', 'max:200'];
                $rules[$field['name'].'.*.body'] = ['nullable', 'string', 'max:20000'];
                $rules[$field['name'].'.*.items'] = ['nullable', 'string', 'max:20000'];
                $rules[$field['name'].'.*.extra'] = ['nullable', 'string', 'max:20000'];
                continue;
            }
            if ($field['name'] === 'review_template_version_id' && in_array($definition['model'], [\App\Models\AppReviewCampaign::class], true)) {
                $rules[$field['name']] = ['nullable', 'integer', Rule::exists('review_template_versions', 'id')->where('status', 'published')];
                continue;
            }
            $required = $field['required'] ? 'required' : 'nullable';
            $rules[$field['name']] = match ($field['type']) {
                'email' => [$required, 'email:rfc', 'max:191'],
                'url' => [$required, 'url', 'max:2048'],
                'integer' => [$required, 'integer'],
                'decimal' => [$required, 'numeric'],
                'boolean' => ['sometimes', 'boolean'],
                'date' => [$required, 'date'],
                'datetime' => [$required, 'nullable', 'date'],
                'json' => [$required, 'nullable', 'string'],
                'select' => [$required, 'nullable', Rule::in(array_keys($field['options']))],
                'textarea' => [$required, 'string'],
                default => [$required, 'string', 'max:10000'],
            };
            if ($field['type'] === 'email' && $field['name'] === 'email') {
                $unique = Rule::unique($table, 'email');
                if ($record) {
                    $unique->ignore($record->getKey());
                }
                $rules[$field['name']][] = $unique;
            }
        }

        $validated = $request->validate($rules);
        foreach ($definition['fields'] as $field) {
            $name = $field['name'];
            if ($field['type'] === 'boolean') {
                $validated[$name] = $request->boolean($name);
            } elseif ($field['type'] === 'password' && blank($validated[$name] ?? null)) {
                unset($validated[$name]);
            } elseif ($field['type'] === 'json' && array_key_exists($name, $validated)) {
                $value = trim((string) $validated[$name]);
                if ($value === '') {
                    $validated[$name] = null;
                    continue;
                }
                try {
                    $validated[$name] = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    throw ValidationException::withMessages([$name => 'Enter valid JSON.']);
                }
            } elseif ($field['type'] === 'sections') {
                // Absence means the editor posted no rows at all, i.e. every
                // section was removed, so the column is cleared rather than kept.
                $validated[$name] = $this->normaliseSections($validated[$name] ?? []);
            } elseif ($field['type'] === 'file' && $request->hasFile($name)) {
                $validated[$name] = $request->file($name)->store('admin/'.$definition['label'], 'public');
            }
        }

        return collect($validated)->only(collect($definition['fields'])->pluck('name')->all())->all();
    }

    /**
     * Turn the repeatable section editor into the shape the storefront and the
     * mobile API read: an ordered list of `{heading, body?, items?}`.
     *
     * The editor posts one row per section (heading, body, bullets one per
     * line). Empty keys are omitted rather than stored as `null`/`[]`, matching
     * the documents already in `legal_documents`, and a row left completely
     * blank is dropped so adding a row "for later" never publishes an empty
     * section. Keys the editor does not model survive through the hidden
     * `extra` field, so saving the form is lossless.
     *
     * @return list<array<string, mixed>>
     */
    private function normaliseSections(mixed $input): array
    {
        if (! is_array($input)) {
            return [];
        }

        $sections = [];
        foreach ($input as $row) {
            if (! is_array($row)) {
                continue;
            }

            $heading = trim((string) ($row['heading'] ?? ''));
            $body = trim((string) ($row['body'] ?? ''));
            $items = $this->sectionItems($row['items'] ?? []);

            if ($heading === '' && $body === '' && $items === []) {
                continue;
            }

            $section = ['heading' => $heading];
            if ($body !== '') {
                $section['body'] = $body;
            }
            if ($items !== []) {
                $section['items'] = $items;
            }
            foreach ($this->sectionExtras($row['extra'] ?? null) as $key => $value) {
                if (! is_string($key) || array_key_exists($key, $section) || in_array($key, ['heading', 'body', 'items'], true)) {
                    continue;
                }
                $section[$key] = $value;
            }

            $sections[] = $section;
        }

        return $sections;
    }

    /**
     * @return list<string>
     */
    private function sectionItems(mixed $items): array
    {
        $lines = is_array($items) ? $items : (preg_split('/\R/', (string) $items) ?: []);

        $bullets = [];
        foreach ($lines as $line) {
            if (! is_scalar($line)) {
                continue;
            }
            $line = trim((string) $line);
            if ($line !== '') {
                $bullets[] = $line;
            }
        }

        return $bullets;
    }

    /**
     * @return array<string, mixed>
     */
    private function sectionExtras(mixed $encoded): array
    {
        if (! is_string($encoded) || trim($encoded) === '') {
            return [];
        }

        try {
            $decoded = json_decode($encoded, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function saveAppScreenshots(string $module, Model $record, Request $request): void
    {
        if ($module !== 'apps' || ! $request->hasFile('screenshots')) {
            return;
        }
        $position = (int) $record->screenshots()->max('position');
        foreach ($request->file('screenshots', []) as $screenshot) {
            $position++;
            $record->screenshots()->create([
                'position' => $position,
                'source_type' => 'uploaded',
                'storage_disk' => 'public',
                'storage_path' => $screenshot->store('admin/app-screenshots', 'public'),
                'alt_text' => $record->name.' store screenshot '.$position,
            ]);
        }
    }

    private function audit(string $action, Model $entity, ?array $before, ?array $after): void
    {
        app(AdminAuditLogger::class)->log($action, $entity, $before, $after);
    }
}
