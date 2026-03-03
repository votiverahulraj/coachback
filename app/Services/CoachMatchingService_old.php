<?php

// ==========================================
// SIMPLIFIED AI MATCHING SERVICE
// Uses ONLY existing fields from your database
// NO MIGRATION NEEDED!
// ==========================================

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use App\Models\UserServicePackage;
use Illuminate\Support\Str;

class CoachMatchingService
{
    private const WEIGHTS = [
        'semantic'     => 56,
        'coaching_style'  => 12,
        'topics'       => 12,
        'language'     => 10,
        'mode'         => 5,
        'availability' => 5,
        'reviews'      => 5,
        'budget'       => 4,
        'experience'   => 3,
    ];

    // private array $styleCategoryMap = [
    //     'A' => [ // Structured
    //         'Career & Business',
    //         'Education & Academic Support',
    //         'Financial & Practical Skills',
    //         'Sports & Performance',
    //     ],
    //     'B' => [ // Reflective
    //         'Health & Wellness',
    //         'Personal Growth & Relationships',
    //         'Lifestyle & Specialized Skills',
    //     ],
    //     'C' => [ // Flexible / Hybrid
    //         'Creative Arts',
    //         'Others',
    //     ],
    // ];

    // private array $styleCategoryMap = [
    //     'A' => [1, 2, 3, 8], // Career, Education, Finance, Sports
    //     'B' => [4, 6, 7],    // Health, Personal Growth, Lifestyle
    //     'C' => [5, 9],       // Creative, Others
    // ];

    private const COACH_TYPES = [
        'FINANCIAL'  => 1,
        'SPORTS'     => 2,
        'CREATIVE'   => 3,
        'EDUCATION'  => 4,
        'PERSONAL'   => 5,
        'CAREER'     => 6,
        'HEALTH'     => 7,
        'LIFESTYLE'  => 14,
        'OTHERS'     => 15,
    ];

    private array $styleCategoryMap = [
        // A → Structured / Goal-oriented
        'A' => [
            self::COACH_TYPES['CAREER'],
            self::COACH_TYPES['FINANCIAL'],
            self::COACH_TYPES['EDUCATION'],
            self::COACH_TYPES['SPORTS'],
        ],

        // B → Reflective / Insight-driven
        'B' => [
            self::COACH_TYPES['PERSONAL'],
            self::COACH_TYPES['HEALTH'],
            self::COACH_TYPES['LIFESTYLE'],
        ],

        // C → Flexible / Exploratory (accepts all)
        'C' => [
            self::COACH_TYPES['CAREER'],
            self::COACH_TYPES['FINANCIAL'],
            self::COACH_TYPES['EDUCATION'],
            self::COACH_TYPES['SPORTS'],
            self::COACH_TYPES['PERSONAL'],
            self::COACH_TYPES['HEALTH'],
            self::COACH_TYPES['LIFESTYLE'],
            self::COACH_TYPES['CREATIVE'],
            self::COACH_TYPES['OTHERS'],
        ],
    ];

    /**
     * Match coaches
     */
    public function matchCoaches(array $preferences)
    {
        $userEmbedding = $this->generateEmbedding(
            $this->buildUserProfileText($preferences)
        );

        $coaches = User::where('user_type', 3)
            ->where('user_status', 1)
            ->where('is_published', 1)
            ->where('is_deleted', 0)
            ->whereNotNull('embedding')
            ->with([
                'languages',
                'reviews',
                'userServicePackages',
                'coachSubtypes',
                'userProfessional',
            ])
            ->get();

        $scored = $coaches->map(fn ($coach) =>
            $this->scoreCoach($coach, $preferences, $userEmbedding)
        );

        return $scored
            ->filter(fn ($c) => $c->match_score >= 51)
            ->sort(function ($a, $b) {
                if ($b->match_score !== $a->match_score) {
                    return $b->match_score <=> $a->match_score;
                }
                return $a->min_price <=> $b->min_price;
            })
            ->take(5)
            ->values()
            ->map(fn ($coach) => $this->formatCoachResponse($coach));
    }
	
