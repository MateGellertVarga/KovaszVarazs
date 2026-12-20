<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CustomerAlias extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'customer_id',
        'alias',
        'alias_key',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
}
