<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\AdShareTask;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Ads carry their own task guide.
 *
 * When `ads.use_info` is on, the mobile app prints `ads.description` verbatim as
 * the "How to do this" block; otherwise it composes its own four steps. The
 * flag is edited from the ads console (/admin/console/ads) and has to survive
 * into the claim payload the app receives as `task.ad`.
 */
class AdInstructionModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_use_info_defaults_off_and_round_trips_as_a_boolean(): void
    {
        $ad = $this->ad();

        $this->assertFalse($ad->use_info, 'Existing ads keep the generated steps.');
        $this->assertSame(0, (int) $ad->getRawOriginal('use_info'));

        $ad->update(['use_info' => true]);

        $this->assertTrue($ad->refresh()->use_info);
        $this->assertTrue($ad->toArray()['use_info'], 'The app receives a real boolean, not 1.');
    }

    public function test_the_claim_payload_carries_the_flag_and_the_sponsor_guide(): void
    {
        $guide = "Open the link and share it with five friends.\nReply to the post when you are done.";

        $ad = $this->ad(['use_info' => true, 'description' => $guide]);
        $task = AdShareTask::query()->create([
            'ad_id' => $ad->id,
            'user_id' => $this->user()->id,
            'status' => 'reserved',
            'idempotency_key' => 'guide-payload-'.Str::lower(Str::random(8)),
            'reserved_reward_minor' => 2500,
            'claimed_at' => now(),
            'expires_at' => now()->addDay(),
        ]);

        // This is exactly what SocialAdTaskScreen reads as widget.task['ad'].
        $payload = $task->load('ad')->toArray();

        $this->assertTrue($payload['ad']['use_info']);
        $this->assertSame($guide, $payload['ad']['description']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function ad(array $overrides = []): Ad
    {
        return Ad::query()->create(array_merge([
            'campaign_key' => 'guide-'.Str::lower(Str::random(8)),
            'title' => 'Guide campaign',
            'type' => 'others',
            'description' => 'Share to five friends.',
            'share_message' => 'Share this campaign',
            'destination_url' => 'https://example.com/campaign',
            'paid_amount' => 5000,
            'currency' => 'USD',
            'share_reward' => 25,
            'maximum_share' => 200,
            'status' => 'active',
        ], $overrides));
    }

    private function user(): User
    {
        $suffix = Str::lower(Str::random(6));

        return User::query()->create([
            'full_name' => 'Guide User',
            'username' => 'guide-'.$suffix,
            'email' => 'guide-'.$suffix.'@example.test',
            'country_code' => null,
            'preferred_currency' => 'USD',
            'role' => 'reviewer',
            'status' => 'active',
        ]);
    }
}
