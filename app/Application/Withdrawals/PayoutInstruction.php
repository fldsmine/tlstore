<?php

declare(strict_types=1);

namespace App\Application\Withdrawals;

use App\Models\Bank;
use App\Models\WithdrawalRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A withdrawal translated into what a payout provider needs.
 *
 * Reading `payout_details` is deliberately forgiving: withdrawal methods carry
 * different field keys (`account_number`, `account_no`, `bank_name`, `bank`),
 * older requests kept whatever the form of the day collected, and a member who
 * registered their account once may only have `bank_id`/`bank_code` on their
 * saved payout profile (RequestWithdrawal copies those in when it can).
 *
 * The provider needs a *bank code*, and no amount of goodwill invents one. So
 * this resolves the bank in a fixed order — explicit id, explicit code, name,
 * the member's saved profile — matching names across the formatting people
 * actually type (`GTBank`, `GT BANK`, `Guaranty Trust Bank Plc`). When it cannot,
 * {@see problems()} says exactly which piece is missing and where to fix it,
 * because "auto pay does not work" with no reason is not something an operator
 * can act on.
 */
final class PayoutInstruction
{
    /** Names we compare without their corporate/formatting tail. */
    private const NAME_NOISE = ['plc', 'ltd', 'limited', 'nigeria', 'nig', 'bank', 'company', 'co'];

    public function __construct(
        public readonly int $withdrawalId,
        public readonly int $userId,
        public readonly string $reference,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly string $rail,
        public readonly ?string $bankCode,
        public readonly string $bankName,
        public readonly string $accountNumber,
        public readonly string $accountName,
        public readonly ?string $userEmail,
        public readonly string $narration,
    ) {}

    /**
     * The rail a withdrawal method belongs to, in the provider vocabulary.
     *
     * Payout providers only pay a bank transfer automatically; the rest of the
     * methods stay manual, which is why this is a first-class part of the
     * contract rather than a string test at each call site.
     */
    public static function railFor(WithdrawalRequest $withdrawal): string
    {
        $option = $withdrawal->option;
        $haystack = strtolower(trim(implode(' ', array_filter([
            (string) ($option?->option_id ?? ''),
            (string) ($option?->name ?? ''),
        ]))));

        return match (true) {
            str_contains($haystack, 'bank'), str_contains($haystack, 'nuban'), str_contains($haystack, 'transfer') => 'bank_transfer',
            str_contains($haystack, 'mobile') => 'mobile_money',
            str_contains($haystack, 'crypto'), str_contains($haystack, 'usdt'), str_contains($haystack, 'wallet') => 'crypto',
            str_contains($haystack, 'paypal') => 'paypal',
            default => 'other',
        };
    }

    /**
     * Everything standing between this request and an automatic payout.
     *
     * Empty means it can be paid; otherwise each entry is a sentence an operator
     * can act on, shown in the console and stored as the request's
     * `failure_reason` when a run is refused.
     *
     * @return list<string>
     */
    public static function problems(WithdrawalRequest $withdrawal): array
    {
        $problems = [];
        $currency = strtoupper((string) $withdrawal->currency);
        $details = self::details($withdrawal);

        if (self::railFor($withdrawal) !== 'bank_transfer') {
            $problems[] = 'Only bank transfer withdrawals can be paid automatically.';
        }

        if ($currency !== 'NGN') {
            $problems[] = 'Only NGN withdrawals can be paid automatically (this one is '.($currency !== '' ? $currency : 'unknown').').';
        }

        if (self::accountNumber($details) === '') {
            $problems[] = 'The request has no payout account number.';
        }

        if (self::bankCodeFor($withdrawal) === null) {
            $problems[] = self::bankProblem($withdrawal);
        }

        if (self::payoutMinor($withdrawal) < 1) {
            $problems[] = 'The payout is zero after the withdrawal fee.';
        }

        return $problems;
    }

