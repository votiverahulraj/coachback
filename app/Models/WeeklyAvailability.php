<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WeeklyAvailability extends Model
{
    protected $fillable = [
        'date_range_id',
        'days',
        'start_time',
        'end_time',
        'time_slots'
    ];
    protected $casts = [
        'duration'=> 'integer'
        ];
}
