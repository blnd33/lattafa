<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Part of a delegate's money the shop received before the rest — see the create_delegate_payments migration. */
class DelegatePayment extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount_iqd' => 'integer', 'amount_usd' => 'float', 'rate' => 'integer', 'value_iqd' => 'integer', 'covered_iqd' => 'integer',
            'received_at' => 'integer', 'settled_at' => 'integer',
        ];
    }

    /** Part payments of one delegate (or several) not settled by a "Receive all" yet. */
    public static function open(array $userIds)
    {
        return static::whereIn('user_id', $userIds)->whereNull('settled_at');
    }
}
