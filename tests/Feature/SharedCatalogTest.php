<?php

namespace Tests\Feature;

use App\Models\CatalogShareLink;
use App\Models\Category;
use App\Models\User;
use App\Models\Video;
use App\Models\VideoImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SharedCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_creates_a_24_hour_share_with_one_price(): void
    {
        $user = User::factory()->create([
            'role' => 'user',
            'normal_price_access' => false,
            'wholesale_price_access' => true,
        ]);
        Sanctum::actingAs($user);
        $category = Category::factory()->create();
        $video = Video::factory()->for($category)->create([
            'product_name' => 'Pulpen Biru',
            'normal_price' => '10.000',
            'wholesale_price' => '8.000',
        ]);

        $response = $this->postJson('/api/catalog-shares', [
            'category_id' => $category->id,
            'search' => ' Pulpen ',
        ])->assertCreated();
        $token = Str::afterLast($response->json('url'), '/');

        $this->get("/s/{$token}")
            ->assertOk()
            ->assertSee('Mega Stationery Katalog')
            ->assertSee('Pulpen')
            ->assertSee('id="modal"', false)
            ->assertSee('css/shared.css', false);
        $this->get("/s/{$token}/videos/{$video->id}")
            ->assertOk()
            ->assertSee('Pulpen Biru')
            ->assertSee('8.000')
            ->assertDontSee('10.000')
            ->assertSee('css/shared.css', false);

        $this->getJson("/s/{$token}/videos?category_id=999&search=anything")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $video->id)
            ->assertJsonPath('data.0.price', '8.000')
            ->assertJsonPath('data.0.cover_url', null)
            ->assertJsonPath('data.0.video_url', route('shared-catalog.media', [$token, $video]))
            ->assertJsonPath('data.0.detail_url', route('shared-catalog.video', [$token, $video]))
            ->assertJsonPath('data.0.size', number_format($video->video_size_bytes / 1048576, 1).' MB')
            ->assertJsonMissing(['normal_price' => '10.000']);

        $share = CatalogShareLink::firstOrFail();
        $this->assertSame('wholesale', $share->price_type);
        $this->assertSame('Pulpen', $share->search);
        $this->assertTrue($share->expires_at->between(now()->addHours(23)->addMinutes(59), now()->addHours(24)->addMinute()));
    }

    public function test_share_scope_cannot_be_widened_by_query_parameters(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        Sanctum::actingAs($user);
        $allowed = Category::factory()->create();
        $other = Category::factory()->create();
        $visible = Video::factory()->for($allowed)->create(['product_name' => 'Target Item']);
        Video::factory()->for($allowed)->create(['product_name' => 'Different Item']);
        Video::factory()->for($other)->create(['product_name' => 'Target Elsewhere']);
        $url = $this->postJson('/api/catalog-shares', [
            'category_id' => $allowed->id,
            'search' => 'Target',
        ])->json('url');
        $token = Str::afterLast($url, '/');

        $this->getJson("/s/{$token}/videos?category_id={$other->id}&search=")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $visible->id);
    }

    public function test_expired_or_deleted_owner_share_is_gone(): void
    {
        $user = User::factory()->create();
        $token = 'expired-token';
        CatalogShareLink::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'price_type' => 'normal',
            'expires_at' => now()->subSecond(),
        ]);

        $this->get("/s/{$token}")
            ->assertGone()
            ->assertSee('Link katalog tidak tersedia')
            ->assertSee('css/shared.css', false);
        $this->getJson("/s/{$token}/videos")->assertGone();
    }

    public function test_sales_must_choose_an_authorized_share_price(): void
    {
        $sales = User::factory()->create(['role' => 'sales']);
        Sanctum::actingAs($sales);

        $this->postJson('/api/catalog-shares', [])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Pilih harga Normal atau Grosir untuk link katalog.');

        $this->postJson('/api/catalog-shares', ['price_type' => 'wholesale'])
            ->assertCreated()
            ->assertJsonPath('price_type', 'wholesale');

        $normalUser = User::factory()->create([
            'role' => 'user',
            'normal_price_access' => true,
            'wholesale_price_access' => false,
        ]);
        Sanctum::actingAs($normalUser);
        $this->postJson('/api/catalog-shares', ['price_type' => 'wholesale'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Anda tidak memiliki akses ke harga yang dipilih.');
    }

    public function test_all_category_share_allows_category_navigation_but_keeps_search_scope(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $first = Category::factory()->create();
        $second = Category::factory()->create();
        Video::factory()->for($first)->create(['product_name' => 'Blue Pen']);
        $matching = Video::factory()->for($second)->create(['product_name' => 'Blue Book']);
        Video::factory()->for($second)->create(['product_name' => 'Red Book']);
        $url = $this->postJson('/api/catalog-shares', ['search' => 'Blue'])->json('url');
        $token = Str::afterLast($url, '/');

        $this->getJson("/s/{$token}/videos?category_id={$second->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $matching->id);
    }

    public function test_grid_cover_uses_thumbnail_when_available(): void
    {
        Storage::fake('s3');
        Sanctum::actingAs(User::factory()->create());
        $video = Video::factory()->create(['cover_path' => 'covers/full.jpg', 'thumbnail_path' => 'thumbnails/small.jpg']);
        Storage::disk('s3')->put('covers/full.jpg', 'cover');
        Storage::disk('s3')->put('thumbnails/small.jpg', 'thumbnail');
        $token = Str::afterLast($this->postJson('/api/catalog-shares')->json('url'), '/');

        $location = $this->get("/s/{$token}/videos/{$video->id}/cover")->assertRedirect()->headers->get('Location');

        $this->assertStringContainsString('thumbnails/small.jpg', $location);
    }

    public function test_product_images_are_listed_and_served_for_the_carousel(): void
    {
        Storage::fake('s3');
        Sanctum::actingAs(User::factory()->create());
        $video = Video::factory()->create();
        $second = VideoImage::factory()->for($video)->create(['sort_order' => 1]);
        $first = VideoImage::factory()->for($video)->create(['sort_order' => 0]);
        $foreign = VideoImage::factory()->create();
        Storage::disk('s3')->put($first->display_path, 'display');
        $token = Str::afterLast($this->postJson('/api/catalog-shares')->json('url'), '/');

        $this->getJson("/s/{$token}/videos")
            ->assertJsonPath('data.0.image_urls', [
                route('shared-catalog.image', [$token, $video, $first]),
                route('shared-catalog.image', [$token, $video, $second]),
            ])
            ->assertJsonPath('data.0.cover_url', route('shared-catalog.cover', [$token, $video]));
        $this->get("/s/{$token}/videos/{$video->id}")
            ->assertOk()
            ->assertSee(route('shared-catalog.image', [$token, $video, $first]), false);
        $this->assertStringContainsString($first->display_path, $this->get("/s/{$token}/videos/{$video->id}/images/{$first->id}")->assertRedirect()->headers->get('Location'));
        $this->get("/s/{$token}/videos/{$video->id}/images/{$foreign->id}")->assertNotFound();
    }

    public function test_product_without_video_shows_only_its_images(): void
    {
        Storage::fake('s3');
        Sanctum::actingAs(User::factory()->create());
        $video = Video::factory()->create(['video_path' => null, 'video_size_bytes' => 0, 'video_file_available' => false]);
        $image = VideoImage::factory()->for($video)->create();
        $token = Str::afterLast($this->postJson('/api/catalog-shares')->json('url'), '/');

        $this->getJson("/s/{$token}/videos")
            ->assertJsonPath('data.0.video_url', null)
            ->assertJsonPath('data.0.size', null)
            ->assertJsonPath('data.0.image_urls', [route('shared-catalog.image', [$token, $video, $image])]);
        $this->get("/s/{$token}/videos/{$video->id}")
            ->assertOk()
            ->assertDontSee(route('shared-catalog.media', [$token, $video]), false)
            ->assertDontSee(' MB</span>', false);
        $this->get("/s/{$token}/videos/{$video->id}/media")->assertNotFound();
    }
}
