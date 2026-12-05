<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('type', 16);
            $table->boolean('enabled')->default(false);
            $table->foreignId('product_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('gift_product_id')->nullable()->constrained('products')->cascadeOnDelete();
            $table->unsignedInteger('buy_quantity')->nullable();
            $table->unsignedInteger('gift_quantity')->nullable();
            $table->unsignedInteger('max_gifts')->nullable();
            $table->unsignedTinyInteger('percent')->nullable();
            $table->string('code', 32)->nullable()->unique();
            $table->unsignedBigInteger('min_total')->nullable();
            $table->unsignedBigInteger('max_discount')->nullable();
            $table->unsignedInteger('usage_limit')->nullable();
            $table->unsignedInteger('used')->default(0);
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->timestamps();
            $table->index(['enabled', 'type']);
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->string('discount_code', 32)->nullable();
            $table->decimal('discount_amount', 12, 2)->default(0);
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->boolean('is_gift')->default(false);
            $table->decimal('original_price', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn(['is_gift', 'original_price']));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['discount_code', 'discount_amount']));
        Schema::dropIfExists('promotions');
    }
};
