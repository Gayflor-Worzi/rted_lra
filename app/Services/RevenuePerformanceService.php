<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Models\PropertyBill;
use App\Models\RevenueTarget;
use App\Models\Section;
use App\Models\User;
use App\Support\BusinessClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Revenue Performance: verified collections against approved organizational
 * targets.
 *
 * Measures are deliberately kept apart and never mixed into one figure:
 *   - approved target      = approved `revenue_targets` for the scope/window
 *   - verified collections = sum of `payments.amount` by `verified_at`
 *   - assessed obligations = `property_bills.total_tax_due` for bills logged in
 *                            the period (one bill row per assessment)
 *   - current outstanding  = `property_bills.outstanding_balance` snapshot
 *   - pending claims       = `payment_verifications` still awaiting verification
 *
 * Claims, pending verifications, assessed obligations, valuation estimates and
 * outstanding balances are never treated as collected revenue.
 *
 * Attribution: a bill belongs to the section of its `account_staff_id`. Bills
 * with no accountable staff member (or whose staff member has no operational
 * section) are grouped as "Unattributed" for division reporting.
 */
class RevenuePerformanceService
{
    public function __construct(private readonly PerformanceAccessService $access) {}

    /**
     * @param  array<string, mixed>  $window
     * @return array<string, mixed>
     */
    public function summary(User $user, array $window): array
    {
        $scope = $this->access->revenueScope($user);
        abort_unless($scope, 403, 'Revenue performance is available at section or division scope.');

        $sections = $scope['level'] === RevenueTarget::LEVEL_DIVISION
            ? $this->access->operationalSections()
            : array_values(array_filter([Section::find($scope['section_id'])]));

        $sectionCards = [];
        foreach ($sections as $section) {
            $sectionCards[] = $this->scorecard(
                RevenueTarget::LEVEL_SECTION,
                (int) $section->id,
                $section->name,
                $window,
                $section->code,
            );
        }

        $divisionCard = null;
        $unattributed = null;
        if ($scope['level'] === RevenueTarget::LEVEL_DIVISION) {
            $divisionCard = $this->scorecard(RevenueTarget::LEVEL_DIVISION, null, 'Whole department', $window, null);
            $unattributed = $this->unattributedScorecard($window, $sections);
        }

        $totals = $divisionCard
            ?? ($sectionCards[0] ?? $this->emptyScorecard(
                RevenueTarget::LEVEL_SECTION,
                $scope['section_id'],
                'No section assigned',
                $window
            ));

        return [
            'classification' => 'revenue',
            'scope' => $scope['level'],
            'scope_label' => $scope['level'] === RevenueTarget::LEVEL_DIVISION
                ? 'Whole department'
                : ($totals['label'] ?? 'Assigned section'),
            'period' => $this->presentWindow($window),
            'model' => 'verified_collections_vs_approved_target',
            'formula' => 'Verified Collections ÷ Approved Revenue Target × 100',
            'division' => $divisionCard,
            'sections' => $sectionCards,
            'unattributed' => $unattributed,
            'totals' => $totals,
            'measures' => $this->measureDefinitions(),
            'as_of' => BusinessClock::formatTimestamp(),
        ];
    }

