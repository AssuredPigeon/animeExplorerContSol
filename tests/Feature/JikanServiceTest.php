<?php

namespace Tests\Feature;

use App\Services\JikanService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Integration tests for JikanService using Http::fake() and Http::preventStrayRequests().
 */
class JikanServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
    }

    #[Test]
    public function get_top_anime_returns_data_on_success(): void
    {
        Http::fake([
            'api.jikan.moe/v4/top/anime*' => Http::response([
                'data' => [[
                    'mal_id' => 5114,
                    'title' => 'Fullmetal Alchemist: Brotherhood',
                    'score' => 9.11,
                    'rank' => 1,
                    'type' => 'TV',
                    'images' => ['jpg' => ['image_url' => 'https://example.com/fma.jpg']],
                ]],
                'pagination' => ['has_next_page' => true, 'last_visible_page' => 5],
            ], 200),
        ]);

        $result = (new JikanService)->getTopAnime(1, 24);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('data', $result);
        $this->assertArrayHasKey('pagination', $result);
        $this->assertArrayNotHasKey('error', $result);
        $this->assertCount(1, $result['data']);
        $this->assertEquals('Fullmetal Alchemist: Brotherhood', $result['data'][0]['title']);
        $this->assertEquals(9.11, $result['data'][0]['score']);
        $this->assertEquals(1, $result['data'][0]['rank']);
    }

    #[Test]
    public function get_top_anime_returns_empty_with_error_flag_on_api_failure(): void
    {
        Http::fake(['api.jikan.moe/v4/top/anime*' => Http::response([], 500)]);

        $result = (new JikanService)->getTopAnime(1, 24);

        $this->assertIsArray($result);
        $this->assertEmpty($result['data']);
        $this->assertEmpty($result['pagination']);
        $this->assertTrue($result['error'] ?? false);
    }

    #[Test]
    public function get_top_anime_handles_connection_exception(): void
    {
        Http::fake([
            'api.jikan.moe/v4/top/anime*' => fn () => throw new ConnectionException('Connection timed out'),
        ]);

        $result = (new JikanService)->getTopAnime(1, 24);

        $this->assertIsArray($result);
        $this->assertEmpty($result['data']);
        $this->assertTrue($result['error'] ?? false);
    }

    #[Test]
    public function search_anime_sends_expected_query_parameters_and_returns_results(): void
    {
        Http::fake([
            'api.jikan.moe/v4/anime*' => Http::response([
                'data' => [
                    ['mal_id' => 20,   'title' => 'Naruto',            'score' => 8.0,  'type' => 'TV', 'images' => ['jpg' => ['image_url' => 'https://example.com/n.jpg']]],
                    ['mal_id' => 1735, 'title' => 'Naruto: Shippuuden', 'score' => 8.26, 'type' => 'TV', 'images' => ['jpg' => ['image_url' => 'https://example.com/n2.jpg']]],
                ],
                'pagination' => ['has_next_page' => false, 'last_visible_page' => 1],
            ], 200),
        ]);

        $result = (new JikanService)->searchAnime('naruto', 2, 15);

        $this->assertIsArray($result);
        $this->assertCount(2, $result['data']);
        $this->assertEquals('Naruto', $result['data'][0]['title']);
        $this->assertEquals(20, $result['data'][0]['mal_id']);

        Http::assertSent(function (Request $request) {
            return str_starts_with($request->url(), 'https://api.jikan.moe/v4/anime')
                && $request['q'] === 'naruto'
                && (int) $request['page'] === 2
                && (int) $request['limit'] === 15
                && (bool) $request['sfw'] === true;
        });
    }

    #[Test]
    public function search_anime_distinguishes_legitimate_empty_results_from_failures(): void
    {
        Http::fake([
            'api.jikan.moe/v4/anime*' => Http::response([
                'data' => [],
                'pagination' => ['has_next_page' => false, 'last_visible_page' => 1],
            ], 200),
        ]);

        $result = (new JikanService)->searchAnime('nonexistentanime12345', 1, 20);

        $this->assertIsArray($result);
        $this->assertEmpty($result['data']);
        $this->assertArrayNotHasKey('error', $result);
    }

    #[Test]
    public function search_anime_returns_empty_with_error_flag_on_rate_limit(): void
    {
        Http::fake(['api.jikan.moe/v4/anime*' => Http::response(['message' => 'Too Many Requests'], 429)]);

        $result = (new JikanService)->searchAnime('naruto', 1, 20);

        $this->assertIsArray($result);
        $this->assertEmpty($result['data']);
        $this->assertTrue($result['error'] ?? false);
    }

    #[Test]
    public function search_anime_cache_key_differentiates_page_and_limit(): void
    {
        Http::fake([
            'api.jikan.moe/v4/anime*' => Http::response([
                'data' => [['mal_id' => 20, 'title' => 'Naruto']],
                'pagination' => [],
            ], 200),
        ]);

        $service = new JikanService;
        $service->searchAnime('naruto', 1, 20);
        $service->searchAnime('naruto', 1, 20); // cache hit
        $service->searchAnime('naruto', 2, 20); // different page -> cache miss
        $service->searchAnime('naruto', 1, 10); // different limit -> cache miss

        Http::assertSentCount(3);
    }

    #[Test]
    public function failed_api_request_does_not_poison_cache(): void
    {
        Http::fakeSequence('api.jikan.moe/v4/top/anime*')
            ->push([], 500)
            ->push([
                'data' => [['mal_id' => 1, 'title' => 'Cowboy Bebop']],
                'pagination' => ['has_next_page' => false, 'last_visible_page' => 1],
            ], 200);

        $service = new JikanService;

        $failed = $service->getTopAnime(1, 24);
        $this->assertTrue($failed['error'] ?? false);
        $this->assertEmpty($failed['data']);

        $recovered = $service->getTopAnime(1, 24);
        $this->assertArrayNotHasKey('error', $recovered);
        $this->assertCount(1, $recovered['data']);
        $this->assertEquals('Cowboy Bebop', $recovered['data'][0]['title']);

        Http::assertSentCount(2);
    }

    #[Test]
    public function get_anime_by_id_returns_detail_and_translates_synopsis_on_success(): void
    {
        Http::fake([
            'api.jikan.moe/v4/anime/5114*' => Http::response([
                'data' => [
                    'mal_id' => 5114,
                    'title' => 'Fullmetal Alchemist: Brotherhood',
                    'synopsis' => 'Two brothers search for the philosopher stone.',
                    'score' => 9.11,
                    'type' => 'TV',
                    'episodes' => 64,
                    'status' => 'Finished Airing',
                    'images' => ['jpg' => ['image_url' => 'https://example.com/fma.jpg']],
                    'genres' => [['name' => 'Action'], ['name' => 'Adventure']],
                ],
            ], 200),
            'api.mymemory.translated.net/*' => Http::response([
                'responseStatus' => 200,
                'responseData' => ['translatedText' => 'Dos hermanos buscan la piedra filosofal.'],
            ], 200),
        ]);

        $result = (new JikanService)->getAnimeById(5114);

        $this->assertIsArray($result);
        $this->assertNotNull($result['data']);
        $this->assertEquals(5114, $result['data']['mal_id']);
        $this->assertEquals('Fullmetal Alchemist: Brotherhood', $result['data']['title']);
        $this->assertEquals('Dos hermanos buscan la piedra filosofal.', $result['data']['synopsis']);
        $this->assertEquals(64, $result['data']['episodes']);
        $this->assertContains('Action', array_column($result['data']['genres'], 'name'));
    }

    #[Test]
    public function get_anime_by_id_returns_null_on_not_found_and_does_not_cache_error(): void
    {
        Http::fakeSequence('api.jikan.moe/v4/anime/999999*')
            ->push(['error' => 'Not Found'], 404)
            ->push(['data' => ['mal_id' => 999999, 'title' => 'Recovered Title']], 200);

        $service = new JikanService;
        $first = $service->getAnimeById(999999);

        $this->assertIsArray($first);
        $this->assertNull($first['data']);
        $this->assertTrue($first['error'] ?? false);

        $second = $service->getAnimeById(999999);
        $this->assertEquals('Recovered Title', $second['data']['title']);
    }

    #[Test]
    public function translation_preserves_original_synopsis_when_mymemory_fails_and_does_not_cache_failure(): void
    {
        $originalSynopsis = 'A young ninja seeks recognition from his peers.';

        Http::fake([
            'api.jikan.moe/v4/anime/20*' => Http::response([
                'data' => [
                    'mal_id' => 20,
                    'title' => 'Naruto',
                    'synopsis' => $originalSynopsis,
                ],
            ], 200),
            'api.mymemory.translated.net/*' => Http::sequence()
                ->push([], 500)
                ->push([
                    'responseStatus' => 200,
                    'responseData' => ['translatedText' => 'Un joven ninja busca el reconocimiento de sus compañeros.'],
                ], 200),
        ]);

        $service = new JikanService;

        $first = $service->getAnimeById(20);
        $this->assertEquals($originalSynopsis, $first['data']['synopsis']);

        // Second call uses cached anime detail from Jikan, but retries MyMemory since translation failed
        $second = $service->getAnimeById(20);
        $this->assertEquals('Un joven ninja busca el reconocimiento de sus compañeros.', $second['data']['synopsis']);
    }

    #[Test]
    public function translation_reuses_cached_spanish_synopsis(): void
    {
        $sharedSynopsis = 'Original story synopsis.';

        Http::fake([
            'api.jikan.moe/v4/anime/101*' => Http::response([
                'data' => ['mal_id' => 101, 'title' => 'Anime One', 'synopsis' => $sharedSynopsis],
            ], 200),
            'api.jikan.moe/v4/anime/102*' => Http::response([
                'data' => ['mal_id' => 102, 'title' => 'Anime Two', 'synopsis' => $sharedSynopsis],
            ], 200),
            'api.mymemory.translated.net/*' => Http::response([
                'responseStatus' => 200,
                'responseData' => ['translatedText' => 'Sinopsis de historia original.'],
            ], 200),
        ]);

        $service = new JikanService;
        $first = $service->getAnimeById(101);
        $second = $service->getAnimeById(102);

        $this->assertEquals('Sinopsis de historia original.', $first['data']['synopsis']);
        $this->assertEquals('Sinopsis de historia original.', $second['data']['synopsis']);

        Http::assertSentCount(3); // 2 Jikan requests + 1 MyMemory request
    }

    #[Test]
    public function translation_splits_single_long_sentence_within_490_bytes(): void
    {
        // Build a single sentence with no internal punctuation exceeding 490 bytes
        $longSentence = implode(' ', array_fill(0, 80, 'adventure'));
        $this->assertGreaterThan(490, strlen($longSentence));

        Http::fake([
            'api.jikan.moe/v4/anime/777*' => Http::response([
                'data' => [
                    'mal_id' => 777,
                    'title' => 'Long Synopsis Anime',
                    'synopsis' => $longSentence,
                ],
            ], 200),
            'api.mymemory.translated.net/*' => function (Request $request) {
                $chunk = (string) ($request['q'] ?? '');
                $this->assertLessThanOrEqual(490, strlen($chunk));

                return Http::response([
                    'responseStatus' => 200,
                    'responseData' => ['translatedText' => '[ES] '.$chunk],
                ], 200);
            },
        ]);

        $result = (new JikanService)->getAnimeById(777);

        $this->assertStringContainsString('[ES] adventure', $result['data']['synopsis']);
        Http::assertSentCount(3); // 1 Jikan request + 2 MyMemory chunks
    }

    #[Test]
    public function get_top_anime_is_cached_and_api_called_only_once(): void
    {
        Http::fake([
            'api.jikan.moe/v4/top/anime*' => Http::response([
                'data' => [['mal_id' => 1, 'title' => 'Cowboy Bebop']],
                'pagination' => [],
            ], 200),
        ]);

        $service = new JikanService;
        $first = $service->getTopAnime(1, 24);
        $second = $service->getTopAnime(1, 24);

        $this->assertEquals($first, $second);
        Http::assertSentCount(1);
    }
}
