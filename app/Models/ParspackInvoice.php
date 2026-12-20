<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ParspackInvoice extends Model
{
    protected $fillable = [
        'invoice_number', 'gmail_message_id', 'subject', 'service_name', 'amount_toman', 'status', 'issued_at', 'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_toman' => 'integer',
            'issued_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }
}