    /**
     * @param  array<string, mixed>  $window
     * @return array<string, mixed>
     */
    public function scorecard(string $level, ?int $sectionId, string $label, array $window, ?string $sectionCode = null): array
    {
        $billIds = $this->billIdsForScope($level, $sectionId, $sectionCode);
        $periodBills = PropertyBill::query()->whereIn('id', $billIds)
            ->whereBetween('date_logged', [$window['start'], $window['end']]);

        $collections = $this->verifiedCollectionsForScope($level, $sectionId, $sectionCode, $window);
        $pendingClaims = $this->pendingClaimsForScope($level, $sectionId, $sectionCode);
        $claimsSubmitted = $this->submittedClaimsForScope($level, $sectionId, $sectionCode, $window);
        $originated = $this->originatedForScope($level, $sectionId, $sectionCode, $window);

        $targets = RevenueTarget::query()
            ->approvedForWindow($level, $sectionId, $window['start'], $window['end'])
            ->get();

        $approvedTarget = round((float) $targets->sum('amount'), 2);
        $currency = $targets->first()?->currency ?? 'USD';

        return $this->presentScorecard([
            'level' => $level,
            'section_id' => $sectionId,
            'section_code' => $sectionCode,
            'label' => $label,
            'currency' => $currency,
            'approved_target' => $approvedTarget,
            'target_count' => $targets->count(),
            'verified_collections' => round($collections, 2),
            'assessed_obligations' => round((float) (clone $periodBills)->sum('total_tax_due'), 2),
            'current_outstanding' => round((float) PropertyBill::query()->whereIn('id', $billIds)->sum('outstanding_balance'), 2),
            'pending_claims' => round($pendingClaims, 2),
            'bills_originated' => $originated['count'],
            'bills_originated_amount' => $originated['amount'],
            'claims_submitted' => $claimsSubmitted['count'],
            'claims_submitted_amount' => $claimsSubmitted['amount'],
            'bill_count' => (clone $periodBills)->count(),
            'property_count' => (clone $periodBills)->whereNotNull('property_id')->distinct()->count('property_id'),
            'window' => $window,
        ]);
    }

    /**
     * Bills/activities not attributable to any reported operational section.
     *
     * @param  array<int, Section>  $sections
     * @param  array<string, mixed>  $window
     * @return array<string, mixed>
     */
    private function unattributedScorecard(array $window, array $sections): array
    {
        $codes = array_values(array_filter(array_map(fn (Section $section) => $section->code, $sections)));
        $sectionIds = array_map(fn (Section $section) => (int) $section->id, $sections);

        $billIds = $this->unattributedOriginatedBillQuery($sectionIds)->select('property_bills.id');
        $periodBills = PropertyBill::query()->whereIn('id', $billIds)
            ->whereBetween('date_logged', [$window['start'], $window['end']]);

        $collections = $this->unattributedVerifiedCollections($codes, $window);
        $pendingClaims = $this->unattributedPendingClaims($codes);
        $claimsSubmitted = $this->unattributedSubmittedClaims($codes, $window);
        $originated = $this->unattributedOriginated($window);

        return $this->presentScorecard([
            'level' => 'unattributed',
            'section_id' => null,
            'section_code' => null,
            'label' => 'Unattributed',
            'currency' => 'USD',
            'approved_target' => 0.0,
            'target_count' => 0,
            'verified_collections' => round($collections, 2),
            'assessed_obligations' => round((float) (clone $periodBills)->sum('total_tax_due'), 2),
            'current_outstanding' => round((float) PropertyBill::query()->whereIn('id', $billIds)->sum('outstanding_balance'), 2),
            'pending_claims' => round($pendingClaims, 2),
            'bills_originated' => $originated['count'],
            'bills_originated_amount' => $originated['amount'],
            'claims_submitted' => $claimsSubmitted['count'],
            'claims_submitted_amount' => $claimsSubmitted['amount'],
            'bill_count' => (clone $periodBills)->count(),
            'property_count' => (clone $periodBills)->whereNotNull('property_id')->distinct()->count('property_id'),
            'window' => $window,
        ]);
    }

