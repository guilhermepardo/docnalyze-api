<?php

namespace Tests\Feature;

use App\Entities\File;
use App\Entities\FileComment;
use App\Entities\FileShare;
use App\Entities\User;
use App\Entities\UserNotification;
use App\Entities\UserNotificationType;
use App\Events\UserNotificationsChanged;
use App\Services\Cloudinary\CloudinaryService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDoctrineSchema;

    private User $owner;

    private User $reader;

    private User $otherReader;

    private User $stranger;

    private File $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->createUser('jane@example.com');
        $this->reader = $this->createUser('bob@example.com');
        $this->otherReader = $this->createUser('ann@example.com');
        $this->stranger = $this->createUser('eve@example.com');
        $this->file = $this->createFile($this->owner);
        // Saved directly, so nobody is notified of these shares.
        $this->em()->persist(new FileShare($this->file, $this->reader));
        $this->em()->persist(new FileShare($this->file, $this->otherReader));
        $this->em()->flush();
    }

    private function createUser(string $email): User
    {
        $user = new User(Str::before($email, '@'), 'Doe', $email, Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function createFile(User $user): File
    {
        $file = new File($user, Str::random(32));
        $file->updateFromUpload('docnalyze/users/'.$user->getId().'/contract', 'image', 'authenticated', 'contract', 'pdf', 1024, 1762542000, 'https://res.cloudinary.com/test-cloud/contract.pdf');
        $this->em()->persist($file);
        $this->em()->flush();

        return $file;
    }

    private function actAs(User $user): static
    {
        return $this->withToken(auth('api')->login($user));
    }

    private function url(string $path = ''): string
    {
        return "/api/files/{$this->file->getId()}/{$path}";
    }

    private function comment(User $author, string $body = 'Is this still right?', ?string $parentId = null): string
    {
        return $this->actAs($author)->postJson($this->url('comments'), array_filter(['body' => $body, 'parent_id' => $parentId]))
            ->assertCreated()->json('comment.id');
    }

    /**
     * @return array{notifications: list<array<string, mixed>>, has_more: bool, unread_count: int}
     */
    private function notificationsOf(User $user): array
    {
        $this->em()->clear();

        return $this->actAs($user)->getJson('/api/notifications')->assertOk()->json();
    }

    private function rows(): int
    {
        return $this->em()->getRepository(UserNotification::class)->count([]);
    }

    public function test_notification_routes_require_a_token(): void
    {
        $this->getJson('/api/notifications')->assertUnauthorized();
        $this->postJson('/api/notifications/read')->assertUnauthorized();
        $this->patchJson('/api/notifications/'.Str::uuid7().'/read')->assertUnauthorized();
    }

    public function test_only_the_recipient_is_notified_of_a_share(): void
    {
        $this->actAs($this->owner)->postJson($this->url('shares'), ['email' => 'eve@example.com'])->assertCreated();

        $answer = $this->notificationsOf($this->stranger);
        $this->assertSame(1, $answer['unread_count']);
        $this->assertCount(1, $answer['notifications']);
        $notification = $answer['notifications'][0];
        $this->assertSame('file_shared', $notification['type']);
        $this->assertSame(['id' => $this->owner->getId(), 'first_name' => 'jane', 'last_name' => 'Doe'], $notification['actor']);
        $this->assertSame(['id' => $this->file->getId(), 'original_filename' => 'contract'], $notification['file']);
        $this->assertNull($notification['comment']);
        $this->assertNull($notification['read_at']);
        $this->assertSame(1, $this->rows());
    }

    public function test_everyone_with_access_but_the_author_is_notified_of_comments_and_replies(): void
    {
        $commentId = $this->comment($this->reader);
        $replyId = $this->comment($this->owner, 'Yes.', $commentId);

        $reply = ['id' => $replyId, 'parent_id' => $commentId, 'excerpt' => 'Yes.'];
        $comment = ['id' => $commentId, 'parent_id' => null, 'excerpt' => 'Is this still right?'];
        $this->assertSame([$reply], array_column($this->notificationsOf($this->reader)['notifications'], 'comment'));
        $this->assertSame([$comment], array_column($this->notificationsOf($this->owner)['notifications'], 'comment'));
        $this->assertSame([$reply, $comment], array_column($this->notificationsOf($this->otherReader)['notifications'], 'comment'));
        $this->assertSame([], $this->notificationsOf($this->stranger)['notifications']);
    }

    public function test_refused_shares_and_comments_and_edits_notify_nobody(): void
    {
        $commentId = $this->comment($this->reader);
        $before = $this->rows();
        Event::fake([UserNotificationsChanged::class]);

        $this->patchJson($this->url("comments/{$commentId}"), ['body' => 'Changed'])->assertOk();
        $this->actAs($this->stranger)->postJson($this->url('comments'), ['body' => 'Hi'])->assertNotFound();
        $this->postJson($this->url('shares'), ['email' => 'eve@example.com'])->assertNotFound();
        $this->actAs($this->owner)->postJson($this->url('shares'), ['email' => 'bob@example.com'])->assertConflict();

        $this->assertSame($before, $this->rows());
        Event::assertNotDispatched(UserNotificationsChanged::class);
    }

    /**
     * @return list<string> Their IDs, oldest first.
     */
    private function notifyOwner(int $times): array
    {
        $comment = new FileComment($this->file, $this->reader, 'Hi');
        $this->em()->persist($comment);
        $ids = [];
        for ($i = 0; $i < $times; $i++) {
            $notification = new UserNotification($this->owner, $this->reader, UserNotificationType::FileCommented, $this->file, $comment);
            $this->em()->persist($notification);
            $ids[] = $notification->getId();
        }
        $this->em()->flush();

        return $ids;
    }

    public function test_notifications_are_listed_five_at_a_time_but_all_unread_ones_are_counted(): void
    {
        $newestFirst = array_reverse($this->notifyOwner(12));
        $this->comment($this->owner); // Notifies the others: never in the owner's pages.

        $page = $this->notificationsOf($this->owner);
        foreach ([[0, true], [5, true], [10, false]] as [$offset, $hasMore]) {
            if ($offset > 0) {
                $page = $this->getJson('/api/notifications?before='.$newestFirst[$offset - 1])->assertOk()->json();
            }
            $this->assertSame(array_slice($newestFirst, $offset, 5), array_column($page['notifications'], 'id'));
            $this->assertSame($hasMore, $page['has_more']);
            $this->assertSame(12, $page['unread_count']);
        }
    }

    public function test_a_full_last_page_has_no_more(): void
    {
        $this->notifyOwner(5);

        $this->assertFalse($this->notificationsOf($this->owner)['has_more']);
    }

    public function test_older_notifications_are_listed_after_one_deleted_since(): void
    {
        $newestFirst = array_reverse($this->notifyOwner(7));
        $this->em()->remove($this->em()->find(UserNotification::class, $newestFirst[4]));
        $this->em()->flush();

        $page = $this->actAs($this->owner)->getJson('/api/notifications?before='.$newestFirst[4])->assertOk()->json();

        $this->assertSame(array_slice($newestFirst, 5), array_column($page['notifications'], 'id'));
    }

    public function test_the_notification_to_list_from_must_be_an_id(): void
    {
        $this->actAs($this->owner)->getJson('/api/notifications?before=yesterday')->assertUnprocessable();
    }

    public function test_a_user_marks_one_or_all_of_their_notifications_as_read(): void
    {
        foreach (['One', 'Two', 'Three'] as $body) {
            $this->comment($this->reader, $body);
        }
        $id = $this->notificationsOf($this->owner)['notifications'][1]['id'];

        $this->patchJson("/api/notifications/{$id}/read")->assertNoContent();
        $answer = $this->notificationsOf($this->owner);
        $this->assertSame(2, $answer['unread_count']);
        $this->assertNotNull($answer['notifications'][1]['read_at']);

        $this->postJson('/api/notifications/read')->assertNoContent();
        $this->assertSame(0, $this->notificationsOf($this->owner)['unread_count']);
        $this->assertSame(3, $this->notificationsOf($this->otherReader)['unread_count']);
    }

    public function test_another_users_notification_is_not_found(): void
    {
        $this->comment($this->reader);
        $id = $this->notificationsOf($this->owner)['notifications'][0]['id'];

        $this->actAs($this->stranger)->patchJson("/api/notifications/{$id}/read")->assertNotFound();

        $this->assertSame(1, $this->notificationsOf($this->owner)['unread_count']);
    }

    public function test_losing_access_removes_only_that_users_notifications_about_the_file(): void
    {
        $this->comment($this->owner);

        $this->actAs($this->owner)->deleteJson($this->url("shares/{$this->reader->getId()}"))->assertNoContent();

        $this->assertSame([], $this->notificationsOf($this->reader)['notifications']);
        $this->assertCount(1, $this->notificationsOf($this->otherReader)['notifications']);
    }

    public function test_deleting_a_comment_removes_the_notifications_of_it_and_its_replies(): void
    {
        $kept = $this->comment($this->reader, 'Another one');
        $commentId = $this->comment($this->reader);
        $this->comment($this->owner, 'Yes.', $commentId);

        $this->actAs($this->reader)->deleteJson($this->url("comments/{$commentId}"))->assertNoContent();

        $this->assertSame([], $this->notificationsOf($this->reader)['notifications']);
        $this->assertSame([$kept], array_column(array_column($this->notificationsOf($this->otherReader)['notifications'], 'comment'), 'id'));
    }

    public function test_deleting_a_file_removes_the_notifications_about_it(): void
    {
        $this->mock(CloudinaryService::class, fn (MockInterface $mock) => $mock->shouldReceive('destroyAsset')->once());
        $this->comment($this->reader);

        $this->actAs($this->owner)->deleteJson("/api/files/{$this->file->getId()}")->assertNoContent();

        $this->assertSame(0, $this->rows());
    }

    public function test_changes_are_broadcast_to_the_users_they_concern(): void
    {
        Event::fake([UserNotificationsChanged::class]);

        $commentId = $this->comment($this->reader);
        $this->deleteJson($this->url("comments/{$commentId}"))->assertNoContent();
        $this->actAs($this->owner)->postJson($this->url('shares'), ['email' => 'eve@example.com'])->assertCreated();
        $this->deleteJson($this->url("shares/{$this->stranger->getId()}"))->assertNoContent();

        $expected = [
            [$this->owner, $this->otherReader],
            [$this->owner, $this->reader, $this->otherReader],
            [$this->stranger],
            [$this->stranger],
        ];
        $events = Event::dispatched(UserNotificationsChanged::class)->flatten();
        $this->assertCount(4, $events);
        foreach ($events as $i => $event) {
            $this->assertEqualsCanonicalizing(
                array_map(fn (User $user): string => 'private-users.'.$user->getId(), $expected[$i]),
                array_column($event->broadcastOn(), 'name'),
            );
            $this->assertSame('notification', $event->broadcastAs());
            $this->assertSame(['file_id' => $this->file->getId()], $event->broadcastWith());
        }
    }

    public function test_a_notification_is_saved_when_it_cannot_be_broadcast(): void
    {
        Event::listen(UserNotificationsChanged::class, fn () => throw new RuntimeException('The WebSocket server is down.'));

        $this->comment($this->reader);

        $this->assertSame(2, $this->rows());
    }
}
