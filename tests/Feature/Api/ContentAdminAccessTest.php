<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\User;
use App\Models\Video;
use App\Services\VideoCoverService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ContentAdminAccessTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_admin_can_create_content_admin_with_both_prices(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $this->postJson('/api/users', [
            'name' => 'Konten',
            'username' => 'konten',
            'password' => 'secret123',
            'role' => 'content_admin',
            'normal_price_access' => false,
            'wholesale_price_access' => false,
        ])->assertCreated()
            ->assertJsonPath('data.role', 'content_admin')
            ->assertJsonPath('data.normal_price_access', true)
            ->assertJsonPath('data.wholesale_price_access', true);
    }

    public function test_content_admin_manages_categories(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'content_admin']));

        $first = $this->postJson('/api/categories', ['name' => 'Pena'])
            ->assertCreated()->json('data.id');
        $second = $this->postJson('/api/categories', ['name' => 'Kertas'])
            ->assertCreated()->json('data.id');
        $this->putJson("/api/categories/{$first}", ['name' => 'Pulpen'])->assertOk();
        $this->postJson('/api/categories/reorder', ['ids' => [$second, $first]])
            ->assertSuccessful();
        $this->deleteJson("/api/categories/{$second}")->assertNoContent();

        $this->assertDatabaseHas('categories', ['id' => $first, 'name' => 'Pulpen']);
        $this->assertSoftDeleted('categories', ['id' => $second]);
    }

    public function test_content_admin_manages_videos(): void
    {
        Storage::fake('s3');
        $this->mock(VideoCoverService::class)
            ->shouldReceive('generate')->andReturn(null);
        Sanctum::actingAs(User::factory()->create(['role' => 'content_admin']));
        $category = Category::factory()->create();

        $videoId = $this->post('/api/videos', [
            'category_id' => $category->id,
            'product_code' => 'KONTEN-1',
            'product_name' => 'Produk Konten',
            'normal_price' => '10.000',
            'wholesale_price' => '8.000',
            'video' => UploadedFile::fake()->create('product.mp4', 10, 'video/mp4'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        $this->putJson("/api/videos/{$videoId}", [
            'category_id' => $category->id,
            'product_code' => 'KONTEN-1',
            'product_name' => 'Produk Konten Baru',
            'normal_price' => '12.000',
            'wholesale_price' => '9.000',
        ])->assertOk();
        $this->getJson("/api/categories/{$category->id}/videos/order")->assertOk();
        $this->deleteJson("/api/videos/{$videoId}")->assertSuccessful();

        $this->assertSoftDeleted('videos', ['id' => $videoId, 'product_name' => 'Produk Konten Baru']);
    }

    public function test_content_admin_cannot_manage_users(): void
    {
        $other = User::factory()->create(['role' => 'user']);
        Sanctum::actingAs(User::factory()->create(['role' => 'content_admin']));
        $payload = [
            'name' => 'X',
            'username' => 'x-user',
            'password' => 'secret123',
            'role' => 'admin',
            'normal_price_access' => true,
            'wholesale_price_access' => true,
        ];

        $this->getJson('/api/users')
            ->assertForbidden()
            ->assertJsonPath('message', 'Akses admin diperlukan.');
        $this->postJson('/api/users', $payload)->assertForbidden();
        $this->putJson("/api/users/{$other->id}", $payload)->assertForbidden();
        $this->deleteJson("/api/users/{$other->id}")->assertForbidden();
        $this->assertSame('user', $other->fresh()->role);
    }

    public function test_sales_and_users_still_cannot_manage_content(): void
    {
        $video = Video::factory()->create();
        foreach (['sales', 'user'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role]));

            $this->postJson('/api/categories', ['name' => "Baru {$role}"])
                ->assertForbidden()
                ->assertJsonPath('message', 'Akses admin diperlukan.');
            $this->deleteJson("/api/videos/{$video->id}")->assertForbidden();
        }
        $this->assertNotSoftDeleted('videos', ['id' => $video->id]);
    }
}