    /**
     * Bill-level drill-down for one scorecard scope.
     *
     * @param  array<string, mixed>  $window
     * @return array<string, mixed>
     */
    public function drill(User $user, array $window, string $scopeKey, int $limit = 500): array
    {
        [$level, $sectionId, $sectionCode] = $this->resolveScopeKey($user, $scopeKey);

        $billIds = $this->billIdsForScope($level, $sectionId, $sectionCode);

        $bills = PropertyBill::query()
            ->whereIn('id', $billIds)
            ->with('accountStaff:id,full_name,section_id')
            ->orderByDesc('date_logged')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $collections = Payment::query()
            ->whereIn('bill_id', $bills->pluck('id'))
            ->whereNotNull('verified_at')
            ->whereBetween('verified_at', [$window['start'], $window['end']])
            ->selectRaw('bill_id, SUM(amount) as collected')
            ->groupBy('bill_id')
            ->pluck('collected', 'bill_id');

        $pending = PaymentVerification::query()
            ->whereIn('bill_id', $bills->pluck('id'))
            ->where('verification_status', PaymentVerification::STATUS_PENDING)
            ->selectRaw('bill_id, SUM(amount_claimed) as claimed')
            ->groupBy('bill_id')
            ->pluck('claimed', 'bill_id');

        return [
            'scope_key' => $scopeKey,
            'period' => $this->presentWindow($window),
            'rows' => $bills->map(fn (PropertyBill $bill) => [
                'id' => $bill->id,
                'document_number' => $bill->document_number,
                'property_id' => $bill->property_id,
                'tin' => $bill->tin,
                'taxpayer_name' => $bill->taxpayer_name,
                'tax_period' => $bill->tax_period,
                'date_logged' => $bill->date_logged?->toDateString(),
                'total_tax_due' => (float) $bill->total_tax_due,
                'outstanding_balance' => (float) $bill->outstanding_balance,
                'verified_collections' => round((float) ($collections[$bill->id] ?? 0), 2),
                'pending_claims' => round((float) ($pending[$bill->id] ?? 0), 2),
                'account_staff' => $bill->accountStaff?->full_name,
                'section' => $bill->accountStaff?->section_id
                    ? Section::query()->whereKey($bill->accountStaff->section_id)->value('name')
                    : null,
            ])->values()->all(),
            'truncated' => $bills->count() >= $limit,
        ];
    }

