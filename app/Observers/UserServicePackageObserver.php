<?php

namespace App\Observers;

use App\Models\UserServicePackage;
use App\Services\CoachMatchingService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;

class UserServicePackageObserver
{
    /**
     * Fires on BOTH create & update
     */
    public function saved(UserServicePackage $package): void
    {
		Log::info('Package observer fired', [
            'package_id' => $package->id,
            'coach_id'   => $package->coach_id,
        ]);
        $coach = $package->user; // relationship must exist

        // Dispatch async (non-blocking)
        dispatch(function () use ($coach) {
            app(CoachMatchingService::class)->updateCoachEmbedding($coach);
        });
    }
}
