<?php

// ==========================================
// ENHANCED AI MATCHING SERVICE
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
        'semantic'          => 35,  // Increased for better semantic matching
        'topics'            => 25,  // Increased for better topic matching
        'package_relevance' => 25,  // New factor for package relevance
        'language'          => 10,  // Language importance
        'mode'              => 5,   // Delivery mode importance
    ];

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

    /**
     * Match coaches with category-based filtering to prevent irrelevant results
     */
    public function matchCoaches(array $preferences)
    {
        $userEmbedding = $this->generateEmbedding(
            $this->buildUserProfileText($preferences)
        );

        // Categorize the user's query to prevent irrelevant matches
        $userCategory = $this->categorizeUserQuery($preferences);

        Log::info('Coach matching initiated', [
            'user_query' => $preferences['initial_goal'] . ' ' . $preferences['desired_outcome'],
            'detected_category' => $userCategory,
            'category_name' => $userCategory ? array_search($userCategory, self::COACH_TYPES) : 'none'
        ]);

        $currentDate = now();

        $query = User::where('user_type', 3)
            ->where('user_status', 1)
            ->where('is_published', 1)
            ->where('is_deleted', 0)
            ->whereNotNull('embedding')
            ->whereHas('userServicePackages', function($q) use ($currentDate) {
                $q->where('package_status', 1) // Only active packages
                  ->where(function($subQ) use ($currentDate) {
                      // Check if package has valid booking availability dates
                      $subQ->where(function($q2) use ($currentDate) {
                              $q2->whereNotNull('booking_availability_start')
                                ->where('booking_availability_start', '<=', $currentDate)
                                ->where(function($q3) use ($currentDate) {
                                    $q3->whereNull('booking_availability_end')
                                      ->orWhere('booking_availability_end', '>=', $currentDate);
                                });
                          })
                          ->orWhere(function($q2) use ($currentDate) {
                              // Or check booking window dates
                              $q2->whereNotNull('booking_window_start')
                                ->where('booking_window_start', '<=', $currentDate)
                                ->where(function($q3) use ($currentDate) {
                                    $q3->whereNull('booking_window_end')
                                      ->orWhere('booking_window_end', '>=', $currentDate);
                                });
                          });
                  });
            });

        // Add category-based filtering if we can determine the category
        if ($userCategory) {
            Log::info('Applying category filter', [
                'category_id' => $userCategory,
                'category_name' => array_search($userCategory, self::COACH_TYPES)
            ]);
            $query->whereHas('userProfessional', function($q) use ($userCategory) {
                $q->where('coach_type', $userCategory);
            });
        } else {
            Log::info('No category filter applied, using all coaches');
        }

        $coaches = $query->with([
            'languages',
            'reviews',
            'userServicePackages',
            'coachSubtypes',
            'userProfessional',
        ])->get();

        // Filter out coaches that have no date-valid packages
        $currentDate = now();
        $coaches = $coaches->filter(function($coach) use ($currentDate) {
            $activePackages = $coach->userServicePackages->where('package_status', 1);
            return $this->getValidPackagesCount($activePackages, $currentDate) > 0;
        });

        Log::info('Found coaches before scoring', ['count' => $coaches->count()]);

        Log::info('Coaches retrieved for scoring', [
            'count' => $coaches->count(),
            'coach_details' => $coaches->map(function($coach) {
                return [
                    'id' => $coach->id,
                    'name' => $coach->name ?? $coach->display_name ?? $coach->first_name . ' ' . $coach->last_name,
                    'coach_type' => $coach->userProfessional->coach_type ?? 'unknown',
                    'title' => $coach->professional_title ?? 'no title'
                ];
            })->toArray()
        ]);

        $scored = $coaches->map(fn ($coach) =>
            $this->scoreCoach($coach, $preferences, $userEmbedding, $userCategory)
        );

        // Filter out coaches that don't meet minimum compatibility requirements
        $filtered = $scored
            ->filter(fn ($c) => $c->match_score > 0)
            ->sortByDesc(function ($coach) {
                $score = $coach->match_score;

                // Boost score if coach has date-valid packages
                $currentDate = now();
                $hasDateValidPackages = $this->getValidPackagesCount(
                    $coach->userServicePackages->where('package_status', 1),
                    $currentDate
                ) > 0;
                if ($hasDateValidPackages) {
                    $score += 1000; // Significant boost for coaches with date-valid packages
                }

                // Add package relevance to the score for sorting
                $score += $coach->score_breakdown['package_relevance'];

                return $score;
            })
            ->sortBy(function ($coach) {
                // Sort by price ascending as secondary criterion
                return $coach->min_price;
            })
            ->take(5)
            ->values();

        Log::info('Final results', [
            'returned_count' => $filtered->count(),
            'top_coach' => $filtered->first() ? (
                $filtered->first()->name ??
                $filtered->first()->display_name ??
                $filtered->first()->first_name . ' ' . $filtered->first()->last_name
            ) : 'none',
            'top_coach_score' => $filtered->first() ? $filtered->first()->match_score : 'none'
        ]);

        return $filtered->map(fn ($coach) => $this->formatCoachResponse($coach));
    }

    /**
     * Categorize user query to prevent irrelevant results
     */
    private function categorizeUserQuery(array $preferences): ?int
    {
        $queryText = strtolower($preferences['initial_goal'] . ' ' . $preferences['desired_outcome']);

        // Priority check for language learning queries
        $languagePatterns = [
            'speaking', 'speak', 'conversation', 'conversational', 'fluency', 'fluent',
            'french', 'spanish', 'german', 'chinese', 'mandarin', 'japanese', 'korean',
            'italian', 'portuguese', 'arabic', 'russian', 'hindi', 'language',
            'pronunciation', 'accent', 'grammar', 'vocabulary', 'learn language',
            'improve language', 'practice language'
        ];

        $languageMatchCount = 0;
        foreach ($languagePatterns as $pattern) {
            if (strpos($queryText, $pattern) !== false) {
                $languageMatchCount++;
            }
        }

        // If 2+ language indicators, prioritize EDUCATION category
        if ($languageMatchCount >= 2) {
            Log::info('Language learning query detected', [
                'query' => $queryText,
                'match_count' => $languageMatchCount
            ]);
            return self::COACH_TYPES['EDUCATION'];
        }

        // First, try keyword-based detection for known terms
        $categoryKeywords = [
            self::COACH_TYPES['EDUCATION'] => [
                'learn', 'study', 'academic', 'education', 'tutor', 'math', 'mathematics', 'science',
                'english', 'history', 'physics', 'chemistry', 'biology', 'calculus', 'algebra',
                'geometry', 'statistics', 'homework', 'school', 'college', 'university', 'degree',
                'reading', 'writing', 'literature', 'research', 'thesis', 'dissertation', 'teaching',
                'tuition', 'lessons', 'classes', 'course', 'student', 'academic support', 'french',
                'spanish', 'german', 'chinese', 'mandarin', 'japanese', 'korean', 'italian', 'portuguese',
                'language', 'linguistics', 'pronunciation', 'vocabulary', 'grammar', 'conversational',
                'fluency', 'translation', 'interpretation', 'foreign', 'native', 'polyglot'
            ],
            self::COACH_TYPES['FINANCIAL'] => [
                'finance', 'money', 'investment', 'budget', 'saving', 'financial', 'tax', 'debt',
                'credit', 'loan', 'mortgage', 'stocks', 'trading', 'wealth', 'retirement', 'insurance',
                'accounting', 'business', 'startup', 'funding', 'profit', 'loss', 'revenue'
            ],
            self::COACH_TYPES['CAREER'] => [
                'career', 'job', 'work', 'professional', 'employment', 'interview', 'promotion', 'skills',
                'resume', 'cv', 'networking', 'leadership', 'management', 'team', 'productivity', 'time',
                'negotiation', 'salary', 'position', 'role', 'company', 'corporate', 'entrepreneur'
            ],
            self::COACH_TYPES['HEALTH'] => [
                'health', 'fitness', 'exercise', 'diet', 'nutrition', 'wellness', 'weight', 'medical',
                'body', 'physical', 'mental', 'therapy', 'psychology', 'mindfulness', 'meditation',
                'sleep', 'energy', 'strength', 'cardio', 'yoga', 'pilates', 'running', 'swimming'
            ],
            self::COACH_TYPES['PERSONAL'] => [
                'personal', 'life', 'relationship', 'family', 'emotional', 'mental', 'stress', 'balance',
                'confidence', 'self-esteem', 'communication', 'social', 'dating', 'marriage', 'parenting',
                'happiness', 'fulfillment', 'purpose', 'goals', 'motivation', 'change', 'growth'
            ],
            self::COACH_TYPES['SPORTS'] => [
                'sport', 'athletic', 'training', 'fitness', 'exercise', 'performance', 'competition',
                'football', 'basketball', 'tennis', 'golf', 'soccer', 'swimming', 'running', 'cycling',
                'weightlifting', 'boxing', 'martial arts', 'technique', 'strategy', 'conditioning'
            ],
            self::COACH_TYPES['CREATIVE'] => [
                'creative', 'art', 'music', 'writing', 'design', 'photography', 'craft', 'expression',
                'painting', 'drawing', 'sculpture', 'poetry', 'novel', 'screenplay', 'film', 'video',
                'graphic', 'ui', 'ux', 'fashion', 'architecture', 'theater', 'dance', 'singing',
                'guitar', 'piano', 'drums', 'violin', 'flute', 'trumpet', 'saxophone', 'cello',
                'harmonica', 'ukelele', 'bass', 'organ', 'harp', 'xylophone', 'trombone', 'clarinet',
                'oboe', 'horn', 'tuba', 'percussion', 'instrument', 'band', 'song', 'composition',
                'musical', 'artist', 'performance', 'creative skills', 'artistic', 'handmade', 'artisan'
            ],
        ];

        // Try keyword-based detection first
        Log::info('Starting category detection for query', ['query' => $queryText]);

        // Store potential matches with frequency and context scores
        $potentialMatches = [];

        foreach ($categoryKeywords as $categoryId => $keywords) {
            $matchCount = 0;
            $highPriorityMatches = 0;

            foreach ($keywords as $keyword) {
                // Count occurrences of the keyword in the query text
                $occurrences = substr_count($queryText, $keyword);

                if ($occurrences > 0) {
                    $matchCount += $occurrences;

                    // Check if this is a high-priority keyword
                    $highPriorityKeywords = [
                        'guitar', 'piano', 'flute', 'trumpet', 'saxophone', 'cello', 'harmonica',
                        'ukelele', 'bass', 'organ', 'harp', 'xylophone', 'trombone', 'clarinet',
                        'oboe', 'horn', 'tuba', 'percussion', 'math', 'mathematics', 'french',
                        'spanish', 'german', 'chinese', 'physics', 'chemistry', 'language',
                        'speaking', 'conversation', 'fluency'
                    ];
                    if (in_array($keyword, $highPriorityKeywords)) {
                        $highPriorityMatches += $occurrences * 3; // Triple weight for specific skills
                    }
                }
            }

            if ($matchCount > 0) {
                // Calculate a weighted score based on match count and context
                $weightedScore = ($matchCount * 10) + $highPriorityMatches;

                $potentialMatches[] = [
                    'category_id' => $categoryId,
                    'match_count' => $matchCount,
                    'high_priority_matches' => $highPriorityMatches,
                    'weighted_score' => $weightedScore
                ];

                Log::info('Potential category match found', [
                    'query' => $queryText,
                    'category_id' => $categoryId,
                    'category_name' => array_search($categoryId, self::COACH_TYPES),
                    'match_count' => $matchCount,
                    'high_priority_matches' => $highPriorityMatches,
                    'weighted_score' => $weightedScore
                ]);
            }
        }

        // Select the match with highest weighted score
        if (!empty($potentialMatches)) {
            usort($potentialMatches, function($a, $b) {
                return $b['weighted_score'] - $a['weighted_score'];
            });

            $bestMatch = $potentialMatches[0];

            // Only return the category if it meets a minimum threshold
            if ($bestMatch['weighted_score'] >= 10) {
                Log::info('Category detected via keyword for query', [
                    'query' => $queryText,
                    'category_id' => $bestMatch['category_id'],
                    'category_name' => array_search($bestMatch['category_id'], self::COACH_TYPES),
                    'weighted_score' => $bestMatch['weighted_score']
                ]);

                return $bestMatch['category_id'];
            }
        }

        // If no keyword match, try semantic-based detection using embeddings
        $semanticCategory = $this->detectCategorySemantically($queryText);
        if ($semanticCategory) {
            Log::info('Category detected via semantic analysis for query', [
                'query' => $queryText,
                'category_id' => $semanticCategory,
                'category_name' => array_search($semanticCategory, self::COACH_TYPES)
            ]);
            return $semanticCategory;
        }

        Log::info('No category detected for query', ['query' => $queryText]);
        return null; // Unable to categorize
    }

    /**
     * Detect category using semantic analysis
     */
    private function detectCategorySemantically(string $queryText): ?int
    {
        // Create embeddings for the query and sample texts for each category
        $queryEmbedding = $this->generateEmbedding($queryText);
        if (!$queryEmbedding) {
            return null;
        }

        // Sample texts representing each category
        $categorySamples = [
            self::COACH_TYPES['EDUCATION'] => "learning education tutoring academic studies school college university degree courses lessons subjects study skills educational support academic guidance language learning french spanish german speaking conversation fluency",
            self::COACH_TYPES['FINANCIAL'] => "finance money investment budget saving financial planning taxes debt credit loans stocks trading wealth retirement insurance accounting business funding profit loss revenue",
            self::COACH_TYPES['CAREER'] => "career job work professional employment interview promotion skills resume cv networking leadership management team productivity time negotiation salary position role company corporate entrepreneur",
            self::COACH_TYPES['HEALTH'] => "health fitness exercise diet nutrition wellness weight medical body physical mental therapy psychology mindfulness meditation sleep energy strength cardio yoga pilates running swimming",
            self::COACH_TYPES['PERSONAL'] => "personal life relationship family emotional mental stress balance confidence self-esteem communication social dating marriage parenting happiness fulfillment purpose goals motivation change growth",
            self::COACH_TYPES['SPORTS'] => "sport athletic training fitness exercise performance competition football basketball tennis golf soccer swimming running cycling weightlifting boxing martial arts technique strategy conditioning",
            self::COACH_TYPES['CREATIVE'] => "creative art music writing design photography craft expression painting drawing sculpture poetry novel screenplay film video graphic ui ux fashion architecture theater dance singing guitar piano"
        ];

        $bestMatchCategory = null;
        $highestSimilarity = 0;

        foreach ($categorySamples as $categoryId => $sampleText) {
            $sampleEmbedding = $this->generateEmbedding($sampleText);
            if ($sampleEmbedding) {
                $similarity = $this->cosineSimilarity($queryEmbedding, $sampleEmbedding);

                if ($similarity > $highestSimilarity) {
                    $highestSimilarity = $similarity;
                    $bestMatchCategory = $categoryId;
                }
            }
        }

        // Only return the category if similarity is above a threshold
        if ($highestSimilarity > 0.2) {
            return $bestMatchCategory;
        }

        return null;
    }

    public function matchCoachesByText(string $text)
    {
        $parsedPreferences = $this->parseTextForPreferences($text);
        $parsedPreferences['initial_goal'] = $text;
        $parsedPreferences['desired_outcome'] = $text;
        return $this->matchCoaches($parsedPreferences);
    }

    /**
     * Enhanced method to match coaches based on user profile data
     */
    public function matchCoachesByUserProfile(array $userProfileData)
    {
        // Build a comprehensive text representation from user profile data
        $profileParts = [];

        if (!empty($userProfileData['short_bio'])) {
            $profileParts[] = $userProfileData['short_bio'];
        }

        if (!empty($userProfileData['detailed_bio'])) {
            $profileParts[] = $userProfileData['detailed_bio'];
        }

        if (!empty($userProfileData['profession'])) {
            $profileParts[] = $userProfileData['profession'];
        }

        if (!empty($userProfileData['coaching_goals'])) {
            $profileParts[] = $userProfileData['coaching_goals'];
        }

        if (!empty($userProfileData['coaching_topics'])) {
            $profileParts[] = $userProfileData['coaching_topics'];
        }

        if (!empty($userProfileData['age_group'])) {
            $profileParts[] = $userProfileData['age_group'];
        }

        if (!empty($userProfileData['professional_profile'])) {
            $profileParts[] = $userProfileData['professional_profile'];
        }

        if (!empty($userProfileData['other_info'])) {
            $profileParts[] = $userProfileData['other_info'];
        }

        $profileText = implode(' ', array_filter($profileParts));

        if (empty(trim($profileText))) {
            return collect([]);
        }

        $preferences = [
            'initial_goal' => $profileText,
            'desired_outcome' => $profileText,
            'language' => $userProfileData['language_preference'] ?? 'English',
            'mode' => $userProfileData['preferred_mode'] ?? 'No preference',
        ];

        return $this->matchCoaches($preferences);
    }

    /**
     * Parse text to extract preferences for category-based matching
     */
    private function parseTextForPreferences(string $text): array
    {
        return [
            'initial_goal' => $text,
            'desired_outcome' => $text,
            'language' => 'English',
            'mode' => 'No preference',
        ];
    }

    /**
     * Score coach with improved logic
     */
    private function scoreCoach($coach, $preferences, $userEmbedding, $userCategory = null)
    {
        $scores = array_fill_keys(array_keys(self::WEIGHTS), 0);

        /* =========================
         * 1. SEMANTIC (35)
         * ========================= */
        if ($userEmbedding && $coach->embedding) {
            $coachEmbedding = json_decode($coach->embedding, true);
            $similarity = $this->cosineSimilarity($userEmbedding, $coachEmbedding);
            $similarity = max(0, min(1, $similarity));
            $scores['semantic'] = round($similarity * self::WEIGHTS['semantic'], 2);
        }

        /* =========================
         * 2. TOPICS (25)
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
         * 3. PACKAGE RELEVANCE (25)
         * ========================= */
        $scores['package_relevance'] = $this->calculatePackageRelevanceScore(
            $preferences,
            $coach->userServicePackages->where('package_status', 1)
        );

        /* =========================
         * 4. LANGUAGE (10)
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
         * 5. DELIVERY MODE (5)
         * ========================= */
        $scores['mode'] = $this->calculatePackageModeScore(
            $preferences['mode'] ?? 'No preference',
            $coach->userServicePackages
        );

        /* ========================= */
        $total = array_sum($scores);

        // Enhanced minimum compatibility check
        $isLanguageQuery = $this->isLanguageQuery($preferences);

        if ($isLanguageQuery) {
            // For language queries, prioritize package_relevance and language match
            $hasBasicCompatibility =
                $scores['package_relevance'] >= 5 ||
                ($scores['language'] >= 5 && $scores['topics'] >= 3) ||
                ($scores['semantic'] >= 10 && $scores['package_relevance'] >= 3);
        } else {
            // For general queries
            $hasBasicCompatibility =
                $scores['topics'] >= 3 ||
                $scores['semantic'] >= 8 ||
                $scores['language'] >= 5 ||
                $scores['package_relevance'] >= 8;
        }

        // Category mismatch check for specific topics
        $coachCategory = $coach->userProfessional->coach_type ?? null;

        if ($userCategory && $coachCategory && $userCategory !== $coachCategory) {
            $userQuery = strtolower($preferences['initial_goal'] . ' ' . $preferences['desired_outcome']);
            $specificKeywords = [
                'math', 'mathematics', 'algebra', 'geometry', 'calculus', 'science', 'physics',
                'chemistry', 'french', 'spanish', 'german', 'chinese', 'mandarin', 'japanese',
                'korean', 'italian', 'portuguese', 'language', 'linguistics', 'pronunciation',
                'vocabulary', 'grammar', 'guitar', 'piano', 'drums', 'violin', 'flute', 'trumpet',
                'programming', 'coding', 'javascript', 'python', 'java', 'speaking', 'conversation',
                'fluency'
            ];

            $hasSpecificKeyword = false;
            foreach ($specificKeywords as $keyword) {
                if (strpos($userQuery, $keyword) !== false) {
                    $hasSpecificKeyword = true;
                    break;
                }
            }

            if ($hasSpecificKeyword) {
                $total = 0;
                Log::info('Coach filtered out - category mismatch for specific topic', [
                    'coach_id' => $coach->id,
                    'coach_name' => $coach->name ?? $coach->first_name . ' ' . $coach->last_name,
                    'coach_category' => $coachCategory,
                    'user_category' => $userCategory,
                    'user_query' => substr($userQuery, 0, 100)
                ]);
            }
        } elseif (!$hasBasicCompatibility) {
            $total = 0;
        }

        // Additional topic relevance check for specific queries
        if ($total > 0) {
            $userQuery = strtolower($preferences['initial_goal'] . ' ' . $preferences['desired_outcome']);
            $relevantKeywords = [
                'math', 'mathematics', 'algebra', 'geometry', 'calculus', 'science', 'physics',
                'chemistry', 'french', 'spanish', 'german', 'chinese', 'mandarin', 'japanese',
                'korean', 'italian', 'portuguese', 'language', 'linguistics', 'pronunciation',
                'vocabulary', 'grammar', 'conversational', 'fluency', 'translation', 'interpretation',
                'guitar', 'piano', 'drums', 'violin', 'speaking', 'conversation'
            ];

            $userLookingForSpecificTopic = false;
            foreach ($relevantKeywords as $keyword) {
                if (strpos($userQuery, $keyword) !== false) {
                    $userLookingForSpecificTopic = true;
                    break;
                }
            }

            if ($userLookingForSpecificTopic && $scores['topics'] < 3 && $scores['package_relevance'] < 5) {
                $total = 0;
                Log::info('Coach filtered out - specific topic mismatch', [
                    'coach_id' => $coach->id,
                    'coach_name' => $coach->name ?? $coach->first_name . ' ' . $coach->last_name,
                    'user_query' => $userQuery,
                    'topic_score' => $scores['topics'],
                    'package_score' => $scores['package_relevance']
                ]);
            }
        }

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

    /**
     * Detect if query is language-related
     */
    private function isLanguageQuery(array $preferences): bool
    {
        $text = strtolower($preferences['initial_goal'] . ' ' . $preferences['desired_outcome']);
        $languageIndicators = [
            'french', 'spanish', 'german', 'chinese', 'mandarin', 'japanese', 'korean',
            'italian', 'portuguese', 'arabic', 'russian', 'hindi', 'language',
            'speaking', 'speak', 'conversation', 'conversational', 'fluency', 'fluent',
            'pronunciation', 'accent', 'grammar', 'vocabulary'
        ];

        foreach ($languageIndicators as $indicator) {
            if (strpos($text, $indicator) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extract key terms with importance weights
     */
    private function extractKeyTerms(string $text): array
    {
        $terms = [];

        // Very high-priority terms (weight: 8) - specific languages and instruments
        $veryHighPriority = [
            'french', 'spanish', 'german', 'chinese', 'japanese', 'korean',
            'italian', 'portuguese', 'arabic', 'russian', 'hindi', 'mandarin',
            'guitar', 'piano', 'violin', 'drums', 'mathematics', 'physics', 'chemistry'
        ];

        foreach ($veryHighPriority as $term) {
            if (strpos($text, $term) !== false) {
                $terms[$term] = 8;
            }
        }

        // High-priority terms (weight: 5)
        $highPriority = [
            'language', 'speaking', 'conversation', 'fluency', 'pronunciation',
            'music', 'instrument', 'science', 'math', 'programming', 'coding'
        ];

        foreach ($highPriority as $term) {
            if (strpos($text, $term) !== false && !isset($terms[$term])) {
                $terms[$term] = 5;
            }
        }

        // Medium-priority terms (weight: 3)
        $mediumPriority = [
            'learn', 'improve', 'practice', 'confidence', 'fluent',
            'conversational', 'beginner', 'advanced', 'intermediate'
        ];

        foreach ($mediumPriority as $term) {
            if (strpos($text, $term) !== false && !isset($terms[$term])) {
                $terms[$term] = 3;
            }
        }

        return $terms;
    }

    private function calculatePackageModeScore(string $userMode, $packages): float
    {
        if ($packages->isEmpty()) {
            return 0;
        }

        if ($userMode === 'No preference') {
            return self::WEIGHTS['mode'] * 0.6;
        }

        $bestScore = 0;

        foreach ($packages as $package) {
            $score = $this->calculateModeScore($userMode, $package->delivery_mode);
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

        if ($userMode === 'No preference') {
            return self::WEIGHTS['mode'] * 0.6;
        }

        if ($coachMode === strtolower($userMode)) {
            return self::WEIGHTS['mode'];
        }

        if ($coachMode === 'hybrid') {
            return self::WEIGHTS['mode'] * 0.8;
        }

        return 0;
    }

    /**
     * Calculate topics relevance with improved algorithm
     */
    private function calculateTopicsScore($userGoals, $coachTopics)
    {
        if (empty($coachTopics)) {
            return 0;
        }

        $userGoalsLower = strtolower($userGoals);
        $score = 0;

        // Extract important multi-word phrases first
        $importantPhrases = [
            'french language', 'speaking french', 'spanish language', 'learn french',
            'improve french', 'practice french', 'french conversation', 'conversational french',
            'spanish conversation', 'german language', 'chinese language', 'language learning',
            'guitar lessons', 'piano lessons', 'music lessons'
        ];

        foreach ($importantPhrases as $phrase) {
            if (strpos($userGoalsLower, $phrase) !== false) {
                foreach ($coachTopics as $topic) {
                    $topicLower = strtolower(trim($topic));
                    if (strpos($topicLower, $phrase) !== false ||
                        strpos($phrase, $topicLower) !== false) {
                        $score += 10; // Very high score for phrase match
                        Log::info('Important phrase matched', [
                            'phrase' => $phrase,
                            'topic' => $topic,
                            'score_added' => 10
                        ]);
                    }
                }
            }
        }

        // Split user goals into meaningful tokens
        $userTokens = array_filter(explode(' ', preg_replace('/[^\w\s]/', ' ', $userGoalsLower)));

        foreach ($coachTopics as $topic) {
            $topicLower = strtolower(trim($topic));

            // Exact phrase match gets high score
            if (strpos($userGoalsLower, $topicLower) !== false) {
                $score += 6;
                Log::info('Exact topic match', [
                    'topic' => $topic,
                    'score_added' => 6
                ]);
            }

            // Partial phrase match
            $wordsInTopic = array_filter(explode(' ', $topicLower));
            $matchedWords = 0;
            foreach ($wordsInTopic as $word) {
                if (strlen($word) > 2 && stripos($userGoalsLower, $word) !== false) {
                    $matchedWords++;
                }
            }

            if ($matchedWords > 0 && count($wordsInTopic) > 0) {
                $partialMatchScore = ($matchedWords / count($wordsInTopic)) * 4;
                $score += $partialMatchScore;
            }

            // Individual word matches with fuzzy matching
            $topicWords = array_filter(explode(' ', $topicLower));
            foreach ($topicWords as $word) {
                if (strlen($word) > 2) {
                    foreach ($userTokens as $token) {
                        if (strlen($token) > 2) {
                            // Exact match
                            if ($token === $word) {
                                $score += 2;
                            }
                            // Partial match (substring)
                            elseif (strpos($token, $word) !== false || strpos($word, $token) !== false) {
                                $score += 1;
                            }
                            // Similarity match using levenshtein distance
                            elseif (levenshtein($token, $word) <= 2) {
                                $score += 0.5;
                            }
                        }
                    }
                }
            }
        }

        return min(self::WEIGHTS['topics'], $score);
    }

    /**
     * Calculate package relevance score with improved algorithm
     */
    private function calculatePackageRelevanceScore(array $preferences, $activePackages)
    {
        if ($activePackages->isEmpty()) {
            return 0;
        }

        $userGoals = $preferences['initial_goal'] . ' ' . $preferences['desired_outcome'];
        $userGoalsLower = strtolower($userGoals);

        // Extract key terms with weights
        $keyTerms = $this->extractKeyTerms($userGoalsLower);

        $totalScore = 0;
        $currentDate = now();

        foreach ($activePackages as $package) {
            // Check if package is date-valid before scoring
            $isDateValid = $this->isPackageDateValid($package, $currentDate);
            if (!$isDateValid) {
                continue;
            }

            $packageRelevance = 0;

            // Multi-field search with weighted terms
            $packageText = strtolower(implode(' ', [
                $package->title ?? '',
                $package->description ?? '',
                $package->short_description ?? '',
                $package->focus ?? ''
            ]));

            // Check each key term
            foreach ($keyTerms as $term => $weight) {
                if (strpos($packageText, $term) !== false) {
                    $packageRelevance += $weight;
                    Log::info('Key term matched in package', [
                        'term' => $term,
                        'weight' => $weight,
                        'package_id' => $package->id,
                        'package_title' => $package->title
                    ]);
                }
            }

            // Bonus for exact phrase matches in title (highest priority)
            if (!empty($package->title)) {
                $titleLower = strtolower($package->title);
                if (strlen($userGoalsLower) > 10 && strpos($titleLower, $userGoalsLower) !== false) {
                    $packageRelevance += 8;
                } else {
                    // Check for partial matches
                    $titleWords = explode(' ', $titleLower);
                    foreach ($titleWords as $word) {
                        if (strlen($word) > 3 && strpos($userGoalsLower, $word) !== false) {
                            $packageRelevance += 2;
                        }
                    }
                }
            }

            // Check description relevance
            if (!empty($package->description)) {
                $descLower = strtolower($package->description);
                $descWords = explode(' ', preg_replace('/[^\w\s]/', ' ', $descLower));
                foreach ($descWords as $word) {
                    if (strlen($word) > 3 && strpos($userGoalsLower, $word) !== false) {
                        $packageRelevance += 0.5;
                    }
                }
            }

            // Check focus area relevance
            if (!empty($package->focus)) {
                $focusLower = strtolower($package->focus);
                if (strpos($userGoalsLower, $focusLower) !== false) {
                    $packageRelevance += 4;
                } else {
                    $focusWords = explode(' ', $focusLower);
                    foreach ($focusWords as $word) {
                        if (strlen($word) > 3 && strpos($userGoalsLower, $word) !== false) {
                            $packageRelevance += 1;
                        }
                    }
                }
            }

            // Bonus for date-valid packages
            $packageRelevance += 2;

            // Cap the relevance score for this package
            $packageRelevance = min(20, $packageRelevance);
            $totalScore += $packageRelevance;

            Log::info('Package scored', [
                'package_id' => $package->id,
                'package_title' => $package->title,
                'relevance_score' => $packageRelevance
            ]);
        }

        // Calculate average relevance across all date-valid active packages
        $validPackagesCount = $this->getValidPackagesCount($activePackages, $currentDate);
        $averageScore = $validPackagesCount > 0 ? $totalScore / $validPackagesCount : 0;

        // Scale to the weight value
        return min(self::WEIGHTS['package_relevance'], $averageScore);
    }

    /**
     * Check if a package has valid dates
     */
    private function isPackageDateValid($package, $currentDate)
    {
        // Check booking availability dates
        if (!empty($package->booking_availability_start)) {
            $start = \Carbon\Carbon::parse($package->booking_availability_start);
            $end = !empty($package->booking_availability_end)
                ? \Carbon\Carbon::parse($package->booking_availability_end)
                : null;

            if ($currentDate->gte($start)) {
                if ($end === null || $currentDate->lte($end)) {
                    return true;
                }
            }
        }

        // Check booking window dates
        if (!empty($package->booking_window_start)) {
            $start = \Carbon\Carbon::parse($package->booking_window_start);
            $end = !empty($package->booking_window_end)
                ? \Carbon\Carbon::parse($package->booking_window_end)
                : null;

            if ($currentDate->gte($start)) {
                if ($end === null || $currentDate->lte($end)) {
                    return true;
                }
            }
        }

        // Check session validity
        if (!empty($package->session_validity) && !empty($package->created_at)) {
            $sessionValidityDays = (int)$package->session_validity;
            if ($sessionValidityDays > 0) {
                $validUntil = \Carbon\Carbon::parse($package->created_at)->addDays($sessionValidityDays);
                if ($currentDate->lte($validUntil)) {
                    return true;
                }
            } else if ($sessionValidityDays == 0) {
                return true;
            }
        }

        // If no date fields are set, consider it valid
        if (empty($package->booking_availability_start) &&
            empty($package->booking_window_start) &&
            empty($package->session_validity)) {
            return true;
        }

        return false;
    }

    /**
     * Count how many packages are date-valid
     */
    private function getValidPackagesCount($packages, $currentDate)
    {
        $count = 0;
        foreach ($packages as $package) {
            if ($this->isPackageDateValid($package, $currentDate)) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Helper method to get category name by ID
     */
    private function getCategoryNameById($categoryId)
    {
        try {
            $category = \App\Models\CoachingCat::find($categoryId);
            return $category ? $category->category_name : null;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Generate match explanation
     */
    private function generateMatchExplanation($coach, $preferences, $scores)
    {
        $coachName = $coach->display_name ?? ($coach->first_name . ' ' . $coach->last_name);
        $reasons = [];

        if ($scores['semantic'] > 20) {
            $reasons[] = "strong alignment with your goals";
        }

        if ($scores['topics'] > 12) {
            $reasons[] = "relevant expertise in your areas of interest";
        }

        if ($scores['package_relevance'] > 15) {
            $reasons[] = "specialized programs matching your needs";
        }

        if ($scores['language'] >= 8) {
            $reasons[] = "fluent in your preferred language";
        }

        if (empty($reasons)) {
            $reasons[] = "personalized coaching approach";
        }

        // Get specialty
        $specialty = 'coaching';
        if ($coach->coaching_topics) {
            $topics = is_array($coach->coaching_topics)
                ? $coach->coaching_topics
                : array_map('trim', explode(',', $coach->coaching_topics));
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
        $avgRating = $coach->reviews->count() > 0
            ? $coach->reviews->avg('rating')
            : 0;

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

        $packageCount = $coach->userServicePackages->count();
        $packageTypes = $coach->userServicePackages
            ->pluck('price_model_name')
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
            'price_display' => $min ? "{$currency} {$min} – {$max}" : 'Contact for pricing',
            'latest_package_id' => $latestPackage ? $latestPackage->id : null,
            'package_count' => $packageCount,
            'package_types' => $packageTypes,
        ];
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
        $parts = [];

        if (!empty($prefs['initial_goal'])) {
            $parts[] = "User goal: " . $prefs['initial_goal'];
        }

        if (!empty($prefs['desired_outcome'])) {
            $parts[] = "Desired outcome: " . $prefs['desired_outcome'];
        }

        if (!empty($prefs['coaching_goals'])) {
            $parts[] = "Coaching goals: " . $prefs['coaching_goals'];
        }

        if (!empty($prefs['coaching_topics'])) {
            $parts[] = "Coaching topics: " . $prefs['coaching_topics'];
        }

        if (!empty($prefs['profession'])) {
            $parts[] = "Profession: " . $prefs['profession'];
        }

        if (!empty($prefs['age_group'])) {
            $parts[] = "Age group: " . $prefs['age_group'];
        }

        if (!empty($prefs['professional_profile'])) {
            $parts[] = "Professional profile: " . $prefs['professional_profile'];
        }

        if (!empty($prefs['language'])) {
            $parts[] = "Preferred language: " . $prefs['language'];
        }

        if (!empty($prefs['mode'])) {
            $parts[] = "Preferred mode: " . $prefs['mode'];
        }

        if (empty($parts)) {
            return trim(sprintf(
                "User goal: %s. Desired outcome: %s. Preferred language: %s.",
                $prefs['initial_goal'] ?? 'Not specified',
                $prefs['desired_outcome'] ?? 'Not specified',
                $prefs['language'] ?? 'English'
            ));
        }

        return implode(". ", $parts);
    }

    public function generateEmbedding($text)
    {
        $cacheKey = 'embedding_' . md5($text);

        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        try {
            $response = Http::withToken(config('services.openai.key'))
                ->timeout(15)
                ->post('https://api.openai.com/v1/embeddings', [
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

        for ($i = 0; $i < count($a); $i++) {
            $dot += $a[$i] * $b[$i];
            $magA += $a[$i] * $a[$i];
            $magB += $b[$i] * $b[$i];
        }

        if ($magA == 0 || $magB == 0) {
            return 0;
        }

        $magnitudeProduct = sqrt($magA) * sqrt($magB);
        $similarity = $dot / $magnitudeProduct;

        return max(0, min(1, $similarity));
    }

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

        if ($coach->relationLoaded('userServicePackages')) {
            foreach ($coach->userServicePackages as $package) {
                if (!empty($package->title)) {
                    $parts[] = $package->title;
                }
                if (!empty($package->short_description)) {
                    $parts[] = Str::limit(strip_tags($package->short_description), 150);
                }
                if (!empty($package->description)) {
                    $parts[] = Str::limit(strip_tags($package->description), 300);
                }
            }
        }

        return implode('. ', array_unique($parts));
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
        $query = User::where('user_type', 3)
            ->where('user_status', 1)
            ->where('is_deleted', 0);

        if (!$force) {
            $query->whereNull('embedding');
        }

        $coaches = $query->with('userServicePackages')->get();

        $processed = 0;
        $failed = 0;

        foreach ($coaches as $coach) {
            try {
                $profileText = $this->buildCoachProfileText($coach);
                $embedding = $this->generateEmbedding($profileText);

                if ($embedding) {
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