    /**
     * Scorecard rows for CSV / XLSX / PDF export.
     *
     * @param  array<string, mixed>  $window
     * @return array<int, array<string, mixed>>
     */
    public function exportRows(array $summary): array
    {
        $rows = [];
        foreach ($summary['sections'] as $card) {
            $rows[] = $card;
        }
        if ($summary['unattributed']) {
            $rows[] = $summary['unattributed'];
        }
        if ($rows === [] && $summary['totals']) {
            $rows[] = $summary['totals'];
        }

        return array_map(fn (array $card) => [
            'Scope' => $card['label'],
            'Level' => $card['level'],
            'Approved Target' => $card['approved_target'],
            'Verified Collections' => $card['verified_collections'],
            'Achievement %' => $card['achievement_percent'],
            'Remaining Target' => $card['remaining_target'],
            'Assessed Obligations' => $card['assessed_obligations'],
            'Bills Originated (count)' => $card['bills_originated'] ?? $card['bill_count'],
            'Bills Originated (amount)' => $card['bills_originated_amount'] ?? $card['assessed_obligations'],
            'Payment Claims Submitted (count)' => $card['claims_submitted'] ?? 0,
            'Payment Claims Submitted (amount)' => $card['claims_submitted_amount'] ?? 0,
            'Current Outstanding (snapshot)' => $card['current_outstanding'],
            'Pending Claims' => $card['pending_claims'],
            'Bills Logged' => $card['bill_count'],
            'Properties' => $card['property_count'],
            'Status' => $card['status'],
        ], $rows);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function presentScorecard(array $attributes): array
    {
        $target = (float) $attributes['approved_target'];
        $collections = (float) $attributes['verified_collections'];
        $hasTarget = (int) $attributes['target_count'] > 0;

        return [
            'level' => $attributes['level'],
            'section_id' => $attributes['section_id'],
            'section_code' => $attributes['section_code'] ?? null,
            'label' => $attributes['label'],
            'currency' => $attributes['currency'],
            'approved_target' => round($target, 2),
            'verified_collections' => round($collections, 2),
            'achievement_percent' => $hasTarget && $target > 0
                ? round(($collections / $target) * 100, 1)
                : null,
            'remaining_target' => $hasTarget ? round(max(0, $target - $collections), 2) : 0.0,
            'assessed_obligations' => round((float) $attributes['assessed_obligations'], 2),
            'current_outstanding' => round((float) $attributes['current_outstanding'], 2),
            'current_outstanding_is_snapshot' => true,
            'pending_claims' => round((float) $attributes['pending_claims'], 2),
            'pending_claims_is_snapshot' => true,
            'bills_originated' => (int) ($attributes['bills_originated'] ?? $attributes['bill_count'] ?? 0),
            'bills_originated_amount' => round((float) ($attributes['bills_originated_amount'] ?? $attributes['assessed_obligations'] ?? 0), 2),
            'claims_submitted' => (int) ($attributes['claims_submitted'] ?? 0),
            'claims_submitted_amount' => round((float) ($attributes['claims_submitted_amount'] ?? 0), 2),
            'bill_count' => (int) $attributes['bill_count'],
            'property_count' => (int) $attributes['property_count'],
            'target_count' => (int) $attributes['target_count'],
            'status' => ! $hasTarget ? 'no_target' : ($collections > 0 ? 'available' : 'no_collections'),
            'period' => $this->presentWindow($attributes['window']),
        ];
    }

    /**
     * @param  array<string, mixed>  $window
     * @return array<string, mixed>
     */
    private function emptyScorecard(string $level, ?int $sectionId, string $label, array $window): array
    {
        return $this->presentScorecard([
            'level' => $level,
            'section_id' => $sectionId,
            'section_code' => null,
            'label' => $label,
            'currency' => 'USD',
            'approved_target' => 0.0,
            'target_count' => 0,
            'verified_collections' => 0.0,
            'assessed_obligations' => 0.0,
            'current_outstanding' => 0.0,
            'pending_claims' => 0.0,
            'bills_originated' => 0,
            'bills_originated_amount' => 0.0,
            'claims_submitted' => 0,
            'claims_submitted_amount' => 0.0,
            'bill_count' => 0,
            'property_count' => 0,
            'window' => $window,
        ]);
    }

    /**
     * Bill IDs used for bill-level scope (drill-down and bill-count/property/
     * outstanding context). Division = all bills. Section = bills originated/lodged
     * by an actor reliably attributable to that operational section. Unattributed =
     * bills whose originating actor/section cannot be reliably established.
     */
    private function billIdsForScope(string $level, ?int $sectionId, ?string $sectionCode = null): Builder
    {
        if ($level === RevenueTarget::LEVEL_DIVISION) {
            return PropertyBill::query()->select('property_bills.id');
        }

        if ($level === 'unattributed') {
            $sectionIds = $this->operationalSectionIds();

            return $this->unattributedOriginatedBillQuery($sectionIds)->select('property_bills.id');
        }

        return PropertyBill::query()
            ->select('property_bills.id')
            ->whereIn('account_staff_id', function ($sub) use ($sectionId): void {
                $sub->select('id')->from('users')->where('section_id', (int) $sectionId);
            });
    }

    /**
     * Verified collections (canonical payments.amount) for the scope/window.
     * Division is department-wide and counted once. Section attribution uses the
     * actual verifying/approving actor's section when reliably attributable to an
     * operational section; otherwise the amount remains unattributed.
     *
     * @param  array<string, mixed>  $window
     */
    private function verifiedCollectionsForScope(string $level, ?int $sectionId, ?string $sectionCode, array $window): float
    {
        $query = Payment::query()
            ->whereNotNull('verified_at')
            ->whereBetween('verified_at', [$window['start'], $window['end']]);

        if ($level === RevenueTarget::LEVEL_DIVISION) {
            return (float) $query->sum('amount');
        }

        if ($level === 'unattributed') {
            $operational = $this->operationalSectionIds();

            return (float) $query->where(function ($q) use ($operational): void {
                $q->whereNull('verified_by');
                if ($operational !== []) {
                    $q->orWhereNotIn('verified_by', function ($sub) use ($operational): void {
                        $sub->select('id')->from('users')->whereIn('section_id', $operational);
                    });
                } else {
                    $q->orWhereNotNull('verified_by');
                }
            })->sum('amount');
        }

        return (float) $query
            ->whereIn('verified_by', function ($sub) use ($sectionId): void {
                $sub->select('id')->from('users')->where('section_id', (int) $sectionId);
            })
            ->sum('amount');
    }

    /**
     * Pending payment claims (snapshot). Submission is attributed to the actual
     * claim submitter's section when reliably attributable.
     */
    private function pendingClaimsForScope(string $level, ?int $sectionId, ?string $sectionCode): float
    {
        $query = PaymentVerification::query()
            ->where('verification_status', PaymentVerification::STATUS_PENDING);

        if ($level === RevenueTarget::LEVEL_DIVISION) {
            return (float) $query->sum('amount_claimed');
        }

        if ($level === 'unattributed') {
            $operational = $this->operationalSectionIds();

            return (float) $query->where(function ($q) use ($operational): void {
                $q->whereNull('claimed_by');
                if ($operational !== []) {
                    $q->orWhereNotIn('claimed_by', function ($sub) use ($operational): void {
                        $sub->select('id')->from('users')->whereIn('section_id', $operational);
                    });
                } else {
                    $q->orWhereNotNull('claimed_by');
                }
            })->sum('amount_claimed');
        }

        return (float) $query
            ->whereIn('claimed_by', function ($sub) use ($sectionId): void {
                $sub->select('id')->from('users')->where('section_id', (int) $sectionId);
            })
            ->sum('amount_claimed');
    }

    /**
     * Payment-claim submission activity (workflow activity, not verified collection).
     * Attributed to the actual submitter's operational section. Uses the claim record
     * creation time as the submission timestamp (no separate claimed_at column exists).
     *
     * @param  array<string, mixed>  $window
     * @return array{count:int,amount:float}
     */
    private function submittedClaimsForScope(string $level, ?int $sectionId, ?string $sectionCode, array $window): array
    {
        $query = PaymentVerification::query()
            ->whereBetween('created_at', [$window['start'], $window['end']]);

        if ($level === 'unattributed') {
            $operational = $this->operationalSectionIds();
            $query->where(function ($q) use ($operational): void {
                $q->whereNull('claimed_by');
                if ($operational !== []) {
                    $q->orWhereNotIn('claimed_by', function ($sub) use ($operational): void {
                        $sub->select('id')->from('users')->whereIn('section_id', $operational);
                    });
                } else {
                    $q->orWhereNotNull('claimed_by');
                }
            });
        } elseif ($level === RevenueTarget::LEVEL_SECTION) {
            $query->whereIn('claimed_by', function ($sub) use ($sectionId): void {
                $sub->select('id')->from('users')->where('section_id', (int) $sectionId);
            });
        }

        return [
            'count' => (int) (clone $query)->count(),
            'amount' => round((float) (clone $query)->sum('amount_claimed'), 2),
        ];
    }

    /**
     * Bill origination/lodging activity. Attributed only when the account_staff
     * actor is reliably in an operational section; SYS/admin/non-operational
     * ownership is not treated as proof of original lodging section.
     *
     * @param  array<string, mixed>  $window
     * @return array{count:int,amount:float}
     */
    private function originatedForScope(string $level, ?int $sectionId, ?string $sectionCode, array $window): array
    {
        if ($level === RevenueTarget::LEVEL_DIVISION) {
            $query = PropertyBill::query()->whereBetween('date_logged', [$window['start'], $window['end']]);
        } elseif ($level === 'unattributed') {
            $query = $this->unattributedOriginatedBillQuery($this->operationalSectionIds())
                ->whereBetween('date_logged', [$window['start'], $window['end']]);
        } else {
            $query = PropertyBill::query()
                ->whereBetween('date_logged', [$window['start'], $window['end']])
                ->whereIn('account_staff_id', function ($sub) use ($sectionId): void {
                    $sub->select('id')->from('users')->where('section_id', (int) $sectionId);
                });
        }

        return [
            'count' => (int) (clone $query)->count(),
            'amount' => round((float) (clone $query)->sum('total_tax_due'), 2),
        ];
    }

    private function unattributedVerifiedCollections(array $operationalCodes, array $window): float
    {
        return $this->verifiedCollectionsForScope('unattributed', null, null, $window);
    }

    private function unattributedPendingClaims(array $operationalCodes): float
    {
        return $this->pendingClaimsForScope('unattributed', null, null);
    }

    private function unattributedSubmittedClaims(array $operationalCodes, array $window): array
    {
        return $this->submittedClaimsForScope('unattributed', null, null, $window);
    }

    private function unattributedOriginated(array $window): array
    {
        return $this->originatedForScope('unattributed', null, null, $window);
    }

    /**
     * Bills whose originating/lodging actor is not reliably attributable to an
     * operational section (null owner, or owner in non-operational/SYS/MGT section).
     *
     * @param  array<int, int>  $operationalSectionIds
     */
    private function unattributedOriginatedBillQuery(array $operationalSectionIds): Builder
    {
        return PropertyBill::query()->where(function (Builder $outer) use ($operationalSectionIds): void {
            $outer->whereNull('account_staff_id');
            if ($operationalSectionIds !== []) {
                $outer->orWhereNotIn('account_staff_id', function ($sub) use ($operationalSectionIds): void {
                    $sub->select('id')->from('users')->whereIn('section_id', $operationalSectionIds);
                });
            } else {
                $outer->orWhereNotNull('account_staff_id');
            }
        });
    }

    /**
     * @return array<int, int>
     */
    private function operationalSectionIds(): array
    {
        return array_map(
            fn (Section $section) => (int) $section->id,
            $this->access->operationalSections()
        );
    }

    /**
     * @return array{0: string, 1: int|null, 2: string|null}
     */
    private function resolveScopeKey(User $user, string $scopeKey): array
    {
        $scope = $this->access->revenueScope($user);
        abort_unless($scope, 403, 'Revenue performance is available at section or division scope.');

        if ($scopeKey === 'division') {
            abort_unless($scope['level'] === RevenueTarget::LEVEL_DIVISION, 403, 'This scope is outside your data access.');

            return [RevenueTarget::LEVEL_DIVISION, null, null];
        }

        if ($scopeKey === 'unattributed') {
            abort_unless($scope['level'] === RevenueTarget::LEVEL_DIVISION, 403, 'This scope is outside your data access.');

            return ['unattributed', null, null];
        }

        if (str_starts_with($scopeKey, 'section:')) {
            $sectionId = (int) substr($scopeKey, strlen('section:'));
            if ($scope['level'] === RevenueTarget::LEVEL_SECTION) {
                abort_unless((int) $scope['section_id'] === $sectionId, 403, 'This scope is outside your data access.');
            }
            $code = Section::query()->whereKey($sectionId)->value('code');

            return [RevenueTarget::LEVEL_SECTION, $sectionId, is_string($code) ? $code : null];
        }

        abort(422, 'Unknown revenue scope.');
    }

    /**
     * @param  array<string, mixed>  $window
     * @return array<string, mixed>
     */
    private function presentWindow(array $window): array
    {
        return [
            'key' => $window['key'],
            'label' => $window['label'],
            'start_date' => $window['start_date'],
            'end_date' => $window['end_date'],
            'timezone' => $window['timezone'],
        ];
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function measureDefinitions(): array
    {
        return [
            ['key' => 'approved_target', 'label' => 'Approved revenue target', 'note' => 'Approved organizational target for the selected period.'],
            ['key' => 'verified_collections', 'label' => 'Verified collections', 'note' => 'Sum of canonical verified payments by verification date. Department total is counted once; section attribution uses the actual verifying/approving actor section when reliably attributable.'],
            ['key' => 'achievement_percent', 'label' => 'Achievement', 'note' => 'Verified Collections / Approved Revenue Target x 100.'],
            ['key' => 'remaining_target', 'label' => 'Remaining target', 'note' => 'Approved target minus verified collections (never below zero).'],
            ['key' => 'assessed_obligations', 'label' => 'Assessed obligations', 'note' => 'Total tax due on bills logged in the period. Not money collected.'],
            ['key' => 'bills_originated', 'label' => 'Bills originated/lodged', 'note' => 'Bills logged in period attributed to the originating/lodging actor section only when reliably attributable.'],
            ['key' => 'claims_submitted', 'label' => 'Payment claims submitted', 'note' => 'Payment claims submitted in period (workflow activity) attributed to the actual submitting actor section when reliably attributable. Not verified collections.'],
            ['key' => 'current_outstanding', 'label' => 'Current outstanding (snapshot)', 'note' => 'Current outstanding balance across scoped bills. A snapshot, never a historical period-end balance.'],
            ['key' => 'pending_claims', 'label' => 'Pending claims (snapshot)', 'note' => 'Claims still awaiting verification, attributed to submitting actor section when reliably attributable. Not collected revenue.'],
            ['key' => 'bill_count', 'label' => 'Bills logged', 'note' => 'Bills logged in the period within scope.'],
            ['key' => 'property_count', 'label' => 'Properties', 'note' => 'Distinct properties on bills logged in the period within scope.'],
        ];
    }
}
