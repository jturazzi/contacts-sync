<?php

namespace App\Services\Directory;

use App\Models\DirectoryUser;
use App\Models\User;
use App\Services\Graph\GraphClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class DirectoryService
{
    protected const SELECT_FIELDS = 'id,displayName,givenName,surname,mail,mobilePhone,businessPhones,jobTitle,department,officeLocation,accountEnabled,companyName';

    /**
     * Colonnes mises à jour quand la personne existe déjà ; deleted_at est remis à null
     * pour restaurer une personne revenue dans l'annuaire.
     */
    protected const UPSERT_UPDATE_COLUMNS = [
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
        'deleted_at',
    ];

    public function refreshIfStale(User $user): void
    {
        $lock = Cache::lock('directory:refresh', 900);

        if (! $lock->get()) {
            return;
        }

        try {
            $lastRefresh = Cache::get('directory:last_refreshed_at');
            $interval = (int) config('graph.directory_refresh_interval_minutes');

            if ($lastRefresh && (time() - $lastRefresh) < $interval * 60) {
                return;
            }

            $this->refresh($user);
            Cache::put('directory:last_refreshed_at', now()->timestamp, now()->addDay());
        } finally {
            $lock->release();
        }
    }

    public function refresh(User $user): void
    {
        $client = new GraphClient($user);

        $seenIds = [];
        $received = 0;
        $skipped = 0;

        foreach ($client->paginate('/users?$select='.self::SELECT_FIELDS.'&$top=999') as $entries) {
            $received += count($entries);
            $rows = [];

            foreach ($entries as $entry) {
                $row = $this->toRow($entry);

                if ($row === null) {
                    $skipped++;

                    continue;
                }

                $rows[] = $row;
                $seenIds[] = $row['id'];
            }

            if ($rows !== []) {
                DirectoryUser::query()->upsert($rows, ['id'], self::UPSERT_UPDATE_COLUMNS);
            }
        }

        if ($received === 0) {
            Log::warning('Annuaire M365 : Graph n\'a renvoyé aucune personne, rafraîchissement ignoré pour ne pas vider l\'annuaire local.');

            return;
        }

        $removed = DirectoryUser::query()->whereNotIn('id', $seenIds)->delete();

        Cache::forget(DirectoryUser::FILTER_OPTIONS_CACHE_KEY);

        $this->cleanupOrphanedAvatars();

        Log::info('Annuaire M365 rafraîchi : '.count($seenIds)." personnes conservées, {$skipped} ignorées (sans téléphone mobile ni professionnel), {$removed} retirées.");
    }

    protected function cleanupOrphanedAvatars(): void
    {
        $activeIds = DirectoryUser::query()->where('account_enabled', true)->pluck('id')->flip();

        foreach (Storage::disk('public')->files('avatars') as $path) {
            if (! isset($activeIds[pathinfo($path, PATHINFO_FILENAME)])) {
                Storage::disk('public')->delete($path);
            }
        }
    }

    /**
     * Convertit une entrée Graph en ligne de la table directory_users, ou null si la personne
     * n'a ni téléphone mobile ni téléphone professionnel.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>|null
     */
    protected function toRow(array $entry): ?array
    {
        $businessPhone = $entry['businessPhones'][0] ?? null;
        $mobilePhone = $entry['mobilePhone'] ?? null;

        if (blank($mobilePhone) && blank($businessPhone)) {
            return null;
        }

        $attributes = [
            'display_name' => $entry['displayName'] ?? null,
            'given_name' => $entry['givenName'] ?? null,
            'surname' => $entry['surname'] ?? null,
            'mail' => $entry['mail'] ?? null,
            'mobile_phone' => $mobilePhone,
            'business_phone' => $businessPhone,
            'job_title' => $entry['jobTitle'] ?? null,
            'department' => $entry['department'] ?? null,
            'office_location' => $entry['officeLocation'] ?? null,
            'account_enabled' => (bool) ($entry['accountEnabled'] ?? true),
            'company_name' => $entry['companyName'] ?? null,
        ];

        return [
            'id' => $entry['id'],
            ...$attributes,
            'content_hash' => DirectoryUser::computeHash($attributes),
            'deleted_at' => null,
        ];
    }
}