	public function matchCoachesByText(string $text)
    {
        $userEmbedding = $this->generateEmbedding($text);

        $coaches = User::where('user_type', 3)
            ->where('user_status', 1)
            ->where('is_published', 1)
            ->where('is_deleted', 0)
            ->whereNotNull('embedding')
            ->with([
                'languages',
                'reviews',
                'userServicePackages',
                'coachSubtypes',
                'userProfessional',
            ])
            ->get();

        $scored = $coaches->map(function ($coach) use ($userEmbedding) {
            $coachEmbedding = json_decode($coach->embedding, true);
            $similarity = $this->cosineSimilarity($userEmbedding, $coachEmbedding);
            $coach->match_score = round($similarity * 100, 2);
            return $coach;
        });

        return $scored
            ->filter(fn ($c) => $c->match_score > 20)
            ->sortByDesc('match_score')
            ->take(5)
            ->values()
            ->map(fn ($coach) => $this->formatCoachResponse($coach));
    }

    /**
     * Score coach
     */
    private function scoreCoach($coach, $preferences, $userEmbedding)
    {
        $scores = array_fill_keys(array_keys(self::WEIGHTS), 0);

        /* =========================
         * 1. SEMANTIC (56)
         * ========================= */
        if ($userEmbedding && $coach->embedding) {
            $coachEmbedding = json_decode($coach->embedding, true);
            $similarity = $this->cosineSimilarity($userEmbedding, $coachEmbedding);
            $similarity = max(0, min(1, $similarity));
            $scores['semantic'] = round($similarity * self::WEIGHTS['semantic'], 2);

        }

        /* =========================
         * 2. TOPICS (12)
         * ========================= */
        if ($coach->coaching_topics) {
            $topics = is_array($coach->coaching_topics)
                ? $coach->coaching_topics
                : explode(',', $coach->coaching_topics);

            $scores['topics'] = min(
                self::WEIGHTS['topics'],
                $this->calculateTopicsScore(
                    $preferences['initial_goal'] . ' ' . $preferences['desired_outcome'],
                    $topics
                )
            );
        }

        /* =========================
        * 3. COACHING STYLE (20)
        * ========================= */

        $styleScore = 0;

        /**
         * STEP 1: Normalize user coaching style
         * Accepts: A/B/C OR structured/reflective/flexible
         */
        $userStyleRaw = strtoupper(trim($preferences['coaching_style'] ?? ''));

        $styleAlias = [
            'STRUCTURED' => 'A',
            'REFLECTIVE' => 'B',
            'FLEXIBLE'   => 'C',
        ];

        // Resolve final style code
        if (in_array($userStyleRaw, ['A', 'B', 'C'], true)) {
            $userStyle = $userStyleRaw;
        } elseif (isset($styleAlias[$userStyleRaw])) {
            $userStyle = $styleAlias[$userStyleRaw];
        } else {
            $userStyle = null;
        }

        /**
         * STEP 2: Match against coach_type (FK)
         */
        if ($userStyle && isset($this->styleCategoryMap[$userStyle])) {

            // coach_type from user_professional table
            $coachTypeId = $coach->userProfessional->coach_type ?? null;

            if ($coachTypeId) {
                $preferredTypes = $this->styleCategoryMap[$userStyle];

                if (in_array($coachTypeId, $preferredTypes, true)) {
                    // Perfect match → 20
                    $styleScore = self::WEIGHTS['coaching_style'];
                }
                elseif ($userStyle === 'C') {
                    // Flexible users tolerate mismatch
                    $styleScore = self::WEIGHTS['coaching_style'] * 0.6; // 12
                }
                else {
                    // Partial compatibility
                    $styleScore = self::WEIGHTS['coaching_style'] * 0.3; // 6
                }
            }

            /**
             * STEP 3: Boost using package descriptions
             */
            $boost = 0;

            foreach ($coach->userServicePackages as $package) {
                $text = strtolower($package->description ?? '');

                if (
                    ($userStyle === 'A' && str_contains($text, 'structured')) ||
                    ($userStyle === 'B' && str_contains($text, 'reflective')) ||
                    ($userStyle === 'C' && str_contains($text, 'flexible'))
                ) {
                    $boost += 2;
                }
            }

            // Apply boost only if not already maxed
            if ($styleScore < self::WEIGHTS['coaching_style']) {
                $styleScore += min(6, $boost); // cap boost at +6
            }
        }

        /**
         * STEP 4: Final cap
         */
        $scores['coaching_style'] = min(
            self::WEIGHTS['coaching_style'], // 20
            round($styleScore, 2)
        );

        // /* =========================
        // * 3. COACHING STYLE (20)
        // * ========================= */

        // $styleScore = 0;

        // $styleAlias = [
        //     'structured' => 'A',
        //     'reflective' => 'B',
        //     'flexible'   => 'C',
        // ];

        // $userStyle = $preferences['coaching_style'] ?? null;

        // if (isset($styleAlias[$userStyle])) {
        //     $userStyle = $styleAlias[$userStyle];
        // }


        // if ($userStyle && isset($this->styleCategoryMap[$userStyle])) {

        //     $coachCategory = $coach->userProfessional->coaching_category ?? null;

        //     if ($coachCategory) {
        //         $preferredCategories = $this->styleCategoryMap[$userStyle];

        //         if (in_array($coachCategory, $preferredCategories)) {
        //             $styleScore = self::WEIGHTS['coaching_style']; // perfect match
        //         }
        //         elseif ($userStyle === 'C') {
        //             // Flexible users
        //             $styleScore = self::WEIGHTS['coaching_style'] * 0.6;
        //         }
        //         else {
        //             // Partial compatibility
        //             $styleScore = self::WEIGHTS['coaching_style'] * 0.3;
        //         }
        //     }

        //     /* 🔥 BOOST USING PACKAGE DESCRIPTIONS */
        //     foreach ($coach->userServicePackages as $package) {
        //         $text = strtolower($package->description ?? '');

        //         if (
        //             ($userStyle === 'A' && str_contains($text, 'structured')) ||
        //             ($userStyle === 'B' && str_contains($text, 'reflective')) ||
        //             ($userStyle === 'C' && str_contains($text, 'flexible'))
        //         ) {
        //             $styleScore += 2;
        //         }
        //     }
        // }

        // /* Cap score */
        // $scores['coaching_style'] = min(
        //     self::WEIGHTS['coaching_style'],
        //     round($styleScore, 2)
        // );


        /* =========================
         * 3. LANGUAGE (10)
         * ========================= */
        $coachLanguages = $coach->languages
            ->pluck('languagename.language')
            ->map(fn ($l) => strtolower(trim($l)))
            ->toArray();

        $preferredLanguage = strtolower(trim($preferences['language'] ?? ''));

        if (in_array($preferredLanguage, $coachLanguages)) {
            $scores['language'] = self::WEIGHTS['language'];
        } elseif (!empty($coachLanguages)) {
            $scores['language'] = self::WEIGHTS['language'] / 2;
        }

        /* =========================
         * 4. DELIVERY MODE (5)
         * ========================= */
        //$scores['mode'] = $this->calculateModeScore(
        //    $preferences['mode'] ?? 'No preference',
        //    $coach->delivery_mode
        //);
		$scores['mode'] = $this->calculatePackageModeScore($preferences['mode'] ?? 'No preference', $coach->userServicePackages);

        /* =========================
         * 5. AVAILABILITY (5)
         * ========================= */
        if ($coach->is_avail_for_relavant && $coach->is_online) {
            $scores['availability'] = self::WEIGHTS['availability'];
        } elseif ($coach->is_avail_for_relavant) {
            $scores['availability'] = self::WEIGHTS['availability'] * 0.6;
        }

        /* =========================
         * 6. REVIEWS (5)
         * ========================= */
        if ($coach->reviews->count()) {
            $avgRating = $coach->reviews->avg('rating');
            $scores['reviews'] = round(
                ($avgRating / 5) * self::WEIGHTS['reviews'],
                2
            );
        }

        // /* =========================
        //  * 7. EXPERIENCE (3)
        //  * ========================= */
        // if ($coach->exp_and_achievement) {
        //     $scores['experience'] = min(
        //         self::WEIGHTS['experience'],
        //         strlen($coach->exp_and_achievement) / 300
        //     );
        // }
        /* =========================
        * 7. EXPERIENCE (3)
        * ========================= */
        if ($coach->userProfessional && $coach->userProfessional->experience) {
            $level = (int) $coach->userProfessional->experience; // 1–5
            $userPref = $preferences['industry_experience'] ?? 'not_important';

            if ($userPref === 'yes') {
                // Strongly prefer industry experts
                $scores['experience'] = $level >= 4
                    ? self::WEIGHTS['experience']
                    : 0;

            } elseif ($userPref === 'no') {
                // Prefer junior / mid-level
                $scores['experience'] = $level <= 2
                    ? self::WEIGHTS['experience']
                    : self::WEIGHTS['experience'] * 0.3;

            } else {
                // Not important → neutral scaling
                $scores['experience'] = round(
                    ($level / 5) * self::WEIGHTS['experience'],
                    2
                );
            }
        }


        /* =========================
         * 8. BUDGET (4)
         * ========================= */
        $scores['budget'] = $this->calculateBudgetScore(
            $preferences['budget'] ?? 'No preference yet',
            $coach->userServicePackages
        );

        /* ========================= */
        $total = array_sum($scores);

        $coach->score_breakdown = $scores;
        $coach->match_score = round($total, 2);
        $coach->match_percentage = round($total);
        $coach->match_reason = $this->generateMatchExplanation($coach, $preferences, $scores);
        $coach->min_price = $coach->userServicePackages->min('price') ?? PHP_INT_MAX;

        return $coach;
    }

