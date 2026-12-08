<?php

declare(strict_types=1);

namespace App\Application\Export;

use App\Application\Money\CurrencyMinorUnits;
use App\Application\Withdrawals\PayoutInstruction;
use App\Models\WithdrawalRequest;
use Illuminate\Support\Collection;

/**
 * The payout sheet finance works from.
 *
 * One row per withdrawal with everything a bank needs to make the transfer —
 * bank, bank code, account number and account holder — plus what the member
 * asked for, the fee, what they receive and the request it belongs to. Amounts
 * are written as numbers in major units with the currency in its own column, so
 * a run can be totalled in Excel without parsing text.
 *
 * Requests that could not be included (another method, another currency, no
 * bank code) are listed on a second sheet with the reason rather than silently
 * dropped: an operator who selected twelve and receives eleven rows needs to
 * know why.
 */
final class WithdrawalPaymentSheet
{
    public const HEADERS = [
        'Request', 'Member', 'Username', 'Email', 'Bank', 'Bank code', 'Account number',
        'Account name', 'Method', 'Requested amount', 'Fee', 'Payout', 'Currency',
        // The status is the one stored when the file was built: a
        // "download & mark processing" sheet says `pending` on the rows it then
        // moves, because that is what finance is being asked to pay.
        'Status at export', 'Requested at', 'Note',
    ];

    /**
     * @param  Collection<int, WithdrawalRequest>  $withdrawals
     * @param  list<array{id: int, reason: string}>  $skips
     */
    public function build(Collection $withdrawals, array $skips = [], string $sheetName = 'Withdrawals'): XlsxWriter
    {
        $workbook = new XlsxWriter($sheetName);
        $workbook->addRow(self::HEADERS, true);

        foreach ($withdrawals as $withdrawal) {
            $details = is_array($withdrawal->payout_details) ? $withdrawal->payout_details : [];
            $user = $withdrawal->user;

            // A bank row can carry the code the request itself never got, and the
            // transfer is made by hand from this sheet, so resolve it the same way
            // the provider would. Other methods keep whatever they captured.
            $isBank = PayoutInstruction::railFor($withdrawal) === 'bank_transfer';
            $bankName = $isBank ? PayoutInstruction::bankNameFor($withdrawal) : '';
            $bankCode = $isBank ? (PayoutInstruction::bankCodeFor($withdrawal) ?? '') : '';

            $workbook->addRow([
                (int) $withdrawal->id,
                (string) ($user?->full_name ?? ''),
                (string) ($user?->username ?? ''),
                (string) ($user?->email ?? ''),
                $bankName !== '' ? $bankName : $this->detail($details, ['bank_name', 'bank']),
                $bankCode !== '' ? $bankCode : $this->detail($details, ['bank_code', 'bankcode']),
                $this->detail($details, ['account_number', 'account_no', 'accountnumber', 'nuban']),
                $this->detail($details, ['account_name', 'account_holder', 'holder_name']) ?: (string) ($user?->full_name ?? ''),
                (string) ($withdrawal->option?->name ?? ''),
                $this->major((int) $withdrawal->amount_minor, (string) $withdrawal->currency),
                $this->major((int) $withdrawal->fee_minor, (string) $withdrawal->currency),
                $this->major(max(0, (int) $withdrawal->amount_minor - (int) $withdrawal->fee_minor), (string) $withdrawal->currency),
                strtoupper((string) $withdrawal->currency),
                (string) ($withdrawal->status instanceof \BackedEnum ? $withdrawal->status->value : $withdrawal->status),
                $withdrawal->requested_at?->format('Y-m-d H:i') ?? ($withdrawal->created_at?->format('Y-m-d H:i') ?? ''),
                (string) ($withdrawal->failure_reason ?? ''),
            ]);
        }

        if ($skips !== []) {
            $workbook->addSheet('Not payable');
            $workbook->addRow(['Request', 'Reason'], true);

            foreach ($skips as $skip) {
                $workbook->addRow([(int) $skip['id'], (string) $skip['reason']]);
            }
        }

        return $workbook;
    }

    /** `withdrawals-processing-20261127-1042-6.xlsx` (label, timestamp, rows) */
    public function filename(string $label, int $rows = 0, ?string $stamp = null): string
    {
        $label = preg_replace('/[^a-z0-9]+/', '-', strtolower($label)) ?: 'export';
        $stamp ??= now()->format('Ymd-His');

        return 'withdrawals-'.trim($label, '-').'-'.$stamp.($rows > 0 ? '-'.$rows : '').'.xlsx';
    }

    /** @param array<string, mixed> $details */
    private function detail(array $details, array $keys): string
    {
        foreach ($keys as $key) {
            $value = trim((string) ($details[$key] ?? ''));

            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function major(int $minor, string $currency): float
    {
        return round(CurrencyMinorUnits::fromMinor($minor, strtoupper($currency)), 2);
    }
}
