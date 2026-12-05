<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Promotion extends Model
{
    protected $fillable = [
        'name', 'type', 'enabled', 'product_id', 'gift_product_id', 'buy_quantity', 'gift_quantity',
        'max_gifts', 'percent', 'code', 'min_total', 'max_discount', 'usage_limit', 'starts_at', 'ends_at',
    ];

    protected $casts = ['enabled' => 'boolean', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function giftProduct()
    {
        return $this->belongsTo(Product::class);
    }
}
