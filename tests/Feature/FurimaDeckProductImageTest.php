<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductImage;
use App\Models\User;
use App\Services\ProductImageProcessor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FurimaDeckProductImageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $connection = config('database.connections.sqlite');
        $connection['database'] = ':memory:';
        config()->set('database.connections.furimadeck', $connection);
        DB::purge('furimadeck');
        DB::setDefaultConnection('furimadeck');
        $this->artisan('migrate', [
            '--database' => 'furimadeck',
            '--path' => 'database/migrations/furimadeck',
        ])->assertSuccessful();
        config()->set('furimadeck.cutover_enabled', true);
        config()->set('furimadeck.product_management_enabled', true);
        Storage::fake(ProductImage::PRIVATE_STORAGE_DISK);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('sqlite');
        DB::purge('furimadeck');

        parent::tearDown();
    }

    public function test_product_registration_rejects_more_than_ten_images(): void
    {
        $user = $this->verifiedUser();
        $images = collect(range(1, 11))
            ->map(fn (int $number) => UploadedFile::fake()->image("image-{$number}.jpg"))
            ->all();

        $this->actingAs($user)
            ->from(route('products.create'))
            ->post(route('products.store'), [...$this->productPayload(), 'images' => $images])
            ->assertRedirect(route('products.create'))
            ->assertSessionHasErrors('images');

        $this->assertSame(0, $user->products()->count());
    }

    public function test_product_registration_saves_description_and_redirects_to_product_list(): void
    {
        $user = $this->verifiedUser();

        $this->actingAs($user)
            ->post(route('products.store'), [
                ...$this->productPayload(),
                'description_base' => '商品の状態と注意点の説明です。',
            ])
            ->assertRedirect(route('products.index'));

        $this->assertDatabaseHas('products', [
            'user_id' => $user->id,
            'description_base' => '商品の状態と注意点の説明です。',
        ], 'furimadeck');
    }

    public function test_product_registration_rejects_an_image_over_two_megabytes(): void
    {
        $user = $this->verifiedUser();

        $this->actingAs($user)
            ->from(route('products.create'))
            ->post(route('products.store'), [
                ...$this->productPayload(),
                'images' => [UploadedFile::fake()->create('too-large.jpg', 2049, 'image/jpeg')],
            ])
            ->assertRedirect(route('products.create'))
            ->assertSessionHasErrors('images.0');

        $this->assertSame(0, $user->products()->count());
    }

    public function test_product_image_processor_stores_webp_main_and_thumbnail_with_private_paths(): void
    {
        $user = $this->verifiedUser();
        $result = app(ProductImageProcessor::class)->process(
            UploadedFile::fake()->image('large.jpg', 2400, 1200),
            (int) $user->id,
        );

        $disk = Storage::disk(ProductImage::PRIVATE_STORAGE_DISK);
        $this->assertSame('image/webp', $result['mime_type']);
        $this->assertStringEndsWith('.webp', $result['original_path']);
        $this->assertStringEndsWith('.thumb.webp', $result['derived_path']);
        $this->assertTrue($disk->exists($result['original_path']));
        $this->assertTrue($disk->exists($result['derived_path']));
        $this->assertSame((int) config('furimadeck.product_images.max_dimension'), getimagesize($disk->path($result['original_path']))[0]);
        $this->assertSame(400, getimagesize($disk->path($result['derived_path']))[0]);
        $this->assertStringStartsWith('products/'.$user->id.'/', $result['original_path']);
    }

    public function test_product_image_reordering_rejects_duplicate_ids(): void
    {
        $user = $this->verifiedUser();
        $product = $this->productFor($user);
        $images = collect(range(1, 2))->map(fn (int $position) => $product->images()->create([
            'original_path' => "products/{$user->id}/{$position}.webp",
            'derived_path' => "products/{$user->id}/{$position}.thumb.webp",
            'storage_disk' => ProductImage::PRIVATE_STORAGE_DISK,
            'mime_type' => 'image/webp',
            'file_size' => 1,
            'position' => $position,
        ]));

        $this->actingAs($user)
            ->patchJson(route('products.images.order', $product), [
                'image_ids' => [$images[0]->id, $images[0]->id],
            ])
            ->assertStatus(422);
    }

    public function test_other_user_cannot_read_reorder_or_delete_product_images(): void
    {
        $owner = $this->verifiedUser();
        $other = $this->verifiedUser();
        $product = $this->productFor($owner);
        $image = $product->images()->create([
            'original_path' => "products/{$owner->id}/private.webp",
            'derived_path' => "products/{$owner->id}/private.thumb.webp",
            'storage_disk' => ProductImage::PRIVATE_STORAGE_DISK,
            'mime_type' => 'image/webp',
            'file_size' => 1,
            'position' => 0,
        ]);

        $this->actingAs($other)
            ->get(route('products.images.show', [$product, $image, 'original']))
            ->assertNotFound();
        $this->actingAs($other)
            ->patchJson(route('products.images.order', $product), ['image_ids' => [$image->id]])
            ->assertNotFound();
        $this->actingAs($other)
            ->delete(route('products.images.destroy', [$product, $image]))
            ->assertNotFound();

        $this->assertDatabaseHas('product_images', ['id' => $image->id]);
    }

    private function verifiedUser(): User
    {
        return User::factory()->create(['email_verified_at' => now()]);
    }

    /** @return array<string, mixed> */
    private function productPayload(): array
    {
        return [
            'internal_sku' => 'IMAGE-'.uniqid(),
            'product_name' => '画像上限テスト商品',
            'condition' => 'used',
            'purchase_unit_cost' => 100,
            'purchase_quantity' => 1,
            'quantity_available' => 1,
            'inventory_status' => 'in_stock',
        ];
    }

    private function productFor(User $user): Product
    {
        return $user->products()->create([
            'internal_sku' => 'ORDER-'.uniqid(),
            'product_name' => '並び順テスト商品',
            'condition' => 'used',
            'purchase_unit_cost' => 1,
            'purchase_quantity' => 1,
            'quantity_available' => 1,
            'inventory_status' => 'in_stock',
        ]);
    }

    public function test_free_beta_product_create_form_shows_the_effective_image_limits(): void
    {
        config()->set('furimadeck_beta.free_beta_enabled', true);
        $user = $this->verifiedUser();

        $this->actingAs($user)
            ->get(route('products.create'))
            ->assertOk()
            ->assertSee('合計最大10枚', false)
            ->assertSee('各1,000,000バイト以下', false);
    }

    public function test_free_beta_allows_ten_images_and_rejects_eleven(): void
    {
        config()->set('furimadeck_beta.free_beta_enabled', true);
        $user = $this->verifiedUser();

        $tenImages = collect(range(1, 10))
            ->map(fn (int $number) => UploadedFile::fake()->image("beta-limit-{$number}.jpg"))
            ->all();
        $this->actingAs($user)
            ->post(route('products.store'), [...$this->freeBetaProductPayload(), 'images' => $tenImages])
            ->assertRedirect(route('products.index'));

        $this->assertSame(10, $user->products()->firstOrFail()->images()->count());

        $elevenImages = collect(range(1, 11))
            ->map(fn (int $number) => UploadedFile::fake()->image("beta-over-limit-{$number}.jpg"))
            ->all();
        $this->actingAs($user)
            ->from(route('products.create'))
            ->post(route('products.store'), [...$this->freeBetaProductPayload(), 'images' => $elevenImages])
            ->assertRedirect(route('products.create'))
            ->assertSessionHasErrors('images');

        $this->assertSame(1, $user->products()->count());
    }

    public function test_free_beta_enforces_the_exact_one_million_byte_upload_limit(): void
    {
        config()->set('furimadeck_beta.free_beta_enabled', true);
        $user = $this->verifiedUser();

        $this->actingAs($user)
            ->post(route('products.store'), [
                ...$this->freeBetaProductPayload(),
                'images' => [
                    $this->jpegOfExactSize(999_999, 'beta-under-limit.jpg'),
                    $this->jpegOfExactSize(1_000_000, 'beta-at-limit.jpg'),
                ],
            ])
            ->assertRedirect(route('products.index'));

        $this->assertSame(2, $user->products()->firstOrFail()->images()->count());

        $this->actingAs($user)
            ->from(route('products.create'))
            ->post(route('products.store'), [
                ...$this->freeBetaProductPayload(),
                'images' => [$this->jpegOfExactSize(1_000_001, 'beta-over-limit.jpg')],
            ])
            ->assertRedirect(route('products.create'))
            ->assertSessionHasErrors('images.0');

        $this->assertSame(1, $user->products()->count());
    }

    public function test_free_beta_counts_stored_images_before_accepting_more(): void
    {
        config()->set('furimadeck_beta.free_beta_enabled', true);
        $user = $this->verifiedUser();
        $product = $this->productFor($user);
        $product->update(['category_id' => $this->freeBetaCategoryId()]);

        collect(range(1, 9))->each(fn (int $position) => $product->images()->create([
            'original_path' => "products/{$user->id}/existing-{$position}.webp",
            'derived_path' => "products/{$user->id}/existing-{$position}.thumb.webp",
            'storage_disk' => ProductImage::PRIVATE_STORAGE_DISK,
            'mime_type' => 'image/webp',
            'file_size' => 1,
            'position' => $position,
        ]));

        $this->actingAs($user)
            ->from(route('products.edit', $product))
            ->put(route('products.update', $product), [
                ...$this->freeBetaProductPayload(),
                'images' => [
                    UploadedFile::fake()->image('beta-addition-one.jpg'),
                    UploadedFile::fake()->image('beta-addition-two.jpg'),
                ],
            ])
            ->assertRedirect(route('products.edit', $product))
            ->assertSessionHasErrors('images');

        $this->assertSame(9, $product->fresh()->images()->count());
    }

    public function test_free_beta_allows_editing_an_existing_over_limit_product_without_new_images(): void
    {
        config()->set('furimadeck_beta.free_beta_enabled', true);
        $user = $this->verifiedUser();
        $product = $this->productFor($user);
        $product->update(['category_id' => $this->freeBetaCategoryId()]);

        collect(range(1, 11))->each(fn (int $position) => $product->images()->create([
            'original_path' => "products/{$user->id}/legacy-{$position}.webp",
            'derived_path' => "products/{$user->id}/legacy-{$position}.thumb.webp",
            'storage_disk' => ProductImage::PRIVATE_STORAGE_DISK,
            'mime_type' => 'image/webp',
            'file_size' => 1,
            'position' => $position,
        ]));

        $this->actingAs($user)
            ->put(route('products.update', $product), $this->freeBetaProductPayload())
            ->assertRedirect(route('products.index'));

        $this->assertSame(11, $product->fresh()->images()->count());
    }

    private function jpegOfExactSize(int $size, string $filename): UploadedFile
    {
        $file = UploadedFile::fake()->image($filename, 1, 1);
        $currentSize = filesize($file->getPathname());
        if ($currentSize === false || $currentSize > $size) {
            $this->fail('The generated JPEG fixture is larger than the requested boundary.');
        }

        $padding = str_repeat("\0", $size - $currentSize);
        if (file_put_contents($file->getPathname(), $padding, FILE_APPEND) !== strlen($padding)) {
            $this->fail('Could not pad the generated JPEG fixture to the requested byte size.');
        }
        clearstatcache(true, $file->getPathname());

        return $file;
    }

    private function freeBetaProductPayload(): array
    {
        return [...$this->productPayload(), 'category_id' => $this->freeBetaCategoryId()];
    }

    private function freeBetaCategoryId(): int
    {
        return (int) ProductCategory::query()->firstOrCreate(
            ['slug' => 'beta-image-test-category'],
            ['name' => '画像テスト分類', 'sort_order' => 0, 'is_active' => true],
        )->id;
    }
}
