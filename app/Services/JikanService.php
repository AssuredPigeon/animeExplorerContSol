<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class JikanService
{
    protected string $baseUrl = 'https://api.jikan.moe/v4';

    // ── Helper: Debugbar measure (no-op when Debugbar is disabled/not present) ──

    private function dbStart(string $key, string $label): void
    {
        if (class_exists(\Debugbar::class) && app()->bound('debugbar')) {
            \Debugbar::startMeasure($key, $label);
        }
    }

    private function dbStop(string $key): void
    {
        if (class_exists(\Debugbar::class) && app()->bound('debugbar')) {
            try {
                \Debugbar::stopMeasure($key);
            } catch (\Exception) {
                // silently ignore if measure was never started
            }
        }
    }

    /**
     * Get the top anime list.
     */
    public function getTopAnime(int $page = 1, int $limit = 24): array
    {
        return $this->fetchWithCache(
            cacheKey: "top_anime_page_{$page}_limit_{$limit}",
            ttl: now()->addMinutes(30),
            measurePrefix: 'top_anime',
            totalLabel: "getTopAnime(page={$page}) — total",
            httpLabel: 'Jikan HTTP — /top/anime (cache MISS)',
            endpoint: "{$this->baseUrl}/top/anime",
            query: [
                'page' => $page,
                'limit' => $limit,
            ],
            fallback: ['data' => [], 'pagination' => [], 'error' => true],
            logContext: 'getTopAnime',
        );
    }

    /**
     * Search anime by query string.
     */
    public function searchAnime(string $query, int $page = 1, int $limit = 20): array
    {
        return $this->fetchWithCache(
            cacheKey: 'search_anime_'.md5($query)."_page_{$page}_limit_{$limit}",
            ttl: now()->addMinutes(15),
            measurePrefix: 'search_anime',
            totalLabel: "searchAnime('{$query}') — total",
            httpLabel: "Jikan HTTP — /anime?q={$query} (cache MISS)",
            endpoint: "{$this->baseUrl}/anime",
            query: [
                'q' => $query,
                'page' => $page,
                'limit' => $limit,
                'sfw' => true,
            ],
            fallback: ['data' => [], 'pagination' => [], 'error' => true],
            logContext: 'searchAnime',
        );
    }

    /**
     * Get anime details by MAL ID (synopsis auto-translated to Spanish).
     */
    public function getAnimeById(int $id): array
    {
        $result = $this->fetchWithCache(
            cacheKey: "anime_detail_{$id}",
            ttl: now()->addHours(6),
            measurePrefix: 'anime_detail',
            totalLabel: "getAnimeById({$id}) — total",
            httpLabel: "Jikan HTTP — /anime/{$id} (cache MISS)",
            endpoint: "{$this->baseUrl}/anime/{$id}",
            query: [],
            fallback: ['data' => null, 'error' => true],
            logContext: "getAnimeById {$id}",
        );

        // Translate synopsis to Spanish (cached separately for 30 days)
        if (! empty($result['data']['synopsis'])) {
            $result['data']['synopsis'] = $this->translateToSpanish($result['data']['synopsis']);
        }

        return $result;
    }

    /**
     * Fetch a Jikan endpoint with caching only on successful responses and guaranteed Debugbar cleanup.
     */
    private function fetchWithCache(
        string $cacheKey,
        \DateTimeInterface $ttl,
        string $measurePrefix,
        string $totalLabel,
        string $httpLabel,
        string $endpoint,
        array $query,
        array $fallback,
        string $logContext,
    ): array {
        $totalMeasure = "{$measurePrefix}_total";
        $httpMeasure = "{$measurePrefix}_http";

        $this->dbStart($totalMeasure, $totalLabel);

        try {
            $cached = Cache::get($cacheKey);
            if ($cached !== null) {
                return $cached;
            }

            $this->dbStart($httpMeasure, $httpLabel);

            try {
                $response = Http::timeout(10)->get($endpoint, $query);

                if ($response->successful()) {
                    $payload = $response->json();

                    if (is_array($payload)) {
                        Cache::put($cacheKey, $payload, $ttl);

                        return $payload;
                    }

                    Log::error("Jikan API error ({$logContext}): Invalid JSON response");

                    return $fallback;
                }

                Log::error("Jikan API error ({$logContext}): HTTP ".$response->status());

                return $fallback;
            } catch (\Throwable $e) {
                Log::error("Jikan API error ({$logContext}): ".$e->getMessage());

                return $fallback;
            } finally {
                $this->dbStop($httpMeasure);
            }
        } finally {
            $this->dbStop($totalMeasure);
        }
    }

    /**
     * Translate text to Spanish using MyMemory free API (no key required).
     * Splits long texts into chunks to respect the 500-char limit per request.
     */
    protected function translateToSpanish(string $text): string
    {
        if (empty(trim($text))) {
            return $text;
        }

        $cacheKey = 'synopsis_es_'.md5($text);
        $cached = Cache::get($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $sentences = preg_split('/(?<=[.!?])\s+/', $text);
        $chunks = [];
        $current = '';

        foreach ($sentences as $sentence) {
            if (strlen($current) + strlen($sentence) + 1 > 490) {
                if ($current !== '') {
                    $chunks[] = trim($current);
                }
                $current = $sentence;
            } else {
                $current .= ($current ? ' ' : '').$sentence;
            }
        }
        if ($current !== '') {
            $chunks[] = trim($current);
        }

        $translated = [];
        $allSucceeded = true;
        $lastIndex = count($chunks) - 1;

        foreach ($chunks as $index => $chunk) {
            try {
                $response = Http::timeout(8)
                    ->get('https://api.mymemory.translated.net/get', [
                        'q' => $chunk,
                        'langpair' => 'en|es',
                    ]);

                $data = $response->json();
                $status = $data['responseStatus'] ?? 0;

                if ($response->successful() && (int) $status === 200 && ! empty($data['responseData']['translatedText'])) {
                    $translated[] = $data['responseData']['translatedText'];
                } else {
                    $allSucceeded = false;
                    $translated[] = $chunk;
                }
            } catch (\Throwable $e) {
                $allSucceeded = false;
                Log::warning('Translation error: '.$e->getMessage());
                $translated[] = $chunk;
            }

            if ($index < $lastIndex) {
                usleep(300000);
            }
        }

        $resultText = implode(' ', $translated);

        if ($allSucceeded) {
            Cache::put($cacheKey, $resultText, now()->addDays(30));
        }

        return $resultText;
    }
}
