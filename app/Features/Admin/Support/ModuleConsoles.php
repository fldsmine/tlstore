<?php

namespace App\Features\Admin\Support;

use App\Application\Actions\SponsoredTasks\DecideSponsoredTaskSubmission;
use App\Application\Money\CurrencyMinorUnits;
use App\Application\Support\Media;
use App\Application\Support\Uploads;
use App\Enums\BillingInterval;
use App\Enums\CampaignStatus;
use App\Enums\ReviewQuestionType;
use App\Enums\SubscriptionPlanStatus;
use App\Models\Ad;
use App\Models\Admin;
use App\Models\App as StoreApp;
use App\Models\AppVersion;
use App\Models\PackageAddon;
use App\Models\ReviewQuestion;
use App\Models\ReviewTemplate;
use App\Models\ReviewTemplateVersion;
use App\Models\ReviewTemplateVersionQuestion;
use App\Models\SubscriptionGroup;
use App\Enums\SponsoredTaskStatus;
use App\Enums\SponsoredTaskType;
use App\Models\SponsoredTask;
use App\Models\SponsoredTaskSubmission;
use App\Models\SubscriptionPlan;
use App\Models\UserPackageAddon;
use App\Models\UserRankLevel;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Definitions for the module consoles that replace the generic
 * `/admin/modules/{module}` CRUD screens: the marketplace catalog (apps, ads),
 * packages (subscription plans, add-ons, ranking levels) and platform content
 * (question templates, the question bank, app releases).
 *
 * Each definition drives the same Blade shell and jQuery layer: the query and
 * filters, the card the console renders, the stat strip, and the fields of the
 * slide-over editor (which double as the server-side validation rules).
 */
final class ModuleConsoles
{
    /** Resources that have a dedicated console. */
    public const RESOURCES = [
        'apps', 'ads', 'sponsored-tasks', 'sponsored-submissions', 'subscription-plans',
        'package-addons', 'review-templates', 'review-questions', 'app-versions', 'rank-levels',
    ];

    public static function has(string $resource): bool
    {
        return in_array($resource, self::RESOURCES, true);
    }

    /**
     * @return array<string, mixed>
     */
    public static function get(string $resource): array
    {
        return match ($resource) {
            'apps' => self::apps(),
            'ads' => self::ads(),
            'sponsored-tasks' => self::sponsoredTasks(),
            'sponsored-submissions' => self::sponsoredSubmissions(),
            'subscription-plans' => self::plans(),
            'package-addons' => self::addons(),
            'review-templates' => self::reviewTemplates(),
            'review-questions' => self::reviewQuestions(),
            'app-versions' => self::appVersions(),
            'rank-levels' => self::rankLevels(),
        };
    }

    // -----------------------------------------------------------------------
    // App catalog
    // -----------------------------------------------------------------------

    private static function apps(): array
    {
        $status = ['active' => 'Active', 'inactive' => 'Inactive', 'archived' => 'Archived'];

        return [
            'key' => 'apps',
            'label' => 'App catalog',
            'noun' => 'app',
            'eyebrow' => 'Marketplace',
            'title' => 'App catalog',
            'subtitle' => 'Every store listing customers can review, with its reward, store rating and campaign limits.',
            'icon' => '▣',
            'model' => StoreApp::class,
            'deletable' => false,
            'creatable' => true,
            'search' => ['name', 'developer', 'category', 'short_code'],
            'search_placeholder' => 'Search apps, developers or categories…',
            'default_sort' => 'newest',
            'sorts' => [
                'newest' => 'Newest first',
                'name' => 'Name A → Z',
                'rating' => 'Highest store rating',
                'reviews' => 'Most store reviews',
            ],
            'filters' => [
                ['key' => 'store', 'label' => 'Store', 'options' => self::distinct(StoreApp::class, 'store')],
                ['key' => 'status', 'label' => 'Status', 'options' => $status],
                ['key' => 'featured', 'label' => 'Placement', 'options' => ['1' => 'Featured only', '0' => 'Standard only']],
            ],
            'query' => static fn (): Builder => StoreApp::query()->withCount('screenshots'),
            'apply' => static function (Builder $query, array $f): void {
                $query->when(($f['store'] ?? '') !== '', fn (Builder $q) => $q->where('store', $f['store']))
                    ->when(($f['status'] ?? '') !== '', fn (Builder $q) => $q->where('status', $f['status']))
                    ->when(($f['featured'] ?? '') !== '', fn (Builder $q) => $q->where('featured', $f['featured'] === '1'));

                match ($f['sort'] ?? 'newest') {
                    'name' => $query->orderByRaw('LOWER(name)'),
                    'rating' => $query->orderByDesc('rating')->orderByDesc('total_reviews'),
                    'reviews' => $query->orderByDesc('total_reviews'),
                    default => $query->orderByDesc('created_at')->orderByDesc('id'),
                };
            },
            'card' => static function (StoreApp $app): array {
                $currency = strtoupper((string) ($app->currency ?: 'USD'));

                return [
                    'title' => (string) $app->name,
                    'subtitle' => trim(($app->developer ?: 'Unknown developer').' · '.($app->category ?: 'Uncategorised'), ' ·'),
                    'media' => $app->app_icon,
                    'initials' => Str::upper(Str::substr((string) $app->short_code ?: (string) $app->name, 0, 2)),
                    'badge' => ['label' => ucfirst((string) ($app->status ?: 'active')), 'tone' => self::toneForStatus((string) ($app->status ?: 'active'))],
                    'facts' => [
                        ['label' => 'Store', 'value' => (string) ($app->store ?: '—')],
                        ['label' => 'Rating', 'value' => number_format((float) $app->rating, 1).' ★'],
                        ['label' => 'Store reviews', 'value' => number_format((int) $app->total_reviews)],
                        ['label' => 'Review reward', 'value' => number_format((float) $app->review_reward, 2).' '.$currency],
                    ],
                    'progress' => null,
                    'toggles' => [
                        ['key' => 'featured', 'label' => 'Featured', 'on' => (bool) $app->featured],
                    ],
                ];
            },
            'stats' => static fn (): array => [
                ['label' => 'Listings', 'value' => number_format(StoreApp::query()->count()), 'icon' => '▣', 'hint' => 'Apps in the catalog'],
                ['label' => 'Live', 'value' => number_format(StoreApp::query()->where('status', 'active')->count()), 'icon' => '✓', 'hint' => 'Visible to customers'],
                ['label' => 'Featured', 'value' => number_format(StoreApp::query()->where('featured', true)->count()), 'icon' => '★', 'hint' => 'Shown first in the app'],
                ['label' => 'Store reviews', 'value' => number_format((int) StoreApp::query()->sum('total_reviews')), 'icon' => '☰', 'hint' => 'Combined store totals'],
            ],
            'fields' => [
                self::field('name', 'App name', 'Identity', 'text', ['required', 'string', 'max:180']),
                self::field('short_code', 'Short code', 'Identity', 'text', ['required', 'string', 'max:12'], ['help' => 'Unique handle used by the mobile app.']),
                self::field('developer', 'Developer', 'Identity', 'text', ['required', 'string', 'max:180']),
                self::field('category', 'Category', 'Identity', 'text', ['required', 'string', 'max:100']),
                self::field('store', 'Store', 'Identity', 'select', ['required', 'string', 'max:80'], ['options' => ['Google Play' => 'Google Play', 'Apple App Store' => 'Apple App Store', 'Samsung Galaxy Store' => 'Samsung Galaxy Store']]),
                self::field('brand_color', 'Brand colour', 'Identity', 'color', ['required', 'string', 'max:7'], ['default' => '#08734f']),
                self::field('description', 'Description', 'Identity', 'textarea', ['required', 'string', 'max:4000']),
                self::field('store_link', 'Store link', 'Identity', 'url', ['nullable', 'url', 'max:255']),

                self::field('rating', 'Store rating', 'Metrics & rewards', 'decimal', ['nullable', 'numeric', 'min:0', 'max:5'], ['help' => 'Out of 5, as shown on the store.']),
                self::field('total_reviews', 'Store review count', 'Metrics & rewards', 'number', ['nullable', 'integer', 'min:0'], ['default' => 0]),
                self::field('review_reward', 'Reward per review', 'Metrics & rewards', 'decimal', ['nullable', 'numeric', 'min:0'], ['help' => 'Display reward in major currency units.']),
                self::field('maximum_review', 'Maximum reviews', 'Metrics & rewards', 'number', ['nullable', 'integer', 'min:0'], ['help' => 'Campaign cap per review listing.']),
                self::field('paid_amount', 'Campaign budget', 'Metrics & rewards', 'decimal', ['nullable', 'numeric', 'min:0']),
                self::field('currency', 'Currency', 'Metrics & rewards', 'text', ['nullable', 'string', 'size:3'], ['default' => 'USD']),
                self::field('location', 'Location', 'Metrics & rewards', 'text', ['nullable', 'string', 'max:32']),

                self::field('status', 'Status', 'Visibility', 'select', ['required', 'in:active,inactive,archived'], ['options' => $status, 'default' => 'active']),
                self::field('featured', 'Featured listing', 'Visibility', 'toggle', ['boolean'], ['help' => 'Featured apps lead the marketplace rails.']),
            ],
        ];
    }

    // -----------------------------------------------------------------------
    // Ads listings
    // -----------------------------------------------------------------------

    private static function ads(): array
    {
        $status = [];
        foreach (CampaignStatus::cases() as $case) {
            $status[$case->value] = Str::headline($case->value);
        }

        return [
            'key' => 'ads',
            'label' => 'Ads listings',
            'noun' => 'campaign',
            'eyebrow' => 'Marketplace',
            'title' => 'Ads listings',
            'subtitle' => 'Social share campaigns, their reward pool and the share slots still available.',
            'icon' => '◈',
            'model' => Ad::class,
            'deletable' => true,
            'creatable' => true,
            'search' => ['title', 'campaign_key', 'type', 'destination_url'],
            'search_placeholder' => 'Search campaigns, keys or destination URLs…',
            'default_sort' => 'newest',
            'sorts' => [
                'newest' => 'Newest first',
                'ending' => 'Ending soonest',
                'pool' => 'Largest reward pool',
                'shares' => 'Most approved shares',
            ],
            'filters' => [
                ['key' => 'status', 'label' => 'Status', 'options' => $status],
                ['key' => 'type', 'label' => 'Platform', 'options' => self::distinct(Ad::class, 'type')],
                ['key' => 'featured', 'label' => 'Placement', 'options' => ['1' => 'Featured only', '0' => 'Standard only']],
            ],
            'query' => static fn (): Builder => Ad::query(),
            'apply' => static function (Builder $query, array $f): void {
                $query->when(($f['status'] ?? '') !== '', fn (Builder $q) => $q->where('status', $f['status']))
                    ->when(($f['type'] ?? '') !== '', fn (Builder $q) => $q->where('type', $f['type']))
                    ->when(($f['featured'] ?? '') !== '', fn (Builder $q) => $q->where('featured', $f['featured'] === '1'));

                match ($f['sort'] ?? 'newest') {
                    'ending' => $query->orderByRaw('COALESCE(ends_at, "9999-12-31")')->orderByDesc('id'),
                    'pool' => $query->orderByDesc('paid_amount'),
                    'shares' => $query->orderByDesc('total_share'),
                    default => $query->orderByDesc('created_at')->orderByDesc('id'),
                };
            },
            'card' => static function (Ad $ad): array {
                $currency = strtoupper((string) ($ad->currency ?: 'USD'));
                $status = $ad->status instanceof CampaignStatus ? $ad->status : CampaignStatus::tryFrom((string) $ad->status);
                $approved = (int) $ad->total_share;
                $max = (int) $ad->maximum_share;

                return [
                    'title' => (string) $ad->title,
                    'subtitle' => trim(Str::headline((string) ($ad->type ?: 'others')).' · '.($ad->campaign_key ?: 'no key'), ' ·'),
                    'media' => $ad->creative_path,
                    'initials' => Str::upper(Str::substr((string) ($ad->title ?: 'AD'), 0, 2)),
                    'badge' => [
                        'label' => $status ? Str::headline($status->value) : 'Draft',
                        'tone' => self::toneForStatus($status?->value ?? 'draft'),
                    ],
                    'facts' => [
                        ['label' => 'Reward pool', 'value' => number_format((float) $ad->paid_amount, 2).' '.$currency],
                        ['label' => 'Per share', 'value' => number_format((float) $ad->share_reward, 2).' '.$currency],
                        ['label' => 'Approved shares', 'value' => number_format($approved).' / '.($max > 0 ? number_format($max) : '∞')],
                        ['label' => 'Ends', 'value' => $ad->ends_at?->format('d M Y') ?: 'Open-ended'],
                    ],
                    'progress' => $max > 0 ? (int) max(0, min(100, round($approved / $max * 100))) : null,
                    'toggles' => [
                        ['key' => 'featured', 'label' => 'Featured', 'on' => (bool) $ad->featured],
                    ],
                ];
            },
            'stats' => static fn (): array => [
                ['label' => 'Campaigns', 'value' => number_format(Ad::query()->count()), 'icon' => '◈', 'hint' => 'All ad campaigns'],
                ['label' => 'Live', 'value' => number_format(Ad::query()->where('status', CampaignStatus::Active->value)->count()), 'icon' => '✓', 'hint' => 'Accepting shares'],
                ['label' => 'Approved shares', 'value' => number_format((int) Ad::query()->sum('total_share')), 'icon' => '↗', 'hint' => 'Shares paid out'],
                ['label' => 'Featured', 'value' => number_format(Ad::query()->where('featured', true)->count()), 'icon' => '★', 'hint' => 'Pinned in the app'],
            ],
            'fields' => [
                self::field('title', 'Campaign title', 'Campaign', 'text', ['required', 'string', 'max:180']),
                self::field('campaign_key', 'Campaign key', 'Campaign', 'text', ['required', 'string', 'max:64'], ['help' => 'Stable identifier used by the mobile app.']),
                self::field('type', 'Platform / type', 'Campaign', 'text', ['required', 'string', 'max:48'], ['help' => 'For example whatsapp, x, instagram or others.']),
                self::field('description', 'Instructions', 'Campaign', 'textarea', ['nullable', 'string', 'max:4000']),
                self::field('use_info', 'Use instructions as the task guide', 'Campaign', 'toggle', ['boolean'], [
                    'help' => 'The app shows the instructions above word for word instead of its own four steps.',
                ]),
                self::field('share_message', 'Share message', 'Campaign', 'textarea', ['nullable', 'string', 'max:2000']),
                self::field('destination_url', 'Target URL', 'Campaign', 'url', ['nullable', 'url', 'max:255']),

                self::field('paid_amount', 'Reward pool', 'Rewards & slots', 'decimal', ['required', 'numeric', 'min:0'], ['help' => 'Total budget in major currency units.']),
                self::field('share_reward', 'Reward per share', 'Rewards & slots', 'decimal', ['required', 'numeric', 'min:0']),
                self::field('currency', 'Currency', 'Rewards & slots', 'text', ['required', 'string', 'size:3'], ['default' => 'USD']),
                self::field('maximum_share', 'Maximum shares', 'Rewards & slots', 'number', ['nullable', 'integer', 'min:0']),
                self::field('total_share', 'Approved shares', 'Rewards & slots', 'number', ['nullable', 'integer', 'min:0']),
                self::field('location', 'Location', 'Rewards & slots', 'text', ['nullable', 'string', 'max:32']),

                self::field('status', 'Status', 'Schedule & visibility', 'select', ['required', 'in:'.implode(',', array_map(static fn (CampaignStatus $case): string => $case->value, CampaignStatus::cases()))], ['options' => $status, 'default' => CampaignStatus::Draft->value]),
                self::field('starts_at', 'Starts at', 'Schedule & visibility', 'datetime', ['nullable', 'date']),
                self::field('ends_at', 'Ends at', 'Schedule & visibility', 'datetime', ['nullable', 'date', 'after_or_equal:starts_at']),
                self::field('featured', 'Featured campaign', 'Schedule & visibility', 'toggle', ['boolean']),
            ],
        ];
    }

