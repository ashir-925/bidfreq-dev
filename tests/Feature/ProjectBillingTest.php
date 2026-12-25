<?php

namespace Tests\Feature;

use App\Models\{Project, RepairRequest, User};
use App\Services\ProjectFinance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\{Http, Queue};
use Illuminate\Support\Str;
use Tests\TestCase;

class ProjectBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        config(['project_payments.stripe.key' => 'pk_test_fixture', 'project_payments.stripe.secret' => 'sk_test_fixture']);
    }

    public function test_admin_can_reserve_edit_issue_and_cancel_flexible_approved_allocations(): void
    {
        [$project, $admin, $customer] = $this->project();
        $order = $project->changeOrders()->create(['title' => 'Approved trim repair', 'total' => '100.00', 'status' => 'approved', 'lines' => []]);
        $pending = $project->changeOrders()->create(['title' => 'Pending scope', 'total' => '125.00', 'status' => 'pending', 'lines' => []]);
        $rejected = $project->changeOrders()->create(['title' => 'Rejected scope', 'total' => '75.00', 'status' => 'rejected', 'lines' => []]);
        $create = route('admin.projects.invoice', $project);
        $draft = $this->invoice(['estimate' => '75.30', 'order:'.$order->id => '24.70'], 'draft');

        $this->actingAs($customer)->postJson($create, $draft)->assertForbidden();
        $this->actingAs($admin)->post($create, $draft)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($create, $draft)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($create, array_replace($draft, ['allocations' => ['estimate' => '80.00']]))
            ->assertUnprocessable()->assertJsonValidationErrors('billing');
        $initial = $project->invoices()->sole();
        $finance = app(ProjectFinance::class);
        $this->assertSame('0.00', $finance->snapshot($project)['figures']['Total Invoiced']);
        $this->assertSame('224.70', $finance->snapshot($project)['sources']['estimate']['available']);
        $this->assertSame('75.30', $finance->snapshot($project)['sources']['order:'.$order->id]['available']);
        $this->actingAs($customer)->get(route('project-detail', $project))->assertOk()->assertDontSee('Installment invoice #'.$initial->id);
        $this->postJson(route('projects.payment.start', [$project, $initial]), ['amount' => '10.00', 'reference' => (string) Str::uuid()])->assertNotFound();
        $this->postJson(route('projects.payment.verify', [$project, $initial]))->assertNotFound();
        $this->postJson(route('projects.payment.cancel', [$project, $initial]))->assertNotFound();

        $this->actingAs($admin)->postJson($create, $this->invoice(['estimate' => '224.71']))->assertUnprocessable();
        $this->postJson($create, $this->invoice(['order:'.$pending->id => '1.00']))->assertUnprocessable();
        $this->postJson($create, $this->invoice(['order:'.$rejected->id => '1.00']))->assertUnprocessable();
        $this->postJson($create, $this->invoice(['order:999999' => '10.00']))->assertUnprocessable();
        $update = route('admin.projects.invoice', [$project, $initial]);
        $this->post($update, ['status' => 'draft', 'revision' => 0, 'allocations' => ['estimate' => '45.01']])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($update, ['status' => 'sent', 'revision' => 0])->assertUnprocessable();
        $this->post($update, ['status' => 'sent', 'revision' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('45.01', $initial->fresh()->total);
        $this->assertNotNull($initial->fresh()->issued_at);
        $this->postJson($update, ['status' => 'sent', 'revision' => 2, 'due_date' => today()->addDays(2)->toDateString()])->assertUnprocessable();
        $this->postJson($update, ['status' => 'sent', 'revision' => 2, 'allocations' => ['estimate' => '1.00']])->assertUnprocessable();
        $this->postJson($update, ['status' => 'draft', 'revision' => 2])->assertUnprocessable();
        $this->post($create, $this->invoice(['estimate' => '54.99', 'order:'.$order->id => '25.00']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post($create, $this->invoice(['order:'.$order->id => '10.00'], 'draft'))->assertRedirect()->assertSessionHasNoErrors();
        $reservation = $project->invoices()->firstOrFail();
        $this->post(route('admin.projects.invoice', [$project, $reservation]), ['status' => 'cancelled', 'revision' => 0])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $reservation->fresh()->status);
        $this->actingAs($customer)->postJson(route('projects.payment.verify', [$project, $reservation]))->assertNotFound();
        $this->actingAs($admin);
        $this->assertSame('75.00', $finance->snapshot($project)['sources']['order:'.$order->id]['available']);
        $this->postJson($create, $this->invoice(['order:'.$order->id => '75.01']))->assertUnprocessable();

        $project->update(['status' => 'completed']);
        $this->post($create, $this->invoice(['estimate' => '10.00', 'order:'.$order->id => '50.00']))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('300.00', $project->release->fresh()->snapshot['total']);
        $this->assertSame('100.00', $order->fresh()->total);
        $this->assertSame([
            'Approved Project Value' => '400.00', 'Total Invoiced' => '185.00', 'Total Paid' => '0.00',
            'Outstanding on Issued Invoices' => '185.00', 'Approved Work Not Yet Invoiced' => '215.00', 'Remaining Project Balance' => '400.00',
        ], $finance->snapshot($project)['figures']);
        $this->assertSame('25.00', $finance->snapshot($project)['sources']['order:'.$order->id]['uninvoiced']);
        $this->assertSame(1, $project->events()->where('action', 'invoice_issued')->count());
        $this->assertSame(1, $project->events()->where('action', 'invoice_cancelled')->count());
        Http::assertNothingSent();
    }

    public function test_dashboard_invoice_links_open_the_correct_admin_page_behind_newer_drafts(): void
    {
        [$project, $admin, $customer] = $this->project();
        $create = route('admin.projects.invoice', $project);
        $this->actingAs($admin)->post($create, $this->invoice(['estimate' => '50.00']))->assertRedirect();
        $issued = $project->invoices()->sole();
        for ($i = 0; $i < 10; $i++) {
            $this->post($create, $this->invoice(['estimate' => '1.00'], 'draft'))->assertSessionHasNoErrors();
        }
        $latestDraft = $project->invoices()->firstOrFail();
        $params = ['project' => $project, 'invoice' => $issued->id];

        $this->get(route('admin.dashboard'))->assertSee(route('admin.projects.show', $params).'#invoice-'.$issued->id);
        $this->get(route('admin.projects.show', $params))->assertOk()->assertSee('id="invoice-'.$issued->id.'"', false)
            ->assertDontSee('id="invoice-'.$latestDraft->id.'"', false);
        $this->actingAs($customer)->get(route('project-detail', $params))->assertOk()
            ->assertSee('id="invoice-'.$issued->id.'"', false)->assertDontSee('id="invoice-'.$latestDraft->id.'"', false);
    }

    public function test_interrupted_payments_require_a_manual_check_and_cannot_credit_twice(): void
    {
        [$project, $admin, $customer] = $this->project();
        $project->update(['status' => 'completed']);
        $this->actingAs($admin)->post(route('admin.projects.invoice', $project), $this->invoice(['estimate' => '200.00']))->assertRedirect();
        $invoice = $project->invoices()->sole();
        $start = route('projects.payment.start', [$project, $invoice]);
        $check = route('projects.payment.verify', [$project, $invoice]);
        $ref = (string) Str::uuid();
        $data = ['reference' => $ref, 'amount' => '72.15'];
        $this->actingAs($customer)->postJson($start, array_replace($data, ['amount' => '199.99']))
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $providerStatus = 'processing';
        $received = 7215;
        $remoteRef = $ref;
        $failCreate = true;
        Http::fake(['https://api.stripe.com/v1/payment_intents*' => function ($request) use (&$providerStatus, &$received, &$remoteRef, &$failCreate) {
            if ($request->method() === 'POST' && $failCreate) {
                throw new ConnectionException('Simulated interrupted create');
            }
            return Http::response([
                'id' => 'pi_fixture_recovery', 'client_secret' => 'fixture', 'currency' => 'usd', 'amount' => 7215,
                'metadata' => ['payment_reference' => $remoteRef], 'status' => $providerStatus, 'amount_received' => $received, 'capture_method' => 'automatic_async',
            ]);
        }]);
        $this->actingAs($customer)->postJson($start, $data)->assertServiceUnavailable();
        $payment = $invoice->payments()->sole();
        $this->assertNull($payment->provider_id);
        $this->postJson($check)->assertOk()->assertJsonPath('status', 'pending');
        $this->assertNull($payment->fresh()->provider_id);
        $failCreate = false;
        $this->postJson($start, $data)->assertOk();
        $this->assertSame('pi_fixture_recovery', $payment->fresh()->provider_id);
        $this->assertDatabaseCount('project_payments', 1);
        Http::assertSent(fn ($request) => $request->hasHeader('Idempotency-Key', 'bidfreq-'.$ref));

        $this->postJson($check)->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame(0, (int) $payment->fresh()->check_attempts);
        $this->assertSame('200.00', (string) $invoice->fresh()->balance());
        $providerStatus = 'requires_capture';
        $this->post(route('projects.payment.cancel', [$project, $invoice]))->assertRedirect()->assertSessionHas('error');
        $this->assertSame('pending', $payment->fresh()->status);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/cancel'));
        $providerStatus = 'succeeded';
        $remoteRef = (string) Str::uuid();
        $this->postJson($check, ['status' => 'completed'])->assertServiceUnavailable();
        $remoteRef = $ref;
        $received = 7214;
        $this->postJson($check)->assertServiceUnavailable();
        $this->assertSame('pending', $payment->fresh()->status);
        $received = 7215;
        $this->actingAs($admin)->postJson(route('admin.projects.payment.verify', [$project, $invoice]))->assertOk()->assertJsonPath('status', 'completed');
        $this->actingAs($customer);
        $this->postJson($check)->assertOk()->assertJsonPath('status', 'completed');
        $event = $project->events()->where('action', 'card_payment_verified')->sole();
        $this->assertSame($admin->id, $event->user_id);
        $this->assertSame('manual_check', $event->details['trigger']);
        $this->assertSame('127.85', (string) $invoice->fresh()->balance());
        $this->assertDatabaseCount('project_payments', 1);

        $refund = ['reference' => (string) Str::uuid(), 'status' => 'refunded', 'received_on' => today()->toDateString(),
            'method' => 'Card', 'external_reference' => 'EXTERNAL-001', 'refund_reason' => 'Private refund note', 'amount' => '22.15'];
        $invoicePath = '/admin/projects/'.$project->reference.'/invoices/'.$invoice->id;
        $this->actingAs($admin)->postJson($invoicePath.'/payments', $refund)->assertNotFound();
        $historicalRefund = $invoice->payments()->create($refund + ['provider' => 'manual', 'recorded_by' => $admin->id]);
        $this->patchJson($invoicePath.'/refunds/'.$historicalRefund->id, ['refund_reason' => 'Modified'])->assertNotFound();
        $this->assertDatabaseHas('project_payments', ['status' => 'refunded', 'recorded_by' => $admin->id, 'refund_reason' => 'Private refund note']);
        $this->postJson(route('admin.projects.invoice', [$project, $invoice]), ['status' => 'cancelled', 'revision' => 0])->assertUnprocessable();
        $invoice->payments()->create(['reference' => (string) Str::uuid(), 'provider' => 'manual', 'status' => 'completed', 'amount' => '61.00']);
        $this->assertSame([
            'Approved Project Value' => '300.00', 'Total Invoiced' => '200.00', 'Total Paid' => '50.00',
            'Outstanding on Issued Invoices' => '150.00', 'Approved Work Not Yet Invoiced' => '100.00', 'Remaining Project Balance' => '250.00',
        ], app(ProjectFinance::class)->snapshot($project)['figures']);
        $this->get(route('admin.projects.show', $project))->assertOk()->assertSee('Private refund note')->assertDontSee('Record an external refund')->assertDontSee('Edit refund details');
        $this->get(route('admin.dashboard'))->assertOk()
            ->assertViewHas('billing', fn ($billing) => $billing['outstanding'] === '150.00' && $billing['count'] === 1);
        $this->actingAs($customer)->get(route('project-detail', $project))->assertOk()->assertDontSee('Private refund note')->assertDontSee('EXTERNAL-001');
        $this->get(route('dashboard'))->assertOk()->assertSee($customer->first_name)
            ->assertViewHas('billing', fn ($billing) => $billing['outstanding'] === '150.00' && $billing['count'] === 1);
        $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertOk()
            ->assertViewHas('billing', fn ($billing) => $billing['outstanding'] === '0.00' && $billing['recent']->isEmpty());
    }

    private function project(): array
    {
        $customer = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $repair = RepairRequest::create([
            'user_id' => $customer->id, 'submission_key' => (string) Str::uuid(), 'reference' => (string) Str::uuid(),
            'street_address' => '7 Sample Lane', 'city' => 'Austin', 'state' => 'TX', 'zip' => '78745',
            'home_sqft' => 1200, 'stories' => 1, 'descriptions' => [], 'dimensions' => [], 'priority' => 'normal', 'status' => 'approved',
        ]);
        $release = $repair->releases()->create(['approved_by' => $admin->id, 'version' => 1, 'snapshot' => [
            'address' => '7 Sample Lane, Austin, TX 78745', 'total' => '300.00', 'lines' => [],
        ]]);
        $this->actingAs($customer)->post(route('repair-requests.decision', $repair), [
            'decision' => 'approve', 'release_id' => $release->id, 'signature' => $customer->name, 'acceptance' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        return [Project::sole(), $admin, $customer];
    }

    private function invoice(array $allocations, string $status = 'sent'): array
    {
        return [
            'reference' => (string) Str::uuid(), 'status' => $status, 'due_date' => today()->toDateString(), 'allocations' => $allocations,
        ];
    }
}
