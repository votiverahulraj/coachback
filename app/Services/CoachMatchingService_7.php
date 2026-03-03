<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CoachMatchingService
{
    // Adjusted weights for better balance
    private const WEIGHTS = [
        'semantic'        => 35,  // Increased - most reliable
        'category_match'  => 20,  // New - replaces hard filtering
        'topics'          => 15,
        'coaching_style'  => 10,
        'language'        => 8,
        'reviews'         => 5,
        'mode'            => 4,
        'budget'          => 2,
        'experience'      => 1,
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

    // Enhanced keyword patterns with better specificity
    private const KEYWORD_SYNONYMS = [
        'EDUCATION' => [
            'keywords' => ['math', 'mathematics', 'algebra', 'calculus', 'geometry', 'physics',
                          'chemistry', 'biology', 'tutor', 'homework', 'exam', 'test', 'study',
                          'academic', 'school', 'college', 'university', 'learn language',
                          'spanish', 'french', 'german', 'chinese', 'japanese'],
            'phrases' => ['learn to read', 'improve grades', 'test prep', 'study skills'],
        ],
        'CREATIVE' => [
            'keywords' => ['guitar', 'piano', 'drums', 'violin', 'music', 'painting', 'drawing',
                          'photography', 'art', 'design', 'illustration', 'creative writing'],
            'phrases' => ['learn instrument', 'play music', 'artistic skills'],
        ],
        'FINANCIAL' => [
            'keywords' => ['investment', 'trading', 'stocks', 'forex', 'crypto', 'budget',
                          'savings', 'retirement', 'portfolio', 'wealth', 'debt', 'mortgage'],
            'phrases' => ['manage money', 'financial planning', 'save money', 'invest money'],
        ],
        'CAREER' => [
            'keywords' => ['job', 'career', 'resume', 'cv', 'interview', 'promotion', 'leadership',
                          'management', 'workplace', 'networking', 'salary', 'negotiation'],
            'phrases' => ['find job', 'career change', 'get promoted', 'job search'],
        ],
        'HEALTH' => [
            'keywords' => ['fitness', 'workout', 'exercise', 'diet', 'nutrition', 'weight loss',
                          'mental health', 'wellness', 'yoga', 'meditation', 'stress'],
            'phrases' => ['lose weight', 'get fit', 'healthy eating', 'mental wellness'],
        ],
        'PERSONAL' => [
            'keywords' => ['confidence', 'self-esteem', 'relationship', 'dating', 'marriage',
                          'communication', 'social skills', 'life purpose', 'happiness'],
            'phrases' => ['personal growth', 'self improvement', 'life coaching', 'better relationships'],
        ],
        'SPORTS' => [
            'keywords' => ['football', 'basketball', 'tennis', 'golf', 'soccer', 'running',
                          'swimming', 'athletic', 'sports training', 'competition'],
            'phrases' => ['sports performance', 'athletic training', 'play better'],
        ],
        'LIFESTYLE' => [
            'keywords' => ['work-life balance', 'time management', 'productivity', 'habits',
                          'organization', 'mindfulness'],
            'phrases' => ['better habits', 'manage time', 'life balance'],
        ],
    ];

    private array $styleCategoryMap = [
        'A' => [
            self::COACH_TYPES['CAREER'],
            self::COACH_TYPES['FINANCIAL'],
            self::COACH_TYPES['EDUCATION'],
            self::COACH_TYPES['SPORTS'],
        ],
        'B' => [
            self::COACH_TYPES['PERSONAL'],
            self::COACH_TYPES['HEALTH'],
            self::COACH_TYPES['LIFESTYLE'],
        ],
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
     * Main matching method with improved accuracy
     */
    public function matchCoaches(array $preferences)
    {
        try {
            // Validate input
            $preferences = $this->validateAndNormalizePreferences($preferences);

            // Build query text
            $queryText = $this->buildQueryText($preferences);

            // Preprocess with improved logic
            $preprocessedQuery = $this->preprocessQuery($queryText);

            // Generate user embedding with retry logic
            $userEmbedding = $this->generateEmbedding($this->buildUserProfileText($preferences));

            // Enhanced category detection with ensemble
            $categoryResults = $this->detectCategoryEnsemble($queryText, $preprocessedQuery);

            // Log for analytics
            $this->safelyLogQuery($preferences, $categoryResults);

            Log::info('Coach matching initiated', [
                'query' => $queryText,
                'preprocessed' => $preprocessedQuery,
                'categories' => array_slice($categoryResults, 0, 3),
                'has_embedding' => !is_null($userEmbedding),
            ]);

            // Get coaches with soft filtering
            $coaches = $this->getCoachesWithSoftFiltering($categoryResults);

            if ($coaches->isEmpty()) {
                Log::warning('No coaches found - using fallback');
                $coaches = $this->getFallbackCoaches();
            }

            // Score all coaches
            $scored = $coaches->map(function ($coach) use ($preferences, $userEmbedding, $categoryResults) {
                return $this->scoreCoach($coach, $preferences, $userEmbedding, $categoryResults);
            });

            // Filter and sort with fallback thresholds
            $filtered = $this->filterAndSortCoaches($scored);

            // Log results
            $this->safelyLogResults($preferences, $filtered, $categoryResults);

            // Format response
            return $filtered->map(fn ($coach) => $this->formatCoachResponse($coach));

        } catch (\Exception $e) {
            Log::error('Coach matching failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            // Return fallback coaches on critical failure
            return $this->getFallbackMatches();
        }
    }

    /**
     * Validate and normalize preferences
     */
    private function validateAndNormalizePreferences(array $preferences): array
    {
        return [
            'initial_goal' => trim($preferences['initial_goal'] ?? ''),
            'desired_outcome' => trim($preferences['desired_outcome'] ?? ''),
            'language' => trim($preferences['language'] ?? 'English'),
            'coaching_style' => strtoupper(trim($preferences['coaching_style'] ?? '')),
            'mode' => trim($preferences['mode'] ?? 'No preference'),
            'budget' => trim($preferences['budget'] ?? 'No preference yet'),
            'industry_experience' => trim($preferences['industry_experience'] ?? 'not_important'),
        ];
    }

    /**
     * Build query text from preferences
     */
    private function buildQueryText(array $preferences): string
    {
        $parts = array_filter([
            $preferences['initial_goal'],
            $preferences['desired_outcome'],
        ]);

        return implode(' ', $parts);
    }

    /**
     * Improved preprocessing without aggressive lemmatization
     */
    private function preprocessQuery(string $query): string
    {
        // Convert to lowercase
        $query = mb_strtolower($query, 'UTF-8');

        // Remove special characters but keep apostrophes for contractions
        $query = preg_replace("/[^a-z0-9\s'\-]/u", ' ', $query);

        // Normalize whitespace
        $query = preg_replace('/\s+/', ' ', $query);

        // Remove stop words
        $stopWords = [
            'i', 'me', 'my', 'we', 'our', 'you', 'your', 'am', 'is', 'are', 'was', 'were',
            'be', 'been', 'being', 'have', 'has', 'had', 'do', 'does', 'did', 'a', 'an',
            'the', 'and', 'but', 'if', 'or', 'of', 'at', 'by', 'for', 'with', 'about',
            'to', 'from', 'in', 'on', 'that', 'this', 'it', 'can', 'will', 'would',
        ];

        $words = explode(' ', $query);
        $filteredWords = array_filter($words, function($word) use ($stopWords) {
            $word = trim($word);
            return !empty($word) && strlen($word) > 2 && !in_array($word, $stopWords);
        });

        // Only apply safe transformations
        $normalized = array_map(function($word) {
            // Remove trailing 's' only if word is longer than 4 chars and doesn't end in 'ss'
            if (strlen($word) > 4 && substr($word, -1) === 's' && substr($word, -2) !== 'ss') {
                return substr($word, 0, -1);
            }
            return $word;
        }, $filteredWords);

        return trim(implode(' ', array_unique($normalized)));
    }

    /**
     * Enhanced category detection ensemble
     */
    private function detectCategoryEnsemble(string $originalQuery, string $preprocessedQuery): array
    {
        $results = [];

        // Method 1: Enhanced keyword matching (fast, reliable for specific queries)
        try {
            $keywordResults = $this->detectViaEnhancedKeywords($originalQuery, $preprocessedQuery);
            $results['keyword'] = $keywordResults;
        } catch (\Exception $e) {
            Log::warning('Keyword detection failed: ' . $e->getMessage());
            $results['keyword'] = [];
        }

        // Method 2: Semantic similarity (good for natural language)
        try {
            $semanticResults = $this->detectViaSemantic($originalQuery);
            $results['semantic'] = $semanticResults;
        } catch (\Exception $e) {
            Log::warning('Semantic detection failed: ' . $e->getMessage());
            $results['semantic'] = [];
        }

        // Method 3: LLM classification (best for ambiguous queries)
        try {
            $llmResults = $this->detectViaLLM($originalQuery);
            $results['llm'] = $llmResults;
        } catch (\Exception $e) {
            Log::warning('LLM detection failed: ' . $e->getMessage());
            $results['llm'] = [];
        }

        // Combine with intelligent weighting
        return $this->combineDetectionResults($results, $preprocessedQuery);
    }

    /**
     * Enhanced keyword detection with phrase matching
     */
    private function detectViaEnhancedKeywords(string $originalQuery, string $preprocessedQuery): array
    {
        $results = [];
        $queryLower = mb_strtolower($originalQuery, 'UTF-8');

        foreach (self::KEYWORD_SYNONYMS as $categoryName => $patterns) {
            $score = 0;
            $matches = [];

            // Check phrases first (more specific)
            if (isset($patterns['phrases'])) {
                foreach ($patterns['phrases'] as $phrase) {
                    if (mb_stripos($queryLower, $phrase) !== false) {
                        $score += 15;
                        $matches[] = $phrase;
                    }
                }
            }

            // Check keywords
            if (isset($patterns['keywords'])) {
                foreach ($patterns['keywords'] as $keyword) {
                    // Use word boundary checking for better accuracy
                    if (preg_match('/\b' . preg_quote($keyword, '/') . '\b/iu', $queryLower)) {
                        $score += 5;
                        $matches[] = $keyword;
                    }
                }
            }

            if ($score > 0) {
                $categoryId = self::COACH_TYPES[$categoryName];
                $confidence = min(100, $score * 2); // Scale to 0-100

                $results[] = [
                    'category_id' => $categoryId,
                    'category_name' => $categoryName,
                    'confidence' => $confidence,
                    'score' => $score,
                    'matches' => array_slice($matches, 0, 5),
                    'method' => 'keyword',
                ];
            }
        }

        usort($results, fn($a, $b) => $b['score'] <=> $a['score']);
        return $results;
    }

    /**
     * Semantic detection with improved samples
     */
    private function detectViaSemantic(string $query): array
    {
        $queryEmbedding = $this->generateEmbedding($query);
        if (!$queryEmbedding) {
            return [];
        }

        $categorySamples = [
            self::COACH_TYPES['EDUCATION'] => [
                "I want to learn mathematics and improve my algebra skills for school exams",
                "Need help with physics, chemistry, and science subjects for university",
                "Want to learn French language with conversational practice and grammar",
                "Looking for academic tutoring support in calculus and geometry",
                "Need help improving my writing and reading comprehension skills",
            ],
            self::COACH_TYPES['CREATIVE'] => [
                "I want to learn guitar and improve my musical skills and techniques",
                "Need help with piano lessons, music theory, and composition",
                "Looking to develop artistic skills in painting, drawing, and illustration",
                "Want coaching in photography techniques and creative visual arts",
                "Need guidance learning to play drums and improve rhythm",
            ],
            self::COACH_TYPES['FINANCIAL'] => [
                "I need help managing my personal finances and creating a monthly budget",
                "Want guidance on stock market trading and investment strategy planning",
                "Looking for advice on reducing debt and building savings effectively",
                "Need coaching on wealth building, financial planning, and retirement",
                "Help me understand investing in stocks, bonds, and cryptocurrency",
            ],
            self::COACH_TYPES['CAREER'] => [
                "I need career guidance for transitioning to a new job or industry",
                "Want help preparing for job interviews and updating my resume",
                "Looking for leadership development coaching and career advancement strategies",
                "Need assistance with career change planning and professional networking",
                "Help me negotiate a salary raise and plan my career progression",
            ],
            self::COACH_TYPES['HEALTH'] => [
                "I want to lose weight and improve my overall fitness and health",
                "Need help creating a workout routine and nutrition meal plan",
                "Looking for guidance on mental health, wellness, and stress management",
                "Want coaching for developing healthy lifestyle habits and exercise routines",
                "Help me build muscle, improve endurance, and eat healthier",
            ],
            self::COACH_TYPES['PERSONAL'] => [
                "I need help improving my relationships and communication with others",
                "Want coaching for personal growth, self-confidence, and self-esteem",
                "Looking for guidance on work-life balance and emotional intelligence",
                "Need support with building better relationships and social skills",
                "Help me find life purpose, happiness, and personal fulfillment",
            ],
            self::COACH_TYPES['SPORTS'] => [
                "I want to improve my athletic performance in basketball and sports",
                "Need coaching for competitive sports training and game preparation",
                "Looking for programs to enhance my running speed and performance",
                "Want guidance on sports technique, conditioning, and competition strategy",
                "Help me train for marathon running and improve my athletic abilities",
            ],
            self::COACH_TYPES['LIFESTYLE'] => [
                "I need help with time management and improving daily productivity",
                "Want coaching for building better habits and daily routines",
                "Looking for stress management guidance and work-life balance",
                "Need support organizing my life, priorities, and managing my time",
                "Help me develop better habits and create a balanced lifestyle",
            ],
        ];

        $results = [];

        foreach ($categorySamples as $categoryId => $samples) {
            $similarities = [];

            foreach ($samples as $sample) {
                $sampleEmbedding = Cache::remember(
                    'sample_embedding_' . md5($sample),
                    now()->addDays(90),
                    fn() => $this->generateEmbedding($sample)
                );

                if ($sampleEmbedding) {
                    $similarities[] = $this->cosineSimilarity($queryEmbedding, $sampleEmbedding);
                }
            }

            if (!empty($similarities)) {
                $maxSimilarity = max($similarities);
                $avgSimilarity = array_sum($similarities) / count($similarities);

                // Weighted combination favoring max similarity
                $combinedScore = ($maxSimilarity * 0.7) + ($avgSimilarity * 0.3);

                // Lower threshold for better recall
                if ($combinedScore > 0.12) {
                    $results[] = [
                        'category_id' => $categoryId,
                        'category_name' => array_search($categoryId, self::COACH_TYPES),
                        'confidence' => (int)($combinedScore * 100),
                        'score' => $combinedScore,
                        'max_similarity' => $maxSimilarity,
                        'method' => 'semantic',
                    ];
                }
            }
        }

        usort($results, fn($a, $b) => $b['score'] <=> $a['score']);
        return $results;
    }

    /**
     * LLM detection with improved prompting and error handling
     */
    private function detectViaLLM(string $query): array
    {
        $cacheKey = 'llm_category_v2_' . md5($query);

        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        try {
            $categories = array_filter(array_map(
                fn($id) => array_search($id, self::COACH_TYPES),
                self::COACH_TYPES
            ));

            $prompt = "You are a precise intent classifier for coaching requests.

User request: \"{$query}\"

Available categories: " . implode(', ', $categories) . "

Analyze the user's request and return up to 3 most relevant categories with confidence scores (0-100).

Respond with ONLY a valid JSON array, no explanations:
[
  {\"category\":\"EDUCATION\",\"confidence\":95},
  {\"category\":\"CAREER\",\"confidence\":40}
]

JSON:";

            $response = Http::withToken(config('services.openai.key'))
                ->timeout(10)
                ->retry(2, 1000)
                ->post('https://api.openai.com/v1/chat/completions', [
                    'model' => 'gpt-4o-mini',
                    'messages' => [
                        [
                            'role' => 'system',
                            'content' => 'You are a precise intent classifier. Respond with valid JSON only. No markdown, no explanations.'
                        ],
                        ['role' => 'user', 'content' => $prompt]
                    ],
                    'temperature' => 0.1,
                    'max_tokens' => 150,
                ]);

            if (!$response->successful()) {
                throw new \Exception('LLM API request failed: ' . $response->status());
            }

            $content = $response->json()['choices'][0]['message']['content'] ?? '';

            // Clean up response
            $content = trim($content);
            $content = preg_replace('/^```json\s*/i', '', $content);
            $content = preg_replace('/\s*```$/', '', $content);

            // Extract JSON array
            if (preg_match('/\[.*\]/s', $content, $jsonMatch)) {
                $classified = json_decode($jsonMatch[0], true);

                if (is_array($classified) && !empty($classified)) {
                    $results = [];

                    foreach ($classified as $item) {
                        if (!isset($item['category']) || !isset($item['confidence'])) {
                            continue;
                        }

                        $categoryName = strtoupper(trim($item['category']));
                        $categoryId = self::COACH_TYPES[$categoryName] ?? null;

                        if ($categoryId) {
                            $results[] = [
                                'category_id' => $categoryId,
                                'category_name' => $categoryName,
                                'confidence' => (int)$item['confidence'],
                                'score' => (int)$item['confidence'] / 100,
                                'method' => 'llm',
                            ];
                        }
                    }

                    if (!empty($results)) {
                        Cache::put($cacheKey, $results, now()->addHours(24));
                        return $results;
                    }
                }
            }

            throw new \Exception('Failed to parse LLM response');

        } catch (\Exception $e) {
            Log::error('LLM detection error', [
                'error' => $e->getMessage(),
                'query' => $query,
            ]);
            return [];
        }
    }

    /**
     * Intelligent combination of detection results
     */
    private function combineDetectionResults(array $results, string $preprocessedQuery): array
    {
        $combined = [];
        $queryLength = str_word_count($preprocessedQuery);

        // Dynamic weights based on query characteristics
        $weights = $this->calculateMethodWeights($queryLength, $results);

        // Aggregate scores by category
        foreach (['keyword', 'semantic', 'llm'] as $method) {
            if (empty($results[$method])) continue;

            foreach ($results[$method] as $result) {
                $categoryId = $result['category_id'];

                if (!isset($combined[$categoryId])) {
                    $combined[$categoryId] = [
                        'category_id' => $categoryId,
                        'category_name' => $result['category_name'],
                        'weighted_scores' => [],
                        'confidences' => [],
                        'methods' => [],
                        'raw_scores' => [],
                    ];
                }

                $weight = $weights[$method];
                $score = $result['score'] ?? ($result['confidence'] / 100);

                $combined[$categoryId]['weighted_scores'][] = $score * $weight;
                $combined[$categoryId]['confidences'][] = $result['confidence'];
                $combined[$categoryId]['methods'][] = $method;
                $combined[$categoryId]['raw_scores'][$method] = $result['confidence'];
            }
        }

        $finalResults = [];

        foreach ($combined as $categoryId => $data) {
            // Calculate final score
            $finalScore = array_sum($data['weighted_scores']);
            $finalConfidence = (int)($finalScore * 100);

            // Boost confidence when multiple methods agree
            $methodCount = count(array_unique($data['methods']));
            if ($methodCount >= 2) {
                $finalConfidence = min(100, $finalConfidence + 10);
            }
            if ($methodCount >= 3) {
                $finalConfidence = min(100, $finalConfidence + 5);
            }

            // Only include results with reasonable confidence
            if ($finalConfidence >= 20) {
                $finalResults[] = [
                    'category_id' => $categoryId,
                    'category_name' => $data['category_name'],
                    'confidence' => $finalConfidence,
                    'score' => $finalScore,
                    'methods_used' => array_unique($data['methods']),
                    'method_count' => $methodCount,
                    'raw_scores' => $data['raw_scores'],
                ];
            }
        }

        usort($finalResults, fn($a, $b) => $b['confidence'] <=> $a['confidence']);

        return $finalResults;
    }

    /**
     * Calculate dynamic method weights
     */
    private function calculateMethodWeights(int $queryLength, array $results): array
    {
        // Check if keyword detection found strong matches
        $hasStrongKeywordMatch = false;
        if (!empty($results['keyword'])) {
            $topKeyword = $results['keyword'][0] ?? null;
            if ($topKeyword && ($topKeyword['confidence'] ?? 0) >= 70) {
                $hasStrongKeywordMatch = true;
            }
        }

        if ($hasStrongKeywordMatch) {
            // Strong keyword match - trust it more
            return [
                'keyword' => 0.5,
                'semantic' => 0.25,
                'llm' => 0.25,
            ];
        }

        if ($queryLength <= 3) {
            // Very short query - balance keyword and LLM
            return [
                'keyword' => 0.35,
                'llm' => 0.35,
                'semantic' => 0.30,
            ];
        } elseif ($queryLength <= 8) {
            // Medium query - trust LLM more
            return [
                'llm' => 0.45,
                'semantic' => 0.30,
                'keyword' => 0.25,
            ];
        } else {
            // Long query - LLM excels with context
            return [
                'llm' => 0.50,
                'semantic' => 0.35,
                'keyword' => 0.15,
            ];
        }
    }

    /**
     * Get coaches with soft filtering (advisory category, not mandatory)
     */
    private function getCoachesWithSoftFiltering(array $categoryResults): \Illuminate\Database\Eloquent\Collection
    {
        $query = User::where('user_type', 3)
            ->where('user_status', 1)
            ->where('is_published', 1)
            ->where('is_deleted', 0);

        // Only apply hard filter if we have VERY high confidence
        $primaryCategory = $categoryResults[0]['category_id'] ?? null;
        $primaryConfidence = $categoryResults[0]['confidence'] ?? 0;

        if ($primaryCategory && $primaryConfidence >= 85) {
            // Include primary + related categories
            $allowedCategories = $this->getRelatedCategories($primaryCategory);

            $query->whereHas('userProfessional', function($q) use ($allowedCategories) {
                $q->whereIn('coach_type', $allowedCategories);
            });

            Log::info('Applied soft category filter', [
                'categories' => array_map(
                    fn($id) => array_search($id, self::COACH_TYPES),
                    $allowedCategories
                ),
                'confidence' => $primaryConfidence,
            ]);
        } else {
            Log::info('No category filter applied - using semantic scoring');
        }

        return $query->with([
            'languages',
            'reviews',
            'userServicePackages',
            'coachSubtypes',
            'userProfessional',
        ])->get();
    }

    /**
     * Fallback coaches when primary query returns nothing
     */
    private function getFallbackCoaches(): \Illuminate\Database\Eloquent\Collection
    {
        return User::where('user_type', 3)
            ->where('user_status', 1)
            ->where('is_published', 1)
            ->where('is_deleted', 0)
            ->with([
                'languages',
                'reviews',
                'userServicePackages',
                'coachSubtypes',
                'userProfessional',
            ])
            ->limit(20)
            ->get();
    }

    /**
     * Enhanced coach scoring with category as a component (not filter)
     */
    private function scoreCoach($coach, $preferences, $userEmbedding, $categoryResults = [])
    {
        $scores = array_fill_keys(array_keys(self::WEIGHTS), 0);

        // 1. SEMANTIC SIMILARITY (35 points)
        if ($userEmbedding && $coach->embedding) {
            try {
                $coachEmbedding = json_decode($coach->embedding, true);
                if (is_array($coachEmbedding)) {
                    $similarity = $this->cosineSimilarity($userEmbedding, $coachEmbedding);
                    $similarity = max(0, min(1, $similarity));
                    $scores['semantic'] = round($similarity * self::WEIGHTS['semantic'], 2);
                }
            } catch (\Exception $e) {
                Log::warning('Semantic scoring failed', ['coach_id' => $coach->id]);
            }
        }

        // 2. CATEGORY MATCH (20 points) - Soft scoring instead of hard filter
        $categoryScore = $this->calculateCategoryScore($coach, $categoryResults);
        $scores['category_match'] = $categoryScore;

        // 3. TOPICS (15 points)
        if ($coach->coaching_topics) {
            $topics = is_array($coach->coaching_topics)
                ? $coach->coaching_topics
                : explode(',', $coach->coaching_topics);

            $scores['topics'] = $this->calculateTopicsScore(
                $preferences['initial_goal'] . ' ' . $preferences['desired_outcome'],
                $topics
            );
        }

        // 4. COACHING STYLE (10 points)
        $scores['coaching_style'] = $this->calculateStyleScore($coach, $preferences);

        // 5. LANGUAGE (8 points)
        $scores['language'] = $this->calculateLanguageScore($coach, $preferences);

        // 6. REVIEWS (5 points)
        if ($coach->reviews->count()) {
            $avgRating = $coach->reviews->avg('rating');
            $reviewCount = $coach->reviews->count();

            // Boost for more reviews
            $reviewBoost = min(1, $reviewCount / 10);
            $scores['reviews'] = round(
                (($avgRating / 5) * self::WEIGHTS['reviews']) * (0.7 + 0.3 * $reviewBoost),
                2
            );
        }

        // 7. MODE (4 points)
        $scores['mode'] = $this->calculateModeScore($preferences, $coach->userServicePackages);

        // 8. BUDGET (2 points)
        $scores['budget'] = $this->calculateBudgetScore(
            $preferences['budget'],
            $coach->userServicePackages
        );

        // 9. EXPERIENCE (1 point)
        $scores['experience'] = $this->calculateExperienceScore($coach, $preferences);

        // Calculate total
        $total = array_sum($scores);

        // Populate coach object
        $coach->score_breakdown = $scores;
        $coach->match_score = round($total, 2);
        $coach->match_percentage = min(100, round($total));
        $coach->match_reason = $this->generateMatchExplanation($coach, $preferences, $scores);
        $coach->min_price = $coach->userServicePackages->min('price') ?? 0;

        // Add category info
        if (!empty($categoryResults)) {
            $coach->detected_category = $categoryResults[0]['category_name'];
            $coach->category_confidence = $categoryResults[0]['confidence'];
        }

        return $coach;
    }

    /**
     * Calculate category match score (soft scoring)
     */
    private function calculateCategoryScore($coach, array $categoryResults): float
    {
        if (empty($categoryResults)) {
            return self::WEIGHTS['category_match'] * 0.5; // Neutral score
        }

        $coachCategory = $coach->userProfessional->coach_type ?? null;
        if (!$coachCategory) {
            return 0;
        }

        $maxScore = 0;

        // Check against all detected categories
        foreach ($categoryResults as $result) {
            if ($result['category_id'] === $coachCategory) {
                // Direct match
                $confidence = $result['confidence'] / 100;
                $score = self::WEIGHTS['category_match'] * $confidence;
                $maxScore = max($maxScore, $score);
            } else {
                // Check if in related categories
                $relatedCategories = $this->getRelatedCategories($result['category_id']);
                if (in_array($coachCategory, $relatedCategories)) {
                    $confidence = $result['confidence'] / 100;
                    $score = self::WEIGHTS['category_match'] * $confidence * 0.6; // Partial credit
                    $maxScore = max($maxScore, $score);
                }
            }
        }

        return round($maxScore, 2);
    }

    /**
     * Calculate style score
     */
    private function calculateStyleScore($coach, array $preferences): float
    {
        $userStyleRaw = strtoupper(trim($preferences['coaching_style'] ?? ''));

        $styleAlias = [
            'STRUCTURED' => 'A',
            'REFLECTIVE' => 'B',
            'FLEXIBLE'   => 'C',
        ];

        if (in_array($userStyleRaw, ['A', 'B', 'C'], true)) {
            $userStyle = $userStyleRaw;
        } elseif (isset($styleAlias[$userStyleRaw])) {
            $userStyle = $styleAlias[$userStyleRaw];
        } else {
            return self::WEIGHTS['coaching_style'] * 0.5; // Neutral
        }

        $coachTypeId = $coach->userProfessional->coach_type ?? null;
        if (!$coachTypeId) {
            return 0;
        }

        $preferredTypes = $this->styleCategoryMap[$userStyle] ?? [];

        if (in_array($coachTypeId, $preferredTypes, true)) {
            return self::WEIGHTS['coaching_style'];
        } elseif ($userStyle === 'C') {
            // Flexible style is compatible with most
            return self::WEIGHTS['coaching_style'] * 0.7;
        }

        return self::WEIGHTS['coaching_style'] * 0.3;
    }

    /**
     * Calculate language score
     */
    private function calculateLanguageScore($coach, array $preferences): float
    {
        $coachLanguages = $coach->languages
            ->pluck('languagename.language')
            ->map(fn ($l) => mb_strtolower(trim($l), 'UTF-8'))
            ->toArray();

        $preferredLanguage = mb_strtolower(trim($preferences['language'] ?? 'english'), 'UTF-8');

        if (in_array($preferredLanguage, $coachLanguages)) {
            return self::WEIGHTS['language'];
        } elseif (in_array('english', $coachLanguages)) {
            // Default to English if available
            return self::WEIGHTS['language'] * 0.6;
        } elseif (!empty($coachLanguages)) {
            return self::WEIGHTS['language'] * 0.3;
        }

        return 0;
    }

    /**
     * Calculate mode score
     */
    private function calculateModeScore(array $preferences, $packages): float
    {
        if ($packages->isEmpty()) {
            return 0;
        }

        $userMode = trim($preferences['mode'] ?? 'No preference');

        if ($userMode === 'No preference') {
            return self::WEIGHTS['mode'] * 0.6;
        }

        $modeMap = [1 => 'online', 2 => 'in-person', 3 => 'hybrid'];
        $userModeLower = mb_strtolower($userMode, 'UTF-8');

        $bestScore = 0;

        foreach ($packages as $package) {
            $coachMode = $modeMap[$package->delivery_mode] ?? null;

            if ($coachMode === $userModeLower) {
                $bestScore = self::WEIGHTS['mode'];
                break;
            } elseif ($coachMode === 'hybrid') {
                $bestScore = max($bestScore, self::WEIGHTS['mode'] * 0.8);
            }
        }

        return $bestScore;
    }

    /**
     * Calculate experience score
     */
    private function calculateExperienceScore($coach, array $preferences): float
    {
        if (!$coach->userProfessional || !$coach->userProfessional->experience) {
            return 0;
        }

        $level = (int) $coach->userProfessional->experience;
        $userPref = $preferences['industry_experience'] ?? 'not_important';

        if ($userPref === 'yes') {
            return $level >= 4 ? self::WEIGHTS['experience'] : 0;
        } elseif ($userPref === 'no') {
            return $level <= 2 ? self::WEIGHTS['experience'] : self::WEIGHTS['experience'] * 0.3;
        } else {
            return round(($level / 5) * self::WEIGHTS['experience'], 2);
        }
    }

    /**
     * Improved topics scoring
     */
    private function calculateTopicsScore(string $userGoals, array $coachTopics): float
    {
        if (empty($coachTopics)) {
            return 0;
        }

        $userGoalsLower = mb_strtolower($userGoals, 'UTF-8');
        $score = 0;

        // Tokenize user goals
        $userTokens = array_filter(
            preg_split('/\s+/', preg_replace('/[^\w\s]/u', ' ', $userGoalsLower)),
            fn($t) => strlen($t) > 2
        );

        foreach ($coachTopics as $topic) {
            $topicLower = mb_strtolower(trim($topic), 'UTF-8');

            // Exact phrase match
            if (mb_strpos($userGoalsLower, $topicLower) !== false) {
                $score += 4;
                continue;
            }

            // Word-level matching
            $topicWords = array_filter(
                preg_split('/\s+/', $topicLower),
                fn($w) => strlen($w) > 2
            );

            foreach ($topicWords as $topicWord) {
                foreach ($userTokens as $userToken) {
                    // Similar words (contains or is contained)
                    if (mb_strpos($userToken, $topicWord) !== false ||
                        mb_strpos($topicWord, $userToken) !== false) {
                        $score += 1;
                    }
                }
            }
        }

        return min(self::WEIGHTS['topics'], round($score, 2));
    }

    /**
     * Budget scoring
     */
    private function calculateBudgetScore(string $userBudget, $packages): float
    {
        if ($userBudget === 'No preference yet' || $packages->isEmpty()) {
            return self::WEIGHTS['budget'] * 0.6;
        }

        $budgetRanges = [
            '< $80'     => [0, 80],
            '$80–$150'  => [80, 150],
            '$150–$300' => [150, 300],
        ];

        if (!isset($budgetRanges[$userBudget])) {
            return self::WEIGHTS['budget'] * 0.5;
        }

        [$min, $max] = $budgetRanges[$userBudget];

        $minPrice = $packages
            ->where('package_status', 1)
            ->whereNotNull('price')
            ->min('price');

        if (!$minPrice) {
            return 0;
        }

        if ($minPrice >= $min && $minPrice <= $max) {
            return self::WEIGHTS['budget'];
        } elseif ($minPrice <= $max * 1.15) {
            return self::WEIGHTS['budget'] * 0.7;
        }

        return 0;
    }

    /**
     * Filter and sort coaches with adaptive thresholds
     */
    private function filterAndSortCoaches($scored): \Illuminate\Support\Collection
    {
        $thresholds = [40, 30, 20, 10];

        foreach ($thresholds as $threshold) {
            $filtered = $scored
                ->filter(fn ($c) => $c->match_score >= $threshold)
                ->sort(function ($a, $b) {
                    // Primary: match score
                    if ($b->match_score !== $a->match_score) {
                        return $b->match_score <=> $a->match_score;
                    }
                    // Secondary: review count
                    $aReviews = $a->reviews->count();
                    $bReviews = $b->reviews->count();
                    if ($bReviews !== $aReviews) {
                        return $bReviews <=> $aReviews;
                    }
                    // Tertiary: price
                    return $a->min_price <=> $b->min_price;
                })
                ->take(5)
                ->values();

            if ($filtered->count() >= 3) {
                Log::info("Coaches filtered with threshold {$threshold}", [
                    'count' => $filtered->count(),
                ]);
                return $filtered;
            }
        }

        // If still not enough, return top 5 by score
        return $scored
            ->sortByDesc('match_score')
            ->take(5)
            ->values();
    }

    /**
     * Generate embedding with retry logic
     */
    private function generateEmbedding(string $text, int $maxRetries = 2): ?array
    {
        $cacheKey = 'embedding_v2_' . md5($text);

        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        for ($attempt = 0; $attempt < $maxRetries; $attempt++) {
            try {
                $response = Http::withToken(config('services.openai.key'))
                    ->timeout(15)
                    ->post('https://api.openai.com/v1/embeddings', [
                        'model' => 'text-embedding-3-small',
                        'input' => $text,
                    ]);

                if ($response->successful()) {
                    $embedding = $response->json()['data'][0]['embedding'] ?? null;

                    if (is_array($embedding) && count($embedding) > 0) {
                        Cache::put($cacheKey, $embedding, now()->addDays(7)); // Shorter cache
                        return $embedding;
                    }
                }

                if ($attempt < $maxRetries - 1) {
                    usleep(500000); // Wait 500ms before retry
                }

            } catch (\Exception $e) {
                Log::warning('Embedding generation attempt failed', [
                    'attempt' => $attempt + 1,
                    'error' => $e->getMessage(),
                ]);

                if ($attempt < $maxRetries - 1) {
                    usleep(500000);
                }
            }
        }

        Log::error('Embedding generation failed after retries');
        return null;
    }

    /**
     * Calculate cosine similarity
     */
    private function cosineSimilarity(array $a, array $b): float
    {
        if (count($a) !== count($b) || empty($a)) {
            return 0;
        }

        $dot = 0;
        $magA = 0;
        $magB = 0;

        $count = count($a);
        for ($i = 0; $i < $count; $i++) {
            $dot += $a[$i] * $b[$i];
            $magA += $a[$i] * $a[$i];
            $magB += $b[$i] * $b[$i];
        }

        if ($magA == 0 || $magB == 0) {
            return 0;
        }

        return $dot / (sqrt($magA) * sqrt($magB));
    }

    /**
     * Generate match explanation
     */
    private function generateMatchExplanation($coach, $preferences, $scores): string
    {
        $coachName = $coach->display_name ?? ($coach->first_name . ' ' . $coach->last_name);
        $reasons = [];

        if ($scores['semantic'] >= 20) {
            $reasons[] = "strong alignment with your goals";
        }

        if ($scores['category_match'] >= 15) {
            $reasons[] = "expertise in your area of interest";
        }

        if ($scores['topics'] >= 8) {
            $reasons[] = "relevant specialized knowledge";
        }

        if ($scores['reviews'] >= 4) {
            $reviewCount = $coach->reviews->count();
            $avgRating = round($coach->reviews->avg('rating'), 1);
            $reasons[] = "excellent track record ({$reviewCount} reviews, {$avgRating}★)";
        }

        if ($scores['coaching_style'] >= 7) {
            $reasons[] = "compatible coaching approach";
        }

        if (empty($reasons)) {
            $reasons[] = "professional coaching background";
        }

        return sprintf(
            "%s is recommended based on %s.",
            $coachName,
            implode(', ', array_slice($reasons, 0, 3))
        );
    }

    /**
     * Get related categories
     */
    private function getRelatedCategories(int $categoryId): array
    {
        $relations = [
            self::COACH_TYPES['EDUCATION'] => [
                self::COACH_TYPES['EDUCATION'],
                self::COACH_TYPES['CAREER'],
            ],
            self::COACH_TYPES['CREATIVE'] => [
                self::COACH_TYPES['CREATIVE'],
                self::COACH_TYPES['PERSONAL'],
            ],
            self::COACH_TYPES['HEALTH'] => [
                self::COACH_TYPES['HEALTH'],
                self::COACH_TYPES['LIFESTYLE'],
                self::COACH_TYPES['SPORTS'],
            ],
            self::COACH_TYPES['CAREER'] => [
                self::COACH_TYPES['CAREER'],
                self::COACH_TYPES['FINANCIAL'],
                self::COACH_TYPES['PERSONAL'],
            ],
            self::COACH_TYPES['FINANCIAL'] => [
                self::COACH_TYPES['FINANCIAL'],
                self::COACH_TYPES['CAREER'],
            ],
            self::COACH_TYPES['PERSONAL'] => [
                self::COACH_TYPES['PERSONAL'],
                self::COACH_TYPES['LIFESTYLE'],
                self::COACH_TYPES['HEALTH'],
            ],
            self::COACH_TYPES['SPORTS'] => [
                self::COACH_TYPES['SPORTS'],
                self::COACH_TYPES['HEALTH'],
            ],
            self::COACH_TYPES['LIFESTYLE'] => [
                self::COACH_TYPES['LIFESTYLE'],
                self::COACH_TYPES['PERSONAL'],
                self::COACH_TYPES['HEALTH'],
            ],
        ];

        return $relations[$categoryId] ?? [$categoryId];
    }

    /**
     * Format coach response
     */
    private function formatCoachResponse($coach): array
    {
        $avgRating = $coach->reviews->count() > 0
            ? round($coach->reviews->avg('rating'), 1)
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

        $currency = optional($coach->userServicePackages->first())->currency ?? 'USD';
        $min = $coach->userServicePackages->min('price');
        $max = $coach->userServicePackages->max('price');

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
            'specialties' => array_slice($specialties, 0, 5),
            'languages' => $coach->languages->pluck('languagename.language')->toArray(),
            'delivery_mode' => $coach->userServicePackages->pluck('delivery_mode')->unique()->values(),
            'rating' => $avgRating,
            'total_sessions' => $coach->CoachBookingPackages->count(),
            'total_reviews' => $coach->reviews->count(),
            'match_score' => $coach->match_score,
            'match_percentage' => $coach->match_percentage,
            'match_reason' => $coach->match_reason,
            'score_breakdown' => $coach->score_breakdown,
            'detected_category' => $coach->detected_category ?? null,
            'category_confidence' => $coach->category_confidence ?? null,
            'is_verified' => $coach->is_verified == 1,
            'is_featured' => $coach->is_featured == 1,
            'is_online' => $coach->is_online == 1,
            'location' => $this->formatLocation($coach),
            'profile_url' => url('/coach/' . $coach->id),
            'price_display' => $min ? "{$currency} {$min} – {$max}" : 'Contact for pricing',
            'latest_package_id' => $latestPackage?->id,
            'package_count' => $coach->userServicePackages->count(),
            'package_types' => $coach->userServicePackages
                ->pluck('price_model_name')
                ->filter()
                ->unique()
                ->values()
                ->toArray(),
        ];
    }

    /**
     * Format location
     */
    private function formatLocation($coach): string
    {
        $parts = array_filter([
            $coach->city?->name,
            $coach->state?->name,
            $coach->country?->name
        ]);
        return implode(', ', $parts);
    }

    /**
     * Build user profile text
     */
    private function buildUserProfileText(array $prefs): string
    {
        return trim(sprintf(
            "User goal: %s. Desired outcome: %s. Preferred language: %s.",
            $prefs['initial_goal'] ?? 'Not specified',
            $prefs['desired_outcome'] ?? 'Not specified',
            $prefs['language'] ?? 'English'
        ));
    }

    /**
     * Build coach profile text
     */
    public function buildCoachProfileText($coach): string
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

        return implode('. ', array_unique(array_filter($parts)));
    }

    /**
     * Match coaches by text (simplified interface)
     */
    public function matchCoachesByText(string $text)
    {
        $preferences = [
            'initial_goal' => $text,
            'desired_outcome' => $text,
            'language' => 'English',
            'coaching_style' => null,
            'mode' => 'No preference',
            'budget' => 'No preference yet',
            'industry_experience' => 'not_important',
        ];

        return $this->matchCoaches($preferences);
    }

    /**
     * Update coach embedding
     */
    public function updateCoachEmbedding(User $coach): void
    {
        try {
            $coach->load('userServicePackages', 'coachSubtypes');
            $profileText = $this->buildCoachProfileText($coach);

            if (empty(trim($profileText))) {
                Log::warning('Empty profile text for coach', ['coach_id' => $coach->id]);
                return;
            }

            $embedding = $this->generateEmbedding($profileText);

            if ($embedding) {
                $coach->embedding = json_encode($embedding);
                $coach->save();

                Log::info('Coach embedding updated', ['coach_id' => $coach->id]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to update coach embedding', [
                'coach_id' => $coach->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Generate embeddings for all coaches
     */
    public function generateAllCoachEmbeddings(bool $force = false): array
    {
        $query = User::where('user_type', 3)
            ->where('user_status', 1)
            ->where('is_deleted', 0);

        if (!$force) {
            $query->whereNull('embedding');
        }

        $coaches = $query->with('userServicePackages', 'coachSubtypes')->get();

        $processed = 0;
        $failed = 0;

        foreach ($coaches as $coach) {
            try {
                $profileText = $this->buildCoachProfileText($coach);

                if (empty(trim($profileText))) {
                    echo "⊘ {$coach->first_name} {$coach->last_name} (empty profile)\n";
                    continue;
                }

                $embedding = $this->generateEmbedding($profileText);

                if ($embedding) {
                    DB::table('users')
                        ->where('id', $coach->id)
                        ->update(['embedding' => json_encode($embedding)]);

                    $processed++;
                    echo "✓ {$coach->first_name} {$coach->last_name}\n";
                } else {
                    $failed++;
                    echo "✗ {$coach->first_name} {$coach->last_name} (failed)\n";
                }

                usleep(300000); // Rate limiting: 300ms between requests

            } catch (\Exception $e) {
                $failed++;
                echo "✗ {$coach->first_name} {$coach->last_name} (error: {$e->getMessage()})\n";
                Log::error("Failed for coach {$coach->id}: " . $e->getMessage());
            }
        }

        return compact('processed', 'failed');
    }

    /**
     * Safely log query (don't fail if logging fails)
     */
    private function safelyLogQuery(array $preferences, array $categoryResults): void
    {
        try {
            DB::table('query_training_log')->insert([
                'query_text' => $preferences['initial_goal'] . ' ' . $preferences['desired_outcome'],
                'detected_category' => $categoryResults[0]['category_id'] ?? null,
                'confidence' => $categoryResults[0]['confidence'] ?? 0,
                'detection_methods' => !empty($categoryResults)
                    ? json_encode($categoryResults[0]['methods_used'] ?? [])
                    : null,
                'created_at' => now(),
            ]);
        } catch (\Exception $e) {
            // Silent fail - don't break matching
        }
    }

    /**
     * Safely log results (don't fail if logging fails)
     */
    private function safelyLogResults(array $preferences, $filtered, array $categoryResults): void
    {
        try {
            DB::table('matching_results_log')->insert([
                'query_text' => $preferences['initial_goal'] . ' ' . $preferences['desired_outcome'],
                'detected_category' => $categoryResults[0]['category_id'] ?? null,
                'confidence' => $categoryResults[0]['confidence'] ?? 0,
                'results_count' => $filtered->count(),
                'top_coach_id' => $filtered->first()->id ?? null,
                'top_match_score' => $filtered->first()->match_score ?? 0,
                'created_at' => now(),
            ]);
        } catch (\Exception $e) {
            // Silent fail - don't break matching
        }
    }

    /**
     * Get fallback matches on critical failure
     */
    private function getFallbackMatches(): \Illuminate\Support\Collection
    {
        try {
            $coaches = User::where('user_type', 3)
                ->where('user_status', 1)
                ->where('is_published', 1)
                ->where('is_deleted', 0)
                ->with(['languages', 'reviews', 'userServicePackages'])
                ->orderBy('is_featured', 'desc')
                ->orderBy('is_verified', 'desc')
                ->limit(5)
                ->get();

            return collect($coaches->map(function($coach) {
                $coach->match_score = 50;
                $coach->match_percentage = 50;
                $coach->match_reason = "Recommended coach";
                return $this->formatCoachResponse($coach);
            }));

        } catch (\Exception $e) {
            Log::critical('Fallback matches failed', ['error' => $e->getMessage()]);
            return collect([]);
        }
    }
}