    // -----------------------------------------------------------------------
    // Sponsored tasks
    // -----------------------------------------------------------------------

    /**
     * Platform-run share tasks.
     *
     * They are created here for a single day (the `publish_date` the run
     * defaults to today), offered to every signed-in member in the app's
     * dashboard strip, and paid into the bonus wallet once the auto-approver
     * accepts an uploaded proof. The status dialog is the only quick action:
     * a task is drafted, published live, paused, and completed when its slots
     * run out.
     */
    private static function sponsoredTasks(): array
    {
        return [
            'key' => 'sponsored-tasks',
            'label' => 'Sponsored tasks',
            'noun' => 'task',
            'eyebrow' => 'Marketplace',
            'title' => 'Sponsored tasks',
            'subtitle' => 'Platform-funded share tasks that every registered member can do today, paid into the bonus wallet.',
            'icon' => '★',
            'model' => SponsoredTask::class,
            'deletable' => true,
            'creatable' => true,
            'search' => ['title', 'task_type', 'share_message', 'task_url'],
            'search_placeholder' => 'Search tasks, platforms or links…',
            'default_sort' => 'newest',
            'sorts' => [
                'newest' => 'Newest first',
                'reward' => 'Largest reward',
                'shares' => 'Most approved proofs',
                'date' => 'Publish date',
            ],
            'filters' => [
                ['key' => 'status', 'label' => 'Status', 'options' => SponsoredTaskStatus::options()],
                ['key' => 'task_type', 'label' => 'Platform', 'options' => SponsoredTaskType::options()],
            ],
            'query' => static fn (): Builder => SponsoredTask::query()
                ->withCount([
                    'submissions',
                    'submissions as undecided_count' => static fn (Builder $query): Builder => $query
                        ->whereIn('status', [
                            SponsoredTaskSubmission::STATUS_OPENED,
                            SponsoredTaskSubmission::STATUS_PENDING,
                        ]),
                ]),
            'apply' => static function (Builder $query, array $f): void {
                $query->when(($f['status'] ?? '') !== '', fn (Builder $q) => $q->where('status', $f['status']))
                    ->when(($f['task_type'] ?? '') !== '', fn (Builder $q) => $q->where('task_type', $f['task_type']));

                match ($f['sort'] ?? 'newest') {
                    'reward' => $query->orderByDesc('task_reward'),
                    'shares' => $query->orderByDesc('total_share'),
                    'date' => $query->orderByDesc('publish_date')->orderByDesc('id'),
                    default => $query->orderByDesc('created_at')->orderByDesc('id'),
                };
            },
            'card' => static function (SponsoredTask $task): array {
                $status = $task->status instanceof SponsoredTaskStatus
                    ? $task->status
                    : SponsoredTaskStatus::Draft;
                $cap = $task->maximum_share === null ? null : (int) $task->maximum_share;
                $approved = (int) $task->total_share;
                $deleteBlocker = self::sponsoredTaskDeleteBlocker(
                    $task,
                    isset($task->undecided_count) ? (int) $task->undecided_count : null,
                );

                return [
                    'title' => (string) $task->title,
                    'subtitle' => trim(
                        $task->type()->label().' · '.($task->publish_date?->format('d M Y') ?? 'no date'),
                        ' ·',
                    ),
                    'media' => $task->share_image_url,
                    'initials' => Str::upper(Str::substr((string) ($task->title ?: 'SP'), 0, 2)),
                    'badge' => ['label' => $status->label(), 'tone' => $status->tone()],
                    'facts' => [
                        ['label' => 'Reward', 'value' => number_format((float) $task->task_reward, 2).' '.$task->currency],
                        ['label' => 'Approved proofs', 'value' => number_format($approved).($cap === null ? '' : ' / '.number_format($cap))],
                        ['label' => 'Runs on', 'value' => $task->publish_date?->format('d M Y') ?? '—'],
                        ['label' => 'Proofs sent', 'value' => number_format((int) ($task->submissions_count ?? 0))],
                    ],
                    'progress' => $cap !== null && $cap > 0
                        ? (int) max(0, min(100, round($approved / $cap * 100)))
                        : null,
                    'status' => self::sponsoredTaskStatusCard($task),
                    // Who took part lives in the submissions console, filtered
                    // to this task.
                    'links' => (int) ($task->submissions_count ?? 0) > 0
                        ? [[
                            'label' => 'Participants ('.number_format((int) $task->submissions_count).')',
                            'href' => route('admin.console.index', 'sponsored-submissions').'?task='.$task->id,
                        ]]
                        : [],
                    // A task with unresolved proofs may not be deleted at all.
                    'delete_blocked' => $deleteBlocker !== null,
                    'delete_blocked_reason' => $deleteBlocker,
                ];
            },
            'delete_blocker' => static fn (SponsoredTask $task): ?string => self::sponsoredTaskDeleteBlocker($task),
            'stats' => static fn (): array => [
                ['label' => 'Tasks', 'value' => number_format(SponsoredTask::query()->count()), 'icon' => '★', 'hint' => 'Every sponsored task'],
                ['label' => "Today's tasks", 'value' => number_format(SponsoredTask::query()->publishedOn()->count()), 'icon' => '◷', 'hint' => 'Published for today'],
                ['label' => 'Live', 'value' => number_format(SponsoredTask::query()->live()->whereDate('publish_date', today())->count()), 'icon' => '✓', 'hint' => 'Offered in the app now'],
                ['label' => 'Approved proofs', 'value' => number_format((int) SponsoredTask::query()->sum('total_share')), 'icon' => '↗', 'hint' => 'Rewards paid out'],
            ],
            'fields' => [
                self::field('title', 'Task title', 'Task', 'text', ['required', 'string', 'max:180']),
                self::field('task_type', 'Platform', 'Task', 'select', ['required', 'in:'.implode(',', array_keys(SponsoredTaskType::options()))], [
                    'options' => SponsoredTaskType::options(),
                    'default' => SponsoredTaskType::Facebook->value,
                    'help' => 'Where the member posts. The app shows the matching icon and sharing hint.',
                ]),
                self::field('instruction', 'Instructions', 'Task', 'textarea', ['nullable', 'string', 'max:4000'], [
                    'help' => 'Shown at the top of the task page. Keep it to the steps the member must follow.',
                ]),
                self::field('share_message', 'Message to copy', 'Task', 'textarea', ['nullable', 'string', 'max:2000'], [
                    'help' => 'The text the member copies and posts. The task link is added underneath it in the app.',
                ]),
                self::field('task_url', 'Link in the message', 'Task', 'url', ['nullable', 'url', 'max:2048'], [
                    'help' => 'Appended to the message and offered as a separate “open link” action.',
                ]),
                self::field('share_image', 'Share image', 'Task', 'file', ['nullable', 'image', 'max:10240'], [
                    'column' => 'share_image',
                    'disk' => 'public',
                    'directory' => 'sponsored-tasks',
                    'accept' => 'image/*',
                    'help' => 'The poster the member downloads and shares (max 10 MB). JPG or PNG work best.',
                ]),

                self::field('task_reward', 'Reward per member', 'Reward & limits', 'decimal', ['required', 'numeric', 'min:0'], [
                    'help' => 'Credited to the bonus wallet, converted into the member’s wallet currency when the proof is approved.',
                ]),
                self::field('currency', 'Currency', 'Reward & limits', 'text', ['required', 'string', 'size:3'], ['default' => 'USD']),
                self::field('maximum_share', 'Maximum proofs', 'Reward & limits', 'number', ['nullable', 'integer', 'min:1'], [
                    'help' => 'Leave empty for unlimited. The task completes itself when the last slot is approved.',
                ]),
                self::field('total_share', 'Approved proofs', 'Reward & limits', 'number', ['nullable', 'integer', 'min:0'], [
                    'help' => 'Maintained by approvals; edit only to correct a count.',
                ]),

                self::field('publish_date', 'Runs on', 'Availability', 'date', ['required', 'date'], [
                    'default' => now()->toDateString(),
                    'help' => 'The day the task is offered. Members only ever see today’s tasks; yesterday’s retires itself.',
                ]),
                self::field('status', 'Status', 'Availability', 'select', [
                    'required',
                    'in:'.implode(',', array_keys(SponsoredTaskStatus::options())),
                ], [
                    'options' => SponsoredTaskStatus::options(),
                    'default' => SponsoredTaskStatus::Draft->value,
                    'help' => 'Only a live task is offered to members.',
                ]),
            ],
            'actions' => [
                'status' => [
                    'label' => 'Status',
                    'column' => 'status',
                    'options' => array_keys(SponsoredTaskStatus::options()),
                    'messages' => [
                        SponsoredTaskStatus::Draft->value => 'Moved to draft: members no longer see this task.',
                        SponsoredTaskStatus::Active->value => 'Task published: members see it on the dashboard now.',
                        SponsoredTaskStatus::Paused->value => 'Task paused: it stays in the list but is not offered.',
                        SponsoredTaskStatus::Completed->value => 'Task completed: no further proofs are accepted.',
                    ],
                ],
            ],
        ];
    }

    /**
     * Why this task may not be deleted, or null when it may.
     *
     * A member who opened the page or uploaded a proof is waiting on a verdict;
     * hard-deleting the task under them would strand that proof, and the console
     * refuses instead of quietly discarding it. A task with participants is
     * never deleted outright at all — `SponsoredTask::booted()` stops a
     * `forceDelete()`, so the record of who was paid stays.
     */
    private static function sponsoredTaskDeleteBlocker(SponsoredTask $task, ?int $waiting = null): ?string
    {
        $waiting ??= $task->undecidedSubmissions()->count();

        if ($waiting === 0) {
            return null;
        }

        return $waiting === 1
            ? 'A member proof on this task has not been decided yet. Approve or reject it in Sponsored submissions first — deleting the task now would strand it.'
            : number_format($waiting).' member proofs on this task have not been decided yet. Approve or reject them in Sponsored submissions first — deleting the task now would strand them.';
    }

