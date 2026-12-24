<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RepairEstimateEvent extends Model
{
    protected $guarded = [];
    protected $casts = ['details' => 'array'];

    public function actor()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
