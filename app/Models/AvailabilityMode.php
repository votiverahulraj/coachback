<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AvailabilityMode extends Model
{
    protected $fillable = [
    'availablity_mode',
    'package_id'
    ];

public function specificDates()
{
    return $this->hasMany(SpecificDate::class, 'availablity_id', 'id');
}
public function dateRange()
{
    return $this->hasMany(DateRange::class, 'availability_id', 'id');
}
}
