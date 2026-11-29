<?php

namespace App\Services\Cinema;

use App\Http\Controllers\PublicMovieController;
use App\Http\Controllers\PublicSeriesController;
use App\Support\CatalogListResponseMapper;
use Illuminate\Http\Request;

class HomeCriticalAssemblyService
{
    /** Minimum items for homepage horizontal rails (~15 fills the track). */
    private const RAIL_PER_PAGE = 15;
    private const EDITORIAL_MAX = 7;
    /** Newest pools merged client-side into the first home rail (cap 24). */
    private const SITE_FRESH_POOL = 15;
    /**
     * Full-DTO newest uploads for HomeHero fill (after editorial featured).
     * Slightly larger than slide cap so backdrop-less rows can be skipped.
     */
    private const HERO_FRESH_POOL = 12;

    public function __construct(
        private readonly CatalogCarouselService $catalogCarouselService,
        private readonly CatalogListResponseMapper $catalogListResponseMapper,
    ) {
    }

    /**
     * Above-the-fold home bootstrap only.
     * filter_options (~28KB) load in deferred genre rails — MovieLand-style split.
     *
     * Hero = editorial featured (admin) + newest uploads fill — no hybrid/popular pools.
     *
     * @return array<string, mixed>
     */
    public function assemble(): array
    {
        return [
            'editorial_featured_movies' => $this->movies(['sort' => 'featured', 'page' => 1, 'per_page' => self::EDITORIAL_MAX]),
            'editorial_featured_series' => $this->series(['sort' => 'featured', 'page' => 1, 'per_page' => self::EDITORIAL_MAX]),
            'hero_fresh_movies' => $this->heroFreshMovies(),
            'hero_fresh_series' => $this->heroFreshSeries(),
            'trending_movies' => $this->movies(['sort' => 'trending', 'carousel' => '1', 'page' => 1, 'per_page' => self::RAIL_PER_PAGE]),
            'trending_series' => $this->series(['sort' => 'trending', 'carousel' => '1', 'page' => 1, 'per_page' => self::RAIL_PER_PAGE]),
            'trending_fallback_movies' => $this->movies(['sort' => 'popular', 'carousel' => '1', 'page' => 1, 'per_page' => self::RAIL_PER_PAGE]),
            'trending_fallback_series' => $this->series(['sort' => 'popular', 'carousel' => '1', 'page' => 1, 'per_page' => self::RAIL_PER_PAGE]),
            'popular_movies' => $this->movies(['sort' => 'popular', 'carousel' => '1', 'page' => 1, 'per_page' => self::RAIL_PER_PAGE]),
            'site_fresh_movies' => $this->movies(['sort' => 'created', 'carousel' => '1', 'page' => 1, 'per_page' => self::SITE_FRESH_POOL]),
            'site_fresh_series' => $this->series(['sort' => 'episode_arrived', 'carousel' => '1', 'page' => 1, 'per_page' => self::SITE_FRESH_POOL]),
        ];
    }

    /**
     * Newest movie uploads as full list DTOs (backdrop + visibility) for HomeHero.
     * Uses the same Eloquent created_at path as carousel — SP does not rank by create.
     *
     * @return array<string, mixed>
     */
    private function heroFreshMovies(): array
    {
        $request = Request::create('/api/movies', 'GET', [
            'sort' => 'created',
            'carousel' => '1',
            'page' => 1,
            'per_page' => self::HERO_FRESH_POOL,
        ]);

        $result = $this->catalogCarouselService->fetchMovies($request, self::HERO_FRESH_POOL);
        $rows = array_slice($result['rows'], 0, self::HERO_FRESH_POOL);
        $movieIds = array_map(fn (array $row) => (int) $row['id'], $rows);
        $genreMap = $this->catalogListResponseMapper->movieGenreMap($movieIds);

        return [
            'items' => array_map(
                fn (array $row) => $this->catalogListResponseMapper->publicMovieListItem($row, $genreMap),
                $rows,
            ),
            'meta' => [
                'total' => $result['total'],
                'per_page' => self::HERO_FRESH_POOL,
                'current_page' => 1,
                'last_page' => max(1, (int) ceil($result['total'] / self::HERO_FRESH_POOL)),
            ],
            'error' => '',
        ];
    }

    /**
     * Newest series episode arrivals as full list DTOs for HomeHero.
     *
     * @return array<string, mixed>
     */
    private function heroFreshSeries(): array
    {
        $request = Request::create('/api/series', 'GET', [
            'sort' => 'episode_arrived',
            'carousel' => '1',
            'page' => 1,
            'per_page' => self::HERO_FRESH_POOL,
        ]);

        $result = $this->catalogCarouselService->fetchSeries($request, self::HERO_FRESH_POOL);
        $rows = array_slice($result['rows'], 0, self::HERO_FRESH_POOL);
        $seriesIds = array_map(fn (array $row) => (int) $row['id'], $rows);
        $genreMap = $this->catalogListResponseMapper->seriesGenreMap($seriesIds);

        return [
            'items' => array_map(
                fn (array $row) => $this->catalogListResponseMapper->publicSeriesListItem($row, $genreMap),
                $rows,
            ),
            'meta' => [
                'total' => $result['total'],
                'per_page' => self::HERO_FRESH_POOL,
                'current_page' => 1,
                'last_page' => max(1, (int) ceil($result['total'] / self::HERO_FRESH_POOL)),
            ],
            'error' => '',
        ];
    }

    /**
     * @param  array<string, scalar|null>  $query
     * @return array<string, mixed>
     */
    private function movies(array $query): array
    {
        $request = Request::create('/api/movies', 'GET', $query);
        $response = app(PublicMovieController::class)->index($request);
        $payload = (array) $response->getData(true);

        if (isset($payload['meta'])) {
            return [
                'items' => $payload['data'] ?? [],
                'meta' => $payload['meta'] ?? [],
                'error' => '',
            ];
        }

        $data = (array) ($payload['data'] ?? []);

        return [
            'items' => $data['movies'] ?? [],
            'meta' => $data['pagination'] ?? [],
            'error' => '',
        ];
    }

    /**
     * @param  array<string, scalar|null>  $query
     * @return array<string, mixed>
     */
    private function series(array $query): array
    {
        $request = Request::create('/api/series', 'GET', $query);
        $response = app(PublicSeriesController::class)->index($request);
        $payload = (array) $response->getData(true);

        if (isset($payload['meta'])) {
            return [
                'items' => $payload['data'] ?? [],
                'meta' => $payload['meta'] ?? [],
                'error' => '',
            ];
        }

        $data = (array) ($payload['data'] ?? []);

        return [
            'items' => $data['series'] ?? [],
            'meta' => $data['pagination'] ?? [],
            'error' => '',
        ];
    }
}