    /* =========================
     * HELPERS
     * ========================= */

	private function calculatePackageModeScore(string $userMode, $packages): float
	{
		if ($packages->isEmpty()) {
			return 0;
		}

		// No preference → partial score if any package exists
		if ($userMode === 'No preference') {
			return self::WEIGHTS['mode'] * 0.6;
		}

		$bestScore = 0;

		foreach ($packages as $package) {
			$score = $this->calculateModeScore(
				$userMode,
				$package->delivery_mode
			);

			// Take the BEST matching package
			if ($score > $bestScore) {
				$bestScore = $score;
			}
		}

		return $bestScore;
	}


	private function calculateModeScore($userMode, $coachDeliveryMode)
	{
		$map = [1 => 'online', 2 => 'in-person', 3 => 'hybrid'];
		$coachMode = $map[$coachDeliveryMode] ?? null;

		//Log::info('MODE MATCH CHECK', [
		//	'user_mode'  => $userMode,
		//	'coach_mode' => $coachMode,
		//]);

		if ($userMode === 'No preference') {
			$score = self::WEIGHTS['mode'] * 0.6;

			//Log::info('MODE SCORE (no preference)', [
			//	'score' => $score,
			//]);

			return $score;
		}

		if ($coachMode === strtolower($userMode)) {
			//Log::info('MODE SCORE (exact match)', [
			//	'score' => self::WEIGHTS['mode'],
			//]);

			return self::WEIGHTS['mode'];
		}

		if ($coachMode === 'hybrid') {
			$score = self::WEIGHTS['mode'] * 0.8;

			//Log::info('MODE SCORE (hybrid fallback)', [
			//	'score' => $score,
			//]);

			return $score;
		}

		//Log::info('MODE SCORE (no match)', [
		//	'score' => 0,
		//]);

		return 0;
	}


