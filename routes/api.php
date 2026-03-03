<?php

use App\Http\Controllers\Api\ActivityLogController;
use App\Http\Controllers\Api\CalendarBookingController;
use App\Http\Controllers\Api\CalendarController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\CochingRequestController;
use App\Http\Controllers\Api\ContactMessageController;
use App\Http\Controllers\Api\FaqController;
use App\Http\Controllers\Api\FavoriteCoachController;
use App\Http\Controllers\Api\GoogleLoginController;
use App\Http\Controllers\Api\GuestController;
use App\Http\Controllers\Api\MasterController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\SendCoachMessageController;
use App\Http\Controllers\Api\ServicePackages;
use App\Http\Controllers\Api\SimilarCoachesController;
use App\Http\Controllers\Api\StripeController;
use App\Http\Controllers\Api\SubscriptionPlanController;
use App\Http\Controllers\Api\SupportRequestController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\UserDashboardController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\Api\CoachMatchingController;
use Illuminate\Support\Facades\Route;



Route::get('/status', function () {
    return response()->json(['status' => 'API is working']);
});
Route::post('/contact-message', [ContactMessageController::class, 'store']);
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);



// Forgot Password.
Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
Route::get('/verify-reset-token/{token}', [AuthController::class, 'verifyResetToken']);
Route::post('/reset-password', [AuthController::class, 'resetPassword']);




//google login
// Route::get('auth/google/callback', [GoogleLoginController::class, 'callback']);
// Route::get('auth/google/redirect/user', [GoogleLoginController::class, 'redirect']);
// Route::get('auth/google/callback/{user_type?}', [GoogleLoginController::class, 'callback'])->name('google.callback');
Route::get('/auth/google/redirect/{userType?}', [GoogleLoginController::class, 'redirect']);
Route::get('/auth/google/callback', [GoogleLoginController::class, 'callback'])->name('google.callback');

Route::post('/featuredCoachList', [AuthController::class, 'featuredCoachList']);
Route::post('/coachlist', [AuthController::class, 'coachlist']);
Route::post('/coachDetails', [AuthController::class, 'coachDetails']);

Route::get('/getallmastercategories', [GuestController::class, 'getallmastercategories']);

Route::post('/getCountries', [GuestController::class, 'getAllCountries']);
Route::post('/getStates/{country_id}', [GuestController::class, 'getStateOfaCountry']);
Route::post('/getCities/{state_id}', [GuestController::class, 'getCitiesOfaState']);
Route::post('/getStatesOrCities', [GuestController::class, 'getStatesOrCities']);

Route::post('/getDeliveryMode', [GuestController::class, 'deliveryAllMode']);
Route::post('/getLanguages', [GuestController::class, 'getAllLanguages']);
Route::post('/ageGroups', [GuestController::class, 'getAllAgeGroup']);
Route::post('/coachingCategories', [GuestController::class, 'getAllCoachingCategories']);
Route::post('/sessionFormats', [GuestController::class, 'getAllSessionFormats']);
Route::post('/priceModels', [GuestController::class, 'getAllPriceModels']);

Route::post('/getCoachType', [GuestController::class, 'getAllCoachType']);
Route::post('/getSubCoachType/{coach_type_id?}', [GuestController::class, 'getAllSubCoachType']);
Route::post('/getAllCoachServices', [GuestController::class, 'getAllCoachServices']);
// Route::post('/getcoachprofile', [AuthController::class, 'getcoachprofile']);


Route::get('/get-privacy-policy', [GuestController::class, 'getPrivacyPolicy']);
Route::get('/get-terms-conditions', [GuestController::class, 'termsAndConditions']);
Route::post('/getCorporate', [GuestController::class, 'getCorporate']);


// VG Routes start
Route::post('/getMasterBudgetRange', [MasterController::class, 'getMasterBudgetRange']);
Route::post('/coachExperienceLevel', [MasterController::class, 'coachExperienceLevel']);
Route::post('/communicationChannels', [MasterController::class, 'communicationChannels']);
Route::post('/urgencyStartDate', [MasterController::class, 'urgencyStartDate']);


Route::get('/getmasterprices', [MasterController::class, 'GetMasterPrices']);
Route::post('/getmasterblogs', [MasterController::class, 'GetMasterBlogs']);
Route::post('/similarcoaches', [SimilarCoachesController::class, 'SimilarCoaches']);
Route::get('/subscriptionplans', [SubscriptionPlanController::class, 'SubscriptionPlans']);
Route::post('/subscriptionplansbyduration', [SubscriptionPlanController::class, 'SubscriptionPlansByDuration']);
Route::get('/getfaqs', [FaqController::class, 'Getfaqs']);

