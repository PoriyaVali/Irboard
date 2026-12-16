<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One change to an account's loyalty points: earned on a paid order, spent on a reward, or set by an admin. */
class LoyaltyLog extends Model
{
    protected $table = 'v2_loyalty_log';
    protected $guarded = ['id'];
    public $timestamps = false;
    protected $casts = [
        'user_id' => 'integer',
        'points' => 'integer',
        'balance' => 'integer',
        'order_id' => 'integer',
        'created_at' => 'integer',
    ];
}
