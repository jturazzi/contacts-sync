<?php

namespace App\Services\Sync;

use App\Models\DirectoryUser;
use App\Models\SyncLog;
use App\Models\SyncSelection;
use App\Models\User;
use App\Services\Contacts\AvatarGenerator;
use App\Services\Graph\GraphClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ContactSyncService
{
    /**
     * Durée pendant laquelle la photo M365 mise en cache dans avatars/ est réutilisée
     * plutôt que retéléchargée depuis Graph.
     */
    protected const PHOTO_CACHE_TTL_HOURS = 24;

    /**
     * IDs des contacts présents dans le dossier Contacts par défaut de l'utilisateur,
     * chargés une seule fois par exécution et seulement si nécessaire.
     *
     * @var array<string, true>|null
     */
    protected ?array $existingContactIds = null;

    public function __construct(protected RuleMatcher $ruleMatcher) {}

    public function run(User $user): void
    {
        $client = new GraphClient($user);
        $this->existingContactIds = null;

        $ruleMatches = $this->ruleMatcher->matchedDirectoryUsers($user);

        $ruleSelections = $ruleMatches->keys()->map(fn (string $directoryUserId) => [
            'user_id' => $user->id,
            'directory_user_id' => $directoryUserId,
            'source' => 'rule',
            'enabled' => true,
        ]);

        foreach ($ruleSelections->chunk(500) as $chunk) {
            SyncSelection::query()->upsert($chunk->values()->all(), ['user_id', 'directory_user_id'], ['source', 'enabled']);
        }

        $selections = $user->syncSelections()->with('directoryUser')->get();

        foreach ($selections as $selection) {
            $this->syncSelection($client, $user, $selection, $ruleMatches->has($selection->directory_user_id));
        }
    }

    protected function syncSelection(GraphClient $client, User $user, SyncSelection $selection, bool $ruleStillMatches): void
    {
        $directoryUser = $selection->directoryUser;

        if ($directoryUser !== null && ! $directoryUser->account_enabled) {
            $directoryUser = null;
        }

        $isTarget = $selection->enabled && $directoryUser !== null && ($selection->source === 'manual' || $ruleStillMatches);

        try {
            if ($isTarget) {
                $this->createOrUpdateContact($client, $user, $selection, $directoryUser);

                return;
            }

            $this->removeContactIfAny($client, $user, $selection);

            if ($selection->source === 'rule' && ! $ruleStillMatches) {
                $selection->delete();
            }
        } catch (Throwable $e) {
            Log::error("Sync contact échouée pour user #{$user->id} / directory_user {$selection->directory_user_id}: {$e->getMessage()}");

            $selection->forceFill(['last_error' => $e->getMessage()])->save();

            SyncLog::query()->create([
                'user_id' => $user->id,
                'directory_user_id' => $selection->directory_user_id,
                'action' => 'error',
                'message' => $e->getMessage(),
            ]);
        }
    }

    protected function createOrUpdateContact(GraphClient $client, User $user, SyncSelection $selection, DirectoryUser $directoryUser): void
    {
        $needsPhoto = is_null($selection->photo_synced_at);

        if ($selection->outlook_contact_id && $selection->last_hash === $directoryUser->content_hash) {
            if ($this->contactStillExists($client, $selection->outlook_contact_id)) {
                if ($needsPhoto) {
                    $this->syncPhoto($client, $selection, $directoryUser);
                }

                return;
            }

            $selection->outlook_contact_id = null;
        }

        $payload = $this->contactPayload($directoryUser);
        $isNewContact = false;

        if ($selection->outlook_contact_id) {
            $response = $client->patch("/me/contacts/{$selection->outlook_contact_id}", $payload);

            if ($response->status() === 404) {
                $response = $client->post('/me/contacts', $payload);
                $selection->outlook_contact_id = $response->json('id');
                $action = 'created';
                $isNewContact = true;
            } else {
                $action = 'updated';
            }
        } else {
            $response = $client->post('/me/contacts', $payload);
            $selection->outlook_contact_id = $response->json('id');
            $action = 'created';
            $isNewContact = true;
        }

        $selection->forceFill([
            'last_hash' => $directoryUser->content_hash,
            'last_synced_at' => now(),
            'last_error' => null,
            'photo_synced_at' => $isNewContact ? null : $selection->photo_synced_at,
        ])->save();

        if ($isNewContact || $needsPhoto) {
            $this->syncPhoto($client, $selection, $directoryUser);
        }

        SyncLog::query()->create([
            'user_id' => $user->id,
            'directory_user_id' => $directoryUser->id,
            'action' => $action,
            'message' => "{$directoryUser->display_name} ({$action})",
        ]);
    }

    protected function syncPhoto(GraphClient $client, SyncSelection $selection, DirectoryUser $directoryUser): void
    {
        try {
            $photo = $this->directoryPhoto($client, $directoryUser);

            $client->putBinary("/me/contacts/{$selection->outlook_contact_id}/photo/\$value", $photo, 'image/jpeg');

            $selection->forceFill(['photo_synced_at' => now()])->save();
        } catch (Throwable $e) {
            Log::warning("Échec de synchronisation de la photo pour le contact {$selection->outlook_contact_id} (directory_user {$directoryUser->id}): {$e->getMessage()}");
        }
    }

    /**
     * Vérifie qu'un contact existe toujours côté Outlook. Un seul listage paginé du dossier
     * Contacts remplace un appel Graph par contact ; un ID absent du listage est confirmé par
     * un appel individuel, car le contact a pu être déplacé dans un autre dossier.
     */
    protected function contactStillExists(GraphClient $client, string $contactId): bool
    {
        if ($this->existingContactIds === null) {
            $this->existingContactIds = [];

            foreach ($client->paginate('/me/contacts?$select=id&$top=999') as $contacts) {
                foreach ($contacts as $contact) {
                    $this->existingContactIds[$contact['id']] = true;
                }
            }
        }

        if (isset($this->existingContactIds[$contactId])) {
            return true;
        }

        return $client->get("/me/contacts/{$contactId}?\$select=id")->status() !== 404;
    }

    /**
     * Photo M365 de la personne (ou avatar généré), partagée entre tous les utilisateurs
     * via le cache avatars/ pour ne la télécharger qu'une fois par période de cache.
     */
    protected function directoryPhoto(GraphClient $client, DirectoryUser $directoryUser): string
    {
        $disk = Storage::disk('public');
        $path = "avatars/{$directoryUser->id}.jpg";

        if ($disk->exists($path) && $disk->lastModified($path) > now()->subHours(self::PHOTO_CACHE_TTL_HOURS)->getTimestamp()) {
            return $disk->get($path);
        }

        $photo = $client->getBinaryOrNull("/users/{$directoryUser->id}/photo/\$value")
            ?? AvatarGenerator::generate($directoryUser->display_name ?? '?');

        $disk->put($path, $photo);

        return $photo;
    }

    protected function removeContactIfAny(GraphClient $client, User $user, SyncSelection $selection): void
    {
        if (! $selection->outlook_contact_id) {
            return;
        }

        $client->delete("/me/contacts/{$selection->outlook_contact_id}");

        SyncLog::query()->create([
            'user_id' => $user->id,
            'directory_user_id' => $selection->directory_user_id,
            'action' => 'deleted',
            'message' => 'Contact supprimé (hors périmètre de synchronisation)',
        ]);

        $selection->forceFill([
            'outlook_contact_id' => null,
            'last_hash' => null,
            'last_synced_at' => null,
            'last_error' => null,
            'photo_synced_at' => null,
        ])->save();
    }

    protected function contactPayload(DirectoryUser $directoryUser): array
    {
        return array_filter([
            'givenName' => $directoryUser->given_name,
            'surname' => $directoryUser->surname,
            'displayName' => $directoryUser->display_name,
            'jobTitle' => $directoryUser->job_title,
            'department' => $directoryUser->department,
            'companyName' => $directoryUser->company_name,
            'mobilePhone' => $directoryUser->mobile_phone,
            'businessPhones' => $directoryUser->business_phone ? [$directoryUser->business_phone] : [],
        ], fn ($value) => ! is_null($value) && $value !== []);
    }
}
