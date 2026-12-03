<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Attachment;
use App\Models\Department;
use App\Models\ItKnowledgeArticle;
use App\Models\ItTicket;
use App\Models\ReportExport;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class IdorProtectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_foreign_ticket_detail_history_and_mutations_are_blocked(): void
    {
        [$ownDepartment, $foreignDepartment] = $this->departments();
        $attacker = $this->userWithRole('Supervisor Informatica', $ownDepartment);
        $owner = $this->userWithRole('Servidor Informatica', $foreignDepartment);
        $ticket = $this->ticket($foreignDepartment, $owner, [
            'resolution_summary' => 'Informação reservada do outro setor.',
            'applied_solution' => 'Solução reservada.',
        ]);

        Sanctum::actingAs($attacker);

        $this->getJson("/api/it/tickets/{$ticket->id}")->assertForbidden();
        $this->getJson("/api/it/tickets/{$ticket->id}/timeline")->assertForbidden();
        $this->getJson("/api/it/tickets/{$ticket->id}/assignment-recommendations")->assertForbidden();
        $this->putJson("/api/it/tickets/{$ticket->id}", ['description' => 'Alteração indevida'])->assertForbidden();
        $this->postJson("/api/it/tickets/{$ticket->id}/status", ['status' => 'triagem'])->assertForbidden();
        $this->postJson("/api/it/tickets/{$ticket->id}/messages", ['message' => 'Mensagem indevida'])->assertForbidden();
        $this->postJson("/api/it/tickets/{$ticket->id}/tasks", ['title' => 'Tarefa indevida'])->assertForbidden();
        $this->postJson("/api/it/knowledge/from-ticket/{$ticket->id}")->assertForbidden();

        $this->assertSame('Chamado reservado', $ticket->fresh()->description);
        $this->assertDatabaseCount('it_ticket_messages', 0);
        $this->assertDatabaseCount('it_ticket_tasks', 0);
        $this->assertSame(0, ItKnowledgeArticle::query()->count());
    }

    public function test_foreign_asset_cannot_be_linked_to_an_accessible_ticket(): void
    {
        [$ownDepartment, $foreignDepartment] = $this->departments();
        $user = $this->userWithRole('Supervisor Informatica', $ownDepartment);
        $ticket = $this->ticket($ownDepartment, $user);
        $ownAsset = $this->asset($ownDepartment, 'PAT-IDOR-OWN');
        $foreignAsset = $this->asset($foreignDepartment, 'PAT-IDOR-FOREIGN');

        Sanctum::actingAs($user);

        $this->postJson('/api/it/tickets', [
            'department_id' => $ownDepartment->id,
            'requester_name' => 'Solicitante legítimo',
            'description' => 'Tentativa de vínculo externo na criação',
            'priority' => 'media',
            'primary_asset_id' => $foreignAsset->id,
            'asset_ids' => [$foreignAsset->id],
        ])->assertForbidden();

        $this->putJson("/api/it/tickets/{$ticket->id}", [
            'primary_asset_id' => $foreignAsset->id,
            'asset_ids' => [$foreignAsset->id],
        ])->assertForbidden();

        $this->assertNull($ticket->fresh()->primary_asset_id);
        $this->assertDatabaseCount('it_tickets', 1);
        $this->assertDatabaseMissing('it_ticket_asset', [
            'ticket_id' => $ticket->id,
            'asset_id' => $foreignAsset->id,
        ]);

        $this->putJson("/api/it/tickets/{$ticket->id}", [
            'primary_asset_id' => $ownAsset->id,
            'asset_ids' => [$ownAsset->id],
        ])->assertOk()
            ->assertJsonPath('primary_asset_id', $ownAsset->id);
        $this->assertDatabaseHas('it_ticket_asset', [
            'ticket_id' => $ticket->id,
            'asset_id' => $ownAsset->id,
            'primary' => true,
        ]);
    }

    public function test_foreign_ticket_attachments_cannot_be_listed_uploaded_downloaded_or_deleted(): void
    {
        Storage::fake('local');
        [$ownDepartment, $foreignDepartment] = $this->departments();
        $attacker = $this->userWithRole('Supervisor Informatica', $ownDepartment);
        $owner = $this->userWithRole('Servidor Informatica', $foreignDepartment);
        $ticket = $this->ticket($foreignDepartment, $owner);
        $path = "attachments/it-ticket/{$ticket->id}/reservado.txt";
        Storage::disk('local')->put($path, 'conteúdo reservado');
        $attachment = Attachment::create([
            'attachable_type' => ItTicket::class,
            'attachable_id' => $ticket->id,
            'uploaded_by' => $owner->id,
            'disk' => 'local',
            'path' => $path,
            'original_name' => 'reservado.txt',
            'mime_type' => 'text/plain',
            'size' => 18,
        ]);

        Sanctum::actingAs($attacker);

        $this->getJson("/api/attachments/it-ticket/{$ticket->id}")->assertForbidden();
        $this->withHeader('Accept', 'application/json')->post("/api/attachments/it-ticket/{$ticket->id}", [
            'file' => UploadedFile::fake()->create('invasao.txt', 1, 'text/plain'),
        ])->assertForbidden();
        $this->get("/api/attachments/{$attachment->id}/download")->assertForbidden();
        $this->deleteJson("/api/attachments/{$attachment->id}")->assertForbidden();

        Storage::disk('local')->assertExists($path);
        $this->assertDatabaseHas('attachments', ['id' => $attachment->id]);
        $this->assertDatabaseCount('attachments', 1);
    }

    public function test_foreign_report_export_status_and_file_are_private_even_between_administrators(): void
    {
        Storage::fake('local');
        $owner = $this->userWithRole('Administrador Geral');
        $attacker = $this->userWithRole('Administrador Geral');
        $export = ReportExport::create([
            'user_id' => $owner->id,
            'report' => 'it_tickets',
            'format' => 'csv',
            'filters' => ['report' => 'it_tickets'],
            'status' => ReportExport::STATUS_COMPLETED,
            'disk' => 'local',
            'path' => 'report-exports/privado.csv',
            'filename' => 'privado.csv',
            'row_count' => 1,
            'completed_at' => now(),
            'expires_at' => now()->addHour(),
        ]);
        Storage::disk('local')->put($export->path, 'dado privado');

        Sanctum::actingAs($attacker);

        $this->getJson("/api/reports/exports/{$export->id}")->assertForbidden();
        $this->get("/api/reports/exports/{$export->id}/download")->assertForbidden();

        Storage::disk('local')->assertExists($export->path);
        $this->assertDatabaseHas('report_exports', ['id' => $export->id, 'user_id' => $owner->id]);
    }

    public function test_foreign_assets_cannot_be_read_updated_or_deleted_by_direct_id(): void
    {
        [$ownDepartment, $foreignDepartment] = $this->departments();
        $attacker = $this->userWithRole('Supervisor Materiais e Patrimonio', $ownDepartment);
        $attacker->givePermissionTo('materiais-patrimonio.excluir');
        $foreignAsset = $this->asset($foreignDepartment, 'PAT-IDOR-DIRECT');

        Sanctum::actingAs($attacker);

        $this->getJson("/api/materials/assets/{$foreignAsset->id}")->assertForbidden();
        $this->putJson("/api/materials/assets/{$foreignAsset->id}", [
            'department_id' => $ownDepartment->id,
            'asset_number' => 'PAT-IDOR-TAKEN',
            'description' => 'Tentativa de apropriação',
            'status' => 'ativo',
        ])->assertForbidden();
        $this->deleteJson("/api/materials/assets/{$foreignAsset->id}")->assertForbidden();

        $foreignAsset->refresh();
        $this->assertSame($foreignDepartment->id, $foreignAsset->department_id);
        $this->assertSame('PAT-IDOR-DIRECT', $foreignAsset->asset_number);
        $this->assertNull($foreignAsset->deleted_at);
    }

    public function test_protected_resource_queries_require_authentication_without_leaking_data(): void
    {
        Storage::fake('local');
        [$department] = $this->departments();
        $owner = $this->userWithRole('Administrador Geral', $department);
        $ticket = $this->ticket($department, $owner, ['description' => 'SEGREDO-IDOR-AUTH']);
        $asset = $this->asset($department, 'PAT-IDOR-AUTH');
        $attachment = Attachment::create([
            'attachable_type' => ItTicket::class,
            'attachable_id' => $ticket->id,
            'uploaded_by' => $owner->id,
            'disk' => 'local',
            'path' => "attachments/it-ticket/{$ticket->id}/segredo.txt",
            'original_name' => 'segredo-id-or.txt',
            'mime_type' => 'text/plain',
            'size' => 16,
        ]);
        $export = ReportExport::create([
            'user_id' => $owner->id,
            'report' => 'it_tickets',
            'format' => 'csv',
            'filters' => ['marker' => 'SEGREDO-IDOR-AUTH'],
            'status' => ReportExport::STATUS_PENDING,
        ]);
        activity('seguranca')
            ->causedBy($owner)
            ->performedOn($ticket)
            ->withProperties(['marker' => 'SEGREDO-IDOR-AUTH'])
            ->log('registro reservado para teste');

        foreach ([
            "/api/attachments/{$attachment->id}/download",
            "/api/it/tickets/{$ticket->id}",
            "/api/it/tickets/{$ticket->id}/timeline",
            "/api/materials/assets/{$asset->id}",
            '/api/audit/logs',
            "/api/reports/exports/{$export->id}",
        ] as $endpoint) {
            $this->getJson($endpoint)
                ->assertUnauthorized()
                ->assertDontSee('SEGREDO-IDOR-AUTH');
        }
    }

    public function test_audit_logs_and_options_are_restricted_to_authorized_users(): void
    {
        $admin = $this->userWithRole('Administrador Geral');
        $unauthorized = $this->userWithRole('Servidor Informatica');
        Activity::create([
            'log_name' => 'seguranca',
            'description' => 'AUDITORIA-IDOR-RESERVADA',
            'event' => 'security_test',
            'causer_type' => User::class,
            'causer_id' => $admin->id,
            'properties' => ['marker' => 'AUDITORIA-IDOR-RESERVADA'],
        ]);

        Sanctum::actingAs($unauthorized);

        $this->getJson('/api/audit/logs')
            ->assertForbidden()
            ->assertDontSee('AUDITORIA-IDOR-RESERVADA')
            ->assertDontSee($admin->email);
        $this->getJson('/api/audit/options')
            ->assertForbidden()
            ->assertDontSee('AUDITORIA-IDOR-RESERVADA')
            ->assertDontSee($admin->email);

        Sanctum::actingAs($admin);

        $this->getJson('/api/audit/logs')
            ->assertOk()
            ->assertSee('AUDITORIA-IDOR-RESERVADA');
        $this->getJson('/api/audit/options')
            ->assertOk()
            ->assertSee($admin->email);
    }

    /**
     * @return array{0: Department, 1: Department}
     */
    private function departments(): array
    {
        return [
            Department::create(['name' => 'Setor próprio', 'slug' => 'idor-own']),
            Department::create(['name' => 'Setor externo', 'slug' => 'idor-foreign']),
        ];
    }

    private function userWithRole(string $role, ?Department $department = null): User
    {
        $department ??= Department::create([
            'name' => 'Setor '.str($role)->slug()->toString().'-'.str()->random(6),
            'slug' => str($role)->slug()->toString().'-'.str()->random(8),
        ]);
        $user = User::factory()->create(['department_id' => $department->id]);
        $user->assignRole($role);

        return $user;
    }

    private function ticket(Department $department, User $owner, array $overrides = []): ItTicket
    {
        return ItTicket::create([
            'department_id' => $department->id,
            'opened_by' => $owner->id,
            'requester_name' => 'Solicitante externo',
            'description' => 'Chamado reservado',
            'priority' => 'media',
            'status' => 'aberto',
            ...$overrides,
        ]);
    }

    private function asset(Department $department, string $number): Asset
    {
        return Asset::create([
            'department_id' => $department->id,
            'asset_number' => $number,
            'description' => 'Patrimônio reservado',
            'status' => 'ativo',
        ]);
    }
}