    //private function calculateModeScore($userMode, $coachDeliveryMode)
    //{
     //   if ($userMode === 'No preference') {
     //       return self::WEIGHTS['mode'] * 0.6;
     //   }

     //   $map = [1 => 'online', 2 => 'in-person', 3 => 'hybrid'];
     //   $coachMode = $map[$coachDeliveryMode] ?? null;

     //   if ($coachMode === strtolower($userMode)) {
      //      return self::WEIGHTS['mode'];
      //  }

      //  if ($coachMode === 'hybrid') {
      //      return self::WEIGHTS['mode'] * 0.8;
      ///  }

      //  return 0;
    //}

    /**
     * Calculate topics relevance
     */
    private function calculateTopicsScore($userGoals, $coachTopics)
    {
        if (empty($coachTopics)) {
            return 0;
        }

        $userGoalsLower = strtolower($userGoals);
        $score = 0;

        foreach ($coachTopics as $topic) {
            $topicWords = explode(' ', strtolower(trim($topic)));
            foreach ($topicWords as $word) {
                if (strlen($word) > 3 && strpos($userGoalsLower, $word) !== false) {
                    $score += 1;
                }
            }
        }

        // return min(10, $score);
        return min(self::WEIGHTS['topics'], $score);
    }

	private function calculateBudgetScore(string $userBudget, $packages): float
	{
		//Log::info('BUDGET CHECK START', [
		//	'user_budget' => $userBudget,
		//	'package_count' => $packages->count(),
		//]);

		if ($userBudget === 'No preference yet') {
			$score = self::WEIGHTS['budget'] * 0.6;

			//Log::info('BUDGET SCORE (no preference)', [
			//	'score' => $score,
			//]);

			return $score;
		}

		$map = [
			'< $80'     => [0, 80],
			'$80–$150'  => [80, 150],
			'$150–$300' => [150, 300],
		];

		if (!isset($map[$userBudget]) || $packages->isEmpty()) {
			//Log::warning('BUDGET INVALID OR NO PACKAGES', [
			//	'user_budget' => $userBudget,
			//]);
			return 0;
		}

		[$min, $max] = $map[$userBudget];
		//$price = $packages->where('status', 1)->min('price');
		$price = $packages->where('package_status', 1)->whereNotNull('price')->min(fn ($p) => (float) $p->price);

		//Log::info('BUDGET ACTIVE PACKAGES', [
		//	'prices' => $packages
		//		->where('package_status', 1)
		//		->pluck('price')
		//		->toArray(),
		//]);

		//Log::info('BUDGET PRICE FOUND', [
		//	'min_range' => $min,
		//	'max_range' => $max,
		//	'coach_min_price' => $price,
		//]);

		if (!$price) {
			//Log::warning('BUDGET NO ACTIVE PRICE');
			return 0;
		}

		if ($price >= $min && $price <= $max) {
			//Log::info('BUDGET SCORE (perfect match)', [
			//	'score' => self::WEIGHTS['budget'],
			//]);

			return self::WEIGHTS['budget'];
		}

		if ($price <= $max * 1.2) {
			$score = self::WEIGHTS['budget'] * 0.6;

			//Log::info('BUDGET SCORE (slightly above)', [
			//	'score' => $score,
			//]);

			return $score;
		}

		//Log::info('BUDGET SCORE (out of range)', [
		//	'score' => 0,
		//]);

		return 0;
	}


