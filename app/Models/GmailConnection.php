<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GmailConnection extends Model
{
    protected $fillable = ['email', 'refresh_token', 'history_id', 'watch_expires_at', 'last_synced_at', 'last_error'];

    protected $hidden = ['refresh_token'];

    protected function casts(): array
    {
        return [
            'refresh_token' => 'encrypted',
            'last_synced_at' => 'datetime',
            'watch_expires_at' => 'datetime',
        ];
    }
}
