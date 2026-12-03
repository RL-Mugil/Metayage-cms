<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Document;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Server paging, sorting and search for the Tasks and Documents lists (the pages used to cap at 25 / 50 and filter in the browser). */
class ListingPagingTest extends TestCase
{
    use RefreshDatabase;

    private User $partner;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->partner = User::create(['name' => 'Partner', 'email' => 'p@list.test', 'password' => bcrypt('password'), 'role' => 'partner', 'status' => 'Active']);
        $client = Client::create(['client_code' => '995M', 'client_type' => 'organization', 'legal_name' => 'Chi Labs', 'company_name' => 'Chi Labs', 'nationality' => 'India', 'status' => 'Active']);
        $this->project = Project::create(['client_id' => $client->id, 'project_name' => 'Chi case', 'project_code' => 'PRJ-995M001INPRV', 'docket_number' => '995M001INPRV',
            'project_type' => 'Patent', 'service_code' => 'PRV', 'patent_office_code' => 'IN', 'status' => 'In Progress']);
    }

    public function test_tasks_page_sort_and_search_come_from_the_server(): void
    {
        foreach (range(1, 30) as $n) {
            Task::create(['project_id' => $this->project->id, 'title' => sprintf('Task %02d', $n), 'assignee_id' => $this->partner->id, 'priority' => $n % 2 ? 'High' : 'Low',
                'status' => $n <= 10 ? 'Completed' : 'Pending', 'due_date' => now()->addDays($n)]);
        }
        Sanctum::actingAs($this->partner);

        $page = $this->getJson('/api/tasks?per_page=10&page=2&sort_by=title&sort_dir=desc')->assertOk();
        $this->assertSame(30, $page->json('total'));
        $this->assertSame(3, $page->json('last_page'));
        $this->assertSame(['Task 20', 'Task 19', 'Task 18'], array_slice(array_column($page->json('data'), 'title'), 0, 3));   // page 2 of the descending list

        $this->assertSame(20, $this->getJson('/api/tasks?status=Pending&per_page=50')->json('total'));
        $this->assertSame(1, $this->getJson('/api/tasks?search=Task%2007')->json('total'));
        foreach (['project', 'assignee', 'priority', 'status', 'due_date', 'owner', 'nonsense'] as $by) {
            $this->getJson("/api/tasks?sort_by={$by}&per_page=5")->assertOk();      // every whitelisted sort runs; an unknown one falls back
        }
        $id = Task::where('title', 'Task 05')->value('id');
        $this->getJson("/api/tasks/{$id}")->assertOk()->assertJsonPath('title', 'Task 05');
    }

    public function test_documents_list_searches_sorts_and_counts_folders(): void
    {
        foreach ([['Alpha.pdf', 'General', 300], ['Beta.pdf', 'Patents', 100], ['Gamma.docx', 'Patents', 200]] as [$name, $folder, $size]) {
            Document::create(['file_name' => $name, 'file_type' => pathinfo($name, PATHINFO_EXTENSION), 'file_size' => $size, 'category' => $folder, 'storage_path' => "documents/{$name}",
                'current_version' => 1, 'uploaded_by_id' => $this->partner->id]);
        }
        Sanctum::actingAs($this->partner);

        $all = $this->getJson('/api/documents?sort_by=size&sort_dir=asc')->assertOk();
        $this->assertSame(['Beta.pdf', 'Gamma.docx', 'Alpha.pdf'], array_column($all->json('data'), 'name'));
        $this->assertEquals(['General' => 1, 'Patents' => 2], $all->json('folder_counts'));

        $filing = $this->getJson('/api/documents?folder=Patents&search=gamma')->assertOk();
        $this->assertSame(['Gamma.docx'], array_column($filing->json('data'), 'name'));
        $this->assertEquals(['General' => 1, 'Patents' => 2], $filing->json('folder_counts'));   // counts ignore the folder and search, so the sidebar stays stable
    }
}
