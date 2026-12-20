<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'name',
        'user_id',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function aliases()
    {
        return $this->hasMany(CustomerAlias::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Megjelenített név: regisztrált usernél mindig a user aktuális neve.
     */
    public function getDisplayNameAttribute(): string
    {
        return $this->user?->name ?? $this->name;
    }
}
