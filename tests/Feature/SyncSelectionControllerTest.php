<?php

namespace Tests\Feature;

use App\Jobs\SyncUserContactsJob;
use App\Models\DirectoryUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SyncSelectionControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_rapid_toggles_queue_a_single_delayed_sync(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $alice = DirectoryUser::create(['id' => 'du-1', 'display_name' => 'Alice', 'content_hash' => 'x']);
        $bob = DirectoryUser::create(['id' => 'du-2', 'display_name' => 'Bob', 'content_hash' => 'x']);

        $this->actingAs($user)->patch(route('directory.toggle', $alice), ['enabled' => true])->assertRedirect();
        $this->actingAs($user)->patch(route('directory.toggle', $bob), ['enabled' => true])->assertRedirect();

        Queue::assertPushed(SyncUserContactsJob::class, 1);
        Queue::assertPushed(SyncUserContactsJob::class, fn (SyncUserContactsJob $job) => $job->userId === $user->id
            && $job->delay === SyncUserContactsJob::DEBOUNCE_SECONDS);
        $this->assertDatabaseCount('sync_selections', 2);
    }

    public function test_toggles_of_different_users_each_queue_their_own_sync(): void
    {
        Queue::fake();

        $directoryUser = DirectoryUser::create(['id' => 'du-1', 'display_name' => 'Alice', 'content_hash' => 'x']);
        $firstUser = User::factory()->create();
        $secondUser = User::factory()->create();

        $this->actingAs($firstUser)->patch(route('directory.toggle', $directoryUser), ['enabled' => true]);
        $this->actingAs($secondUser)->patch(route('directory.toggle', $directoryUser), ['enabled' => true]);

        Queue::assertPushed(SyncUserContactsJob::class, 2);
    }
}
