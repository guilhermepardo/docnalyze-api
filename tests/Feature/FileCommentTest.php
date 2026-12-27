<?php

namespace Tests\Feature;

use App\Entities\Activity;
use App\Entities\ActivityType;
use App\Entities\File;
use App\Entities\FileAnnotation;
use App\Entities\FileComment;
use App\Entities\FileShare;
use App\Entities\User;
use App\Events\FileCommentChanged;
use App\Services\Files\FileCommentService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class FileCommentTest extends TestCase
{
    use RefreshDoctrineSchema;

    private User $owner;

    private User $reader;

    private User $stranger;

    private File $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->createUser('jane@example.com');
        $this->reader = $this->createUser('bob@example.com');
        $this->stranger = $this->createUser('eve@example.com');
        $this->file = $this->createFile($this->owner);
        $this->share($this->file, $this->reader);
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

    private function share(File $file, User $user): void
    {
        $this->em()->persist(new FileShare($file, $user));
        $this->em()->flush();
    }

    private function unshare(User $user): void
    {
        $this->em()->createQuery('DELETE FROM '.FileShare::class.' share WHERE share.user = :user')->setParameter('user', $user)->execute();
    }

    private function actAs(User $user): static
    {
        return $this->withToken(auth('api')->login($user));
    }

    private function url(string $path = ''): string
    {
        return "/api/files/{$this->file->getId()}/{$path}";
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function annotation(array $overrides = []): array
    {
        return [
            'viewer_id' => (string) Str::uuid(),
            'type' => 'highlight',
            'page_index' => 2,
            'bounds' => [['x' => 72, 'y' => 140.5, 'width' => 310, 'height' => 14]],
            'text' => 'termination clause',
            'style' => ['color' => '#FFDF56', 'opacity' => 1],
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function comment(User $author, array $data = []): array
    {
        return $this->actAs($author)->postJson($this->url('comments'), ['body' => 'Is this still right?', ...$data])->assertCreated()->json('comment');
    }

    /**
     * @return array<string, mixed>
     */
    private function annotate(User $author): array
    {
        return $this->comment($author, ['annotation' => $this->annotation()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function reply(User $author, string $commentId, string $body = 'Yes.'): array
    {
        return $this->comment($author, ['parent_id' => $commentId, 'body' => $body]);
    }

    /**
     * @param  class-string  $entity
     */
    private function rowsOf(string $entity): int
    {
        return $this->em()->getRepository($entity)->count([]);
    }

    public function test_comment_routes_require_a_token(): void
    {
        $id = Str::uuid7();

        $this->getJson($this->url('comments'))->assertUnauthorized();
        $this->postJson($this->url('comments'), ['body' => 'Hi'])->assertUnauthorized();
        $this->patchJson($this->url("comments/{$id}"), ['body' => 'Hi'])->assertUnauthorized();
        $this->deleteJson($this->url("comments/{$id}"))->assertUnauthorized();
    }

    public function test_comments_with_and_without_an_annotation_are_listed_for_everyone_with_access(): void
    {
        $plain = $this->comment($this->owner, ['body' => 'Looks good overall']);
        $annotated = $this->comment($this->reader, ['annotation' => $this->annotation(['viewer_id' => 'viewer-1'])]);

        $this->assertNull($plain['annotation']);
        $this->assertSame('viewer-1', $annotated['annotation']['viewer_id']);
        $this->em()->clear();

        $response = $this->actAs($this->owner)->getJson($this->url('comments'))->assertOk()->assertJsonCount(2, 'comments');
        $comments = array_column($response->json('comments'), null, 'id');

        $this->assertSame('Looks good overall', $comments[$plain['id']]['body']);
        $this->assertNull($comments[$plain['id']]['annotation']);
        $this->assertTrue($comments[$plain['id']]['can_edit']);

        $listed = $comments[$annotated['id']];
        $this->assertSame('Is this still right?', $listed['body']);
        $this->assertSame('bob', $listed['author']['first_name']);
        $this->assertArrayNotHasKey('email', $listed['author']);
        $this->assertSame(0, $listed['reply_count']);
        $this->assertFalse($listed['can_edit']);
        $this->assertFalse($listed['can_delete']);
        $this->assertSame('viewer-1', $listed['annotation']['viewer_id']);
        $this->assertSame(2, $listed['annotation']['page_index']);
        $this->assertSame(140.5, $listed['annotation']['bounds'][0]['y']);
        $this->assertSame('#FFDF56', $listed['annotation']['style']['color']);
    }

    public function test_new_comments_and_replies_are_recorded_as_activities(): void
    {
        $this->withHeader('User-Agent', 'Docnalyze test');
        $comment = $this->comment($this->owner);
        $this->reply($this->reader, $comment['id']);

        $this->actAs($this->owner)->patchJson($this->url("comments/{$comment['id']}"), ['body' => 'Changed'])->assertOk();
        $this->deleteJson($this->url("comments/{$comment['id']}"))->assertNoContent();
        $this->em()->clear();

        $activities = $this->em()->getRepository(Activity::class)->findBy([], ['id' => 'ASC']);

        $this->assertSame(
            [$this->owner->getId(), $this->reader->getId()],
            array_map(fn (Activity $activity): string => $activity->getUser()->getId(), $activities),
        );
        foreach ($activities as $activity) {
            $this->assertSame(ActivityType::FileCommented, $activity->getType());
            $this->assertSame($this->file->getId(), $activity->getItem()->getId());
            $this->assertNull($activity->getTargetUser());
            $this->assertSame('127.0.0.1', $activity->getIpAddress());
            $this->assertSame('Docnalyze test', $activity->getUserAgent());
        }

        $this->getJson('/api/files/recent')->assertOk()
            ->assertJsonPath('files.0.id', $this->file->getId())
            ->assertJsonPath('files.0.last_activity.type', 'commented');
    }

    public function test_an_annotation_cannot_be_saved_twice(): void
    {
        $data = ['body' => 'Hi', 'annotation' => $this->annotation()];
        $this->comment($this->reader, $data);

        $this->postJson($this->url('comments'), $data)->assertConflict();

        $this->assertSame(1, $this->rowsOf(FileComment::class));
        $this->assertSame(1, $this->rowsOf(Activity::class));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalidAnnotations')]
    public function test_invalid_annotations_are_refused(array $overrides, string $field): void
    {
        $this->actAs($this->reader)->postJson($this->url('comments'), ['body' => 'Hi', 'annotation' => $this->annotation($overrides)])
            ->assertJsonValidationErrors("annotation.{$field}");

        $this->assertSame(0, $this->rowsOf(FileComment::class));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidAnnotations(): array
    {
        return [
            'no viewer ID' => [['viewer_id' => null], 'viewer_id'],
            'unknown type' => [['type' => 'stamp'], 'type'],
            'negative page' => [['page_index' => -1], 'page_index'],
            'no bounds' => [['bounds' => []], 'bounds'],
            'empty rectangle' => [['bounds' => [['x' => 1, 'y' => 1, 'width' => 0, 'height' => 5]]], 'bounds'],
            'text as a coordinate' => [['bounds' => [['x' => '1', 'y' => 1, 'width' => 5, 'height' => 5]]], 'bounds'],
            'color with CSS' => [['style' => ['color' => 'url(https://example.com)']], 'style.color'],
            'unknown style' => [['style' => ['color' => '#fff', 'onclick' => 'x']], 'style'],
        ];
    }

    public function test_empty_comments_and_changes_are_refused(): void
    {
        $comment = $this->comment($this->reader);

        $this->postJson($this->url('comments'), ['body' => ' '])->assertJsonValidationErrors('body');
        $this->postJson($this->url('comments'), ['body' => 'Hi', 'annotation' => []])->assertJsonValidationErrors('annotation.viewer_id');
        $this->patchJson($this->url("comments/{$comment['id']}"), [])->assertJsonValidationErrors('body');

        $this->assertSame(1, $this->rowsOf(FileComment::class));
    }

    public function test_users_without_access_to_the_file_find_nothing(): void
    {
        $comment = $this->annotate($this->reader);
        $reply = $this->reply($this->reader, $comment['id']);
        $this->unshare($this->reader);

        foreach ([$this->stranger, $this->reader] as $user) {
            $this->actAs($user)->getJson($this->url('comments'))->assertNotFound();
            $this->getJson($this->url("comments?parent_id={$comment['id']}"))->assertNotFound();
            $this->postJson($this->url('comments'), ['body' => 'Hi'])->assertNotFound();
            $this->postJson($this->url('comments'), ['body' => 'Hi', 'parent_id' => $comment['id']])->assertNotFound();
            foreach ([$comment, $reply] as $item) {
                $this->patchJson($this->url("comments/{$item['id']}"), ['body' => 'Hi'])->assertNotFound();
                $this->deleteJson($this->url("comments/{$item['id']}"))->assertNotFound();
            }
        }

        $this->assertSame(1, $this->rowsOf(FileAnnotation::class));
        $this->assertSame(2, $this->rowsOf(FileComment::class));
    }

    public function test_a_comment_is_not_reachable_through_another_file(): void
    {
        $comment = $this->annotate($this->reader);
        $ownFile = $this->createFile($this->reader);
        $url = "/api/files/{$ownFile->getId()}/comments";

        $this->actAs($this->reader)->getJson("{$url}?parent_id={$comment['id']}")->assertNotFound();
        $this->postJson($url, ['body' => 'Hi', 'parent_id' => $comment['id']])->assertNotFound();
        $this->patchJson("{$url}/{$comment['id']}", ['body' => 'Hi'])->assertNotFound();
        $this->deleteJson("{$url}/{$comment['id']}")->assertNotFound();
    }

    public function test_only_the_author_changes_a_comment(): void
    {
        $comment = $this->annotate($this->reader);
        $url = $this->url("comments/{$comment['id']}");

        $this->actAs($this->owner)->patchJson($url, ['body' => 'hijacked'])->assertNotFound();
        $this->deleteJson($url)->assertNotFound();

        $edited = $this->actAs($this->reader)->patchJson($url, ['body' => 'Changed'])->assertOk()
            ->assertJsonPath('comment.body', 'Changed')
            ->assertJsonPath('comment.annotation', $comment['annotation']);
        $this->assertNotNull($edited->json('comment.edited_at'));
    }

    public function test_an_annotation_cannot_be_changed_even_by_its_author(): void
    {
        $comment = $this->annotate($this->reader);
        $reply = $this->comment($this->reader, ['parent_id' => $comment['id'], 'annotation' => $this->annotation()]);
        Event::fake([FileCommentChanged::class]);
        $change = ['page_index' => 1, 'style' => ['color' => '#000000']];

        foreach ([$comment, $reply] as $item) {
            foreach ([['annotation' => $change], ['body' => 'Changed', 'annotation' => $change], ['body' => 'Changed', 'annotation' => null]] as $data) {
                $this->patchJson($this->url("comments/{$item['id']}"), $data)->assertJsonValidationErrors('annotation');
            }
        }
        $this->em()->clear();

        $this->getJson($this->url('comments'))
            ->assertJsonPath('comments.0.body', $comment['body'])
            ->assertJsonPath('comments.0.annotation', $comment['annotation'])
            ->assertJsonPath('comments.0.reply_annotations.0.annotation', $reply['annotation']);
        Event::assertNotDispatched(FileCommentChanged::class);
    }

    public function test_replies_are_counted_and_loaded_separately(): void
    {
        $comment = $this->comment($this->reader);
        $this->reply($this->owner, $comment['id'], 'First');
        $reply = $this->reply($this->reader, $comment['id'], 'Second');

        $this->getJson($this->url('comments'))->assertJsonPath('comments.0.reply_count', 2)->assertJsonCount(1, 'comments');
        $this->getJson($this->url("comments?parent_id={$comment['id']}"))
            ->assertJsonPath('comments.*.body', ['Second', 'First'])
            ->assertJsonPath('comments.*.can_delete', [true, false]);

        // Replies have no replies.
        $this->getJson($this->url("comments?parent_id={$reply['id']}"))->assertNotFound();
        $this->postJson($this->url('comments'), ['body' => 'Hi', 'parent_id' => $reply['id']])->assertNotFound();
    }

    public function test_a_reply_can_have_an_annotation_of_its_own(): void
    {
        $comment = $this->annotate($this->reader);
        $this->reply($this->reader, $comment['id'], 'Plain');
        $reply = $this->comment($this->owner, ['parent_id' => $comment['id'], 'body' => 'See here', 'annotation' => $this->annotation(['viewer_id' => 'reply-mark'])]);
        $this->assertSame('reply-mark', $reply['annotation']['viewer_id']);
        $this->em()->clear();

        $this->getJson($this->url('comments'))->assertJsonCount(1, 'comments')->assertJsonPath('comments.0.annotation.id', $comment['annotation']['id']);
        $replies = array_column($this->getJson($this->url("comments?parent_id={$comment['id']}"))->json('comments'), null, 'body');
        $this->assertNull($replies['Plain']['annotation']);
        $this->assertSame($reply['annotation']['id'], $replies['See here']['annotation']['id']);

        $url = $this->url("comments/{$reply['id']}");
        $this->actAs($this->owner)->deleteJson($url)->assertNoContent();
        $this->assertSame(1, $this->rowsOf(FileAnnotation::class));
    }

    public function test_the_annotations_of_replies_are_listed_with_the_comments_but_not_the_replies(): void
    {
        $comment = $this->annotate($this->reader);
        $plain = $this->comment($this->reader);
        $this->reply($this->owner, $comment['id'], 'Plain reply');
        $reply = $this->comment($this->owner, ['parent_id' => $comment['id'], 'body' => 'Secret until shown', 'annotation' => $this->annotation()]);
        $this->em()->clear();

        $expected = ['reply_id' => $reply['id'], 'can_edit' => true, 'can_delete' => true, 'annotation' => $reply['annotation']];
        $response = $this->actAs($this->owner)->getJson($this->url('comments'))->assertOk()->assertDontSee('Secret until shown');
        $comments = array_column($response->json('comments'), null, 'id');
        $this->assertEquals([$expected], $comments[$comment['id']]['reply_annotations']);
        $this->assertSame([], $comments[$plain['id']]['reply_annotations']);

        // Changing the comment keeps them, and another user may not change them.
        $this->actAs($this->reader)->patchJson($this->url("comments/{$comment['id']}"), ['body' => 'Changed'])->assertOk()
            ->assertJsonPath('comment.reply_annotations.0.reply_id', $reply['id'])
            ->assertJsonPath('comment.reply_annotations.0.can_edit', false);
    }

    public function test_comments_and_replies_are_listed_last_written_or_edited_first(): void
    {
        $parent = $this->comment($this->reader, ['body' => 'Parent']);
        $this->setDates($parent, '2026-01-01 09:00:00');

        foreach ([[], ['parent_id' => $parent['id']]] as $data) {
            $this->setDates($this->comment($this->reader, ['body' => 'Edited last', ...$data]), '2026-01-01 10:00:00', '2026-01-01 13:00:00');
            $this->setDates($this->comment($this->reader, ['body' => 'Older', ...$data]), '2026-01-01 11:00:00');
            $this->setDates($this->comment($this->reader, ['body' => 'Newer', ...$data]), '2026-01-01 12:00:00');
        }

        $this->getJson($this->url('comments'))->assertJsonPath('comments.*.body', ['Edited last', 'Newer', 'Older', 'Parent']);
        $this->getJson($this->url("comments?parent_id={$parent['id']}"))->assertJsonPath('comments.*.body', ['Edited last', 'Newer', 'Older']);
    }

    /**
     * @param  array<string, mixed>  $comment
     */
    private function setDates(array $comment, string $createdAt, ?string $editedAt = null): void
    {
        $this->em()->getConnection()->update('file_comments', ['created_at' => $createdAt, 'edited_at' => $editedAt], ['id' => $comment['id']]);
    }

    public function test_only_its_author_changes_or_deletes_a_reply(): void
    {
        $comment = $this->comment($this->reader);
        $reply = $this->reply($this->owner, $comment['id']);
        $url = $this->url("comments/{$reply['id']}");

        $this->actAs($this->reader)->patchJson($url, ['body' => 'hijacked'])->assertNotFound();
        $this->deleteJson($url)->assertNotFound();

        $this->actAs($this->owner)->patchJson($url, ['body' => 'Changed'])->assertOk()->assertJsonPath('comment.body', 'Changed');
        $this->deleteJson($url)->assertNoContent();
        $this->assertSame(1, $this->rowsOf(FileComment::class));
    }

    public function test_deleting_a_comment_removes_its_annotation_and_everyones_replies(): void
    {
        $comment = $this->annotate($this->reader);
        $this->reply($this->reader, $comment['id']);
        $this->comment($this->owner, ['parent_id' => $comment['id'], 'annotation' => $this->annotation()]);
        $other = $this->annotate($this->owner);
        $this->reply($this->reader, $other['id']);

        $this->actAs($this->reader)->deleteJson($this->url("comments/{$comment['id']}"))->assertNoContent();

        $this->getJson($this->url('comments'))->assertJsonPath('comments.*.id', [$other['id']])->assertJsonPath('comments.0.reply_count', 1);
        $this->assertSame(1, $this->rowsOf(FileAnnotation::class));
        $this->assertSame(2, $this->rowsOf(FileComment::class));
    }

    public function test_deleting_the_last_reply_keeps_the_comment(): void
    {
        $comment = $this->annotate($this->reader);
        $reply = $this->reply($this->owner, $comment['id']);

        $this->deleteJson($this->url("comments/{$reply['id']}"))->assertNoContent();

        $this->getJson($this->url('comments'))->assertJsonPath('comments.*.id', [$comment['id']]);
        $this->assertSame(1, $this->rowsOf(FileAnnotation::class));
    }

    public function test_the_owner_deletes_but_cannot_change_what_someone_without_access_left(): void
    {
        $comment = $this->annotate($this->reader);
        $ownComment = $this->comment($this->owner);
        $reply = $this->reply($this->reader, $ownComment['id']);
        $this->unshare($this->reader);

        $listed = array_column($this->actAs($this->owner)->getJson($this->url('comments'))->json('comments'), null, 'id')[$comment['id']];
        $this->assertFalse($listed['can_edit']);
        $this->assertTrue($listed['can_delete']);

        foreach ([$comment, $reply] as $item) {
            $this->patchJson($this->url("comments/{$item['id']}"), ['body' => 'changed'])->assertNotFound();
            $this->deleteJson($this->url("comments/{$item['id']}"))->assertNoContent();
        }
        $this->assertSame(1, $this->rowsOf(FileComment::class));
    }

    public function test_other_readers_cannot_delete_what_someone_without_access_left(): void
    {
        $comment = $this->comment($this->reader);
        $this->unshare($this->reader);
        $this->share($this->file, $this->stranger);

        $this->actAs($this->stranger)->deleteJson($this->url("comments/{$comment['id']}"))->assertNotFound();
    }

    public function test_only_the_author_deletes_once_the_file_is_shared_with_them_again(): void
    {
        $comment = $this->comment($this->reader);
        $this->unshare($this->reader);
        $this->share($this->file, $this->reader);

        $this->actAs($this->owner)->deleteJson($this->url("comments/{$comment['id']}"))->assertNotFound();
        $this->actAs($this->reader)->deleteJson($this->url("comments/{$comment['id']}"))->assertNoContent();
    }

    public function test_deleting_everything_on_a_file_leaves_other_files_alone(): void
    {
        $comment = $this->annotate($this->reader);
        $this->reply($this->owner, $comment['id']);
        $otherFile = $this->createFile($this->owner);
        $this->actAs($this->owner)->postJson("/api/files/{$otherFile->getId()}/comments", ['body' => 'Hi', 'annotation' => $this->annotation()])->assertCreated();

        $this->app->make(FileCommentService::class)->deleteAllOn($this->file);

        $this->assertSame(1, $this->rowsOf(FileAnnotation::class));
        $this->assertSame(1, $this->rowsOf(FileComment::class));
    }

    public function test_every_change_is_broadcast_to_everyone_with_access_except_the_tab_that_made_it(): void
    {
        Event::fake([FileCommentChanged::class]);
        $this->withHeader('X-Socket-ID', '1234.5678');

        $comment = $this->annotate($this->reader);
        $url = $this->url("comments/{$comment['id']}");
        $this->patchJson($url, ['body' => 'Changed'])->assertOk();
        $reply = $this->reply($this->reader, $comment['id']);
        $this->deleteJson($this->url("comments/{$reply['id']}"))->assertNoContent();
        $this->deleteJson($url)->assertNoContent();

        $events = Event::dispatched(FileCommentChanged::class)->flatten();
        $this->assertSame(
            [[$comment['id'], null], [$comment['id'], null], [$reply['id'], $comment['id']], [$reply['id'], $comment['id']], [$comment['id'], null]],
            $events->map(fn (FileCommentChanged $event): array => [$event->broadcastWith()['comment_id'], $event->broadcastWith()['parent_id']])->all(),
        );
        foreach ($events as $event) {
            $this->assertEqualsCanonicalizing(
                ['private-users.'.$this->owner->getId(), 'private-users.'.$this->reader->getId()],
                array_column($event->broadcastOn(), 'name'),
            );
            $this->assertSame('file.comment', $event->broadcastAs());
            $this->assertSame($this->file->getId(), $event->broadcastWith()['file_id']);
            $this->assertSame('1234.5678', $event->socket);
        }
    }

    public function test_refused_changes_are_not_broadcast(): void
    {
        $comment = $this->annotate($this->reader);
        Event::fake([FileCommentChanged::class]);

        $this->actAs($this->owner)->patchJson($this->url("comments/{$comment['id']}"), ['body' => 'Hi'])->assertNotFound();
        $this->deleteJson($this->url("comments/{$comment['id']}"))->assertNotFound();
        $this->actAs($this->stranger)->postJson($this->url('comments'), ['body' => 'Hi'])->assertNotFound();

        Event::assertNotDispatched(FileCommentChanged::class);
    }

    public function test_a_change_is_saved_when_it_cannot_be_broadcast(): void
    {
        Event::listen(FileCommentChanged::class, fn () => throw new RuntimeException('The WebSocket server is down.'));

        $this->comment($this->reader);

        $this->assertSame(1, $this->rowsOf(FileComment::class));
    }
}
