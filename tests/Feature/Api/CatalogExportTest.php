<?php

namespace Tests\Feature\Api;

use App\Jobs\GenerateCatalogExport;
use App\Models\CatalogExport;
use App\Models\Category;
use App\Models\User;
use App\Models\Video;
use App\Services\CatalogExportWriter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class CatalogExportTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_admin_can_generate_and_download_complete_catalog(): void
    {
        Storage::fake('s3');
        Queue::fake([GenerateCatalogExport::class]);
        $admin = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($admin);
        $category = Category::factory()->create(['name' => 'Alat Tulis']);
        Video::factory()->for($category)->create([
            'product_code' => 'PEN-001',
            'product_name' => 'Pulpen Biru',
            'description' => 'Ujung halus',
            'normal_price' => 'Rp 5.000',
            'wholesale_price' => 'Rp 4.000',
        ]);
        Video::factory()->for($category)->create(['product_code' => 'PEN-002']);

        $response = $this->postJson('/api/catalog-exports')
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.progress_percent', 0);
        $exportId = $response->json('data.id');
        Queue::assertPushed(GenerateCatalogExport::class, fn ($job) => $job->exportId === $exportId);

        $this->getJson('/api/catalog-exports')->assertOk()->assertJsonPath('data.0.id', $exportId);
        $this->getJson("/api/catalog-exports/{$exportId}/download")
            ->assertStatus(409);

        (new GenerateCatalogExport($exportId))->handle(app(CatalogExportWriter::class));

        $this->getJson("/api/catalog-exports/{$exportId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.total_items', 2)
            ->assertJsonPath('data.processed_items', 2)
            ->assertJsonPath('data.progress_percent', 100)
            ->assertJsonPath('data.download_url', "/api/catalog-exports/{$exportId}/download");
        $export = CatalogExport::findOrFail($exportId);
        Storage::disk('s3')->assertExists($export->file_path);
        $archive = new ZipArchive;
        $this->assertTrue($archive->open(Storage::disk('s3')->path($export->file_path)));
        $sheet = $archive->getFromName('xl/worksheets/sheet1.xml');
        $this->assertIsString($sheet);
        $this->assertStringContainsString('Alat Tulis', $sheet);
        $this->assertStringContainsString('PEN-001', $sheet);
        $this->assertStringContainsString('Rp 4.000', $sheet);
        $this->assertSame(3, substr_count($sheet, '<row '));
        $archive->close();

        Storage::disk('s3')->buildTemporaryUrlsUsing(fn () => 'https://files.example/catalog.xlsx');
        $this->get("/api/catalog-exports/{$exportId}/download")
            ->assertRedirect('https://files.example/catalog.xlsx');
    }

    public function test_returns_403_to_non_admin_and_404_for_another_admins_export(): void
    {
        $owner = User::factory()->create(['role' => 'admin']);
        $export = CatalogExport::create(['user_id' => $owner->id, 'status' => 'pending']);
        Sanctum::actingAs(User::factory()->create(['role' => 'user']));
        $this->postJson('/api/catalog-exports')->assertForbidden();
        $this->getJson("/api/catalog-exports/{$export->id}")->assertForbidden();
        $this->getJson("/api/catalog-exports/{$export->id}/download")->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson("/api/catalog-exports/{$export->id}")->assertNotFound();
        $this->getJson("/api/catalog-exports/{$export->id}/download")->assertNotFound();
        $this->getJson('/api/catalog-exports')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_returns_401_without_authentication(): void
    {
        $this->postJson('/api/catalog-exports')->assertUnauthorized();
        $this->getJson('/api/catalog-exports')->assertUnauthorized();
    }

    public function test_empty_catalog_produces_a_downloadable_workbook(): void
    {
        Storage::fake('s3');
        $admin = User::factory()->create(['role' => 'admin']);
        $export = CatalogExport::create(['user_id' => $admin->id, 'status' => 'pending']);

        (new GenerateCatalogExport($export->id))->handle(app(CatalogExportWriter::class));

        $export->refresh();
        $this->assertSame('completed', $export->status);
        $this->assertSame(0, $export->total_items);
        $archive = new ZipArchive;
        $this->assertTrue($archive->open(Storage::disk('s3')->path($export->file_path)));
        $this->assertStringContainsString('Kode produk', $archive->getFromName('xl/worksheets/sheet1.xml'));
        $archive->close();
    }

    public function test_exhausted_job_marks_export_failed(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $export = CatalogExport::create(['user_id' => $admin->id, 'status' => 'running']);

        (new GenerateCatalogExport($export->id))->failed(new RuntimeException('storage unavailable'));

        $this->assertSame('failed', $export->fresh()->status);
    }

    public function test_large_export_reports_progress_between_batches(): void
    {
        $category = Category::factory()->create();
        Video::factory()->count(251)->for($category)->create();
        $path = tempnam(sys_get_temp_dir(), 'catalog_progress_');
        $progress = [];

        try {
            $written = app(CatalogExportWriter::class)->write(
                $path,
                Video::query()->max('id'),
                function (int $count) use (&$progress): void {
                    $progress[] = $count;
                },
            );

            $this->assertSame(251, $written);
            $this->assertSame([250, 251], $progress);
        } finally {
            @unlink($path);
        }
    }

    public function test_soft_deleted_export_is_hidden_and_survives_user_removal(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $export = CatalogExport::create(['user_id' => $admin->id, 'status' => 'completed']);

        $export->delete();
        $admin->forceDelete();

        $this->assertNull(CatalogExport::find($export->id));
        $this->assertNotNull(CatalogExport::withTrashed()->find($export->id));
    }
}
