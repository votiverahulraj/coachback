<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\UserSubscription;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserPaymentMethod;
use Stripe\Stripe;

class RetryRenewals extends Command
{
    protected $signature = 'app:retry-renewals';
    protected $description = 'Retry failed subscription renewals within grace period';

    public function handle()
    {
        Stripe::setApiKey(env('STRIPE_SECRET'));

        $now = now();
        $subs = UserSubscription::where('is_active', 1)
            ->where('failed_attempts', 1)
            ->where('retry_until', '>=', $now)
            ->get();

        foreach ($subs as $sub) {
            $user = User::find($sub->user_id);
            if (!$user) continue;

            $defaultPM = UserPaymentMethod::where('user_id', $user->id)
                ->where('is_default', 1)
                ->first();

            if (!$defaultPM) {
                $sub->renewal_status = 'manual_pending';
                $sub->save();
                continue;
            }

            $plan = Subscription::find($sub->plan_id);
            if (!$plan) continue;

            try {
                $intent = \Stripe\PaymentIntent::create([
                    'customer'       => $user->stripe_customer_id,
                    'amount'         => $plan->plan_amount * 100,
                    'currency'       => 'usd',
                    'payment_method' => $defaultPM->stripe_payment_method_id,
                    'off_session'    => true,
                    'confirm'        => true,
                ]);

                if ($intent->status === 'succeeded') {
                    app('App\Console\Commands\AutoRenewSubscriptions')->renewSuccess($sub, $intent, $plan);
                } else {
                    $sub->renewal_status = 'manual_pending';
                    $sub->save();
                }

            } catch (\Exception $e) {
                $sub->renewal_status = 'manual_pending';
                $sub->save();
            }
        }
    }
}
