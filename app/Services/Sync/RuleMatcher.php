<?php

namespace App\Services\Sync;

use App\Models\DirectoryUser;
use App\Models\SyncRule;
use App\Models\User;
use Illuminate\Support\Collection;

class RuleMatcher
{
    /**
     * @return Collection<string, DirectoryUser>
     */
    public function matchedDirectoryUsers(User $user): Collection
    {
        if ($user->sync_all_enabled) {
            return $this->activeDirectoryUsers()->keyBy('id');
        }

        $rules = $user->syncRules()->where('enabled', true)->get();

        if ($rules->isEmpty()) {
            return collect();
        }

        return $this->activeDirectoryUsers()
            ->filter(fn (DirectoryUser $directoryUser) => $rules->contains(
                fn (SyncRule $rule) => $rule->matches($directoryUser)
            ))
            ->keyBy('id');
    }

    /**
     * Personnes actives qui correspondent à la règle, triées par nom. Passer $directoryUsers
     * (issu de activeDirectoryUsers()) évite de recharger l'annuaire pour chaque règle.
     *
     * @param  Collection<int, DirectoryUser>|null  $directoryUsers
     * @return Collection<int, DirectoryUser>
     */
    public function matchingDirectoryUsers(SyncRule $rule, ?Collection $directoryUsers = null): Collection
    {
        return ($directoryUsers ?? $this->activeDirectoryUsers())
            ->filter(fn (DirectoryUser $directoryUser) => $rule->matches($directoryUser))
            ->sortBy('display_name')
            ->values();
    }

    /**
     * Personnes actives de l'annuaire, limitées aux colonnes utiles au matching des règles.
     *
     * @return Collection<int, DirectoryUser>
     */
    public function activeDirectoryUsers(): Collection
    {
        return DirectoryUser::query()
            ->where('account_enabled', true)
            ->get(['id', 'display_name', 'department', 'job_title']);
    }
}
