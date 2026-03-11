<?php

namespace App\Http\Controllers\Api;

use App\Models\UserServicePackage;
use App\Models\BookingPackages;
use App\Models\User;
use App\Models\Transaction;
use App\Http\Controllers\Controller;
use Exception;
use App\Models\master_cancellation_policy;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use App\Services\CoachMatchingService;
use Illuminate\Support\Facades\Log;
use App\Models\AvailabilityMode;
use App\Models\DateRange;
use App\Models\OnDemond;
use App\Models\OnDemondEnquiry;
use App\Models\SpecificDate;
use App\Models\UserDateRange;
use App\Models\UserSpecificDate;
use App\Models\WeeklyAvailability;
use Illuminate\Support\Facades\DB;


class ServicePackages extends Controller
{

    public function getAllCoachServicePackage()
    {
        $coach = Auth::user(); //  JWT Authenticated User
        $UserServicePackage = UserServicePackage::with([
            'deliveryMode:id,mode_name',
            'sessionFormat:id,name,description',
            'priceModel:id,name,description',
        ])->where('is_deleted', 0)->where('coach_id', $coach->id)->orderby('created_at', 'desc')->get();

        if ($UserServicePackage->isEmpty()) {
            return response()->json(['message' => 'No service package found'], 404);
        }

        // Append media_url if media exists
        $UserServicePackage->transform(function ($package) {
            if ($package->media_file) {
                $package->media_file = url('public/uploads/service_packages/' . $package->media_file);
            } else {
                $package->media_file = null;
            }
            return $package;
        });

        return response()->json([
            'success' => true,
            'message' => 'All services package',
            'data' => $UserServicePackage,
        ], 200);
    }


