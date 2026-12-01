@php
    $adminRole = (string) (auth('admin')->user()?->role ?? '');
    $statusValue = $account->status?->value ?? (string) $account->status;
    $initials = collect(preg_split('/\s+/', trim((string) ($account->full_name ?: $account->username ?: 'U'))))
        ->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');
    $tabs = [
        'overview' => ['Overview', route('admin.users.show', $account->id), null],
        'wallet' => ['Wallet', route('admin.users.wallet', $account->id), $account->wallets->count()],
        'tasks' => ['Tasks & campaigns', route('admin.users.tasks', $account->id), $account->reviewSubmissions()->count() + $account->adShareTasks()->count() + $account->campaignOrders()->count()],
        'withdrawals' => ['Withdrawals', route('admin.users.withdrawals', $account->id), $account->withdrawalRequests()->count()],
        'referrals' => ['Referrals', route('admin.users.referrals', $account->id), $account->sentReferrals()->count()],
        'notifications' => ['Notifications', route('admin.users.notifications', $account->id), $account->notifications()->whereNull('read_at')->count()],
        'activity' => ['Activity & security', route('admin.users.activity', $account->id), null],
    ];
@endphp
<div class="eyebrow">User account</div>
<div class="section-head">
    <div class="user-head">
        <div class="user-avatar">
            {{-- Initials sit under the photo: if the file is missing the image
                 removes itself and the initials show instead of a broken icon. --}}
            <span class="user-avatar-initials">{{ $initials ?: 'U' }}</span>
            @if($account->avatar_url)
                <img src="{{ $account->avatar_url }}" alt="" onerror="this.remove()">
            @endif
        </div>
        <div>
            <h2 class="page-title" style="margin:0">{{ $account->full_name ?: $account->username }}</h2>
            <div class="user-meta">
                {{ '@'.($account->username ?: 'unknown') }} · {{ $account->email ?: 'no email' }} · User #{{ $account->id }}
            </div>
            <div class="user-meta">
                {{ $account->country?->name ?? ($account->country_code ?: 'No country') }} ·
                {{ $account->preferred_currency }} preferred / {{ $account->wallet_currency }} wallet ·
                Joined {{ $account->created_at?->format('M j, Y') }}
            </div>
            <div class="user-badges">
                <span class="badge {{ $account->trashed() || $account->is_banned ? 'red' : 'green' }}">
                    {{ $account->trashed() ? 'Deleted' : ($account->is_banned ? 'Banned' : str($statusValue)->replace('_', ' ')->title()) }}
                </span>
                <span class="badge">{{ str($account->role?->value ?? 'reviewer')->replace('_', ' ')->title() }}</span>
                @if($account->email_verified_at)
                    <span class="badge green">Email verified</span>
                @else
                    <span class="badge gold">Email unverified</span>
                @endif
                @if($account->two_factor_enabled_at || $account->two_factor)
                    <span class="badge green">2FA on</span>
                @else
                    <span class="badge">2FA off</span>
                @endif
                @if((int) $account->is_member === 1)
                    <span class="badge gold">Member</span>
                @endif
            </div>
        </div>
    </div>
    <div class="row-actions">
        <a class="button secondary" href="{{ route('admin.users.index') }}">← All users</a>
    </div>
</div>
<nav class="usertabs">
    @foreach($tabs as $key => [$label, $url, $count])
        <a class="{{ ($tab ?? 'overview') === $key ? 'active' : '' }}" href="{{ $url }}" data-uw-tab="{{ $key }}" data-uw-url="{{ $url }}">
            {{ $label }}
            @if($count !== null && $count > 0)
                <span class="tab-count" title="{{ $key === 'notifications' ? 'unread notifications' : 'records' }}">{{ $count }}</span>
            @endif
        </a>
    @endforeach
</nav>