    /**
     * @throws ValidationException when the request cannot be paid automatically
     */
    public static function make(WithdrawalRequest $withdrawal): self
    {
        $problems = self::problems($withdrawal);

        if ($problems !== []) {
            throw ValidationException::withMessages(['withdrawal' => implode(' ', $problems)]);
        }

        $user = $withdrawal->user;

        return new self(
            withdrawalId: (int) $withdrawal->id,
            userId: (int) $withdrawal->user_id,
            reference: 'WD-'.$withdrawal->id,
            amountMinor: self::payoutMinor($withdrawal),
            currency: strtoupper((string) $withdrawal->currency),
            rail: self::railFor($withdrawal),
            bankCode: self::bankCodeFor($withdrawal),
            bankName: self::bankNameFor($withdrawal),
            accountNumber: self::accountNumber(self::details($withdrawal)),
            accountName: self::accountName($withdrawal),
            userEmail: $user?->email,
            narration: 'TLStore withdrawal #'.$withdrawal->id,
        );
    }

    /** What the member actually receives: the request less its fee. */
    public static function payoutMinor(WithdrawalRequest $withdrawal): int
    {
        return max(0, (int) $withdrawal->amount_minor - (int) $withdrawal->fee_minor);
    }

    /**
     * The provider bank code for a request, or null when none can be resolved.
     *
     * The request's own `bank_code` wins; otherwise the code on the matched bank
     * row, then its NIBSS/NIP institution code.
     */
    public static function bankCodeFor(WithdrawalRequest $withdrawal): ?string
    {
        $details = self::details($withdrawal);

        foreach (['bank_code', 'bankcode'] as $key) {
            $value = trim((string) ($details[$key] ?? ''));

            if ($value !== '') {
                return $value;
            }
        }

        $bank = self::bank($withdrawal);

        if ($bank === null) {
            return null;
        }

        $code = trim((string) ($bank->code ?? ''));

        if ($code !== '') {
            return $code;
        }

        $fallback = trim((string) ($bank->institution_code ?? ''));

        return $fallback !== '' ? $fallback : null;
    }

    /**
     * The bank name to print on the payout sheet: the request's own name, else
     * the directory row it resolved to.
     */
    public static function bankNameFor(WithdrawalRequest $withdrawal): string
    {
        $name = self::nameFromDetails(self::details($withdrawal));

        if ($name !== '') {
            return $name;
        }

        $bank = self::bank($withdrawal);

        return $bank !== null ? trim((string) $bank->name) : '';
    }

