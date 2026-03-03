<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\UserSubscription;
use App\Models\Subscription;
use App\Models\UserPaymentMethod;
use App\Models\User;
use Stripe\Stripe;

class AutoRenewSubscriptions extends Command
{
    protected $signature = 'app:auto-renew-subscriptions';
    protected $description = 'Auto renew active subscriptions';

    public function handle()
    {
        Stripe::setApiKey(env('STRIPE_SECRET'));

        $today = now()->startOfDay();

        $subs = UserSubscription::where('is_active', 1)
            ->where('auto_renew', 1)
            ->whereDate('end_date', $today)
            ->where('failed_attempts', 0)
            ->get();

        foreach ($subs as $sub) {
            $user = User::find($sub->user_id);
            if (!$user || !$user->stripe_customer_id) {
                continue;
            }

            $defaultPM = UserPaymentMethod::where('user_id', $user->id)
                ->where('is_default', 1)
                ->first();

            if (!$defaultPM) {
                $this->failAttempt($sub, 'No payment method');
                continue;
            }

            // get updated plan info
            $plan = Subscription::find($sub->plan_id);
            if (!$plan || !$plan->is_active) {
                $this->failAttempt($sub, 'Plan unavailable');
                continue;
            }

            $amount = $plan->plan_amount * 100; // cents

            try {
                $intent = \Stripe\PaymentIntent::create([
                    'customer'       => $user->stripe_customer_id,
                    'amount'         => $amount,
                    'currency'       => 'usd',
                    'payment_method' => $defaultPM->stripe_payment_method_id,
                    'off_session'    => true,
                    'confirm'        => true,
                ]);

                if ($intent->status === 'succeeded') {
                    $this->renewSuccess($sub, $intent, $plan);
                } else {
                    $this->failAttempt($sub, $intent->status);
                }

            } catch (\Exception $e) {
                $this->failAttempt($sub, $e->getMessage());
            }
        }
    }

    private function failAttempt($sub, $reason)
    {
        $sub->failed_attempts = 1;
        $sub->last_attempt_at = now();
        $sub->retry_until = now()->addDay()->endOfDay();
        $sub->renewal_status = 'retrying';
        $sub->save();
    }

    private function renewSuccess($sub, $intent, $plan)
    {
        // deactivate old
        $sub->is_active = 0;
        $sub->renewal_status = 'active';
        $sub->failed_attempts = 0;
        $sub->save();

        // new start date is +1 Day
        $start = now()->addDay()->startOfDay();

        // apply updated duration from plan table
        if ($plan->duration_unit == 1) {
            $end = $start->copy()->addDays($plan->plan_duration);
        } elseif ($plan->duration_unit == 2) {
            $end = $start->copy()->addMonths($plan->plan_duration);
        } else {
            $end = $start->copy()->addYears($plan->plan_duration);
        }

        UserSubscription::create([
            'user_id'        => $sub->user_id,
            'plan_id'        => $plan->id,
            'amount'         => $plan->plan_amount,
            'plan_name'      => $plan->plan_name,
            'duration_unit'  => $plan->duration_unit,
            'plan_content'   => $plan->plan_content,
            'start_date'     => $start,
            'end_date'       => $end,
            'auto_renew'     => 1,
            'is_active'      => 1,
            'txn_id'         => $intent->id,
            'payment_last4'  => $sub->payment_last4,
            'payment_method' => 'card',
            'payment_type'   => $sub->payment_type,
        ]);
    }
}
