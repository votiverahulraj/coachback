<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BookingPackages;
use App\Models\Message;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserServicePackage;
use App\Models\UserSubscription;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Mail;
use Stripe\Checkout\Session as CheckoutSession;
use Stripe\PaymentIntent;
use Stripe\Stripe;
use App\Events\MessageSent;
use App\Models\UserPaymentMethod;

class StripeController extends Controller
{


    public function payServicePackages(Request $request)
    {
        try {
            set_time_limit(300);

            Stripe::setApiKey(env('STRIPE_SECRET'));

            $user = Auth::user();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated.',
                ], 401);
            }

            $coachPackage = UserServicePackage::find($request->package_id);
            if (!$coachPackage) {
                return response()->json([
                    'success' => false,
                    'message' => 'Package not found.',
                ]);
            }

            $currency = $coachPackage->currency ?? 'usd';

            // Stripe requires amount in cents (except some currencies like XOF, JPY, etc.)
            if (in_array(strtoupper($currency), ['XOF', 'JPY'])) {
                $amountInCents = intval($total_amount);
            } else {
                $amountInCents = intval($coachPackage->price * 100);
            }

            $slotDateTimeString = json_encode($request->slot_date_time);
            // echo $amountInCents;die;
            // Create Checkout Session
            $session = CheckoutSession::create([
                'payment_method_types' => ['card'],
                'line_items' => [[
                    'price_data' => [
                        'currency' => $currency,
                        'product_data' => [
                            'name' => $coachPackage->title ?? 'Service Package',
                        ],
                        'unit_amount' => $amountInCents,
                    ],
                    'quantity' => 1,
                ]],
                'mode' => 'payment',
                'payment_intent_data' => [
                    'metadata' => [
                        'user_id'    => $user->id,
                        'coach_id'   => $coachPackage->coach_id,
                        'package_id' => $request->package_id,
                        'slot_date_time' => $slotDateTimeString,
                        'amount'     => $coachPackage->price,
                    ],
                ],
                'success_url' => url('/api/stripe/packages/success/{CHECKOUT_SESSION_ID}'),
                'cancel_url'  => url('/api/stripe/packages/cancel'),
            ]);


            return response()->json([
                'success'      => true,
                'redirect_url' => $session->url,
                'session_id'   => $session->id,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function userPackageSuccess($session_id)
    {
        Stripe::setApiKey(env('STRIPE_SECRET'));

        try {
            // Retrieve session + payment intent
            $session = CheckoutSession::retrieve($session_id);
            $paymentIntent = \Stripe\PaymentIntent::retrieve($session->payment_intent);
            $metadata = $paymentIntent->metadata;

            if ($paymentIntent->status === 'succeeded') {

                // Save transaction
                $charge = null;
                if (!empty($paymentIntent->charges) && !empty($paymentIntent->charges->data)) {
                    $charge = $paymentIntent->charges->data[0];
                }
                $transaction =  Transaction::create([
                    'user_id'      => $metadata->user_id,
                    'coach_id'     => $metadata->coach_id,
                    'package_id'   => $metadata->package_id,
                    'booking_name' => $coachPackage->title ?? 'Service Package',
                    'amount'       => $metadata->amount,
                    'currency'     => $metadata->currency ?? 'usd',
                    'status'       => $paymentIntent->status,
                    'payment_id'    => $paymentIntent->id,
                    'responce_text' => "No response text available",
                    'payment_method_id' => $paymentIntent->payment_method,
                    'txn_id'       => $charge ? $charge->id : null,
                    'txn_date'     => $charge ? Carbon::createFromTimestamp($charge->created)->toDateTimeString() : now(),
                ]);

                $transactionId = $transaction->id;
                // Decode slot date & time JSON (from metadata)
                $slotDateTime = json_decode($metadata->slot_date_time, true);
                $coachPackage = UserServicePackage::find($metadata->package_id);
                $savedSlots = [];

                if (!empty($slotDateTime) && is_array($slotDateTime)) {
                    foreach ($slotDateTime as $slot) {
                        $session_date_start = $slot[0] ?? null; // date
                        $slot_time_start    = $slot[1] ?? null; // time

                        if (!$session_date_start || !$slot_time_start) {
                            continue; // skip invalid
                        }

                        $startDateTime = \Carbon\Carbon::parse($session_date_start . ' ' . $slot_time_start);
                        $endDateTime   = (clone $startDateTime)->addMinutes($coachPackage->session_duration_minutes);

                        $booking = new BookingPackages();
                        $booking->package_id         = $metadata->package_id;
                        $booking->coach_id           = $metadata->coach_id;
                        $booking->txn_id             = $transactionId;
                        $booking->user_id            = $metadata->user_id;
                        $booking->session_date_start = $session_date_start;
                        $booking->session_date_end   = $session_date_start;
                        $booking->slot_time_start    = $slot_time_start;
                        $booking->slot_time_end      = $endDateTime->format('H:i');
                        $booking->amount             = $metadata->amount;
                        $booking->delivery_mode      = $coachPackage->delivery_mode ?? null;
                        $booking->save();

                        $savedSlots[] = $booking->id;
                    }
                }


                // Send message after booking start

                $package_name = $coachPackage->title ?? 'Service Package';
                $document = $coachPackage->delivery_mode_detail ?? 'Document';

                // Fetch coach name
                $coach = User::select('first_name', 'last_name')->find($metadata->coach_id);
                $coach_name = $coach ? ($coach->first_name . ' ' . $coach->last_name) : 'Coach';

                // Format session date & time
                $date = Carbon::parse($booking->session_date_start)->format('l, F j'); // e.g., Saturday, July 13
                $start_time = Carbon::parse($booking->slot_time_start)->format('g:i A'); // e.g., 10:00 AM
                // $end_time = Carbon::parse($booking->slot_time_end)->format('g:i A');     // e.g., 11:00 AM

                // Final message
                $message_content = "<h6>{$package_name} Start Package With {$coach_name}</h6><p>{$date}, {$start_time} (GMT+8)</p>";

               $message = Message::create([
                    'sender_id'    => $metadata->user_id,
                    'receiver_id'  => $metadata->coach_id,
                    'message'      => $message_content,
                    'document'      => $document,
                    'document_type'     => "link",
                    'is_read'      => 0,
                    'message_type' => 3,
                ]);

                 broadcast(new MessageSent($message))->toOthers();

                // Send message after booking end



                $redirectUrl = env('FRONTEND_URL') . '/user/booking/confirm';

                return redirect()->away($redirectUrl . '?' . 'txn_id=' . $paymentIntent->id);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Payment not completed: ' . $paymentIntent->status,
                ]);
            }
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Stripe error: ' . $e->getMessage(),
            ]);
        }
    }



    public function PayCoachSubcriptionPlan(Request $request)
    {
        try {
            set_time_limit(300);

            Stripe::setApiKey(env('STRIPE_SECRET'));

            $user = Auth::user();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated.',
                ], 401);
            }

            // $coachPackage = Subscription::find($request->plan_id);

            $coachPackage = Subscription::where('is_deleted', 0)
                ->where('id', $request->plan_id)
                ->where('is_active', 1)
                ->first();

            if (!$coachPackage) {
                return response()->json([
                    'success' => false,
                    'message' => 'plan not found.',
                ]);
            }

            // if ($coachPackage->duration_unit == 1) {
            //     $expirationDate = now()->addDays($coachPackage->plan_duration);
            // } elseif ($coachPackage->duration_unit == 2) {
            //     $expirationDate = now()->addMonths($coachPackage->plan_duration);
            // } elseif ($coachPackage->duration_unit == 3) {
            //     $expirationDate = now()->addYears($coachPackage->plan_duration);
            // }

            $startDate = Carbon::now();
            if ($coachPackage->duration_unit == 1) {
                $duration_unit='Daily';
                $expirationDate = $startDate->copy()->addDays($coachPackage->plan_duration);
            } elseif ($coachPackage->duration_unit == 2) {
                $duration_unit='Monthly';
                $expirationDate = $startDate->copy()->addMonths($coachPackage->plan_duration);
            } elseif ($coachPackage->duration_unit == 3) {
                $duration_unit='Yearly';
                $expirationDate = $startDate->copy()->addYears($coachPackage->plan_duration);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid duration unit.',
                ]);
            }


            $session = CheckoutSession::create([
                'payment_method_types' => ['card'],
                'line_items' => [[
                    'price_data' => [
                        'currency' => 'usd',
                        'product_data' => [
                            'name' => $coachPackage->plan_name ?? 'Coach Package',
                        ],
                        'unit_amount' => $coachPackage->plan_amount * 100,
                    ],
                    'quantity' => 1,
                ]],
                'mode' => 'payment',
                'payment_intent_data' => [
                    'metadata' => [
                        'user_id'    => $user->id,
                        'coach_name'    => $user->first_name . ' ' . $user->last_name,
                        'plan_id' => $request->plan_id,
                        'start_date' =>  now(),
                        'end_date' =>  $expirationDate,
                        'amount'     => $coachPackage->plan_amount,
                        'plan_name'     => $coachPackage->plan_name,
                        'duration_unit'     => $duration_unit,
                        'plan_content'     => $coachPackage->plan_content,
                    ],
                ],
                'success_url' => url('/api/stripe/Coachpackages/success/{CHECKOUT_SESSION_ID}'),
                'cancel_url'  => url('/api/stripe/packages/cancel'),
            ]);


            return response()->json([
                'success'      => true,
                'redirect_url' => $session->url,
                'session_id'   => $session->id,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function CoachPackageSuccess($session_id)
    {
        Stripe::setApiKey(env('STRIPE_SECRET'));

        try {
            $session = CheckoutSession::retrieve($session_id);
            $paymentIntent = \Stripe\PaymentIntent::retrieve($session->payment_intent);
            $metadata = $paymentIntent->metadata;

            $paymentMethod = \Stripe\PaymentMethod::retrieve($paymentIntent->payment_method);
            $paymentType = $paymentMethod->card->brand;
            $last4 = $paymentMethod->card->last4;
            $paymentMethodType = $paymentMethod->type;

            if ($paymentIntent->status === 'succeeded') {

         UserSubscription::where('user_id', $metadata->user_id)->update(['is_active' => 0]);

                $UserSubscription =  UserSubscription::create([
                    'user_id'      => $metadata->user_id,
                    'coach_name'      => $metadata->coach_name,
                    'plan_id'   => $metadata->plan_id,
                    'amount'       => $metadata->amount,
                    'plan_name'       => $metadata->plan_name,
                    'duration_unit'       => $metadata->duration_unit,
                    'plan_content'       => $metadata->plan_content,
                    'start_date'       => $metadata->start_date,
                    'end_date'       => $metadata->end_date,
                    'txn_id'    => $paymentIntent->id,
                    'payment_method' => $paymentMethodType,
                    'payment_type'   => $paymentType,
                    'payment_last4'   => $last4,
                    'is_active'      => 1,

                ]);

                $paymentHistory = DB::table('user_subscription')
                    ->where('id', $UserSubscription->id)
                    ->first();

                $pdf = Pdf::loadView('pdf.coach_payment_history', [
                    'paymentHistory' => $paymentHistory,
                ]);


                $folderPath = public_path('pdf/coach_payment_history');

                if (!file_exists($folderPath)) {

                    mkdir($folderPath, 0777, true);
                }


                $pdfFileName = 'coach_payment_history_' . $UserSubscription->id . '.pdf';

                $pdfFullPath = $folderPath . '/' . $pdfFileName;

                file_put_contents($pdfFullPath, $pdf->output());

                $pdfUrl = asset('pdf/coach_payment_history_/' . $pdfFileName);



                // dd('ok');

                $redirectUrl = env('FRONTEND_URL') . '/coach/subscription-plan';

                return redirect()->away($redirectUrl . '?' . 'txn_id=' . $paymentIntent->id);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Payment not completed: ' . $paymentIntent->status,
                ]);
            }
        } catch (\Exception $e) {
            dd($e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Stripe error: ' . $e->getMessage(),
            ]);
        }
    }
	
	public function createSetupIntent(Request $request)
    {
        $user = Auth::user();

        Stripe::setApiKey(env('STRIPE_SECRET'));

        // ensure stripe customer exists
        if (!$user->stripe_customer_id) {
            $customer = \Stripe\Customer::create([
                'email' => $user->email,
                'name'  => $user->first_name . ' ' . $user->last_name,
            ]);

            $user->stripe_customer_id = $customer->id;
            $user->save();
        }

        $intent = \Stripe\SetupIntent::create([
            'customer' => $user->stripe_customer_id,
            'payment_method_types' => ['card']
        ]);

        return response()->json([
            'client_secret' => $intent->client_secret
        ]);
    }

    public function storePaymentMethod(Request $request)
    {
        $user = Auth::user();
        Stripe::setApiKey(env('STRIPE_SECRET'));

        $pm = \Stripe\PaymentMethod::retrieve($request->payment_method_id);

        // attach to customer if not already
        if ($pm->customer !== $user->stripe_customer_id) {
			$pm->attach(['customer' => $user->stripe_customer_id]);
		}

        // get card details
        $card = $pm->card;

        // check if user has default
        $hasDefault = UserPaymentMethod::where('user_id', $user->id)->where('is_default', 1)->exists();

        $saved = UserPaymentMethod::create([
            'user_id' => $user->id,
            'stripe_payment_method_id' => $pm->id,
            'brand' => $card->brand,
            'last4' => $card->last4,
            'exp_month' => $card->exp_month,
            'exp_year' => $card->exp_year,
            'is_default' => $hasDefault ? 0 : 1
        ]);

        // if no default, also set in Stripe
        if (!$hasDefault) {
            \Stripe\Customer::update(
                $user->stripe_customer_id,
                ['invoice_settings' => ['default_payment_method' => $pm->id]]
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Card saved',
            'data' => $saved
        ]);
    }

    public function setDefault(Request $request)
    {
        $user = Auth::user();
        Stripe::setApiKey(env('STRIPE_SECRET'));

        UserPaymentMethod::where('user_id', $user->id)->update(['is_default' => 0]);

        UserPaymentMethod::where('user_id', $user->id)
            ->where('stripe_payment_method_id', $request->payment_method_id)
            ->update(['is_default' => 1]);

        \Stripe\Customer::update(
            $user->stripe_customer_id,
            [
                'invoice_settings' => [
                    'default_payment_method' => $request->payment_method_id
                ]
            ]
        );

        return response()->json(['success' => true]);
    }

    public function remove($pmId)
	{
		$user = Auth::user();

		$method = UserPaymentMethod::where('user_id', $user->id)
			->where('stripe_payment_method_id', $pmId)
			->first();

		if (!$method) {
			return response()->json(['success' => false, 'message' => 'Card not found']);
		}

		if ($method->is_default) {
			return response()->json(['success' => false, 'message' => 'Cannot delete default card']);
		}

		Stripe::setApiKey(env('STRIPE_SECRET'));

		try {
			$pm = \Stripe\PaymentMethod::retrieve($pmId);
			$pm->detach();
		} catch (\Exception $e) {
			return response()->json([
				'success' => false,
				'message' => 'Stripe error: ' . $e->getMessage(),
			], 400);
		}

		$method->delete();

		return response()->json(['success' => true, 'message' => 'Card removed']);
	}


    public function list()
    {
        $user = Auth::user();

        $cards = UserPaymentMethod::where('user_id', $user->id)
            ->orderBy('is_default', 'DESC')
            ->get();

        return response()->json(['success' => true, 'cards' => $cards]);
    }
	
	public function manualRenew(Request $request)
	{
		$user = Auth::user();
		if (!$user) {
			return response()->json(['success' => false, 'message' => 'Not Authenticated'], 401);
		}

		$subId = $request->subscription_id;
		$sub = UserSubscription::find($subId);

		if (!$sub || $sub->user_id != $user->id) {
			return response()->json(['success' => false, 'message' => 'Subscription not found']);
		}

		if ($sub->is_active == 1) {
			return response()->json(['success' => false, 'message' => 'Subscription already active']);
		}

		Stripe::setApiKey(env('STRIPE_SECRET'));

		$defaultPM = UserPaymentMethod::where('user_id', $user->id)
			->where('is_default', 1)
			->first();

		if (!$defaultPM) {
			return response()->json([
				'success' => false,
				'message' => 'Please add and set default card before renewing'
			]);
		}

		// get latest plan details
		$plan = Subscription::find($sub->plan_id);
		if (!$plan || !$plan->is_active) {
			return response()->json(['success' => false, 'message' => 'Plan unavailable. Contact support']);
		}

		$amount = $plan->plan_amount * 100; // cents

		try {
			$intent = \Stripe\PaymentIntent::create([
				'customer'       => $user->stripe_customer_id,
				'amount'         => $amount,
				'currency'       => 'usd',
				'payment_method' => $defaultPM->stripe_payment_method_id,
				'off_session'    => false,
				'confirm'        => true,
			]);

			if ($intent->status == 'succeeded') {
				return $this->manualRenewSuccess($sub, $intent, $plan);
			} else {
				return response()->json([
					'success' => false,
					'message' => 'Payment failed: ' . $intent->status
				]);
			}

		} catch (\Exception $e) {
			return response()->json([
				'success' => false,
				'message' => $e->getMessage()
			]);
		}
	}
	
	private function manualRenewSuccess($sub, $intent, $plan)
	{
		$sub->renewal_status = 'active';
		$sub->failed_attempts = 0;
		$sub->is_active = 0;
		$sub->save();

		$paymentMethod = \Stripe\PaymentMethod::retrieve($intent->payment_method);
		$last4 = $paymentMethod->card->last4;
		$type  = $paymentMethod->card->brand;

		$start = now()->addDay()->startOfDay();

		if ($plan->duration_unit == 1) {
			$duration_unit='Daily';
			$end = $start->copy()->addDays($plan->plan_duration);
		} elseif ($plan->duration_unit == 2) {
			$duration_unit='Monthly';
			$end = $start->copy()->addMonths($plan->plan_duration);
		} elseif ($plan->duration_unit == 3) {
			$duration_unit='Yearly';
			$end = $start->copy()->addYears($plan->plan_duration);
		} else {
			return response()->json([
				'success' => false,
				'message' => 'Invalid duration unit.',
			]);
		}

		$newSub = UserSubscription::create([
			'user_id'        => $sub->user_id,
			'plan_id'        => $plan->id,
			'amount'         => $plan->plan_amount,
			'plan_name'      => $plan->plan_name,
			'duration_unit'  => $plan->duration_unit,
			'plan_content'   => $plan->plan_content,
			'start_date'     => $start,
			'end_date'       => $end,
			'auto_renew'     => $sub->auto_renew,
			'is_active'      => 1,
			'txn_id'         => $intent->id,
			'payment_last4'  => $last4,
			'payment_method' => 'card',
			'payment_type'   => $type,
		]);

		$paymentHistory = DB::table('user_subscription')
			->where('id', $newSub->id)
			->first();

		$pdf = Pdf::loadView('pdf.coach_payment_history', [
			'paymentHistory' => $paymentHistory,
		]);

		$folderPath = public_path('pdf/coach_payment_history');
		if (!file_exists($folderPath)) mkdir($folderPath, 0777, true);

		$fileName = 'coach_payment_history_' . $newSub->id . '.pdf';
		file_put_contents($folderPath . '/' . $fileName, $pdf->output());

		return response()->json([
			'success' => true,
			'message' => 'Manual renewal successful',
			'receipt' => asset('pdf/coach_payment_history/' . $fileName),
		]);
	}

	public function toggleAutoRenew(Request $request)
	{
		$user = Auth::user();

		$request->validate([
			'auto_renew' => 'required|boolean'
		]);

		$activeSub = UserSubscription::where('user_id', $user->id)
			->where('is_active', 1)
			->first();

		if (!$activeSub) {
			return response()->json([
				'success' => false,
				'message' => 'No active subscription found'
			]);
		}

		$activeSub->auto_renew = $request->auto_renew ? 1 : 0;
		$activeSub->save();

		return response()->json([
			'success' => true,
			'auto_renew' => $activeSub->auto_renew,
			'message' => $activeSub->auto_renew ? 'Auto-renew enabled' : 'Auto-renew disabled'
		]);
	}
}
