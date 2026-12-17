<?php

namespace Tests\Feature;

use App\Models\EnforcementDistrict;
use App\Models\Payment;
use App\Models\PaymentVerification;
use App\Models\PropertyBill;
use App\Models\SavedReportConfiguration;
use App\Models\StaffTarget;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\Concerns\LocalDemoUsers;
use Tests\TestCase;

/**
 * Gate 6 — Reporting / KPI reconciliation: every report total must equal the
 * authoritative table count/sum. Seeds a controlled business subset and proves
 * each operational report agrees with direct DB aggregates (no join over-counts,
 * no drift).
 */
class ReportingReconciliationTest extends TestCase
{
    use LocalDemoUsers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function assistantCommissioner(): User
    {
        return User::where('email', 'ac@test.lra')->firstOrFail();
    }

    private function makeBill(string $doc, string $propertyId, float $total, string $paymentStatus): PropertyBill
    {
        return PropertyBill::create([
            'document_number' => $doc,
            'property_id' => $propertyId,
            'property_tax_amount' => $total,
            'taxpayer_name' => 'Reconciliation Taxpayer',
            'property_classification' => 'Residential',
            'property_address' => 'Reconcile Ave',
            'tax_amount' => $total,
            'interest_charged' => 0,
            'penalty_charged' => 0,
            'total_tax_due' => $total,
            'outstanding_balance' => $paymentStatus === 'Paid' ? 0 : $total,
            'tax_period' => '2026',
            'payment_status' => $paymentStatus,
            'delivery_status' => PropertyBill::DELIVERY_STAGES[0],
            'case_status' => PropertyBill::CASE_STATUSES[0],
            'date_logged' => now()->toDateString(),
        ]);
    }

    public function test_bills_and_collections_reports_reconcile_to_authoritative_values(): void
    {
        $ac = $this->assistantCommissioner();

        $b1 = $this->makeBill('2026/REC-1', 'REG-REC-1', 1000, 'Paid');
        $b2 = $this->makeBill('2026/REC-2', 'REG-REC-2', 500, 'Unpaid');
        $this->makeBill('2026/REC-3', 'REG-REC-3', 250, 'Unpaid');
        $b4 = $this->makeBill('2026/REC-4', 'REG-REC-4', 300, 'Paid');
        $this->makeBill('2026/REC-5', 'REG-REC-5', 75, 'Unpaid');

        $verifier = $ac;
        Payment::create([
            'bill_id' => $b1->id,
            'document_number' => '2026/REC-1',
            'amount' => 1000,
            'payment_period' => '2026',
            'receipt_number' => 'PAY-REC-1',
            'verified_by' => $verifier->id,
            'verified_at' => now(),
        ]);
        Payment::create([
            'bill_id' => $b4->id,
            'document_number' => '2026/REC-4',
            'amount' => 300,
            'payment_period' => '2026',
            'receipt_number' => 'PAY-REC-4',
            'verified_by' => $verifier->id,
            'verified_at' => now(),
        ]);

        PaymentVerification::create([
            'bill_id' => $b2->id,
            'claimed_by' => $verifier->id,
            'property_id' => 'REG-REC-2',
            'document_number' => '2026/REC-2',
            'receipt_number' => 'CLAIM-REC-2',
            'receipt_bill_number' => '2026/REC-2',
            'amount_claimed' => 200,
            'payment_period' => '2026',
            'receipt_date' => now()->toDateString(),
            'match_status' => 'Pending',
            'verification_status' => 'Pending',
        ]);

        Sanctum::actingAs($ac);

        $bills = $this->getJson('/api/v1/reports/bills?per_page=50')->assertOk()->json('data.rows');
        $this->assertSame(PropertyBill::count(), $bills['total'], 'The bills register must count every bill.');

        $collections = $this->getJson('/api/v1/reports/collections?per_page=50')->assertOk()->json('data.totals');
        $this->assertSame(Payment::count(), $collections['count'], 'Collections count must equal verified payments.');
        $this->assertSame(
            round((float) Payment::sum('amount'), 2),
            (float) $collections['verified_amount'],
            'Verified amount must equal the authoritative payment sum.',
        );

        $queue = $this->getJson('/api/v1/reports/payment-queue?per_page=50')->assertOk()->json('data');
        $this->assertSame(PaymentVerification::count(), $queue['rows']['total'], 'The queue register must count every claim.');
    }

