<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DateRange extends Model
{
    protected $fillable = [
        'availability_id',
        'start_date',
        'end_date',
        'weekday',
        'booking_notice',
    ];
}
