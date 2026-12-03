<?php

namespace Tests\Feature;

use App\Models\DiscussionMessage;
use App\Models\User;
use App\Support\Notifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The merged conversation list, replies, and the notification groups (Payments gets its own). */
class ChatConversationsTest extends TestCase
{
    use RefreshDatabase;

    private User $asha;

    private User $ravi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->asha = User::create(['name' => 'Asha Rao', 'email' => 'asha@chat.test', 'password' => bcrypt('password'), 'role' => 'partner', 'status' => 'Active']);
        $this->ravi = User::create(['name' => 'Ravi Kumar', 'email' => 'ravi@chat.test', 'password' => bcrypt('password'), 'role' => 'manager', 'status' => 'Active']);
    }

    public function test_the_list_merges_dms_and_groups_with_last_message_unread_and_search(): void
    {
        Sanctum::actingAs($this->asha);
        $dm = $this->postJson("/api/dm/open/{$this->ravi->id}")->assertOk()->json('thread_id');
        $this->postJson("/api/discussions", ['title' => 'Q4 filing plan', 'tag' => 'General', 'message' => 'Kick-off notes'])->assertSuccessful();

        Sanctum::actingAs($this->ravi);
        $this->postJson("/api/threads/{$dm}/chat", ['content' => 'Can you check the FER draft?'])->assertCreated();
        $this->postJson("/api/threads/{$dm}/chat", ['content' => 'Thanks!'])->assertCreated();

        Sanctum::actingAs($this->asha);
        $all = $this->getJson('/api/conversations')->assertOk();
        $this->assertSame(2, $all->json('total'));
        $this->assertSame(2, $all->json('unread_total'));                       // Ravi's two messages
        $first = $all->json('data.0');                                           // newest activity first: the DM
        $this->assertSame('dm', $first['kind']);
        $this->assertSame('Ravi Kumar', $first['title']);
        $this->assertSame('Thanks!', $first['last']['text']);
        $this->assertFalse($first['last']['mine']);
        $this->assertSame(2, $first['unread']);

        $this->assertSame(['group'], array_unique(array_column($this->getJson('/api/conversations?filter=groups')->json('data'), 'kind')));
        $this->assertSame(1, $this->getJson('/api/conversations?filter=unread')->json('total'));
        $this->assertSame(1, $this->getJson('/api/conversations?q=thanks')->json('total'));          // search reads the last message too
        $this->assertSame(1, $this->getJson('/api/conversations?q=q4%20filing')->json('total'));      // ... and the title
        $this->assertSame(0, $this->getJson('/api/conversations?q=fer%20draft')->json('total'));      // an earlier message is not searched
        $this->assertSame(1, $this->getJson('/api/chat/unread-count')->assertOk()->json('count') > 0 ? 1 : 0);

        // Reading it clears the badge.
        $this->postJson("/api/threads/{$dm}/chat/read", [])->assertOk();
        $this->assertSame(0, $this->getJson('/api/conversations?filter=unread')->json('total'));
    }

    public function test_a_reply_quotes_a_message_of_the_same_conversation_only(): void
    {
        Sanctum::actingAs($this->asha);
        $dm = $this->postJson("/api/dm/open/{$this->ravi->id}")->json('thread_id');
        $other = $this->postJson('/api/discussions', ['title' => 'Other', 'tag' => 'General', 'message' => 'hello'])->json('id');
        $first = $this->postJson("/api/threads/{$dm}/chat", ['content' => 'Original question'])->assertCreated()->json('id');

        Sanctum::actingAs($this->ravi);
        $reply = $this->postJson("/api/threads/{$dm}/chat", ['content' => 'Here is the answer', 'reply_to_id' => $first])->assertCreated()->json();
        $this->assertSame($first, $reply['reply_to']['id']);
        $this->assertSame('Asha Rao', $reply['reply_to']['author']);
        $this->assertSame('Original question', $reply['reply_to']['snippet']);

        $foreign = DiscussionMessage::where('thread_id', $other)->value('id');
        $this->postJson("/api/threads/{$dm}/chat", ['content' => 'x', 'reply_to_id' => $foreign])->assertStatus(422);      // not in this conversation
    }

    public function test_notifications_have_a_payments_group_and_counts(): void
    {
        $now = now();
        $add = fn (string $type, string $title, ?string $url = null) => DB::table('ip_notifications')->insert(['user_id' => $this->asha->id, 'type' => $type, 'title' => $title,
            'description' => 'x', 'action_url' => $url, 'created_at' => $now, 'updated_at' => $now]);
        $add('payment_received', 'Payment received');
        $add('invoice', 'New invoice 940M001INPRV001');
        $add('approval', 'Quote waiting for approval');                       // an approval about a quote is a payments matter
        $add('approval', 'Leave request');                                    // an ordinary approval
        $add('docket_deadline', 'Deadline in 3 days');
        $add('direct_message', 'Ravi messaged you');
        $add('task_assigned', 'Task assigned');
        $add('something_else', 'Misc');

        Sanctum::actingAs($this->asha);
        $payments = $this->getJson('/api/notifications?category=payments')->assertOk();
        $this->assertSame(3, $payments->json('total'));
        $this->assertSame(['payments'], array_values(array_unique(array_column($payments->json('data'), 'category'))));
        $this->assertSame(1, $this->getJson('/api/notifications?category=approvals')->json('total'));
        $this->assertSame(1, $this->getJson('/api/notifications?category=deadlines')->json('total'));
        $this->assertSame(1, $this->getJson('/api/notifications?category=messages')->json('total'));
        $this->assertSame(1, $this->getJson('/api/notifications?category=tasks')->json('total'));
        $this->assertSame(1, $this->getJson('/api/notifications?category=system')->json('total'));
        $counts = $this->getJson('/api/notifications?per_page=2&page=2')->json('counts');
        $this->assertSame(8, $counts['all']);
        $this->assertSame(3, $counts['payments']);
        $this->assertSame('payments', Notifier::categoryFor('approval', 'Proforma approved'));
        $this->assertSame('deadlines', Notifier::categoryFor('renewal'));
    }
}
