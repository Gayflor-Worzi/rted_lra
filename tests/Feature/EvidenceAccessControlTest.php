<?php

namespace Tests\Feature;

use App\Models\EvidencePhoto;
use App\Models\PropertyBill;
use App\Models\Task;
use App\Models\User;
use App\Models\Valuation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Evidence access control — one record-level authority for the download route.
 *
 * Task / visit / valuation / discovery evidence must be downloadable by the
 * officer the linked record belongs to, and by the managers whose scope covers
 * that record — never by an unrelated officer, a different section, or a
 * caller who merely manipulates the request. Storage paths stay server-side.
 */
class EvidenceAccessControlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Storage::fake('local');
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function accountOfficer(): User
    {
        return $this->user('account.officer@test.lra');
    }

    private function enforcementOfficer(): User
    {
        return $this->user('enf.officer@test.lra');
    }

    private function task(array $overrides = []): Task
    {
        return Task::create(array_merge([
            'task_type' => Task::TYPE_ACCOUNT_PROCESSING,
            'section' => 'Accounts',
            'assigned_by' => $this->accountOfficer()->id,
            'priority' => 'Normal',
            'status' => 'Assigned',
        ], $overrides));
    }

    private function bill(array $overrides = []): PropertyBill
    {
        static $sequence = 0;
        $sequence++;

        return PropertyBill::create(array_merge([
            'document_number' => '2026/EVID-'.$sequence,
            'property_id' => 'EVID-P-'.$sequence,
            'taxpayer_name' => 'Evidence Taxpayer '.$sequence,
            'tin' => 'TIN-EVID-'.$sequence,
            'property_address' => 'Evidence Street '.$sequence,
            'date_logged' => '2025-02-20',
            'total_tax_due' => 1000,
            'outstanding_balance' => 1000,
            'tax_amount' => 1000,
            'payment_status' => 'Unpaid',
            'case_status' => 'Logged',
        ], $overrides));
    }

    private function photo(array $attributes, string $bytes = 'evidence-file-bytes'): EvidencePhoto
    {
        $path = 'evidence/'.uniqid('test-', true).'.jpg';
        Storage::disk('local')->put($path, $bytes);

        return EvidencePhoto::create(array_merge([
            'photo_type' => 'PROPERTY_FULL_VIEW',
            'file_path' => $path,
            'original_name' => 'evidence.jpg',
            'mime' => 'image/jpeg',
            'size_bytes' => strlen($bytes),
        ], $attributes));
    }

    public function test_an_account_officer_can_download_evidence_on_their_assigned_task(): void
    {
        $accountOfficer = $this->accountOfficer();
        $task = $this->task(['assigned_to' => $accountOfficer->id]);
        $photo = $this->photo([
            'task_id' => $task->id,
            'officer_id' => $this->enforcementOfficer()->id,
        ]);

        Sanctum::actingAs($accountOfficer);

        $this->get('/api/v1/evidence/photos/'.$photo->id.'/download')
            ->assertOk()
            ->assertHeader('content-type', 'image/jpeg');
    }

    public function test_task_linked_evidence_without_a_bill_downloads_for_the_assignee(): void
    {
        $accountOfficer = $this->accountOfficer();
        $task = $this->task([
            'task_type' => Task::TYPE_PAYMENT_VERIFICATION,
            'section' => 'Accounts',
            'assigned_to' => $accountOfficer->id,
        ]);
        $photo = $this->photo([
            'task_id' => $task->id,
            'officer_id' => $accountOfficer->id,
        ]);
        $this->assertNull($photo->bill_id);

        Sanctum::actingAs($accountOfficer);

        $this->getJson('/api/v1/evidence/photos/'.$photo->id)->assertOk();
        $this->get('/api/v1/evidence/photos/'.$photo->id.'/download')->assertOk();
    }

    public function test_an_unrelated_officer_cannot_download_another_officers_task_evidence(): void
    {
        $accountOfficer = $this->accountOfficer();
        $task = $this->task(['assigned_to' => $accountOfficer->id]);
        $photo = $this->photo([
            'task_id' => $task->id,
            'officer_id' => $accountOfficer->id,
        ]);

        $otherAccountOfficer = $accountOfficer->replicate();
        $otherAccountOfficer->email = 'account.officer.evidence.other@test.lra';
        $otherAccountOfficer->staff_id = 'EVID-ACCT-OTHER';
        $otherAccountOfficer->save();

        Sanctum::actingAs($otherAccountOfficer);
        $this->getJson('/api/v1/evidence/photos/'.$photo->id.'/download')->assertForbidden();

        Sanctum::actingAs($this->enforcementOfficer());
        $this->getJson('/api/v1/evidence/photos/'.$photo->id.'/download')->assertForbidden();
    }

    public function test_evidence_on_a_bill_outside_the_callers_scope_is_denied(): void
    {
        $accountOfficer = $this->accountOfficer();
        $otherAccountOfficer = $accountOfficer->replicate();
        $otherAccountOfficer->email = 'account.officer.evidence.bills@test.lra';
        $otherAccountOfficer->staff_id = 'EVID-ACCT-BILLS';
        $otherAccountOfficer->save();

        $foreignBill = $this->bill(['account_staff_id' => $otherAccountOfficer->id]);
        $photo = $this->photo([
            'bill_id' => $foreignBill->id,
            'officer_id' => $otherAccountOfficer->id,
        ]);

        Sanctum::actingAs($accountOfficer);
        $this->getJson('/api/v1/evidence/photos/'.$photo->id.'/download')->assertForbidden();

        Sanctum::actingAs($otherAccountOfficer);
        $this->get('/api/v1/evidence/photos/'.$photo->id.'/download')->assertOk();
    }

    public function test_evidence_from_a_restricted_workflow_stays_protected(): void
    {
        $enforcementOfficer = $this->enforcementOfficer();
        $task = $this->task([
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'Enforcement',
            'assigned_to' => $enforcementOfficer->id,
            'assigned_by' => $enforcementOfficer->id,
        ]);
        $photo = $this->photo([
            'task_id' => $task->id,
            'officer_id' => $enforcementOfficer->id,
        ]);

        // The account section is not chartered to the enforcement workflow.
        Sanctum::actingAs($this->accountOfficer());
        $this->getJson('/api/v1/evidence/photos/'.$photo->id.'/download')->assertForbidden();

        // The valuation section is not chartered to it either.
        Sanctum::actingAs($this->user('val.manager@test.lra'));
        $this->getJson('/api/v1/evidence/photos/'.$photo->id.'/download')->assertForbidden();

        // The assigned enforcement officer remains authorized.
        Sanctum::actingAs($enforcementOfficer);
        $this->get('/api/v1/evidence/photos/'.$photo->id.'/download')->assertOk();
    }

    public function test_manipulated_evidence_identifiers_do_not_bypass_authorization(): void
    {
        $accountOfficer = $this->accountOfficer();
        $authorizedTask = $this->task(['assigned_to' => $accountOfficer->id]);

        $otherOfficer = $accountOfficer->replicate();
        $otherOfficer->email = 'account.officer.evidence.foreign@test.lra';
        $otherOfficer->staff_id = 'EVID-ACCT-FOREIGN';
        $otherOfficer->save();
        $foreignTask = $this->task([
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'Enforcement',
            'assigned_to' => $otherOfficer->id,
        ]);
        $foreignPhoto = $this->photo([
            'task_id' => $foreignTask->id,
            'officer_id' => $otherOfficer->id,
        ]);

        Sanctum::actingAs($accountOfficer);

        // Claiming an authorized task in the query string changes nothing.
        $this->getJson('/api/v1/evidence/photos/'.$foreignPhoto->id.'/download?task_id='.$authorizedTask->id)
            ->assertForbidden();

        // A nonexistent identifier never resolves to another record.
        $this->getJson('/api/v1/evidence/photos/987654321/download')->assertNotFound();
    }

    public function test_evidence_upload_rejects_an_authorized_task_paired_with_an_out_of_scope_bill(): void
    {
        $accountOfficer = $this->accountOfficer();
        $task = $this->task(['assigned_to' => $accountOfficer->id]);
        $foreignBill = $this->bill([
            'assigned_enforcement_officer_id' => $this->enforcementOfficer()->id,
        ]);

        Sanctum::actingAs($accountOfficer);
        $this->postJson('/api/v1/evidence/photos', [
            'photo_type' => 'PROPERTY_FULL_VIEW',
            'data_uri' => 'data:image/jpeg;base64,ZmFrZQ==',
            'task_id' => $task->id,
            'bill_id' => $foreignBill->id,
        ])->assertForbidden();

        $this->assertDatabaseMissing('evidence_photos', [
            'task_id' => $task->id,
            'bill_id' => $foreignBill->id,
        ]);
    }

    public function test_evidence_upload_rechecks_current_permission_and_task_ownership(): void
    {
        $accountOfficer = $this->accountOfficer();
        $task = $this->task(['assigned_to' => $accountOfficer->id]);
        $payload = [
            'photo_type' => 'PROPERTY_FULL_VIEW',
            'data_uri' => 'data:image/jpeg;base64,ZmFrZQ==',
            'task_id' => $task->id,
        ];

        Sanctum::actingAs($accountOfficer);
        foreach (['enforcement.upload_evidence', 'discovery.upload_photo', 'valuation.edit', 'valuation.create'] as $permission) {
            $accountOfficer->role->revoke($permission);
        }
        $this->postJson('/api/v1/evidence/photos', $payload)->assertForbidden();
        $this->assertSame([], Storage::disk('local')->allFiles('evidence'));
        $accountOfficer->role->grant('discovery.upload_photo');

        $valuationOfficer = $this->user('val.officer@test.lra');
        $foreignTask = $this->task([
            'task_type' => Task::TYPE_VALUATION,
            'section' => 'Valuation',
            'assigned_to' => $valuationOfficer->id,
        ]);

        $this->postJson('/api/v1/evidence/photos', [...$payload, 'task_id' => $foreignTask->id])->assertForbidden();
        $this->assertDatabaseCount('evidence_photos', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('evidence'));
    }

    public function test_evidence_upload_rejects_mismatched_task_and_bill_references(): void
    {
        $accountOfficer = $this->accountOfficer();
        $firstBill = $this->bill(['account_staff_id' => $accountOfficer->id]);
        $secondBill = $this->bill(['account_staff_id' => $accountOfficer->id]);
        $task = $this->task([
            'task_type' => Task::TYPE_ACCOUNT_PROCESSING,
            'reference_type' => 'property_bill',
            'reference_id' => $firstBill->id,
            'assigned_to' => $accountOfficer->id,
        ]);

        Sanctum::actingAs($accountOfficer);
        $this->postJson('/api/v1/evidence/photos', [
            'photo_type' => 'PROPERTY_FULL_VIEW',
            'data_uri' => 'data:image/jpeg;base64,ZmFrZQ==',
            'task_id' => $task->id,
            'bill_id' => $secondBill->id,
        ])->assertUnprocessable();

        $this->assertDatabaseMissing('evidence_photos', [
            'task_id' => $task->id,
            'bill_id' => $secondBill->id,
        ]);
    }

    public function test_task_api_does_not_serialize_storage_paths(): void
    {
        $accountOfficer = $this->accountOfficer();
        $task = $this->task(['assigned_to' => $accountOfficer->id]);
        $photo = $this->photo([
            'task_id' => $task->id,
            'officer_id' => $accountOfficer->id,
        ], 'task-evidence-bytes');

        Sanctum::actingAs($accountOfficer);

        $response = $this->getJson('/api/v1/tasks/'.$task->id)->assertOk();
        $response->assertJsonMissingPath('data.evidence.0.file_path');
        $this->assertStringNotContainsString($photo->file_path, $response->getContent());

        $evidence = collect($response->json('data.evidence'))->firstWhere('id', $photo->id);
        $this->assertNotNull($evidence);
        $this->assertSame('/api/v1/evidence/photos/'.$photo->id.'/download', $evidence['download_url']);
        $this->assertSame('image/jpeg', $evidence['mime']);
        $this->assertSame(strlen('task-evidence-bytes'), $evidence['size_bytes']);

        $this->get($evidence['download_url'])->assertOk();
    }

    public function test_valuation_api_does_not_serialize_storage_paths(): void
    {
        $valuationOfficer = $this->user('val.officer@test.lra');
        $valuation = Valuation::create([
            'valuation_reference' => 'VAL-EVID-ACCESS-1',
            'valuation_type' => 'regular',
            'status' => Valuation::STATUS_ASSIGNED,
            'owner_name' => 'Evidence Owner',
            'owner_contact' => '0770-000-333',
            'tin' => 'TIN-EVID-ACCESS',
            'property_address' => 'Valuation Evidence Way',
            'property_classification' => 'Commercial',
            'assessment_date' => now()->toDateString(),
            'valuation_officer_id' => $valuationOfficer->id,
        ]);
        $photo = $this->photo([
            'valuation_id' => $valuation->id,
            'officer_id' => $valuationOfficer->id,
        ], 'valuation-evidence-bytes');

        Sanctum::actingAs($valuationOfficer);

        $response = $this->getJson('/api/v1/valuations/'.$valuation->id)->assertOk();
        $response->assertJsonMissingPath('data.evidence_photos.0.file_path');
        $this->assertStringNotContainsString($photo->file_path, $response->getContent());

        $evidence = collect($response->json('data.evidence_photos'))->firstWhere('id', $photo->id);
        $this->assertNotNull($evidence);
        $this->assertSame('/api/v1/evidence/photos/'.$photo->id.'/download', $evidence['download_url']);
        $this->assertSame('image/jpeg', $evidence['mime']);

        $this->get($evidence['download_url'])->assertOk();
    }
}
