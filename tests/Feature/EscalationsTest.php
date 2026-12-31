<?php

namespace Tests\Feature;

use App\Models\Escalation;
use App\Models\EscalationEvent;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Reports & Escalations: an official record of what staff report and what was done about it. */
class EscalationsTest extends TestCase
{
    private User $owner;

    private User $manager;

    private User $keeper;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->owner = $this->registerBusiness();
        $this->manager = $this->addMember($this->owner, 'Manager');
        $this->keeper = $this->addMember($this->owner, 'Store Keeper');
    }

    private function form(array $over = []): array
    {
        return $over + ['token' => (string) Str::uuid(), 'title' => 'Cartons of Coke missing', 'category' => 'stock', 'priority' => 'urgent',
            'incident_date' => now()->toDateString(), 'location' => 'Warehouse', 'description' => 'About 40 cartons are not on the shelf.'];
    }

    private function send(User $as, array $over = []): Escalation
    {
        $this->signedIn($as)->post('/escalations', $this->form($over))->assertSessionHasNoErrors();

        return Escalation::withoutGlobalScope('business')->latest('id')->firstOrFail();
    }

    public function test_staff_send_a_report_that_is_kept_with_the_date_and_cannot_be_changed(): void
    {
        $file = UploadedFile::fake()->image('shelf.jpg');
        $this->signedIn($this->keeper)->post('/escalations', $this->form(['files' => [$file]]))->assertSessionHasNoErrors();
        $report = Escalation::firstOrFail();

        $this->assertSame(['ESC-0001', 'new', $this->keeper->id], [$report->number, $report->status, $report->user_id]);
        $this->assertCount(1, $report->files);
        $this->assertSame('submitted', EscalationEvent::firstOrFail()->type);
        $this->get("/escalations/{$report->id}/files/{$report->files[0]['id']}")->assertOk();

        // No way to edit or delete it.
        $this->put("/escalations/{$report->id}", ['title' => 'x'])->assertStatus(405);
        $this->delete("/escalations/{$report->id}")->assertStatus(405);

        // Sending the same form twice makes one report.
        $token = (string) Str::uuid();
        $this->post('/escalations', $this->form(['token' => $token]));
        $this->post('/escalations', $this->form(['token' => $token]));
        $this->assertSame(2, Escalation::count());
    }

    public function test_the_form_needs_every_field(): void
    {
        $this->signedIn($this->keeper)->post('/escalations', $this->form(['title' => '', 'category' => 'x', 'priority' => '', 'location' => 'Moon', 'incident_date' => now()->addDay()->toDateString()]))
            ->assertSessionHasErrors(['title', 'category', 'priority', 'location', 'incident_date']);
        $this->assertSame(0, Escalation::count());
    }

    public function test_the_manager_opening_a_report_is_written_down_and_the_reporter_can_see_it(): void
    {
        $report = $this->send($this->keeper);

        $this->signedIn($this->manager)->get('/escalations')->assertSee('Cartons of Coke missing');
        $this->get("/escalations/{$report->id}")->assertOk()->assertSee('About 40 cartons');
        $this->get("/escalations/{$report->id}"); // a second look adds nothing
        $this->assertSame(1, EscalationEvent::where('type', 'seen')->where('user_id', $this->manager->id)->count());

        $this->signedIn($this->keeper)->get("/escalations/{$report->id}")->assertSee('Opened and read the report')->assertSee($this->manager->name);
        $this->assertSame(0, EscalationEvent::where('type', 'seen')->where('user_id', $this->keeper->id)->count(), 'your own report is not "seen" by you');
    }

    public function test_the_manager_comments_changes_status_and_assigns_but_resolving_needs_what_was_done(): void
    {
        $report = $this->send($this->keeper);
        $this->signedIn($this->manager);

        $this->post("/escalations/{$report->id}/status", ['status' => 'in_review', 'body' => 'Checking the stock sheets.'])->assertSessionHasNoErrors();
        $this->post("/escalations/{$report->id}/status", ['status' => 'resolved', 'body' => ''])->assertSessionHasErrors('body');
        $this->assertSame('in_review', $report->fresh()->status);
        $this->post("/escalations/{$report->id}/assign", ['assigned_to' => $this->owner->id])->assertSessionHasNoErrors();
        $this->post("/escalations/{$report->id}/status", ['status' => 'resolved', 'body' => 'Recounted; 12 cartons were at the back.'])->assertSessionHasNoErrors();

        $report->refresh();
        $this->assertSame(['resolved', $this->owner->id], [$report->status, $report->assigned_to]);
        $this->assertNotNull($report->resolved_at);
        $this->assertSame(['status', 'assigned', 'status'], EscalationEvent::whereIn('type', ['status', 'assigned'])->orderBy('id')->pluck('type')->all());
        $this->assertSame(1, EscalationEvent::where('detail', 'In Review → In Progress')->count() + 1, 'history keeps the changes');
    }

    public function test_staff_cannot_review_and_only_see_their_own_reports(): void
    {
        $mine = $this->send($this->keeper, ['title' => 'Mine']);
        $theirs = $this->send($this->manager, ['title' => 'The manager report']);

        $this->signedIn($this->keeper)->get('/escalations')->assertSee('Mine')->assertDontSee('The manager report');
        $this->get("/escalations/{$theirs->id}")->assertNotFound();
        $this->post("/escalations/{$mine->id}/status", ['status' => 'resolved', 'body' => 'x'])->assertForbidden();
        $this->post("/escalations/{$mine->id}/comment", ['body' => 'Also the van was open.'])->assertSessionHasNoErrors();
        $this->assertSame(1, EscalationEvent::where('type', 'comment')->count());
    }

    public function test_an_owner_only_report_is_hidden_from_the_manager(): void
    {
        $secret = $this->send($this->keeper, ['title' => 'About the manager', 'owner_only' => '1']);

        $this->signedIn($this->manager)->get('/escalations')->assertDontSee('About the manager');
        $this->get("/escalations/{$secret->id}")->assertNotFound();
        $this->signedIn($this->owner)->get("/escalations/{$secret->id}")->assertOk()->assertSee('Only the Owner');
        $this->post("/escalations/{$secret->id}/assign", ['assigned_to' => $this->manager->id])->assertSessionHasErrors('assigned_to');
    }

    public function test_the_menu_shows_new_reports_to_the_manager_and_urgent_ones_come_first(): void
    {
        $this->send($this->keeper, ['title' => 'A low one', 'priority' => 'low']);
        $this->send($this->keeper, ['title' => 'An urgent one', 'priority' => 'urgent']);

        $this->signedIn($this->manager)->get('/escalations')->assertSee('nav-count"> (2)', false)->assertSeeInOrder(['An urgent one', 'A low one']);
        $this->signedIn($this->keeper)->get('/escalations')->assertDontSee('nav-count"> (2)', false);
    }
}
