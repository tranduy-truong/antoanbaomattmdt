<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\Promotion;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class Promotions
{
    public function rules(bool $lock = false): Collection
    {
        if (!once(fn () => Schema::hasTable('promotions'))) {
            return collect();
        }
        $now = now();
        $query = Promotion::where('enabled', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get()->reverse()->values();
    }

    public function offers(Collection $rules, Product $product): array
    {
        $rules = $rules->where('product_id', $product->id);
        $discount = $rules->firstWhere('type', 'percent');
        $gift = $rules->firstWhere('type', 'gift');
        $price = (float) $product->price;

        return [
            'salePrice' => $discount ? $this->salePrice($price, $discount->percent) : null,
            'salePercent' => $discount?->percent,
            'offerDescription' => $gift ? "MUA {$gift->buy_quantity} TẶNG {$gift->gift_quantity}" : null,
            'giftProductId' => $gift ? (string) $gift->gift_product_id : null,
            'giftBuyQuantity' => $gift?->buy_quantity,
            'giftQuantity' => $gift?->gift_quantity,
            'giftMax' => $gift?->max_gifts,
        ];
    }

    public function quote(Collection $quantities, ?string $code, bool $lock = false): array
    {
        $rules = $this->rules($lock);
        $eligible = $rules->whereIn('product_id', $quantities->keys());
        $ids = $quantities->keys()->merge($eligible->where('type', 'gift')->pluck('gift_product_id'))->unique();
        $query = Product::whereIn('id', $ids)->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }
        $products = $query->get()->keyBy('id');
        $rows = [];
        $subtotal = 0;
        $balance = [];
        $unavailableGifts = false;

        foreach ($quantities as $id => $quantity) {
            $product = $products->get($id);
            if (!$product || $product->status !== 'in_stock' || $quantity > $product->stock) {
                throw ValidationException::withMessages(['items' => 'Có sản phẩm không còn đủ hàng. Hãy kiểm tra giỏ hàng.']);
            }
            $oldPrice = (float) $product->price;
            $price = $this->offers($eligible, $product)['salePrice'] ?? $oldPrice;
            $rows[] = $this->row($product, $quantity, $price, $oldPrice, false);
            $subtotal += $price * $quantity;
            $balance[$id] = $product->stock - $quantity;
        }

        foreach ($quantities as $id => $quantity) {
            $rule = $eligible->where('product_id', $id)->firstWhere('type', 'gift');
            if (!$rule || $quantity < $rule->buy_quantity) {
                continue;
            }
            $gift = $products->get($rule->gift_product_id);
            $wanted = intdiv($quantity, $rule->buy_quantity) * $rule->gift_quantity;
            if ($rule->max_gifts !== null) {
                $wanted = min($wanted, $rule->max_gifts);
            }
            $stock = $gift && $gift->status === 'in_stock'
                ? ($balance[$gift->id] ?? $gift->stock) : 0;
            $granted = intdiv(min($wanted, $stock), $rule->gift_quantity) * $rule->gift_quantity;
            $unavailableGifts = $unavailableGifts || $granted < $wanted;
            if ($granted > 0) {
                $rows[] = $this->row($gift, $granted, 0, (float) $gift->price, true);
                $balance[$gift->id] = $stock - $granted;
            }
        }

        $subtotal = round($subtotal, 2);
        $voucher = null;
        $discount = 0;
        $code = strtoupper(trim((string) $code));
        if ($code !== '') {
            $voucher = $rules->where('type', 'voucher')->firstWhere('code', $code);
            if (!$voucher || $voucher->usage_limit !== null && $voucher->used >= $voucher->usage_limit) {
                throw ValidationException::withMessages(['coupon_code' => 'Mã giảm giá không còn khả dụng.']);
            }
            if ($subtotal < $voucher->min_total) {
                throw ValidationException::withMessages(['coupon_code' =>
                    'Mã áp dụng cho tiền hàng từ ' . number_format($voucher->min_total, 0, ',', '.') . ' ₫.']);
            }
            $discount = min(max(0, floor($subtotal - 1)), floor($subtotal * $voucher->percent / 100),
                $voucher->max_discount ?? PHP_INT_MAX);
            if ($discount == 0) {
                throw ValidationException::withMessages(['coupon_code' => 'Mã không giảm thêm cho đơn này.']);
            }
        }

        $total = round($subtotal - $discount, 2);
        $signature = hash('sha256', json_encode([
            collect($rows)->sortBy(fn ($row) => [$row['productId'], $row['gift'], $row['quantity']])->values()
                ->map(fn ($row) => [$row['productId'], $row['quantity'], $row['price'], $row['gift']])->all(),
            $total, $voucher?->code, $discount,
        ], JSON_THROW_ON_ERROR));
        return compact('rows', 'subtotal', 'total', 'discount', 'signature', 'unavailableGifts') + [
            'code' => $voucher?->code,
            'voucherId' => $voucher?->id,
        ];
    }

    public function record(Order $order, array $quote): void
    {
        $migrated = once(fn () => Schema::hasColumn('orders', 'discount_code'));
        if ($migrated) {
            $order->discount_code = $quote['code'];
            $order->discount_amount = $quote['discount'];
            $order->save();
        }
        // Store paid and gifted quantities as separate order lines.
        foreach ($quote['rows'] as $row) {
            $item = $order->orderItems()->make([
                'product_id' => $row['productId'], 'quantity' => $row['quantity'], 'price' => $row['price'],
            ]);
            if ($migrated) {
                $item->is_gift = $row['gift'];
                $item->original_price = $row['oldPrice'] > $row['price'] ? $row['oldPrice'] : null;
            }
            $item->save();
            Product::whereKey($row['productId'])->decrement('stock', $row['quantity']);
        }
        if ($quote['voucherId']) {
            Promotion::whereKey($quote['voucherId'])->increment('used');
        }
    }

    private function row(Product $product, int $quantity, float $price, float $oldPrice, bool $gift): array
    {
        return [
            'productId' => (string) $product->id, 'name' => $product->name,
            'quantity' => $quantity, 'price' => $price, 'oldPrice' => $oldPrice, 'gift' => $gift,
        ];
    }

    private function salePrice(float $price, int $percent): float
    {
        return min($price, max(1, floor($price * (100 - $percent) / 100)));
    }
}
