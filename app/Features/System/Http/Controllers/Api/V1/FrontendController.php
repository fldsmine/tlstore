<?php

namespace App\Features\System\Http\Controllers\Api\V1;

use App\Features\Vas\Application\VasCatalogService;
use Illuminate\Support\Facades\Cache;
use App\Services\PublicFrontService;
use Illuminate\Http\JsonResponse;
use App\Models\ReviewSubmission;
use App\Models\SystemSetting;
use App\Models\AdShareEvent;
use Illuminate\Http\Request;
use App\Models\Testimonial;
use App\Models\Transaction;
use App\Models\LedgerEntry;
use App\Enums\UserStatus;
use App\Models\User;
use App\Models\Faq;

final class FrontendController
{
	private const CACHE_KEY = 'api:frontend:v3';
	private const CACHE_TTL = 10; // minutes

    public function about(): JsonResponse
    {
        $settings = SystemSetting::query()
            ->where('is_public', true)
            ->where('setting_key', 'like', 'about.%')
            ->get(['setting_key', 'value'])
            ->mapWithKeys(fn (SystemSetting $setting) => [substr($setting->setting_key, 6) => $setting->value]);

        $stats = $this->platformStatValues(withTestimony: true);

        return response()->json([
            'data' => [
                'content' => $settings,
                'stats' => $stats,
            ],
        ]);
    }

    public function frontend(Request $request, PublicFrontService $sports, VasCatalogService $vasCatalog)
    {

		$data = $sports->getSportlight();

		$settings = SystemSetting::query()
			->where('is_public', true)
			->where('setting_key', 'like', 'about.%')
			->get(['setting_key', 'value'])
			->mapWithKeys(fn (SystemSetting $setting) => [substr($setting->setting_key, 6) => $setting->value]);

		$data['banner'] = $this->getBannerData($settings);
		$data['how_it_works'] = $this->howItWorks($settings);
		$data['vas_services'] = $vasCatalog->publicInfo();
		$data['contact_info'] = $this->getContactInfo($settings);
		$data['features'] = getValue($settings, 'features', [
			'App reviews', 'Sponsored sharing', 'Earn rewards', 'Referral rewards',
		]);
		$data['platform_stats'] = $this->getPlatformStats();
		$data['leaderboard'] = $this->getLeaderboard();
		$data['faqs'] = $this->getFaqs();
		$supportLinks = $this->setting($settings, 'supports_line', [
			'link1' => 'https://t.me/tlstore_general',
			'link2' => 'https://t.me/tlstore_help',
		]);
		$data['support_link'] = is_array($supportLinks)
			? array_values(array_filter($supportLinks, static fn ($link): bool => is_string($link) && trim($link) !== ''))
			: [];
		$data['footer'] = [
			'copyright' => $this->setting($settings, 'footer_copyright', '© TLStore. All rights reserved.'),
			'note' => $this->setting($settings, 'footer_note', 'Review • Share • Earn'),
		];

        return response()->json(['data' => $data]);

    }

    private function getPlatformStats()
    {
		$values = $this->platformStatValues(withCountry: true);
		$presentation = [
			'members' => ['label' => 'Community Members', 'icon' => 'users'],
			'approved_tasks' => ['label' => 'Approved Tasks', 'icon' => 'image'],
			'reward_payouts' => ['label' => 'Rewards Paid', 'icon' => 'dollar', 'prefix' => '$'],
			'countries' => ['label' => 'Unique Countries', 'icon' => 'globe'],
		];

		$stats = [];
		foreach ($values as $key => $value) {
			$meta = $presentation[$key] ?? ['label' => \Illuminate\Support\Str::headline($key), 'icon' => 'chart'];
			$formatted = number_format($value);
			$stats[] = [
				'key' => $key,
				'label' => $meta['label'],
				'value' => ($meta['prefix'] ?? '').$formatted,
				'icon' => $meta['icon'],
			];
		}

		return $stats;
    }