   //private function calculateBudgetScore(string $userBudget, $packages): float
    //{
       // if ($userBudget === 'No preference yet') {
       //     return self::WEIGHTS['budget'] * 0.6;
       // }

       // $map = [
       //     '< $80'     => [0, 80],
        //    '$80–$150'  => [80, 150],
        //    '$150–$300' => [150, 300],
       // ];

        //if (!isset($map[$userBudget]) || $packages->isEmpty()) {
       //     return 0;
      //  }

       // [$min, $max] = $map[$userBudget];
       // $price = $packages->where('status', 1)->min('price');

      // if (!$price) return 0;

       // if ($price >= $min && $price <= $max) {
        //    return self::WEIGHTS['budget'];
       // }

       // if ($price <= $max * 1.2) {
       //     return self::WEIGHTS['budget'] * 0.6;
       // }

      //  return 0;
   // }

    /**
     * Generate match explanation
     */

    private function generateMatchExplanation($coach, $preferences, $scores)
    {
        $coachName = $coach->display_name ?? ($coach->first_name . ' ' . $coach->last_name);
        $reasons = [];

        if ($scores['semantic'] > 30) {
            $reasons[] = "strong alignment with your goals";
        }

        if ($scores['topics'] > 5) {
            $reasons[] = "relevant expertise in your areas of interest";
        }

        if ($scores['reviews'] > 7) {
            $reviewCount = $coach->reviews->count();
            $reasons[] = "excellent track record ({$reviewCount} positive reviews)";
        }

        // if ($scores['experience'] > 3) {
        //     $reasons[] = "extensive professional experience";
        // }
        if (($preferences['industry_experience'] ?? '') === 'yes'
            && ($coach->userProfessional->experience ?? 0) >= 4) {
            $reasons[] = "strong industry background";
        }

        if (($scores['coaching_style'] ?? 0) >= 15) {
            $reasons[] = "matches your preferred coaching approach";
        }

        if (empty($reasons)) {
            $reasons[] = "personalized coaching approach";
        }

        // Get first topic/specialty
        $specialty = 'coaching';
        if ($coach->coaching_topics) {
            $topics = is_array($coach->coaching_topics)
                ? $coach->coaching_topics
                : explode(',', $coach->coaching_topics);
            $specialty = trim($topics[0]) ?? 'coaching';
        } elseif ($coach->professional_title) {
            $specialty = $coach->professional_title;
        }

        return sprintf(
            "%s specializes in %s with %s.",
            $coachName,
            $specialty,
            implode(', ', array_slice($reasons, 0, 2))
        );
    }

