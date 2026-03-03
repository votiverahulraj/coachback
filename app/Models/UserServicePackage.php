<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserServicePackage extends Model
{
    protected $fillable = [
        'coach_id',
        'availability_id',
        'title',
        'package_status',
        'short_description',
        'coaching_category',
        'description',
        'focus',
        // 'coaching_type',
        'delivery_mode',
        'session_count',
        'session_duration',
        'session_format',
        'session_validity',
        'age_group',
        'price',
        'currency',
        'booking_slot',
        'booking_window',
        'cancellation_policy',
        'rescheduling_policy',
        'media_file',
        'status',
        'media_url',
        'media_original_name',
        'price_model',
        'booking_slots',
        'booking_availability',
        'booking_availability_start',
        'booking_availability_end',
        'delivery_mode_detail',
        'communication_channel',
        'booking_window_start',
        'booking_window_end',
        'booking_time',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'coach_id', 'id');
    }

public function availability()
{
    return $this->belongsTo(AvailabilityMode::class, 'availability_id');
}

    public function deliveryMode()
    {
        return $this->belongsTo(DeliveryMode::class, 'delivery_mode');
    }

    public function sessionFormat()
    {
        return $this->belongsTo(master_session_format::class, 'session_format');
    }

    public function priceModel()
    {
        return $this->belongsTo(master_price_model::class, 'price_model');
    }

    //public function ageGroup()
    //{
    //    return $this->belongsTo(AgeGroup::class, 'age_group');
    //}
	
	public function ageGroup()
	{
    	return $this->belongsTo(AgeGroup::class, 'age_group_id')
                ->withDefault();
	}

    public function coachingCategory()
    {
        return $this->belongsTo(CoachingCat::class, 'coaching_category');
    }
    public function pcancellation_policy(): BelongsTo
    {
        return $this->belongsTo(master_cancellation_policy::class, 'cancellation_policy', 'id');
    }

    public function specificDates()
{
    return $this->hasMany(SpecificDate::class, 'package_id');
}

    public function dateRange(){
        return $this->hasMany(DateRange::class,'package_id');
    }
	public function onDemond(){
        return $this->hasMany(OnDemond::class,'package_id');
    }

    public function services()
    {
        return $this->belongsToMany(Service::class, 'user_services', 'user_id', 'service_id');
    }
	    protected $casts = [
        'age_group'=> 'array',
        'age_group_id' => 'integer'
    ];
}
