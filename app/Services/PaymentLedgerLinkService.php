<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Audits and links historical payment claims to their canonical ledger entries.
 *
 * A bill may legitimately have several claims and several payments, so bill_id is
 * never sufficient evidence. Links are made only when a single payment matches a
 * confirmed claim on stronger evidence; ambiguous records stay nullable.
 */
class PaymentLedgerLinkService
{
    public function audit(): array
    {
        return $this->reconcile(false);
    }

    public function backfill(bool $persist = true): array
    {
        $report = $this->reconcile($persist);
        Log::channel('single')->info('Payment verification ledger reconciliation', $report);

        return $report;
    }

    private function reconcile(bool $persist): array
    {
        $claims = DB::table('payment_verifications')
            ->where('verification_status', 'Confirmed')
            ->orderBy('id')
            ->get(['id', 'bill_id', 'receipt_number', 'source_reference', 'verified_amount', 'verified_by', 'verified_at']);

        $payments = DB::table('payments')
            ->orderBy('id')
            ->get(['id', 'bill_id', 'receipt_number', 'source_reference', 'amount', 'verified_by', 'verified_at', 'payment_verification_id']);

        $linkedVerificationIds = $payments
            ->whereNotNull('payment_verification_id')
            ->pluck('payment_verification_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $availablePayments = $payments->whereNull('payment_verification_id')->values();

        $matches = [];
        $candidateMap = [];
        $unmatchedClaims = [];
        $ambiguous = [];

        foreach ($claims as $claim) {
            $claimId = (int) $claim->id;
            if (in_array($claimId, $linkedVerificationIds, true)) {
                continue;
            }

            $candidates = $this->candidates($claim, $availablePayments);
            if ($candidates === []) {
                $unmatchedClaims[] = $claimId;

                continue;
            }

            $candidateIds = array_map(fn ($payment) => (int) $payment->id, $candidates);
            $candidateMap[$claimId] = $candidateIds;

            if (count($candidateIds) > 1) {
                $ambiguous[] = ['claim_id' => $claimId, 'payment_ids' => $candidateIds];

                continue;
            }

            $matches[$claimId] = $candidateIds[0];
        }

        // A payment that two claims resolve to is not safe evidence for either one.
        $paymentsByClaim = [];
        foreach ($matches as $claimId => $paymentId) {
            $paymentsByClaim[$paymentId][] = $claimId;
        }
        foreach ($paymentsByClaim as $paymentId => $claimIds) {
            if (count($claimIds) < 2) {
                continue;
            }

            foreach ($claimIds as $claimId) {
                unset($matches[$claimId]);
                $ambiguous[] = ['claim_id' => $claimId, 'payment_ids' => [$paymentId]];
                $candidateMap[$claimId] = [$paymentId];
            }
        }

        if ($persist && $matches !== []) {
            DB::transaction(function () use ($matches): void {
                foreach ($matches as $claimId => $paymentId) {
                    DB::table('payments')
                        ->where('id', $paymentId)
                        ->whereNull('payment_verification_id')
                        ->update(['payment_verification_id' => $claimId]);
                }
            });
        }

        $linkedPaymentIds = array_values($matches);
        $unmatchedPayments = $availablePayments
            ->map(fn ($payment) => (int) $payment->id)
            ->reject(fn ($paymentId) => in_array($paymentId, $linkedPaymentIds, true))
            ->values()
            ->all();

        return [
            'record_counts' => [
                'confirmed_claims' => count($claims),
                'canonical_payments' => count($payments),
                'already_linked_claims' => count($linkedVerificationIds),
                'successfully_matched' => count($matches),
                'unmatched_claims' => count($unmatchedClaims),
                'unmatched_payments' => count($unmatchedPayments),
                'ambiguous_claims' => count($ambiguous),
                'duplicate_candidates' => count($ambiguous),
            ],
            'matched' => collect($matches)
                ->map(fn ($paymentId, $claimId) => ['claim_id' => $claimId, 'payment_id' => $paymentId])
                ->values()
                ->all(),
            'unmatched_claim_ids' => $unmatchedClaims,
            'unmatched_payment_ids' => $unmatchedPayments,
            'ambiguous_claims' => $ambiguous,
            'duplicate_candidates' => $candidateMap,
            'persisted' => $persist,
        ];
    }

    private function candidates(object $claim, $payments): array
    {
        $tiers = [
            fn ($payment) => $this->sameBill($claim, $payment)
                && $this->sameReceipt($claim, $payment)
                && $this->sameSource($claim, $payment)
                && $this->sameAmount($claim, $payment)
                && $this->sameTimestamp($claim, $payment)
                && $this->sameVerifier($claim, $payment),
            fn ($payment) => $this->sameBill($claim, $payment)
                && $this->sameReceipt($claim, $payment)
                && $this->sameSource($claim, $payment)
                && $this->sameAmount($claim, $payment)
                && $this->sameTimestamp($claim, $payment),
            fn ($payment) => $this->sameBill($claim, $payment)
                && $this->sameReceipt($claim, $payment)
                && $this->sameAmount($claim, $payment)
                && $this->sameVerifier($claim, $payment),
            fn ($payment) => $this->sameBill($claim, $payment)
                && $this->sameReceipt($claim, $payment)
                && $this->sameAmount($claim, $payment)
                && $this->sameTimestamp($claim, $payment),
        ];

        foreach ($tiers as $tier) {
            $matched = $payments->filter($tier)->values()->all();
            if ($matched !== []) {
                return $matched;
            }
        }

        return [];
    }

    private function sameBill(object $claim, object $payment): bool
    {
        return $claim->bill_id !== null
            && $payment->bill_id !== null
            && (int) $claim->bill_id === (int) $payment->bill_id;
    }

    private function sameReceipt(object $claim, object $payment): bool
    {
        $claimReceipt = $this->text($claim->receipt_number ?? null);
        $paymentReceipt = $this->text($payment->receipt_number ?? null);

        return $claimReceipt !== null && $claimReceipt === $paymentReceipt;
    }

    private function sameSource(object $claim, object $payment): bool
    {
        $claimSource = $this->text($claim->source_reference ?? null);
        $paymentSource = $this->text($payment->source_reference ?? null);

        return $claimSource !== null && $claimSource === $paymentSource;
    }

    private function sameAmount(object $claim, object $payment): bool
    {
        return $this->amount($claim->verified_amount ?? null) === $this->amount($payment->amount ?? null);
    }

    private function sameTimestamp(object $claim, object $payment): bool
    {
        $claimTime = $this->timestamp($claim->verified_at ?? null);
        $paymentTime = $this->timestamp($payment->verified_at ?? null);

        return $claimTime !== null && $claimTime === $paymentTime;
    }

    private function sameVerifier(object $claim, object $payment): bool
    {
        return $claim->verified_by !== null
            && $payment->verified_by !== null
            && (int) $claim->verified_by === (int) $payment->verified_by;
    }

    private function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = strtolower(trim((string) $value));

        return $value === '' ? null : $value;
    }

    private function amount(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    private function timestamp(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }
}
