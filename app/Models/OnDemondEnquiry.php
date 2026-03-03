<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OnDemondEnquiry extends Model
{
    protected $fillable = [
    'user_id',
    'package_id',
    'user_name',
    'coach_name',
    'user_email',
    'prefered_dt'
    ];
}
