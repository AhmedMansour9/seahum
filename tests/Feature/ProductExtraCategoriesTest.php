<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Services\ProductService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProductExtraCategoriesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::put(CACHE_BUSINESS_SETTINGS_TABLE, collect());
        $this->createProductCategoryTables();
    }

    public function test_a_category_lists_its_own_products_and_products_added_to_it_as_an_extra_category(): void
    {
        $salmon = $this->createCategory(name: 'Salmon', position: 0);
        $offers = $this->createCategory(name: 'Offers', position: 0);
        $salmonFillet = $this->createProduct(name: 'Salmon fillet', categoryId: $salmon->id);
        $trimmingOffer = $this->createProduct(name: 'Trimming offer', categoryId: $offers->id);
        $sushiBox = $this->createProduct(name: 'Sushi box', categoryId: $offers->id);
        $trimmingOffer->extraCategories()->attach($salmon->id);

        $salmonProductIds = Product::query()->inAnyCategory(categoryIds: [$salmon->id])->pluck('id')->sort()->values()->all();
        $offersProductIds = Product::query()->inAnyCategory(categoryIds: [$offers->id])->pluck('id')->sort()->values()->all();

        $this->assertSame([$salmonFillet->id, $trimmingOffer->id], $salmonProductIds);
        $this->assertSame([$trimmingOffer->id, $sushiBox->id], $offersProductIds);
    }

    public function test_a_sub_category_lists_the_products_under_it(): void
    {
        $salmon = $this->createCategory(name: 'Salmon', position: 0);
        $smoked = $this->createCategory(name: 'Smoked', position: 1, parentId: $salmon->id);
        $smokedSalmon = $this->createProduct(name: 'Smoked salmon', categoryId: $salmon->id, subCategoryId: $smoked->id);
        $this->createProduct(name: 'Salmon fillet', categoryId: $salmon->id);

        $this->assertSame([$smokedSalmon->id], Product::query()->inAnyCategory(categoryIds: [(string) $smoked->id])->pluck('id')->all());
    }

    public function test_saving_extra_categories_skips_the_products_own_categories(): void
    {
        $salmon = $this->createCategory(name: 'Salmon', position: 0);
        $offers = $this->createCategory(name: 'Offers', position: 0);
        $seafood = $this->createCategory(name: 'Seafood', position: 0);
        $trimmingOffer = $this->createProduct(name: 'Trimming offer', categoryId: $offers->id);

        app(ProductService::class)->syncExtraCategories(product: $trimmingOffer, extraCategoryIds: [$salmon->id, $offers->id, $seafood->id]);
        $this->assertSame([$salmon->id, $seafood->id], $trimmingOffer->extraCategories()->pluck('categories.id')->sort()->values()->all());

        app(ProductService::class)->syncExtraCategories(product: $trimmingOffer, extraCategoryIds: []);
        $this->assertSame(0, $trimmingOffer->extraCategories()->count());
    }

    public function test_a_product_added_to_an_extra_sub_category_shows_under_it_and_its_main_category(): void
    {
        $shrimp = $this->createCategory(name: 'Shrimp', position: 0);
        $shellOnShrimp = $this->createCategory(name: 'Shell-on shrimp', position: 1, parentId: $shrimp->id);
        $offers = $this->createCategory(name: 'Offers', position: 0);
        $shrimpOffer = $this->createProduct(name: 'Shrimp offer', categoryId: $offers->id);

        app(ProductService::class)->syncExtraCategories(product: $shrimpOffer, extraCategoryIds: [$shellOnShrimp->id]);

        $this->assertSame([$shrimp->id, $shellOnShrimp->id], $shrimpOffer->extraCategories()->pluck('categories.id')->sort()->values()->all());
        $this->assertSame([$shrimpOffer->id], Product::query()->inAnyCategory(categoryIds: [$shellOnShrimp->id])->pluck('id')->all());
        $this->assertSame([$shrimpOffer->id], Product::query()->inAnyCategory(categoryIds: [$shrimp->id])->pluck('id')->all());
    }

    private function createCategory(string $name, int $position, int $parentId = 0): Category
    {
        return Category::create([
            'name' => $name,
            'slug' => str($name)->slug()->toString(),
            'icon' => 'def.png',
            'parent_id' => $parentId,
            'position' => $position,
        ]);
    }

    private function createProduct(string $name, int $categoryId, ?int $subCategoryId = null): Product
    {
        $product = new Product;
        $product->forceFill([
            'name' => $name,
            'added_by' => 'admin',
            'category_id' => $categoryId,
            'sub_category_id' => $subCategoryId,
            'status' => 1,
        ])->save();

        return $product;
    }

    private function createProductCategoryTables(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug');
            $table->string('icon')->nullable();
            $table->unsignedBigInteger('parent_id')->default(0);
            $table->integer('position')->default(0);
            $table->boolean('home_status')->default(0);
            $table->integer('priority')->nullable();
            $table->timestamps();
        });
        Schema::create('translations', function (Blueprint $table) {
            $table->id();
            $table->string('translationable_type');
            $table->unsignedBigInteger('translationable_id');
            $table->string('locale');
            $table->string('key')->nullable();
            $table->text('value')->nullable();
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('added_by')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->unsignedBigInteger('sub_category_id')->nullable();
            $table->unsignedBigInteger('sub_sub_category_id')->nullable();
            $table->string('product_type')->default('physical');
            $table->boolean('status')->default(1);
            $table->timestamps();
        });
        $migration = require database_path('migrations/2026_12_20_100000_create_product_extra_categories_table.php');
        $migration->up();
    }
}
