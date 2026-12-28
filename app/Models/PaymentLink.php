<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentLink extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['link'];

    public const LABELS = [
        'issuing' => 'در انتظار پاسخ صدور',
        'active' => 'در انتظار پرداخت',
        'pending' => 'در انتظار استعلام',
        'paid' => 'پرداخت تأیید شد',
        'expired' => 'منقضی و پرداخت نشده',
        'late' => 'پرداخت دیرهنگام؛ تحویل متوقف است',
        'refund' => 'در انتظار بازگشت وجه',
        'refunded' => 'وجه برگشت داده شد',
        'approved' => 'تحویل تأیید شد',
    ];

    public function testUrl(): ?string
    {
        if (! $this->is_test || ! $this->link || $this->expires_at->isPast()) {
            return null;
        }
        if (str_starts_with($this->link, 'https://')) {
            return $this->link;
        }
        $prefix = config('payment.links.prefix');

        return $prefix && str_starts_with($prefix, 'https://') && filter_var($prefix, FILTER_VALIDATE_URL) ? $prefix.$this->link : null;
    }

    protected function casts(): array
    {
        return ['is_test' => 'boolean', 'amount' => 'integer', 'link' => 'encrypted', 'expires_at' => 'immutable_datetime', 'paid_at' => 'immutable_datetime', 'sent_at' => 'immutable_datetime'];
    }
}
