<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

#[Fillable([
    'id',
    'display_name',
    'given_name',
    'surname',
    'mail',
    'mobile_phone',
    'business_phone',
    'job_title',
    'department',
    'office_location',
    'account_enabled',
    'company_name',
    'content_hash',
])]
class DirectoryUser extends Model
{
    use SoftDeletes;

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'account_enabled' => 'boolean',
        ];
    }

    public const SYNCED_FIELDS = [
        'given_name',
        'surname',
        'display_name',
        'job_title',
        'department',
        'mobile_phone',
        'business_phone',
        'company_name',
    ];

    public static function computeHash(array $attributes): string
    {
        $relevant = collect(self::SYNCED_FIELDS)
            ->map(fn (string $field) => (string) ($attributes[$field] ?? ''))
            ->implode('|');

        return hash('sha256', $relevant);
    }

    /**
     * @return HasMany<SyncSelection, $this>
     */
    public function syncSelections(): HasMany
    {
        return $this->hasMany(SyncSelection::class);
    }

    /**
     * Clé de cache des listes de filtres, vidée à chaque rafraîchissement de l'annuaire.
     */
    public const FILTER_OPTIONS_CACHE_KEY = 'directory:filter-options';

    /**
     * @return Collection<int, string>
     */
    public static function distinctDepartments(): Collection
    {
        return collect(static::filterOptions()['departments']);
    }

    /**
     * @return Collection<int, string>
     */
    public static function distinctJobTitles(): Collection
    {
        return collect(static::filterOptions()['job_titles']);
    }

    /**
     * @return array{departments: array<int, string>, job_titles: array<int, string>}
     */
    protected static function filterOptions(): array
    {
        return Cache::remember(self::FILTER_OPTIONS_CACHE_KEY, now()->addHour(), fn () => [
            'departments' => static::distinctValues('department'),
            'job_titles' => static::distinctValues('job_title'),
        ]);
    }

    /**
     * @return array<int, string>
     */
    protected static function distinctValues(string $column): array
    {
        return static::query()
            ->where('account_enabled', true)
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->distinct()
            ->orderBy($column)
            ->pluck($column)
            ->all();
    }
}
