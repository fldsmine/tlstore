<?php

namespace App\Features\Admin\Support;

use App\Application\Money\CurrencyMinorUnits;
use App\Enums\BillingInterval;
use App\Enums\CampaignStatus;
use App\Models\Ad;
use App\Models\App as StoreApp;
use App\Models\PackageAddon;
use App\Models\SubscriptionGroup;
use App\Models\SubscriptionPlan;
use App\Models\UserPackageAddon;
use App\Models\UserSubscription;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Definitions for the four marketplace/package consoles that replace the
 * generic `/admin/modules/{module}` CRUD screens (apps, ads, subscription
 * plans and package add-ons).
 *
 * Each definition drives the same Blade shell and jQuery layer: the query and
 * filters, the card the console renders, the stat strip, and the fields of the
 * slide-over editor (which double as the server-side validation rules).
 */
final class CatalogModules
{
    /** Resources that have a dedicated console. */
    public const RESOURCES = ['apps', 'ads', 'subscription-plans', 'package-addons'];

    /** Roles that may open any of these consoles. */
    public const ROLES = ['super_admin', 'admin', 'content_admin'];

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
            'subscription-plans' => self::plans(),
            'package-addons' => self::addons(),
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
            ],
            'query' => static fn (): Builder => SubscriptionPlan::query()->with('group:id,name')->withCount('subscriptions'),
            'apply' => static function (Builder $query, array $f): void {
                $query->when(($f['group'] ?? '') !== '', fn (Builder $q) => $q->where('subscription_group_id', (int) $f['group']))
                    ->when(($f['interval'] ?? '') !== '', fn (Builder $q) => $q->where('billing_interval', $f['interval']))
                    ->when(($f['active'] ?? '') !== '', fn (Builder $q) => $q->where('is_active', $f['active'] === '1'));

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
                    'badge' => [
                        'label' => $plan->is_active ? 'Active' : 'Inactive',
                        'tone' => $plan->is_active ? 'green' : 'muted',
                    ],
                    'facts' => [
                        ['label' => 'Price / term', 'value' => self::money((int) $plan->price_minor, $currency).' '.$currency],
                        ['label' => 'Billing', 'value' => Str::headline($interval ?: 'monthly').' ×'.max(1, (int) $plan->duration_count)],
                        ['label' => 'Subscribers', 'value' => number_format((int) ($plan->subscriptions_count ?? 0))],
                        ['label' => 'Review limit', 'value' => $plan->max_review_tasks ? number_format((int) $plan->max_review_tasks).' tasks' : 'Unlimited'],
                    ],
                    'progress' => null,
                    'toggles' => [
                        ['key' => 'is_active', 'label' => 'Available', 'on' => (bool) $plan->is_active],
                        ['key' => 'is_special', 'label' => 'Featured', 'on' => (bool) $plan->is_special],
                    ],
                ];
            },
            'stats' => static fn (): array => [
                ['label' => 'Plans', 'value' => number_format(SubscriptionPlan::query()->count()), 'icon' => '◫', 'hint' => 'Across every group'],
                ['label' => 'Active', 'value' => number_format(SubscriptionPlan::query()->where('is_active', true)->count()), 'icon' => '✓', 'hint' => 'Purchasable right now'],
                ['label' => 'Subscribers', 'value' => number_format(UserSubscription::query()->count()), 'icon' => '♙', 'hint' => 'Subscription records'],
                ['label' => 'Featured', 'value' => number_format(SubscriptionPlan::query()->where('is_special', true)->count()), 'icon' => '★', 'hint' => 'Highlighted tier'],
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

                self::field('is_active', 'Available for purchase', 'Visibility', 'toggle', ['boolean']),
                self::field('is_special', 'Featured plan', 'Visibility', 'toggle', ['boolean']),
                self::field('addons', 'Requires add-on', 'Visibility', 'toggle', ['boolean'], ['help' => 'Plan only unlocks package add-ons when switched on.']),
            ],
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
            'query' => static fn (): Builder => PackageAddon::query()->with('plan:id,name')->withCount('purchases'),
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

                self::field('is_active', 'Available for purchase', 'Visibility', 'toggle', ['boolean'], ['help' => 'Existing entitlements are never changed by this switch.']),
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

    public static function toneForStatus(string $status): string
    {
        return match ($status) {
            'active', 'available', 'published' => 'green',
            'paused', 'pending', 'pending_review', 'under_review', 'draft' => 'gold',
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

            if ($raw instanceof \BackedEnum) {
                $raw = $raw->value;
            } elseif ($raw instanceof \DateTimeInterface) {
                $raw = $raw->format('Y-m-d\TH:i');
            } elseif (is_array($raw)) {
                $raw = json_encode($raw, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }

            $values[$name] = $raw;
        }

        return $values;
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
                'data' => route('admin.catalog.data', $resource),
                'store' => route('admin.catalog.store', $resource),
                'update' => route('admin.catalog.update', [$resource, '__id__']),
                'toggle' => route('admin.catalog.toggle', [$resource, '__id__']),
                'destroy' => route('admin.catalog.destroy', [$resource, '__id__']),
                'advanced' => route('admin.modules.edit', [$resource, '__id__']),
            ],
        ];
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