    /**
     * The card's status control: current state plus every state the dialog may
     * move it to.
     *
     * @return array<string, mixed>
     */
    private static function sponsoredTaskStatusCard(SponsoredTask $task): array
    {
        $current = $task->status instanceof SponsoredTaskStatus
            ? $task->status
            : SponsoredTaskStatus::Draft;

        $options = array_map(static fn (SponsoredTaskStatus $case): array => [
            'value' => $case->value,
            'label' => $case->label(),
            'tone' => $case->tone(),
            'hint' => match ($case) {
                SponsoredTaskStatus::Draft => 'Admin-only. Members do not see it.',
                SponsoredTaskStatus::Active => 'Offered on the dashboard for its publish date.',
                SponsoredTaskStatus::Paused => 'Hidden from members without losing its approvals.',
                SponsoredTaskStatus::Completed => 'Closed: no new proof is accepted.',
            },
        ], SponsoredTaskStatus::cases());

        return [
            'key' => 'status',
            'label' => 'Status',
            'value' => $current->value,
            'value_label' => $current->label(),
            'tone' => $current->tone(),
            'options' => $options,
        ];
    }

    /**
     * Every member's attempt at a sponsored task: who took part, what they
     * uploaded, and the verdict.
     *
     * This is the participants list behind the tasks console, and the place a
     * proof the auto-approver has not reached yet can be decided by hand. It is
     * read-only otherwise — submissions come from the app, never from an admin,
     * and a decided proof is history.
     */
    private static function sponsoredSubmissions(): array
    {
        return [
            'key' => 'sponsored-submissions',
            'label' => 'Sponsored submissions',
            'noun' => 'submission',
            'eyebrow' => 'Marketplace',
            'title' => 'Sponsored submissions',
            'subtitle' => 'Who took part in a sponsored task, what they uploaded and the verdict — approve or reject a waiting proof by hand.',
            'icon' => '⚑',
            'model' => SponsoredTaskSubmission::class,
            'creatable' => false,
            'editable' => false,
            'deletable' => false,
            'search' => [],
            'search_placeholder' => 'Search a member, an email or a task…',
            'default_sort' => 'newest',
            'sorts' => [
                'newest' => 'Newest first',
                'oldest' => 'Oldest first',
                'waiting' => 'Waiting longest',
                'reward' => 'Largest reward',
            ],
            'filters' => [
                ['key' => 'status', 'label' => 'Status', 'options' => SponsoredTaskSubmission::statusOptions()],
                ['key' => 'task', 'label' => 'Task', 'options' => self::sponsoredSubmissionTaskOptions()],
            ],
            'query' => static fn (): Builder => SponsoredTaskSubmission::query()->with([
                'user:id,full_name,username,email',
                // An eager load hands the closure the relation (a BelongsTo),
                // not a Builder, so `withTrashed()` is called on the relation
                // and must not carry a Builder type hint.
                'task' => static fn (Relation $relation): Relation => $relation->withTrashed(),
            ]),
            // A member is not a column on this table, so the search reaches
            // into the account and the task instead of the default `like` loop.
            'search_scope' => static function (Builder $query, string $term): void {
                // Same escaping as the default loop: a typed % or _ stays
                // literal instead of turning into a wildcard.
                $like = '%'.addcslashes($term, '\\%_').'%';

                $query->where(static function (Builder $nested) use ($like): void {
                    $nested->whereHas('user', static fn (Builder $user) => $user
                        ->where('full_name', 'like', $like)
                        ->orWhere('username', 'like', $like)
                        ->orWhere('email', 'like', $like))
                        ->orWhereHas('task', static fn (Builder $task) => $task
                            ->withTrashed()
                            ->where('title', 'like', $like));
                });
            },
            'apply' => static function (Builder $query, array $f): void {
                $query->when(($f['status'] ?? '') !== '', fn (Builder $q) => $q->where('status', $f['status']))
                    ->when(($f['task'] ?? '') !== '', fn (Builder $q) => $q->where('sponsored_task_id', (int) $f['task']));

                match ($f['sort'] ?? 'newest') {
                    'oldest' => $query->orderBy('id'),
                    // Unsubmitted rows (no proof time) sink to the bottom.
                    'waiting' => $query->orderByRaw('proof_uploaded_at is null')->orderBy('proof_uploaded_at'),
                    'reward' => $query->orderByDesc('reward_minor')->orderByDesc('id'),
                    default => $query->orderByDesc('id'),
                };
            },
            'card' => static function (SponsoredTaskSubmission $submission): array {
                $task = $submission->task;
                $user = $submission->user;
                $name = trim((string) ($user?->full_name ?? '')) ?: trim((string) ($user?->username ?? ''));

                if ($name === '') {
                    $name = 'Deleted member';
                }

                // The upload is private (`storage/app/private/…`), so it has no
                // public URL: both the thumbnail and the preview go through the
                // role-gated streaming route, and a missing file simply means
                // there is nothing to show.
                $proof = ProofPreview::evidence(
                    $submission->proof_path,
                    route('admin.console.sponsored-submissions.proof', $submission->id),
                    route('admin.console.sponsored-submissions.proof', ['submission' => $submission->id, 'download' => 1]),
                    'View proof',
                );

                return [
                    'title' => $name,
                    'subtitle' => trim(
                        ($task?->title ?? 'Deleted task')
                        .' · '.($task === null ? 'Sponsored task' : $task->type()->label())
                        .($task?->publish_date === null ? '' : ' · '.$task->publish_date->format('d M Y')),
                        ' ·',
                    ),
                    'media' => $proof === [] ? null : $proof['url'],
                    'initials' => Str::upper(Str::substr($name, 0, 2)),
                    'badge' => ['label' => $submission->statusLabel(), 'tone' => $submission->statusTone()],
                    'facts' => [
                        ['label' => 'Reward', 'value' => $submission->rewardLabel()],
                        ['label' => 'Time on task', 'value' => $submission->spentLabel()],
                        ['label' => 'Submitted', 'value' => $submission->proof_uploaded_at?->format('d M, H:i') ?? 'No proof yet'],
                        ['label' => 'Decided', 'value' => $submission->decided_at?->format('d M, H:i') ?? '—'],
                        ['label' => 'Paid to bonus wallet', 'value' => $submission->awardedLabel()],
                    ],
                    // The shared proof preview (`TLProof`) zooms, saves and
                    // opens the upload without a forced download. `type` tells
                    // it whether to paint an <img> or offer the file; `size` and
                    // `meta` are the caption it shows.
                    'proof' => $proof === [] ? null : [
                        'url' => $proof['url'],
                        'download_url' => $proof['download_url'],
                        'type' => $proof['type'],
                        'mime' => $proof['mime'],
                        'size' => $proof['size'],
                        'label' => 'View proof',
                        'meta' => trim(
                            $name
                            .' · '.($submission->proof_uploaded_at?->format('d M, H:i') ?? '')
                            .' · '.$submission->spentLabel().' on task'
                            .' · '.$proof['size'],
                            ' ·',
                        ),
                    ],
                    'status' => self::sponsoredSubmissionDecisionCard($submission),
                ];
            },
            'stats' => static fn (): array => [
                ['label' => 'Participants', 'value' => number_format(SponsoredTaskSubmission::query()->count()), 'icon' => '⚑', 'hint' => 'Members who opened a task'],
                ['label' => 'Awaiting review', 'value' => number_format(SponsoredTaskSubmission::query()->pending()->count()), 'icon' => '◷', 'hint' => 'No verdict yet'],
                ['label' => 'Approved', 'value' => number_format(SponsoredTaskSubmission::query()->where('status', SponsoredTaskSubmission::STATUS_APPROVED)->count()), 'icon' => '✓', 'hint' => 'Bonus wallet credited'],
                ['label' => 'Rejected', 'value' => number_format(SponsoredTaskSubmission::query()->where('status', SponsoredTaskSubmission::STATUS_REJECTED)->count()), 'icon' => '✕', 'hint' => 'Proof not accepted'],
            ],
            'fields' => [],
            'actions' => [
                'decision' => [
                    'label' => 'Decision',
                    'options' => [
                        SponsoredTaskSubmission::STATUS_APPROVED,
                        SponsoredTaskSubmission::STATUS_REJECTED,
                    ],
                    // The verdict goes through the same action the command
                    // uses, so a manual approval pays the bonus wallet with the
                    // same conversion, ledger entry and notification.
                    'handler' => static function (
                        SponsoredTaskSubmission $submission,
                        string $value,
                        ?string $reason,
                        ?Admin $admin,
                    ): string {
                        app(DecideSponsoredTaskSubmission::class)->handle(
                            $submission,
                            $value,
                            $value === SponsoredTaskSubmission::STATUS_APPROVED ? 'manual_approved' : 'manual_rejected',
                            $reason,
                            $admin,
                        );

                        return $value === SponsoredTaskSubmission::STATUS_APPROVED
                            ? 'Proof approved. The reward is in the member\'s bonus wallet.'
                            : 'Proof rejected. The member has been told why.';
                    },
                ],
            ],
        ];
    }

    /**
     * The decision control on a submission card.
     *
     * A waiting proof offers approve/reject plus an optional note to the member.
     * A decided one keeps its chip but offers nothing: the verdict is final, and
     * the console must not pretend otherwise.
     *
     * @return array<string, mixed>
     */
    private static function sponsoredSubmissionDecisionCard(SponsoredTaskSubmission $submission): array
    {
        $card = [
            'key' => 'decision',
            'label' => 'Decision',
            'value' => (string) $submission->status,
            'value_label' => $submission->statusLabel(),
            'tone' => $submission->statusTone(),
            'options' => [],
        ];

        if (! $submission->awaitsDecision()) {
            return $card + ['readonly' => true];
        }

        return array_merge($card, [
            'options' => [
                [
                    'value' => SponsoredTaskSubmission::STATUS_APPROVED,
                    'label' => 'Approve',
                    'tone' => 'green',
                    'hint' => 'Credits the reward to the bonus wallet, converted into the member\'s wallet currency.',
                ],
                [
                    'value' => SponsoredTaskSubmission::STATUS_REJECTED,
                    'label' => 'Reject',
                    'tone' => 'red',
                    'hint' => 'No reward. The member is told why and cannot try this task again.',
                ],
            ],
            'dialog' => [
                'title' => 'Decide this proof',
                'message' => 'Approve or reject the proof from '.($submission->user?->full_name ?? 'this member').'?',
                'detail' => 'A manual decision is final and is written to the audit log. Approving pays the reward immediately.',
                'confirm' => 'Save decision',
            ],
            'prompt' => [
                'label' => 'Note to the member',
                'placeholder' => 'Optional — worth adding when rejecting…',
                'name' => 'reason',
                'required' => false,
                'max' => 190,
            ],
        ]);
    }

    /**
     * Tasks that have at least one submission, as filter options.
     *
     * @return array<string, string>
     */
    private static function sponsoredSubmissionTaskOptions(): array
    {
        $tasks = SponsoredTask::query()
            ->withTrashed()
            ->whereIn('id', SponsoredTaskSubmission::query()->select('sponsored_task_id'))
            ->orderByDesc('id')
            ->limit(60)
            ->get(['id', 'title', 'publish_date']);

        $options = [];
        foreach ($tasks as $task) {
            $options[(string) $task->id] = $task->title
                .($task->publish_date === null ? '' : ' · '.$task->publish_date->format('d M Y'));
        }

        return $options;
    }

    // -----------------------------------------------------------------------
    // Subscription plans
    // -----------------------------------------------------------------------

