<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Sale extends Model
{
    public const STATUSES = [
        'pending',
        'awaiting_shipment',
        'shipped',
        'completed',
        'cancelled',
        'returned',
    ];

    public const VALID_SOLD_STATUSES = ['awaiting_shipment', 'shipped', 'completed'];

    public const MAX_DATABASE_UNSIGNED_INTEGER = 4_294_967_295;

    public const MIN_DATABASE_SIGNED_INTEGER = -2_147_483_648;

    public const MAX_DATABASE_SIGNED_INTEGER = 2_147_483_647;

    public const VALID_SALES_STATUSES = ['pending', 'awaiting_shipment', 'shipped', 'completed'];

    public const STATUS_LABELS = [
        'pending' => '処理待ち',
        'awaiting_shipment' => '発送待ち',
        'shipped' => '発送済み',
        'completed' => '取引完了',
        'cancelled' => '取消済み',
        'returned' => '返品・返金済み',
    ];

    public static function statusLabel(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? $status;
    }

    protected $fillable = [
        'user_id',
        'product_id',
        'listing_id',
        'marketplace_id',
        'internal_sku_snapshot',
        'product_name_snapshot',
        'quantity',
        'sold_price',
        'sold_at',
        'status',
        'cost_basis',
        'sales_fee',
        'sales_fee_rate',
        'shipping_fee',
        'purchase_shipping_cost',
        'packing_cost',
        'repair_cost',
        'cleaning_cost',
        'other_expense',
        'net_profit',
        'shipped_at',
        'completed_at',
        'cancelled_from_pending',
        'cancelled_at',
        'cancellation_reason',
        'returned_at',
        'return_reason',
        'refund_amount',
        'return_shipping_fee',
        'restocked_quantity',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'sold_price' => 'integer',
            'sold_at' => 'datetime',
            'cost_basis' => 'integer',
            'sales_fee' => 'integer',
            'sales_fee_rate' => 'decimal:2',
            'shipping_fee' => 'integer',
            'purchase_shipping_cost' => 'integer',
            'packing_cost' => 'integer',
            'repair_cost' => 'integer',
            'cleaning_cost' => 'integer',
            'other_expense' => 'integer',
            'net_profit' => 'integer',
            'shipped_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_from_pending' => 'boolean',
            'cancelled_at' => 'datetime',
            'returned_at' => 'datetime',
            'refund_amount' => 'integer',
            'return_shipping_fee' => 'integer',
            'restocked_quantity' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    public function returnAdjustment(): HasOne
    {
        return $this->hasOne(SaleReturnAdjustment::class);
    }

    public function marketplace(): BelongsTo
    {
        return $this->belongsTo(Marketplace::class);
    }
}
