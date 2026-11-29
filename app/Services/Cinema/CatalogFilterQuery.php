<?php

namespace App\Services\Cinema;

use App\Models\Genre;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class CatalogFilterQuery
{
    public function __construct(
        private readonly CountryCatalogService $countryCatalogService,
        private readonly GenreCatalogService $genreCatalogService,
        private readonly CatalogRankingService $catalogRankingService,
    ) {}

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    public function apply(
        Builder $query,
        Request $request,
        string $table = 'movies',
        bool $respectPublicVisibility = true,
    ): Builder
    {
        if ($respectPublicVisibility) {
            $this->applyPublicCatalogVisibility($query, $request, $table);
        }

        $search = trim((string) $request->string('search'));
        if ($search !== '') {
            $term = '%'.$search.'%';
            $query->where(function (Builder $builder) use ($term, $table): void {
                $builder
                    ->where('title', 'like', $term)
                    ->orWhere('original_title', 'like', $term)
                    ->orWhere('synopsis', 'like', $term)
                    ->orWhere('slug', 'like', $term);

                if ($this->hasColumn($table, 'network')) {
                    $builder->orWhere('network', 'like', $term);
                }
            });
        }

        $genreFilters = array_values(array_unique(array_merge(
            $this->parseArrayParam($request, 'genre_ids'),
            $this->parseArrayParam($request, 'genres'),
        )));
        if ($genreFilters !== []) {
            $this->applyGenreFilter($query, $genreFilters);
        }

        $country = strtoupper(trim((string) $request->string('country')));
        $countries = array_merge(
            $this->parseArrayParam($request, 'countries'),
            $this->parseArrayParam($request, 'country_ids'),
        );
        if ($country !== '') {
            $countries[] = $country;
        }
        $countries = array_values(array_unique(array_map(
            fn (string $iso) => strtoupper($iso),
            array_filter($countries),
        )));

        if ($countries !== []) {
            $this->applyCountryFilter($query, $countries, $table);
        }

        $language = strtolower(trim((string) $request->string('language')));
        if ($language !== '' && $this->hasColumn($table, 'original_language')) {
            $query->where('original_language', $language);
        }

        $languages = array_merge(
            $this->parseArrayParam($request, 'languages'),
            $this->parseArrayParam($request, 'language_ids'),
        );
        if ($languages !== [] && $this->hasColumn($table, 'original_language')) {
            $query->whereIn('original_language', array_map('strtolower', $languages));
        }

        $year = $request->integer('year');
        if ($year > 0) {
            $query->where('release_year', $year);
        }

        $yearFrom = $request->integer('year_from');
        if ($yearFrom > 0) {
            $query->where('release_year', '>=', $yearFrom);
        }

        $yearTo = $request->integer('year_to');
        if ($yearTo > 0) {
            $query->where('release_year', '<=', $yearTo);
        }

        $ageRating = trim((string) $request->string('age_rating'));
        if ($ageRating !== '') {
            $aliases = $this->ageRatingFilterAliases($ageRating);
            $column = $this->hasColumn($table, 'content_rating') ? 'content_rating' : 'age_rating';
            $query->whereIn($column, $aliases);
        }

        $minRating = $request->input('min_rating');
        if ($minRating !== null && $minRating !== '') {
            $this->applyMinRatingFilter($query, (float) $minRating, $table);
        }

        $sort = strtolower(trim((string) $request->string('sort')));
        $adminListDefault = ! $respectPublicVisibility;
        if (! $adminListDefault) {
            $sort = $this->normalizePublicSort($sort, $table);
        }
        if ($sort === 'featured' && $this->hasColumn($table, 'is_featured')) {
            $query->where($table.'.is_featured', true);
        }

        return $this->applySort($query, $sort, $table, $adminListDefault);
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @param  array<int, string>  $slugs
     */
    /**
     * @param  array<int, string>  $filters  Genre database ids and/or slugs
     */
    private function applyGenreFilter(Builder $query, array $filters): void
    {
        $numericIds = collect($filters)
            ->filter(fn (string $value) => ctype_digit($value))
            ->map(fn (string $value) => (int) $value)
            ->values()
            ->all();

        $slugs = collect($filters)
            ->reject(fn (string $value) => ctype_digit($value))
            ->values()
            ->all();

        $matched = Genre::query()
            ->where(function (Builder $builder) use ($numericIds, $slugs): void {
                if ($numericIds !== []) {
                    $builder->whereIn('id', $numericIds);
                }
                if ($slugs !== []) {
                    $numericIds === []
                        ? $builder->whereIn('slug', $slugs)
                        : $builder->orWhereIn('slug', $slugs);
                }
            })
            ->get(['id', 'tmdb_id']);

        $genreIds = $matched->pluck('id')->unique()->values()->all();
        $tmdbIds = $matched->pluck('tmdb_id')->filter()->unique()->values()->all();

        if ($tmdbIds !== []) {
            $genreIds = array_values(array_unique(array_merge(
                $genreIds,
                Genre::query()->whereIn('tmdb_id', $tmdbIds)->pluck('id')->all(),
            )));
        }

        $genreIds = $this->genreCatalogService->expandGenreIdsForFilter($genreIds);

        if ($genreIds === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereHas('genres', function (Builder $builder) use ($genreIds): void {
            $builder->whereIn('genres.id', $genreIds);
        });
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    private function applyPublicCatalogVisibility(
        Builder $query,
        Request $request,
        string $table,
    ): void {
        if (! $this->hasColumn($table, 'catalog_visibility')) {
            return;
        }

        $search = trim((string) $request->string('search'));

        $query->where(function (Builder $builder) use ($search): void {
            $builder->whereRaw("COALESCE(catalog_visibility, 'catalog_search') <> 'hidden'");

            if ($search === '') {
                $builder->whereRaw("COALESCE(catalog_visibility, 'catalog_search') IN ('catalog_search', 'catalog')");
            } else {
                $builder->whereRaw("COALESCE(catalog_visibility, 'catalog_search') IN ('catalog_search', 'search')");
            }
        });
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @param  array<int, string>  $isos
     */
    private function applyCountryFilter(Builder $query, array $isos, string $table): void
    {
        $labels = $this->countryCatalogService->labelsForIsos($isos);

        $query->where(function (Builder $outer) use ($isos, $labels, $table): void {
            if ($this->hasColumn($table, 'origin_country')) {
                $outer->whereIn('origin_country', $isos);
            }

            foreach ($labels as $label) {
                $outer->orWhereJsonContains('metadata->tmdb->countries', $label);
            }

            foreach ($isos as $iso) {
                $outer->orWhereJsonContains('metadata->tmdb->country_isos', $iso);
                $outer->orWhere('metadata->tmdb->countries', 'like', '%"'.$iso.'"%');
            }
        });
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    private function applyMinRatingFilter(Builder $query, float $minRating, string $table): void
    {
        $query->where(function (Builder $outer) use ($minRating, $table): void {
            if ($this->hasColumn($table, 'filter_rating')) {
                $outer->where('filter_rating', '>=', $minRating);
            }

            $outer->orWhere('metadata->tmdb->rating', '>=', $minRating);
        });
    }

    /**
     * @return array{
     *     search: ?string,
     *     genre_ids: string,
     *     countries: string,
     *     languages: string,
     *     year_from: ?int,
     *     year_to: ?int,
     *     min_rating: ?float,
     *     sort: string
     * }
     */
    public function procedureParams(Request $request, string $table = 'movies'): array
    {
        $search = trim((string) $request->string('search'));

        $genreFilters = array_values(array_unique(array_merge(
            $this->parseArrayParam($request, 'genre_ids'),
            $this->parseArrayParam($request, 'genres'),
        )));

        $country = strtoupper(trim((string) $request->string('country')));
        $countries = array_merge(
            $this->parseArrayParam($request, 'countries'),
            $this->parseArrayParam($request, 'country_ids'),
        );
        if ($country !== '') {
            $countries[] = $country;
        }
        $countries = array_values(array_unique(array_map(
            fn (string $iso) => strtoupper($iso),
            array_filter($countries),
        )));

        $language = strtolower(trim((string) $request->string('language')));
        $languages = array_merge(
            $this->parseArrayParam($request, 'languages'),
            $this->parseArrayParam($request, 'language_ids'),
        );
        if ($language !== '') {
            $languages[] = $language;
        }
        $languages = array_values(array_unique(array_map(
            'strtolower',
            array_filter($languages),
        )));

        $year = $request->integer('year');
        $yearFrom = $request->integer('year_from');
        $yearTo = $request->integer('year_to');
        if ($year > 0) {
            $yearFrom = $year;
            $yearTo = $year;
        }

        $minRating = $request->input('min_rating');
        $minRatingValue = ($minRating !== null && $minRating !== '') ? (float) $minRating : null;

        $sort = strtolower(trim((string) $request->string('sort')));

        return [
            'search' => $search !== '' ? $search : null,
            'genre_ids' => $this->resolveGenreIdsForProcedure($genreFilters),
            'countries' => $countries !== [] ? implode(',', $countries) : '',
            'languages' => $languages !== [] ? implode(',', $languages) : '',
            'year_from' => $yearFrom > 0 ? $yearFrom : null,
            'year_to' => $yearTo > 0 ? $yearTo : null,
            'min_rating' => $minRatingValue,
            'sort' => $this->normalizePublicSort($sort, $table),
        ];
    }

    /**
     * Public catalog defaults to first-upload time (not updated_at).
     * Series "created/uploaded" means newest playable episode arrival.
     */
    public function normalizePublicSort(string $sort, string $table): string
    {
        $sort = strtolower(trim($sort));

        if ($sort === '') {
            return $table === 'series' ? 'episode_arrived' : 'created';
        }

        if ($table === 'series' && in_array($sort, ['created', 'created_desc', 'uploaded'], true)) {
            return 'episode_arrived';
        }

        if (in_array($sort, ['uploaded'], true)) {
            return 'created';
        }

        return $sort;
    }

    /**
     * @param  array<int, string>  $filters
     */
    private function resolveGenreIdsForProcedure(array $filters): string
    {
        if ($filters === []) {
            return '';
        }

        $numericIds = collect($filters)
            ->filter(fn (string $value) => ctype_digit($value))
            ->map(fn (string $value) => (int) $value)
            ->values()
            ->all();

        $slugs = collect($filters)
            ->reject(fn (string $value) => ctype_digit($value))
            ->values()
            ->all();

        $matched = Genre::query()
            ->where(function (Builder $builder) use ($numericIds, $slugs): void {
                if ($numericIds !== []) {
                    $builder->whereIn('id', $numericIds);
                }
                if ($slugs !== []) {
                    $numericIds === []
                        ? $builder->whereIn('slug', $slugs)
                        : $builder->orWhereIn('slug', $slugs);
                }
            })
            ->get(['id', 'tmdb_id']);

        $genreIds = $matched->pluck('id')->unique()->values()->all();
        $tmdbIds = $matched->pluck('tmdb_id')->filter()->unique()->values()->all();

        if ($tmdbIds !== []) {
            $genreIds = array_values(array_unique(array_merge(
                $genreIds,
                Genre::query()->whereIn('tmdb_id', $tmdbIds)->pluck('id')->all(),
            )));
        }

        $genreIds = $this->genreCatalogService->expandGenreIdsForFilter($genreIds);

        return $genreIds !== [] ? implode(',', $genreIds) : '0';
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    public function applySort(
        Builder $query,
        string $sort,
        string $table,
        bool $adminListDefault = false,
    ): Builder {
        $sort = strtolower(trim($sort));

        if ($sort === '') {
            // Admin "جدیدترین": recently updated/published first so late publishes surface.
            if ($adminListDefault) {
                return $query->reorder()
                    ->orderByDesc('updated_at')
                    ->orderByDesc('published_at')
                    ->orderByDesc('id');
            }

            // Public default already normalized to created / episode_arrived.
            return $table === 'series'
                ? $this->applyEpisodeArrivedSort($query->reorder())
                : $query->reorder()->orderByDesc('created_at')->orderByDesc('id');
        }

        $query->reorder();
        $minVotes = $this->catalogRankingService->topRatedMinVoteCount();
        $staleHours = $this->catalogRankingService->trendingStaleHours();

        return match ($sort) {
            'oldest' => $query->orderBy('published_at')->orderBy('id'),
            'title_asc' => $query->orderBy('title')->orderBy('id'),
            'title_desc' => $query->orderByDesc('title')->orderBy('id'),
            'release_year_asc', 'year_asc' => $query->orderBy('release_year')->orderBy('id'),
            'release_year_desc', 'year_desc' => $query->orderByDesc('release_year')->orderByDesc('id'),
            'newest' => $query->orderByDesc('published_at')->orderByDesc('id'),
            'popular' => $this->hasColumn($table, 'filter_popularity')
                ? $query->orderByDesc('filter_popularity')->orderByDesc('id')
                : $query->orderByDesc('published_at')->orderByDesc('id'),
            'popular_hybrid' => $this->hasColumn($table, 'popular_hybrid_score')
                ? $query->orderByDesc('popular_hybrid_score')->orderByDesc('id')
                : ($this->hasColumn($table, 'filter_popularity')
                    ? $query->orderByDesc('filter_popularity')->orderByDesc('id')
                    : $query->orderByDesc('published_at')->orderByDesc('id')),
            'trending' => $this->applyTrendingSort($query, $table, $staleHours),
            'trending_fallback' => $this->applyTrendingFallbackSort($query, $table),
            'top_rated', 'imdb_desc' => $this->applyTopRatedSort($query, $table, $minVotes),
            'featured' => $query->orderByDesc('published_at')->orderByDesc('id'),
            'views_desc' => $this->hasColumn($table, 'views_count')
                ? $query->orderByDesc('views_count')->orderByDesc('id')
                : $query->orderByDesc('published_at')->orderByDesc('id'),
            // First upload / create time — updates must not re-rank the title.
            'created', 'created_desc', 'uploaded' => $query->orderByDesc('created_at')->orderByDesc('id'),
            'updated', 'updated_desc' => $query->orderByDesc('updated_at')->orderByDesc('published_at')->orderByDesc('id'),
            'episode_arrived' => $this->applyEpisodeArrivedSort($query),
            default => $query->orderByDesc('created_at')->orderByDesc('id'),
        };
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    private function applyTopRatedSort(Builder $query, string $table, int $minVotes): Builder
    {
        if (! $this->hasColumn($table, 'filter_rating')) {
            return $query->orderByDesc('published_at')->orderByDesc('id');
        }

        if ($this->hasColumn($table, 'vote_count')) {
            $query->orderByRaw(
                'CASE WHEN vote_count IS NOT NULL AND vote_count >= ? THEN 0 ELSE 1 END',
                [$minVotes],
            );
        }

        return $query->orderByDesc('filter_rating')->orderByDesc('id');
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    private function applyTrendingSort(Builder $query, string $table, int $staleHours): Builder
    {
        if (! $this->hasColumn($table, 'trending_rank')) {
            return $this->applyTrendingFallbackSort($query, $table);
        }

        $query->orderByRaw(
            "CASE WHEN trending_rank IS NOT NULL AND trending_synced_at >= DATE_SUB(NOW(), INTERVAL {$staleHours} HOUR) THEN 0 ELSE 1 END",
        );

        return $query
            ->orderByRaw(
                "CASE WHEN trending_rank IS NOT NULL AND trending_synced_at >= DATE_SUB(NOW(), INTERVAL {$staleHours} HOUR) THEN trending_rank END ASC",
            )
            ->orderByDesc('id');
    }

    /**
     * Approximate trending — NOT TMDB's trending model. Fallback only.
     *
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    private function applyTrendingFallbackSort(Builder $query, string $table): Builder
    {
        if (! $this->hasColumn($table, 'filter_popularity')) {
            return $query->orderByDesc('published_at')->orderByDesc('id');
        }

        return $query
            ->orderByRaw(
                '(COALESCE(filter_popularity, 0) * GREATEST(0.3, 1.0 - (GREATEST(0, YEAR(NOW()) - COALESCE(release_year, YEAR(NOW()))) * 0.12))) DESC',
            )
            ->orderByDesc('id');
    }

    /**
     * Keyset (seek) pagination aligned with applySort() order clauses.
     *
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @param  array{id: int, sort: mixed}|null  $cursor
     */
    public function applyCursor(Builder $query, ?array $cursor, string $sort, string $table): Builder
    {
        if ($cursor === null || ! isset($cursor['id'])) {
            return $query;
        }

        $cursorId = (int) $cursor['id'];
        $sortValue = $cursor['sort'] ?? null;
        $sort = strtolower(trim($sort));

        return match ($sort) {
            'oldest' => $this->applyKeysetCursor($query, $table, 'published_at', $sortValue, $cursorId, 'asc', 'asc'),
            'title_asc' => $this->applyKeysetCursor($query, $table, 'title', $sortValue, $cursorId, 'asc', 'asc'),
            'title_desc' => $this->applyKeysetCursor($query, $table, 'title', $sortValue, $cursorId, 'desc', 'asc'),
            'release_year_asc', 'year_asc' => $this->applyKeysetCursor($query, $table, 'release_year', $sortValue, $cursorId, 'asc', 'asc'),
            'release_year_desc', 'year_desc' => $this->applyKeysetCursor($query, $table, 'release_year', $sortValue, $cursorId, 'desc', 'desc'),
            'popular' => $this->hasColumn($table, 'filter_popularity')
                ? $this->applyKeysetCursor($query, $table, 'filter_popularity', $sortValue, $cursorId, 'desc', 'desc')
                : $this->applyKeysetCursor($query, $table, 'published_at', $sortValue, $cursorId, 'desc', 'desc'),
            'popular_hybrid' => $this->hasColumn($table, 'popular_hybrid_score')
                ? $this->applyKeysetCursor($query, $table, 'popular_hybrid_score', $sortValue, $cursorId, 'desc', 'desc')
                : ($this->hasColumn($table, 'filter_popularity')
                    ? $this->applyKeysetCursor($query, $table, 'filter_popularity', $sortValue, $cursorId, 'desc', 'desc')
                    : $this->applyKeysetCursor($query, $table, 'published_at', $sortValue, $cursorId, 'desc', 'desc')),
            'top_rated', 'imdb_desc' => $this->hasColumn($table, 'filter_rating')
                ? $this->applyKeysetCursor($query, $table, 'filter_rating', $sortValue, $cursorId, 'desc', 'desc')
                : $this->applyKeysetCursor($query, $table, 'published_at', $sortValue, $cursorId, 'desc', 'desc'),
            'newest', 'featured' => $this->applyKeysetCursor($query, $table, 'published_at', $sortValue, $cursorId, 'desc', 'desc'),
            // First upload / create time
            'created', 'created_desc', 'uploaded' => $this->applyKeysetCursor($query, $table, 'created_at', $sortValue, $cursorId, 'desc', 'desc'),
            // Admin-style updated sort (admin list uses page pagination; this is for explicit sort=updated)
            'updated', 'updated_desc' => $this->applyKeysetCursor($query, $table, 'updated_at', $sortValue, $cursorId, 'desc', 'desc'),
            'episode_arrived' => $this->applyEpisodeArrivedCursor($query, $sortValue, $cursorId),
            // Empty sort normalized to created / episode_arrived before cursor.
            '' => $table === 'series'
                ? $this->applyEpisodeArrivedCursor($query, $sortValue, $cursorId)
                : $this->applyKeysetCursor($query, $table, 'created_at', $sortValue, $cursorId, 'desc', 'desc'),
            // Trending uses multi-expression ORDER BY; id DESC tie-break remains stable enough for rails.
            default => $query->where($table.'.id', '<', $cursorId),
        };
    }

    /**
     * Series with a playable episode, newest upload first.
     *
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    private function applyEpisodeArrivedSort(Builder $query): Builder
    {
        $arrival = new EpisodeArrival();
        $latest = $arrival->latestArrivedAtQuery();

        return $query
            ->whereExists(function ($sub) use ($arrival): void {
                $sub->selectRaw('1')
                    ->from('series_episodes as e')
                    ->whereColumn('e.series_id', 'series.id')
                    ->whereNotNull('e.'.$arrival->column());
                $arrival->constrainPlayable($sub, 'e');
            })
            ->orderByRaw('('.$latest->toSql().') DESC', $latest->getBindings())
            ->orderByDesc('series.id');
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    private function applyEpisodeArrivedCursor(Builder $query, mixed $sortValue, int $cursorId): Builder
    {
        if ($sortValue === null || $sortValue === '') {
            return $query->where('series.id', '<', $cursorId);
        }

        $latest = (new EpisodeArrival())->latestArrivedAtQuery();
        $sql = '('.$latest->toSql().')';
        $bindings = $latest->getBindings();

        return $query->where(function (Builder $builder) use ($sql, $bindings, $sortValue, $cursorId): void {
            $builder->whereRaw($sql.' < ?', [...$bindings, $sortValue])
                ->orWhere(function (Builder $tie) use ($sql, $bindings, $sortValue, $cursorId): void {
                    $tie->whereRaw($sql.' = ?', [...$bindings, $sortValue])
                        ->where('series.id', '<', $cursorId);
                });
        });
    }

    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @param  'asc'|'desc'  $primaryDirection
     * @param  'asc'|'desc'  $idDirection
     */
    private function applyKeysetCursor(
        Builder $query,
        string $table,
        string $column,
        mixed $sortValue,
        int $cursorId,
        string $primaryDirection,
        string $idDirection,
    ): Builder {
        $qualified = $table.'.'.$column;
        $idColumn = $table.'.id';

        if ($sortValue === null || $sortValue === '') {
            return $idDirection === 'desc'
                ? $query->where($idColumn, '<', $cursorId)
                : $query->where($idColumn, '>', $cursorId);
        }

        $primaryOperator = $primaryDirection === 'desc' ? '<' : '>';
        $idOperator = $idDirection === 'desc' ? '<' : '>';

        return $query->where(function (Builder $builder) use (
            $qualified,
            $idColumn,
            $sortValue,
            $cursorId,
            $primaryOperator,
            $idOperator,
        ): void {
            $builder
                ->where($qualified, $primaryOperator, $sortValue)
                ->orWhere(function (Builder $inner) use ($qualified, $idColumn, $sortValue, $cursorId, $idOperator): void {
                    $inner
                        ->where($qualified, '=', $sortValue)
                        ->where($idColumn, $idOperator, $cursorId);
                });
        });
    }

    public function isCarouselMode(Request $request): bool
    {
        return $request->boolean('carousel');
    }

    /**
     * @return array<int, string>
     */
    private function parseArrayParam(Request $request, string $key): array
    {
        $values = $request->input($key);

        if ($values === null) {
            return [];
        }

        if (is_string($values)) {
            $values = explode(',', $values);
        }

        if (! is_array($values)) {
            return [];
        }

        return collect($values)
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function ageRatingFilterAliases(string $ageRating): array
    {
        $canonical = preg_match('/^(\d{1,2})\+?$/', $ageRating, $matches) === 1
            ? $matches[1]
            : $ageRating;

        $legacyByAge = [
            '0' => ['0', '0+', 'G', 'TV-Y', 'TV-Y7', 'TV-G'],
            '7' => ['7', '7+', 'PG', 'TV-PG', 'NR'],
            '13' => ['13', '13+', 'PG-13', 'TV-14', '12', '12A'],
            '16' => ['16', '16+', '15'],
            '17' => ['17', '17+', 'R', 'TV-MA'],
            '18' => ['18', '18+', 'NC-17', 'X', 'R18'],
        ];

        $aliases = $legacyByAge[$canonical] ?? [$ageRating, $canonical];

        return array_values(array_unique(array_map('strval', $aliases)));
    }

    private function hasColumn(string $table, string $column): bool
    {
        return Schema::hasColumn($table, $column);
    }
}
