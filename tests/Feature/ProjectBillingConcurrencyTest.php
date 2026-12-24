<?php

namespace Tests\Feature;

use App\Http\Controllers\ProjectBillingController;
use App\Models\{Project, ProjectInvoice, RepairRequest, User};
use App\Services\ProjectCardPayments;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, Concurrency, DB, Http, Queue};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProjectBillingConcurrencyTest extends TestCase
{
    public function test_mysql_serializes_competing_allocations_and_card_verification(): void
    {
        $schema = config('database.connections.mysql.database');
        if (! app()->environment('testing') || config('database.default') !== 'mysql'
            || ! preg_match('/^bidfreq_phase1_test_[a-f0-9]{16}$/D', $schema ?? '')
            || $schema !== getenv('BIDFREQ_MYSQL_TEST_SCHEMA') || getenv('BIDFREQ_RUN_LOCK_TESTS') !== '1') {
            $this->markTestSkipped('Requires the dedicated disposable MySQL lock test database.');
        }
        $this->artisan('migrate', ['--force' => true])->assertSuccessful()->run();
        Queue::fake();
        $staff = User::factory()->create(['role' => 'admin']);
        $customer = User::factory()->create();
        $repair = RepairRequest::create([
            'user_id' => $customer->id, 'submission_key' => (string) Str::uuid(), 'reference' => (string) Str::uuid(),
            'street_address' => '1 Example Lane', 'city' => 'Austin', 'state' => 'TX', 'zip' => '78745',
            'home_sqft' => 1000, 'stories' => 1, 'descriptions' => [], 'dimensions' => [], 'priority' => 'normal', 'status' => 'approved',
        ]);
        $release = $repair->releases()->create(['approved_by' => $staff->id, 'version' => 1, 'snapshot' => [
            'address' => '1 Example Lane, Austin, TX 78745', 'total' => '100.00', 'lines' => [],
        ]]);
        $this->actingAs($customer)->post(route('repair-requests.decision', $repair), [
            'decision' => 'approve', 'release_id' => $release->id, 'signature' => $customer->name, 'acceptance' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $projectId = Project::sole()->id;
        $staffId = $staff->id;
        $actor = $customer->id;
        $barrier = storage_path('framework/billing-lock-'.Str::uuid());
        $allocations = [];
        foreach ([0, 1] as $slot) {
            $allocations[] = static function () use ($projectId, $staffId, $barrier, $slot) {
                $staff = User::findOrFail($staffId);
                Auth::setUser($staff);
                $request = Request::create('/', 'POST', [
                    'reference' => (string) Str::uuid(), 'status' => 'sent', 'due_date' => today()->toDateString(),
                    'allocations' => ['estimate' => '70.01'],
                ], server: ['HTTP_ACCEPT' => 'application/json']);
                $request->setUserResolver(fn () => $staff);
                self::waitForPeer($barrier.'-invoice', $slot);
                try {
                    $response = app(ProjectBillingController::class)->invoice($request, Project::findOrFail($projectId));
                    return $response->isRedirection() ? 'issued' : 'error';
                } catch (ValidationException) {
                    return 'limited';
                }
            };
        }
        $results = Concurrency::driver('process')->run($allocations);
        $this->assertEqualsCanonicalizing(['issued', 'limited'], $results);
        $invoice = ProjectInvoice::sole();
        $this->assertSame('70.01', $invoice->total);
        $reference = (string) Str::uuid();
        $invoice->payments()->create([
            'reference' => $reference, 'provider' => 'stripe', 'provider_id' => 'pi_fixture_parallel', 'status' => 'pending', 'amount' => '30.02',
        ]);
        $invoiceId = $invoice->id;
        $checks = [];
        foreach ([0, 1] as $slot) {
            $checks[] = static function () use ($projectId, $invoiceId, $reference, $actor, $barrier, $slot) {
                config(['project_payments.stripe.secret' => 'sk_test_fixture']);
                Http::preventStrayRequests();
                Http::fake(['https://api.stripe.com/v1/payment_intents/*' => function () use ($reference) {
                    usleep(200000);
                    return Http::response([
                        'id' => 'pi_fixture_parallel', 'currency' => 'usd', 'amount' => 3002, 'amount_received' => 3002,
                        'metadata' => ['payment_reference' => $reference], 'status' => 'succeeded',
                    ]);
                }]);
                self::waitForPeer($barrier.'-payment', $slot);
                $status = app(ProjectCardPayments::class)->check(
                    Project::findOrFail($projectId), ProjectInvoice::findOrFail($invoiceId), $actor,
                );
                return [$status, Http::recorded()->count()];
            };
        }
        $this->assertEqualsCanonicalizing([['completed', 1], ['completed', 0]], Concurrency::driver('process')->run($checks));
        $this->assertSame('39.99', (string) $invoice->fresh()->balance());
        $this->assertDatabaseCount('project_payments', 1);
        $this->assertDatabaseCount('project_invoices', 1);
        $this->assertDatabaseHas('project_events', ['project_id' => $projectId, 'action' => 'card_payment_verified', 'user_id' => $actor]);
        $this->assertSame(1, Project::findOrFail($projectId)->events()->where('action', 'card_payment_verified')->count());
        $money = DB::selectOne("SELECT NUMERIC_PRECISION AS digits, NUMERIC_SCALE AS places FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'project_invoices' AND column_name = 'total'");
        $this->assertSame(24, (int) $money->digits);
        $this->assertSame(2, (int) $money->places);
        $this->assertSame(2, count(DB::select("SELECT DISTINCT index_name FROM information_schema.statistics WHERE table_schema = DATABASE() AND index_name IN ('project_invoice_status_index', 'project_payment_check_index')")));
    }

    public static function waitForPeer(string $barrier, int $slot): void
    {
        touch($barrier.'-'.$slot);
        $end = microtime(true) + 8;
        while (! is_file($barrier.'-'.(1 - $slot))) {
            if (microtime(true) > $end) {
                throw new \RuntimeException('The second database client did not reach the test barrier.');
            }
            usleep(10000);
        }
    }
}