    private static function plans(): array
    {
        $intervals = [];
        foreach (BillingInterval::cases() as $case) {
            $intervals[$case->value] = Str::headline($case->value);
        }

        return [
            'key' => 'subscription-plans',
            'label' => 'Subscription plans',
            'noun' => 'plan',
            'eyebrow' => 'Packages & rewards',
            'title' => 'Subscription plans',
            'subtitle' => 'Pricing, referral economics and the task limits each plan unlocks.',
            'icon' => '◫',
            'model' => SubscriptionPlan::class,
            'deletable' => false,
            'creatable' => true,
            'search' => ['name', 'plan_key', 'tier_key', 'product_type'],
            'search_placeholder' => 'Search plans by name, key or tier…',
            'default_sort' => 'price',
            'sorts' => [
                'price' => 'Price: low → high',
                'price_desc' => 'Price: high → low',
                'name' => 'Name A → Z',
                'newest' => 'Newest first',
            ],
            'filters' => [
                ['key' => 'group', 'label' => 'Group', 'options' => SubscriptionGroup::query()->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all()],
                ['key' => 'interval', 'label' => 'Billing', 'options' => $intervals],
                ['key' => 'active', 'label' => 'Availability', 'options' => ['1' => 'Active only', '0' => 'Inactive only']],
                ['key' => 'status', 'label' => 'Status', 'options' => self::planStatusChoicesLabels()],
            ],
            'query' => static fn (): Builder => SubscriptionPlan::query()->with('group:id,name')->withCount('subscriptions'),
            'apply' => static function (Builder $query, array $f): void {
                $query->when(($f['group'] ?? '') !== '', fn (Builder $q) => $q->where('subscription_group_id', (int) $f['group']))
                    ->when(($f['interval'] ?? '') !== '', fn (Builder $q) => $q->where('billing_interval', $f['interval']))
                    ->when(($f['active'] ?? '') !== '', fn (Builder $q) => $q->where('is_active', $f['active'] === '1'))
                    ->when(($f['status'] ?? '') !== '', fn (Builder $q) => $q->where('status', $f['status']));

                match ($f['sort'] ?? 'price') {
                    'price_desc' => $query->orderByDesc('price_minor'),
                    'name' => $query->orderByRaw('LOWER(name)'),
                    'newest' => $query->orderByDesc('created_at')->orderByDesc('id'),
                    default => $query->orderBy('price_minor'),
                };
            },
            'card' => static function (SubscriptionPlan $plan): array {
                $currency = strtoupper((string) ($plan->currency ?: 'USD'));
                $interval = $plan->billing_interval instanceof BillingInterval ? $plan->billing_interval->value : (string) $plan->billing_interval;
                $productType = $plan->product_type instanceof \BackedEnum ? (string) $plan->product_type->value : (string) $plan->product_type;

                return [
                    'title' => (string) $plan->name,
                    'subtitle' => trim(($plan->plan_key ?: 'no-key').' · '.($plan->group?->name ?: Str::headline($productType)), ' ·'),
                    'media' => null,
                    'initials' => Str::upper(Str::substr((string) $plan->tier_key ?: (string) $plan->name, 0, 2)),
                    // The badge answers "can a buyer join this right now?" — an
                    // inactive plan is hidden from the app, a sold-out one is
                    // still shown but refuses the purchase.
                    'badge' => match (true) {
                        ! $plan->is_active => ['label' => 'Inactive', 'tone' => 'muted'],
                        $plan->status === SubscriptionPlanStatus::SoldOut => ['label' => 'Sold out', 'tone' => 'red'],
                        $plan->status === SubscriptionPlanStatus::Limited => ['label' => 'Limited', 'tone' => 'gold'],
                        default => ['label' => 'Active', 'tone' => 'green'],
                    },
                    'facts' => [
                        ['label' => 'Price / term', 'value' => self::money((int) $plan->price_minor, $currency).' '.$currency],
                        ['label' => 'Billing', 'value' => Str::headline($interval ?: 'monthly').' ×'.max(1, (int) $plan->duration_count)],
                        ['label' => 'Subscribers', 'value' => number_format((int) ($plan->subscriptions_count ?? 0))],
                        ['label' => 'Review limit', 'value' => $plan->max_review_tasks ? number_format((int) $plan->max_review_tasks).' tasks' : 'Unlimited'],
                        ['label' => 'Payout days', 'value' => self::describeWithdrawalDays($plan->withdrawal_days)],
                        ['label' => 'Referral L1', 'value' => self::describeReferralRate($plan, 'subscription_referral_tiers', 'subscription_referral_percent')
                            .' / '.self::describeReferralRate($plan, 'task_referral_tiers', 'task_referral_percent')],
                    ],
                    'progress' => null,
                    // Availability is a choice of three states, so it opens a
                    // dialog from the card instead of flipping like a switch.
                    'status' => self::planStatusCard($plan),
                    'toggles' => [
                        ['key' => 'is_active', 'label' => 'Available', 'on' => (bool) $plan->is_active],
                        ['key' => 'is_special', 'label' => 'Featured', 'on' => (bool) $plan->is_special],
                    ],
                ];
            },
            'stats' => static fn (): array => [
                ['label' => 'Plans', 'value' => number_format(SubscriptionPlan::query()->count()), 'icon' => '◫', 'hint' => 'Across every group'],
                ['label' => 'On sale', 'value' => number_format(SubscriptionPlan::query()->where('is_active', true)->where('status', '!=', SubscriptionPlanStatus::SoldOut->value)->count()), 'icon' => '✓', 'hint' => 'Purchasable right now'],
                ['label' => 'Limited', 'value' => number_format(SubscriptionPlan::query()->where('status', SubscriptionPlanStatus::Limited->value)->count()), 'icon' => '△', 'hint' => 'Flagged in the app, still on sale'],
                ['label' => 'Sold out', 'value' => number_format(SubscriptionPlan::query()->where('status', SubscriptionPlanStatus::SoldOut->value)->count()), 'icon' => '⊘', 'hint' => 'Shown but not for sale'],
            ],
            'fields' => [
                self::field('name', 'Plan name', 'Identity', 'text', ['required', 'string', 'max:180']),
                self::field('plan_key', 'Plan key', 'Identity', 'text', ['required', 'string', 'max:64']),
                self::field('subscription_group_id', 'Group', 'Identity', 'select', ['nullable', 'integer', 'exists:subscription_groups,id'], ['options' => SubscriptionGroup::query()->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all()]),
                self::field('product_type', 'Product type', 'Identity', 'select', ['required', 'string', 'max:32'], ['options' => ['marketplace_access' => 'Marketplace access'], 'default' => 'marketplace_access']),
                self::field('tier_key', 'Tier key', 'Identity', 'text', ['nullable', 'string', 'max:64']),

                self::field('billing_interval', 'Billing interval', 'Pricing', 'select', ['required', 'in:weekly,monthly,quarterly'], ['options' => $intervals, 'default' => 'monthly']),
                self::field('duration_count', 'Term count', 'Pricing', 'number', ['required', 'integer', 'min:1'], ['default' => 1, 'help' => 'How many billing intervals the term lasts.']),
                self::field('price_minor', 'Price (minor units)', 'Pricing', 'number', ['required', 'integer', 'min:0'], ['help' => 'Stored in minor units, e.g. 150000 = ₦1,500.00.']),
                self::field('currency', 'Currency', 'Pricing', 'text', ['required', 'string', 'size:3'], ['default' => 'NGN']),
                self::field('discount', 'Discount (%)', 'Pricing', 'decimal', ['nullable', 'numeric', 'min:0', 'max:100']),
                self::field('bonus', 'Welcome bonus', 'Pricing', 'decimal', ['nullable', 'numeric', 'min:0']),

                self::field('max_review_tasks', 'Review task limit', 'Limits', 'number', ['nullable', 'integer', 'min:0']),
                self::field('max_ad_shares', 'Ad share limit', 'Limits', 'number', ['nullable', 'integer', 'min:0']),
                self::field('daily_task_limit', 'Daily task limit', 'Limits', 'number', ['nullable', 'integer', 'min:0']),
                self::field('task_reward_minor', 'Reward per review (minor)', 'Limits', 'number', ['nullable', 'integer', 'min:0']),
                self::field('minimum_withdrawal_minor', 'Minimum withdrawal (minor)', 'Limits', 'number', ['nullable', 'integer', 'min:0']),
                self::field('daily_revenue_minor', 'Daily earnings cap (minor)', 'Limits', 'number', ['nullable', 'integer', 'min:0']),
                self::field('eligible_app_store', 'Eligible store', 'Limits', 'text', ['nullable', 'string', 'max:100']),
                self::field('eligible_app_category', 'Eligible category', 'Limits', 'text', ['nullable', 'string', 'max:100']),

                // Same controls as the Flutter plan editor: seven weekday checks
                // (or "Any day"), and the three-generation referral schedule for
                // subscription payments and app review rewards.
                self::field('withdrawal_days', 'Withdrawal days', 'Payouts', 'days', ['nullable', 'array'], [
                    'options' => self::WEEKDAYS,
                    'any' => 'daily',
                    'help' => 'Days a member on this plan can request a withdrawal. "Any day" allows every day and overrides the weekday picks.',
                ]),

                self::field('subscription_referral_tiers', 'Subscription referral rates (%)', 'Referrals', 'rates', ['nullable', 'array'], [
                    'levels' => ['1' => 'Level 1', '2' => 'Level 2', '3' => 'Level 3'],
                    'default' => ['1' => 10, '2' => 4, '3' => 1],
                    'help' => 'Share of each subscription payment paid to the referrer at that generation. Level 1 also feeds the legacy single-rate column.',
                ]),
                self::field('task_referral_tiers', 'App review referral rates (%)', 'Referrals', 'rates', ['nullable', 'array'], [
                    'levels' => ['1' => 'Level 1', '2' => 'Level 2', '3' => 'Level 3'],
                    'default' => ['1' => 10, '2' => 5, '3' => 2],
                    'help' => 'Share of each app review reward paid to the referrer at that generation.',
                ]),

                self::field('features', 'Feature details (JSON)', 'Features', 'json', ['nullable', 'string'], [
                    'help' => 'Optional object rendered on the package card, e.g. {"daily_revenue_label":"10"}.',
                ]),

                self::field('is_active', 'Available for purchase', 'Visibility', 'toggle', ['boolean']),
                self::field('status', 'Availability', 'Visibility', 'select', ['required', 'in:restocked,limited,sold_out'], [
                    'options' => self::planStatusChoicesLabels(),
                    'default' => SubscriptionPlanStatus::Restocked->value,
                    'help' => 'Restocked is the normal sale. Limited flags the package in the app but keeps it purchasable; sold out refuses the purchase and tells members to choose another package.',
                ]),
                self::field('is_special', 'Featured plan', 'Visibility', 'toggle', ['boolean']),
                self::field('addons', 'Requires add-on', 'Visibility', 'toggle', ['boolean'], ['help' => 'Plan only unlocks package add-ons when switched on.']),
            ],
            // Listing-page actions that pick one of several values (the status
            // toggle would only express two). consoles.js renders the control
            // from the card's `status` block and posts here.
            'actions' => [
                'status' => [
                    'label' => 'Availability',
                    'column' => 'status',
                    'options' => array_keys(self::planStatusChoices()),
                    'messages' => [
                        SubscriptionPlanStatus::Restocked->value => 'Plan restocked: the app shows it normally again.',
                        SubscriptionPlanStatus::Limited->value => 'Plan marked limited: the app flags it, but members can still subscribe.',
                        SubscriptionPlanStatus::SoldOut->value => 'Plan marked sold out: members see the tag and cannot subscribe.',
                    ],
                ],
            ],
            'prepare' => static fn (array $data, ?SubscriptionPlan $existing = null): array => self::prepareSubscriptionPlan($data, $existing),
            'after_save' => static function (SubscriptionPlan $plan, array $data): void {
                if (! array_key_exists('features', $data)) {
                    return;
                }

                $plan->features()->delete();
                foreach (is_array($data['features']) ? $data['features'] : [] as $key => $value) {
                    $featureKey = is_string($key) ? $key : 'feature_'.($key + 1);
                    $plan->features()->create([
                        'feature_key' => $featureKey,
                        'label' => ucwords(str_replace('_', ' ', $featureKey)),
                        'value' => $value,
                    ]);
                }
            },
        ];
    }

    // -----------------------------------------------------------------------
    // Subscription plan availability
    // -----------------------------------------------------------------------

