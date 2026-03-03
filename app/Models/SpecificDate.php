<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SpecificDate extends Model
{
    protected $fillable = [
        'package_id',
        'availablity_id',
        'session_dates',
        'time_slots',
        'max_participants'
    ];

}
