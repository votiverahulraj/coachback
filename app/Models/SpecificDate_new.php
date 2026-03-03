<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SpecificDate extends Model
{
    protected $fillable = [
        'availablity_id',
        'session_dates',
        'time_slots',
        'max_participants'
    ];
    protected $casts = [
        'session_dates' => 'array',
    ];
}
