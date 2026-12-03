<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\DiscussionThread;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Support\ServiceExplainer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** What a client sees and can do with tasks: all of theirs shown, actions only on the ones that are theirs. */
class ClientTasksTest extends TestCase
{
    use RefreshDatabase;

    private User $client;

    private User $staff;

    private Project $project;

    private Task $firmTask;

    private Task $clientTask;

    private Task $otherClientsTask;

    protected function setUp(): void
    {
        parent::setUp();
        $this->staff = User::create(['name' => 'Engineer', 'email' => 'eng@tasks.test', 'password' => bcrypt('password'), 'role' => 'partner', 'status' => 'Active']);
        $this->client = User::create(['name' => 'Asha', 'email' => 'asha@tasks.test', 'password' => bcrypt('password'), 'role' => 'client', 'status' => 'Active']);
        $mine = Client::create(['client_code' => '960M', 'client_type' => 'organization', 'legal_name' => 'Mu Labs', 'company_name' => 'Mu Labs',
            'nationality' => 'India', 'status' => 'Active', 'portal_enabled' => true, 'portal_user_id' => $this->client->id]);
        $other = Client::create(['client_code' => '961M', 'client_type' => 'organization', 'legal_name' => 'Nu Inc', 'company_name' => 'Nu Inc', 'nationality' => 'India', 'status' => 'Active']);
        $this->project = Project::create(['client_id' => $mine->id, 'project_name' => 'Wireless charger', 'project_code' => 'PRJ-960M001INPRV', 'docket_number' => '960M001INPRV',
            'project_type' => 'Patent', 'service_code' => 'PRV', 'patent_office_code' => 'IN', 'status' => 'In Progress']);
        $theirs = Project::create(['client_id' => $other->id, 'project_name' => 'Other case', 'project_code' => 'PRJ-961M001INPRV', 'docket_number' => '961M001INPRV',
            'project_type' => 'Patent', 'service_code' => 'PRV', 'patent_office_code' => 'IN', 'status' => 'In Progress']);

        $this->firmTask = Task::create(['project_id' => $this->project->id, 'title' => 'Upload Grant Order — 960M001INPRV', 'assignee_id' => $this->staff->id, 'priority' => 'Normal',
            'status' => 'Not Started', 'description' => 'internal: chase the registry', 'tags' => ['required_document_category' => 'grant_order', 'context_label' => 'Grant Order']]);
        $this->clientTask = Task::create(['project_id' => $this->project->id, 'title' => 'Send signed power of attorney', 'assignee_id' => $this->staff->id, 'priority' => 'Normal',
            'status' => 'Pending', 'owner' => 'client', 'description' => 'Please sign and upload the POA.']);
        $this->otherClientsTask = Task::create(['project_id' => $theirs->id, 'title' => 'Not for this client', 'assignee_id' => $this->staff->id, 'priority' => 'Normal', 'status' => 'Pending', 'owner' => 'client']);
    }

    public function test_client_sees_every_task_on_their_cases_but_only_the_safe_view(): void
    {
        Sanctum::actingAs($this->client);
        $rows = collect($this->getJson('/api/tasks')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame([$this->firmTask->id, $this->clientTask->id], $rows->keys()->sort()->values()->all());   // not the other client's
        $firm = $rows[$this->firmTask->id];
        $this->assertSame('firm', $firm['owner']);
        $this->assertSame('Grant Order', $firm['document_label']);
        $this->assertNull($firm['description']);                    // internal working never leaves
        $this->assertArrayNotHasKey('assignee', $firm);
        $this->assertArrayNotHasKey('assignee_id', $firm);
        $this->assertSame('Provisional patent application', $firm['service']['label']);
        $this->assertSame('client', $rows[$this->clientTask->id]['owner']);
        $this->assertSame('Please sign and upload the POA.', $rows[$this->clientTask->id]['description']);
    }

    public function test_client_cannot_edit_a_task_and_can_act_only_on_their_own(): void
    {
        Sanctum::actingAs($this->client);
        $this->putJson("/api/tasks/{$this->firmTask->id}", ['status' => 'Completed'])->assertForbidden();
        $this->postJson('/api/tasks', ['project_id' => $this->project->id, 'title' => 'x', 'priority' => 'Normal'])->assertForbidden();

        $this->postJson("/api/tasks/{$this->firmTask->id}/client-action", ['action' => 'done'])->assertForbidden();   // it is ours
        $this->postJson("/api/tasks/{$this->otherClientsTask->id}/client-action", ['action' => 'done'])->assertNotFound();   // not theirs at all

        $this->postJson("/api/tasks/{$this->clientTask->id}/client-action", ['action' => 'upload'])->assertStatus(422);   // nothing attached
        $this->postJson("/api/tasks/{$this->clientTask->id}/client-action", ['action' => 'done', 'note' => 'signed copy emailed'])
            ->assertOk()->assertJsonPath('status', 'Review');
        $this->assertSame('Review', $this->clientTask->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $this->client->id, 'action' => 'client_task_done', 'subject_id' => $this->clientTask->id]);
    }

    public function test_client_can_request_the_grant_order_and_ask_for_a_date(): void
    {
        Sanctum::actingAs($this->client);
        $this->postJson('/api/client-hub/comment', ['kind' => 'document', 'ref' => 'Grant Order', 'project_id' => $this->project->id,
            'message' => 'Please share the Grant Order for Provisional patent application (960M001INPRV).'])->assertCreated();
        $this->postJson('/api/client-hub/comment', ['kind' => 'deadline_request', 'ref' => 'Upload Grant Order', 'project_id' => $this->project->id,
            'message' => 'Could we agree a date?'])->assertCreated();

        $this->assertDatabaseHas('discussion_threads', ['title' => 'Document requested for Grant Order', 'project_id' => $this->project->id]);
        $this->assertDatabaseHas('discussion_threads', ['title' => 'Deadline request for Upload Grant Order']);
        $this->assertSame(2, DiscussionThread::count());
    }

    public function test_service_codes_are_explained_in_plain_words(): void
    {
        $this->assertSame('Renewal (annual fee)', ServiceExplainer::fromDocket('940M002NZRNF620')['label']);
        $this->assertSame('New Zealand', ServiceExplainer::fromDocket('940M002NZRNF620')['office']);
        $this->assertSame('Provisional patent application', ServiceExplainer::fromDocket('269M139INPRV')['label']);
        $this->assertSame('Provisional patent application', ServiceExplainer::fromDocket('A97M001INPRV')['label']);
        $this->assertNull(ServiceExplainer::fromDocket('940002NZFEF042'));    // older UIN without the client letter: not guessed
        $this->assertNull(ServiceExplainer::fromDocket(null));
    }
}
