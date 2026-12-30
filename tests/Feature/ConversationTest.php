<?php

namespace Tests\Feature;

use App\Entities\ChatMessage;
use App\Entities\Conversation;
use App\Entities\User;
use App\Http\Requests\Chat\SendMessageRequest;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshDoctrineSchema;
use Tests\TestCase;

class ConversationTest extends TestCase
{
    use RefreshDoctrineSchema;

    private User $user;

    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->createUser('jane@example.com');
        $this->stranger = $this->createUser('eve@example.com');
    }

    private function createUser(string $email): User
    {
        $user = new User(Str::before($email, '@'), 'Doe', $email, Hash::make('secret-password'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function actAs(User $user): static
    {
        return $this->withToken(auth('api')->login($user));
    }

    private function start(User $user, string $body = 'Where is the lease?'): string
    {
        return $this->actAs($user)->postJson('/api/conversations', ['body' => $body])->assertCreated()->json('conversation.id');
    }

    private function rows(string $entity): int
    {
        return $this->em()->getRepository($entity)->count([]);
    }

    public function test_conversation_routes_require_a_token(): void
    {
        $id = Str::uuid7();

        $this->getJson('/api/conversations')->assertUnauthorized();
        $this->postJson('/api/conversations', ['body' => 'Hi'])->assertUnauthorized();
        $this->getJson("/api/conversations/{$id}")->assertUnauthorized();
        $this->postJson("/api/conversations/{$id}/messages", ['body' => 'Hi'])->assertUnauthorized();
    }

    public function test_a_conversation_starts_with_its_first_message(): void
    {
        $response = $this->actAs($this->user)->postJson('/api/conversations', ['body' => "Where is\nthe lease?"])->assertCreated();

        $response->assertJsonPath('conversation.title', 'Where is the lease?')
            ->assertJsonPath('message.body', "Where is\nthe lease?")
            ->assertJsonPath('message.conversation_id', $response->json('conversation.id'));
        $this->assertSame(1, $this->rows(Conversation::class));
        $this->assertSame(1, $this->rows(ChatMessage::class));
    }

    public function test_a_long_first_message_is_shortened_in_the_title_only(): void
    {
        $body = str_repeat('é', SendMessageRequest::MAX_LENGTH);

        $response = $this->actAs($this->user)->postJson('/api/conversations', ['body' => $body])->assertCreated();

        $response->assertJsonPath('conversation.title', str_repeat('é', 79).'…')->assertJsonPath('message.body', $body);
    }

    public function test_a_conversation_is_opened_with_the_messages_sent_to_it_in_order(): void
    {
        $id = $this->start($this->user, 'First');
        $this->start($this->user, 'Another conversation');
        $this->postJson("/api/conversations/{$id}/messages", ['body' => 'Second'])->assertCreated()->assertJsonPath('message.body', 'Second');
        $this->postJson("/api/conversations/{$id}/messages", ['body' => 'Third'])->assertCreated();
        $this->em()->clear();

        $response = $this->getJson("/api/conversations/{$id}")->assertOk()->assertJsonPath('conversation.id', $id)->assertJsonPath('conversation.title', 'First');

        $this->assertSame(['First', 'Second', 'Third'], array_column($response->json('messages'), 'body'));
    }

    public function test_only_the_users_own_conversations_are_listed_last_written_in_first(): void
    {
        $older = $this->start($this->user);
        $this->makeOlder($older);
        $newer = $this->start($this->user);
        $this->start($this->stranger);

        $this->assertSame([$newer, $older], $this->listedFor($this->user));

        $this->makeOlder($newer);
        $this->postJson("/api/conversations/{$older}/messages", ['body' => 'Back to this'])->assertCreated();

        $this->assertSame([$older, $newer], $this->listedFor($this->user));
    }

    public function test_another_users_conversation_is_not_found_and_not_written_to(): void
    {
        $id = $this->start($this->user);

        $this->actAs($this->stranger)->getJson("/api/conversations/{$id}")->assertNotFound()->assertJsonPath('message', 'Conversation not found.');
        $this->postJson("/api/conversations/{$id}/messages", ['body' => 'Hi'])->assertNotFound();

        $this->assertSame(1, $this->rows(ChatMessage::class));
    }

    public function test_blank_and_too_long_messages_are_refused(): void
    {
        $id = $this->start($this->user);

        foreach (['/api/conversations', "/api/conversations/{$id}/messages"] as $url) {
            foreach ([null, '   ', ['Hi'], str_repeat('a', SendMessageRequest::MAX_LENGTH + 1)] as $body) {
                $this->postJson($url, ['body' => $body])->assertUnprocessable()->assertJsonValidationErrors('body');
            }
        }

        $this->assertSame(1, $this->rows(Conversation::class));
        $this->assertSame(1, $this->rows(ChatMessage::class));
    }

    /**
     * Make the conversation's last message one hour older, since times are saved in whole seconds.
     */
    private function makeOlder(string $conversationId): void
    {
        $this->em()->createQuery('UPDATE '.Conversation::class.' conversation SET conversation.lastMessageAt = :time WHERE conversation.id = :id')
            ->setParameter('time', new DateTimeImmutable('-1 hour'), Types::DATETIME_IMMUTABLE)->setParameter('id', $conversationId)->execute();
    }

    /**
     * @return list<string>
     */
    private function listedFor(User $user): array
    {
        $this->em()->clear();

        return array_column($this->actAs($user)->getJson('/api/conversations')->assertOk()->json('conversations'), 'id');
    }
}
