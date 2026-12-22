<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SaleReturnAdjustment extends Model
{
    public const DISPOSITION_RESALEABLE = 'resalable';

    public const DISPOSITION_UNRECOVERABLE = 'unrecoverable';

    public const DISPOSITION_BUYER_KEPT = 'buyer_kept';

    public const DISPOSITION_PENDING = 'pending';

    public const CONFIRMED_DISPOSITIONS = [
        self::DISPOSITION_RESALEABLE,
        self::DISPOSITION_UNRECOVERABLE,
        self::DISPOSITION_BUYER_KEPT,
    ];

    protected $fillable = [
        'sale_id',
        'actual_return_shipping_fee',
        'sales_fee_refund_amount',
        'shipping_fee_refund_amount',
        'other_expense_refund_amount',
        'item_disposition',
        'profit_amount',
        'confirmed_at',
    ];

    protected function casts(): array
    {
        return [
            'actual_return_shipping_fee' => 'integer',
            'sales_fee_refund_amount' => 'integer',
            'shipping_fee_refund_amount' => 'integer',
            'other_expense_refund_amount' => 'integer',
            'profit_amount' => 'integer',
            'confirmed_at' => 'datetime',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null
            && $this->profit_amount !== null
            && in_array($this->item_disposition, self::CONFIRMED_DISPOSITIONS, true)
            && $this->actual_return_shipping_fee !== null
            && $this->sales_fee_refund_amount !== null
            && $this->shipping_fee_refund_amount !== null
            && $this->other_expense_refund_amount !== null;
    }
}
