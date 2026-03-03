<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Message;
use App\Models\User;
use App\Models\CoachingRequest;
use App\Models\BookingPackages;
use App\Models\Subscription;
use App\Models\UserSubscription;
use App\Events\MessageSent;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\HomeSetting;
use App\Models\Contact;
use App\Models\AboutSetting;
use App\Models\TeamMember;
use App\Models\SocialMedia;
use App\Models\ChatReport;
use App\Models\Blog;
use App\Models\UserServicePackage;
use App\Models\CoachReview;
use DB;
use App\Models\AdminCoachChat;
use App\Events\AdminMessageSent;

class CalendarController extends Controller
{

    public function CoachConfirmedBooking(Request $request)
    {
        $coach_id = Auth::id();
        $status = $request->input('status', 0);

        try {
            $bookings = BookingPackages::with(['user', 'coachPackage', 'availability.specificDates', 'availability.dateRange.weeklyAvailability'])
                ->where('coach_id', $coach_id)
                ->when($status != 'all', function ($query) use ($status) {
                    $query->where('status', $status);
                })
                ->whereHas('user', function ($query) {
                    $query->where('user_type', 2)
                        ->where('email_verified', 1)
                        ->where('user_status', 1)
                        ->where('is_deleted', 0);
                        // ->where('is_verified', 1);
                })
                ->whereHas('coachPackage', function ($query) {
                    $query->where('package_status', 1)
                        ->where('is_deleted', 0);
                })
                ->get()
                ->unique('id')
                ->values();
 
                $grouped = $bookings->groupBy(function ($item) {
                    // Case 1: Specific Date
                    
                    if ($item->availability->id == 31 && $item->availability->specificDates) {
                        $specificDate = $item->availability->specificDates->first();
                        return optional($specificDate)->session_dates;
                    }

                    if ($item->availability_id == 32 && $item->availability->dateRange->isNotEmpty()) {

                        $weeklyRecords = $item->availability->dateRange
                                                    ->flatMap(function ($range) {
                                                        return $range->weeklyAvailability ?? collect();
                                                    })
                                                    ->filter(function ($record) {
                                                        return !empty($record->booking_id) &&
                                                            !empty($record->booking_date) &&
                                                            !empty($record->booking_time);
                                                    });                     
                        return $weeklyRecords->isNotEmpty()
                        ? $weeklyRecords->pluck('booking_date')->unique()->values()
                        : 'no-date-' . $item->id;
                    }
                   

                })->filter()->map(function ($bookingsByDate) {
                    $firstBooking = $bookingsByDate->first();

                $date = null;

                if ($firstBooking && $firstBooking->availability) {

                    if ($firstBooking->availability_id == 31) {
                        $date = optional(
                            $firstBooking->availability->specificDates->first()
                        )->session_dates;
                    }
                    
                    if ($firstBooking->availability_id == 32) {
                        $weekly = $firstBooking->availability->dateRange
                            ?->flatMap(fn($range) => $range->weeklyAvailability ?? collect())
                            ->filter(fn($record) =>
                                !empty($record->booking_id) &&
                                !empty($record->booking_date) &&
                                !empty($record->booking_time)
                            )
                            ->first();

                        $date = optional($weekly)->booking_date;
                    }
                }
                    return [
                        'date' => $date,
                        
                        'packages' => $bookingsByDate->groupBy('package_id')->map(function ($packageBookings) {

                            $firstBooking = $packageBookings->first();
                            $package = $firstBooking->coachPackage;

                            if (!$package) {
                                return null;
                            }

                            return [
                                'package_id' => $package->id,
                                'title' => $package->title,
                                'coach_id' => $package->coach_id,
                                'users' => $packageBookings->map(function ($booking) {

                                    $user = $booking->user;

                                    if (!$user) {
                                        return null;
                                    }

                                    return [
                                        'id' => $user->id,
                                        'first_name' => $user->first_name,
                                        'last_name' => $user->last_name,
                                        'email' => $user->email,
                                        'profile_image' => $user->profile_image
                                            ? asset('public/uploads/profile_image/' . $user->profile_image)
                                            : null,
                                        'slot_time_start' => $booking->slot_time_start,
                                        'status' => $booking->status,
                                        'booking_id' => $booking->id,
                                    ];
                                })->filter()->values()
                            ];
                        })->filter()->values()
                    ];

                })->values();
                 

            return response()->json([
                'success' => true,
                'message' => 'Grouped booking user data by package with status filtering',
                'data' => $grouped
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong while fetching data.',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    public function bookingRescheduleByUser(Request $request)
    {
        $user_id = $request->user_id ?? Auth::id();

        $validated = $request->validate([
            'booking_id' => 'required|exists:booking_packages,id',
            'status' => 'required',
            // 'session_date_start' => 'required|date',
            // 'slot_time_start' => 'required|date_format:H:i',
        ]);

        try {
            $booking = BookingPackages::where('id', $request->booking_id)
                ->where('user_id', $user_id)
                ->where('status', 3)
                ->first();

            if (!$booking) {
                return response()->json([
                    'success' => false,
                    'message' => 'Booking not found or cannot be rescheduled.',
                ], 404);
            }

            $conflict = BookingPackages::where('user_id', $user_id)
                ->where('id', '!=', $booking->id)
                ->where('session_date_start', $request->session_date_start)
                ->where('slot_time_start', $request->slot_time_start)
                ->whereIn('status', [0, 1, 2])
                ->exists();

            if ($conflict) {
                return response()->json([
                    'success' => false,
                    'message' => 'Selected time slot is already booked.',
                ], 409);
            }

            $booking->session_date_start = $request->session_date_start;
            $booking->session_date_end = $request->session_date_start;
            $booking->slot_time_start = $request->slot_time_start;
            $booking->slot_time_end = $request->slot_time_start;
            $booking->status = $request->status;
            $booking->save();

            return response()->json([
                'success' => true,
                'message' => 'Booking rescheduled successfully.',
                'data' => [
                    'booking_id' => $booking->id,
                    'new_date' => $booking->session_date_start,
                    'new_time' => $booking->slot_time_start,
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong during rescheduling.',
                'error' => $e->getMessage()
            ], 500);
        }
    }


    public function UserConfirmedBooking_old(Request $request)
    {
        $user_id = Auth::id();
        $status = $request->input('status', 0);

        try {
            $bookings = BookingPackages::with(['coach', 'coachPackage'])
                ->where('user_id', $user_id)
                ->when($status != 'all', function ($query) use ($status) {
                    $query->where('status', $status);
                })
                ->whereHas('coach', function ($query) {
                    $query->where('user_type', 3)
                        ->where('email_verified', 1)
                        ->where('user_status', 1)
                        ->where('is_deleted', 0);
                        // ->where('is_verified', 1);
                })
                ->whereHas('coachPackage', function ($query) {
                    $query->where('package_status', 1)
                        ->where('is_deleted', 0);
                })
                ->get();

            $grouped = $bookings->groupBy(function ($item) {
                return $item->session_date_start;
            })->map(function ($bookingsByDate) {
                return [
                    'date' => $bookingsByDate->first()->session_date_start,
                    'packages' => $bookingsByDate->groupBy('package_id')->map(function ($packageBookings) {
                        $firstBooking = $packageBookings->first();
                        $package = $firstBooking->coachPackage;

                        if (!$package) {
                            return null;
                        }

                        return [
                            'package_id' => $package->id,
                            'title' => $package->title,
                            'coach_id' => $package->coach_id,
                            'users' => $packageBookings->map(function ($booking) {
                                $coach = $booking->coach;

                                if (!$coach) {
                                    return null;
                                }

                                return [
                                    'id' => $coach->id,
                                    'first_name' => $coach->first_name,
                                    'last_name' => $coach->last_name,
                                    'email' => $coach->email,
                                    'profile_image' => $coach->profile_image ? asset('public/uploads/profile_image/' . $coach->profile_image) : null,
                                    'slot_time_start' => $booking->slot_time_start,
                                    'status' => $booking->status,
                                    'booking_id' => $booking->id,
                                ];
                            })->filter()->values()
                        ];
                    })->filter()->values()
                ];
            })->values();

            return response()->json([
                'success' => true,
                'message' => 'Grouped booking Coach data by package with status filtering',
                'data' => $grouped
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong while fetching data.',
                'error' => $e->getMessage()
            ], 500);
        }
    }
	
	        public function UserConfirmedBooking(Request $request)
    {
        $user_id = Auth::id();
        $status = $request->input('status', 0);

        try {
            // $bookings = BookingPackages::with(['coach', 'coachPackage'])
            //     ->where('user_id', $user_id)
            //     ->when($status != 'all', function ($query) use ($status) {
            //         $query->where('status', $status);
            //     })
            //     ->whereHas('coach', function ($query) {
            //         $query->where('user_type', 3)
            //             ->where('email_verified', 1)
            //             ->where('user_status', 1)
            //             ->where('is_deleted', 0);
            //             // ->where('is_verified', 1);
            //     })
            //     ->whereHas('coachPackage', function ($query) {
            //         $query->where('package_status', 1)
            //             ->where('is_deleted', 0);
            //     })
            // ->get();

            $bookings = BookingPackages::with(['user', 'coachPackage', 'availability.specificDates', 'availability.dateRange.weeklyAvailability'])
                ->where('user_id', $user_id)
                ->when($status != 'all', function ($query) use ($status) {
                    $query->where('status', $status);
                })
                ->whereHas('coach', function ($query) {
                    $query->where('user_type', 3)
                        ->where('email_verified', 1)
                        ->where('user_status', 1)
                        ->where('is_deleted', 0);
                        // ->where('is_verified', 1);
                })
                ->whereHas('coachPackage', function ($query) {
                    $query->where('package_status', 1)
                        ->where('is_deleted', 0);
                })
                ->get()
                ->unique('id')
                ->values();

            // $grouped = $bookings->groupBy(function ($item) {
            //     return $item->session_date_start;
            // })->map(function ($bookingsByDate) {
            //     return [
            //         'date' => $bookingsByDate->first()->session_date_start,
            //         'packages' => $bookingsByDate->groupBy('package_id')->map(function ($packageBookings) {
            //             $firstBooking = $packageBookings->first();
            //             $package = $firstBooking->coachPackage;

            //             if (!$package) {
            //                 return null;
            //             }

            //             return [
            //                 'package_id' => $package->id,
            //                 'title' => $package->title,
            //                 'coach_id' => $package->coach_id,
            //                 'users' => $packageBookings->map(function ($booking) {
            //                     $coach = $booking->coach;

            //                     if (!$coach) {
            //                         return null;
            //                     }

            //                     return [
            //                         'id' => $coach->id,
            //                         'first_name' => $coach->first_name,
            //                         'last_name' => $coach->last_name,
            //                         'email' => $coach->email,
            //                         'profile_image' => $coach->profile_image ? asset('public/uploads/profile_image/' . $coach->profile_image) : null,
            //                         'slot_time_start' => $booking->slot_time_start,
            //                         'status' => $booking->status,
            //                         'booking_id' => $booking->id,
            //                     ];
            //                 })->filter()->values()
            //             ];
            //         })->filter()->values()
            //     ];
            // })->values();
            
                $grouped = $bookings->groupBy(function ($item) {
                    // Case 1: Specific Date
                    
                    if ($item->availability->id == 31 && $item->availability->specificDates) {
                        $specificDate = $item->availability->specificDates->first();
                        return optional($specificDate)->session_dates;
                    }

                    if ($item->availability_id == 32 && $item->availability->dateRange->isNotEmpty()) {

                        $weeklyRecords = $item->availability->dateRange
                                                    ->flatMap(function ($range) {
                                                        return $range->weeklyAvailability ?? collect();
                                                    })
                                                    ->filter(function ($record) {
                                                        return !empty($record->booking_id) &&
                                                            !empty($record->booking_date) &&
                                                            !empty($record->booking_time);
                                                    });                     
                        return $weeklyRecords->isNotEmpty()
                        ? $weeklyRecords->pluck('booking_date')->unique()->values()
                        : 'no-date-' . $item->id;
                    }
                   

                })->filter()->map(function ($bookingsByDate) {
                    $firstBooking = $bookingsByDate->first();

                $date = null;

                if ($firstBooking && $firstBooking->availability) {

                    if ($firstBooking->availability_id == 31) {
                        $date = optional(
                            $firstBooking->availability->specificDates->first()
                        )->session_dates;
                    }
                    
                    if ($firstBooking->availability_id == 32) {
                        $weekly = $firstBooking->availability->dateRange
                            ?->flatMap(fn($range) => $range->weeklyAvailability ?? collect())
                            ->filter(fn($record) =>
                                !empty($record->booking_id) &&
                                !empty($record->booking_date) &&
                                !empty($record->booking_time)
                            )
                            ->first();

                        $date = optional($weekly)->booking_date;
                    }
                }
                    return [
                        'date' => $date,
                        
                        'packages' => $bookingsByDate->groupBy('package_id')->map(function ($packageBookings) {

                            $firstBooking = $packageBookings->first();
                            $package = $firstBooking->coachPackage;

                            if (!$package) {
                                return null;
                            }

                            return [
                                'package_id' => $package->id,
                                'title' => $package->title,
                                'coach_id' => $package->coach_id,
                                'users' => $packageBookings->map(function ($booking) {

                                    $user = $booking->user;

                                    if (!$user) {
                                        return null;
                                    }

                                    return [
                                        'id' => $user->id,
                                        'first_name' => $user->first_name,
                                        'last_name' => $user->last_name,
                                        'email' => $user->email,
                                        'profile_image' => $user->profile_image
                                            ? asset('public/uploads/profile_image/' . $user->profile_image)
                                            : null,
                                        'slot_time_start' => $booking->slot_time_start,
                                        'status' => $booking->status,
                                        'booking_id' => $booking->id,
                                    ];
                                })->filter()->values()
                            ];
                        })->filter()->values()
                    ];

                })->values();

            return response()->json([
                'success' => true,
                'message' => 'Grouped booking Coach data by package with status filtering',
                'data' => $grouped
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong while fetching data.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function ChangeBookingStatus(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'booking_id' => 'required|exists:booking_packages,id',
            'status' => 'required|in:0,1,2,3',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $booking = BookingPackages::find($request->booking_id);
            if (!$booking) {
                return response()->json([
                    'success' => false,
                    'message' => 'Booking not found.',
                ], 404);
            }

            if ($booking->coach_id !== Auth::id()) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have permission to modify this booking.',
                ], 403);
            }

            $booking->status = $request->status;
            $booking->save();

            return response()->json([
                'success' => true,
                'message' => 'Booking status updated successfully.',
                'data' => [
                    'booking_id' => $booking->id,
                    'status' => $booking->status
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong while updating the booking status.',
                'error' => $e->getMessage()
            ], 500);
        }
    }






    public function CoachplanStatus(Request $request)
    {
        $coachId = auth()->id();

        $purchase = UserSubscription::where('user_id', $coachId)
            ->latest()
            ->first();

        if (!$purchase) {
            return response()->json([
                'message' => 'no plan',
                'plan_status' => 0,
            ], 404);
        }

        $startDate = Carbon::parse($purchase->start_date);
        $endDate = Carbon::parse($purchase->end_date);

        $formattedStartDate = $startDate->format('d-m-Y');
        $formattedEndDate = $endDate->format('d-m-Y');

        $planData = [
            'id' => $purchase->id,
            'plan_id' => $purchase->plan_id,
            'plan_name' => $purchase->plan_name,
            'amount' => $purchase->amount,
            'plan_content' => $purchase->plan_content,
            'start_date' => $formattedStartDate,
            'end_date' => $formattedEndDate,
        ];

        if ($endDate->endOfDay() < now()->startOfDay()) {
            return response()->json([
                'message' => 'plan expired',
                'plan_status' => 0,
            ] + $planData);
        }

        return response()->json([
            'message' => 'plan valid',
            'plan_status' => 1,
        ] + $planData);
    }




    // public function getCoachSubcriptionPlan(Request $request)
    // {
    //     // Retrieve all available plans
    //     $plans = Subscription::where('is_deleted', 0)
    //                         ->where('is_active', 1)
    //                         ->get();

    //     // If no plans are found
    //     if ($plans->isEmpty()) {
    //         return response()->json(['message' => 'No plans available.'], 400);
    //     }

    //     // Successfully retrieved plans
    //     return response()->json([
    //         'message' => 'All plans retrieved successfully.',
    //         'plans' => $plans
    //     ], 200);
    // }



    public function getCoachSubcriptionPlan(Request $request)
    {
        $plans = Subscription::where('is_deleted', 0)
            ->where('is_active', 1)
            ->where('plan_amount', '>', 0)
            ->get();

        if ($plans->isEmpty()) {
            return response()->json(['message' => 'No plans available.'], 400);
        }

        $now = CarbonImmutable::now();

        $formattedPlans = $plans->map(function ($plan) use ($now) {
            $duration = (int) $plan->plan_duration;
            $unit = (int) $plan->duration_unit;

            $unitLabel = '';
            $unitName = '';
            $totalDays = 0;

            switch ($unit) {
                case 1: // Days
                    $unitLabel = $duration === 1 ? 'Day' : 'Days';
                    $unitName = 'Day';
                    $totalDays = $duration;
                    break;

                case 2: // Months
                    $unitLabel = $duration === 1 ? 'Month' : 'Months';
                    $unitName = 'Month';
                    $end = $now->addMonths($duration);
                    $totalDays = $now->diffInDays($end);
                    break;

                case 3: // Years
                    $unitLabel = $duration === 1 ? 'Year' : 'Years';
                    $unitName = 'Year';
                    $end = $now->addYears($duration);
                    $totalDays = $now->diffInDays($end);
                    break;
            }

            // Add custom fields
            $plan->formatted_duration = "{$duration} {$unitLabel}";
            $plan->duration_days = $totalDays;
            $plan->duration_unit_name = $unitName;

            $plan->features = DB::table('subscription_features')
                ->where('subscription_id', $plan->id)
                ->select('id', 'feature_text')
                ->get();

            return $plan;
        });

        return response()->json([
            'message' => 'All plans retrieved successfully.',
            'plans' => $formattedPlans
        ], 200);
    }

    public function CoachpaymentHistory(Request $request)
    {
        $coachId = auth()->id();

        $payments = UserSubscription::where('user_id', $coachId)
            ->orderBy('created_at', 'desc')
            ->get();

        if ($payments->isEmpty()) {
            return response()->json([
                'message' => 'No payment history available.',
                'payments' => [],
            ]);
        }

        $paymentHistory = $payments->map(function ($payment) {
            $startDate = Carbon::parse($payment->start_date);
            $endDate = Carbon::parse($payment->end_date);

            return [
                'id' => $payment->id ?? '',
                'plan_id' => $payment->plan_id ?? '',
                'plan_name' => $payment->plan_name ?? '',
                'plan_content' => $payment->plan_content ?? '',
                'txn_id' => $payment->txn_id ?? '',
                'amount' => $payment->amount ?? 0,
                'start_date' => $startDate->format('d-m-Y'),
                'end_date' => $endDate->format('d-m-Y'),
                'payment_status' => 'Paid',
                'payment_method' => $payment->payment_method ?? '',
                'payment_type' => $payment->payment_type ?? '',
                'payment_last4' => $payment->payment_last4 ?? '',
                'payment_date' => $payment->created_at->format('d-m-Y H:i:s'),
                'pdf' => url('public/pdf/coach_payment_history/coach_payment_history_' . $payment->id . '.pdf'),
            ];
        });

        return response()->json([
            'success' => true,
            'payments' => $paymentHistory,
        ]);
    }



    public function showcontactpage()
    {
        $contacts = Contact::get()
            ->map(function ($contact) {
                $contact->image = $contact->image ? asset('public/uploads/blog_files/' . $contact->image) : null;
                return $contact;
            });

        if ($contacts->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'No contacts found.',
                'data' => [],
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'contacts retrieved successfully.',
            'data' => $contacts,
        ], 200);
    }


    // public function getAboutPageSection()
    // {
    //     // About Sections
    //     $sections = AboutSetting::get()
    //         ->map(function ($section) {

    //             $section->image = $section->image ? asset('public/uploads/blog_files/' . $section->image) : null;
    //             $section->video = $section->video ? asset('public/uploads/blog_files/' . $section->video) : null;

    //
    //             if ($section->section_name === 'team') {
    //                 $section->team_members = TeamMember::where('status', 1) // active members
    //                     ->get()
    //                     ->map(function($member){
    //                         return [
    //                             'id' => $member->id,
    //                             'name' => $member->name,
    //                             'designation' => $member->designation,
    //                             'image' => $member->image ? asset('public/uploads/blog_files/' . $member->image) : null,
    //                             'description' => $member->description,
    //                         ];
    //                     });
    //             }

    //             return $section;
    //         });

    //     if ($sections->isEmpty()) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'No about page sections data found.',
    //             'data' => [],
    //         ], 404);
    //     }

    //     return response()->json([
    //         'success' => true,
    //         'message' => 'All about page sections retrieved successfully.',
    //         'data' => $sections,
    //     ], 200);
    // }



    public function getAboutPageSection()
    {
        $sections = AboutSetting::get()
            ->map(function ($section) {
                $section->image = $section->image ? asset('public/uploads/blog_files/' . $section->image) : null;
                $section->video = $section->video ? asset('public/uploads/blog_files/' . $section->video) : null;
                return $section;
            });

        $teamMembers = TeamMember::where('status', 1)
            ->get()
            ->map(function ($member) {
                return [
                    'id' => $member->id,
                    'name' => $member->name,
                    'designation' => $member->designation,
                    'image' => $member->image ? asset('public/uploads/blog_files/' . $member->image) : null,
                    'description' => $member->description,
                ];
            });

        $responseData = $sections->toArray();

        $responseData[] = [
            'section_name' => 'team_members',
            'team_members' => $teamMembers
        ];

        return response()->json([
            'success' => true,
            'message' => 'All about page sections retrieved successfully.',
            'data' => $responseData,
        ], 200);
    }

    public function getsocialmedia()
    {
        $socialmedia = SocialMedia::first();
        if ($socialmedia) {
            return response()->json([
                'status' => 'success',
                'data' => $socialmedia
            ]);
        } else {
            return response()->json([
                'status' => 'error',
                'data' => [],
                'message' => 'No social media data found'
            ], 404);
        }
    }


    public function addnewsletter(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'email' => 'required|email|max:255',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed.',
                    'errors' => $validator->errors(),
                ], 422);
            }

            $duplicateEmail = DB::table('newsletters')
                ->where('email', $request->email)
                ->exists();

            if ($duplicateEmail) {
                return response()->json([
                    'success' => false,
                    'message' => 'This email already exists.',
                ], 409);
            }

            $id = DB::table('newsletters')->insertGetId([
                'email' => $request->email,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $newsletter = DB::table('newsletters')->where('id', $id)->first();

            return response()->json([
                'success' => true,
                'message' => 'Email submitted successfully.',
                'data' => $newsletter,
            ], 201);
        } catch (\Exception $e) {
            \Log::error('Newsletter error: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Something went wrong while adding the newsletter.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function chatreport(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'reported_against_id' => 'required|exists:users,id',
            'reason' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $user = Auth::user();
            $chatReport = new ChatReport();
            $chatReport->reported_by_id = $user->id;
            $chatReport->reported_against_id = $request->reported_against_id;
            $chatReport->reported_by_type = $user->user_type;
            $chatReport->reported_against_type = $request->reported_against_type;
            $chatReport->reason = $request->reason;
            $chatReport->save();

            return response()->json([
                'success' => true,
                'message' => 'Chat report submitted successfully.',
                'data' => $chatReport,
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong while submitting the chat report.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }



        public function recentCoachingActivity(Request $request)
        {
           $user = User::where('id', Auth::id())
            ->where('user_type', 2)
            ->first();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized or invalid user type.'
                ], 403);
            }
            $user_id = $user->id;

            try {
                $latestBooking = BookingPackages::with(['coach', 'coachPackage'])
                    ->where('user_id', $user_id)
                    ->whereHas('coach', function ($query) {
                        $query->where('user_type', 3)
                            ->where('email_verified', 1)
                            ->where('user_status', 1)
                            ->where('is_deleted', 0);
                            // ->where('is_verified', 1);
                    })
                    ->whereHas('coachPackage', function ($query) {
                        $query->where('package_status', 1)
                            ->where('is_deleted', 0);
                    })
                    ->latest('id') 
                    ->first();

                $latestBookingData = [];
                if ($latestBooking) {
                    $package = $latestBooking->coachPackage;
                    $coach = $latestBooking->coach;

                    $latestBookingData = [
                        'id' => $latestBooking->id,
                        'package_id' => $package->id,
                        'title' => $package->title,
                        'coach_id' => $package->coach_id,
                        'first_name' => $coach->first_name,
                        'last_name' => $coach->last_name,
                        'email' => $coach->email,
                        'profile_image' => $coach->profile_image
                            ? asset('public/uploads/profile_image/' . $coach->profile_image)
                            : null,
                        'slot_time_start' => $latestBooking->slot_time_start,
                        'session_date_start' => $latestBooking->session_date_start,
                        'status' => $latestBooking->status,
                        'booking_id' => $latestBooking->id,
                        

                    ];
                }

                $coachingrequest = CoachingRequest::with([
                        'coach:id,first_name,last_name,email,professional_title,company_name,profile_image',
                        'coach.reviews'
                    ])
                    ->where('user_id', $user_id)
                    ->latest('id')
                    ->first();

                $coachingrequestCoach =[];
                if ($coachingrequest && $coachingrequest->coach) {
                    $coach = $coachingrequest->coach;

                    $coachingrequestCoach = [
                        'id' => $coachingrequest->id,
                        'coach_id' => $coach->id,
                        'first_name' => $coach->first_name,
                        'last_name' => $coach->last_name,
                        'email' => $coach->email ?? null,
                        'professional_title' => $coach->professional_title,
                        'company_name' => $coach->company_name,
                        'profile_image' => $coach->profile_image
                            ? asset('public/uploads/profile_image/' . $coach->profile_image)
                            : null,
                        'average_rating' => $coach->reviews->avg('rating') ?? 0,
                        'total_reviews' => $coach->reviews->count(),
                    ];
                }

                   $activities = [];

                    if ($coachingrequest && $coachingrequest->coach) {
                        $activities[] = [
                            'message' => "You sent a request to Coach {$coachingrequest->coach->first_name} {$coachingrequest->coach->last_name}",
                            'time_ago' => $coachingrequest->created_at->diffForHumans(),
                        ];
                    }

                    if ($latestBooking && $latestBooking->coachPackage && $latestBooking->coach) {
                        $activities[] = [
                            'message' => "You booked package '{$latestBooking->coachPackage->title}' with Coach {$latestBooking->coach->first_name} {$latestBooking->coach->last_name}",
                            'time_ago' => $latestBooking->created_at->diffForHumans(),
                        ];
                    }

                return response()->json([
                    'success' => true,
                    'message' => 'Latest booking and coaching request coach fetched successfully',
                    'latest_booking' => $latestBookingData,
                    'latest_coaching_request' => $coachingrequestCoach,
                    'activities' => $activities
                ]);
            } catch (\Exception $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Something went wrong while fetching latest data.',
                    'error' => $e->getMessage(),
                ], 500);
            }
        }

        // public function recentCoachingActivity(Request $request)
        // {
        //     $user = User::where('id', Auth::id())
        //         ->where('user_type', 2)
        //         ->first();

        //     if (!$user) {
        //         return response()->json([
        //             'success' => false,
        //             'message' => 'Unauthorized or invalid user type.'
        //         ], 403);
        //     }

        //     $user_id = $user->id;

        //     try {
        //         $latestBooking = BookingPackages::with(['coach', 'coachPackage'])
        //             ->where('user_id', $user_id)
        //             ->whereHas('coach', function ($query) {
        //                 $query->where('user_type', 3)
        //                     ->where('email_verified', 1)
        //                     ->where('user_status', 1)
        //                     ->where('is_deleted', 0)
        //                     ->where('is_verified', 1);
        //             })
        //             ->whereHas('coachPackage', function ($query) {
        //                 $query->where('package_status', 1)
        //                     ->where('is_deleted', 0);
        //             })
        //             ->latest('id')
        //             ->first();

        //         $data = [];

        //         if ($latestBooking && $latestBooking->coach && $latestBooking->coachPackage) {
        //             $package = $latestBooking->coachPackage;
        //             $coach = $latestBooking->coach;

        //             $data[] = [
        //                 'id' => $latestBooking->id,
        //                 'section' => 'latest_booking',
        //                 'package_id' => $package->id,
        //                 'title' => $package->title,
        //                 'coach_id' => $package->coach_id,
        //                 'first_name' => $coach->first_name,
        //                 'last_name' => $coach->last_name,
        //                 'email' => $coach->email,
        //                 'profile_image' => $coach->profile_image
        //                     ? asset('public/uploads/profile_image/' . $coach->profile_image)
        //                     : null,
        //                 'slot_time_start' => $latestBooking->slot_time_start,
        //                 'status' => $latestBooking->status,
        //                 'booking_id' => $latestBooking->id,
        //             ];
        //         }

        //         $coachingRequest = CoachingRequest::with([
        //             'coach:id,first_name,last_name,email,professional_title,company_name,profile_image',
        //             'coach.reviews'
        //         ])
        //             ->where('user_id', $user_id)
        //             ->latest('id')
        //             ->first();

        //         if ($coachingRequest && $coachingRequest->coach) {
        //             $coach = $coachingRequest->coach;

        //             $data[] = [
        //                 'id' => $coachingRequest->id,
        //                 'section' => 'latest_coaching_request',
        //                 'coach_id' => $coach->id,
        //                 'first_name' => $coach->first_name,
        //                 'last_name' => $coach->last_name,
        //                 'email' => $coach->email,
        //                 'professional_title' => $coach->professional_title,
        //                 'company_name' => $coach->company_name,
        //                 'profile_image' => $coach->profile_image
        //                     ? asset('public/uploads/profile_image/' . $coach->profile_image)
        //                     : null,
        //                 'average_rating' => $coach->reviews->avg('rating') ?? 0,
        //                 'total_reviews' => $coach->reviews->count(),
        //             ];
        //         }

        //         if ($coachingRequest && $coachingRequest->coach) {
        //             $data[] = [
        //                 'section' => 'coaching_request_log',
        //                 'message' => "You sent a request to Coach {$coachingRequest->coach->first_name} {$coachingRequest->coach->last_name}",
        //                 'time_ago' => $coachingRequest->created_at->diffForHumans(),
        //             ];
        //         }

        //         if ($latestBooking && $latestBooking->coachPackage && $latestBooking->coach) {
        //             $data[] = [
        //                 'section' => 'booking_log',
        //                 'message' => "You booked package '{$latestBooking->coachPackage->title}' with Coach {$latestBooking->coach->first_name} {$latestBooking->coach->last_name}",
        //                 'time_ago' => $latestBooking->created_at->diffForHumans(),
        //             ];
        //         }

        //         return response()->json([
        //             'success' => true,
        //             'message' => 'Latest booking, request, and activities fetched successfully',
        //             'data' => $data
        //         ]);
        //     } catch (\Exception $e) {
        //         return response()->json([
        //             'success' => false,
        //             'message' => 'Something went wrong while fetching latest data.',
        //             'error' => $e->getMessage(),
        //         ], 500);
        //     }
        // }

        public function deleteCoachingRequest(Request $request)
        {
            $validator = Validator::make($request->all(), [
                'id' => 'required|array',
                'id.*' => 'exists:coaching_request,id',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed.',
                    'errors' => $validator->errors(),
                ], 422);
            }

            try {
                $user = Auth::user();

                $query = CoachingRequest::whereIn('id', $request->id);

                if ($user->user_type == 2) {
                    $query->where('user_id', $user->id);
                } elseif ($user->user_type == 3) {
                    $query->where('coach_id', $user->id);
                } else {
                    return response()->json([
                        'success' => false,
                        'message' => 'Unauthorized user type for deletion.',
                    ], 403);
                }

                $deletedCount = $query->delete();

                if ($deletedCount === 0) {
                    return response()->json([
                        'success' => false,
                        'message' => 'No matching coaching requests found or unauthorized.',
                    ], 404);
                }

                return response()->json([
                    'success' => true,
                    'message' => $deletedCount . ' coaching request(s) deleted successfully.',
                ], 200);

            } catch (\Exception $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Something went wrong while deleting the coaching request(s).',
                    'error' => $e->getMessage(),
                ], 500);
            }
        }




    public function addcoachBlog(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'blog_name' => 'required|string|max:255',
            'blog_content' => 'required|string',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $blog = new Blog();
            $blog->coach_id = Auth::id();
            $blog->blog_name = $request->blog_name;
            $blog->blog_content = $request->blog_content;
            $blog->is_active = $request->is_active ?? 0;

            if ($request->hasFile('blog_image')) {
                $blog_imageName = time() . '_' . uniqid() . '.' . $request->blog_image->getClientOriginalExtension();
                $request->blog_image->move(public_path('uploads/blog_files'), $blog_imageName);
                $blog->blog_image = $blog_imageName;
            }

            $blog->save();

            return response()->json([
                'success' => true,
                'message' => 'Blog added successfully.',
                'data' => $blog,
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong while adding the blog.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

        public function updatecoachBlog(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|exists:master_blogs,id',
            'blog_name' => 'nullable|string|max:255',
            'blog_content' => 'nullable|string',
            'blog_image' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $blog = Blog::where('coach_id', Auth::id())->find($request->id);

            if (!$blog) {
                return response()->json([
                    'success' => false,
                    'message' => 'Blog not found.',
                ], 404);
            }

            if ($request->blog_name) {
                $blog->blog_name = $request->blog_name;
            }

            if ($request->blog_content) {
                $blog->blog_content = $request->blog_content;
            }
                $blog->is_active = $request->is_active ?? 0;

            if ($request->hasFile('blog_image')) {

                if ($blog->blog_image && file_exists(public_path('uploads/blog_files/' . $blog->blog_image))) {
                    unlink(public_path('uploads/blog_files/' . $blog->blog_image));
                }

                $blog_imageName = time() . '_' . uniqid() . '.' . $request->blog_image->getClientOriginalExtension();
                $request->blog_image->move(public_path('uploads/blog_files'), $blog_imageName);
                $blog->blog_image = $blog_imageName;
            }

            $blog->save();

            return response()->json([
                'success' => true,
                'message' => 'Blog updated successfully.',
                'data' => $blog,
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong while updating the blog.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

        public function deletecoachBlog(Request $request)
    {
        try {
            $blog = Blog::where('coach_id', Auth::id())->find($request->id);

            if (!$blog) {
                return response()->json([
                    'success' => false,
                    'message' => 'Blog not found.',
                ], 404);
            }

            if ($blog->blog_image && file_exists(public_path('uploads/blog_files/' . $blog->blog_image))) {
                unlink(public_path('uploads/blog_files/' . $blog->blog_image));
            }

            $blog->delete();

            return response()->json([
                'success' => true,
                'message' => 'Blog deleted successfully.',
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong while deleting the blog.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }


    public function getcoachBlog(Request $request)
    {
        try {
            $perPage = $request->input('per_page', 5);

            $blogs = Blog::where('coach_id', Auth::id())
               ->orderBy('id', 'DESC')
                ->paginate($perPage);

            return response()->json([
                'success' => true,
                'message' => 'Blogs retrieved successfully.',
                'data' => $blogs->items(),
                'pagination' => [
                    'request_count' => $blogs->total(),
                    'total'        => $blogs->total(),
                    'per_page'     => $blogs->perPage(),
                    'current_page' => $blogs->currentPage(),
                    'last_page'    => $blogs->lastPage(),
                    'from'         => $blogs->firstItem(),
                    'to'           => $blogs->lastItem(),
                ],
            ], 200);

        } catch (\Exception $e) {

            return response()->json([
                'success' => false,
                'message' => 'Something went wrong while retrieving blogs.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function getBlogDetails(Request $request)
    {
        try {
            $id = $request->id;
            $blog = Blog::where('is_active', 1)->find($id);

            if (!$blog) {
                return response()->json([
                    'success' => false,
                    'message' => 'Blog not found.',
                ], 404);
            }

            return response()->json([
                'success' => true,
                'message' => 'Blog details retrieved successfully.',
                'data' => $blog,
            ], 200);

        } catch (\Exception $e) {

            return response()->json([
                'success' => false,
                'message' => 'Something went wrong while retrieving blog details.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function statuscoachBlog(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|exists:master_blogs,id',
            'status' => 'required|in:0,1', 
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $blog = Blog::find($request->id);

            $blog->is_active = $request->status;
            $blog->save();

            return response()->json([
                'success' => true,
                'message' => 'Blog status updated successfully.',
                'data' => $blog,
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong while updating the blog status.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

       public function getFrontcoachBlog(Request $request)
    {
        try {
                //   $validator = Validator::make($request->all(), [
                //         'coach_id' => 'required|exists:master_blogs,coach_id',
                //     ]);

                //     if ($validator->fails()) {
                //         return response()->json([
                //             'success' => false,
                //             'message' => 'Validation failed.',
                //             'errors' => $validator->errors(),
                //         ], 422);
                //     }

            $perPage = $request->input('per_page', 10);

            $blogs = Blog::where('coach_id', $request->coach_id)
                       ->orderBy('created_at', 'desc')
                       ->where('is_active', 1)
                       ->paginate($perPage);

            return response()->json([
                'success' => true,
                'message' => 'Blogs retrieved successfully.',
                'data' => $blogs->items(),
                'pagination' => [
                    'request_count' => $blogs->total(),
                    'total'        => $blogs->total(),
                    'per_page'     => $blogs->perPage(),
                    'current_page' => $blogs->currentPage(),
                    'last_page'    => $blogs->lastPage(),
                    'from'         => $blogs->firstItem(),
                    'to'           => $blogs->lastItem(),
                ],
            ], 200);

        } catch (\Exception $e) {

            return response()->json([
                'success' => false,
                'message' => 'Something went wrong while retrieving blogs.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }    


    
        public function recentCoachActivitylog(Request $request)
        {
            //test
           $coach = User::where('id', Auth::id())
            ->where('user_type', 3)
            ->first();

            if (!$coach) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized or invalid user type.'
                ], 403);
            }
            $coach_id = $coach->id;

            try {
                $latestBooking = BookingPackages::with(['user', 'coachPackage'])
                    ->where('coach_id', $coach_id)
                    ->whereHas('user', function ($query) {
                        $query->where('user_type', 2)
                            ->where('email_verified', 1)
                            ->where('user_status', 1)
                            ->where('is_deleted', 0);
                            // ->where('is_verified', 1);
                    })
                    ->whereHas('coachPackage', function ($query) {
                        $query->where('package_status', 1)
                            ->where('is_deleted', 0);
                    })
                    ->latest('id') 
                    ->first();


                $coachingrequest = CoachingRequest::with(['user'])
                    ->where('coach_id', $coach_id)
                    ->latest('id')
                    ->first();

                   $activities = [];

                    if ($coachingrequest && $coachingrequest->user) {
                        $activities[] = [
                            'message' => "{$coachingrequest->user->first_name} {$coachingrequest->user->last_name} sent you a coaching request",
                            'time_ago' => $coachingrequest->created_at->diffForHumans(),
                        ];
                    }

                    if ($latestBooking && $latestBooking->coachPackage && $latestBooking->user) {
                        $activities[] = [
                            'message' => "{$latestBooking->user->first_name} {$latestBooking->user->last_name} booked your package '{$latestBooking->coachPackage->title}'",
                            'time_ago' => $latestBooking->created_at->diffForHumans(),
                        ];
                    }


                return response()->json([
                    'success' => true,
                    'message' => 'Coach activities fetched successfully',
                    'activities' => $activities
                ]);
            } catch (\Exception $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Something went wrong while fetching latest data.',
                    'error' => $e->getMessage(),
                ], 500);
            }
        }

    public function TopindustryInsights(Request $request)
    {
        $coach = User::where('id', Auth::id())
            ->where('user_type', 3)
            ->first();

        if (!$coach) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized or invalid user type.'
            ], 403);
        }

        $coach_id = $coach->id;

        try {
            $insights = BookingPackages::with('coachPackage:id,title')
                ->where('coach_id', $coach_id)
                ->select('package_id', DB::raw('COUNT(*) as total_bookings'))
                ->groupBy('package_id')
                ->orderBy('total_bookings', 'DESC')
                ->take(3)
                ->get()
                ->map(function ($item) {
                    return [
                        'package_id' => $item->package_id,
                        'services' => $item->coachPackage ? $item->coachPackage->title : null,
                        'total_bookings' => $item->total_bookings,
                    ];
                });

            return response()->json([
                'success' => true,
                'message' => 'Top industry insights fetched successfully',
                'data' => $insights
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong while fetching industry insights.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function statusServicepackage(Request $request)
        {
            $validator = Validator::make($request->all(), [
                'id' => 'required|exists:user_service_packages,id',
                'package_status' => 'required|in:0,1,2', 
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed.',
                    'errors' => $validator->errors(),
                ], 422);
            }

            $package = UserServicePackage::where('id', $request->id)
                        ->where('coach_id', Auth::id())
                        ->first();

                    if (!$package) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Unauthorized: You cannot update this package.',
                        ], 403);
                    }
            try {
                $package = UserServicePackage::find($request->id);

                $package->update([
                'package_status' => $request->package_status
            ]);

                $package->save();

                return response()->json([
                    'success' => true,
                    'message' => 'package status updated successfully.',
                    'data' => $package,
                ], 200);

            } catch (\Exception $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Something went wrong while updating the package status.',
                    'error' => $e->getMessage(),
                ], 500);
            }
        }

        public function getFeaturedcoachBlog(Request $request)
        {
            try {

                $perPage = $request->input('per_page', 9);

                $blogs = Blog::whereHas('coach', function ($q) {
                        $q->where('is_featured', 1);
                    })
                    ->where('is_active', 1)
                    ->orderBy('created_at', 'desc')
                    ->paginate($perPage);

                return response()->json([
                    'success' => true,
                    'message' => 'Featured Coach Blogs retrieved successfully.',
                    'data' => $blogs->items(),
                    'pagination' => [
                        'request_count' => $blogs->total(),
                        'total'        => $blogs->total(),
                        'per_page'     => $blogs->perPage(),
                        'current_page' => $blogs->currentPage(),
                        'last_page'    => $blogs->lastPage(),
                        'from'         => $blogs->firstItem(),
                        'to'           => $blogs->lastItem(),
                    ],
                ], 200);

            } catch (\Exception $e) {

                return response()->json([
                    'success' => false,
                    'message' => 'Something went wrong while retrieving blogs.',
                    'error' => $e->getMessage(),
                ], 500);
            }
        }


        public function coachSendMessage(Request $request)
    {
        $coach = Auth::user(); 

        if (!$coach) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $request->validate([
            'message' => 'required'
        ], [
            'message.required' => 'Message is required.'
        ]);


         $admin = User::where('user_type', 1)->first();


        $message = AdminCoachChat::create([
            'sender_id' => $coach->id,
            'sender_type' => 'coach',
            'receiver_id'   => $admin->id,
            'receiver_type' => 'admin', 
            'message' => $request->message ?? '',
            'is_read' => 0,
        ]);

        // Broadcast event
        broadcast(new AdminMessageSent($message))->toOthers();

        return response()->json([
            'status' => 'Message sent!',
            'message' => $message
        ]);
    }

    public function getCoachMessages(Request $request)
    {
        $coach = Auth::user();

        if (!$coach) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $admin = User::where('user_type', 1)->first();

        if (!$admin) {
            return response()->json(['error' => 'Admin not found'], 404);
        }

        AdminCoachChat::where('sender_id', $admin->id)
            ->where('receiver_id', $coach->id)
            ->where('is_read', 0)
            ->update(['is_read' => 1]);

        $messages = AdminCoachChat::where(function ($q) use ($coach, $admin) {
                $q->where('sender_id', $coach->id)
                ->where('receiver_id', $admin->id);
            })
            ->orWhere(function ($q) use ($coach, $admin) {
                $q->where('sender_id', $admin->id)
                ->where('receiver_id', $coach->id);
            })
            ->orderBy('created_at', 'asc')
            ->get();

        return response()->json([
            'status' =>'coach message get successfully',
            'admin_image' => $admin->profile_image ? url('public/uploads/blog_files/' . $admin->profile_image) : '',
            'messages' => $messages
        ]);
    }


    public function getCoachUnreadCount(Request $request)
    {
        $coach = Auth::user();

        if (!$coach) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $admin = User::where('user_type', 1)->first();

        if (!$admin) {
            return response()->json(['error' => 'Admin not found'], 404);
        }

        // Count unread messages sent by admin to coach
        $unreadCount = AdminCoachChat::where('sender_id', $admin->id)
            ->where('receiver_id', $coach->id)
            ->where('is_read', 0)
            ->count();

        return response()->json([
            'status' => 'success',
            'unread_count' => $unreadCount
        ]);
    }

    public function getCoachReviews(Request $request)
    {
        try {

            $review = CoachReview::with(['coach:id,first_name,last_name,profile_image'])
                        ->select('id', 'title', 'description', 'rating', 'designation', 'coach_id')
                         ->where('status', 1)
                        // ->orderBy('rating', 'DESC')
                        ->orderBy('id', 'DESC')
                        ->take(12) 
                        ->get();

            $data = $review->map(function ($item) {
                return [
                    'id'          => $item->id,
                    'title'       => $item->title,
                    'description' => $item->description,
                    'rating'      => $item->rating,
                    'designation'      => $item->designation,
                    'coach_name' => trim(($item->coach->first_name ?? '') . ' ' . ($item->coach->last_name ?? '')),
                    'profile_image' => $item->coach->profile_image
                        ? asset('public/uploads/profile_image/' . $item->coach->profile_image)
                        : null,
                ];
            });

            return response()->json([
                'success' => true,
                'message' => 'Review retrieved successfully.',
                'data' => $data
            ], 200);

        } catch (\Exception $e) {

            return response()->json([
                'success' => false,
                'message' => 'Something went wrong while retrieving review.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }





}