    /**
     * Format coach response
     */
    private function formatCoachResponse($coach)
    {
        // Calculate average rating from reviews
        $avgRating = $coach->reviews->count() > 0
            ? $coach->reviews->avg('rating')
            : 0;

        // Get coaching topics as array
        $specialties = [];
        if ($coach->coaching_topics) {
            $specialties = is_array($coach->coaching_topics)
                ? $coach->coaching_topics
                : array_map('trim', explode(',', $coach->coaching_topics));
        }
        $latestPackage = \App\Models\UserServicePackage::where('coach_id', $coach->id)
                                         ->orderBy('id', 'desc')
                                         ->first();

        $minPrice = $coach->userServicePackages->min('price');
        $currency = optional($coach->userServicePackages->first())->currency;
        $min = $coach->userServicePackages->min('price');
        $max = $coach->userServicePackages->max('price');

        // ✅ Package statistics
        $packageCount = $coach->userServicePackages->count();
        $packageTypes = $coach->userServicePackages
            ->map(function ($package) {
                return optional($package->priceModel)->name;
            })
            ->filter()
            ->unique()
            ->values()
            ->toArray();

        return [
            'id' => $coach->id,
            'name' => $coach->display_name ?? ($coach->first_name . ' ' . $coach->last_name),
            'first_name' => $coach->first_name,
            'last_name' => $coach->last_name,
            'title' => $coach->professional_title ?? 'Professional Coach',
            'bio' => $coach->short_bio ?? $coach->detailed_bio,
            'photo' => $coach->profile_image
                ? url('public/uploads/profile_image/' . $coach->profile_image)
                : null,
            'avatar' => $coach->avatar,
            'specialties' => $specialties,
            'languages' => $coach->languages->pluck('languagename.language')->toArray(),
            'delivery_mode' => $coach->userServicePackages->pluck('delivery_mode')->unique()->values(),
            'rating' => round($avgRating, 1),
            'total_sessions' => $coach->CoachBookingPackages->count(),
            'total_reviews' => $coach->reviews->count(),
            'match_score' => $coach->match_score,
            'match_percentage' => $coach->match_percentage,
            'match_reason' => $coach->match_reason,
            'score_breakdown' => $coach->score_breakdown,
            'is_verified' => $coach->is_verified == 1,
            'is_featured' => $coach->is_featured == 1,
            'is_online' => $coach->is_online == 1,
            'location' => $this->formatLocation($coach),
            'profile_url' => url('/coach/' . $coach->id),
            // 'price_display' => 'Contact for pricing', // Since no price fields
            // 'price_display' => $minPrice ? $currency . ' ' . $minPrice : 'Contact for pricing',
            'price_display' => $min ? "{$currency} {$min} – {$max}" : 'Contact for pricing',
            'latest_package_id' => $latestPackage ? $latestPackage->id : null,
            'package_count' => $packageCount,
            'package_types' => $packageTypes,
        ];
    }