Route::post('/coachCalendarBookingDetails', [CalendarBookingController::class, 'coachCalendarBookingDetails']);
Route::post('/date_time_avalibility', [ServicePackages::class, 'date_time_avalibility']);


// Availble and unavailable data show in calendar
Route::post('/calendar-status', [CalendarBookingController::class, 'calendarStatus']);


// VG Routes end
Route::get('email/changeStatus', [AuthController::class, 'change_user_status']);
Route::post('/getuserservicepackage/{id}', [ServicePackages::class, 'getUserServicePackage']);
Route::post('/getServicePackageById/{coach_id}/{package_id}', [ServicePackages::class, 'getServicePackageById']);
Route::post('/get_AarrayOfServicePackageIds_ByCoachId/{coach_id}', [ServicePackages::class, 'getAarrayOfServicePackageIdsByCoachId']);
Route::post('/getmastercancellationpolicies', [MasterController::class, 'GetMasterCancellationPolicies']);
// Coach Reviews on Frontend
Route::post('/coachReviewsFrontend', [ReviewController::class, 'coachReviewsFrontend']);

//Stripe payment
Route::get('/stripe/packages/success/{session_id}', [StripeController::class, 'userPackageSuccess']);

Route::get('/stripe/Coachpackages/success/{session_id}', [StripeController::class, 'CoachPackageSuccess']);

Route::post('/submit-coach-and-package-views', [UserController::class, 'submitCoachPackageViewsCount']);
Route::get('/getGlobalPartnersList', [MasterController::class, 'getGlobalPartnersList']);
Route::post('/getHomePageSection', [GuestController::class, 'getHomePageSection']);
Route::post('/getAboutPageSection', [CalendarController::class, 'getAboutPageSection']);

Route::post('/showcontactpage', [CalendarController::class, 'showcontactpage']);
Route::get('/getsocialmedia', [CalendarController::class, 'getsocialmedia']);
Route::post('/addnewsletter', [CalendarController::class, 'addnewsletter']);
Route::post('getFrontcoachBlog', [CalendarController::class, 'getFrontcoachBlog']);
Route::post('getFeaturedcoachBlog', [CalendarController::class, 'getFeaturedcoachBlog']);
Route::post('getBlogDetails', [CalendarController::class, 'getBlogDetails']);
Route::post('getCoachReviews', [CalendarController::class, 'getCoachReviews']);

// ==========================================
Route::prefix('coaches')->group(function () {
    Route::post('/match', [CoachMatchingController::class, 'match']);
    Route::get('/list', [CoachMatchingController::class, 'index']);
	// Route::any('/ai-recommendations', [CoachMatchingController::class, 'getRecommendations']);
    Route::middleware('auth:api')->any(
        '/ai-recommendations',
        [CoachMatchingController::class, 'getRecommendations']
    );
});
// ==========================================

