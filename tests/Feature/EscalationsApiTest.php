<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Escalation;
use App\Models\EscalationEvent;
use App\Models\Expense;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Reports & Escalations and expense approval, on the phone. */
class EscalationsApiTest extends TestCase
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
        auth()->logout();
    }

    private function phone(User $user): static
    {
        return $this->withToken(ApiToken::issue($user, 'Test phone'));
    }

    private function report(array $over = []): array
    {
        return $over + ['token' => (string) fake()->uuid(), 'title' => 'Cartons missing', 'category' => 'stock', 'priority' => 'urgent',
            'incident_date' => now()->toDateString(), 'location' => 'Warehouse', 'description' => 'About 40 cartons are gone.'];
    }

    public function test_a_report_sent_from_the_phone_is_seen_and_answered_by_the_manager(): void
    {
        $this->phone($this->keeper)->getJson('/api/v1/escalations/options')->assertOk()->assertJsonPath('locations.0', 'Warehouse');
        $id = $this->phone($this->keeper)->postJson('/api/v1/escalations', $this->report())->assertCreated()->json('id');
        $this->phone($this->keeper)->post("/api/v1/escalations/{$id}/files", ['files' => [UploadedFile::fake()->image('a.jpg')]], ['Accept' => 'application/json'])->assertCreated();
        $this->assertCount(1, Escalation::findOrFail($id)->files);
        $this->phone($this->manager)->post("/api/v1/escalations/{$id}/files", ['files' => [UploadedFile::fake()->image('b.jpg')]], ['Accept' => 'application/json'])->assertForbidden();

        $this->phone($this->manager)->getJson('/api/v1/escalations')->assertOk()->assertJsonPath('data.0.title', 'Cartons missing')->assertJsonPath('data.0.tag', 'URGENT')->assertJsonPath('cards.0.value', '1');
        $this->phone($this->manager)->getJson("/api/v1/escalations/{$id}")->assertOk()->assertJsonPath('can_review', true)->assertJsonPath('files.0', 'a.jpg');
        $this->assertSame(1, EscalationEvent::where('type', 'seen')->where('user_id', $this->manager->id)->count());

        $this->phone($this->manager)->postJson("/api/v1/escalations/{$id}/status", ['status' => 'resolved'])->assertStatus(422);
        $this->phone($this->manager)->postJson("/api/v1/escalations/{$id}/status", ['status' => 'resolved', 'body' => 'Found them.'])->assertOk();
        $this->phone($this->manager)->postJson("/api/v1/escalations/{$id}/assign", ['assigned_to' => $this->owner->id])->assertOk();
        $this->phone($this->keeper)->postJson("/api/v1/escalations/{$id}/status", ['status' => 'new'])->assertForbidden();
        $this->phone($this->keeper)->postJson("/api/v1/escalations/{$id}/comment", ['body' => 'Thank you.'])->assertOk();
        $this->phone($this->keeper)->getJson("/api/v1/escalations/{$id}")->assertJsonPath('status', 'resolved')->assertJsonPath('can_review', false)->assertJsonCount(6, 'history');
    }

    public function test_an_owner_only_report_is_not_on_the_managers_phone(): void
    {
        $id = $this->phone($this->keeper)->postJson('/api/v1/escalations', $this->report(['owner_only' => true]))->assertCreated()->json('id');

        $this->phone($this->manager)->getJson('/api/v1/escalations')->assertJsonCount(0, 'data');
        $this->phone($this->manager)->getJson("/api/v1/escalations/{$id}")->assertNotFound();
        $this->phone($this->owner)->getJson("/api/v1/escalations/{$id}")->assertOk();
    }

    public function test_only_the_owner_approves_an_expense_from_the_phone(): void
    {
        $expense = Expense::create(['business_id' => $this->owner->business_id, 'store_id' => $this->owner->store()?->id, 'user_id' => $this->manager->id, 'client_token' => 'phone-test', 'category' => 'Transport', 'amount' => 500000,
            'expense_date' => now()->toDateString(), 'method' => 'Transfer', 'status' => 'pending']);

        $this->phone($this->owner)->getJson('/api/v1/expenses')->assertJsonPath('data.0.tag', 'Pending')->assertJsonPath('data.0.can_decide', true);
        $this->phone($this->manager)->getJson('/api/v1/expenses')->assertJsonPath('data.0.can_decide', false);
        $this->phone($this->manager)->postJson("/api/v1/expenses/{$expense->id}/approve")->assertForbidden();
        $this->phone($this->owner)->postJson("/api/v1/expenses/{$expense->id}/approve")->assertOk();
        $this->assertSame('approved', $expense->fresh()->status);
    }
}