    /**
     * Format delivery mode
     */
    private function formatDeliveryMode($mode)
    {
        $modeMap = [
            1 => 'Online',
            2 => 'In-person',
            3 => 'Hybrid (Online & In-person)'
        ];
        return $modeMap[$mode] ?? 'Online';
    }

    /**
     * Format location
     */
    private function formatLocation($coach)
    {
        $parts = array_filter([
            $coach->city?->name,
            $coach->state?->name,
            $coach->country?->name
        ]);
        return implode(', ', $parts);
    }

    private function buildUserProfileText(array $prefs): string
    {
        return trim(sprintf(
            "User goal: %s. Desired outcome: %s. Preferred language: %s.",
            $prefs['initial_goal'] ?? 'Not specified',
            $prefs['desired_outcome'] ?? 'Not specified',
            $prefs['language'] ?? 'English'
        ));
    }


    public function generateEmbedding($text)
    {
        $cacheKey = 'embedding_' . md5($text);

        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        try {
            $response = Http::withToken(config('services.openai.key'))
            ->timeout(15)->post('https://api.openai.com/v1/embeddings', [
                'model' => 'text-embedding-3-small',
                'input' => $text,
            ]);

            if ($response->successful()) {
                $embedding = $response->json()['data'][0]['embedding'];
                Cache::put($cacheKey, $embedding, now()->addDays(30));
                return $embedding;
            }

            return null;
        } catch (\Exception $e) {
            Log::error('Embedding generation error: ' . $e->getMessage());
            return null;
        }
    }

    private function cosineSimilarity($a, $b)
    {
        if (!is_array($a) || !is_array($b) || count($a) !== count($b)) {
            return 0;
        }

        $dot = $magA = $magB = 0;

        foreach ($a as $i => $v) {
            $dot += $v * ($b[$i] ?? 0);
            $magA += $v * $v;
            $magB += ($b[$i] ?? 0) ** 2;
        }

        return ($magA && $magB)
            ? $dot / (sqrt($magA) * sqrt($magB))
            : 0;
    }

    // private function cosineSimilarity($a, $b)
    // {
    //     if (!is_array($a) || !is_array($b) || count($a) !== count($b)) {
    //         return 0;
    //     }

    //     $dot = $magA = $magB = 0;

    //     foreach ($a as $i => $v) {
    //         $dot += $v * ($b[$i] ?? 0);
    //         $magA += $v * $v;
    //         $magB += ($b[$i] ?? 0) ** 2;
    //     }

    //     return ($magA && $magB)
    //         ? $dot / (sqrt($magA) * sqrt($magB))
    //         : 0;
    // }

    /**
     * Build coach profile text for embedding
     */
	
