<?php

namespace Tests\Feature\Warehouse;

use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Services\WarehouseStockService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

trait InteractsWithWarehouse
{
    private const WAREHOUSE_MIGRATIONS = [
        'database/migrations/2026_12_11_100000_create_warehouses_table.php',
        'database/migrations/2026_12_11_100001_create_warehouse_stocks_table.php',
        'database/migrations/2026_12_11_100002_create_warehouse_stock_movements_table.php',
        'database/migrations/2026_12_11_100003_create_warehouse_order_dispatches_table.php',
        'database/migrations/2026_12_12_100000_add_warehouse_id_to_delivery_men_table.php',
        'database/migrations/2026_12_12_110000_create_warehouse_product_components_table.php',
        'database/migrations/2026_12_12_120000_create_warehouse_product_units_table.php',
        'database/migrations/2026_12_13_100000_create_warehouse_easy_orders_links_table.php',
        'database/migrations/2026_12_18_100000_create_warehouse_product_costs_table.php',
        'database/migrations/2026_12_29_120000_add_is_estimated_to_warehouse_product_costs_table.php',
        'database/migrations/2026_12_24_100000_create_order_exchanges_tables.php',
    ];

    private function createWarehouseTables(): void
    {
        Schema::create('business_settings', function (Blueprint $table) {
            $table->id();
            $table->string('type');
            $table->longText('value')->nullable();
            $table->timestamps();
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('product_type')->default('physical');
            $table->unsignedBigInteger('category_id')->nullable();
            $table->string('thumbnail')->nullable();
            $table->string('thumbnail_storage_type')->nullable();
            $table->boolean('status')->default(1);
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_status')->default('pending');
            $table->string('payment_status')->default('unpaid');
            $table->unsignedBigInteger('delivery_man_id')->nullable();
            $table->string('delivery_type')->nullable();
            $table->date('scheduled_for')->nullable();
            $table->string('governorate')->nullable();
            $table->string('order_source')->nullable();
            $table->decimal('order_amount', 12, 2)->default(0);
            $table->decimal('shipping_cost', 12, 2)->default(0);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('extra_discount', 12, 2)->default(0);
            $table->timestamps();
        });
        Schema::create('order_details', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->integer('qty')->default(1);
            $table->decimal('price', 12, 2)->default(0);
            $table->decimal('discount', 12, 2)->default(0);
            $table->text('product_details')->nullable();
            $table->string('variant')->nullable();
            $table->timestamps();
        });
        Schema::create('order_activity_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->string('field');
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->string('actor_type')->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_name')->nullable();
            $table->string('source')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('admins', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('image')->nullable();
            $table->unsignedBigInteger('admin_role_id')->default(1);
            $table->boolean('status')->default(1);
            $table->timestamps();
        });
        Schema::create('admin_roles', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->text('module_access')->nullable();
            $table->boolean('status')->default(1);
            $table->timestamps();
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug');
            $table->timestamps();
        });
        Schema::create('translations', function (Blueprint $table) {
            $table->id();
            $table->string('translationable_type');
            $table->unsignedBigInteger('translationable_id');
            $table->string('locale');
            $table->string('key');
            $table->text('value')->nullable();
        });
        Schema::create('delivery_men', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seller_id')->nullable();
            $table->string('f_name')->nullable();
            $table->string('app_role')->default('delivery_man');
            $table->boolean('is_active')->default(1);
            $table->timestamps();
        });

        $this->artisan('migrate', ['--path' => self::WAREHOUSE_MIGRATIONS])->assertSuccessful();
    }

    private function createBranch(string $name): Warehouse
    {
        return Warehouse::create(['name' => $name, 'is_main' => false]);
    }

    private function createDeliveryMan(?Warehouse $warehouse): int
    {
        return DB::table('delivery_men')->insertGetId(['seller_id' => 0, 'f_name' => 'Delivery man', 'warehouse_id' => $warehouse?->id]);
    }

    private function assignDeliveryMan(Order $order, int $deliveryManId): void
    {
        DB::table('orders')->where('id', $order->id)->update(['delivery_man_id' => $deliveryManId]);
    }

    private function mainWarehouse(): Warehouse
    {
        return Warehouse::main()->sole();
    }

    private function createProduct(string $name, ?string $arabicName = null): int
    {
        $productId = DB::table('products')->insertGetId(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        if ($arabicName) {
            DB::table('translations')->insert([
                'translationable_type' => Product::class,
                'translationable_id' => $productId,
                'locale' => 'eg',
                'key' => 'name',
                'value' => $arabicName,
            ]);
        }

        return $productId;
    }

    /**
     * @param array<int, array{0: int, 1: int}> $lines Product id and ordered quantity.
     */
    private function createOrder(array $lines, string $status = 'confirmed', ?string $createdAt = null): Order
    {
        $orderId = DB::table('orders')->insertGetId([
            'order_status' => $status,
            'created_at' => $createdAt ?? now(),
            'updated_at' => now(),
        ]);
        foreach ($lines as [$productId, $quantity]) {
            OrderDetail::insert(['order_id' => $orderId, 'product_id' => $productId, 'qty' => $quantity]);
        }

        return Order::findOrFail($orderId);
    }

    private function addEasyOrdersLine(Order $order, string $itemName, int $quantity, ?string $variant = null): void
    {
        OrderDetail::insert([
            'order_id' => $order->id,
            'product_id' => null,
            'qty' => $quantity,
            'variant' => $variant,
            'product_details' => json_encode(['source' => 'easy_orders', 'id' => null, 'name' => $itemName]),
            'created_at' => now(),
        ]);
    }

    private function changeOrderStatus(Order $order, string $status): void
    {
        Order::where('id', $order->id)->update(['order_status' => $status]);
    }

    private function setStock(int $productId, float $quantity): void
    {
        app(WarehouseStockService::class)->addStock(
            warehouse: $this->mainWarehouse(),
            productId: $productId,
            quantity: $quantity,
            unitCost: null,
            movementDate: now()->toDateString(),
            note: null,
            adminId: null,
        );
    }

    private function stockOf(int $productId, ?Warehouse $warehouse = null): float
    {
        return (float)WarehouseStock::where(['warehouse_id' => ($warehouse ?? $this->mainWarehouse())->id, 'product_id' => $productId])->value('quantity');
    }

    private function createAdmin(int $adminRoleId = 1, array $moduleAccess = []): Admin
    {
        DB::table('admin_roles')->insert(['id' => $adminRoleId, 'name' => 'Role', 'module_access' => json_encode($moduleAccess), 'status' => 1]);
        return Admin::forceCreate(['name' => 'Admin', 'email' => 'admin@gmail.com', 'admin_role_id' => $adminRoleId, 'status' => 1]);
    }
}