Route::middleware('auth:api')->group(function () {
    Route::get('/activity-log', [ActivityLogController::class, 'index']);
    Route::post('/validateToken', [AuthController::class, 'validateToken']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/getuserprofile', [AuthController::class, 'getuserprofile']);
    Route::post('/updateProfile', [AuthController::class, 'updateProfile']);
    Route::post('/updateUserProfile', [AuthController::class, 'updateUserProfile']);
    Route::post('/updateProfileImage', [UserController::class, 'updateProfileImage']);

    // User service package api
    Route::get('/getalluserservicepackage', [ServicePackages::class, 'getAllCoachServicePackage']);  //loggedin coach servicePackege
    //loggedin coach servicePackege
    Route::post('/adduserservicepackage', [ServicePackages::class, 'addServicePackage']);
    Route::post('/getServicePackageByIDForUpdate', [ServicePackages::class, 'getServicePackageByIDForUpdate']);
    Route::post('/update-service-package', [ServicePackages::class, 'updateServicePackage']);
    Route::post('/addPackageRequest', [CochingRequestController::class, 'addPackageRequest']);

    Route::delete('/delete-package', [ServicePackages::class, 'deletePackageRequest']);


    // Master price get api
    Route::get('/getmastersessionformats', [MasterController::class, 'GetMasterSessionFormats']);

    // VG Code login
    Route::post('/coachSendMessage', [SendCoachMessageController::class, 'coachSendMessage']);
    Route::post('/getNotifications', [SendCoachMessageController::class, 'getNotifications']);
    Route::post('/markNotificationAsRead', [SendCoachMessageController::class, 'markNotificationAsRead']);
    Route::post('/AllNotificationsRead', [SendCoachMessageController::class, 'AllNotificationsRead']);



    Route::post('/calendar-status-dashboard', [CalendarBookingController::class, 'calendarStatusDashboard']);


    Route::get('/getuserbookedgoalslist', [AuthController::class, 'getUserBookedGoalsList']);
    Route::get('/getusergoals', [AuthController::class, 'getusergoals']);

    // Favorate coach
    Route::post('/addRemoveCoachFavorite', [FavoriteCoachController::class, 'addRemoveCoachFavorite']);
    Route::get('/coachFavoriteList', [FavoriteCoachController::class, 'coachFavoriteList']);

    Route::post('/addsupportrequest', [SupportRequestController::class, 'AddSupportRequest']);

    // User reviews
    Route::get('/reviews', [ReviewController::class, 'reviews']);
    Route::post('/userReviewSubmit', [ReviewController::class, 'userReviewSubmit']);
    Route::post('/userReviews', [ReviewController::class, 'userReviews']);
    Route::post('/userReviewView', [ReviewController::class, 'userReviewView']);
    Route::put('/userReviewUpdate', [ReviewController::class, 'userReviewUpdate']);
    Route::delete('/userReviewDelete/{id}', [ReviewController::class, 'userReviewDelete']);


    // Coach Reviews
    Route::get('/coachReviewsBackend', [ReviewController::class, 'coachReviewsBackend']);
    Route::post('/coachReplyToUserReview', [ReviewController::class, 'coachReplyToUserReview']);
    Route::post('/coachReviewView', [ReviewController::class, 'coachReviewView']);
    Route::put('/coachReviewStatusUpdate', [ReviewController::class, 'coachReviewStatusUpdate']);



    // Coaching request
    Route::post('/cochingRequestSend', [CochingRequestController::class, 'cochingRequestSend']);
    Route::get('/cochingRequestsListsUserDashboard', [CochingRequestController::class, 'cochingRequestsListsUserDashboard']);

    //coach activities
    Route::post('/getPendingCoaching', [SimilarCoachesController::class, 'getPendingCoaching']);
    Route::post('/getCoachingPackages', [SimilarCoachesController::class, 'getCoachingPackages']);
    Route::post('/getPackagesCompleted', [SimilarCoachesController::class, 'getPackagesCompleted']);
    Route::post('/getPackagesCanceled', [SimilarCoachesController::class, 'getPackagesCanceled']);

    Route::post('/recent-coaching-activities', [SimilarCoachesController::class, 'getRecentCoachingActivities']);

    //chat app
    Route::post('/chat/send', [ChatController::class, 'sendMessage']);
    Route::post('/chat/getMessages', [ChatController::class, 'getMessages']);
    Route::post('/generalCoachChatList', [ChatController::class, 'generalCoachChatList']);

    //Dashboard

    Route::post('/coachDashboard', [UserController::class, 'coachDashboard']);
    Route::post('/coachServicePerformances', [UserController::class, 'coachServicePerformances']);


    Route::post('/user-account-setting-update', [UserController::class, 'userAccountSettingUpdate']);

    Route::get('/at-a-glance-user-dashboard', [UserController::class, 'atAGlaceUserDashboard']);
    Route::get('/user-activity-log', [UserController::class, 'userActivityLog']);

    Route::get('/topSearchedServices', [UserController::class, 'topSearchedServices']);

    //transaction
    Route::post('/transaction_detail', [ServicePackages::class, 'transaction_detail']);

    //stripePayment
    Route::post('/payServicePackages', [StripeController::class, 'payServicePackages']);

    Route::post('/PayCoachSubcriptionPlan', [StripeController::class, 'PayCoachSubcriptionPlan']);
	Route::post('/payment-method/setup-intent', [StripeController::class, 'createSetupIntent']);
    Route::post('/payment-method/store', [StripeController::class, 'storePaymentMethod']);
    Route::post('/payment-method/set-default', [StripeController::class, 'setDefault']);
    Route::delete('/payment-method/remove/{pmId}', [StripeController::class, 'remove']);
    Route::get('/payment-method/list', [StripeController::class, 'list']);
	Route::post('/subscription/manual-renew', [StripeController::class, 'manualRenew']);
	Route::post('/subscription/auto-renew', [StripeController::class, 'toggleAutoRenew']);

    Route::get('/getCoachSubcriptionPlan', [CalendarController::class, 'getCoachSubcriptionPlan']);

    Route::post('/CoachConfirmedBooking', [CalendarController::class, 'CoachConfirmedBooking']);

    Route::post('/bookingRescheduleByUser', [CalendarController::class, 'bookingRescheduleByUser']);

    Route::post('/change-password', [AuthController::class, 'change_password']);
    Route::post('/setting', [AuthController::class, 'setting']);
    Route::delete('/delete-account', [AuthController::class, 'deleteAccount']);
    Route::get('/getsetting', [AuthController::class, 'getsetting']);
    Route::post('/UserConfirmedBooking', [CalendarController::class, 'UserConfirmedBooking']);
    Route::post('/change-booking-status', [CalendarController::class, 'ChangeBookingStatus']);

    Route::get('/CoachplanStatus', [CalendarController::class, 'CoachplanStatus']);
    Route::get('/CoachpaymentHistory', [CalendarController::class, 'CoachpaymentHistory']);

    Route::get('/user-request-count', [UserDashboardController::class, 'UserRequestCount']);
    Route::get('/user-coaching-status-count', [UserDashboardController::class, 'UserCoachingStatusCount']);
    Route::post('/chatreport', [CalendarController::class, 'chatreport']);
    Route::post('/recentCoachingactivity', [CalendarController::class, 'recentCoachingactivity']);
    Route::post('/deletecoachingRequest', [CalendarController::class, 'deletecoachingRequest']);
    Route::post('/addcoachBlog', [CalendarController::class, 'addcoachBlog']);
    Route::post('/updatecoachBlog', [CalendarController::class, 'updatecoachBlog']);
    Route::post('/getcoachBlog', [CalendarController::class, 'getcoachBlog']);
    Route::post('deletecoachBlog', [CalendarController::class, 'deletecoachBlog']);
    Route::post('statuscoachBlog', [CalendarController::class, 'statuscoachBlog']);
    Route::post('recentCoachActivitylog', [CalendarController::class, 'recentCoachActivitylog']);
    Route::post('TopindustryInsights', [CalendarController::class, 'TopindustryInsights']);
    Route::post('statusServicepackage', [CalendarController::class, 'statusServicepackage']);
    Route::post('coachSendMessage', [CalendarController::class, 'coachSendMessage']);
    Route::post('getCoachMessages', [CalendarController::class, 'getCoachMessages']);
    Route::post('getCoachUnreadCount', [CalendarController::class, 'getCoachUnreadCount']);
    Route::post('coachRequestreview', [SimilarCoachesController::class, 'coachRequestreview']);

	Route::get('/availability-mode-list', [ServicePackages::class,'availabilityModeList']);
	Route::post('/availability-mode-add', [ServicePackages::class,'addAvailabilityMode']);
	Route::get('/get-specific-mode/{specificid}', [ServicePackages::class, 'getSpecificDate']);
	Route::post('/specific-date-add/{availabilityid}', [ServicePackages::class,'addSpecificDate']);
	Route::get('/get-on-demond/{ondemondid}', [ServicePackages::class, 'getOnDemond']);
	Route::post('/on-demond-add/{availabilityid}', [ServicePackages::class,'addOnDemond']);
	Route::get('/get-date-range/{daterangeid}', [ServicePackages::class, 'getDateRange']);
	Route::post('/date-range-add/{availabilityid}', [ServicePackages::class,'addDateRange']);
	Route::get('/get-weekly-availability/{daterangeid}', [ServicePackages::class,'getWeeklyAvailability']);
	Route::post('/weekly-availability-add/{date_range_id}/{duration}', [ServicePackages::class,'addWeeklyAvailability']);

	Route::post('/on-demond-enquiry-process', [ServicePackages::class,'onDemondEnquiryProcess']);
	Route::post('/user-specific-date-add', [ServicePackages::class,'specificDateProcess']);
	Route::post('/user-date-range-add', [ServicePackages::class,'userDateRangeProcess']);
});


//chat online user
// Route::post('/user/online-status', [ChatController::class, 'setOnlineStatus']);
// Route::get('/online-users', [ChatController::class, 'getOnlineUsers']);