	public function buildCoachProfileText($coach)
    {
        $parts = array_filter([
            $coach->professional_title,
            $coach->short_bio,
            $coach->detailed_bio,
            $coach->coaching_topics,
            $coach->userProfessional->exp_and_achievement ?? null,
        ]);

        if ($coach->relationLoaded('coachSubtypes')) {
            foreach ($coach->coachSubtypes as $subtype) {
                $parts[] = $subtype->subtype_name;
                if ($subtype->relationLoaded('coachTypeShow')) {
                    $parts[] = $subtype->coachTypeShow->category_name;
                }
            }
        }

        // ✅ Add service package descriptions
        if ($coach->relationLoaded('userServicePackages')) {
            foreach ($coach->userServicePackages as $package) {
                if (!empty($package->title)) {
                    $parts[] = $package->title;
                }
                if (!empty($package->short_description)) {
                    // $parts[] = $package->short_description;
                    $parts[] = Str::limit(strip_tags($package->short_description), 150);
                }

                if (!empty($package->description)) {
                    // $parts[] = $package->description;
                    $parts[] = Str::limit(strip_tags($package->description), 300);
                }
            }
        }

        return implode('. ', array_unique($parts));

        // return implode('. ', $parts);
    }
	
    public function buildCoachProfileText_old($coach)
    {
        $parts = array_filter([
            $coach->professional_title,
            $coach->short_bio,
			$coach->detailed_bio,
            $coach->coaching_topics,
            $coach->coaching_goal_1,
            $coach->coaching_goal_2,
            $coach->coaching_goal_3,
            $coach->exp_and_achievement,
			$coach->userProfessional->exp_and_achievement ?? null,
        ]);

        // ✅ Add service package descriptions
        if ($coach->relationLoaded('userServicePackages')) {
            foreach ($coach->userServicePackages as $package) {
                if (!empty($package->short_description)) {
                    // $parts[] = $package->short_description;
                    $parts[] = Str::limit(strip_tags($package->short_description), 150);
                }

                if (!empty($package->description)) {
                    // $parts[] = $package->description;
                    $parts[] = Str::limit(strip_tags($package->description), 300);
                }
            }
        }

        return implode('. ', array_unique($parts));

        // return implode('. ', $parts);
    }

    public function updateCoachEmbedding(User $coach)
    {
		Log::info('updateCoachEmbedding() called', [
			'coach_id' => $coach->id,
		]);
        $coach->load('userServicePackages');

        $profileText = $this->buildCoachProfileText($coach);

        if (empty(trim($profileText))) {
            return;
        }

        $embedding = $this->generateEmbedding($profileText);

        if ($embedding) {
            $coach->embedding = json_encode($embedding);
            $coach->save();
        }
    }

    /**
     * Generate embeddings for all coaches
     */
    public function generateAllCoachEmbeddings($force = false)
    {
        // $coaches = User::where('user_type', 3)
        //     ->where('user_status', 1)
        //     ->where('is_deleted', 0)
        //     ->whereNull('embedding')
        //     ->get();
        $query = User::where('user_type', 3)
        ->where('user_status', 1)
        ->where('is_deleted', 0);

        // ✅ Only skip coaches with embeddings if NOT forcing
        if (!$force) {
            $query->whereNull('embedding');
        }

        // $coaches = $query->get();
        $coaches = $query->with('userServicePackages')->get();

        $processed = 0;
        $failed = 0;

        foreach ($coaches as $coach) {
            try {
                $profileText = $this->buildCoachProfileText($coach);
                $embedding = $this->generateEmbedding($profileText);

                if ($embedding) {
                    // $coach->update(['embedding' => json_encode($embedding)]);
                    // $coach->embedding = json_encode($embedding);
                    // $coach->save();
                    // User::where('id', $coach->id)->update(['embedding' => json_encode($embedding)]);
                    \DB::table('users')
                    ->where('id', $coach->id)
                    ->update(['embedding' => json_encode($embedding)]);
                    $processed++;
                    echo "✓ {$coach->first_name} {$coach->last_name} (dims: " . count($embedding) . ")\n";
                } else {
                    $failed++;
                    echo "✗ {$coach->first_name} {$coach->last_name} (failed)\n";
                }

                usleep(200000); // Rate limiting
            } catch (\Exception $e) {
                $failed++;
                Log::error("Failed for coach {$coach->id}: " . $e->getMessage());
            }
        }

        return compact('processed', 'failed');
    }

}