    /** @param array<string, mixed> $details */
    private static function nameFromDetails(array $details): string
    {
        foreach (['bank_name', 'bank'] as $key) {
            $value = trim((string) ($details[$key] ?? ''));

            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /** @return array<string, mixed> */
    private static function details(WithdrawalRequest $withdrawal): array
    {
        return is_array($withdrawal->payout_details) ? $withdrawal->payout_details : [];
    }

    /** The directory country to search: the member's own. */
    private static function country(WithdrawalRequest $withdrawal): string
    {
        return strtoupper(trim((string) ($withdrawal->user?->country_code ?? '')));
    }

    /**
     * The member's bank, from the most explicit thing the request carries.
     *
     * 1. `bank_id` — the app stores it when the member picks from the directory;
     * 2. `bank_code` — enough to find the row, and used directly if it is not;
     * 3. the bank's name, matched across formatting;
     * 4. the member's saved payout profile for this withdrawal method, which is
     *    where `RequestWithdrawal` keeps `bank_id`/`bank_code` for older flows.
     */
    private static function bank(WithdrawalRequest $withdrawal): ?Bank
    {
        $details = self::details($withdrawal);
        $country = self::country($withdrawal);

        $id = trim((string) ($details['bank_id'] ?? ''));

        if ($id !== '') {
            $bank = Bank::query()->find($id);

            if ($bank !== null) {
                return $bank;
            }
        }

        foreach (['bank_code', 'bankcode'] as $key) {
            $code = trim((string) ($details[$key] ?? ''));

            if ($code === '') {
                continue;
            }

            $bank = Bank::query()
                ->where('code', $code)
                ->when($country !== '', fn ($query) => $query->where('country', $country))
                ->orderByDesc('is_active')
                ->first();

            if ($bank !== null) {
                return $bank;
            }
        }

        $name = self::nameFromDetails($details);

        if ($name !== '') {
            $bank = self::matchByName($name, $country);

            if ($bank !== null) {
                return $bank;
            }
        }

        return self::bankFromPayoutProfile($withdrawal, $country);
    }

    /** The bank the member saved for this method, when the request itself is thin. */
    private static function bankFromPayoutProfile(WithdrawalRequest $withdrawal, string $country): ?Bank
    {
        $profile = $withdrawal->user?->payoutProfile()
            ->where('withdrawal_option_id', $withdrawal->withdrawal_option_id)
            ->first();

        $saved = is_array($profile?->details) ? $profile->details : [];

        $id = trim((string) ($saved['bank_id'] ?? ''));

        if ($id !== '') {
            $bank = Bank::query()->find($id);

            if ($bank !== null) {
                return $bank;
            }
        }

        $code = trim((string) ($saved['bank_code'] ?? ''));

        if ($code !== '') {
            $bank = Bank::query()
                ->where('code', $code)
                ->when($country !== '', fn ($query) => $query->where('country', $country))
                ->orderByDesc('is_active')
                ->first();

            if ($bank !== null) {
                return $bank;
            }
        }

        $name = trim((string) ($saved['bank_name'] ?? ''));

        return $name !== '' ? self::matchByName($name, $country) : null;
    }

    /**
     * Find the one bank a typed name means.
     *
     * Tried in order of confidence: exact name, slug tag, then a scored token
     * comparison so `GTBank`, `GT BANK` and `GTBank Plc` all land on `GT BANK`.
     * A name that matches two banks equally well resolves to nothing rather than
     * to the wrong bank — paying the wrong bank is worse than asking an operator.
     */
    private static function matchByName(string $name, string $country): ?Bank
    {
        $query = Bank::query()->when($country !== '', fn ($builder) => $builder->where('country', $country));

        $exact = (clone $query)->whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])
            ->orderByDesc('is_active')->first();

        if ($exact !== null) {
            return $exact;
        }

        // The directory keeps a slug tag per bank (`gtbank`, `firstbank`, `uba`),
        // which is exactly what members type into the app's free-text bank field.
        $tags = self::tagCandidates($name);

        if ($tags !== []) {
            $byTag = (clone $query)->whereIn('tag', $tags)->orderByDesc('is_active')->limit(5)->get();

            if ($byTag->count() === 1) {
                return $byTag->first();
            }

            $activeTag = $byTag->where('is_active', true);

            if ($byTag->count() > 1 && $activeTag->count() === 1) {
                return $activeTag->first();
            }
        }

        $keys = self::nameKeys($name);
        $like = str_replace(' ', '', preg_replace('/[^a-z0-9]+/u', ' ', mb_strtolower(trim($name))) ?? '');

        if ($keys === [] || strlen($like) < 3) {
            return null;
        }

        // Compare without spaces and dots so "GTBank" finds "GT BANK"; the
        // scoring below still has the final say on ambiguity.
        $candidates = (clone $query)
            ->whereRaw("replace(replace(lower(name), ' ', ''), '.', '') like ?", ['%'.$like.'%'])
            ->orderByDesc('is_active')
            ->limit(25)
            ->get();

        $best = [];
        $bestScore = 0;

        foreach ($candidates as $bank) {
            $shared = array_intersect($keys, self::nameKeys((string) $bank->name));

            if ($shared === []) {
                continue;
            }

            $score = max(array_map('strlen', $shared));

            if ($score > $bestScore) {
                $best = [$bank];
                $bestScore = $score;
            } elseif ($score === $bestScore) {
                $best[] = $bank;
            }
        }

        if (count($best) === 1) {
            return $best[0];
        }

        $active = array_values(array_filter($best, static fn (Bank $bank): bool => (bool) $bank->is_active));

        return count($active) === 1 ? $active[0] : null;
    }

