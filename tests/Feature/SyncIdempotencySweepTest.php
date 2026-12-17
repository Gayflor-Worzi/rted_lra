<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\EvidencePhoto;
use App\Models\PropertyBill;
use App\Models\PropertyDiscovery;
use App\Models\PropertyDiscoveryEvidence;
use App\Models\SyncTransaction;
use App\Models\Task;
use App\Models\User;
use App\Models\Valuation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Gate 3 — field-client sync reliability & data resilience.
 *
 * The offline-first field app retries every local transaction until the server
 * confirms receipt. Every mobile-facing create endpoint must therefore treat a
 * resubmitted (user, local_transaction_id) as a replay and never duplicate
 * server records. This sweep proves the pattern holds beyond the evidence
 * endpoint (covered in HardeningRegressionTest) and exercises ledger hygiene:
 * distinct local ids create distinct rows, and web-style creates that carry no
 * local id are neither deduped nor pollute the ledger.
 */
class SyncIdempotencySweepTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function officer(): User
    {
        return User::where('email', 'enf.officer@test.lra')->firstOrFail();
    }

    private function discoveryPayload(string $address): array
    {
        return [
            'owner_name' => 'Field Taxpayer',
            'property_address' => $address,
            'property_classification' => 'Residential',
            'property_type' => 'House',
            'occupancy_use' => 'Residential',
            'county' => 'Montserrado',
            'district' => 'Greater Monrovia',
            'tin' => 'TIN-SYNC',
            'discovery_date' => now()->toDateString(),
        ];
    }

    public function test_discovery_offline_replay_is_idempotent(): void
    {
        $officer = $this->officer();
        Sanctum::actingAs($officer);

        $payload = $this->discoveryPayload('Sync sweep one') + ['local_transaction_id' => 'MOB-20260922-SWEEP-D1'];

        $first = $this->postJson('/api/v1/discoveries', $payload)->assertStatus(201);
        $replay = $this->postJson('/api/v1/discoveries', $payload)->assertStatus(200);

        $this->assertTrue($replay->json('data.replayed'));
        $this->assertSame($first->json('data.id'), $replay->json('data.id'));
        $this->assertSame(1, PropertyDiscovery::where('discovered_by', $officer->id)->count(), 'A replayed offline discovery must never duplicate.');
        $this->assertSame(1, SyncTransaction::where('user_id', $officer->id)
            ->where('local_transaction_id', 'MOB-20260922-SWEEP-D1')
            ->count());
    }

    public function test_discovery_update_offline_replay_is_idempotent(): void
    {
        $officer = $this->officer();
        Sanctum::actingAs($officer);

        $created = $this->postJson('/api/v1/discoveries', $this->discoveryPayload('Before offline edit')
            + ['local_transaction_id' => 'MOB-20260922-SWEEP-UPDATE-PARENT'])
            ->assertStatus(201);

        $discoveryId = $created->json('data.id');
        $update = $this->discoveryPayload('After offline edit');
        $update['local_transaction_id'] = 'MOB-20260922-SWEEP-UPDATE';

        $first = $this->putJson("/api/v1/discoveries/{$discoveryId}", $update)->assertOk();
        $replay = $this->putJson("/api/v1/discoveries/{$discoveryId}", $update)
            ->assertOk()
            ->assertJsonPath('data.replayed', true);

        $this->assertSame('After offline edit', $replay->json('data.property_address'));
        $this->assertSame(1, PropertyDiscovery::where('id', $discoveryId)->count());
        $this->assertSame(1, SyncTransaction::where('user_id', $officer->id)
            ->where('local_transaction_id', 'MOB-20260922-SWEEP-UPDATE')
            ->where('entity_type', 'discovery')
            ->count());
        $this->assertSame($first->json('data.id'), $replay->json('data.id'));
    }

    public function test_valuation_offline_replay_is_idempotent(): void
    {
        $officer = User::where('email', 'val.officer@test.lra')->firstOrFail();
        Sanctum::actingAs($officer);

        $payload = [
            'valuation_type' => 'new_property',
            'owner_name' => 'Offline Valuation Owner',
            'property_address' => 'Offline Valuation Way',
            'local_transaction_id' => 'MOB-20260922-VALUATION-REPLAY',
            'descriptions' => [
                ['description' => 'Land', 'level' => 'Land', 'tar' => 1500, 'quantity' => 1],
            ],
        ];

        $first = $this->postJson('/api/v1/valuations', $payload)->assertStatus(201);
        $replay = $this->postJson('/api/v1/valuations', $payload)
            ->assertOk()
            ->assertJsonPath('data.replayed', true);

        $valuationId = $first->json('data.id');
        $this->assertSame($valuationId, $replay->json('data.id'));
        $this->assertSame(1, Valuation::where('owner_name', 'Offline Valuation Owner')->count());
        $this->assertSame(1, Task::where('reference_type', 'valuation')->where('reference_id', $valuationId)->count());
        $this->assertSame(1, SyncTransaction::where('user_id', $officer->id)
            ->where('local_transaction_id', 'MOB-20260922-VALUATION-REPLAY')
            ->where('entity_type', 'valuation')
            ->count());
        $this->assertSame(1, AuditLog::where('action', 'valuation.created')
            ->where('auditable_type', Valuation::class)
            ->where('auditable_id', $valuationId)
            ->count());
        $this->getJson('/api/v1/sync/transactions')
            ->assertOk()
            ->assertJsonPath('data.counts.valuation', 1);
    }

    public function test_unified_enforcement_activity_offline_replay_is_idempotent(): void
    {
        $officer = $this->officer();
        $bill = PropertyBill::create([
            'document_number' => 'SYNC-ENGAGEMENT-REPLAY',
            'property_id' => 'P-SYNC-ENGAGEMENT-REPLAY',
            'taxpayer_name' => 'Sync engagement taxpayer',
            'property_address' => 'Sync engagement address',
            'delivery_status' => 'Logged',
            'case_status' => 'Assigned',
            'payment_status' => 'Unpaid',
            'date_logged' => now()->toDateString(),
            'tax_amount' => 100,
            'total_tax_due' => 100,
            'outstanding_balance' => 100,
            'assigned_enforcement_officer_id' => $officer->id,
        ]);
        $task = Task::create([
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'Enforcement',
            'reference_type' => 'property_bill',
            'reference_id' => $bill->id,
            'assigned_to' => $officer->id,
            'assigned_by' => $officer->id,
            'priority' => 'Normal',
            'status' => 'Assigned',
        ]);
        Sanctum::actingAs($officer);

        $payload = [
            'activity_category' => 'payment_follow_up',
            'contact_outcome' => 'no_contact',
            'notes' => 'Attempt recorded offline.',
            'occurred_at' => now()->toISOString(),
            'local_transaction_id' => 'MOB-20261103-ENGAGEMENT-REPLAY',
        ];

        $first = $this->postJson("/api/v1/tasks/{$task->id}/enforcement-activities", $payload)->assertCreated();
        $replay = $this->postJson("/api/v1/tasks/{$task->id}/enforcement-activities", $payload)
            ->assertOk()
            ->assertJsonPath('data.replayed', true);

        $this->assertSame($first->json('data.id'), $replay->json('data.id'));
        $this->assertSame(1, $task->engagements()->count());
        $this->assertSame(1, SyncTransaction::where('user_id', $officer->id)
            ->where('local_transaction_id', 'MOB-20261103-ENGAGEMENT-REPLAY')
            ->where('entity_type', 'engagement')
            ->count());
    }

    public function test_distinct_local_ids_create_distinct_rows(): void
    {
        $officer = $this->officer();
        Sanctum::actingAs($officer);

        $this->postJson('/api/v1/discoveries', $this->discoveryPayload('Sync sweep two')
            + ['local_transaction_id' => 'MOB-20260922-SWEEP-D2'])
            ->assertStatus(201);

        $this->postJson('/api/v1/discoveries', $this->discoveryPayload('Sync sweep three')
            + ['local_transaction_id' => 'MOB-20260922-SWEEP-D3'])
            ->assertStatus(201);

        $this->assertSame(2, PropertyDiscovery::where('discovered_by', $officer->id)->count());
        $this->assertSame(2, SyncTransaction::where('user_id', $officer->id)->count());
    }

    public function test_web_style_create_without_local_id_is_neither_deduped_nor_ledgered(): void
    {
        $officer = $this->officer();
        Sanctum::actingAs($officer);

        $this->postJson('/api/v1/discoveries', $this->discoveryPayload('Sync sweep web'))->assertStatus(201);
        $this->postJson('/api/v1/discoveries', $this->discoveryPayload('Sync sweep web'))->assertStatus(201);

        // Two identical web submissions are two records (no device id to dedupe on)...
        $this->assertSame(2, PropertyDiscovery::where('discovered_by', $officer->id)->count());

        // ...and they must NOT have written ledger rows keyed on an empty id.
        $this->assertSame(0, SyncTransaction::where('user_id', $officer->id)
            ->where('local_transaction_id', '')
            ->count());
    }

    public function test_same_local_id_is_isolated_by_authenticated_account(): void
    {
        $officerA = $this->officer();
        $officerB = $officerA->replicate();
        $officerB->email = 'enf.officer.second@test.lra';
        $officerB->staff_id = 'SYNC-B';
        $officerB->save();
        $localId = 'MOB-20260922-ACCOUNT-ISOLATION';

        Sanctum::actingAs($officerA);
        $aResponse = $this->postJson('/api/v1/discoveries', $this->discoveryPayload('Account A property')
            + ['local_transaction_id' => $localId])
            ->assertStatus(201);
        $aDiscoveryId = $aResponse->json('data.id');

        Sanctum::actingAs($officerB);
        $this->getJson('/api/v1/sync/transactions')
            ->assertOk()
            ->assertJsonPath('data.counts.discovery', 0)
            ->assertJsonPath('data.transactions', []);

        $bResponse = $this->postJson('/api/v1/discoveries', $this->discoveryPayload('Account B property')
            + ['local_transaction_id' => $localId, 'user_id' => $officerA->id])
            ->assertStatus(201);
        $bDiscoveryId = $bResponse->json('data.id');

        $this->assertNotSame($aDiscoveryId, $bDiscoveryId);
        $this->assertSame($officerA->id, PropertyDiscovery::findOrFail($aDiscoveryId)->discovered_by);
        $this->assertSame($officerB->id, PropertyDiscovery::findOrFail($bDiscoveryId)->discovered_by);
        $this->assertSame(1, SyncTransaction::where('user_id', $officerA->id)
            ->where('local_transaction_id', $localId)->count());
        $this->assertSame(1, SyncTransaction::where('user_id', $officerB->id)
            ->where('local_transaction_id', $localId)->count());

        Sanctum::actingAs($officerA);
        $this->postJson('/api/v1/discoveries', $this->discoveryPayload('Account A retry')
            + ['local_transaction_id' => $localId])
            ->assertOk()
            ->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.id', $aDiscoveryId);
        $this->getJson('/api/v1/sync/transactions')
            ->assertOk()
            ->assertJsonPath('data.counts.discovery', 1)
            ->assertJsonCount(1, 'data.transactions')
            ->assertJsonPath('data.transactions.0.entity_id', $aDiscoveryId);
    }

    public function test_workspace_evidence_metadata_is_authorized_and_downloads_without_exposing_storage_paths(): void
    {
        Storage::fake('local');
        $officer = $this->officer();
        $otherOfficer = $officer->replicate();
        $otherOfficer->email = 'enf.workspace.evidence.other@test.lra';
        $otherOfficer->staff_id = 'SYNC-EVIDENCE-OTHER';
        $otherOfficer->save();
        $task = Task::create([
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'Enforcement',
            'assigned_to' => $officer->id,
            'assigned_by' => $officer->id,
            'priority' => 'Normal',
            'status' => 'Assigned',
        ]);
        $path = 'evidence/workspace-photo.jpg';
        $bytes = 'authorized evidence bytes';
        Storage::disk('local')->put($path, $bytes);
        $photo = EvidencePhoto::create([
            'photo_type' => 'PROPERTY_FULL_VIEW',
            'task_id' => $task->id,
            'officer_id' => $officer->id,
            'file_path' => $path,
            'original_name' => 'property.jpg',
            'mime' => 'image/jpeg',
            'size_bytes' => strlen($bytes),
        ]);

        Sanctum::actingAs($officer);
        $workspace = $this->getJson('/api/v1/sync/workspace')->assertOk();
        $photoMetadata = collect($workspace->json('data.evidence'))->firstWhere('id', $photo->id);
        $this->assertNotNull($photoMetadata);
        $this->assertSame('evidence_photo', $photoMetadata['source_type']);
        $this->assertTrue($photoMetadata['file_available']);
        $this->assertSame(hash('sha256', $bytes), $photoMetadata['sha256']);
        $this->assertArrayNotHasKey('file_path', $photoMetadata);
        $this->get('/api/v1/evidence/photos/'.$photo->id.'/download')->assertOk();

        $task->update([
            'assigned_to' => $otherOfficer->id,
            'assigned_by' => $otherOfficer->id,
        ]);

        Sanctum::actingAs($officer);
        $revokedWorkspace = $this->getJson('/api/v1/sync/workspace')->assertOk();
        $this->assertNotContains($photo->id, collect($revokedWorkspace->json('data.evidence'))->pluck('id')->all());
        $this->getJson('/api/v1/evidence/photos/'.$photo->id.'/download')->assertForbidden();

        Sanctum::actingAs($otherOfficer);
        $assignedWorkspace = $this->getJson('/api/v1/sync/workspace')->assertOk();
        $this->assertContains($photo->id, collect($assignedWorkspace->json('data.evidence'))->pluck('id')->all());
        $this->get('/api/v1/evidence/photos/'.$photo->id.'/download')->assertOk();
    }

    public function test_workspace_includes_checksummed_discovery_evidence_and_downloads_it_through_its_scoped_route(): void
    {
        Storage::fake('local');
        $officer = $this->officer();
        Sanctum::actingAs($officer);
        $discoveryId = $this->postJson('/api/v1/discoveries', $this->discoveryPayload('Evidence photo discovery'))
            ->assertCreated()
            ->json('data.id');
        $path = 'discovery-evidence/ND-TEST/property.jpg';
        $bytes = 'discovery evidence bytes';
        Storage::disk('local')->put($path, $bytes);
        $evidence = PropertyDiscoveryEvidence::create([
            'discovery_id' => $discoveryId,
            'evidence_type' => PropertyDiscoveryEvidence::TYPE_PROPERTY_PHOTO,
            'sequence_no' => 1,
            'file_path' => $path,
            'original_name' => 'property.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => strlen($bytes),
            'capture_source' => PropertyDiscoveryEvidence::SOURCE_UPLOAD,
            'captured_by' => $officer->id,
        ]);

        $workspace = $this->getJson('/api/v1/sync/workspace')->assertOk();
        $discovery = collect($workspace->json('data.discoveries'))->firstWhere('id', $discoveryId);
        $this->assertNotNull($discovery);
        $fileMetadata = collect($discovery['evidence'])->firstWhere('id', $evidence->id);
        $this->assertNotNull($fileMetadata);
        $this->assertSame('property_discovery_evidence', $fileMetadata['source_type']);
        $this->assertSame($discoveryId, $fileMetadata['discovery_id']);
        $this->assertTrue($fileMetadata['file_available']);
        $this->assertSame(hash('sha256', $bytes), $fileMetadata['sha256']);
        $this->assertArrayNotHasKey('file_path', $fileMetadata);

        $this->get('/api/v1/discoveries/'.$discoveryId.'/evidence/'.$evidence->id.'/file')->assertOk();
    }

    public function test_workspace_download_is_initial_then_incremental_and_user_scoped(): void
    {
        $officer = $this->officer();
        $other = $officer->replicate();
        $other->email = 'enf.workspace.other@test.lra';
        $other->staff_id = 'SYNC-WORKSPACE-B';
        $other->save();

        Task::create([
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'Enforcement',
            'assigned_to' => $officer->id,
            'assigned_by' => $officer->id,
            'priority' => 'Normal',
            'status' => 'Assigned',
        ]);
        Task::create([
            'task_type' => Task::TYPE_BILL_DELIVERY,
            'section' => 'Enforcement',
            'assigned_to' => $other->id,
            'assigned_by' => $other->id,
            'priority' => 'Normal',
            'status' => 'Assigned',
        ]);

        Sanctum::actingAs($officer);
        $initial = $this->getJson('/api/v1/sync/workspace')->assertOk();
        $initial->assertJsonPath('data.mode', 'initial');
        $this->assertSame(1, $initial->json('data.counts.tasks'));
        $this->assertSame(
            [$initial->json('data.tasks.0.id')],
            $initial->json('data.authorized_ids.tasks'),
        );
        $cursor = $initial->json('data.cursor');

        $newTask = Task::create([
            'task_type' => Task::TYPE_ENFORCEMENT_VISIT,
            'section' => 'Enforcement',
            'assigned_to' => $officer->id,
            'assigned_by' => $officer->id,
            'priority' => 'High',
            'status' => 'Assigned',
        ]);

        $incremental = $this->getJson('/api/v1/sync/workspace?cursor='.rawurlencode($cursor))->assertOk();
        $incremental->assertJsonPath('data.mode', 'incremental');
        $incremental->assertJsonFragment(['id' => $newTask->id]);

        Sanctum::actingAs($other);
        $this->getJson('/api/v1/sync/workspace')
            ->assertOk()
            ->assertJsonPath('data.counts.tasks', 1);
    }

    public function test_workspace_pagination_returns_more_than_the_previous_dataset_limit_without_omissions(): void
    {
        $officer = $this->officer();
        $expectedIds = [];
        for ($index = 0; $index < 101; $index++) {
            $task = Task::create([
                'task_type' => Task::TYPE_BILL_DELIVERY,
                'section' => 'Enforcement',
                'assigned_to' => $officer->id,
                'assigned_by' => $officer->id,
                'priority' => 'Normal',
                'status' => 'Assigned',
            ]);
            $expectedIds[] = $task->id;
        }

        Sanctum::actingAs($officer);
        $firstPage = $this->getJson('/api/v1/sync/workspace?per_page=100&page=1')->assertOk();
        $firstPage->assertJsonPath('data.has_more.tasks', true);
        $snapshot = $firstPage->json('data.cursor');
        $secondPage = $this->getJson('/api/v1/sync/workspace?per_page=100&page=2&snapshot='.rawurlencode($snapshot))->assertOk();
        $secondPage->assertJsonPath('data.has_more.tasks', false);
        $this->assertCount(101, $firstPage->json('data.authorized_ids.tasks'));
        $this->assertSame(
            $firstPage->json('data.authorization_hash'),
            $secondPage->json('data.authorization_hash'),
        );

        $receivedIds = array_merge(
            array_column($firstPage->json('data.tasks'), 'id'),
            array_column($secondPage->json('data.tasks'), 'id'),
        );
        $this->assertCount(101, $receivedIds);
        $this->assertCount(101, array_unique($receivedIds));
        $this->assertEqualsCanonicalizing($expectedIds, $receivedIds);
    }

    public function test_incremental_workspace_includes_unchanged_records_for_newly_assigned_tasks(): void
    {
        $officer = User::where('email', 'account.manager@test.lra')->firstOrFail();
        $other = $officer->replicate();
        $other->email = 'enf.workspace.record-owner@test.lra';
        $other->staff_id = 'SYNC-WORKSPACE-RECORD-OWNER';
        $other->save();

        $discovery = PropertyDiscovery::create([
            'owner_name' => 'Assigned Property Owner',
            'property_address' => 'Assigned property address',
            'property_classification' => 'Residential',
            'property_type' => 'House',
            'occupancy_use' => 'Residential',
            'county' => 'Montserrado',
            'district' => 'Greater Monrovia',
            'tin' => 'TIN-ASSIGNED-PROPERTY',
            'discovery_date' => now()->toDateString(),
            'discovered_by' => $other->id,
            'current_owner_id' => $other->id,
            'created_at' => now()->subMinutes(10),
            'updated_at' => now()->subMinutes(10),
        ]);

        Sanctum::actingAs($officer);
        $initial = $this->getJson('/api/v1/sync/workspace')->assertOk();
        $this->assertSame(0, $initial->json('data.counts.discoveries'));
        $cursor = $initial->json('data.cursor');

        $task = Task::create([
            'task_type' => Task::TYPE_DISCOVERY_REVIEW,
            'section' => 'Account & Record',
            'reference_type' => 'property_discovery',
            'reference_id' => $discovery->id,
            'assigned_to' => $officer->id,
            'assigned_by' => $officer->id,
            'priority' => 'Normal',
            'status' => 'Assigned',
        ]);

        $incremental = $this->getJson('/api/v1/sync/workspace?cursor='.rawurlencode($cursor))->assertOk();
        $incremental->assertJsonFragment(['id' => $task->id]);
        $this->assertSame(1, $incremental->json('data.counts.discoveries'));
        $this->assertSame($discovery->id, $incremental->json('data.discoveries.0.id'));
    }

    public function test_workspace_download_includes_user_evidence_but_not_other_officers(): void
    {
        $officer = $this->officer();
        $other = $officer->replicate();
        $other->email = 'enf.workspace.evidence@test.lra';
        $other->staff_id = 'SYNC-WORKSPACE-EVIDENCE';
        $other->save();

        $ownedDiscovery = PropertyDiscovery::create([
            'owner_name' => 'Evidence Owner',
            'property_address' => 'Evidence property one',
            'property_classification' => 'Residential',
            'property_type' => 'House',
            'occupancy_use' => 'Residential',
            'county' => 'Montserrado',
            'district' => 'Greater Monrovia',
            'tin' => 'TIN-EVIDENCE-ONE',
            'discovery_date' => now()->toDateString(),
            'discovered_by' => $officer->id,
            'current_owner_id' => $officer->id,
        ]);

        $otherDiscovery = PropertyDiscovery::create([
            'owner_name' => 'Other Evidence Owner',
            'property_address' => 'Evidence property two',
            'property_classification' => 'Residential',
            'property_type' => 'House',
            'occupancy_use' => 'Residential',
            'county' => 'Montserrado',
            'district' => 'Greater Monrovia',
            'tin' => 'TIN-EVIDENCE-TWO',
            'discovery_date' => now()->toDateString(),
            'discovered_by' => $other->id,
            'current_owner_id' => $other->id,
        ]);

        EvidencePhoto::create([
            'photo_reference' => 'PHOTO-WS-001',
            'photo_type' => 'PROPERTY_FULL_VIEW',
            'discovery_id' => $ownedDiscovery->id,
            'officer_id' => $officer->id,
            'property_id' => 'PROPERTY-WS-001',
            'file_path' => 'workspace/evidence/one.jpg',
            'original_name' => 'one.jpg',
            'mime' => 'image/jpeg',
            'size_bytes' => 1024,
            'captured_at' => now(),
        ]);

        EvidencePhoto::create([
            'photo_reference' => 'PHOTO-WS-002',
            'photo_type' => 'PROPERTY_FULL_VIEW',
            'discovery_id' => $otherDiscovery->id,
            'officer_id' => $other->id,
            'property_id' => 'PROPERTY-WS-002',
            'file_path' => 'workspace/evidence/two.jpg',
            'original_name' => 'two.jpg',
            'mime' => 'image/jpeg',
            'size_bytes' => 2048,
            'captured_at' => now(),
        ]);

        Sanctum::actingAs($officer);
        $response = $this->getJson('/api/v1/sync/workspace')->assertOk();
        $this->assertSame(1, $response->json('data.counts.evidence'));
        $this->assertCount(1, $response->json('data.evidence'));
        $this->assertSame($ownedDiscovery->id, $response->json('data.evidence.0.discovery_id'));

        Sanctum::actingAs($other);
        $otherResponse = $this->getJson('/api/v1/sync/workspace')->assertOk();
        $this->assertSame(1, $otherResponse->json('data.counts.evidence'));
        $this->assertCount(1, $otherResponse->json('data.evidence'));
        $this->assertSame($otherDiscovery->id, $otherResponse->json('data.evidence.0.discovery_id'));
    }

    public function test_workspace_requires_authentication_and_returns_a_valid_empty_workspace(): void
    {
        $this->getJson('/api/v1/sync/workspace')->assertUnauthorized();
        $this->getJson('/api/v1/sync/workspace', ['Authorization' => 'Bearer not-a-real-token'])->assertUnauthorized();

        $officer = $this->officer();
        Sanctum::actingAs($officer);

        $empty = $this->getJson('/api/v1/sync/workspace')->assertOk();
        $empty->assertJsonPath('data.mode', 'initial');
        $this->assertIsString($empty->json('data.cursor'));
        $this->assertEqualsCanonicalizing(
            ['tasks', 'discoveries', 'valuations', 'visits', 'bills', 'gps', 'notices', 'evidence'],
            array_keys($empty->json('data.has_more')),
        );
        foreach (['tasks', 'discoveries', 'valuations', 'visits', 'bills', 'gps', 'notices', 'evidence'] as $module) {
            $this->assertIsArray($empty->json("data.{$module}"));
            $this->assertFalse($empty->json("data.has_more.{$module}"));
        }
        $this->assertSame(0, $empty->json('data.counts.tasks'));
    }

    public function test_unauthenticated_client_cannot_submit_or_read_sync_transactions(): void
    {
        $this->postJson('/api/v1/discoveries', $this->discoveryPayload('Unauthenticated property')
            + ['local_transaction_id' => 'MOB-UNAUTHENTICATED'])
            ->assertUnauthorized();

        $this->getJson('/api/v1/sync/transactions')->assertUnauthorized();

        $this->assertSame(0, PropertyDiscovery::where('property_address', 'Unauthenticated property')->count());
        $this->assertSame(0, SyncTransaction::where('local_transaction_id', 'MOB-UNAUTHENTICATED')->count());
    }
}
