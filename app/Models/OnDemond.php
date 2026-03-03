<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OnDemond extends Model
{
    protected $fillable = [
        'availability_id',
		'package_id',
        'response_time',
        'instructions_clients'
    ];
}
