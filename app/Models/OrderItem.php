<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    protected $fillable = [
        'order_id', 'product_id', 'product_variant_id', 'product_name', 'variant_label', 'sku',
        'image', 'price', 'quantity', 'line_total', 'is_backorder', 'backorder_status', 'expected_at', 'backorder_note',
    ];

    /** Lifecycle of a pre-ordered (backorder) line until the goods are on hand. */
    public const BACKORDER_STATUSES = ['awaiting', 'ordered', 'in_transit', 'arrived'];

    public const BACKORDER_LABELS = [
        'awaiting' => 'Нийлүүлэгчээс хүлээгдэж буй',
        'ordered' => 'Нийлүүлэгчид захиалсан',
        'in_transit' => 'Тээвэрлэгдэж буй',
        'arrived' => 'Ирсэн, бэлэн',
    ];

    protected $casts = [
        'price' => 'float',
        'line_total' => 'float',
        'is_backorder' => 'boolean',
        'expected_at' => 'date:Y-m-d',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}
