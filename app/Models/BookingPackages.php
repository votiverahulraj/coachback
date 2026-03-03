<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BookingPackages extends Model
{
    protected $table = 'booking_packages';

    public function coach()
    {
        return $this->belongsTo(User::class, 'coach_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function coachPackage()
    {
        return $this->belongsTo(UserServicePackage::class, 'package_id');
    }

    public function reviewByUser()
    {
        return $this->hasOne(Review::class, 'coach_id', 'coach_id')
            ->where('is_deleted', 0)
            ->where('status', 1);
    }

    public function reviewByPackageId()
    {
        return $this->hasOne(Review::class, 'package_id', 'package_id')
            ->where('is_deleted', 0)
            ->where('status', 1);
    }
	public function availability(){
        return $this->belongsTo(AvailabilityMode::class, 'availability_id');
    }
}