    /**
     * The three availability states, in the order the console lists them.
     *
     * @return array<string, array{label: string, tone: string, hint: string}>
     */
    private static function planStatusChoices(): array
    {
        return [
            SubscriptionPlanStatus::Restocked->value => [
                'label' => 'Restocked',
                'tone' => 'green',
                'hint' => 'Normal sale. The app shows the plan with no availability notice.',
            ],
            SubscriptionPlanStatus::Limited->value => [
                'label' => 'Limited',
                'tone' => 'gold',
                'hint' => 'The app shows a warning sign in the corner of the card; members can still subscribe.',
            ],
            SubscriptionPlanStatus::SoldOut->value => [
                'label' => 'Sold out',
                'tone' => 'red',
                'hint' => 'The app shows a sold-out tag and refuses the purchase; current members keep their package.',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function planStatusChoicesLabels(): array
    {
        return array_map(static fn (array $choice): string => $choice['label'], self::planStatusChoices());
    }

    /**
     * The card's availability control: the current state plus the three
     * options the dialog offers.
     *
     * @return array<string, mixed>
     */
    private static function planStatusCard(SubscriptionPlan $plan): array
    {
        $choices = self::planStatusChoices();
        $current = $plan->status instanceof SubscriptionPlanStatus
            ? $plan->status->value
            : (string) $plan->status;
        $current = isset($choices[$current]) ? $current : SubscriptionPlanStatus::Restocked->value;

        return [
            'key' => 'status',
            'label' => 'Availability',
            'value' => $current,
            'value_label' => $choices[$current]['label'],
            'tone' => $choices[$current]['tone'],
            'options' => array_map(
                static fn (string $value, array $choice): array => [
                    'value' => $value,
                    'label' => $choice['label'],
                    'tone' => $choice['tone'],
                    'hint' => $choice['hint'],
                ],
                array_keys($choices),
                array_values($choices),
            ),
        ];
    }

    // -----------------------------------------------------------------------
    // Package add-ons
    // -----------------------------------------------------------------------

    private static function addons(): array
    {
        $intervals = [];
        foreach (BillingInterval::cases() as $case) {
            $intervals[$case->value] = Str::headline($case->value);
        }

        return [
            'key' => 'package-addons',
            'label' => 'Package addons',
            'noun' => 'add-on',
            'eyebrow' => 'Packages & rewards',
            'title' => 'Package addons',
            'subtitle' => 'Optional proxy packages sold on top of a subscription plan, and who is entitled to use them.',
            'icon' => '◧',
            'model' => PackageAddon::class,
            'deletable' => true,
            'creatable' => true,
            'search' => ['name', 'addon_key'],
            'search_placeholder' => 'Search add-ons by name or key…',
            'default_sort' => 'newest',
            'sorts' => [
                'newest' => 'Newest first',
                'name' => 'Name A → Z',
                'price' => 'Price: low → high',
                'users' => 'Most customers',
            ],
            'filters' => [
                ['key' => 'plan', 'label' => 'Plan', 'options' => SubscriptionPlan::query()->orderBy('name')->pluck('name', 'id')->all()],
                ['key' => 'active', 'label' => 'Availability', 'options' => ['1' => 'Available', '0' => 'Disabled']],
            ],
            'delete_blocker' => static fn (PackageAddon $addon): ?string => $addon->purchases()->exists()
                ? 'This add-on has recorded entitlements. Disable it instead — deleting it would break purchased access.'
                : null,
            'query' => static fn (): Builder => PackageAddon::query()->with('plan:id,name')->withCount(['purchases', 'trialCredits']),
            'apply' => static function (Builder $query, array $f): void {
                $query->when(($f['plan'] ?? '') !== '', fn (Builder $q) => $q->where('subscription_plan_id', (int) $f['plan']))
                    ->when(($f['active'] ?? '') !== '', fn (Builder $q) => $q->where('is_active', $f['active'] === '1'));

                match ($f['sort'] ?? 'newest') {
                    'name' => $query->orderByRaw('LOWER(name)'),
                    'price' => $query->orderBy('price_minor'),
                    'users' => $query->orderByDesc('purchases_count'),
                    default => $query->orderByDesc('created_at')->orderByDesc('id'),
                };
            },
            // The trial field is optional in the form; an empty box means "no
            // trial", never NULL, because the column is a plain integer.
            'prepare' => static function (array $data): array {
                // Only when the form sent it: a partial save that never mentions
                // the trial must not silently switch it off.
                if (array_key_exists('trial_days', $data)) {
                    $data['trial_days'] = max(0, (int) $data['trial_days']);
                }

                return $data;
            },
            'card' => static function (PackageAddon $addon): array {
                $currency = strtoupper((string) ($addon->currency ?: 'USD'));
                $interval = (string) $addon->billing_interval;

                return [
                    'title' => (string) $addon->name,
                    'subtitle' => trim(($addon->addon_key ?: 'no-key').' · '.($addon->plan?->name ?: 'No plan attached'), ' ·'),
                    'media' => null,
                    'initials' => Str::upper(Str::substr((string) $addon->addon_key ?: (string) $addon->name, 0, 2)),
                    'badge' => [
                        'label' => $addon->is_active ? 'Available' : 'Disabled',
                        'tone' => $addon->is_active ? 'green' : 'muted',
                    ],
                    'facts' => [
                        ['label' => 'Price / term', 'value' => self::money((int) $addon->price_minor, $currency).' '.$currency],
                        ['label' => 'Discount', 'value' => number_format((float) $addon->discount, 0).'%'],
                        ['label' => 'Customers', 'value' => number_format((int) ($addon->purchases_count ?? 0))],
                        ['label' => 'Term', 'value' => Str::headline($interval ?: 'monthly').' ×'.max(1, (int) $addon->duration_count)],
                        ['label' => 'Free trial', 'value' => (int) $addon->trial_days > 0 ? (int) $addon->trial_days.' days' : 'Off'],
                        ['label' => 'Trial vouchers', 'value' => number_format((int) ($addon->trial_credits_count ?? 0))],
                    ],
                    'progress' => null,
                    'toggles' => [
                        ['key' => 'is_active', 'label' => 'Available', 'on' => (bool) $addon->is_active],
                    ],
                ];
            },
            'stats' => static fn (): array => [
                ['label' => 'Add-ons', 'value' => number_format(PackageAddon::query()->count()), 'icon' => '◧', 'hint' => 'Catalog packages'],
                ['label' => 'Available', 'value' => number_format(PackageAddon::query()->where('is_active', true)->count()), 'icon' => '✓', 'hint' => 'Visible at checkout'],
                ['label' => 'Entitlements', 'value' => number_format(UserPackageAddon::query()->count()), 'icon' => '☰', 'hint' => 'Recorded purchases'],
                ['label' => 'Customers', 'value' => number_format(UserPackageAddon::query()->distinct()->count('user_id')), 'icon' => '♙', 'hint' => 'Unique buyers'],
            ],
            'fields' => [
                self::field('name', 'Display name', 'Identity', 'text', ['required', 'string', 'max:120']),
                self::field('addon_key', 'Add-on key', 'Identity', 'text', ['required', 'string', 'max:64'], ['help' => 'Stable key copied to purchased entitlements.']),
                self::field('subscription_plan_id', 'Subscription plan', 'Identity', 'select', ['required', 'integer', 'exists:subscription_plans,id'], ['options' => SubscriptionPlan::query()->orderBy('name')->pluck('name', 'id')->all()]),

                self::field('price_minor', 'Price (minor units)', 'Price & term', 'number', ['required', 'integer', 'min:0'], ['help' => 'Stored in minor units, e.g. 1024 = $10.24.']),
                self::field('currency', 'Currency', 'Price & term', 'text', ['required', 'string', 'size:3'], ['default' => 'USD']),
                self::field('billing_interval', 'Billing interval', 'Price & term', 'select', ['required', 'in:weekly,monthly,quarterly,yearly'], ['options' => $intervals + ['yearly' => 'Yearly'], 'default' => 'monthly']),
                self::field('duration_count', 'Term count', 'Price & term', 'number', ['nullable', 'integer', 'min:1'], ['default' => 1]),
                self::field('discount', 'Discount (%)', 'Price & term', 'decimal', ['nullable', 'numeric', 'min:0', 'max:100'], ['default' => 0]),
                self::field('trial_days', 'Free trial (days)', 'Price & term', 'number', ['nullable', 'integer', 'min:0', 'max:90'], [
                    'default' => 0,
                    'help' => 'One free trial per member who joins the plan: 0 switches the offer off. The credit is the discounted price pro-rated over the trial, and the trial is granted once at activation.',
                ]),

                self::field('is_active', 'Available for purchase', 'Visibility', 'toggle', ['boolean'], ['help' => 'Existing entitlements are never changed by this switch.']),
            ],
        ];
    }

    // -----------------------------------------------------------------------
    // Question templates
    // -----------------------------------------------------------------------

    private static function reviewTemplates(): array
    {
        $status = ['draft' => 'Draft', 'published' => 'Published', 'archived' => 'Archived'];

        return [
            'key' => 'review-templates',
            'label' => 'Question templates',
            'noun' => 'template',
            'eyebrow' => 'Platform content',
            'title' => 'Question templates',
            'subtitle' => 'Questionnaire families, the versions customers answer, and how many questions each published version locks in.',
            'icon' => '☰',
            'model' => ReviewTemplate::class,
            'deletable' => false,
            'creatable' => true,
            'search' => ['name', 'template_key', 'description'],
            'search_placeholder' => 'Search templates by name or key…',
            'default_sort' => 'newest',
            'sorts' => [
                'newest' => 'Newest first',
                'name' => 'Name A → Z',
                'versions' => 'Most versions',
            ],
            'filters' => [
                ['key' => 'status', 'label' => 'Status', 'options' => $status],
            ],
            'query' => static fn (): Builder => ReviewTemplate::query()->withCount([
                'versions',
                'versions as published_versions_count' => static fn (Builder $q) => $q->where('status', 'published'),
            ]),
            'apply' => static function (Builder $query, array $f): void {
                $query->when(($f['status'] ?? '') !== '', fn (Builder $q) => $q->where('status', $f['status']));

                match ($f['sort'] ?? 'newest') {
                    'name' => $query->orderByRaw('LOWER(name)'),
                    'versions' => $query->orderByDesc('versions_count'),
                    default => $query->orderByDesc('created_at')->orderByDesc('id'),
                };
            },
            'card' => static function (ReviewTemplate $template): array {
                $status = (string) ($template->status ?: 'draft');

                return [
                    'title' => (string) $template->name,
                    'subtitle' => trim(
                        ($template->template_key ?: 'no-key').' · '.($template->description ? Str::limit($template->description, 70) : 'No description'),
                        ' ·'
                    ),
                    'media' => null,
                    'initials' => Str::upper(Str::substr((string) ($template->template_key ?: $template->name), 0, 2)),
                    'badge' => ['label' => Str::headline($status), 'tone' => self::toneForStatus($status)],
                    'facts' => [
                        ['label' => 'Versions', 'value' => number_format((int) ($template->versions_count ?? 0))],
                        ['label' => 'Published', 'value' => number_format((int) ($template->published_versions_count ?? 0))],
                        ['label' => 'Status', 'value' => Str::headline($status)],
                        ['label' => 'Created', 'value' => $template->created_at?->format('d M Y') ?: '—'],
                    ],
                    'progress' => null,
                    'toggles' => [],
                    'links' => [
                        [
                            'label' => 'Versions & questions',
                            'href' => route('admin.review-templates.versions', $template->id),
                        ],
                    ],
                ];
            },
            'stats' => static fn (): array => [
                ['label' => 'Templates', 'value' => number_format(ReviewTemplate::query()->count()), 'icon' => '☰', 'hint' => 'Questionnaire families'],
                ['label' => 'Published versions', 'value' => number_format(ReviewTemplateVersion::query()->where('status', 'published')->count()), 'icon' => '✓', 'hint' => 'Answerable by customers'],
                ['label' => 'Questions', 'value' => number_format(ReviewQuestion::query()->count()), 'icon' => '☑', 'hint' => 'In the shared bank'],
                ['label' => 'Locked in use', 'value' => number_format(self::lockedQuestionCount()), 'icon' => '⚿', 'hint' => 'Questions in published versions'],
            ],
            'fields' => [
                self::field('name', 'Template name', 'Identity', 'text', ['required', 'string', 'max:180']),
                self::field('template_key', 'Template key', 'Identity', 'text', ['required', 'string', 'max:64', 'unique:review_templates,template_key,{ignore}'], ['help' => 'Stable key used by the mobile app.']),
                self::field('description', 'Description', 'Identity', 'textarea', ['nullable', 'string', 'max:2000']),
                self::field('status', 'Status', 'Visibility', 'select', ['required', 'in:draft,published,archived'], ['options' => $status, 'default' => 'draft']),
            ],
        ];
    }

    // -----------------------------------------------------------------------
    // Review questions
    // -----------------------------------------------------------------------

    /** Answer-type labels, worded exactly like the Flutter admin editor. */
    private static function reviewQuestionTypeLabels(): array
    {
        return [
            ReviewQuestionType::SingleChoice->value => 'Single choice',
            ReviewQuestionType::MultipleChoice->value => 'Multiple choice',
            ReviewQuestionType::Rating->value => 'Rating (1–5)',
            ReviewQuestionType::LongText->value => 'Long text',
            ReviewQuestionType::Confirmation->value => 'Confirmation',
        ];
    }

    private static function reviewQuestions(): array
    {
        $types = self::reviewQuestionTypeLabels();

        return [
            'key' => 'review-questions',
            'label' => 'Review questions',
            'noun' => 'question',
            'eyebrow' => 'Platform content',
            'title' => 'Review questions',
            'subtitle' => 'The shared question bank — prompt, answer type, options and attention checks — reused by every questionnaire version.',
            'icon' => '☑',
            'model' => ReviewQuestion::class,
            'deletable' => true,
            'creatable' => true,
            'search' => ['question_key', 'prompt', 'step_name', 'hint'],
            'search_placeholder' => 'Search prompts, keys or steps…',
            'default_sort' => 'step',
            'sorts' => [
                'step' => 'Step order',
                'newest' => 'Newest first',
                'key' => 'Key A → Z',
            ],
            'filters' => [
                ['key' => 'type', 'label' => 'Type', 'options' => $types],
                ['key' => 'step', 'label' => 'Step', 'options' => self::distinct(ReviewQuestion::class, 'step_name')],
                ['key' => 'attention', 'label' => 'Attention', 'options' => ['1' => 'Attention checks', '0' => 'Standard questions']],
            ],
            'query' => static fn (): Builder => ReviewQuestion::query()->withCount([
                'templateVersionLinks as published_links_count' => static fn (Builder $q) => $q->whereHas(
                    'templateVersion',
                    static fn (Builder $version) => $version->where('status', 'published'),
                ),
            ]),
            'apply' => static function (Builder $query, array $f): void {
                $query->when(($f['type'] ?? '') !== '', fn (Builder $q) => $q->where('type', $f['type']))
                    ->when(($f['step'] ?? '') !== '', fn (Builder $q) => $q->where('step_name', $f['step']))
                    ->when(($f['attention'] ?? '') !== '', fn (Builder $q) => $q->where('is_attention_check', $f['attention'] === '1'));

                match ($f['sort'] ?? 'step') {
                    'newest' => $query->orderByDesc('created_at')->orderByDesc('id'),
                    'key' => $query->orderBy('question_key'),
                    default => $query->orderBy('step_order')->orderBy('question_order')->orderBy('id'),
                };
            },
            'card' => static function (ReviewQuestion $question): array {
                $type = $question->type instanceof ReviewQuestionType
                    ? $question->type
                    : ReviewQuestionType::tryFrom((string) $question->type);
                $optionCount = is_array($question->options) ? count($question->options) : 0;
                $locked = (int) ($question->published_links_count ?? 0) > 0;

                return [
                    'title' => Str::limit((string) ($question->prompt ?: 'Question '.$question->question_key), 96),
                    'subtitle' => trim(($question->question_key ?: 'no-key').' · '.($question->step_name ?: 'No step'), ' ·'),
                    'media' => null,
                    'initials' => Str::upper(Str::substr((string) ($question->question_key ?: 'Q'), 0, 2)),
                    'badge' => [
                        'label' => $type ? (self::reviewQuestionTypeLabels()[$type->value] ?? 'Question') : 'Question',
                        'tone' => $question->is_attention_check ? 'gold' : 'muted',
                    ],
                    'facts' => [
                        ['label' => 'Step', 'value' => (string) ($question->step_name ?: '—')],
                        ['label' => 'Order', 'value' => (int) $question->step_order.'.'.(int) $question->question_order],
                        ['label' => 'Options', 'value' => $optionCount > 0 ? number_format($optionCount) : 'None'],
                        ['label' => 'Public versions', 'value' => $locked ? 'Locked' : 'Free to edit'],
                    ],
                    'progress' => null,
                    'toggles' => [
                        ['key' => 'is_attention_check', 'label' => 'Attention check', 'on' => (bool) $question->is_attention_check],
                    ],
                ];
            },
            'stats' => static fn (): array => [
                ['label' => 'Questions', 'value' => number_format(ReviewQuestion::query()->count()), 'icon' => '☑', 'hint' => 'In the shared bank'],
                ['label' => 'Steps', 'value' => number_format(ReviewQuestion::query()->distinct()->count('step_name')), 'icon' => '≡', 'hint' => 'Sections in use'],
                ['label' => 'Attention checks', 'value' => number_format(ReviewQuestion::query()->where('is_attention_check', true)->count()), 'icon' => '◉', 'hint' => 'Rushed-answer traps'],
                ['label' => 'Locked', 'value' => number_format(self::lockedQuestionCount()), 'icon' => '⚿', 'hint' => 'Frozen in a published version'],
            ],
            'fields' => [
                // Same shape as the Flutter editor: the key is fixed once the
                // question exists, the type drives the answer controls, and the
                // 1–5 scale of a rating question is never typed by hand.
                // `generate` makes consoles.js prefill the field with a fresh
                // random key every time the New question dialog opens; the value
                // stays editable because it ends up in API payloads.
                self::field('question_key', 'Question key', 'Identity', 'text', ['required', 'string', 'max:64', 'unique:review_questions,question_key,{ignore}'], [
                    'help' => 'Auto-filled with a new random key each time you create a question. Lowercase letters, numbers and dashes; cannot change later.',
                    'createOnly' => true,
                    'generate' => 'question-key',
                ]),
                self::field('step_name', 'Step / section', 'Identity', 'text', ['required', 'string', 'max:120'], ['default' => 'App experience']),
                self::field('step_order', 'Step number', 'Identity', 'number', ['required', 'integer', 'min:0', 'max:65535'], ['default' => 1]),
                self::field('question_order', 'Order in step', 'Identity', 'number', ['required', 'integer', 'min:0', 'max:65535'], ['default' => 1]),

                self::field('prompt', 'Question prompt', 'Copy', 'textarea', ['required', 'string', 'max:2000']),
                self::field('hint', 'Helper text', 'Copy', 'textarea', ['nullable', 'string', 'max:2000'], ['help' => 'Optional line shown under the prompt.']),

                self::field('type', 'Answer type', 'Answers', 'choice', ['required', 'in:'.implode(',', array_keys($types))], ['options' => $types, 'default' => 'single_choice', 'help' => 'Changes the option rows and the required-answer control below.']),
                self::field('options', 'Answer options', 'Answers', 'repeater', ['nullable', 'array', 'max:20'], ['help' => 'At least two options for single and multiple choice. Ignored by rating, long text and confirmation.']),

                self::field('is_attention_check', 'Attention check', 'Quality', 'toggle', ['boolean'], ['help' => 'Require a specific answer stated in the question prompt.']),
                // The label and hint of this control are redrawn from the type.
                self::field('attention_check_answer', 'Required answer', 'Quality', 'attention', ['nullable']),
            ],
            'prepare' => static fn (array $data, ?ReviewQuestion $existing = null): array => self::prepareReviewQuestion($data, $existing),
            'update_blocker' => static fn (ReviewQuestion $question): ?string => self::questionLocked($question)
                ? 'This question is part of a published questionnaire version. Build a new version to change it.'
                : null,
            'delete_blocker' => static fn (ReviewQuestion $question): ?string => self::questionLocked($question)
                ? 'This question is part of a published questionnaire version, so it cannot be deleted.'
                : null,
        ];
    }

    // -----------------------------------------------------------------------
    // App versions
    // -----------------------------------------------------------------------

    private static function appVersions(): array
    {
        $platforms = ['android' => 'Android', 'ios' => 'iOS'];
        $statuses = ['live' => 'Live', 'scheduled' => 'Scheduled', 'draft' => 'Draft', 'inactive' => 'Inactive'];

        return [
            'key' => 'app-versions',
            'label' => 'App versions',
            'noun' => 'release',
            'eyebrow' => 'Configuration',
            'title' => 'App versions',
            'subtitle' => 'Every Android and iOS release, the build the app insists on, and which versions answer update checks.',
            'icon' => '⇪',
            'model' => AppVersion::class,
            'deletable' => true,
            'creatable' => true,
            'search' => ['version_name', 'title', 'release_notes'],
            'search_placeholder' => 'Search releases by version, title or notes…',
            'default_sort' => 'newest',
            'sorts' => [
                'newest' => 'Newest build',
                'oldest' => 'Oldest build',
                'version' => 'Version name',
            ],
            'filters' => [
                ['key' => 'status', 'label' => 'Status', 'options' => $statuses],
                ['key' => 'platform', 'label' => 'Platform', 'options' => $platforms],
            ],
            'query' => static fn (): Builder => AppVersion::query()->with('creator:id,full_name'),
            'apply' => static function (Builder $query, array $f): void {
                $query->when(($f['platform'] ?? '') !== '', fn (Builder $q) => $q->where('platform', $f['platform']));

                $now = now();
                match ($f['status'] ?? '') {
                    'live' => $query->where('is_active', true)->whereNotNull('published_at')->where('published_at', '<=', $now),
                    'scheduled' => $query->where('is_active', true)->where('published_at', '>', $now),
                    'draft' => $query->whereNull('published_at'),
                    'inactive' => $query->where('is_active', false)->whereNotNull('published_at'),
                    default => null,
                };

                match ($f['sort'] ?? 'newest') {
                    'oldest' => $query->orderBy('build_number')->orderBy('id'),
                    'version' => $query->orderByDesc('version_name')->orderByDesc('build_number'),
                    default => $query->orderByDesc('build_number')->orderByDesc('id'),
                };
            },
            'card' => static function (AppVersion $version): array {
                $status = self::versionStatus($version);

                return [
                    'title' => 'v'.$version->version_name.' · '.Str::headline((string) $version->platform),
                    'subtitle' => $version->title ?: Str::limit((string) ($version->release_notes ?: 'No release notes'), 70),
                    'media' => null,
                    'initials' => (string) $version->platform === 'ios' ? 'iOS' : 'APK',
                    'badge' => ['label' => Str::headline($status), 'tone' => self::toneForStatus($status)],
                    'facts' => [
                        ['label' => 'Build', 'value' => '#'.number_format((int) $version->build_number)],
                        ['label' => 'Minimum build', 'value' => (int) $version->minimum_supported_build > 0 ? '#'.number_format((int) $version->minimum_supported_build) : 'None'],
                        ['label' => 'Published', 'value' => $version->published_at?->format('d M Y H:i') ?: 'Not scheduled'],
                        ['label' => 'Policy', 'value' => $version->force_update ? 'Force update' : 'Optional update'],
                    ],
                    'progress' => null,
                    'toggles' => [
                        ['key' => 'is_active', 'label' => 'Live', 'on' => (bool) $version->is_active],
                        ['key' => 'force_update', 'label' => 'Force update', 'on' => (bool) $version->force_update],
                    ],
                    'links' => array_values(array_filter([
                        $version->direct_download_path ? ['label' => 'APK file', 'href' => Media::url($version->direct_download_path)] : null,
                        $version->direct_download_url ? ['label' => 'Download', 'href' => $version->direct_download_url, 'external' => true] : null,
                        $version->play_store_url ? ['label' => 'Play Store', 'href' => $version->play_store_url, 'external' => true] : null,
                        $version->app_store_url ? ['label' => 'App Store', 'href' => $version->app_store_url, 'external' => true] : null,
                    ])),
                ];
            },
            'stats' => static fn (): array => [
                ['label' => 'Releases', 'value' => number_format(AppVersion::query()->count()), 'icon' => '⇪', 'hint' => 'All platforms'],
                ['label' => 'Live Android', 'value' => number_format(self::liveVersionQuery('android')->count()), 'icon' => '▶', 'hint' => 'Serving update checks'],
                ['label' => 'Live iOS', 'value' => number_format(self::liveVersionQuery('ios')->count()), 'icon' => '▶', 'hint' => 'Serving update checks'],
                ['label' => 'Force update', 'value' => number_format(AppVersion::query()->where('force_update', true)->where('is_active', true)->count()), 'icon' => '!', 'hint' => 'Blocks older builds'],
            ],
            'fields' => [
                self::field('platform', 'Platform', 'Release', 'select', ['required', 'in:android,ios'], ['options' => $platforms, 'default' => 'android']),
                self::field('version_name', 'Version name', 'Release', 'text', ['required', 'string', 'max:32'], ['default' => '', 'help' => 'Shown to users, e.g. 1.4.0.']),
                self::field('build_number', 'Build number', 'Release', 'number', ['required', 'integer', 'min:1', 'max:4294967295'], ['help' => 'Must increase with every release for the same platform.']),
                self::field('minimum_supported_build', 'Minimum supported build', 'Release', 'number', ['required', 'integer', 'min:0', 'max:4294967295'], ['default' => 0, 'help' => 'Older builds are told to update.']),
                self::field('title', 'Release title', 'Release', 'text', ['nullable', 'string', 'max:180']),
                self::field('release_notes', 'Release notes', 'Release', 'textarea', ['nullable', 'string', 'max:5000']),

                self::field('direct_download_url', 'Direct download URL', 'Distribution', 'url', ['nullable', 'url', 'max:2048']),
                // The upload stores into `direct_download_path` on the public disk
                // (same column, folder and limit as the admin API); both surfaces
                // share `app-releases/`, so a release uploaded from either one is
                // served by `/download/android` and the update check.
                // `extension` pins the stored file's name: an APK is a ZIP
                // container, so letting `store()` name it after the sniffed MIME
                // type writes a `.zip` on hosts that report `application/zip`.
                self::field('apk', 'Android APK', 'Distribution', 'file', Uploads::apkRules(), [
                    'column' => 'direct_download_path',
                    'disk' => 'public',
                    'directory' => 'app-releases',
                    'extension' => Uploads::APK_EXTENSION,
                    'accept' => '.apk',
                    'removeField' => 'remove_apk',
                    'help' => 'Upload the signed .apk (max 200 MB); it is stored with its .apk name. Leave empty to keep the attached file. Served by /download/android.',
                    'showWhen' => ['field' => 'platform', 'values' => ['android']],
                ]),
                self::field('play_store_url', 'Google Play URL', 'Distribution', 'url', ['nullable', 'url', 'max:2048']),
                self::field('app_store_url', 'App Store URL', 'Distribution', 'url', ['nullable', 'url', 'max:2048']),

                self::field('is_active', 'Active', 'Policy', 'toggle', ['boolean'], ['help' => 'Inactive releases are hidden from update checks.']),
                self::field('force_update', 'Force update', 'Policy', 'toggle', ['boolean'], ['help' => 'Require builds below the minimum to update before using the app.']),
                self::field('published_at', 'Publish at', 'Policy', 'datetime', ['nullable', 'date'], ['help' => 'Leave empty for a draft, pick a future time to schedule the rollout.']),
            ],
        ];
    }

    // -----------------------------------------------------------------------
    // Ranking levels
    // -----------------------------------------------------------------------

    private static function rankLevels(): array
    {
        return [
            'key' => 'rank-levels',
            'label' => 'Ranking levels',
            'noun' => 'level',
            'eyebrow' => 'Packages & rewards',
            'title' => 'Ranking levels',
            'subtitle' => 'Referral qualification thresholds and the monthly reward each ranking level pays out.',
            'icon' => '★',
            'model' => UserRankLevel::class,
            'area' => 'content.rank-levels',
            'deletable' => false,
            'creatable' => true,
            'search' => ['name'],
            'search_placeholder' => 'Search levels by name…',
            'default_sort' => 'level',
            'sorts' => [
                'level' => 'Level number',
                'reward' => 'Highest reward',
                'order' => 'Display order',
            ],
            'filters' => [
                ['key' => 'active', 'label' => 'Availability', 'options' => ['1' => 'Active only', '0' => 'Paused only']],
            ],
            'query' => static fn (): Builder => UserRankLevel::query()->withCount('qualifications'),
            'apply' => static function (Builder $query, array $f): void {
                $query->when(($f['active'] ?? '') !== '', fn (Builder $q) => $q->where('is_active', $f['active'] === '1'));

                match ($f['sort'] ?? 'level') {
                    'reward' => $query->orderByDesc('monthly_reward_usd'),
                    'order' => $query->orderBy('sort_order')->orderBy('level'),
                    default => $query->orderBy('level'),
                };
            },
            'card' => static function (UserRankLevel $level): array {
                $months = (int) $level->reward_duration_months;
                $icon = trim((string) $level->icon);

                return [
                    'title' => 'Level '.$level->level.' · '.$level->name,
                    'subtitle' => 'Qualifies at '.number_format((int) $level->minimum_subscribed_referrals).' subscribed referrals · $'
                        .number_format((float) $level->minimum_referral_cash_inflow_usd, 2).' referred inflow',
                    'media' => null,
                    'initials' => ($icon !== '' && Str::length($icon) <= 4 && ! Str::startsWith($icon, ['http://', 'https://']))
                        ? $icon
                        : Str::upper(Str::substr((string) $level->name, 0, 2)),
                    'badge' => [
                        'label' => $level->is_active ? 'Active' : 'Paused',
                        'tone' => $level->is_active ? 'green' : 'muted',
                    ],
                    'facts' => [
                        ['label' => 'Monthly reward', 'value' => '$'.number_format((float) $level->monthly_reward_usd, 2)],
                        ['label' => 'Duration', 'value' => number_format($months).' month'.($months === 1 ? '' : 's')],
                        ['label' => 'Qualified users', 'value' => number_format((int) ($level->qualifications_count ?? 0))],
                        ['label' => 'Display order', 'value' => number_format((int) $level->sort_order)],
                    ],
                    'progress' => null,
                    'toggles' => [
                        ['key' => 'is_active', 'label' => 'Active', 'on' => (bool) $level->is_active],
                    ],
                ];
            },
            'stats' => static fn (): array => [
                ['label' => 'Levels', 'value' => number_format(UserRankLevel::query()->count()), 'icon' => '★', 'hint' => 'Ranking ladder'],
                ['label' => 'Active', 'value' => number_format(UserRankLevel::query()->where('is_active', true)->count()), 'icon' => '✓', 'hint' => 'Paying rewards'],
                ['label' => 'Paused', 'value' => number_format(UserRankLevel::query()->where('is_active', false)->count()), 'icon' => '⊘', 'hint' => 'Hidden from qualification'],
                ['label' => 'Monthly payout', 'value' => '$'.number_format((float) UserRankLevel::query()->where('is_active', true)->sum('monthly_reward_usd'), 2), 'icon' => '$', 'hint' => 'If every active level qualified'],
            ],
            'fields' => [
                self::field('level', 'Level number', 'Identity', 'number', ['required', 'integer', 'min:1', 'max:255', 'unique:user_rank_levels,level,{ignore}'], ['help' => 'Unique position on the ladder.']),
                self::field('name', 'Level name', 'Identity', 'text', ['required', 'string', 'max:60']),
                self::field('icon', 'Icon', 'Identity', 'text', ['nullable', 'string', 'max:500'], ['help' => 'Emoji or image URL shown beside the level.']),

                self::field('minimum_subscribed_referrals', 'Minimum subscribed referrals', 'Qualification', 'number', ['required', 'integer', 'min:0'], ['default' => 0]),
                self::field('minimum_referral_cash_inflow_usd', 'Minimum referred inflow (USD)', 'Qualification', 'decimal', ['required', 'numeric', 'min:0'], ['default' => 0]),
                self::field('minimum_user_cash_inflow_usd', 'Minimum personal inflow (USD)', 'Qualification', 'decimal', ['required', 'numeric', 'min:0'], ['default' => 0]),

                self::field('monthly_reward_usd', 'Monthly reward (USD)', 'Reward', 'decimal', ['required', 'numeric', 'min:0'], ['default' => 0]),
                self::field('reward_duration_months', 'Reward duration (months)', 'Reward', 'number', ['required', 'integer', 'min:1', 'max:255'], ['default' => 1]),

                self::field('sort_order', 'Display order', 'Visibility', 'number', ['required', 'integer', 'min:0', 'max:255'], ['default' => 0]),
                self::field('is_active', 'Active', 'Visibility', 'toggle', ['boolean'], ['help' => 'Paused levels stop qualifying new users and stop paying.']),
            ],
        ];
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * @param  array<int, string>  $rules
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function field(string $name, string $label, string $group, string $type = 'text', array $rules = [], array $extra = []): array
    {
        return array_merge([
            'name' => $name,
            'label' => $label,
            'group' => $group,
            'type' => $type,
            'rules' => $rules,
            'required' => in_array('required', $rules, true),
        ], $extra);
    }

    /**
     * Distinct values of a column, used to build filter options.
     *
     * @return array<string, string>
     */
    private static function distinct(string $model, string $column): array
    {
        /** @var Model $instance */
        $instance = new $model();

        return $instance->newQuery()
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->distinct()
            ->orderBy($column)
            ->pluck($column, $column)
            ->map(static fn ($value): string => (string) $value)
            ->all();
    }

    /** Canonical weekday names accepted by WithdrawalSchedule. */
    private const WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    /** Tokens WithdrawalSchedule reads as "every day". */
    private const ANY_DAY_TOKENS = ['daily', 'any', 'anytime', 'everyday', 'every_day'];

    /** Short card label for a withdrawal schedule: "Any day", "Mon, Thu". */
    private static function describeWithdrawalDays(mixed $days): string
    {
        $tokens = is_array($days) ? array_values(array_filter(array_map(
            static fn ($day): string => is_scalar($day) ? trim((string) $day) : '',
            $days,
        ), static fn (string $day): bool => $day !== '')) : [];

        if ($tokens === []) {
            return 'Any day';
        }

        foreach ($tokens as $token) {
            if (in_array(mb_strtolower($token), self::ANY_DAY_TOKENS, true)) {
                return 'Any day';
            }
        }

        return implode(', ', $tokens);
    }

    /** Level 1 of a referral schedule as "12.5%", falling back to the legacy column. */
    private static function describeReferralRate(SubscriptionPlan $plan, string $tiersColumn, string $legacyColumn): string
    {
        $tiers = $plan->getAttribute($tiersColumn);
        $rate = is_array($tiers) && array_key_exists('1', $tiers)
            ? $tiers['1']
            : $plan->getAttribute($legacyColumn);

        return rtrim(rtrim(number_format((float) $rate, 2, '.', ''), '0'), '.').'%';
    }

    /**
     * Plans carry two JSON columns the generic field types could not express:
     * `withdrawal_days` (a list of weekday names) and the two three-generation
     * referral schedules. They are normalised here so the console form and the
     * API accept the same payloads.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function prepareSubscriptionPlan(array $data, ?SubscriptionPlan $existing = null): array
    {
        if (array_key_exists('withdrawal_days', $data)) {
            $data['withdrawal_days'] = self::normaliseWithdrawalDays($data['withdrawal_days']);
        }

        // A new plan always gets both schedules (the API does the same); an edit
        // only rewrites the ones the form actually posted.
        foreach ([
            'subscription_referral_tiers' => ['subscription_referral_percent', ['1' => 10.0, '2' => 4.0, '3' => 1.0]],
            'task_referral_tiers' => ['task_referral_percent', ['1' => 10.0, '2' => 5.0, '3' => 2.0]],
        ] as $column => [$legacyColumn, $defaults]) {
            $posted = array_key_exists($column, $data);

            if (! $posted && $existing !== null) {
                continue;
            }

            $stored = $existing?->getAttribute($column);
            $tiers = self::normaliseReferralTiers($data[$column] ?? [], is_array($stored) ? $stored : $defaults, $defaults);

            $data[$column] = $tiers;
            // Level 1 doubles as the legacy single-rate column older screens read.
            $data[$legacyColumn] = $tiers['1'];
        }

        return $data;
    }

    /**
     * Weekday names in canonical casing; "any day" collapses the whole schedule
     * to `['daily']`, which WithdrawalSchedule always allows.
     *
     * @return array<int, string>|null
     */
    private static function normaliseWithdrawalDays(mixed $raw): ?array
    {
        $days = [];
        $extra = [];

        foreach (is_array($raw) ? $raw : [] as $value) {
            $token = trim(is_scalar($value) ? (string) $value : '');
            $day = mb_strtolower($token);

            if ($day === '') {
                continue;
            }

            if (in_array($day, self::ANY_DAY_TOKENS, true)) {
                return ['daily'];
            }

            $matched = false;
            foreach (self::WEEKDAYS as $weekday) {
                if ($day === mb_strtolower($weekday)) {
                    $days[] = $weekday;
                    $matched = true;
                    break;
                }
            }

            // Schedules written through the API ("monthly 28th", "month end")
            // are not weekday names; keep them instead of silently dropping them.
            if (! $matched) {
                $extra[] = $day;
            }
        }

        $days = array_values(array_unique($days));

        // Store Monday → Sunday regardless of the click order.
        usort($days, static fn (string $left, string $right): int => array_search($left, self::WEEKDAYS, true) <=> array_search($right, self::WEEKDAYS, true));

        $days = array_merge($days, array_values(array_unique($extra)));

        return $days === [] ? null : $days;
    }

    /**
     * Three levels keyed "1".."3" as floats; a missing level keeps its stored
     * (or default) percentage instead of silently becoming zero.
     *
     * @param  array<string, mixed>  $fallback
     * @param  array<string, float>  $defaults
     * @return array<string, float>
     */
    private static function normaliseReferralTiers(mixed $raw, array $fallback, array $defaults): array
    {
        $input = is_array($raw) ? $raw : [];
        $tiers = [];

        foreach (array_keys($defaults) as $level) {
            $key = (string) $level;
            $value = $input[$key] ?? null;

            if ($value === null || $value === '') {
                $previous = $fallback[$key] ?? $defaults[$key];
                $tiers[$key] = is_numeric($previous) ? (float) $previous : $defaults[$key];

                continue;
            }

            // Validation already rejects non-numeric and out-of-range values.
            $tiers[$key] = is_numeric($value) ? (float) $value : $defaults[$key];
        }

        return $tiers;
    }

    /**
     * Turn the console's typed inputs into the column values the app expects.
     *
     * Mirrors the Flutter question editor: choice questions own their option
     * list, a rating question always uses the 1–5 scale, and the attention
     * answer is stored in the shape the chosen type needs — a label, a list of
     * labels, a rating, a boolean, or a contains-phrase rule. Keys that were not
     * submitted at all are left alone so partial updates keep working.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function prepareReviewQuestion(array $data, ?ReviewQuestion $existing = null): array
    {
        $type = ReviewQuestionType::tryFrom((string) ($data['type'] ?? '')) ?? ReviewQuestionType::SingleChoice;
        $isChoice = in_array($type, [ReviewQuestionType::SingleChoice, ReviewQuestionType::MultipleChoice], true);

        $options = [];

        if (array_key_exists('options', $data)) {
            foreach (is_array($data['options']) ? $data['options'] : [] as $option) {
                $value = is_scalar($option) ? trim((string) $option) : '';
                if ($value !== '' && ! in_array($value, $options, true)) {
                    $options[] = $value;
                }
            }

            if ($isChoice && count($options) < 2) {
                throw ValidationException::withMessages(['options' => 'Add at least two answer options.']);
            }

            $data['options'] = $isChoice ? $options : null;
        }

        if (array_key_exists('type', $data)) {
            // The scale is derived, but any other setting (a risk option index
            // list set from the legacy editor, say) survives the change.
            $settings = $existing !== null && is_array($existing->settings) ? $existing->settings : [];

            if ($type === ReviewQuestionType::Rating) {
                $settings['scale'] = ['min' => 1, 'max' => 5];
            } else {
                unset($settings['scale']);
            }

            $data['settings'] = $settings;
        }

        $touched = array_key_exists('type', $data)
            || array_key_exists('is_attention_check', $data)
            || array_key_exists('attention_check_answer', $data);

        if ($touched) {
            $attention = filter_var($data['is_attention_check'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $data['attention_check_answer'] = $attention
                ? self::reviewQuestionAttentionAnswer($type, $data['attention_check_answer'] ?? null, $options)
                : null;
        }

        return $data;
    }

    /**
     * The typed attention answer, or a 422 when it cannot match the question.
     *
     * @param  array<int, string>  $options
     */
    private static function reviewQuestionAttentionAnswer(ReviewQuestionType $type, mixed $raw, array $options): mixed
    {
        $value = is_scalar($raw) ? trim((string) $raw) : '';

        if ($value === '') {
            throw ValidationException::withMessages([
                'attention_check_answer' => 'Set the required answer for this attention check.',
            ]);
        }

        $mismatch = static fn (): ValidationException => ValidationException::withMessages([
            'attention_check_answer' => 'The required answer has to match the answer type and its options.',
        ]);

        return match ($type) {
            ReviewQuestionType::SingleChoice => in_array($value, $options, true) ? $value : throw $mismatch(),
            ReviewQuestionType::MultipleChoice => (static function () use ($value, $options, $mismatch): array {
                $answers = array_values(array_filter(
                    array_map('trim', explode(',', $value)),
                    static fn (string $answer): bool => $answer !== '',
                ));

                if ($answers === [] || array_diff($answers, $options) !== []) {
                    throw $mismatch();
                }

                return $answers;
            })(),
            ReviewQuestionType::Rating => is_numeric($value) && (float) $value >= 1 && (float) $value <= 5
                ? (int) round((float) $value)
                : throw $mismatch(),
            ReviewQuestionType::Confirmation => in_array(mb_strtolower($value), ['1', 'true', 'yes', 'on'], true)
                ? true
                : (in_array(mb_strtolower($value), ['0', 'false', 'no', 'off'], true) ? false : throw $mismatch()),
            ReviewQuestionType::LongText => ['mode' => 'contains', 'phrase' => $value, 'case_sensitive' => false],
        };
    }

    /** Flatten a stored attention answer into the single text box the console shows. */
    private static function reviewQuestionAttentionValue(mixed $raw): string
    {
        if (is_bool($raw)) {
            return $raw ? 'true' : 'false';
        }

        if (is_int($raw) || is_float($raw)) {
            return (string) $raw;
        }

        if (is_array($raw)) {
            if (isset($raw['phrase'])) {
                return (string) $raw['phrase'];
            }

            return implode(', ', array_map(
                static fn ($item): string => is_scalar($item) ? (string) $item : '',
                $raw,
            ));
        }

        return (string) $raw;
    }

    /** A question is frozen once it belongs to a published questionnaire version. */
    private static function questionLocked(ReviewQuestion $question): bool
    {
        return $question->templateVersionLinks()
            ->whereHas('templateVersion', static fn (Builder $query) => $query->where('status', 'published'))
            ->exists();
    }

    private static function lockedQuestionCount(): int
    {
        return ReviewTemplateVersionQuestion::query()
            ->whereHas('templateVersion', static fn (Builder $query) => $query->where('status', 'published'))
            ->distinct()
            ->count('review_question_id');
    }

    /** live / scheduled / draft / inactive, derived the same way the filters are. */
    public static function versionStatus(AppVersion $version): string
    {
        if ($version->published_at === null) {
            return 'draft';
        }

        if (! $version->is_active) {
            return 'inactive';
        }

        return $version->published_at->isFuture() ? 'scheduled' : 'live';
    }

    private static function liveVersionQuery(string $platform): Builder
    {
        return AppVersion::query()
            ->where('platform', $platform)
            ->where('is_active', true)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now());
    }

    public static function toneForStatus(string $status): string
    {
        return match ($status) {
            'active', 'available', 'published', 'live' => 'green',
            'paused', 'pending', 'pending_review', 'under_review', 'draft', 'scheduled' => 'gold',
            'rejected', 'archived', 'ended', 'exhausted', 'inactive', 'disabled' => 'muted',
            default => 'muted',
        };
    }

    public static function money(int $minor, string $currency): string
    {
        return number_format(CurrencyMinorUnits::fromMinor($minor, $currency), CurrencyMinorUnits::precision($currency));
    }

    /**
     * Field values for the editor, from a model instance.
     *
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    public static function valuesFor(Model $model, array $fields): array
    {
        $values = [];

        foreach ($fields as $field) {
            $name = (string) $field['name'];
            $raw = $model->getAttribute($name);

            if ($field['type'] === 'file') {
                // The upload has its own column (`apk` -> `direct_download_path`)
                // and the drawer needs the stored file's name, size and URL.
                $column = (string) ($field['column'] ?? $name);
                $path = $model->getAttribute($column);
                $values[$name] = is_string($path) && trim($path) !== '' ? self::filePayload($path, $field) : null;

                continue;
            }

            if ($field['type'] === 'attention') {
                // The form shows one text control whatever the answer type is.
                $raw = self::reviewQuestionAttentionValue($raw);
            } elseif ($raw instanceof \BackedEnum) {
                $raw = $raw->value;
            } elseif ($raw instanceof \DateTimeInterface) {
                // A `date` field edits a calendar day; the control expects
                // `Y-m-d`, not the datetime-local value every other field uses.
                $raw = $field['type'] === 'date'
                    ? $raw->format('Y-m-d')
                    : $raw->format('Y-m-d\TH:i');
            } elseif (is_array($raw)) {
                $raw = match ($field['type']) {
                    'repeater', 'days' => array_values(array_map(static fn ($item): string => is_scalar($item) ? (string) $item : '', $raw)),
                    'rates' => array_map(static fn ($item) => is_numeric($item) ? (float) $item : null, $raw),
                    'list' => implode("\n", array_map(static fn ($item): string => is_scalar($item) ? (string) $item : json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $raw)),
                    default => json_encode($raw, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                };
            }

            $values[$name] = $raw;
        }

        return $values;
    }

    /**
     * The file-upload fields of a definition, keyed by field name.
     *
     * A `file` field posts an upload under its own name plus a `<name>` removal
     * flag (the API's `remove_apk`), and writes the stored path into its
     * `column`. The controller reads this to add the upload rules and to move
     * the file, so a definition only declares where the bytes should live.
     *
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<string, array<string, mixed>>
     */
    public static function fileFieldsFor(array $fields): array
    {
        $files = [];

        foreach ($fields as $field) {
            if (($field['type'] ?? '') === 'file') {
                $files[(string) $field['name']] = $field;
            }
        }

        return $files;
    }

    /** Name of the "remove the attached file" flag that travels with a file field. */
    public static function removalFlagFor(array $field): string
    {
        return (string) ($field['removeField'] ?? 'remove_'.$field['name']);
    }

    /**
     * What the drawer shows for an attached file: its display name, public URL
     * and size. A row whose file disappeared from the disk still lists the path
     * so the admin can see the release needs a new upload.
     *
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    private static function filePayload(string $path, array $field): array
    {
        $disk = (string) ($field['disk'] ?? 'public');
        $size = null;

        try {
            $storage = Storage::disk($disk);
            $size = $storage->exists($path) ? (int) $storage->size($path) : null;
        } catch (\Throwable) {
            $size = null;
        }

        return [
            'path' => $path,
            'name' => basename($path),
            'url' => Media::url($path, $disk),
            'size' => $size,
            'sizeLabel' => self::humanFileSize($size),
        ];
    }

    private static function humanFileSize(?int $bytes): ?string
    {
        if ($bytes === null || $bytes <= 0) {
            return null;
        }

        if ($bytes < 1024 * 1024) {
            return number_format($bytes / 1024, 0).' KB';
        }

        return number_format($bytes / (1024 * 1024), 1).' MB';
    }

    /**
     * Default field values for a new record.
     *
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    public static function defaultsFor(array $fields): array
    {
        $values = [];

        foreach ($fields as $field) {
            $values[(string) $field['name']] = $field['default'] ?? ($field['type'] === 'toggle' ? false : null);
        }

        return $values;
    }

    /**
     * Validation rules keyed by field name.
     *
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<string, array<int, string>>
     */
    public static function rulesFor(array $fields): array
    {
        $rules = [];

        foreach ($fields as $field) {
            $fieldRules = (array) ($field['rules'] ?? []);

            // Toggles always arrive as booleans from the console form.
            if ($field['type'] === 'toggle' && ! in_array('boolean', $fieldRules, true)) {
                $fieldRules[] = 'boolean';
            }

            // JSON fields are edited as raw text and validated as JSON.
            if ($field['type'] === 'json' && ! in_array('json', $fieldRules, true)) {
                $fieldRules[] = 'json';
            }

            // Repeaters post a real array of rows.
            if ($field['type'] === 'repeater') {
                if (! in_array('array', $fieldRules, true)) {
                    $fieldRules[] = 'array';
                }
                $rules[(string) $field['name'].'.*'] = ['string', 'max:200'];
            }

            // Day pickers post the chosen weekday names.
            if ($field['type'] === 'days') {
                if (! in_array('array', $fieldRules, true)) {
                    $fieldRules[] = 'array';
                }
                $rules[(string) $field['name'].'.*'] = ['string', 'max:32'];
            }

            // Percentage grids post one value per generation level.
            if ($field['type'] === 'rates') {
                if (! in_array('array', $fieldRules, true)) {
                    $fieldRules[] = 'array';
                }
                foreach (array_keys((array) ($field['levels'] ?? [])) as $level) {
                    $rules[(string) $field['name'].'.'.(string) $level] = ['nullable', 'numeric', 'min:0', 'max:100'];
                }
            }

            if ($fieldRules !== []) {
                $rules[(string) $field['name']] = $fieldRules;
            }
        }

        return $rules;
    }

    /**
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<int, string>
     */
    public static function togglesFor(array $fields): array
    {
        return array_values(array_map(
            static fn (array $field): string => (string) $field['name'],
            array_filter($fields, static fn (array $field): bool => $field['type'] === 'toggle'),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public static function publicPayload(string $resource, array $definition): array
    {
        $fields = [];
        foreach ($definition['fields'] as $field) {
            unset($field['rules']);
            // Options must always serialise as an object so JS can iterate them.
            $field['options'] = (array) ($field['options'] ?? []);
            $fields[] = $field;
        }

        return [
            'key' => $resource,
            'label' => $definition['label'],
            'noun' => $definition['noun'],
            'title' => $definition['title'],
            'subtitle' => $definition['subtitle'],
            'eyebrow' => $definition['eyebrow'],
            'icon' => $definition['icon'],
            'deletable' => (bool) $definition['deletable'],
            'creatable' => (bool) $definition['creatable'],
            'editable' => (bool) ($definition['editable'] ?? true),
            'searchPlaceholder' => $definition['search_placeholder'],
            'sorts' => $definition['sorts'],
            'defaultSort' => $definition['default_sort'],
            'filters' => array_map(static fn (array $filter): array => [
                'key' => $filter['key'],
                'label' => $filter['label'],
                'options' => (object) $filter['options'],
            ], $definition['filters']),
            'fields' => $fields,
            'toggles' => self::togglesFor($definition['fields']),
            'endpoints' => [
                'data' => route('admin.console.data', $resource),
                'store' => route('admin.console.store', $resource),
                'update' => route('admin.console.update', [$resource, '__id__']),
                'toggle' => route('admin.console.toggle', [$resource, '__id__']),
                'action' => route('admin.console.action', [$resource, '__id__']),
                'destroy' => route('admin.console.destroy', [$resource, '__id__']),
                'advanced' => route('admin.modules.edit', [$resource, '__id__']),
            ],
        ];
    }

    /**
     * Convert validated console input back into column values: `list` fields
     * are newline separated text, `json` fields are raw JSON text.
     *
     * @param  array<string, mixed>  $input
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    public static function castValidated(array $input, array $fields): array
    {
        foreach ($fields as $field) {
            $name = (string) $field['name'];

            if (! array_key_exists($name, $input) || ! is_string($input[$name])) {
                continue;
            }

            if ($field['type'] === 'list') {
                $lines = preg_split('/\R/', $input[$name]) ?: [];
                $lines = array_values(array_filter(array_map('trim', $lines), static fn (string $line): bool => $line !== ''));
                $input[$name] = $lines === [] ? null : $lines;
            } elseif ($field['type'] === 'json') {
                $input[$name] = json_decode($input[$name], true);
            }
        }

        return $input;
    }

    /**
     * Normalise submitted values before validation (empty strings to null).
     *
     * @param  array<string, mixed>  $input
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    public static function normaliseInput(array $input, array $fields): array
    {
        foreach ($fields as $field) {
            $name = (string) $field['name'];

            if (! array_key_exists($name, $input)) {
                if ($field['type'] === 'toggle') {
                    $input[$name] = false;
                }

                continue;
            }

            $value = $input[$name];

            if ($field['type'] === 'toggle') {
                $input[$name] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            } elseif ($value === '') {
                $input[$name] = null;
            }
        }

        return array_intersect_key($input, array_flip(array_map(static fn (array $field): string => (string) $field['name'], $fields)));
    }
}