    public function getUserServicePackage(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'coach_id'  => 'required|integer',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => false,
                'message' => 'Validation failed',
                'errors'  => $validator->errors()
            ], 422);
        }

        $coachId = $request->input('coach_id');
        // $UserServicePackage = UserServicePackage::with('user') // 👈 this loads the related user
        $UserServicePackage = UserServicePackage::with(['user' => function ($q) {
            $q->select([
                'id',
                'first_name',
                'last_name',
                'display_name',
                'email',
                'contact_number',
                'profile_image',
                'gender',
                'short_bio',
                'exp_and_achievement',
                'professional_title',
                'company_name',
                'professional_profile',
                'country_id',
                'state_id',
                'city_id',
                'user_type',
                'is_paid',
                'user_timezone',
                'user_status',
                'is_deleted',
                'is_corporate'
            ]);
        }])
            ->where('id', $id)
            ->where('coach_id', $coachId)
            ->where('package_status', 1)
            ->first();

        if (!$UserServicePackage) {
            return response()->json([
                'status'  => false,
                'message' => 'User service package not found'
            ], 404);
        }

        return response()->json([
            'status'  => true,
            'message' => 'User service package found',
            'data'    => $UserServicePackage
        ], 200);
    }

        public function addServicePackage(Request $request)
    {
        $coach = Auth::user(); // JWT Authenticated User
        if (!$coach) {
            return response()->json([
                'status' => false,
                'message' => 'User not authenticated.',
            ], 401);
        }
        DB::beginTransaction();
        try {
            // Handle media file upload
            $mediaFile = null;
            $originalFilename = null;
            $media_url = null;

            if ($request->hasFile('media_file')) {
                $file = $request->file('media_file');
                $originalFilename = $file->getClientOriginalName();
                $mediaFile = time() . '_' . $originalFilename;

                // Delete old file if exists
                if ($request->media_file_name) {
                    $oldPath = public_path('uploads/service_packages/' . $request->media_file_name);
                    if (file_exists($oldPath)) {
                        unlink($oldPath);
                    }
                }

                // Move new file
                $file->move(public_path('uploads/service_packages'), $mediaFile);
                $media_url = url('/uploads/service_packages/' . $mediaFile);
            }

            // STEP 1: Create package WITHOUT availability_id
            $data = [
                'coach_id' => $coach->id,
                'title' => $request->title,
                'short_description' => $request->short_description,
                'coaching_category' => $request->coaching_category,
                'description' => $request->description,
                'focus' => $request->focus,
                'booking_availability_start' => $request->booking_availability_start,
                'booking_availability_end' => $request->booking_availability_end,
                'session_duration' => $request->session_duration,
                'delivery_mode' => $request->delivery_mode,
                'delivery_mode_detail' => $request->delivery_mode_detail,
                'session_format' => $request->session_format,
                'session_count' => $request->session_count,
                'session_validity' => $request->session_validity,
                'package_status' => $request->package_status,
                'age_group' => $request->age_group,
                'price' => $request->price,
                'price_model' => $request->price_model,
                'currency' => $request->currency,
                'booking_slots' => $request->booking_slots,
                'booking_window' => $request->booking_window,
                'cancellation_policy' => $request->cancellation_policy,
                'rescheduling_policy' => $request->rescheduling_policy,
                'communication_channel' => $request->communication_channel,
                'booking_window_start' => $request->booking_window_start,
                'booking_window_end' => $request->booking_window_end,
                'booking_time' => $request->booking_time,
                'media_file' => $mediaFile,
                'media_url' => $media_url,
                'media_original_name' => $originalFilename,
            ];

            $package = UserServicePackage::create($data);

            // STEP 2: Assign package to specific dates (future sessions only)
            $today = now()->toDateString();
            if ((int)$request->availabilityid === 31) {
                $sessionDates = json_decode($request->session_dates, true);

                if (!empty($sessionDates) && is_array($sessionDates)) {

                    foreach ($sessionDates as $date => $data) {

                        SpecificDate::create([
                            'availablity_id'   => 31,
                            'package_id'       => $package->id,
                            'session_dates'    => $date,
                            'time_slots'       => json_encode($data['times']),
                            'max_participants' => $data['max_participants'] ?? null
                        ]);
                    }

                } else {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Session Dates value not Exists'
                    ]);
                }

                $availabilityId = SpecificDate::where('package_id', $package->id)
                    ->whereDate('session_dates', '>=', $today)
                    ->pluck('availablity_id')
                    ->first();

                UserServicePackage::where('id', $package->id)->update([
                    'availability_id' => $request->availabilityid
                ]);

                $daterange = DateRange::where('package_id', $package->id)->first();
                if ($daterange) {
                    WeeklyAvailability::where('date_range_id', $daterange->id)->delete();
                    $daterange->delete();
                }
                OnDemond::where('package_id', $package->id)->delete();
            }
            if ((int)$request->availabilityid === 32) {


                if (!empty($request->date_range_id)) {

                    $dateRange = DateRange::where('id', $request->date_range_id)
                        ->where('package_id', $package->id)
                        ->first();

                    if ($dateRange) {
                        $dateRange->update([
                            'start_date'     => $request->start_date,
                            'end_date'       => $request->end_date,
                            'booking_notice' => $request->booking_notice,
                        ]);
                    } else {
                        $dateRange = DateRange::create([
                            'availability_id' => 32,
                            'package_id'      => $package->id,
                            'start_date'      => $request->start_date,
                            'end_date'        => $request->end_date,
                            'booking_notice'  => $request->booking_notice,
                        ]);
                    }
                } else {

                    $dateRange = DateRange::create([
                        'availability_id' => 32,
                        'package_id'      => $package->id,
                        'start_date'      => $request->start_date,
                        'end_date'        => $request->end_date,
                        'booking_notice'  => $request->booking_notice,
                    ]);
                }


                $requestDays = $request->weekday;

                if (is_string($requestDays)) {
                    $requestDays = json_decode($requestDays, true);
                }

                if (!is_array($requestDays) || empty($requestDays)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Weekday must be valid JSON object',
                    ], 422);
                }
				
                $duration = (int) $request->session_duration_minutes;

                if ($duration <= 0) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Invalid session duration',
                    ], 422);
                }

                $incomingDays = [];

                foreach ($requestDays as $day => $timeRange) {

                    if (!is_array($timeRange) || count($timeRange) !== 2) {
                        continue;
                    }

                    $day = strtolower($day);
                    $incomingDays[] = $day;

                    $startTime = Carbon::parse($timeRange[0]);
                    $endTime   = Carbon::parse($timeRange[1]);

                    if ($startTime->gte($endTime)) {
                        continue;
                    }

                    // Generate time slots
                    $timeSlots = [];
                    $slotTime  = clone $startTime;

                    while ($slotTime->lt($endTime)) {
                        $timeSlots[] = $slotTime->format('H:i');
                        $slotTime->addMinutes($duration);
                    }

                    WeeklyAvailability::updateOrCreate(
                        [
                            'date_range_id' => $dateRange->id,
                            'days'          => $day,
                        ],
                        [
                            'start_time' => $startTime->format('H:i'),
                            'end_time'   => $endTime->format('H:i'),
                            'time_slots' => json_encode($timeSlots),
                        ]
                    );
                }


                WeeklyAvailability::where('date_range_id', $dateRange->id)
                    ->whereNotIn('days', $incomingDays)
                    ->delete();


                SpecificDate::where('package_id', $package->id)->delete();
                OnDemond::where('package_id', $package->id)->delete();

                $package->update([
                    'availability_id' => 32
                ]);
            }

            if((int)$request->availabilityid === 33){
                OnDemond::create([
                    'availability_id'=> 33,
                    'package_id'=>$package->id,
                    'response_time'=>$request->response_time,
                    'instructions_clients'=>$request->instructions_clients
                ]);
                OnDemond::where('package_id', $package->id)
                    ->pluck('availability_id')
                    ->first();

                UserServicePackage::where('id', $package->id)->update([
                    'availability_id' => $request->availabilityid
                ]);
                $daterange = DateRange::where('package_id', $package->id)->first();
                if ($daterange) {
                    WeeklyAvailability::where('date_range_id', $daterange->id)->delete();
                    $daterange->delete();
                }
                SpecificDate::where('package_id', $package->id)->delete();
            }
			$daterange = $package->dateRange->first();
            // STEP 3: Update package with the availability_id from specific dates
            // (Get the first matching availability_id that has a future session assigned to this package)
            DB::commit();
            Log::info('Service package CREATED', [
                'package_id' => $package->id,
                'coach_id' => $coach->id,
            ]);

            // Dispatch embedding job
            dispatch(function () use ($coach) {
                Log::info('Embedding dispatch from addServicePackage', [
                    'coach_id' => $coach->id,
                ]);

                app(CoachMatchingService::class)->updateCoachEmbedding($coach);
            });

            return response()->json([
                'status' => true,
                'message' => 'Service package added successfully',
                'data' => $package,
				'Specific date' => $package->specificDates,
                'Date Range'=>$daterange->weeklyAvailability??[]
            ]);
        } catch (Exception $e) {
            DB::rollBack();

            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function getServicePackageByIDForUpdate(Request $request)
    {
        try {
            $coach = Auth::user(); // JWT Authenticated User

            if (!$coach) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated.',
                ], 401);
            }

            // 2️⃣ Validate request data
            $validated = $request->validate([
                'package_id' => 'required|integer|exists:user_service_packages,id',
            ]);


            // Validate package ID
			$package = UserServicePackage::with([
                'specificDates',
                'dateRange.weeklyAvailability',
				'onDemond'
            ])
            ->where('id', $validated['package_id'])
            ->where('coach_id', $coach->id)
            ->first();

            if (!$package) {
                return response()->json([
                    'status' => false,
                    'message' => 'Service package not found of this coach',
                ], 404);
            }
			
			if($package->availability->id == 31){
                $mode = "Specific Date";
            }elseif($package->availability->id == 32){
                $mode = "Date Range";
            }else{
                $mode = "On Demond";
            }

            if (!empty($package->media_file)) {
                $package->media_file = url('public/uploads/service_packages/' . $package->media_file);
            }

            return response()->json([
                'status' => true,
                'message' => 'Service package retrieved successfully.',
                'data' => $package,
				'package_status' => $mode
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Something went wrong.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

	    public function updateServicePackage(Request $request)
    {
        DB::beginTransaction();

        try {

            $coach = Auth::user();

            if (!$coach) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated.',
                ], 401);
            }

            $validated = $request->validate([
                'package_id'     => 'required|integer|exists:user_service_packages,id',
                'availabilityid' => 'required|integer|in:31,32,33',
            ]);

            $package = UserServicePackage::where('id', $validated['package_id'])
                ->where('coach_id', $coach->id)
                ->first();

            if (!$package) {
                return response()->json([
                    'status' => false,
                    'message' => 'Service package not found of this coach',
                ], 404);
            }

            $oldAvailability = (int) $package->availability_id;
            $newAvailability = (int) $validated['availabilityid'];

            /*
        |--------------------------------------------------------------------------
        | SWITCH CLEANUP LOGIC
        |--------------------------------------------------------------------------
        */

            if ($oldAvailability !== $newAvailability) {

                if ($oldAvailability == 31) {
                    SpecificDate::where('package_id', $package->id)->delete();
                }

                if ($oldAvailability == 32) {
                    $daterange = DateRange::where('package_id', $package->id)->first();
                    if ($daterange) {
                        WeeklyAvailability::where('date_range_id', $daterange->id)->delete();
                        $daterange->delete();
                    }
                }

                if ($oldAvailability == 33) {
                    OnDemond::where('package_id', $package->id)->delete();
                }
            }

            /*
        |--------------------------------------------------------------------------
        | UPDATE PACKAGE BASIC FIELDS
        |--------------------------------------------------------------------------
        */

            $package->update($request->only([
                'title',
                'short_description',
                'coaching_category',
                'description',
                'focus',
                'booking_availability_start',
                'booking_availability_end',
                'session_duration',
                'delivery_mode',
                'delivery_mode_detail',
                'session_format',
                'session_count',
                'session_validity',
                'package_status',
                'age_group',
                'price',
                'price_model',
                'booking_availability',
                'currency',
                'booking_slots',
                'booking_window',
                'cancellation_policy',
                'rescheduling_policy',
                'communication_channel',
                'booking_window_start',
                'booking_window_end',
                'booking_time',
            ]));

            /*
        |--------------------------------------------------------------------------
        | SPECIFIC DATE MODE (31)
        |--------------------------------------------------------------------------
        */

            if ($newAvailability === 31) {

                // Decode request session_dates
                $sessionData = $request->session_dates;

                if (is_string($sessionData)) {
                    $sessionData = json_decode($sessionData, true);
                }

                if (!is_array($sessionData)) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Invalid session_dates format'
                    ], 422);
                }

                // Get existing dates from DB
                $existingDates = SpecificDate::where('package_id', $package->id)
                    ->pluck('session_dates')
                    ->toArray();

                $incomingDates = array_keys($sessionData);

                /*
                |--------------------------------------------------------------------------
                | DELETE REMOVED DATES
                |--------------------------------------------------------------------------
                */

                SpecificDate::where('package_id', $package->id)
                    ->whereNotIn('session_dates', $incomingDates)
                    ->delete();

                /*
                |--------------------------------------------------------------------------
                | INSERT OR UPDATE MATCHING DATES
                |--------------------------------------------------------------------------
                */
                    
                 $sessionDates = json_decode($request->session_dates, true);

                if (!empty($sessionDates) && is_array($sessionDates)) {

                    foreach ($sessionDates as $date => $data) {

                        SpecificDate::updateOrCreate(
                            [
                                'package_id' => $package->id,
                                'session_dates' => $date
                            ],
                            [
                                'availablity_id'   => 31,
                                'time_slots'       => json_encode($data['times']),
                                'max_participants' => $data['max_participants'] ?? null
                            ]
                        );

                    }

                } else {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Session Dates value not Selected'
                    ]);
                }
            }

            /*
        |--------------------------------------------------------------------------
        | DATE RANGE MODE (32)
        |--------------------------------------------------------------------------
        */

            if ($newAvailability === 32) {

                $dateRange = DateRange::updateOrCreate(
                    [
                        'package_id' => $package->id
                    ],
                    [
                        'availability_id' => 32,
                        'start_date'      => $request->start_date,
                        'end_date'        => $request->end_date,
                        'booking_notice'  => $request->booking_notice,
                    ]
                );

                $requestDays = $request->weekday;

                if (is_string($requestDays)) {
                    $requestDays = json_decode($requestDays, true);
                }

                if (!is_array($requestDays) || empty($requestDays)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Weekday must be valid JSON object',
                    ], 422);
                }

                $duration = (int) $request->session_minutes;

                if ($duration <= 0) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Invalid session duration',
                    ], 422);
                }

                $incomingDays = [];

                foreach ($requestDays as $day => $timeRange) {

                    if (!is_array($timeRange) || count($timeRange) !== 2) {
                        continue;
                    }

                    $day = strtolower($day);
                    $incomingDays[] = $day;

                    $startTime = Carbon::parse($timeRange[0]);
                    $endTime   = Carbon::parse($timeRange[1]);

                    if ($startTime->gte($endTime)) {
                        continue;
                    }

                    $timeSlots = [];
                    $slotTime  = clone $startTime;

                    while ($slotTime->lt($endTime)) {
                        $timeSlots[] = $slotTime->format('H:i');
                        $slotTime->addMinutes($duration);
                    }

                    WeeklyAvailability::updateOrCreate(
                        [
                            'date_range_id' => $dateRange->id,
                            'days'          => $day,
                        ],
                        [
                            'start_time' => $startTime->format('H:i'),
                            'end_time'   => $endTime->format('H:i'),
                            'time_slots' => json_encode($timeSlots),
                        ]
                    );
                }

                WeeklyAvailability::where('date_range_id', $dateRange->id)
                    ->whereNotIn('days', $incomingDays)
                    ->delete();
            }

            if($newAvailability === 33){
                        OnDemond::updateOrCreate(
                            [
                                'package_id'    => $package->id,
                                'availability_id' => 33
                            ],
                            [
                                'response_time'       => $request->response_time,
                                'instructions_clients' => $request->instruction_client
                            ]
                        );
            }
            $package->update(['availability_id' => $request->availabilityid]);
			$daterange = $package->dateRange->first();	
            DB::commit();

            return response()->json([
                'status'  => true,
                'message' => 'Service package updated successfully.',
                'data'    => $package,
				'Specific date' => $package->specificDates,
                'Date Range'=>$daterange->weeklyAvailability??[]
            ]);
        } catch (\Exception $e) {

            DB::rollBack();

            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

 
    public function deletePackageRequest(Request $request)
    {
        try {
            $user = Auth::user();

            // 1️⃣ Check if user is authenticated
            if (!$user) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated.',
                ], 401);
            }

            // 2️⃣ Validate request data
            $validated = $request->validate([
                'package_id' => 'required|integer|exists:user_service_packages,id',
            ]);

            // 3️⃣ Find the package
            $package = UserServicePackage::where('id', $validated['package_id'])
                ->where('coach_id', $user->id) // ensure the package belongs to this user
                ->first();

            if (!$package) {
                return response()->json([
                    'status' => false,
                    'message' => 'Package not found or unauthorized to delete.',
                ], 404);
            }

            // 4️⃣ Delete the package
            $package->delete();

            // 5️⃣ Return success response
            return response()->json([
                'status' => true,
                'message' => 'Package deleted successfully.',
            ], 200);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Validation error.',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }


    public function getServicePackageById($coach_id, $package_id)
    {

        $UserServicePackage = UserServicePackage::with([
            'user:id,first_name,last_name,profile_image,detailed_bio',
            'ageGroup:id,age_range,group_name',
            'coachingCategory:id,category_name',
            'deliveryMode:id,mode_name',
            'sessionFormat:id,name,description',
            'priceModel:id,name,description',
        ])->where('id', $package_id)
            ->where('coach_id', $coach_id)
            ->where('package_status', 1)
            ->where('is_deleted', 0)
            ->get();

        // Append media_url if media exists
        $UserServicePackage->transform(function ($package) {
            if ($package->media_file) {
                $package->media_file = url('public/uploads/service_packages/' . $package->media_file);
            } else {
                $package->media_file = null;
            }
            //user profile_image
            if ($package->user->profile_image) {
                $package->user->profile_image = url('public/uploads/profile_image/' . $package->user->profile_image);
            } else {
                $package->user->profile_image = null;
            }
            return $package;
        });

        $UserServicePackage->transform(function ($package) {
            if ($package->cancellation_policy) {
                $policy = master_cancellation_policy::select('name')
                    ->find($package->cancellation_policy);

                $package->cancellation_policy = $policy ? $policy->name : null;
            } else {
                $package->cancellation_policy = null;
            }

            return $package;
        });



        return response()->json([
            'success' => true,
            'data'    => $UserServicePackage,
        ]);
    }

    public function date_time_avalibility(Request $request)
    {
        try {
            $userPackage = UserServicePackage::with('user', 'deliveryMode', 'priceModel', 'dateRange.weeklyAvailability', 'specificDates')
                ->where('id', $request->package_id)
                ->first();

            if (!$userPackage) {
                return response()->json([
                    'success' => false,
                    'message' => 'Package not found.',
                ], 404);
            }


            $cancellation_policy = master_cancellation_policy::select('name')
                ->find($userPackage->cancellation_policy);

            $data = [
                "coach_profile" => [
                    'package_id' => $userPackage->id,
                    'coach_id' => $userPackage->coach_id,
                    'first_name' => $userPackage->user->first_name,
                    'last_name' => $userPackage->user->last_name,
                    'package_title' => $userPackage->title,
                    'profile_image' => $userPackage->user->profile_image
                        ? url('public/uploads/profile_image/' . $userPackage->user->profile_image)
                        : '',
                    'session_title' => $userPackage->title,
                    'session_price' => $userPackage->price,
                    'booking_time' => $userPackage->booking_time,
                    'delivery_mode_detail' => $userPackage->delivery_mode_detail,
                    'delivery_mode' => $userPackage->deliveryMode->mode_name,
                    'price_model' => $userPackage->priceModel->name,
                    'currency' => $userPackage->currency,
                    'short_description' => $userPackage->short_description,
                    'session_duration' => $userPackage->session_duration,
                    'session_count' => $userPackage->session_count,
                    'cancellation_policy' => optional($cancellation_policy)->name ?? '',
                    'rescheduling_policy' => $userPackage->rescheduling_policy,
                    'availability' => $userPackage->dateRange ?? $userPackage->specificDates,
                ]
            ];

            return response()->json([
                'success' => true,
                'data'    => $data,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    //     public function date_time_avalibility(Request $request)
    // {
    //     try {
    //         //return "fas";

    //         // 2️⃣ Validate request data
    //         $validated = $request->validate([
    //             'package_id' => 'required|integer|exists:user_service_packages,id',
    //         ]);

    //         $userPackage = UserServicePackage::with('user', 'deliveryMode', 'priceModel', 'dateRange', 'specificDates')
    //             ->where('id', $request->package_id)
    //             ->first();

    //         if (!$userPackage) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Package not found.',
    //             ], 404);
    //         }


    //         $cancellation_policy = master_cancellation_policy::select('name')
    //             ->find($userPackage->cancellation_policy);


    //         $data = [
    //             "coach_profile" => [
    //                 'package_id' => $userPackage->id,
    //                 'coach_id' => $userPackage->coach_id,
    //                 'first_name' => $userPackage->user->first_name,
    //                 'last_name' => $userPackage->user->last_name,
    //                 'package_title' => $userPackage->title,
    //                 'profile_image' => $userPackage->user->profile_image
    //                     ? url('public/uploads/profile_image/' . $userPackage->user->profile_image)
    //                     : '',
    //                 'session_title' => $userPackage->title,
    //                 'session_price' => $userPackage->price,
    //                 'booking_time' => $userPackage->booking_time,
    //                 'delivery_mode_detail' => $userPackage->delivery_mode_detail,
    //                 'delivery_mode' => $userPackage->deliveryMode->mode_name,
    //                 'price_model' => $userPackage->priceModel->name,
    //                 'currency' => $userPackage->currency,
    //                 'short_description' => $userPackage->short_description,
    //                 'session_duration' => $userPackage->session_duration,
    //                 'session_count' => $userPackage->session_count,
    //                 'cancellation_policy' => optional($cancellation_policy)->name ?? '',
    //                 'rescheduling_policy' => $userPackage->rescheduling_policy,
    //                 'booking_availability_start' => $userPackage->booking_availability_start,
    //             ]
    //         ];

    //         // Dates range
    //         // $startDate = Carbon::parse($userPackage->booking_availability_start);
    //         // $endDate   = Carbon::parse($userPackage->booking_availability_end);
    //         // $today     = Carbon::today();

    //         // $period = CarbonPeriod::create($startDate, $endDate);
    //         // $dates = [];

    //         // $durationInMinutes = (int) filter_var($userPackage->session_duration, FILTER_SANITIZE_NUMBER_INT);
    //         // $sessionCount      = (int) $userPackage->booking_slots;
    //         // $startTime         = Carbon::parse($userPackage->booking_availability_start)->format('H:i');
    //         // $startTime         = Carbon::parse($userPackage->booking_time)->format('H:i');

    //         // foreach ($period as $date) {
    //         //     if ($date->greaterThanOrEqualTo($today)) {
    //         //         $bookedSlots = BookingPackages::where('package_id', $userPackage->id)
    //         //             ->whereDate('session_date_start', '<=', $date->format('Y-m-d'))
    //         //             ->whereDate('session_date_end', '>=', $date->format('Y-m-d'))
    //         //             ->pluck('slot_time_start')
    //         //             ->map(function ($time) {
    //         //                 return Carbon::parse($time)->format('H:i');
    //         //             })
    //         //             ->toArray();
    //         //         $availableSlots = [];
    //         //         $slotTime = Carbon::createFromFormat('H:i', $startTime);

    //         //         for ($i = 0; $i < $sessionCount; $i++) {
    //         //             $timeStr = $slotTime->format('H:i');
    //         //             if (!in_array($timeStr, $bookedSlots)) {
    //         //                 $availableSlots[] = $timeStr;
    //         //             }
    //         //             $slotTime->addMinutes($durationInMinutes);
    //         //         }

    //         //         if (!empty($availableSlots)) {
    //         //             $dates[] = [
    //         //                 'date' => $date->format('Y-m-d'),
    //         //                 'available_times' => $availableSlots
    //         //             ];
    //         //         }
    //         //     }
    //         // }

    //         // NEW SLOT LOGIC USING JSON
    //         $slotsByDay = json_decode($userPackage->booking_time, true);

    //         if (!is_array($slotsByDay)) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Invalid booking_time format'
    //             ]);
    //         }

    //         $dates = [];

    //         foreach ($slotsByDay as $date => $slots) {

    //             // exclude past dates
    //             if (Carbon::parse($date)->lt(Carbon::today())) {
    //                 continue;
    //             }

    //             // Fetch already booked slots
    //             $booked = BookingPackages::where('package_id', $userPackage->id)
    //                 ->whereDate('session_date_start', $date)
    //                 ->pluck('slot_time_start')
    //                 ->map(fn($t) => Carbon::parse($t)->format('H:i'))
    //                 ->toArray();

    //             // Filter
    //             $available = array_values(array_diff($slots, $booked));

    //             if (!empty($available)) {
    //                 $dates[] = [
    //                     "date" => $date,
    //                     "available_times" => $available
    //                 ];
    //             }
    //         }

    //         $data['availability'] = $dates;

    //         return response()->json([
    //             'success' => true,
    //             'data'    => $data,
    //         ]);
    //     } catch (\Exception $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Something went wrong.',
    //             'error'   => $e->getMessage()
    //         ], 500);
    //     }
    // }


    public function getAarrayOfServicePackageIdsByCoachId($coach_id)
    {
        $today = Carbon::today()->format('Y-m-d');

        $packageIds = UserServicePackage::where('coach_id', $coach_id)
            ->where('package_status', 1)

            ->where(function ($query) use ($today) {

                /*
            |--------------------------------------------------------------------------
            | SPECIFIC DATE MODE (MariaDB JSON fix)
            |--------------------------------------------------------------------------
            */
                $query->whereHas('specificDates', function ($q) use ($today) {

                    $q->whereNotNull('package_id')
                        ->whereColumn('package_id', 'user_service_packages.id')

                        ->whereRaw("
                        (
                            JSON_UNQUOTE(JSON_EXTRACT(session_dates, '$[0]')) >= ?
                            OR JSON_UNQUOTE(JSON_EXTRACT(session_dates, '$[1]')) >= ?
                            OR JSON_UNQUOTE(JSON_EXTRACT(session_dates, '$[2]')) >= ?
                            OR JSON_UNQUOTE(JSON_EXTRACT(session_dates, '$[3]')) >= ?
                            OR JSON_UNQUOTE(JSON_EXTRACT(session_dates, '$[4]')) >= ?
                        )
                  ", [$today, $today, $today, $today, $today]);
                })

                    /*
            |--------------------------------------------------------------------------
            | DATE RANGE MODE
            |--------------------------------------------------------------------------
            */
                    ->orWhereHas('dateRange', function ($q) use ($today) {

                        $q->whereNotNull('package_id')
                            ->whereColumn('package_id', 'user_service_packages.id')
                            ->whereDate('end_date', '>=', $today);
                    });
            })

            ->pluck('id');

        return response()->json([
            'success' => true,
            'data'    => $packageIds,
        ]);
    }

    public function transaction_detail(Request $request)
    {
        try {
            $user = Auth::user(); // Authenticated user
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated.',
                ], 403);
            }

            // 2️⃣ Validate request data
            $validated = $request->validate([
                'txn_id' => 'required',
            ]);

            $txn_id = $request->txn_id;



            $transactionDetail = Transaction::with([
                'coachPackages',
                'coachPackages.user',
                'coachPackages.priceModel',
                'coachPackages.deliveryMode',
                'coachPackages.pcancellation_policy'
            ])
                ->where('payment_id', $txn_id)
                ->first();

            if (!$transactionDetail || !$transactionDetail->coachPackages) {
                return response()->json([
                    'success' => false,
                    'message' => 'Transaction not found.',
                ], 404);
            }

            $package = $transactionDetail->coachPackages;
            $coach   = $package->user;
            $cancel   = $package->pcancellation_policy;

            $data = [
                "transaction_detail" => [
                    'transaction_id' => $transactionDetail->id,
                    'package_id'     => $package->id,
                    'coach_id'       => $package->coach_id,
                    'first_name'     => $coach->first_name ?? '',
                    'last_name'      => $coach->last_name ?? '',
                    'user_first_name' => $user->first_name ?? '',
                    'user_last_name' => $user->last_name ?? '',
                    'package_title'  => $package->title,
                    'profile_image'  => $coach->profile_image
                        ? url('public/uploads/profile_image/' . $coach->profile_image)
                        : '',
                    'session_title'  => $package->title,
                    'session_price'  => $package->price,
                    'booking_time'   => $transactionDetail->created_at,
                    'delivery_mode_detail' => $package->delivery_mode_detail,
                    'delivery_mode'  => $package->deliveryMode->mode_name ?? '',
                    'price_model'    => $package->priceModel->name ?? '',
                    'currency'       => $package->currency,
                    'short_description' => $package->short_description,
                    'session_duration'   => $package->session_duration,
                    'session_count'      => $package->session_count,
                    'cancellation_policy' => $cancel->name ?? '',
                    'rescheduling_policy' => $package->rescheduling_policy,
                    'booking_availability_start' => $package->booking_availability_start,
                ]
            ];

            return response()->json([
                'success' => true,
                'message' =>  "Transaction Detail",
                'data'    => $data,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }


    public function availabilityModeList()
    {
        try {
            $coach = Auth::guard('api')->user();
            if (!$coach) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated.',
                ], 401);
            }
            $availabilityList = AvailabilityMode::get();
            return response()->json([
                'status' => 'success',
                'message' => 'Availability Mode Details Show Successfully',
                'availabilitymodes' => $availabilityList
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 500);
        }
    }
    public function addAvailabilityMode(Request $request)
    {
        try {
            $coach = Auth::guard('api')->user();
            if (!$coach) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated.',
                ], 401);
            }

            $availability = AvailabilityMode::create([
                'availablity_mode' => $request->availablity_mode,
                'package_id'  => $request->package_id
            ]);

            return response()->json([
                'status'  => 'success',
                'message' => 'Availability Mode & Specific Date Created Successfully',
                'availability_id' => $availability->id,
                'availablity_mode' => $availability->availablity_mode,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function getSpecificDate($specificid)
    {
        try {
            $coach = Auth::guard('api')->user();
            if (!$coach) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated.',
                ], 401);
            }
            $specificdate = SpecificDate::where('id', $specificid)->first();
            if ($specificdate) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Specific Date Show Successfully',
                    'specificDate' => $specificdate
                ]);
            } else {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Record Not Found'
                ]);
            }
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }
    public function addSpecificDate(Request $request, $availabilityid)
    {
        try {
            // $coach = Auth::guard('api')->user();
            // if (!$coach) {
            //     return response()->json([
            //         'status' => false,
            //         'message' => 'User not authenticated.',
            //     ], 401);
            // }

            // $availability_mode = AvailabilityMode::find($availabilityid);
            // if (!$availability_mode || $availability_mode->availablity_mode != 1) {
            //     return response()->json([
            //         'status' => false,
            //         'message' => 'Invalid availability mode',
            //     ], 400);
            // }

            // $data = [
            //     'session_dates'    => $request->session_date,
            //     'time_slots'       => json_encode($request->time_slot),
            //     'max_participants' => $request->max_participants
            // ];

            // $specificdate = null; // ✅ define once

            // if ($request->filled('specific_id')) {
            //     // 🔄 UPDATE
            //     $specificdate = SpecificDate::where('id', $request->specific_id)
            //         ->where('availablity_id', $availability_mode->id)
            //         ->first();

            //     if (!$specificdate) {
            //         return response()->json([
            //             'status' => false,
            //             'message' => 'Specific date not found',
            //         ], 404);
            //     }

            //     $specificdate->update($data);
            //     $message = 'Specific Date Updated Successfully';

            // } else {
            //     // ➕ ADD
            //     $data['availablity_id'] = $availability_mode->id;
            //     $data['package_id'] = null;
            //     $specificdate = SpecificDate::create($data);

            //     $message = 'Specific Date Created Successfully';
            // }

            return response()->json([
                'status'     => 'success',
                'message'    => 'Specific Date Created Successfully'
                // 'specificid' => $specificdate->id
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function getOnDemond($ondemondid)
    {
        $coach = Auth::guard('api')->user();
        if (!$coach) {
            return response()->json([
                'status' => false,
                'message' => 'User not authenticated.',
            ], 401);
        }
        $ondemond = OnDemond::where('id', $ondemondid)->first();
        if ($ondemond) {
            return response()->json([
                'status' => 'success',
                'message' => 'On Demond Successfully',
                'onDemond' => $ondemond
            ]);
        } else {
            return response()->json([
                'status' => 'error',
                'message' => 'Record Not Found',
            ]);
        }
    }
    public function addOnDemond(Request $request, $availabilityid)
    {
        try {
            $coach = Auth::guard('api')->user();
            if (!$coach) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated.',
                ], 401);
            }

            $availability_mode = AvailabilityMode::find($availabilityid);
            if (!$availability_mode || $availability_mode->availablity_mode != 3) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid availability mode',
                ], 400);
            }

            // common data
            $data = [
                'response_time'        => $request->response_time,
                'instructions_clients' => $request->instructions_clients
            ];

            $ondemond = null; // ✅ define once

            if ($request->filled('on_demand_id')) {
                // 🔄 UPDATE
                $ondemond = OnDemond::where('id', $request->on_demand_id)
                    ->where('availability_id', $availability_mode->id)
                    ->first();

                if (!$ondemond) {
                    return response()->json([
                        'status' => false,
                        'message' => 'On Demand not found',
                    ], 404);
                }

                $ondemond->update($data);
                $message = 'On Demand Updated Successfully';
            } else {
                // ➕ ADD
                $data['availability_id'] = $availability_mode->id;
                $ondemond = OnDemond::create($data);
                $message = 'On Demand Created Successfully';
            }

            return response()->json([
                'status' => 'success',
                'message' => $message,
                'ondemond_id' => $ondemond->id
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function getDateRange($daterangeid)
    {
        try {
            $coach = Auth::guard('api')->user();
            if (!$coach) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated.',
                ], 401);
            }
            $daterange = DateRange::where('id', $daterangeid)->first();
            if ($daterange) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Date Range Show Successfully',
                    'daterange' => $daterange
                ]);
            } else {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Record Not Found'
                ]);
            }
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 404);
        }
    }
    public function addDateRange(Request $request, $availabilityid)
    {
        try {
            $coach = Auth::guard('api')->user();
            if (!$coach) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated.',
                ], 401);
            }

            $availability_mode = AvailabilityMode::find($availabilityid);
            if (!$availability_mode || $availability_mode->availablity_mode != 2) {
                return response()->json([
                    'status' => false,
                    'message' => 'Invalid availability mode',
                ], 400);
            }

            // common data
            $data = [
                'start_date'     => $request->start_date,
                'end_date'       => $request->end_date,
                'weekday'        => $request->weekday,
                'booking_notice' => $request->booking_notice
            ];

            $daterange = null;

            if ($request->filled('date_range_id')) {
                // 🔄 UPDATE
                $daterange = DateRange::where('id', $request->date_range_id)
                    ->where('availability_id', $availability_mode->id)
                    ->first();

                if (!$daterange) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Date range not found',
                    ], 404);
                }

                $daterange->update($data);
                $message = 'Date Range Updated Successfully';
            } else {
                // ➕ ADD
                $data['availability_id'] = $availability_mode->id;
                $daterange = DateRange::create($data);
                $message = 'Date Range Created Successfully';
            }

            return response()->json([
                'status' => 'success',
                'message' => $message,
                'daterange_id' => $daterange->id
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 500);
        }
    }
    public function getWeeklyAvailability($daterangeid)
    {
        try {
            $coach = Auth::guard('api')->user();
            if (!$coach) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated.',
                ], 401);
            }
            $daterange = WeeklyAvailability::where('id', $daterangeid)->get();
            if ($daterange->count() != 0) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Date Range Show Successfully',
                    'daterangeid' => $daterange
                ]);
            } else {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Record Not Found'
                ]);
            }
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 404);
        }
    }
    public function addWeeklyAvailability(Request $request, $dateRangeId, $duration)
    {
        try {
            // $coach = Auth::guard('api')->user();
            // if (!$coach) {
            //     return response()->json([
            //         'status'  => false,
            //         'message' => 'User not authenticated.',
            //     ], 401);
            // }

            // $dateRange = DateRange::find($dateRangeId);
            // if (!$dateRange) {
            //     return response()->json([
            //         'status'  => false,
            //         'message' => 'Date range not found',
            //     ], 404);
            // }

            // $startTime = Carbon::parse(trim($request->start_time));
            // $endTime   = Carbon::parse(trim($request->end_time));

            // if ($startTime->gte($endTime)) {
            //     return response()->json([
            //         'status'  => false,
            //         'message' => 'End time must be greater than start time',
            //     ], 422);
            // }

            // $duration  = (int) $duration;
            // $timeSlots = [];

            // while ($startTime->lt($endTime)) {
            //     $timeSlots[] = $startTime->format('H:i');
            //     $startTime->addMinutes($duration);
            // }

            // $weeklyAvailability = WeeklyAvailability::updateOrCreate(
            //     [
            //         'date_range_id' => $dateRange->id,
            //         'days'          => $request->days,
            //     ],
            //     [
            //         'start_time' => $request->start_time,
            //         'end_time'   => $request->end_time,
            //         'time_slots' => json_encode($timeSlots),
            //     ]
            // );

            /* ======================
            RESPONSE
            ====================== */
            return response()->json([
                'status'                 => 'success',
                'message'                => 'Weekly Availability saved successfully',
                // 'weeklyavailability_id'  => $weeklyAvailability->id,
                // 'slots'                  => $timeSlots,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    // user on demond
    public function onDemondEnquiryProcess(Request $request)
    {
        try {
			$coach = Auth::guard('api')->user();
			//Auth::guard('api')->user();
            if (!$coach) {
                return response()->json([
                    'status' => false,
                    'message' => 'User not authenticated.',
                ], 401);
            }
            OnDemondEnquiry::Insert([
                'user_id' => $request->userid,
                'coach_name' => $request->coachname,
                'user_name' => $request->username,
                'user_email' => $request->useremail,
                'prefered_dt' => $request->prefered_dt
            ]);
            return response()->json([
                'status' => 'success',
                'message' => 'On Demond Enquiry Successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    //user specific date
    public function specificDateProcess(Request $request)
    {
        try {
            $userspecificdate = UserSpecificDate::where('date', $request->date)->exists();
            if ($userspecificdate) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Date Already Exists in Specific Date'
                ]);
            }
            UserSpecificDate::insert([
                'user_id' => $request->userid,
                'availability_mode' => $request->availability_mode,
                'date' => $request->date,
                'time' => $request->time
            ]);
            return response()->json([
                'status' => 'success',
                'message' => 'User Specific Date Created Successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function userDateRangeProcess(Request $request)
    {
        try {
            $userdaterange = UserDateRange::where('date', $request->date)->exists();
            if ($userdaterange) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Date Already Exists in date Range'
                ]);
            }
            UserDateRange::insert([
                'user_id' => $request->userid,
                'availablity_mode' => $request->availability_mode,
                'date' => $request->date,
                'time' => $request->time
            ]);
            return response()->json([
                'status' => 'success',
                'message' => 'User Date Range Created Successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 500);
        }
    }
}
