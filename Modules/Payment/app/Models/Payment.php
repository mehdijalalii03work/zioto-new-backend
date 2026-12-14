<?php

namespace Modules\Payment\Models;

use App\Models\User;
use App\Support\HasTenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Order\Models\Order;

class Payment extends Model
{
    use HasFactory, HasTenantScope, SoftDeletes;

    public const AWAITING_VERIFICATION = 'awaiting_verify';

    public const EXPIRED = 'expired';

    protected $hidden = ['merchant_attempt_id'];

    protected $fillable = [
        'user_id',
        'order_id',
        'platform',
        'transaction_id',
        'merchant_attempt_id',
        'amount',
        'payment_method',
        'status',
        'gateway',
        'gateway_response',
        'description',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:0',
            'gateway_response' => 'array',
            'paid_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
