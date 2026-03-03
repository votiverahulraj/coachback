<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DateRange extends Model
{
    protected $fillable = [
        'availability_id',
        'package_id',
        'start_date',
        'end_date',
        'weekday',
        'booking_notice',
    ];
    public function weeklyAvailability(){
        return $this->hasMany(WeeklyAvailability::class, 'date_range_id');
    }
}
