<?php

// ==========================================
// ENHANCED AI MATCHING SERVICE
// Multi-level intent detection with keyword, semantic, and LLM approaches
// ==========================================

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CoachMatchingService
{
    private const WEIGHTS = [
        'semantic'        => 30,
        'coaching_style'  => 15,
        'topics'          => 15,
        'language'        => 12,
        'mode'            => 8,
        'availability'    => 8,
        'reviews'         => 7,
        'budget'          => 3,
        'experience'      => 2,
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
     * Match coaches with enhanced category detection
     */
    public function matchCoaches(array $preferences)
    {
        $userEmbedding = $this->generateEmbedding(
            $this->buildUserProfileText($preferences)
        );

        // Enhanced category detection with multi-level approach
        $categoryResults = $this->detectCategoryEnhanced($preferences);

        $primaryCategory = !empty($categoryResults) ? $categoryResults[0]['category_id'] : null;
        $primaryConfidence = !empty($categoryResults) ? $categoryResults[0]['confidence'] : 0;

        Log::info('Enhanced coach matching initiated', [
            'user_query' => $preferences['initial_goal'] . ' ' . $preferences['desired_outcome'],
            'detected_categories' => $categoryResults,
            'primary_category' => $primaryCategory,
            'primary_category_name' => $primaryCategory ? array_search($primaryCategory, self::COACH_TYPES) : 'none',
            'confidence' => $primaryConfidence,
        ]);

        $query = User::where('user_type', 3)
            ->where('user_status', 1)
            ->where('is_published', 1)
            ->where('is_deleted', 0)
            ->whereNotNull('embedding');

        // Apply category filter based on confidence level
        if ($primaryCategory && $primaryConfidence >= 60) {
            // High confidence - strict filtering
            Log::info('Applying strict category filter', [
                'category_id' => $primaryCategory,
                'category_name' => array_search($primaryCategory, self::COACH_TYPES),
                'confidence' => $primaryConfidence
            ]);

            $query->whereHas('userProfessional', function($q) use ($primaryCategory) {
                $q->where('coach_type', $primaryCategory);
            });
        } elseif ($primaryCategory && $primaryConfidence >= 30) {
            // Medium confidence - include related categories
            $relatedCategories = $this->getRelatedCategories($primaryCategory);

            Log::info('Applying relaxed category filter with related categories', [
                'primary_category' => $primaryCategory,
                'related_categories' => $relatedCategories,
                'confidence' => $primaryConfidence
            ]);

            $query->whereHas('userProfessional', function($q) use ($relatedCategories) {
                $q->whereIn('coach_type', $relatedCategories);
            });
        } else {
            // Low/no confidence - no category filter, rely on semantic matching
            Log::info('No category filter applied - using semantic matching only', [
                'confidence' => $primaryConfidence
            ]);
        }

        $coaches = $query->with([
            'languages',
            'reviews',
            'userServicePackages',
            'coachSubtypes',
            'userProfessional',
        ])->get();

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
            $this->scoreCoach($coach, $preferences, $userEmbedding, $categoryResults)
        );

        // Filter out coaches that don't meet minimum compatibility requirements
        $filtered = $scored
            ->filter(fn ($c) => $c->match_score > 30)
            ->sort(function ($a, $b) {
                if ($b->match_score !== $a->match_score) {
                    return $b->match_score <=> $a->match_score;
                }
                return $a->min_price <=> $b->min_price;
            })
            ->take(5)
            ->values();

        Log::info('Final matching results', [
            'returned_count' => $filtered->count(),
            'top_coach' => $filtered->first() ? ($filtered->first()->name ?? $filtered->first()->display_name ?? $filtered->first()->first_name . ' ' . $filtered->first()->last_name) : 'none',
            'top_coach_score' => $filtered->first() ? $filtered->first()->match_score : 'none'
        ]);

        return $filtered->map(fn ($coach) => $this->formatCoachResponse($coach));
    }

    /**
     * Enhanced category detection with multi-level approach
     */
    private function detectCategoryEnhanced(array $preferences): array
    {
        $queryText = strtolower($preferences['initial_goal'] . ' ' . $preferences['desired_outcome']);

        Log::info('Starting enhanced category detection', ['query' => $queryText]);

        // LEVEL 1: Enhanced keyword matching with context
        $keywordResult = $this->detectViaEnhancedKeywords($queryText);

        // LEVEL 2: Semantic embedding comparison
        $semanticResult = $this->detectViaSemantic($queryText);

        // LEVEL 3: LLM-based intent classification (most accurate but slower)
        $llmResult = $this->detectViaLLM($queryText);

        // Combine results with confidence scoring
        return $this->combineDetectionResults([
            'keyword' => $keywordResult,
            'semantic' => $semanticResult,
            'llm' => $llmResult,
        ], $queryText);
    }

    /**
     * LEVEL 1: Enhanced keyword detection with context awareness
     */
    private function detectViaEnhancedKeywords(string $query): array
    {
        $categoryPatterns = [
            self::COACH_TYPES['EDUCATION'] => [
                'high' => [
                    '/\b(math|mathematics|algebra|geometry|calculus|trigonometry)\b/i',
                    '/\b(physics|chemistry|biology|science)\b/i',
                    '/\b(learn|study|tutor|teach)\s+(french|spanish|german|chinese|japanese|korean|italian|portuguese|mandarin|arabic|hindi|russian)\b/i',
                    '/\b(academic|educational|school|college|university)\s+(help|support|tutoring|guidance)\b/i',
                    '/\bimprove\s+(my|in)\s+(math|science|english|reading|writing)\b/i',
                ],
                'medium' => [
                    '/\b(homework|assignment|exam|test)\s+(help|support)\b/i',
                    '/\b(language|linguistics)\s+(learning|lessons|classes)\b/i',
                    '/\bget\s+better\s+at\s+(reading|writing|grammar)\b/i',
                ],
                'low' => [
                    '/\b(learn|study|education)\b/i',
                ]
            ],

            self::COACH_TYPES['CREATIVE'] => [
                'high' => [
                    '/\b(guitar|piano|drums|violin|flute|trumpet|saxophone|cello|bass)\s+(lessons|learning|playing|practice)\b/i',
                    '/\blearn\s+to\s+play\s+(guitar|piano|drums|any\s+instrument)\b/i',
                    '/\b(painting|drawing|sculpture|photography)\s+(techniques|lessons|improvement)\b/i',
                    '/\bimprove\s+(my|in)\s+(art|music|creative|artistic)\s+(skills|abilities)\b/i',
                ],
                'medium' => [
                    '/\b(creative|artistic|art|music|design)\s+(help|guidance|coaching)\b/i',
                    '/\b(instrument|musical|composition|performance)\b/i',
                ],
                'low' => [
                    '/\b(creative|art|music|design)\b/i',
                ]
            ],

            self::COACH_TYPES['FINANCIAL'] => [
                'high' => [
                    '/\b(investment|trading|stock|forex)\s+(strategy|advice|guidance|help)\b/i',
                    '/\bmanage\s+(my|personal)\s+(finances|money|budget|debt)\b/i',
                    '/\b(retirement|savings|portfolio)\s+planning\b/i',
                    '/\bfinancial\s+(independence|freedom|planning|literacy)\b/i',
                ],
                'medium' => [
                    '/\b(budget|save|invest|wealth)\s+(help|advice)\b/i',
                    '/\b(money|financial)\s+management\b/i',
                ],
                'low' => [
                    '/\b(finance|money|investment)\b/i',
                ]
            ],

            self::COACH_TYPES['CAREER'] => [
                'high' => [
                    '/\b(career|job)\s+(change|transition|switch|advancement)\b/i',
                    '/\b(interview|resume|cv)\s+(preparation|help|coaching)\b/i',
                    '/\bfind\s+(a|new)\s+job\b/i',
                    '/\b(leadership|management)\s+(development|skills|training)\b/i',
                    '/\b(promotion|raise|salary)\s+negotiation\b/i',
                ],
                'medium' => [
                    '/\b(professional|work|workplace)\s+(development|skills)\b/i',
                    '/\b(networking|personal\s+brand)\b/i',
                ],
                'low' => [
                    '/\b(career|job|work|professional)\b/i',
                ]
            ],

            self::COACH_TYPES['HEALTH'] => [
                'high' => [
                    '/\b(lose|gain)\s+weight\b/i',
                    '/\b(fitness|exercise|workout)\s+(plan|program|routine)\b/i',
                    '/\b(nutrition|diet|healthy\s+eating)\s+(guidance|help|coaching)\b/i',
                    '/\bimprove\s+(my|physical)\s+(health|fitness|wellness)\b/i',
                    '/\b(mental|emotional)\s+health\s+(support|guidance)\b/i',
                ],
                'medium' => [
                    '/\b(wellness|wellbeing|lifestyle)\s+(coaching|improvement)\b/i',
                    '/\b(stress|anxiety)\s+management\b/i',
                ],
                'low' => [
                    '/\b(health|fitness|wellness)\b/i',
                ]
            ],

            self::COACH_TYPES['PERSONAL'] => [
                'high' => [
                    '/\b(relationship|marriage|dating)\s+(help|advice|coaching|counseling)\b/i',
                    '/\b(confidence|self-esteem|self-worth)\s+(building|improvement)\b/i',
                    '/\blife\s+(coaching|purpose|direction|balance)\b/i',
                    '/\b(communication|social)\s+skills\s+improvement\b/i',
                ],
                'medium' => [
                    '/\b(personal|emotional)\s+(growth|development)\b/i',
                    '/\b(happiness|fulfillment|purpose)\b/i',
                ],
                'low' => [
                    '/\b(personal|life|relationship)\b/i',
                ]
            ],

            self::COACH_TYPES['SPORTS'] => [
                'high' => [
                    '/\b(football|basketball|tennis|golf|soccer|swimming|running)\s+(coaching|training|improvement)\b/i',
                    '/\bimprove\s+(my|in)\s+(athletic|sports)\s+(performance|skills)\b/i',
                    '/\b(athletic|sports)\s+training\s+program\b/i',
                    '/\bget\s+better\s+at\s+(football|basketball|tennis|golf|soccer|any\s+sport)\b/i',
                ],
                'medium' => [
                    '/\b(sports|athletic)\s+(coaching|guidance)\b/i',
                    '/\b(performance|competition)\s+preparation\b/i',
                ],
                'low' => [
                    '/\b(sport|athletic|training)\b/i',
                ]
            ],

            self::COACH_TYPES['LIFESTYLE'] => [
                'high' => [
                    '/\bwork[- ]life\s+balance\b/i',
                    '/\b(time|stress)\s+management\b/i',
                    '/\b(productivity|organization)\s+(improvement|coaching)\b/i',
                ],
                'medium' => [
                    '/\b(lifestyle|habits)\s+(change|improvement)\b/i',
                ],
                'low' => [
                    '/\b(lifestyle|habits)\b/i',
                ]
            ],
        ];

        $results = [];

        foreach ($categoryPatterns as $categoryId => $confidenceLevels) {
            $highScore = 0;
            $mediumScore = 0;
            $lowScore = 0;
            $matchedPatterns = [];

            // Check high confidence patterns
            foreach ($confidenceLevels['high'] as $pattern) {
                if (preg_match($pattern, $query, $matches)) {
                    $highScore += 10;
                    $matchedPatterns[] = [
                        'pattern' => $pattern,
                        'match' => $matches[0],
                        'confidence' => 'high'
                    ];
                }
            }

            // Check medium confidence patterns
            foreach ($confidenceLevels['medium'] as $pattern) {
                if (preg_match($pattern, $query, $matches)) {
                    $mediumScore += 5;
                    $matchedPatterns[] = [
                        'pattern' => $pattern,
                        'match' => $matches[0],
                        'confidence' => 'medium'
                    ];
                }
            }

            // Only check low confidence if we don't have high confidence matches
            if ($highScore === 0) {
                foreach ($confidenceLevels['low'] as $pattern) {
                    if (preg_match($pattern, $query, $matches)) {
                        $lowScore += 2;
                        $matchedPatterns[] = [
                            'pattern' => $pattern,
                            'match' => $matches[0],
                            'confidence' => 'low'
                        ];
                    }
                }
            }

            $totalScore = $highScore + $mediumScore + $lowScore;

            if ($totalScore > 0) {
                $results[] = [
                    'category_id' => $categoryId,
                    'category_name' => array_search($categoryId, self::COACH_TYPES),
                    'confidence' => $this->calculateConfidence($highScore, $mediumScore, $lowScore),
                    'score' => $totalScore,
                    'matched_patterns' => $matchedPatterns,
                    'method' => 'keyword',
                ];
            }
        }

        // Sort by score
        usort($results, fn($a, $b) => $b['score'] <=> $a['score']);

        Log::info('Keyword detection results', [
            'query' => $query,
            'results_count' => count($results),
            'top_result' => !empty($results) ? $results[0] : null
        ]);

        return $results;
    }

    /**
     * Calculate confidence score (0-100)
     */
    private function calculateConfidence(int $high, int $medium, int $low): int
    {
        $total = $high + $medium + $low;
        if ($total === 0) return 0;

        // Weight high confidence matches more heavily
        $weightedScore = ($high * 3 + $medium * 1.5 + $low * 0.5) / ($total / 10);

        return min(100, (int)($weightedScore * 10));
    }

    /**
     * LEVEL 2: Semantic detection using embeddings
     */
    private function detectViaSemantic(string $query): array
    {
        $queryEmbedding = $this->generateEmbedding($query);
        if (!$queryEmbedding) {
            return [];
        }

        // Enhanced category sample texts with multiple examples
        $categorySamples = [
            self::COACH_TYPES['EDUCATION'] => [
                "I want to learn mathematics and improve my algebra skills for school exams and college preparation",
                "Need tutoring help with physics, chemistry, and science subjects for better grades",
                "Want to learn French language with conversational practice and grammar lessons",
                "Looking for academic support in calculus, geometry and trigonometry for university",
                "Need help studying for my biology exam and understanding complex scientific concepts",
            ],
            self::COACH_TYPES['CREATIVE'] => [
                "I want to learn guitar and improve my musical skills and performance abilities",
                "Need help with piano lessons, music theory, and composition techniques",
                "Looking to develop my artistic skills in painting, drawing and creative expression",
                "Want coaching in photography, design principles, and visual arts",
                "Need guidance in creative writing, storytelling and narrative development",
            ],
            self::COACH_TYPES['FINANCIAL'] => [
                "I need help managing my finances, creating a budget and investment strategy",
                "Want guidance on stock trading, portfolio management and retirement planning",
                "Looking for advice on debt reduction, savings goals and financial independence",
                "Need coaching on wealth building, money management and financial literacy",
                "Want help with tax planning, investment decisions and building passive income",
            ],
            self::COACH_TYPES['CAREER'] => [
                "I need career guidance for job transition and professional development",
                "Want help preparing for interviews, updating my resume and advancing my career",
                "Looking for leadership coaching and management skills development",
                "Need assistance with career change, networking and finding new opportunities",
                "Want coaching on salary negotiation, promotions and professional growth",
            ],
            self::COACH_TYPES['HEALTH'] => [
                "I want to lose weight, improve my fitness and develop healthy eating habits",
                "Need help creating a workout routine, nutrition plan and wellness strategy",
                "Looking for guidance on mental health, stress management and emotional wellbeing",
                "Want coaching for physical fitness, exercise programs and healthy lifestyle",
                "Need support with diet planning, weight management and overall health improvement",
            ],
            self::COACH_TYPES['PERSONAL'] => [
                "I need help improving my relationships, communication skills and emotional intelligence",
                "Want coaching for personal growth, self-confidence and life direction",
                "Looking for guidance on work-life balance, stress reduction and finding purpose",
                "Need support with relationship issues, family dynamics and social skills",
                "Want help building self-esteem, overcoming anxiety and achieving life goals",
            ],
            self::COACH_TYPES['SPORTS'] => [
                "I want to improve my athletic performance and sports-specific skills",
                "Need coaching for football, basketball or other competitive sports",
                "Looking for training programs to enhance my running, swimming or cycling",
                "Want guidance on sports technique, conditioning and competitive strategy",
                "Need help with athletic training, performance optimization and injury prevention",
            ],
            self::COACH_TYPES['LIFESTYLE'] => [
                "I need help with time management, productivity and work-life balance",
                "Want coaching for better habits, daily routines and lifestyle optimization",
                "Looking for guidance on stress management and creating a balanced life",
                "Need support organizing my life, managing priorities and reducing overwhelm",
            ],
        ];

        $results = [];

        foreach ($categorySamples as $categoryId => $samples) {
            $similarities = [];

            foreach ($samples as $sample) {
                $sampleEmbedding = $this->generateEmbedding($sample);
                if ($sampleEmbedding) {
                    $similarities[] = $this->cosineSimilarity($queryEmbedding, $sampleEmbedding);
                }
            }

            if (!empty($similarities)) {
                // Use average similarity for robustness
                $avgSimilarity = array_sum($similarities) / count($similarities);
                $maxSimilarity = max($similarities);

                // Combine average and max for final score
                $combinedScore = ($avgSimilarity * 0.6) + ($maxSimilarity * 0.4);

                if ($combinedScore > 0.15) {  // Threshold
                    $results[] = [
                        'category_id' => $categoryId,
                        'category_name' => array_search($categoryId, self::COACH_TYPES),
                        'confidence' => (int)($combinedScore * 100),
                        'score' => $combinedScore,
                        'avg_similarity' => $avgSimilarity,
                        'max_similarity' => $maxSimilarity,
                        'method' => 'semantic',
                    ];
                }
            }
        }

        usort($results, fn($a, $b) => $b['score'] <=> $a['score']);

        Log::info('Semantic detection results', [
            'query' => $query,
            'results_count' => count($results),
            'top_result' => !empty($results) ? $results[0] : null
        ]);

        return $results;
    }

    /**
     * LEVEL 3: LLM-based intent classification (most accurate)
     */
    private function detectViaLLM(string $query): array
    {
        $cacheKey = 'llm_category_' . md5($query);

        if (Cache::has($cacheKey)) {
            Log::info('LLM detection - using cached result', ['query' => $query]);
            return Cache::get($cacheKey);
        }

        try {
            $categories = array_map(
                fn($id) => array_search($id, self::COACH_TYPES),
                self::COACH_TYPES
            );

            $prompt = "Classify the following coaching request into one or more categories.

User request: \"{$query}\"

Available categories: " . implode(', ', array_filter($categories)) . "

Respond ONLY with a JSON array of objects, each containing:
- category: the category name (must match exactly from available categories)
- confidence: confidence score 0-100
- reasoning: brief explanation (max 50 words)

Example: [{\"category\":\"EDUCATION\",\"confidence\":95,\"reasoning\":\"User explicitly wants to learn mathematics\"}]

JSON:";

            $response = Http::withToken(config('services.openai.key'))
                ->timeout(10)
                ->post('https://api.openai.com/v1/chat/completions', [
                    'model' => 'gpt-4o-mini',  // Fast and cost-effective
                    'messages' => [
                        ['role' => 'system', 'content' => 'You are a precise intent classifier. Always respond with valid JSON only.'],
                        ['role' => 'user', 'content' => $prompt]
                    ],
                    'temperature' => 0.3,
                    'max_tokens' => 200,
                ]);

            if ($response->successful()) {
                $content = $response->json()['choices'][0]['message']['content'] ?? '';

                // Extract JSON from response
                $jsonMatch = null;
                if (preg_match('/\[.*\]/s', $content, $jsonMatch)) {
                    $classified = json_decode($jsonMatch[0], true);

                    if ($classified && is_array($classified)) {
                        $results = array_map(function($item) {
                            $categoryId = self::COACH_TYPES[strtoupper($item['category'])] ?? null;
                            return $categoryId ? [
                                'category_id' => $categoryId,
                                'category_name' => strtoupper($item['category']),
                                'confidence' => $item['confidence'],
                                'score' => $item['confidence'] / 100,
                                'reasoning' => $item['reasoning'] ?? '',
                                'method' => 'llm',
                            ] : null;
                        }, $classified);

                        $results = array_filter($results);

                        Log::info('LLM detection successful', [
                            'query' => $query,
                            'results_count' => count($results),
                            'top_result' => !empty($results) ? $results[0] : null
                        ]);

                        Cache::put($cacheKey, $results, now()->addHours(24));
                        return $results;
                    }
                }
            }

            Log::warning('LLM detection failed - invalid response', [
                'query' => $query,
                'response' => $content ?? 'no content'
            ]);
        } catch (\Exception $e) {
            Log::error('LLM category detection error', [
                'query' => $query,
                'error' => $e->getMessage()
            ]);
        }

        return [];
    }

    /**
     * Combine results from all detection methods
     */
    private function combineDetectionResults(array $results, string $query): array
    {
        $combined = [];

        // Method weights - LLM is most accurate
        $methodWeights = [
            'llm' => 0.5,       // Highest weight - most accurate
            'semantic' => 0.3,  // Medium weight
            'keyword' => 0.2,   // Lowest weight - most prone to errors
        ];

        // Normalize and combine scores from all methods
        foreach (['keyword', 'semantic', 'llm'] as $method) {
            if (empty($results[$method])) continue;

            foreach ($results[$method] as $result) {
                $categoryId = $result['category_id'];

                if (!isset($combined[$categoryId])) {
                    $combined[$categoryId] = [
                        'category_id' => $categoryId,
                        'category_name' => $result['category_name'],
                        'scores' => [],
                        'confidences' => [],
                        'methods' => [],
                        'reasoning' => [],
                        'matched_patterns' => [],
                    ];
                }

                $combined[$categoryId]['scores'][] = $result['score'];
                $combined[$categoryId]['confidences'][] = $result['confidence'];
                $combined[$categoryId]['methods'][] = $method;

                if (isset($result['reasoning'])) {
                    $combined[$categoryId]['reasoning'][] = $result['reasoning'];
                }
                if (isset($result['matched_patterns'])) {
                    $combined[$categoryId]['matched_patterns'] = array_merge(
                        $combined[$categoryId]['matched_patterns'],
                        $result['matched_patterns']
                    );
                }
            }
        }

        // Calculate final scores with method weighting
        $finalResults = [];

        foreach ($combined as $categoryId => $data) {
            $weightedScore = 0;
            $totalWeight = 0;

            foreach ($data['methods'] as $index => $method) {
                $weight = $methodWeights[$method];
                $weightedScore += $data['scores'][$index] * $weight;
                $totalWeight += $weight;
            }

            $finalScore = $totalWeight > 0 ? $weightedScore / $totalWeight : 0;
            $finalConfidence = (int)($finalScore * 100);

            // Only include if confidence is above threshold
            if ($finalConfidence >= 30) {
                $finalResults[] = [
                    'category_id' => $categoryId,
                    'category_name' => $data['category_name'],
                    'confidence' => $finalConfidence,
                    'score' => $finalScore,
                    'methods_used' => array_unique($data['methods']),
                    'method_count' => count($data['methods']),
                    'reasoning' => $data['reasoning'] ?? [],
                    'matched_patterns' => $data['matched_patterns'] ?? [],
                ];
            }
        }

        // Sort by confidence
        usort($finalResults, fn($a, $b) => $b['confidence'] <=> $a['confidence']);

        Log::info('Combined category detection results', [
            'query' => $query,
            'total_results' => count($finalResults),
            'results' => $finalResults,
        ]);

        return $finalResults;
    }

    /**
     * Get related categories for medium-confidence matches
     */
    private function getRelatedCategories(int $categoryId): array
    {
        $relations = [
            self::COACH_TYPES['EDUCATION'] => [
                self::COACH_TYPES['EDUCATION'],
                self::COACH_TYPES['CAREER']
            ],
            self::COACH_TYPES['CREATIVE'] => [
                self::COACH_TYPES['CREATIVE'],
                self::COACH_TYPES['PERSONAL']
            ],
            self::COACH_TYPES['HEALTH'] => [
                self::COACH_TYPES['HEALTH'],
                self::COACH_TYPES['LIFESTYLE'],
                self::COACH_TYPES['PERSONAL']
            ],
            self::COACH_TYPES['CAREER'] => [
                self::COACH_TYPES['CAREER'],
                self::COACH_TYPES['FINANCIAL'],
                self::COACH_TYPES['PERSONAL']
            ],
            self::COACH_TYPES['FINANCIAL'] => [
                self::COACH_TYPES['FINANCIAL'],
                self::COACH_TYPES['CAREER']
            ],
            self::COACH_TYPES['PERSONAL'] => [
                self::COACH_TYPES['PERSONAL'],
                self::COACH_TYPES['LIFESTYLE'],
                self::COACH_TYPES['HEALTH']
            ],
            self::COACH_TYPES['SPORTS'] => [
                self::COACH_TYPES['SPORTS'],
                self::COACH_TYPES['HEALTH']
            ],
            self::COACH_TYPES['LIFESTYLE'] => [
                self::COACH_TYPES['LIFESTYLE'],
                self::COACH_TYPES['PERSONAL'],
                self::COACH_TYPES['HEALTH']
            ],
        ];

        return $relations[$categoryId] ?? [$categoryId];
    }

    public function matchCoachesByText(string $text)
    {
        $parsedPreferences = $this->parseTextForPreferences($text);
        $parsedPreferences['initial_goal'] = $text;
        $parsedPreferences['desired_outcome'] = $text;
        return $this->matchCoaches($parsedPreferences);
    }

    private function parseTextForPreferences(string $text): array
    {
        return [
            'initial_goal' => $text,
            'desired_outcome' => $text,
            'language' => 'English',
            'coaching_style' => null,
            'mode' => 'No preference',
            'budget' => 'No preference yet',
            'industry_experience' => 'not_important',
        ];
    }

    /**
     * Score coach with improved logic
     */
    private function scoreCoach($coach, $preferences, $userEmbedding, $categoryResults = [])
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
            $userStyle = null;
        }

        if ($userStyle && isset($this->styleCategoryMap[$userStyle])) {
            $coachTypeId = $coach->userProfessional->coach_type ?? null;

            if ($coachTypeId) {
                $preferredTypes = $this->styleCategoryMap[$userStyle];

                if (in_array($coachTypeId, $preferredTypes, true)) {
                    $styleScore = self::WEIGHTS['coaching_style'];
                }
                elseif ($userStyle === 'C') {
                    $styleScore = self::WEIGHTS['coaching_style'] * 0.6;
                }
                else {
                    $styleScore = self::WEIGHTS['coaching_style'] * 0.3;
                }
            }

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

            if ($styleScore < self::WEIGHTS['coaching_style']) {
                $styleScore += min(6, $boost);
            }
        }

        $scores['coaching_style'] = min(
            self::WEIGHTS['coaching_style'],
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
        $scores['mode'] = $this->calculatePackageModeScore(
            $preferences['mode'] ?? 'No preference',
            $coach->userServicePackages
        );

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
            $level = (int) $coach->userProfessional->experience;
            $userPref = $preferences['industry_experience'] ?? 'not_important';

            if ($userPref === 'yes') {
                $scores['experience'] = $level >= 4
                    ? self::WEIGHTS['experience']
                    : 0;
            } elseif ($userPref === 'no') {
                $scores['experience'] = $level <= 2
                    ? self::WEIGHTS['experience']
                    : self::WEIGHTS['experience'] * 0.3;
            } else {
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

        // Enhanced compatibility check using category results
        $primaryCategory = !empty($categoryResults) ? $categoryResults[0]['category_id'] : null;
        $coachCategory = $coach->userProfessional->coach_type ?? null;

        // Category match validation
        if ($primaryCategory && $coachCategory && $primaryCategory !== $coachCategory) {
            // Check if coach is in related categories for medium confidence matches
            if (!empty($categoryResults) && $categoryResults[0]['confidence'] >= 60) {
                // High confidence - strict match required
                $total = 0;
                Log::info('Coach filtered - strict category mismatch', [
                    'coach_id' => $coach->id,
                    'coach_category' => array_search($coachCategory, self::COACH_TYPES),
                    'required_category' => array_search($primaryCategory, self::COACH_TYPES),
                    'confidence' => $categoryResults[0]['confidence']
                ]);
            } else {
                // Medium confidence - check if in related categories
                $relatedCategories = $this->getRelatedCategories($primaryCategory);
                if (!in_array($coachCategory, $relatedCategories)) {
                    $total = 0;
                    Log::info('Coach filtered - not in related categories', [
                        'coach_id' => $coach->id,
                        'coach_category' => array_search($coachCategory, self::COACH_TYPES),
                        'allowed_categories' => array_map(
                            fn($id) => array_search($id, self::COACH_TYPES),
                            $relatedCategories
                        )
                    ]);
                }
            }
        }

        // Basic compatibility check
        $hasBasicCompatibility =
            $scores['topics'] >= 5 ||
            $scores['semantic'] >= 10 ||
            $scores['language'] >= 6;

        if (!$hasBasicCompatibility && $total > 0) {
            $total = 0;
            Log::info('Coach filtered - no basic compatibility', [
                'coach_id' => $coach->id,
                'topic_score' => $scores['topics'],
                'semantic_score' => $scores['semantic'],
                'language_score' => $scores['language']
            ]);
        }

        $coach->score_breakdown = $scores;
        $coach->match_score = round($total, 2);
        $coach->match_percentage = round($total);
        $coach->match_reason = $this->generateMatchExplanation($coach, $preferences, $scores);
        $coach->min_price = $coach->userServicePackages->min('price') ?? PHP_INT_MAX;

        // Add category info to response
        if (!empty($categoryResults)) {
            $coach->detected_category = $categoryResults[0]['category_name'];
            $coach->category_confidence = $categoryResults[0]['confidence'];
        }

        return $coach;
    }

    /* =========================
     * HELPER METHODS
     * ========================= */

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
            $score = $this->calculateModeScore(
                $userMode,
                $package->delivery_mode
            );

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

    private function calculateTopicsScore($userGoals, $coachTopics)
    {
        if (empty($coachTopics)) {
            return 0;
        }

        $userGoalsLower = strtolower($userGoals);
        $score = 0;

        $userTokens = array_filter(explode(' ', preg_replace('/[^\w\s]/', ' ', $userGoalsLower)));

        foreach ($coachTopics as $topic) {
            $topicLower = strtolower(trim($topic));

            if (strpos($userGoalsLower, $topicLower) !== false) {
                $score += 3;
            }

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
        $price = $packages->where('package_status', 1)
            ->whereNotNull('price')
            ->min(fn ($p) => (float) $p->price);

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
            'detected_category' => $coach->detected_category ?? null,
            'category_confidence' => $coach->category_confidence ?? null,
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

    private function formatDeliveryMode($mode)
    {
        $modeMap = [
            1 => 'Online',
            2 => 'In-person',
            3 => 'Hybrid (Online & In-person)'
        ];
        return $modeMap[$mode] ?? 'Online';
    }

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

        foreach ($a as $i => $v) {
            $dot += $v * ($b[$i] ?? 0);
            $magA += $v * $v;
            $magB += ($b[$i] ?? 0) ** 2;
        }

        return ($magA && $magB)
            ? $dot / (sqrt($magA) * sqrt($magB))
            : 0;
    }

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