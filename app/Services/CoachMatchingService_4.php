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
        'semantic'     => 30,  // Reduced from 56 to balance other factors
        'coaching_style'  => 15,  // Increased from 12
        'topics'       => 15,  // Increased from 12
        'language'     => 12,  // Increased from 10
        'mode'         => 8,   // Increased from 5
        'availability' => 8,   // Increased from 5
        'reviews'      => 7,   // Increased from 5
        'budget'       => 3,   // Slightly reduced from 4
        'experience'   => 2,   // Slightly reduced from 3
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
        
        $query = User::where('user_type', 3)
            ->where('user_status', 1)
            ->where('is_published', 1)
            ->where('is_deleted', 0)
            ->whereNotNull('embedding');
        
        // Add category-based filtering if we can determine the category
        if ($userCategory) {
            Log::info('Applying category filter', ['category_id' => $userCategory, 'category_name' => array_search($userCategory, self::COACH_TYPES)]);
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
            ->filter(fn ($c) => $c->match_score > 0)  // Changed from 48 to 0 to allow for category-based matches
            ->sort(function ($a, $b) {
                if ($b->match_score !== $a->match_score) {
                    return $b->match_score <=> $a->match_score;
                }
                return $a->min_price <=> $b->min_price;
            })
            ->take(5)
            ->values();

        Log::info('Final results', [
            'returned_count' => $filtered->count(),
            'top_coach' => $filtered->first() ? ($filtered->first()->name ?? $filtered->first()->display_name ?? $filtered->first()->first_name . ' ' . $filtered->first()->last_name) : 'none',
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
                'guitar', 'piano', 'drums', 'violin', 'flute', 'trumpet', 'saxophone', 'cello', 'harmonica', 'ukelele', 'bass', 'organ', 'harp', 'xylophone', 'trombone', 'clarinet', 'oboe', 'horn', 'tuba', 'percussion', 'instrument', 'band', 'song', 'composition',
                'musical', 'artist', 'performance', 'creative skills', 'artistic', 'handmade', 'artisan'
            ],
        ];
        
        // Try keyword-based detection first
        Log::info('Starting category detection for query', ['query' => $queryText]);
        
        // Store potential matches with priority scores
        $potentialMatches = [];
        
        foreach ($categoryKeywords as $categoryId => $keywords) {
            foreach ($keywords as $keyword) {
                // Check for exact match of the keyword in the query text
                if (stripos($queryText, $keyword) !== false) {
                    // Give priority to more specific categories over general ones like "learn"
                    $priority = 10; // Default priority
                    
                    // Increase priority for specific skills over general terms
                    if (in_array($keyword, ['guitar', 'piano', 'flute', 'trumpet', 'saxophone', 'cello', 'harmonica', 'ukelele', 'bass', 'organ', 'harp', 'xylophone', 'trombone', 'clarinet', 'oboe', 'horn', 'tuba', 'percussion', 'math', 'mathematics', 'french', 'spanish', 'physics', 'chemistry'])) {
                        $priority = 20; // Higher priority for specific skills
                    } elseif (in_array($keyword, ['learn', 'study', 'education'])) {
                        $priority = 5; // Lower priority for general terms
                    }
                    
                    $potentialMatches[] = [
                        'category_id' => $categoryId,
                        'keyword_found' => $keyword,
                        'priority' => $priority
                    ];
                    
                    Log::info('Potential category match found', [
                        'query' => $queryText,
                        'keyword_found' => $keyword,
                        'category_id' => $categoryId,
                        'priority' => $priority
                    ]);
                }
            }
        }
        
        // Select the match with highest priority
        if (!empty($potentialMatches)) {
            Log::info('Potential matches before sorting', [
                'query' => $queryText,
                'matches' => $potentialMatches
            ]);
            
            usort($potentialMatches, function($a, $b) {
                return $b['priority'] - $a['priority'];
            });
            
            Log::info('Potential matches after sorting', [
                'query' => $queryText,
                'sorted_matches' => $potentialMatches
            ]);
            
            $bestMatch = $potentialMatches[0];
            
            Log::info('Category detected via keyword for query', [
                'query' => $queryText,
                'keyword_found' => $bestMatch['keyword_found'],
                'category_id' => $bestMatch['category_id'],
                'category_name' => array_search($bestMatch['category_id'], self::COACH_TYPES),
                'priority' => $bestMatch['priority']
            ]);
            
            return $bestMatch['category_id'];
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
            self::COACH_TYPES['EDUCATION'] => "learning education tutoring academic studies school college university degree courses lessons subjects study skills educational support academic guidance",
            self::COACH_TYPES['FINANCIAL'] => "finance money investment budget saving financial planning taxes debt credit loans stocks trading wealth retirement insurance accounting business funding profit loss revenue",
            self::COACH_TYPES['CAREER'] => "career job work professional employment interview promotion skills resume cv networking leadership management team productivity time negotiation salary position role company corporate entrepreneur",
            self::COACH_TYPES['HEALTH'] => "health fitness exercise diet nutrition wellness weight medical body physical mental therapy psychology mindfulness meditation sleep energy strength cardio yoga pilates running swimming",
            self::COACH_TYPES['PERSONAL'] => "personal life relationship family emotional mental stress balance confidence self-esteem communication social dating marriage parenting happiness fulfillment purpose goals motivation change growth",
            self::COACH_TYPES['SPORTS'] => "sport athletic training fitness exercise performance competition football basketball tennis golf soccer swimming running cycling weightlifting boxing martial arts technique strategy conditioning",
            self::COACH_TYPES['CREATIVE'] => "creative art music writing design photography craft expression painting drawing sculpture poetry novel screenplay film video graphic ui ux fashion architecture theater dance singing"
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
        if ($highestSimilarity > 0.2) { // Adjust threshold as needed
            return $bestMatchCategory;
        }
        
        return null;
    }

    public function matchCoachesByText(string $text)
    {
        // For text-based matching, we'll still apply category filtering if possible
        // But we'll need to parse the text to extract preferences
        $parsedPreferences = $this->parseTextForPreferences($text);
        $parsedPreferences['initial_goal'] = $text;
        $parsedPreferences['desired_outcome'] = $text;
        return $this->matchCoaches($parsedPreferences);
    }

    /**
     * Parse text to extract preferences for category-based matching
     */
    private function parseTextForPreferences(string $text): array
    {
        return [
            'initial_goal' => $text,
            'desired_outcome' => $text,
            'language' => 'English', // Default
            'coaching_style' => null,
            'mode' => 'No preference',
            'budget' => 'No preference yet',
            'industry_experience' => 'not_important',
        ];
    }

    /**
     * Score coach with improved logic
     */
    private function scoreCoach($coach, $preferences, $userEmbedding, $userCategory = null)
    {
        $scores = array_fill_keys(array_keys(self::WEIGHTS), 0);

        /* =========================
         * 1. SEMANTIC (30)
         * ========================= */
        if ($userEmbedding && $coach->embedding) {
            $coachEmbedding = json_decode($coach->embedding, true);
            $similarity = $this->cosineSimilarity($userEmbedding, $coachEmbedding);
            $similarity = max(0, min(1, $similarity));
            $scores['semantic'] = round($similarity * self::WEIGHTS['semantic'], 2);
        }

        /* =========================
         * 2. TOPICS (15)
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
        * 3. COACHING STYLE (15)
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
                    // Perfect match → 15
                    $styleScore = self::WEIGHTS['coaching_style'];
                }
                elseif ($userStyle === 'C') {
                    // Flexible users tolerate mismatch
                    $styleScore = self::WEIGHTS['coaching_style'] * 0.6; // 9
                }
                else {
                    // Partial compatibility
                    $styleScore = self::WEIGHTS['coaching_style'] * 0.3; // 4.5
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
            self::WEIGHTS['coaching_style'], // 15
            round($styleScore, 2)
        );

        /* =========================
         * 4. LANGUAGE (12)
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
         * 5. DELIVERY MODE (8)
         * ========================= */
        $scores['mode'] = $this->calculatePackageModeScore($preferences['mode'] ?? 'No preference', $coach->userServicePackages);

        /* =========================
         * 6. AVAILABILITY (8)
         * ========================= */
        if ($coach->is_avail_for_relavant && $coach->is_online) {
            $scores['availability'] = self::WEIGHTS['availability'];
        } elseif ($coach->is_avail_for_relavant) {
            $scores['availability'] = self::WEIGHTS['availability'] * 0.6;
        }

        /* =========================
         * 7. REVIEWS (7)
         * ========================= */
        if ($coach->reviews->count()) {
            $avgRating = $coach->reviews->avg('rating');
            $scores['reviews'] = round(
                ($avgRating / 5) * self::WEIGHTS['reviews'],
                2
            );
        }

        /* =========================
        * 8. EXPERIENCE (2)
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
         * 9. BUDGET (3)
         * ========================= */
        $scores['budget'] = $this->calculateBudgetScore(
            $preferences['budget'] ?? 'No preference yet',
            $coach->userServicePackages
        );

        /* ========================= */
        $total = array_sum($scores);

        // Add minimum compatibility check to prevent irrelevant matches
        $hasBasicCompatibility = 
            $scores['topics'] >= 5 ||              // At least some topic overlap
            $scores['semantic'] >= 10 ||           // At least some semantic similarity
            $scores['language'] >= 6;              // At least language match
        
        // If we had a category match but still no basic compatibility, 
        // ensure the coach matches the category to prevent cross-category matches
        $coachCategory = $coach->userProfessional->coach_type ?? null;
        
        if ($userCategory && $coachCategory && $userCategory !== $coachCategory) {
            // This coach doesn't match the user's detected category, set score to 0
            $total = 0;
            Log::info('Coach filtered out - category mismatch', [
                'coach_id' => $coach->id,
                'coach_name' => $coach->name ?? $coach->first_name . ' ' . $coach->last_name,
                'coach_category' => $coachCategory,
                'user_category' => $userCategory,
                'coach_category_name' => array_search($coachCategory, self::COACH_TYPES),
                'user_category_name' => array_search($userCategory, self::COACH_TYPES)
            ]);
        } elseif (!$hasBasicCompatibility) {
            $total = 0; // No match if basic compatibility isn't met
        }
        
        // Additional check: If user is looking for specific topics (like mathematics) and 
        // the coach doesn't have relevant topics, set score to 0
        $userQuery = strtolower($preferences['initial_goal'] . ' ' . $preferences['desired_outcome']);
        $relevantKeywords = [
            'math', 'mathematics', 'algebra', 'geometry', 'calculus', 'science', 'physics', 'chemistry',
            'french', 'spanish', 'german', 'chinese', 'mandarin', 'japanese', 'korean', 'italian', 
            'portuguese', 'language', 'linguistics', 'pronunciation', 'vocabulary', 'grammar', 
            'conversational', 'fluency', 'translation', 'interpretation',
            'guitar', 'piano', 'drums', 'violin', 'flute', 'trumpet', 'saxophone', 'cello', 'harmonica', 'ukelele', 'bass', 'organ', 'harp', 'xylophone', 'trombone', 'clarinet', 'oboe', 'horn', 'tuba', 'percussion', 'instrument', 'band', 'song', 'composition',
            'musical', 'artist', 'performance', 'creative skills', 'artistic', 'handmade', 'artisan'
        ];
        
        $userLookingForSpecificTopic = false;
        foreach ($relevantKeywords as $keyword) {
            if (strpos($userQuery, $keyword) !== false) {
                $userLookingForSpecificTopic = true;
                break;
            }
        }
        
        if ($userLookingForSpecificTopic && $scores['topics'] < 3) {
            // User is looking for specific topic but coach doesn't have relevant topics
            $total = 0;
            Log::info('Coach filtered out - specific topic mismatch', [
                'coach_id' => $coach->id,
                'coach_name' => $coach->name ?? $coach->first_name . ' ' . $coach->last_name,
                'user_query' => $userQuery,
                'topic_score' => $scores['topics'],
                'coach_topics' => $coach->coaching_topics
            ]);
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
        
        // Split user goals into meaningful tokens
        $userTokens = array_filter(explode(' ', preg_replace('/[^\w\s]/', ' ', $userGoalsLower)));
        
        foreach ($coachTopics as $topic) {
            $topicLower = strtolower(trim($topic));
            
            // Exact phrase match gets higher score
            if (strpos($userGoalsLower, $topicLower) !== false) {
                $score += 3;
            }
            
            // Individual word matches
            $topicWords = array_filter(explode(' ', $topicLower));
            foreach ($topicWords as $word) {
                if (strlen($word) > 2) {
                    foreach ($userTokens as $token) {
                        if (strlen($token) > 2 && 
                            (strpos($token, $word) !== false || strpos($word, $token) !== false)) {
                            $score += 1;
                        }
                    }
                }
            }
        }

        return min(self::WEIGHTS['topics'], $score);
    }

    private function calculateBudgetScore(string $userBudget, $packages): float
    {
        if ($userBudget === 'No preference yet') {
            return self::WEIGHTS['budget'] * 0.6;
        }

        $map = [
            '< $80'     => [0, 80],
            '$80–$150'  => [80, 150],
            '$150–$300' => [150, 300],
        ];

        if (!isset($map[$userBudget]) || $packages->isEmpty()) {
            return 0;
        }

        [$min, $max] = $map[$userBudget];
        $price = $packages->where('package_status', 1)->whereNotNull('price')->min(fn ($p) => (float) $p->price);

        if (!$price) {
            return 0;
        }

        if ($price >= $min && $price <= $max) {
            return self::WEIGHTS['budget'];
        }

        if ($price <= $max * 1.2) {
            return self::WEIGHTS['budget'] * 0.6;
        }

        return 0;
    }

    /**
     * Generate match explanation
     */
    private function generateMatchExplanation($coach, $preferences, $scores)
    {
        $coachName = $coach->display_name ?? ($coach->first_name . ' ' . $coach->last_name);
        $reasons = [];

        if ($scores['semantic'] > 15) {
            $reasons[] = "strong alignment with your goals";
        }

        if ($scores['topics'] > 8) {
            $reasons[] = "relevant expertise in your areas of interest";
        }

        if ($scores['reviews'] > 5) {
            $reviewCount = $coach->reviews->count();
            $reasons[] = "excellent track record ({$reviewCount} positive reviews)";
        }

        if (($preferences['industry_experience'] ?? '') === 'yes'
            && ($coach->userProfessional->experience ?? 0) >= 4) {
            $reasons[] = "strong industry background";
        }

        if (($scores['coaching_style'] ?? 0) >= 10) {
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
            ->pluck('price_model_name')  // Updated to handle potential relationship issue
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