    /**
     * Live public totals plus the editable demonstration increments stored in
     * `platform.stats`. Numeric values for known keys are added to live totals;
     * other valid keys are returned as additional counters.
     *
     * @return array<string, int>
     */
    private function platformStatValues(bool $withTestimony = false, bool $withCountry = false): array
    {
        $approvedReviews = ReviewSubmission::query()->where('status', 'approved')->count();
        $approvedAdShares = AdShareEvent::query()->where('status', 'validated')->count();
        $paidRewardCount = LedgerEntry::query()
            ->where('direction', 'credit')
            ->where('status', 'posted')
            ->whereIn('entry_type', [
                'review_reward', 'ad_share_reward', 'referral_subscription_reward',
                'referral_task_reward', 'subscription_bonus', 'social_follow_reward',
            ])
            ->count();

        $actual = [
            'members' => User::query()->where('role', 'reviewer')->where('status', UserStatus::Active->value)->count(),
            'approved_tasks' => $approvedReviews + $approvedAdShares,
            'reward_payouts' => $paidRewardCount,
        ];
		
		if($withCountry){
            $actual['countries'] = User::query()->whereNotNull('country_code')->distinct('country_code')->count('country_code');
		}
		
		if($withTestimony){
            $actual['testimonials'] = Testimonial::query()->where('status', 'approved')->count();
		}

        $setting = SystemSetting::query()
            ->where('setting_key', 'platform.stats')
            ->where('is_public', true)
            ->first();
        $increments = is_array($setting?->value) ? $setting->value : [];

        foreach ($increments as $key => $increment) {
            if (! is_string($key) || preg_match('/^[a-z][a-z0-9_]{0,63}$/i', $key) !== 1 || ! is_numeric($increment)) {
                continue;
            }

            // Optional counters stay omitted unless this caller explicitly
            // requests them, including when demo increments exist in settings.
            if (($key === 'countries' && ! $withCountry) || ($key === 'testimonials' && ! $withTestimony)) {
                continue;
            }

            $actual[$key] = ($actual[$key] ?? 0) + max(0, (int) $increment);
        }

        return $actual;
    }

	private function howItWorks(array|\Illuminate\Support\Collection $settings): array
	{
		$defaults = [
			[
				'number' => '1',
				'icon' => 'person_add_alt_1_rounded',
				'title' => 'Create your account',
				'description' => 'Register with your country and set up your TLStore profile.',
				'color' => 'primary',
				'hasline' => true,
			],
			[
				'number' => '2',
				'icon' => 'workspace_premium_rounded',
				'title' => 'Choose a package',
				'description' => 'Join the package that gives you access to app reviews or sponsored sharing.',
				'color' => 'secondary',
				'hasline' => true,
			],
			[
				'number' => '3',
				'icon' => 'task_alt_rounded',
				'title' => 'Complete a task',
				'description' => 'Review an app or share a sponsored post, then submit your proof when required.',
				'color' => 'tertiary',
				'hasline' => true,
			],
			[
				'number' => '4',
				'icon' => 'account_balance_wallet_rounded',
				'title' => 'Get approved and earn',
				'description' => 'Approved work is credited to your wallet. Track your earnings and request a withdrawal.',
				'color' => 'primary',
				'hasline' => false,
			],
		];

		$configured = $this->setting($settings, 'how_it_works');
		if (! is_array($configured) || $configured === []) {
			return $defaults;
		}

		return collect($configured)
			->filter(fn ($step) => is_array($step))
			->values()
			->map(function (array $step, int $index) use ($configured, $defaults): array {
				$default = $defaults[$index] ?? $defaults[0];
				return [
					'number' => (string) ($index + 1),
					'icon' => (string) ($default['icon']),
					'title' => trim((string) ($step['title'] ?? '')) ?: $default['title'],
					'description' => trim((string) ($step['description'] ?? '')) ?: $default['description'],
					'color' => (string) ($default['color']),
					'hasline' => $index < count($configured) - 1,
				];
			})
			->all();
	}