    /**
     * The slug forms a typed bank name could carry in `banks.tag`.
     *
     * `GT Bank` → `gt-bank`, `gtbank`; `GTBank Plc` → `gtbankplc`, `gtbank`.
     *
     * @return list<string>
     */
    private static function tagCandidates(string $name): array
    {
        $candidates = [Str::slug($name)];

        foreach (self::nameKeys($name) as $key) {
            $candidates[] = str_replace(' ', '', $key);
        }

        return array_values(array_unique(array_filter(
            array_map(static fn (string $value): string => trim($value), $candidates),
        )));
    }

    /**
     * Comparison keys for a bank name.
     *
     * `Guaranty Trust Bank Plc` → `guaranty trust bank plc`, `guaranty trust`,
     * `guarantytrust`, `guarantytrustbankplc`; `GTBank` → `gtbank`. Sharing any
     * key is a candidate; the longest shared key wins, so the compact form
     * (`gtbank` = `gt bank`) beats the noise-stripped one (`gt`).
     *
     * @return list<string>
     */
    private static function nameKeys(string $name): array
    {
        $value = mb_strtolower(trim($name));
        $value = preg_replace('/[^a-z0-9]+/u', ' ', $value) ?? '';
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');

        if ($value === '') {
            return [];
        }

        $words = explode(' ', $value);

        while ($words !== [] && in_array(end($words), self::NAME_NOISE, true)) {
            array_pop($words);
        }

        $stripped = implode(' ', $words);

        $keys = [
            $value,
            $stripped,
            str_replace(' ', '', $value),
            str_replace(' ', '', $stripped),
        ];

        return array_values(array_unique(array_filter($keys)));
    }

    /**
     * Why no bank code could be resolved, in terms of what to do about it.
     *
     * Only called when {@see bankCodeFor()} already came back empty, so every
     * branch is a dead end an operator has to clear in the console.
     */
    private static function bankProblem(WithdrawalRequest $withdrawal): string
    {
        $country = self::country($withdrawal);
        $name = self::bankNameFor($withdrawal);

        if ($name === '') {
            return 'The request has no payout bank, so a provider bank code cannot be resolved.';
        }

        $directory = Bank::query()
            ->when($country !== '', fn ($builder) => $builder->where('country', $country));

        if (! $directory->exists()) {
            return 'The bank directory is empty'.($country !== '' ? ' for '.$country : '')
                .', so no provider bank code can be resolved. Add the banks under Admin → Banks, then retry.';
        }

        $bank = self::matchByName($name, $country);

        if ($bank === null) {
            return 'The bank “'.$name.'” is not in the bank directory, so it has no provider bank code. Add it under Admin → Banks, then retry.';
        }

        return 'The bank “'.$bank->name.'” has no provider bank code on file. Add its NIP code under Admin → Banks, then retry.';
    }

    /** @param array<string, mixed> $details */
    private static function accountNumber(array $details): string
    {
        foreach (['account_number', 'account_no', 'accountnumber', 'nuban'] as $key) {
            $value = trim((string) ($details[$key] ?? ''));

            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private static function accountName(WithdrawalRequest $withdrawal): string
    {
        $details = self::details($withdrawal);

        foreach (['account_name', 'account_holder', 'holder_name'] as $key) {
            $value = trim((string) ($details[$key] ?? ''));

            if ($value !== '') {
                return $value;
            }
        }

        return trim((string) ($withdrawal->user?->full_name ?? ''));
    }
}