    public function test_report_quarter_filters_use_calendar_boundaries_and_validate_date_ranges(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 7)->setTime(12, 0));
        $ac = $this->assistantCommissioner();

        foreach ([
            ['2026/QPREV-1', '2026-07-01'],
            ['2026/QPREV-2', '2026-09-30'],
            ['2026/QCURR-1', '2026-10-01'],
            ['2026/QCURR-2', '2026-12-31'],
            ['2027/QNEXT-1', '2027-01-01'],
        ] as [$document, $date]) {
            $bill = $this->makeBill($document, 'REG-'.$document, 100, 'Unpaid');
            $bill->forceFill([
                'date_logged' => $date,
                'recipient_type' => 'QuarterFilterTest',
            ])->save();
        }

        Sanctum::actingAs($ac);

        $currentQuarter = $this->getJson('/api/v1/reports/bills?filter=quarter&recipient_type=QuarterFilterTest')
            ->assertOk()
            ->json('data.rows');
        $this->assertSame(2, $currentQuarter['total']);

        $previousQuarter = $this->getJson('/api/v1/reports/bills?filter=previous_quarter&recipient_type=QuarterFilterTest')
            ->assertOk()
            ->json('data.rows');
        $this->assertSame(2, $previousQuarter['total']);

        $this->getJson('/api/v1/reports/bills?start_date=2026-12-01&end_date=2026-11-01')
            ->assertUnprocessable();
        $this->getJson('/api/v1/reports/bills?start_date=not-a-date')
            ->assertUnprocessable();
    }

    public function test_register_reports_paginate_matching_records_and_exports_keep_the_full_dataset(): void
    {
        $ac = $this->assistantCommissioner();
        for ($i = 1; $i <= 23; $i++) {
            $bill = $this->makeBill('2026/PAGE-'.$i, 'REG-PAGE-'.$i, 100, 'Unpaid');
            $bill->forceFill(['recipient_type' => 'PaginationTest'])->save();
        }

        Sanctum::actingAs($ac);

        $page = $this->getJson('/api/v1/reports/bills?recipient_type=PaginationTest&per_page=10&page=3')
            ->assertOk()
            ->json('data.rows');
        $this->assertSame(23, $page['total']);
        $this->assertSame(3, $page['current_page']);
        $this->assertCount(3, $page['data']);

        $this->getJson('/api/v1/reports/bills?per_page=101')->assertUnprocessable();

        $csv = $this->get('/api/v1/reports/bills/export?recipient_type=PaginationTest&format=csv')
            ->assertOk()
            ->getContent();
        $this->assertSame(23, substr_count($csv, '2026/PAGE-'));

        $selectedCsv = $this->get('/api/v1/reports/bills/export?recipient_type=PaginationTest&columns[]=property_id&columns[]=total_tax_due&format=csv')
            ->assertOk()
            ->getContent();
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, substr($selectedCsv, 3));
        rewind($stream);
        $selectedRows = [];
        while (($row = fgetcsv($stream)) !== false) {
            $selectedRows[] = $row;
        }
        fclose($stream);
        $this->assertSame(['Property ID', 'Total Due'], $selectedRows[0]);
        $this->assertCount(24, $selectedRows);
    }

    public function test_register_and_analytics_xlsx_exports_include_summaries_and_records(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 7)->setTime(12, 0));
        $bill = $this->makeBill('XLSX-REPORT-1', 'REG-XLSX-1', 425, 'Unpaid');
        $bill->forceFill([
            'recipient_type' => 'XlsxExportTest',
            'property_classification' => 'XlsxExportTest',
            'taxpayer_name' => 'Liberia Property Holdings and Development Corporation Example Taxpayer',
            'property_address' => '12 Broad Street, Mamba Point, Monrovia, Montserrado County',
        ])->save();

        Sanctum::actingAs($this->assistantCommissioner());

        $registerResponse = $this->get('/api/v1/reports/bills/export?recipient_type=XlsxExportTest&format=xlsx')
            ->assertOk();
        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $registerResponse->baseResponse->headers->get('Content-Type'),
        );
        $sampleDirectory = getenv('RETD_EXPORT_SAMPLE_DIR');
        if ($sampleDirectory && is_dir($sampleDirectory)) {
            $this->assertTrue(copy(
                $registerResponse->baseResponse->getFile()->getPathname(),
                $sampleDirectory.DIRECTORY_SEPARATOR.'RETD_Operational_Register_Sample.xlsx'
            ));
            $csv = $this->get('/api/v1/reports/bills/export?recipient_type=XlsxExportTest&format=csv')
                ->assertOk()
                ->getContent();
            $this->assertNotFalse(file_put_contents(
                $sampleDirectory.DIRECTORY_SEPARATOR.'RETD_Operational_Register_Sample.csv',
                $csv
            ));
            $pdf = $this->get('/api/v1/reports/bills/export?recipient_type=XlsxExportTest&format=pdf')
                ->assertOk()
                ->getContent();
            $this->assertNotFalse(file_put_contents(
                $sampleDirectory.DIRECTORY_SEPARATOR.'RETD_Operational_Register_Sample.pdf',
                $pdf
            ));
        }
        $registerPath = $registerResponse->baseResponse->getFile()->getPathname();
        $workbook = IOFactory::load($registerPath);
        $details = $workbook->getSheetByName('Detailed Records');
        $this->assertNotNull($details);
        $this->assertSame('A2', $details->getFreezePane());
        $this->assertCount(1, $details->getTableCollection());
        $this->assertSame('XLSX-REPORT-1', $details->getCell('C2')->getValue());
        $this->assertSame(425.0, $details->getCell('E2')->getValue());
        $this->assertStringContainsString('$', $details->getCell('E2')->getStyle()->getNumberFormat()->getFormatCode());
        $this->assertNotEmpty($details->getStyle('F2')->getConditionalStyles());
        $workbook->disconnectWorksheets();

        $registerParts = $this->readXlsxParts($registerResponse, [
            'xl/workbook.xml',
            'xl/sharedStrings.xml',
            'xl/worksheets/sheet1.xml',
            'xl/worksheets/sheet2.xml',
        ]);
        $this->assertStringContainsString('Summary', $registerParts['xl/workbook.xml']);
        $this->assertStringContainsString('Detailed Records', $registerParts['xl/workbook.xml']);
        $this->assertStringContainsString('Total bills', $registerParts['xl/sharedStrings.xml']);
        $this->assertStringContainsString('XLSX-REPORT-1', $registerParts['xl/sharedStrings.xml']);

        $analyticsResponse = $this->get('/api/v1/dashboard/analytics/export?metric=bills&range=custom&from=2026-11-07&to=2026-11-07&compare=previous&format=xlsx')
            ->assertOk();
        $analyticsReader = IOFactory::createReader('Xlsx');
        $analyticsReader->setIncludeCharts(true);
        $analyticsWorkbook = $analyticsReader->load($analyticsResponse->baseResponse->getFile()->getPathname());
        $this->assertCount(1, $analyticsWorkbook->getSheetByName('Distribution')->getChartCollection());
        $this->assertCount(1, $analyticsWorkbook->getSheetByName('Breakdown')->getChartCollection());
        $analyticsWorkbook->disconnectWorksheets();
        $analyticsParts = $this->readXlsxParts($analyticsResponse, [
            'xl/workbook.xml',
            'xl/sharedStrings.xml',
            'xl/worksheets/sheet1.xml',
            'xl/worksheets/sheet4.xml',
        ]);
        $this->assertStringContainsString('Distribution', $analyticsParts['xl/workbook.xml']);
        $this->assertStringContainsString('Breakdown', $analyticsParts['xl/workbook.xml']);
        $this->assertStringContainsString('Details', $analyticsParts['xl/workbook.xml']);
        $this->assertStringContainsString('Previous same-length period', $analyticsParts['xl/sharedStrings.xml']);
        $this->assertStringContainsString('XLSX-REPORT-1', $analyticsParts['xl/sharedStrings.xml']);
    }

    public function test_analytics_exports_all_filtered_records_beyond_the_visible_page(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 7)->setTime(12, 0));
        $ac = $this->assistantCommissioner();
        for ($i = 1; $i <= 15; $i++) {
            $bill = $this->makeBill('ANALYTICS-FULL-'.$i, 'REG-ANALYTICS-FULL-'.$i, 100 + $i, 'Unpaid');
            $bill->forceFill(['property_classification' => 'AnalyticsFullExportTest'])->save();
        }

        Sanctum::actingAs($ac);
        $dashboard = $this->getJson('/api/v1/dashboard/analytics?metric=bills&range=custom&from=2026-11-07&to=2026-11-07&property_classification=AnalyticsFullExportTest&per_page=5')
            ->assertOk()
            ->json('data.records');
        $this->assertSame(15, $dashboard['total']);
        $this->assertCount(5, $dashboard['rows']);

        $csv = $this->get('/api/v1/dashboard/analytics/export?metric=bills&range=custom&from=2026-11-07&to=2026-11-07&property_classification=AnalyticsFullExportTest&per_page=5&format=csv')
            ->assertOk()
            ->getContent();
        $this->assertSame("\xEF\xBB\xBF", substr($csv, 0, 3));
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, substr($csv, 3));
        rewind($stream);
        $csvRows = [];
        while (($row = fgetcsv($stream)) !== false) {
            $csvRows[] = $row;
        }
        fclose($stream);
        $this->assertCount(16, $csvRows);
        $this->assertSame('ANALYTICS-FULL-15', $csvRows[1][0]);
    }

    private function readXlsxParts($response, array $members): array
    {
        $path = $response->baseResponse->getFile()->getPathname();
        $archive = new \ZipArchive;
        $opened = $archive->open($path);

        try {
            $this->assertSame(true, $opened, 'The downloaded workbook must be a readable ZIP archive.');
            $parts = [];
            foreach ($members as $member) {
                $content = $archive->getFromName($member);
                $this->assertNotFalse($content, "The workbook must contain {$member}.");
                $parts[$member] = $content;
            }

            return $parts;
        } finally {
            if ($opened === true) {
                $archive->close();
            }
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_register_sorting_is_validated_and_applies_to_the_list_and_export(): void
    {
        $ac = $this->assistantCommissioner();
        foreach ([
            ['SORT-LOW', 'REG-SORT-LOW', 100],
            ['SORT-HIGH', 'REG-SORT-HIGH', 900],
            ['SORT-MID', 'REG-SORT-MID', 500],
        ] as [$document, $propertyId, $total]) {
            $bill = $this->makeBill($document, $propertyId, $total, 'Unpaid');
            $bill->forceFill(['recipient_type' => 'SortTest'])->save();
        }

        Sanctum::actingAs($ac);

        $rows = $this->getJson('/api/v1/reports/bills?recipient_type=SortTest&sort_by=total_tax_due&sort_direction=asc')
            ->assertOk()
            ->json('data.rows.data');
        $this->assertSame(['REG-SORT-LOW', 'REG-SORT-MID', 'REG-SORT-HIGH'], array_column($rows, 'property_id'));

        $csv = $this->get('/api/v1/reports/bills/export?recipient_type=SortTest&sort_by=total_tax_due&sort_direction=asc&format=csv')
            ->assertOk()
            ->getContent();
        $this->assertLessThan(strpos($csv, 'REG-SORT-MID'), strpos($csv, 'REG-SORT-LOW'));
        $this->assertLessThan(strpos($csv, 'REG-SORT-HIGH'), strpos($csv, 'REG-SORT-MID'));

        $this->getJson('/api/v1/reports/bills?sort_by=not-a-column&sort_direction=asc')->assertUnprocessable();
        $this->getJson('/api/v1/reports/bills?sort_by=total_tax_due&sort_direction=sideways')->assertUnprocessable();
    }

    public function test_analytics_periods_use_calendar_quarters_and_validate_custom_ranges(): void
    {
        $this->travelTo(now()->setDate(2019, 11, 7)->setTime(12, 0));
        $ac = $this->assistantCommissioner();

        foreach ([
            ['2019/ANPREV', '2019-09-30'],
            ['2019/ANCURR', '2019-10-01'],
        ] as [$document, $date]) {
            $bill = $this->makeBill($document, 'REG-'.$document, 100, 'Unpaid');
            $bill->forceFill([
                'date_logged' => $date,
                'recipient_type' => 'AnalyticsQuarterTest',
            ])->save();
        }

        Sanctum::actingAs($ac);

        $current = $this->getJson('/api/v1/dashboard/analytics?metric=bills&range=quarter')
            ->assertOk()
            ->json('data');
        $this->assertSame(['2019-10-01', '2019-11-07'], [$current['meta']['range']['start'], $current['meta']['range']['end']]);
        $this->assertSame(1, collect($current['kpis'])->firstWhere('key', 'total')['value']);

        $previous = $this->getJson('/api/v1/dashboard/analytics?metric=bills&range=previous_quarter')
            ->assertOk()
            ->json('data');
        $this->assertSame(['2019-07-01', '2019-09-30'], [$previous['meta']['range']['start'], $previous['meta']['range']['end']]);

        $this->getJson('/api/v1/dashboard/analytics?metric=bills&range=custom&from=2019-12-01&to=2019-11-01')
            ->assertUnprocessable();
        $this->getJson('/api/v1/dashboard/analytics?metric=bills&range=custom&from=invalid')
            ->assertUnprocessable();
    }

    public function test_analytics_can_compare_kpis_with_the_previous_same_length_period(): void
    {
        $this->travelTo(now()->setDate(2019, 11, 7)->setTime(12, 0));
        $ac = $this->assistantCommissioner();

        foreach ([
            ['CMP-CURRENT', 'REG-CMP-CURRENT', '2019-11-05'],
            ['CMP-PREV-1', 'REG-CMP-PREV-1', '2019-11-02'],
            ['CMP-PREV-2', 'REG-CMP-PREV-2', '2019-11-04'],
        ] as [$document, $propertyId, $date]) {
            $bill = $this->makeBill($document, $propertyId, 100, 'Unpaid');
            $bill->forceFill(['date_logged' => $date])->save();
        }

        Sanctum::actingAs($ac);

        $response = $this->getJson('/api/v1/dashboard/analytics?metric=bills&range=custom&from=2019-11-05&to=2019-11-07&compare=previous')
            ->assertOk()
            ->json('data');
        $this->assertSame(1, collect($response['kpis'])->firstWhere('key', 'total')['value']);
        $this->assertSame(['2019-11-02', '2019-11-04'], [
            $response['comparison']['range']['start'],
            $response['comparison']['range']['end'],
        ]);
        $this->assertSame(2, collect($response['comparison']['kpis'])->firstWhere('key', 'total')['value']);

        $csv = $this->get('/api/v1/dashboard/analytics/export?metric=bills&range=custom&from=2019-11-05&to=2019-11-07&compare=previous&format=csv')
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Document #', $csv);
        $this->assertStringContainsString('CMP-CURRENT', $csv);
        $this->assertStringNotContainsString('Previous same-length period', $csv);

        $this->getJson('/api/v1/dashboard/analytics?metric=bills&compare=unsupported')
            ->assertUnprocessable();
    }

    public function test_bill_analytics_groups_and_drills_by_assigned_tax_district(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 7)->setTime(12, 0));
        $ac = $this->assistantCommissioner();
        $district = EnforcementDistrict::create(['name' => 'Reporting Test District']);

        $assignedBill = $this->makeBill('GEO-ASSIGNED', 'REG-GEO-ASSIGNED', 300, 'Unpaid');
        $assignedBill->forceFill([
            'property_classification' => 'GeographyReportTest',
            'primary_tax_district_id' => $district->id,
        ])->save();
        $unassignedBill = $this->makeBill('GEO-UNASSIGNED', 'REG-GEO-UNASSIGNED', 200, 'Unpaid');
        $unassignedBill->forceFill(['property_classification' => 'GeographyReportTest'])->save();

        Sanctum::actingAs($ac);

        $analytics = $this->getJson('/api/v1/dashboard/analytics?metric=bills&range=custom&from=2026-11-07&to=2026-11-07&property_classification=GeographyReportTest&group_by=district')
            ->assertOk()
            ->json('data');
        $labels = array_column($analytics['bar']['data'], 'label');
        sort($labels);
        $this->assertSame(['Reporting Test District', 'Unassigned / no district'], $labels);
        $this->assertEquals([1, 1], array_column($analytics['bar']['data'], 'value'));

        $drilldown = $this->getJson('/api/v1/dashboard/analytics?metric=bills&range=custom&from=2026-11-07&to=2026-11-07&property_classification=GeographyReportTest&record_dim=district&record_value=Reporting%20Test%20District')
            ->assertOk()
            ->json('data.records');
        $this->assertSame(1, $drilldown['total']);
        $this->assertSame('REG-GEO-ASSIGNED', $drilldown['rows'][0][1]);
    }

    public function test_saved_report_configurations_are_validated_and_private_to_the_owner(): void
    {
        $ac = $this->assistantCommissioner();
        $valuationManager = User::where('email', 'val.manager@test.lra')->firstOrFail();

        Sanctum::actingAs($ac);
        $saved = $this->postJson('/api/v1/reports/saved', [
            'name' => 'District comparison',
            'report_type' => 'analytics',
            'report_key' => 'bills',
            'configuration' => [
                'range' => 'quarter',
                'groupBy' => 'district',
                'compare' => true,
            ],
        ])->assertCreated()
            ->assertJsonPath('data.name', 'District comparison')
            ->assertJsonPath('data.configuration.groupBy', 'district')
            ->json('data');

        $this->getJson('/api/v1/reports/saved?report_type=analytics&report_key=bills')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->postJson('/api/v1/reports/saved', [
            'name' => 'Default bills register',
            'report_type' => 'register',
            'report_key' => 'bills',
            'configuration' => [
                'quick' => '',
                'startDate' => '',
                'endDate' => '',
                'filters' => [],
                'sort' => ['key' => '', 'direction' => 'asc'],
                'columns' => ['property_id', 'tin'],
            ],
        ])->assertCreated();

        $this->putJson('/api/v1/reports/saved/'.$saved['id'], [
            'name' => 'Updated district comparison',
            'report_type' => 'analytics',
            'report_key' => 'bills',
            'configuration' => ['range' => 'previous_quarter', 'groupBy' => 'district'],
        ])->assertOk()->assertJsonPath('data.name', 'Updated district comparison');

        $this->postJson('/api/v1/reports/saved', [
            'name' => 'Invalid report',
            'report_type' => 'analytics',
            'report_key' => 'bills',
            'configuration' => ['unknown_filter' => 'value'],
        ])->assertUnprocessable();
        $this->postJson('/api/v1/reports/saved', [
            'name' => 'Invalid date range',
            'report_type' => 'analytics',
            'report_key' => 'bills',
            'configuration' => [
                'range' => 'custom',
                'from' => '2026-12-01',
                'to' => '2026-11-01',
            ],
        ])->assertUnprocessable();

        Sanctum::actingAs($valuationManager);
        $this->getJson('/api/v1/reports/saved?report_type=analytics&report_key=bills')
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->putJson('/api/v1/reports/saved/'.$saved['id'], [
            'name' => 'Attempted update',
            'report_type' => 'analytics',
            'report_key' => 'bills',
            'configuration' => ['range' => 'month'],
        ])->assertNotFound();
        $this->deleteJson('/api/v1/reports/saved/'.$saved['id'])->assertNotFound();

        $this->assertSame(2, SavedReportConfiguration::count());
    }

    public function test_kpi_summary_reconciles_to_authoritative_counts(): void
    {
        $ac = $this->assistantCommissioner();

        $this->makeBill('2026/REC-6', 'REG-REC-6', 460, 'Unpaid');

        $billsKpis = $this->actingAs($ac)->getJson('/api/v1/dashboard/analytics?metric=bills')->assertOk()->json('data.kpis');
        $collectionsKpis = $this->actingAs($ac)->getJson('/api/v1/dashboard/analytics?metric=collections')->assertOk()->json('data.kpis');

        $this->assertSame(
            PropertyBill::count(),
            collect($billsKpis)->firstWhere('key', 'total')['value'],
            'Billing total KPI must equal the authoritative bill count.',
        );

        $this->assertSame(
            round((float) Payment::sum('amount'), 2),
            (float) collect($collectionsKpis)->firstWhere('key', 'verified_amount')['value'],
            'Collections KPI must equal the authoritative payment sum.',
        );
    }

    public function test_enforcement_report_reconciles_task_counts_without_join_overcount(): void
    {
        $ac = $this->assistantCommissioner();

        $bill = $this->makeBill('2026/REC-7', 'REG-REC-7', 800, 'Unpaid');

        Task::create([
            'task_type' => 'Deliver Notice',
            'section' => 'Enforcement',
            'reference_type' => 'property_bill',
            'reference_id' => $bill->id,
            'task_reference' => 'TASK-2026-REC-7',
            'status' => 'Assigned',
            'assigned_to' => $ac->id,
            'assigned_by' => $ac->id,
            'due_date' => now()->addDays(7)->toDateString(),
            'created_at' => now(),
        ]);
        Task::create([
            'task_type' => 'Field Visit',
            'section' => 'Enforcement',
            'reference_type' => 'property_bill',
            'reference_id' => $bill->id,
            'task_reference' => 'TASK-2026-REC-8',
            'status' => 'Delivered',
            'assigned_to' => $ac->id,
            'assigned_by' => $ac->id,
            'due_date' => now()->addDays(7)->toDateString(),
            'created_at' => now(),
        ]);

        Sanctum::actingAs($ac);

        $summary = $this->getJson('/api/v1/reports/enforcement?per_page=50')->assertOk()->json('data.summary');

        $this->assertSame(2, $summary['total'], 'Enforcement summary must count every enforcement task exactly once.');
        $this->assertSame(1, $summary['assigned']);
        $this->assertSame(1, $summary['delivered']);
        $this->assertSame(0, $summary['escalated']);
    }

    public function test_personal_reports_are_restricted_to_the_signed_in_staff_member_and_use_live_targets(): void
    {
        $officer = User::where('email', 'account.officer@test.lra')->firstOrFail();
        $other = User::where('email', 'account.manager@test.lra')->firstOrFail();

        Task::create([
            'task_reference' => '=HYPERLINK("https://example.invalid","open")',
            'task_type' => 'Other',
            'section' => 'ACCT',
            'assigned_to' => $officer->id,
            'assigned_by' => $other->id,
            'status' => 'Closed',
            'completed_at' => now(),
        ]);
        Task::create([
            'task_reference' => 'TASK-OTHER-REPORT-1',
            'task_type' => 'Other',
            'section' => 'ACCT',
            'assigned_to' => $other->id,
            'assigned_by' => $other->id,
            'status' => 'Closed',
            'completed_at' => now(),
        ]);
        for ($i = 0; $i < 80; $i++) {
            Task::create([
                'task_reference' => 'TASK-OWN-REPORT-'.$i,
                'task_type' => 'Other',
                'section' => 'ACCT',
                'assigned_to' => $officer->id,
                'assigned_by' => $other->id,
                'status' => 'Assigned',
            ]);
        }

        $target = StaffTarget::create([
            'user_id' => $officer->id,
            'section' => 'Account & Records',
            'metric' => 'completed_tasks',
            'target_value' => 2,
            'measurement_unit' => 'Tasks',
            'frequency' => 'Monthly',
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'period' => (string) now()->year,
            'status' => 'Approved',
            'approved_at' => now(),
        ]);
        StaffTarget::create([
            'user_id' => $other->id,
            'section' => 'Account & Records',
            'metric' => 'completed_tasks',
            'target_value' => 10,
            'measurement_unit' => 'Tasks',
            'frequency' => 'Monthly',
            'start_date' => now()->subDay()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'period' => (string) now()->year,
            'status' => 'Approved',
            'approved_at' => now(),
        ]);

        $this->assertFalse($officer->canPermission('reports.view'));
        Sanctum::actingAs($officer);

        $tasks = $this->getJson('/api/v1/reports/my/tasks?per_page=100')
            ->assertOk()
            ->json('data.rows.data');
        $this->assertCount(81, $tasks);
        $this->assertContains('=HYPERLINK("https://example.invalid","open")', array_column($tasks, 'task_reference'));
        $this->assertNotContains('TASK-OTHER-REPORT-1', array_column($tasks, 'task_reference'));

        $performance = $this->getJson('/api/v1/reports/my/performance')
            ->assertOk()
            ->assertJsonPath('data.targets.0.id', $target->id)
            ->assertJsonPath('data.targets.0.achieved_value', 1)
            ->assertJsonPath('data.overall.completion_rate', 50);
        $this->assertCount(1, $performance->json('data.targets'));

        $csv = $this->get('/api/v1/reports/my/tasks/export?format=csv')->assertOk()->getContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);

        $performanceCsv = $this->get('/api/v1/reports/my/performance/export?format=csv')->assertOk()->getContent();
        $this->assertStringContainsString('completed_tasks', $performanceCsv);

        $pdf = $this->get('/api/v1/reports/my/tasks/export?format=pdf')
            ->assertOk()
            ->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertSame(1, preg_match('/\/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+([\d.]+)\s+([\d.]+)\s*\]/', $pdf, $pageBox));
        $this->assertEqualsWithDelta(841.89, (float) $pageBox[1], 1);
        $this->assertEqualsWithDelta(595.28, (float) $pageBox[2], 1);
        preg_match_all('/\/Type\s+\/Page\b/', $pdf, $pdfPages);
        $this->assertGreaterThan(1, count($pdfPages[0]), 'A long personal report must paginate across A4 pages.');

        $officer->syncPermissionOverrides(['tasks.view_own' => false]);
        $this->getJson('/api/v1/reports/my/tasks')->assertForbidden();
        $this->getJson('/api/v1/reports/my/performance')->assertOk();
    }

    public function test_task_drill_uses_operational_scope_and_reconciles_status_and_date_filters(): void
    {
        $manager = User::where('email', 'account.manager@test.lra')->firstOrFail();
        $officer = User::where('email', 'account.officer@test.lra')->firstOrFail();
        $outsideOfficer = User::where('email', 'enf.officer@test.lra')->firstOrFail();

        $pending = Task::create([
            'task_reference' => 'TASK-DRILL-PENDING',
            'task_type' => Task::TYPE_OTHER,
            'section' => 'Account & Record',
            'assigned_to' => $officer->id,
            'assigned_by' => $manager->id,
            'status' => 'Assigned',
            'due_date' => now()->subDay()->toDateString(),
            'created_at' => now()->subDays(2),
            'remarks' => 'Reconcile an assigned task.',
        ]);
        $pending->forceFill(['created_at' => now()->subDays(2)])->saveQuietly();
        $completed = Task::create([
            'task_reference' => 'TASK-DRILL-COMPLETED',
            'task_type' => Task::TYPE_OTHER,
            'section' => 'Account & Record',
            'assigned_to' => $officer->id,
            'assigned_by' => $manager->id,
            'status' => 'Closed',
            'due_date' => now()->subDays(2)->toDateString(),
            'completed_at' => now()->subDay(),
        ]);
        $completed->forceFill(['created_at' => now()])->saveQuietly();
        $restrictedType = Task::create([
            'task_reference' => 'TASK-DRILL-RESTRICTED-TYPE',
            'task_type' => Task::TYPE_VALUATION,
            'section' => 'Valuation',
            'assigned_to' => $officer->id,
            'status' => 'Assigned',
        ]);
        $outsideScope = Task::create([
            'task_reference' => 'TASK-DRILL-OUTSIDE-SCOPE',
            'task_type' => Task::TYPE_OTHER,
            'section' => 'Enforcement',
            'assigned_to' => $outsideOfficer->id,
            'status' => 'Assigned',
        ]);

        Sanctum::actingAs($manager);

        $all = $this->getJson('/api/v1/dashboard/drill?table=tasks&per_page=100')
            ->assertOk()
            ->json('data');
        $allIds = collect($all['data'])->pluck('id')->all();
        $this->assertSame(2, $all['total']);
        $this->assertEqualsCanonicalizing([$pending->id, $completed->id], $allIds);
        $this->assertNotContains($restrictedType->id, $allIds);
        $this->assertNotContains($outsideScope->id, $allIds);
        $this->assertSame($officer->full_name, collect($all['data'])->firstWhere('id', $pending->id)['assigned_to']);
        $this->assertSame($manager->full_name, collect($all['data'])->firstWhere('id', $pending->id)['assigned_by']);
        $this->assertSame('Bill Delivery', collect($all['data'])->firstWhere('id', $pending->id)['stage']);
        $this->assertSame('Reconcile an assigned task.', collect($all['data'])->firstWhere('id', $pending->id)['remarks']);
        $this->getJson('/api/v1/tasks/'.$pending->id)
            ->assertOk()
            ->assertJsonPath('data.task_reference', $pending->task_reference);

        $analytics = $this->getJson('/api/v1/dashboard/analytics?metric=tasks&range=month')
            ->assertOk()
            ->json('data');
        $this->assertSame(2, collect($analytics['kpis'])->firstWhere('key', 'total')['value']);
        $this->assertSame(1, collect($analytics['kpis'])->firstWhere('key', 'overdue')['value']);

        $pendingRows = $this->getJson('/api/v1/dashboard/drill?table=tasks&status_group=pending')->assertOk()->json('data');
        $this->assertSame(1, $pendingRows['total'], 'Pending drill filter should return only the assigned task.');
        $this->assertSame($pending->task_reference, $pendingRows['data'][0]['task_reference']);

        $completedRows = $this->getJson('/api/v1/dashboard/drill?table=tasks&status_group=completed')->assertOk()->json('data');
        $this->assertSame(1, $completedRows['total'], 'Completed drill filter should return the settled task.');
        $this->assertSame($completed->task_reference, $completedRows['data'][0]['task_reference']);

        $overdueRows = $this->getJson('/api/v1/dashboard/drill?table=tasks&status_group=overdue')->assertOk()->json('data');
        $this->assertSame(1, $overdueRows['total'], 'Overdue drill filter should use the operational task overdue scope.');
        $this->assertSame($pending->task_reference, $overdueRows['data'][0]['task_reference']);

        $dateRows = $this->getJson('/api/v1/dashboard/drill?table=tasks&assigned_to='.$officer->id.'&date_col=created_at&from='.now()->subDay()->toDateString())
            ->assertOk()
            ->json('data');
        $this->assertSame(1, $dateRows['total'], 'Created-date filtering should exclude tasks created before the selected range.');
        $this->assertSame($completed->task_reference, $dateRows['data'][0]['task_reference']);

        $this->getJson('/api/v1/dashboard/drill?table=tasks&date_col=remarks')
            ->assertUnprocessable();
        $this->getJson('/api/v1/dashboard/drill?table=tasks&assigned_to='.$outsideOfficer->id)
            ->assertJsonPath('data.total', 0);
        $this->getJson('/api/v1/tasks/'.$outsideScope->id)
            ->assertForbidden();
    }

    public function test_task_drill_respects_team_scope_for_supervisors(): void
    {
        $supervisor = $this->localEnforcementSupervisor();
        $officer = User::where('email', 'enf.officer@test.lra')->firstOrFail();
        $outsideOfficer = User::where('email', 'account.officer@test.lra')->firstOrFail();
        $teamTask = Task::create([
            'task_reference' => 'TASK-DRILL-TEAM',
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'Enforcement',
            'assigned_to' => $officer->id,
            'assigned_by' => $supervisor->id,
            'status' => 'Delivered',
        ]);
        Task::create([
            'task_reference' => 'TASK-DRILL-OUTSIDE-TEAM',
            'task_type' => Task::TYPE_OTHER,
            'section' => 'Account & Record',
            'assigned_to' => $outsideOfficer->id,
            'status' => 'Assigned',
        ]);

        Sanctum::actingAs($supervisor);
        $response = $this->getJson('/api/v1/dashboard/drill?table=tasks&per_page=100')
            ->assertOk()
            ->json('data');

        $this->assertSame(1, $response['total']);
        $this->assertSame($teamTask->task_reference, $response['data'][0]['task_reference']);
    }

    public function test_payment_analytics_uses_the_same_authorized_bill_scope_as_the_payment_register(): void
    {
        $officer = User::where('email', 'account.officer@test.lra')->firstOrFail();
        $manager = User::where('email', 'account.manager@test.lra')->firstOrFail();
        $ownBill = $this->makeBill('2026/CLAIM-OWN', 'REG-CLAIM-OWN', 100, 'Unpaid');
        $ownBill->update(['account_staff_id' => $officer->id]);
        $otherBill = $this->makeBill('2026/CLAIM-OTHER', 'REG-CLAIM-OTHER', 200, 'Unpaid');
        $otherBill->update(['account_staff_id' => $manager->id]);

        foreach ([
            [$ownBill, $officer],
            [$otherBill, $manager],
        ] as [$bill, $claimer]) {
            PaymentVerification::create([
                'bill_id' => $bill->id,
                'claimed_by' => $claimer->id,
                'property_id' => $bill->property_id,
                'document_number' => $bill->document_number,
                'receipt_number' => 'CLAIM-'.$bill->id,
                'receipt_bill_number' => $bill->document_number,
                'amount_claimed' => 50,
                'payment_period' => '2026',
                'receipt_date' => now()->toDateString(),
                'match_status' => PaymentVerification::MATCH_PENDING,
                'verification_status' => PaymentVerification::STATUS_PENDING,
            ]);
        }

        Sanctum::actingAs($officer);
        $analytics = $this->getJson('/api/v1/dashboard/analytics?metric=payments&range=month')
            ->assertOk()
            ->json('data');

        $this->assertSame(1, collect($analytics['kpis'])->firstWhere('key', 'total')['value']);
        $this->assertSame(1, collect($analytics['kpis'])->firstWhere('key', 'pending')['value']);
    }
}