	private function getLeaderboard(string $period = 'all_time')
	{
		$startDate = match ($period) {
			'weekly' => now()->subWeek(),
			'monthly' => now()->subMonth(),
			default => null,
		};

		$reviewTasksCount = function ($query) use ($startDate) {
			if ($startDate) {
				$query->where('created_at', '>=', $startDate);
			}
		};

		$adShareTasksCount = function ($query) use ($startDate) {
			if ($startDate) {
				$query->where('created_at', '>=', $startDate);
			}
		};

		return User::query()
			->where('status', UserStatus::Active->value)
			->where('is_banned', false)
			->withCount([
				'reviewTasks as total_review' => $reviewTasksCount,
				'adShareTasks as total_share' => $adShareTasksCount,
			])
			->selectRaw('
				(
					(SELECT COUNT(*) FROM review_tasks
					 WHERE review_tasks.reviewer_id = users.id
					 ' . ($startDate ? 'AND review_tasks.created_at >= ?' : '') . ')
					+
					(SELECT COUNT(*) FROM ad_share_tasks
					 WHERE ad_share_tasks.user_id = users.id
					 ' . ($startDate ? 'AND ad_share_tasks.created_at >= ?' : '') . ')
				) AS total_score
			', $startDate ? [$startDate, $startDate] : [])
			->orderByDesc('total_score')
			->limit(10)
			->get()
			->map(function ($user, $index) {
				return [
					'rank' => $index + 1,
					'user' => [
						'id' => $user->id,
						'username' => $user->username,
						'full_name' => $user->full_name,
						'avatar' => $user->avatar,
						'country_code' => $user->country_code,
						'has_addon' => $user->has_addon,
					],
					'total_review' => (int) $user->total_review,
					'total_share' => (int) $user->total_share,
					'total_score' => (int) $user->total_score,
				];
			});
	}


	private function getBannerData(array|\Illuminate\Support\Collection $settings): array
	{
		return [
			'title' => $this->setting($settings, 'hero_tagline', 'Welcome to Trust lens store'),
			'subtitle' => $this->setting($settings, 'what_we_do_body', 'Built for people who make apps better'),
			'description' => $this->setting(
				$settings,
				'mission_body',
				'A community marketplace for app feedback and sponsored sharing.'
			),
			'image' => $this->setting(
				$settings,
				'hero_image_url',
				'https://picsum.photos/seed/701/600/800'
			),
			'cta_text' => $this->setting($settings, 'hero_cta_text', 'Get Started'),
			'cta_link' => $this->setting($settings, 'hero_cta_link', '/register'),
		];
	}

	private function getContactInfo(array|\Illuminate\Support\Collection $settings): array
	{
        return [
			'email' => $this->setting($settings, 'contact_email', (string) config('trustlens.support_email', '')),
			'phone' => $this->setting($settings, 'contact_phone', '+1 394 567 8900'),
			'address' => $this->setting($settings, 'contact_address', '123 AI Street, Tech City'),
            'social_links' => [
				'facebook' => $this->setting($settings, 'social_links.facebook', 'https://facebook.com'),
				'twitter' => $this->setting($settings, 'social_links.twitter', ''),
				'instagram' => $this->setting($settings, 'social_links.instagram', ''),
				'tiktok' => $this->setting($settings, 'social_links.tiktok', ''),
				'telegram' => $this->setting($settings, 'social_links.telegram', 'https://telegram.com'),
            ],
        ];
	}

	private function setting(array|\Illuminate\Support\Collection $settings, string $key, mixed $default = null): mixed
	{
        $value = data_get($settings, $key);

		return $value === null || $value === '' ? $default : $value;
	}

    private function getFaqs()
    {
		return Faq::query()->active()->ordered()
			->get(['id', 'question', 'answer', 'category'])
			->groupBy('category')
			->map(fn ($faqs) => $faqs->map(fn ($faq) => [
				'id' => $faq->id,
				'question' => $faq->question,
				'answer' => $faq->answer,
			]));
    }

}
