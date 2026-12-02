<?php

namespace App\Http\Controllers;

use App\Models\Movie;
use App\Models\Series;
use App\Support\CatalogListResponseMapper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    public function __construct(
        private readonly CatalogListResponseMapper $catalogListResponseMapper,
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $query = trim((string) $request->string('q'));
        $type = strtolower(trim((string) $request->string('type', 'all')));
        $limit = min(max((int) $request->integer('limit', 12), 1), 24);

        if ($query === '' || ! $this->isSearchableQuery($query)) {
            return response()->json([
                'success' => true,
                'data' => [
                    'movies' => [],
                    'series' => [],
                    'movies_total' => 0,
                    'series_total' => 0,
                ],
            ]);
        }

        $movies = [];
        $series = [];
        $moviesTotal = 0;
        $seriesTotal = 0;

        if ($type === 'all' || $type === 'movie') {
            $movieRows = $this->searchMovies($query, $limit);
            $movieIds = array_map(static fn (array $row): int => (int) $row['id'], $movieRows);
            $genreMap = $this->catalogListResponseMapper->movieGenreMap($movieIds);
            $movies = array_map(
                fn (array $row) => $this->catalogListResponseMapper->carouselMovieItem($row, $genreMap),
                $movieRows,
            );
            $moviesTotal = count($movies);
        }

        if ($type === 'all' || $type === 'series') {
            $seriesRows = $this->searchSeries($query, $limit);
            $seriesIds = array_map(static fn (array $row): int => (int) $row['id'], $seriesRows);
            $genreMap = $this->catalogListResponseMapper->seriesGenreMap($seriesIds);
            $series = array_map(
                fn (array $row) => $this->catalogListResponseMapper->carouselSeriesItem($row, $genreMap),
                $seriesRows,
            );
            $seriesTotal = count($series);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'movies' => $movies,
                'series' => $series,
                'movies_total' => $moviesTotal,
                'series_total' => $seriesTotal,
            ],
        ]);
    }

    private function isSearchableQuery(string $query): bool
    {
        if (preg_match('/^\d+$/', $query) === 1) {
            return true;
        }

        return mb_strlen($query) >= 2;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function searchMovies(string $query, int $limit): array
    {
        $like = '%'.$query.'%';
        $prefix = $query.'%';

        $builder = Movie::query()
            ->where('publish_status', 'published')
            ->where(function (Builder $outer) use ($like): void {
                $outer
                    ->where('title', 'like', $like)
                    ->orWhere('original_title', 'like', $like);
            });

        $this->applySearchVisibility($builder);

        return $builder
            ->orderByRaw(
                'CASE WHEN title LIKE ? THEN 0 WHEN original_title LIKE ? THEN 1 ELSE 2 END',
                [$prefix, $prefix],
            )
            ->orderByDesc('filter_popularity')
            ->orderByDesc('id')
            ->limit($limit)
            ->get($this->movieSelectColumns())
            ->map(fn (Movie $movie): array => $this->movieToRow($movie))
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function searchSeries(string $query, int $limit): array
    {
        $like = '%'.$query.'%';
        $prefix = $query.'%';

        $builder = Series::query()
            ->where('publish_status', 'published')
            ->where(function (Builder $outer) use ($like): void {
                $outer
                    ->where('title', 'like', $like)
                    ->orWhere('original_title', 'like', $like);
            });

        $this->applySearchVisibility($builder);

        return $builder
            ->orderByRaw(
                'CASE WHEN title LIKE ? THEN 0 WHEN original_title LIKE ? THEN 1 ELSE 2 END',
                [$prefix, $prefix],
            )
            ->orderByDesc('filter_popularity')
            ->orderByDesc('id')
            ->limit($limit)
            ->get($this->seriesSelectColumns())
            ->map(fn (Series $series): array => $this->seriesToRow($series))
            ->all();
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $builder
     */
    private function applySearchVisibility(Builder $builder): void
    {
        $builder->whereRaw(
            "COALESCE(catalog_visibility, 'catalog_search') IN ('catalog_search', 'search')"
        );
    }

    /**
     * @return list<string>
     */
    private function movieSelectColumns(): array
    {
        return [
            'id',
            'title',
            'slug',
            'synopsis',
            'release_year',
            'poster_path',
            'has_subtitle',
            'has_dubbed_audio',
            'filter_rating',
            'filter_popularity',
            'published_at',
            'created_at',
            'updated_at',
            'catalog_visibility',
            'metadata',
        ];
    }

    /**
     * @return list<string>
     */
    private function seriesSelectColumns(): array
    {
        return [
            'id',
            'title',
            'slug',
            'original_title',
            'synopsis',
            'release_year',
            'poster_url',
            'backdrop_url',
            'has_subtitle',
            'has_dubbed',
            'filter_rating',
            'filter_popularity',
            'published_at',
            'created_at',
            'updated_at',
            'catalog_visibility',
            'metadata',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function movieToRow(Movie $movie): array
    {
        return [
            'id' => $movie->id,
            'title' => $movie->title,
            'slug' => $movie->slug,
            'synopsis' => $movie->synopsis,
            'release_year' => $movie->release_year,
            'poster_path' => $movie->poster_path,
            'has_subtitle' => $movie->has_subtitle,
            'has_dubbed_audio' => $movie->has_dubbed_audio,
            'filter_rating' => $movie->filter_rating,
            'published_at' => $movie->published_at,
            'created_at' => $movie->created_at,
            'updated_at' => $movie->updated_at,
            'catalog_visibility' => (string) ($movie->catalog_visibility ?? 'catalog_search'),
            'metadata' => $movie->metadata,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function seriesToRow(Series $series): array
    {
        return [
            'id' => $series->id,
            'title' => $series->title,
            'slug' => $series->slug,
            'original_title' => $series->original_title,
            'synopsis' => $series->synopsis,
            'release_year' => $series->release_year,
            'poster_url' => $series->poster_url,
            'backdrop_url' => $series->backdrop_url,
            'has_subtitle' => $series->has_subtitle,
            'has_dubbed' => $series->has_dubbed,
            'filter_rating' => $series->filter_rating,
            'published_at' => $series->published_at,
            'created_at' => $series->created_at,
            'updated_at' => $series->updated_at,
            'catalog_visibility' => (string) ($series->catalog_visibility ?? 'catalog_search'),
            'metadata' => $series->metadata,
        ];
    }
}
