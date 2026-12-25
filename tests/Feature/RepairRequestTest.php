<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeRepairRequest;
use App\Jobs\SendRepairRequestNotice;
use App\Models\LibraryTask;
use App\Models\RepairDraft;
use App\Models\RepairRequest;
use App\Models\User;
use App\Services\Estimates\DraftPricing;
use App\Services\Estimates\EstimateAiProvider;
use App\Services\Library\PricingLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class RepairRequestTest extends TestCase
{
    use RefreshDatabase;

    private \Illuminate\Queue\QueueManager $realQueue;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->realQueue = Queue::getFacadeRoot();
        Queue::fake();
        Http::preventStrayRequests();
        config(['estimate_requests.gemini_key' => 'test-key', 'estimate_requests.max_attempts' => 2]);
    }

    public function test_intake_validates_and_saves_once_and_queues_notices_and_analysis(): void
    {
        $customer = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($customer)->get(route('new-estimate-request'))->assertOk()->assertSee('Total home area');
        $this->postJson(route('repair-requests.store'))->assertUnprocessable()
            ->assertJsonValidationErrors(['photos', 'home_sqft', 'stories', 'descriptions']);
        $invalid = $this->payload();
        $invalid['photos'] = [UploadedFile::fake()->image('one.jpg')];
        $this->postJson(route('repair-requests.store'), $invalid)->assertUnprocessable()->assertJsonValidationErrors('photos');

        $key = (string) Str::uuid();
        $this->postJson(route('repair-requests.store'), $this->payload($key))->assertCreated();
        $repair = RepairRequest::sole();
        $this->postJson(route('repair-requests.store'), $this->payload($key))->assertCreated()
            ->assertJsonPath('redirect', route('repair-requests.show', $repair));
        $this->assertDatabaseCount('repair_requests', 1);
        $this->assertDatabaseCount('repair_request_files', 3);
        $this->assertSame('ai_pending', $repair->status);
        $this->assertSame('15.00', $repair->nte);
        Queue::assertPushed(AnalyzeRepairRequest::class, 1);
        Queue::assertPushed(SendRepairRequestNotice::class, 2);
        Queue::assertPushed(SendRepairRequestNotice::class, fn ($job) => $job->recipientId === $admin->id && $job->kind === 'new');

        Mail::shouldReceive('raw')->once()->withArgs(fn ($body, $callback) => str_contains($body, $repair->number()));
        (new SendRepairRequestNotice($repair->id, 'received', $customer->id))->handle();

        $attachment = $repair->files()->firstOrFail();
        Storage::disk('local')->assertExists($attachment->path);
        $this->get(route('repair-requests.download', [$repair, $attachment]))->assertDownload('first.jpg');
        $this->get(route('repair-requests.image', [$repair, $attachment]))
            ->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get(route('estimate-request'))->assertOk()->assertSee($repair->number());
        $this->get(route('repair-requests.show', $repair))->assertOk()->assertSee('Under Review')->assertDontSee('ai_pending');

        $this->actingAs(User::factory()->create())->get(route('repair-requests.show', $repair))->assertForbidden();
        $this->get(route('repair-requests.download', [$repair, $attachment]))->assertForbidden();
        $this->get(route('admin.repair-requests.index'))->assertForbidden();

        $this->actingAs($admin)->get(route('admin.repair-requests.show', $repair))->assertOk()->assertSee('First test room');
        $this->get(route('admin.repair-requests.download', [$repair, $attachment]))->assertDownload('first.jpg');
    }

    public function test_exclusion_and_restoration_keep_an_immutable_staff_only_history(): void
    {
        $admin = $this->importLibrary();
        $restorer = User::factory()->create(['role' => 'admin']);
        $customer = User::factory()->create();
        $this->actingAs($customer)->postJson(route('repair-requests.store'), $this->payload())->assertCreated();
        $repair = RepairRequest::sole();
        $repair->update(['status' => 'ai_failed']);
        $this->actingAs($admin)->post(route('admin.repair-requests.manual', $repair), [
            'complaint' => 'Repairs needed', 'cause' => 'Wear', 'correction' => 'Repair', 'complications' => 'Access',
            'lines' => [
                ['task_id' => 'BF-T-079', 'quantity' => '2', 'rate' => '10.00'],
                ['task_id' => 'BF-T-079', 'quantity' => '1', 'rate' => '25.00'],
                ['task_id' => 'BF-T-079', 'quantity' => '1', 'rate' => '5.00'],
            ],
        ])->assertRedirect();
        $draft = $repair->draft()->sole();
        [$kept, $removed, $duplicate] = $draft->lines;
        $save = route('admin.repair-requests.save', $repair);
        $restore = route('admin.repair-requests.lines.restore', [$repair, $removed]);
        $review = [
            'review_version' => $draft->review_version, 'review_note' => 'Staff review',
            'lines' => [
                ['line_id' => $kept->id],
                ['line_id' => $removed->id, 'exclude' => true, 'confirmed' => true, 'publish' => true],
                ['line_id' => $duplicate->id, 'exclude' => true, 'exclusion_reason' => 'duplicate'],
            ],
        ];
        $this->patchJson($save, $review)->assertUnprocessable()->assertJsonValidationErrors('lines.1.exclusion_reason');
        $review['lines'][1]['exclusion_reason'] = 'other';
        $this->patchJson($save, $review)->assertUnprocessable()->assertJsonValidationErrors('lines.1.exclusion_note');
        $review['lines'][1]['exclusion_note'] = 'Private scope discussion';
        $this->travelTo(now()->startOfSecond());
        $this->postJson(route('admin.repair-requests.release', $repair), [
            'review_version' => $draft->review_version, 'lines' => $review['lines'],
        ])->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->assertDatabaseCount('repair_estimate_releases', 0);
        $this->patchJson($save, $review)->assertRedirect()->assertSessionHasNoErrors();
        $first = $removed->fresh()->exclusionEvent;
        $this->assertSame($admin->id, $first->user_id);
        $this->assertTrue(now()->equalTo($first->created_at));
        $this->assertSame($removed->id, $first->details['line_id']);
        $this->assertSame('25.000000', $first->details['line']['rate']);
        $this->assertSame('20.00', $draft->fresh()->total);
        $this->assertCount(2, $draft->excludedLines);
        $removed->forceFill(['flags' => [DraftPricing::MEASUREMENTS_CHANGED]])->save();
        $this->get(route('admin.estimates'))->assertOk()->assertDontSee('Review flags');
        $this->assertFalse($removed->fresh()->publish_requested);
        $this->assertNull($removed->fresh()->published_task_id);
        $this->postJson(route('admin.repair-requests.lines.publish', [$repair, $removed]), ['review_version' => 1])->assertNotFound();
        $this->patchJson($save, $review)->assertUnprocessable()->assertJsonValidationErrors('review_version');

        $this->actingAs($customer)->postJson($restore, ['review_version' => 1])->assertForbidden();
        $this->get(route('admin.repair-requests.show', $repair))->assertForbidden();
        $this->actingAs($restorer)->get(route('admin.repair-requests.show', $repair))
            ->assertOk()->assertSee('Excluded items')->assertSee('Private scope discussion');
        $this->postJson($restore, ['review_version' => 0])->assertUnprocessable()->assertJsonValidationErrors('review_version');
        $this->travel(1)->minutes();
        $this->post($restore, ['review_version' => 1])->assertRedirect();
        $restored = $repair->events()->where('action', 'line_restored')->sole();
        $this->assertSame($restorer->id, $restored->user_id);
        $this->assertTrue(now()->equalTo($restored->created_at));
        $this->assertSame($first->id, $restored->details['exclusion_event_id']);
        $this->assertNull($removed->fresh()->line_total);
        $this->get(route('admin.estimates'))->assertOk()->assertSee('Review flags');
        $this->assertSame('20.00', $draft->fresh()->total);
        $this->patchJson($save, ['review_version' => 2, 'review_note' => 'Separate scope confirmed', 'lines' => [
            ['line_id' => $kept->id],
            ['line_id' => $removed->id, 'scope' => 'Second area', 'confirmed' => true],
        ]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('45.00', $draft->fresh()->total);
        $this->patchJson($save, ['review_version' => 3, 'review_note' => 'Scope revised', 'lines' => [
            ['line_id' => $kept->id],
            ['line_id' => $removed->id, 'exclude' => true, 'exclusion_reason' => 'customer_declined'],
        ]])->assertRedirect()->assertSessionHasNoErrors();
        $this->patchJson($save, ['review_version' => 4, 'review_note' => 'Reviewed again', 'lines' => [
            ['line_id' => $kept->id],
        ]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Private scope discussion', $first->fresh()->details['note']);
        $this->assertSame('customer_declined', $removed->fresh()->exclusionEvent->details['reason']);
        $this->assertSame('Second area', $removed->fresh()->exclusionEvent->details['line']['scope']);
        $this->assertSame('20.00', $draft->fresh()->total);
        $this->post(route('admin.repair-requests.release', $repair), ['review_version' => 5])->assertRedirect();
        $snapshot = $repair->releases()->sole()->snapshot;
        $this->assertCount(1, $snapshot['lines']);
        $this->assertSame('20.00', $snapshot['total']);
        $this->actingAs($customer)->get(route('repair-requests.show', $repair))
            ->assertOk()->assertDontSee('Private scope discussion')->assertDontSee('Second area');
    }

    public function test_gemini_draft_prices_from_library_flags_items_and_stays_private(): void
    {
        $admin = $this->importLibrary();
        $customer = User::factory()->create();
        $this->actingAs($customer)->postJson(route('repair-requests.store'), $this->payload())->assertCreated();
        $repair = RepairRequest::sole();

        $item = ['task_id' => 'BF-T-001', 'unit' => 'per sq ft of floor', 'quantity' => '20.004', 'quantity_basis' => 'customer_measurement', 'evidence' => ['Measured first room'], 'rate' => 999];
        $output = $this->sampleAnalysis([
            $item,
            array_replace($item, ['task_id' => 'BF-T-999']),
            array_replace($item, ['unit' => 'each']),
            array_replace($item, ['quantity' => null, 'quantity_basis' => 'cannot_determine']),
            array_replace($item, ['task_id' => 'BF-T-079', 'unit' => 'per job (flat)', 'quantity' => '1']),
        ]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($output)]]]]],
        ])]);
        $job = (new AnalyzeRepairRequest($repair->id, 1))->withFakeQueueInteractions();
        $job->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        $job->handle(app(EstimateAiProvider::class), app(DraftPricing::class));

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $submitted = json_decode($request['contents'][0]['parts'][0]['text'], true);
            $basis = $request['generationConfig']['responseJsonSchema']['properties']['items']['items']['properties']['quantity_basis']['enum'];
            return $basis === DraftPricing::BASES
                && $request->hasHeader('x-goog-api-key', 'test-key')
                && count($submitted['library']) === 162
                && array_keys($submitted['library'][0]) === ['task_id', 'task_name', 'unit']
                && ! str_contains(json_encode($submitted), '123 Sample Lane')
                && count($request['contents'][0]['parts']) === 7;
        });
        $draft = $repair->draft()->firstOrFail();
        $this->assertSame('25.01', $draft->total);
        $this->assertTrue($draft->over_nte);
        $this->assertCount(6, $draft->lines);
        $this->assertSame('1.250000', $draft->lines[0]->rate);
        $this->assertNotNull($draft->lines[0]->library_version_id);
        $this->assertSame(1, $draft->lines->whereNotNull('line_total')->count());
        $this->assertArrayNotHasKey('total', $draft->analysis);
        $this->assertStringContainsString('999', $repair->attempts()->sole()->response);
        $this->assertDatabaseCount('repair_drafts', 1);

        $this->get(route('repair-requests.show', $repair))->assertOk()->assertDontSee('Private draft cause')->assertDontSee('25.01');
        $this->actingAs($admin)->get(route('admin.repair-requests.index'))->assertOk()->assertSee('Over NTE');
        $this->get(route('admin.repair-requests.show', $repair))->assertOk()->assertSee('Private draft cause')->assertSee('25.01');
        $this->patch(route('admin.repair-requests.nte', $repair), ['nte' => '35.00'])->assertRedirect();
        $this->assertFalse($draft->fresh()->over_nte);
    }

    public function test_retry_limit_reuses_evidence_and_staff_can_retry_or_build_manual_draft(): void
    {
        $admin = $this->importLibrary();
        $this->actingAs(User::factory()->create())->postJson(route('repair-requests.store'), $this->payload())->assertCreated();
        $repair = RepairRequest::sole();
        Http::fake(['*' => Http::sequence()->pushStatus(429)->push(['candidates' => []])->pushStatus(503)->pushStatus(503)]);

        $job = (new AnalyzeRepairRequest($repair->id, 1))->withFakeQueueInteractions();
        $job->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        $job->assertReleased(60);
        $this->assertSame('ai_retrying', $repair->fresh()->status);
        $this->travel(60)->seconds();
        $job->handle(app(EstimateAiProvider::class), app(DraftPricing::class));

        $this->assertSame('ai_failed', $repair->fresh()->status);
        $job->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        Http::assertSentCount(4);
        $this->assertSame($repair->attempts()->orderBy('id')->first()->input, $repair->attempts()->latest('id')->first()->input);
        $this->assertDatabaseCount('repair_drafts', 0);
        Queue::assertPushed(SendRepairRequestNotice::class, fn ($job) => $job->kind === 'failed');
        $this->get(route('repair-requests.show', $repair))->assertOk()->assertSee('Under Review')->assertDontSee('AI failed');

        $this->actingAs($admin)->get(route('admin.repair-requests.show', $repair))->assertOk()->assertSee('Prepare a manual draft');
        $this->post(route('admin.repair-requests.retry', $repair))->assertRedirect();
        $this->assertSame(2, $repair->fresh()->ai_run);
        Queue::assertPushed(AnalyzeRepairRequest::class, fn ($job) => $job->run === 2);

        $retry = (new AnalyzeRepairRequest($repair->id, 2))->withFakeQueueInteractions();
        $retry->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        $this->travel(60)->seconds();
        $retry->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        $payload = array_intersect_key($this->sampleAnalysis([]), array_flip(['complaint', 'cause', 'correction', 'complications']));
        $this->postJson(route('admin.repair-requests.manual', $repair), $payload + [
            'lines' => [['task_id' => 'BF-T-079', 'quantity' => '1']],
        ])->assertUnprocessable()->assertJsonValidationErrors('lines.0.rate');
        $this->post(route('admin.repair-requests.manual', $repair), $payload + [
            'lines' => [['task_id' => 'BF-T-079', 'quantity' => '2', 'rate' => '11.25']],
        ])->assertRedirect();
        $this->assertSame('22.50', $repair->draft()->sole()->total);
        $this->assertSame('manual', $repair->draft()->sole()->lines()->sole()->source);
    }

    public function test_database_queue_runs_only_after_submission_returns(): void
    {
        $this->importLibrary();
        Queue::swap($this->realQueue);
        Http::fake(['*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($this->sampleAnalysis([]))]]]]],
        ])]);

        $this->actingAs(User::factory()->create())->postJson(route('repair-requests.store'), $this->payload())->assertCreated();
        Http::assertNothingSent();
        $this->assertDatabaseCount('jobs', 3);

        $queue = Queue::connection('database');
        $customerNotice = $queue->pop();
        $staffNotice = $queue->pop();
        $this->assertSame(SendRepairRequestNotice::class, $customerNotice->resolveName());
        $this->assertSame(SendRepairRequestNotice::class, $staffNotice->resolveName());
        $customerNotice->fire();
        $staffNotice->fire();
        Http::assertNothingSent();

        $job = $queue->pop();
        $this->assertSame(AnalyzeRepairRequest::class, $job->resolveName());
        $job->fire();

        Http::assertSentCount(1);
        $this->assertSame('draft', RepairRequest::sole()->status);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_staff_review_release_revision_and_customer_signature_use_versioned_real_prices(): void
    {
        $admin = $this->importLibrary();
        $customer = User::factory()->create();
        $this->actingAs($customer)->postJson(route('repair-requests.store'), $this->payload())->assertCreated();
        $repair = RepairRequest::sole();
        $item = ['task_id' => 'BF-T-003', 'unit' => 'per sq ft of floor', 'quantity' => '1500', 'quantity_basis' => 'customer_measurement', 'evidence' => ['Total floor area']];
        Http::fake(['*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($this->sampleAnalysis([$item]))]]]]],
        ])]);
        (new AnalyzeRepairRequest($repair->id, 1))->withFakeQueueInteractions()->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        $draft = $repair->draft()->sole();
        [$priced, $unmatched] = $draft->lines;
        $this->assertSame('1125.00', $draft->total);
        $this->get(route('repair-requests.show', $repair))->assertOk()->assertDontSee('1125.00');
        $this->postJson(route('admin.repair-requests.release', $repair), ['review_version' => 0])->assertForbidden();

        $this->actingAs($admin)->get(route('admin.estimates'))->assertOk()->assertSee($repair->number());
        $this->get(route('admin.estimate-review', $repair))->assertOk()->assertSee('There is no matching Library task for this line');
        $this->postJson(route('admin.repair-requests.release', $repair), ['review_version' => 0])->assertUnprocessable()->assertJsonValidationErrors('approval');
        $review = [
            'review_version' => 0, 'complaint' => 'Worn painted walls', 'cause' => 'Wear',
            'correction' => 'Paint interior walls with one coat', 'complications' => 'Confirm access',
            'review_note' => 'Reviewed dimensions and excluded unrelated work',
            'lines' => [
                ['line_id' => $priced->id, 'task_id' => 'BF-T-003', 'quantity' => '1500', 'rate' => '0.80'],
                ['line_id' => $unmatched->id, 'exclude' => true, 'exclusion_reason' => 'outside_scope'],
            ],
        ];
        $this->patchJson(route('admin.repair-requests.save', $repair), $review)->assertUnprocessable()->assertJsonValidationErrors('lines.0.override_reason');
        $review['lines'][0]['override_reason'] = 'Approved staff adjustment';
        $this->patch(route('admin.repair-requests.save', $repair), $review)->assertRedirectToRoute('admin.estimate-review', $repair);
        $this->assertSame('0.750000', $draft->lines()->sole()->original_rate);
        $this->post(route('admin.repair-requests.release', $repair), ['review_version' => 1])->assertRedirect();
        $first = $repair->releases()->sole();
        $this->assertSame('1200.00', $first->snapshot['total']);
        Queue::assertPushed(SendRepairRequestNotice::class, fn ($job) => $job->kind === 'ready' && $job->releaseId === $first->id);

        $this->actingAs(User::factory()->create())->get(route('repair-requests.pdf', [$repair, $first]))->assertForbidden();
        $this->actingAs($customer)->get(route('repair-requests.show', $repair))->assertOk()->assertSee('1200.00')->assertSee('approveModal');
        $pdf = $this->get(route('repair-requests.pdf', [$repair, $first]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $decision = route('repair-requests.decision', $repair);
        $this->postJson($decision, ['release_id' => $first->id, 'decision' => 'revise'])->assertUnprocessable()->assertJsonValidationErrors('comment');
        $this->post($decision, ['release_id' => $first->id, 'decision' => 'revise', 'comment' => 'Revise the measured floor area.'])->assertRedirect();

        $this->actingAs($admin)->postJson(route('admin.repair-requests.release', $repair), ['review_version' => 1])->assertUnprocessable();
        $review['review_version'] = 1;
        $review['lines'] = [['line_id' => $draft->lines()->sole()->id, 'task_id' => 'BF-T-003', 'quantity' => '1200']];
        $this->patch(route('admin.repair-requests.save', $repair), $review)->assertRedirect();
        $this->post(route('admin.repair-requests.release', $repair), ['review_version' => 2])->assertRedirect();
        $second = $repair->fresh()->currentRelease;
        $this->assertSame(2, $second->version);
        $this->assertSame('900.00', $second->snapshot['total']);
        $this->assertSame('1200.00', $first->fresh()->snapshot['total']);
        Queue::assertPushed(SendRepairRequestNotice::class, fn ($job) => $job->kind === 'revised' && $job->releaseId === $second->id);
        $this->get(route('admin.estimates'))->assertOk()->assertDontSee($repair->number());
        $this->get(route('admin.estimates', ['view' => 'all']))->assertOk()->assertSee($repair->number());
        $this->get(route('admin.dashboard'))->assertOk()
            ->assertViewHas('estimateQueue', fn ($queue) => ! $queue->contains('id', $repair->id));
        $this->actingAs($customer)->get(route('dashboard'))->assertOk()->assertSee($repair->number())->assertSee('Review estimate');
        $this->get(route('repair-requests.show', $repair))->assertOk()->assertSee('Superseded');
        $this->postJson($decision, ['release_id' => $second->id, 'decision' => 'cancel'])->assertUnprocessable()->assertJsonValidationErrors('decision');
        $this->assertSame('approved', $repair->fresh()->status);

        $this->actingAs($customer);
        $signature = ['decision' => 'approve', 'signature' => 'Sample Customer', 'acceptance' => '1'];
        $this->postJson($decision, $signature + ['release_id' => $first->id])->assertUnprocessable();
        $this->postJson($decision, ['decision' => 'approve', 'release_id' => $second->id, 'signature' => 'Sample Customer'])->assertUnprocessable()->assertJsonValidationErrors('acceptance');
        $this->post($decision, $signature + ['release_id' => $second->id])->assertRedirect();
        $this->postJson($decision, $signature + ['release_id' => $second->id])->assertUnprocessable();
        $this->assertSame('customer_approved', $repair->fresh()->status);
        $this->assertSame('Sample Customer', $repair->events()->first()->details['signature']);
    }

    public function test_estimate_pages_keep_internal_state_private_and_staff_can_request_information_or_decline(): void
    {
        $staff = $this->importLibrary();
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $payload = $this->payload();
        $payload['home_sqft'] = '6';
        $payload['dimensions'] = [['label' => 'Kitchen', 'length' => '10', 'width' => '8', 'area' => '40']];
        $this->actingAs($owner)->postJson(route('repair-requests.store'), $payload)->assertCreated();
        $repair = RepairRequest::sole();
        $image = $repair->files()->firstOrFail();

        $this->get(route('estimate-request', ['trade' => 'Drywall / Paint']))->assertOk()->assertSee($repair->number());
        $this->get(route('estimate-request', ['trade' => 'Roofing']))->assertOk()->assertDontSee($repair->number());
        $this->get(route('estimate_request_detail', $repair))->assertNotFound();
        $this->get(route('repair-requests.show', $repair))->assertOk()->assertSee('Under Review')->assertDontSee('ai_pending')->assertDontSee('Not-to-Exceed');
        $this->actingAs($other)->get(route('repair-requests.image', [$repair, $image]))->assertForbidden();
        $this->get(route('repair-requests.show', $repair))->assertForbidden();
        $this->get(route('admin.estimate-review', $repair))->assertForbidden();

        $item = ['task_id' => 'BF-T-001', 'unit' => 'per sq ft of floor', 'quantity' => '10.000000',
            'quantity_basis' => 'customer_measurement', 'evidence' => ['Customer dimensions']];
        $analysis = array_replace($this->sampleAnalysis([$item]), ['unmatched' => []]);
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($analysis)]]]]]])]);
        (new AnalyzeRepairRequest($repair->id, 1))->withFakeQueueInteractions()->handle(app(EstimateAiProvider::class), app(DraftPricing::class));

        $this->actingAs($staff)->get(route('admin.estimates', ['trade' => 'Drywall / Paint', 'property' => '78745']))->assertOk()->assertSee($repair->number());
        $this->get(route('admin.estimate-review', $repair))->assertOk()
            ->assertSee('The reported home area is unusually small')->assertSee('length × width does not match')
            ->assertSee('Search task name or ID')->assertSee('$1.25');
        $this->get(route('admin.repair-requests.image', [$repair, $image]))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->post(route('admin.repair-requests.disposition', $repair), ['action' => 'needs_info', 'message' => 'Confirm the full home floor area.'])->assertRedirect();
        $this->assertSame('needs_info', $repair->fresh()->status);
        Queue::assertPushed(SendRepairRequestNotice::class, fn ($job) => $job->kind === 'needs_info');

        $this->actingAs($owner)->get(route('repair-requests.show', $repair))->assertOk()->assertSee('More Information Needed')->assertSee('Confirm the full home floor area.');
        $this->postJson(route('repair-requests.respond', $repair), [])->assertUnprocessable();
        $this->post(route('repair-requests.respond', $repair), ['message' => 'The full home is 1,200 square feet.',
            'files' => [UploadedFile::fake()->image('additional.jpg')]])->assertRedirect();
        $this->assertSame('under_review', $repair->fresh()->status);
        $this->assertDatabaseHas('repair_request_files', ['repair_request_id' => $repair->id, 'name' => 'additional.jpg']);
        $this->assertSame('6.00', $repair->fresh()->home_sqft);

        $this->actingAs($staff)->post(route('admin.repair-requests.disposition', $repair), [
            'action' => 'declined', 'message' => 'This request needs a fresh inspection.',
        ])->assertRedirect();
        $this->actingAs($owner)->get(route('repair-requests.show', $repair))->assertOk()->assertSee('Declined')->assertSee('This request needs a fresh inspection.');
    }

    public function test_admin_review_numbers_and_edits_only_evidence_from_the_current_request(): void
    {
        $admin = $this->importLibrary();
        $other = User::factory()->create();
        $customer = User::factory()->create();
        $this->actingAs($other)->postJson(route('repair-requests.store'), $this->payload())->assertCreated();
        $foreignFile = RepairRequest::where('user_id', $other->id)->firstOrFail()->files()->firstOrFail();
        $this->actingAs($customer)->postJson(route('repair-requests.store'), $this->payload())->assertCreated();
        $repair = RepairRequest::where('user_id', $customer->id)->firstOrFail();
        [$first, $second, $document] = $repair->files;
        $analysis = $this->sampleAnalysis([[
            'task_id' => 'BF-T-001', 'unit' => 'per sq ft of floor', 'quantity' => '20',
            'quantity_basis' => 'customer_measurement', 'evidence' => ['Attachment #2 shows the repair.'],
        ]]);
        $analysis['evidence_links'] = ['complaint' => [2, 999], 'cause' => [1], 'correction' => [3], 'complications' => [3]];
        $analysis['unmatched'] = [];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($analysis)]]]]],
        ])]);
        (new AnalyzeRepairRequest($repair->id, 1))->withFakeQueueInteractions()->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        $draft = $repair->draft()->sole();
        $this->assertSame([$second->id], $draft->analysis['evidence_links']['complaint']);
        $this->assertSame([$first->id], $draft->analysis['evidence_links']['cause']);
        $this->get(route('repair-requests.image', [RepairRequest::where('user_id', $other->id)->firstOrFail(), $foreignFile]))->assertForbidden();
        $this->actingAs($admin)->get(route('admin.repair-requests.image', [$repair, $foreignFile]))->assertNotFound();
        $page = $this->get(route('admin.estimate-review', $repair))->assertOk()
            ->assertSee('id="submitted-evidence"', false)->assertSee('href="#submitted-evidence"', false)
            ->assertSee('id="review-evidence-preview"', false)->assertSee('Preview attachment #1: first.jpg')
            ->assertSee('Preview attachment #2: second.jpg')->assertSee('Attachment #2 shows the repair.')
            ->assertSee('Data v3 · Library import #')->assertSee('$1.25')->assertSee('value="20"', false)
            ->assertSee('id="review-tasks"', false)->assertSee('data-task-id="BF-T-001"', false)
            ->assertDontSee('multiple', false)->assertSee('Findings supported by document #3');
        $this->assertSame(1, substr_count($page->getContent(), 'note.txt'));
        $this->assertSame([$document->id], $draft->analysis['evidence_links']['correction']);
        $change = [
            'review_version' => 0, 'complaint' => 'Damaged wall', 'cause' => 'Impact', 'correction' => 'Patch',
            'complications' => 'Confirm paint match', 'review_note' => 'Checked submitted attachments',
            'lines' => [['line_id' => $draft->lines()->sole()->id, 'task_id' => 'BF-T-001', 'quantity' => '20']],
            'evidence_links' => ['correction' => [$foreignFile->id]],
        ];
        $this->patchJson(route('admin.repair-requests.save', $repair), $change)
            ->assertUnprocessable()->assertJsonValidationErrors('evidence_links.correction.0');
        $change['evidence_links'] = ['correction' => [$first->id, $second->id, $document->id]];
        $this->patchJson(route('admin.repair-requests.save', $repair), $change)->assertRedirect();
        $this->assertSame($change['evidence_links'], $draft->fresh()->analysis['evidence_links']);
        $this->assertSame('25.00', $draft->fresh()->total);
    }

    public function test_customer_can_reject_only_their_current_released_estimate(): void
    {
        $staff = $this->importLibrary();
        $owner = User::factory()->create();
        $this->actingAs($owner)->postJson(route('repair-requests.store'), $this->payload())->assertCreated();
        $repair = RepairRequest::sole();
        $touchUp = ['task_id' => 'BF-T-006', 'unit' => 'per home (flat)', 'quantity' => '1',
            'quantity_basis' => 'counted_from_photo', 'evidence' => ['Attachment #1 shows localized paint damage.']];
        $analysis = array_replace($this->sampleAnalysis([$touchUp]), ['unmatched' => []]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($analysis)]]]]],
        ])]);
        (new AnalyzeRepairRequest($repair->id, 1))->withFakeQueueInteractions()->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        $this->assertSame([], $repair->draft()->sole()->lines()->sole()->flags);
        $this->actingAs($staff)->get(route('admin.estimates'))->assertOk()->assertSee($repair->number());
        $this->get(route('admin.dashboard'))->assertOk()->assertSee($repair->number());
        $this->post(route('admin.repair-requests.release', $repair), ['review_version' => 0])->assertRedirect()->assertSessionHasNoErrors();
        $release = $repair->fresh()->currentRelease;
        $this->assertSame('100.00', $release->snapshot['total']);
        $decision = route('repair-requests.decision', $repair);
        $payload = ['release_id' => $release->id, 'decision' => 'reject', 'comment' => 'Scope changed'];
        $this->actingAs(User::factory()->create())->postJson($decision, $payload)->assertForbidden();
        $this->get(route('dashboard'))->assertOk()->assertDontSee($repair->number());
        $this->actingAs($owner)->post($decision, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('customer_rejected', $repair->fresh()->status);
        $this->assertSame('reject', $release->fresh()->decision);
        $this->postJson($decision, $payload)->assertUnprocessable();
        $this->get(route('dashboard'))->assertOk()->assertSee('Rejected')->assertDontSee('Review estimate');
    }

    public function test_gemini_credential_rejection_stops_the_run_without_fallback_or_backoff(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs(User::factory()->create())->postJson(route('repair-requests.store'), $this->payload())->assertCreated();
        $repair = RepairRequest::sole();
        Http::fake(['*' => Http::response(['error' => ['message' => 'private provider fixture']], 401)]);

        $job = (new AnalyzeRepairRequest($repair->id, 1))->withFakeQueueInteractions();
        $job->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        $job->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        Http::assertSentCount(1);
        $job->assertNotReleased();
        $this->assertSame('ai_failed', $repair->fresh()->status);
        $attempt = $repair->attempts()->sole();
        $this->assertTrue($attempt->hasCredentialFailure());
        $this->assertNull($attempt->response);
        $this->assertNull($attempt->retry_at);
        $this->actingAs($admin)->get(route('admin.estimate-review', $repair))
            ->assertOk()->assertSee('Update GEMINI_API_KEY')->assertDontSee('private provider fixture');
    }

    public function test_admin_can_retry_an_existing_401_failure_without_waiting_for_backoff(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs(User::factory()->create())->postJson(route('repair-requests.store'), $this->payload())->assertCreated();
        $repair = RepairRequest::sole();
        $repair->update(['status' => 'ai_retrying']);
        $repair->attempts()->create([
            'run' => 1, 'attempt' => 1, 'outcome' => 'failed', 'input' => [],
            'error' => 'Provider http error (HTTP 401)', 'retry_at' => now()->addMinutes(2),
        ]);
        $this->actingAs($admin)->get(route('admin.estimate-review', $repair))->assertSee('Update GEMINI_API_KEY');
        $this->post(route('admin.repair-requests.retry', $repair), ['analysis_run' => 1])->assertSessionHas('status');
        $this->assertSame(2, $repair->fresh()->ai_run);

        $this->fakeAnalysis();
        (new AnalyzeRepairRequest($repair->id, 1))->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        Http::assertNothingSent();
        (new AnalyzeRepairRequest($repair->id, 2))->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        Http::assertSentCount(1);
        $this->assertSame('draft', $repair->fresh()->status);
    }

    public function test_gemini_uses_the_previous_model_when_the_primary_is_unavailable(): void
    {
        config([
            'estimate_requests.gemini_model' => 'gemini-3.8-flash',
            'estimate_requests.gemini_fallback_model' => 'gemini-3.1-flash-lite',
        ]);
        Http::fake([
            '*gemini-3.8-flash:generateContent' => Http::response([], 404),
            '*gemini-3.1-flash-lite:generateContent' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode($this->sampleAnalysis([]))]]]]],
            ]),
        ]);
        $result = app(EstimateAiProvider::class)->analyze(['instruction' => 'Fixture', 'evidence' => [], 'files' => []]);
        $this->assertNull($result['error']);
        $this->assertSame('gemini-3.1-flash-lite', $result['model']);
        Http::assertSentCount(2);
    }

    public function test_production_requires_explicit_approval_before_sending_gemini_evidence(): void
    {
        $this->app->instance('env', 'production');
        config([
            'estimate_requests.gemini_allow_production_evidence' => false,
            'estimate_requests.gemini_model' => 'gemini-3.1-flash-lite',
            'estimate_requests.gemini_fallback_model' => null,
        ]);
        $this->fakeAnalysis();
        $provider = app(EstimateAiProvider::class);
        $input = ['instruction' => 'Fixture', 'evidence' => [], 'files' => []];
        $this->assertSame('configuration_unavailable', $provider->analyze($input)['failure_reason']);
        Http::assertNothingSent();

        config(['estimate_requests.gemini_allow_production_evidence' => true]);
        $this->assertNull($provider->analyze($input)['error']);
        Http::assertSentCount(1);
    }

    public function test_missing_gemini_configuration_goes_to_staff_review_without_retrying(): void
    {
        config(['estimate_requests.gemini_key' => null]);
        $customer = User::factory()->create();
        $this->actingAs($customer)->postJson(route('repair-requests.store'), $this->payload())->assertCreated();
        $repair = RepairRequest::sole();
        (new AnalyzeRepairRequest($repair->id, 1))->handle(app(EstimateAiProvider::class), app(DraftPricing::class));

        $this->assertSame('ai_failed', $repair->fresh()->status);
        $this->assertNull($repair->attempts()->sole()->retry_at);
        Http::assertNothingSent();
    }

    public function test_estimate_display_formats_decimal_values_without_changing_them(): void
    {
        $display = \App\Services\Estimates\EstimateDisplay::class;
        $this->assertSame('123.40', $display::money('123.400000'));
        $this->assertSame('8.125', $display::quantity('8.125000'));
        $this->assertSame('$20.00', $display::currency('20.000000'));
        $this->assertSame('1.24', $display::hours('1.236000'));
        $this->assertSame('100', $display::quantity('100.000000'));
        $this->assertSame('—', $display::money(null));
    }

    public function test_incomplete_review_saves_and_custom_price_releases_only_the_saved_values(): void
    {
        [$admin, $repair] = $this->unmatchedDraft();
        $line = $repair->draft->lines->sole();
        $save = route('admin.repair-requests.save', $repair);
        $send = route('admin.repair-requests.release', $repair);

        $this->actingAs($admin)->patch($save, $this->reviewData(0, [['line_id' => $line->id]]))->assertRedirect();
        $this->assertSame(['Unmatched work'], $line->fresh()->flags);
        $this->assertSame('0.00', $repair->draft()->sole()->total);
        $this->postJson($send, ['review_version' => 1])->assertUnprocessable()->assertJsonValidationErrors('approval');

        $item = $this->customRow($line->id);
        $this->patch($save, $this->reviewData(1, [$item]))->assertRedirect();
        $this->assertSame('37.66', $line->fresh()->line_total);
        $this->assertSame($admin->id, $line->fresh()->created_by);
        $this->assertDatabaseCount('library_tasks', 162);
        $this->assertDatabaseHas('repair_estimate_events', ['repair_request_id' => $repair->id, 'action' => 'custom_line_created', 'user_id' => $admin->id]);
        $this->get(route('admin.estimate-review', $repair))->assertOk()->assertSee('Custom estimate item')
            ->assertSee('Also save this item to the BidFreq Pricing Library for future use.');

        $form = $this->reviewData(2, [$item]);
        $form['review_note'] = '';
        $form['review_form'] = '1';
        $form['review_complete'] = '1';
        $changed = $form;
        $changed['lines'][0]['quantity'] = '2';
        $this->patchJson($send, $changed)->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->postJson($send, ['review_version' => 1])->assertUnprocessable()->assertJsonValidationErrors('review_version');
        $this->assertDatabaseCount('repair_estimate_releases', 0);
        $form['review_lines_json'] = json_encode($form['lines'], JSON_THROW_ON_ERROR);
        unset($form['lines']);
        $this->patch($send, $form)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($send, ['review_version' => 2])->assertUnprocessable();
        $release = $repair->releases()->sole();
        $this->assertSame('37.66', $release->snapshot['total']);
        $this->assertSame('custom', $release->snapshot['lines'][0]['pricing_kind']);
        $this->assertNull($release->snapshot['lines'][0]['task_id']);
        $this->assertSame('Kitchen ceiling', $release->snapshot['lines'][0]['scope']);

        $customer = $repair->customer;
        $this->actingAs($customer)->get(route('repair-requests.show', $repair))
            ->assertOk()->assertSee('Specialized ceiling repair')->assertSee('Kitchen ceiling');
        $decision = ['release_id' => $release->id, 'decision' => 'approve', 'signature' => 'Sample Customer', 'acceptance' => '1'];
        $this->post(route('repair-requests.decision', $repair), $decision)->assertRedirect();
        $this->postJson(route('repair-requests.decision', $repair), $decision)->assertUnprocessable();
        $this->assertDatabaseCount('projects', 1);
    }

    public function test_opt_in_publishes_a_separate_audited_library_task_and_preserves_the_estimate(): void
    {
        [$admin, $repair] = $this->unmatchedDraft();
        $line = $repair->draft->lines->sole();
        $this->actingAs($admin)->patch(route('admin.repair-requests.save', $repair), $this->reviewData(0, [
            $this->customRow($line->id) + ['publish' => true],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $line->refresh();
        $task = LibraryTask::findOrFail($line->published_task_id);
        $this->assertStringStartsWith('BF-C-', $task->task_id);
        $this->assertSame('30.124000', $task->bidfreq_standard_rate);
        $this->assertSame('37.66', $line->line_total);
        $this->assertNull($line->task_id);
        $this->assertNull($line->library_version_id);
        $this->assertSame($admin->id, $line->published_by);
        $this->assertNull($task->evergreen_typical);
        $this->assertNull($task->standard_hours);
        $this->assertDatabaseHas('library_versions', ['id' => $task->library_version_id, 'action' => 'custom_publish', 'user_id' => $admin->id]);
        $this->assertDatabaseHas('library_task_changes', ['task_id' => $task->task_id, 'library_version_id' => $task->library_version_id]);
        $this->assertDatabaseHas('repair_estimate_events', ['repair_request_id' => $repair->id, 'action' => 'custom_line_published', 'user_id' => $admin->id]);
        $this->postJson(route('admin.repair-requests.lines.publish', [$repair, $line->id]), ['review_version' => 1])
            ->assertOk()->assertJsonPath('task_id', $task->task_id);
        $this->assertDatabaseCount('library_tasks', 163);

        $format = app(\App\Services\Library\LibraryFormat::class);
        $export = $format->row($task);
        $this->assertSame($export, $format->normalizedRow($format->normalize(array_map(fn ($value) => $value ?? '', $export))));
        $this->get(route('admin.library.edit', $task))->assertOk();
        $this->post(route('admin.repair-requests.release', $repair), ['review_version' => 1])->assertRedirect();
        $release = $repair->releases()->sole();
        app(PricingLibrary::class)->edit($task, array_replace($export, ['bidfreq_standard_rate' => '50']), $admin, (string) $task->library_version_id);
        $this->assertSame('30.124000', $release->fresh()->snapshot['lines'][0]['rate']);
        $this->assertSame('37.66', $release->fresh()->snapshot['total']);
    }

    public function test_failed_publication_keeps_the_saved_line_and_can_be_retried_safely(): void
    {
        [$admin, $repair] = $this->unmatchedDraft();
        $line = $repair->draft->lines->sole();
        $failed = false;
        Event::listen('eloquent.creating: '.LibraryTask::class, function (LibraryTask $task) use (&$failed) {
            if (!$failed && str_starts_with($task->task_id, 'BF-C-')) {
                $failed = true;
                throw new \RuntimeException('private publication failure fixture');
            }
        });

        $publish = route('admin.repair-requests.lines.publish', [$repair, $line->id]);
        $this->actingAs($repair->customer)->postJson($publish, ['review_version' => 0])->assertForbidden();
        $this->actingAs($admin)->patch(route('admin.repair-requests.save', $repair), $this->reviewData(0, [
            $this->customRow($line->id) + ['publish' => true],
        ]))->assertRedirect()->assertSessionHas('error', fn ($message) => str_contains($message, 'kept in the estimate')
            && ! str_contains($message, 'private publication'));
        $this->assertTrue($line->fresh()->publish_requested);
        $this->assertSame('37.66', $line->fresh()->line_total);
        $this->assertDatabaseCount('library_tasks', 162);
        $this->assertDatabaseCount('library_versions', 1);
        $this->get(route('admin.estimate-review', $repair))->assertOk()->assertSee('Retry Library publishing');
        $this->postJson($publish, ['review_version' => 0])->assertUnprocessable()->assertJsonValidationErrors('publish');
        $this->postJson($publish, ['review_version' => 1])->assertOk();
        $this->assertDatabaseCount('library_tasks', 163);
        $this->assertFalse($line->fresh()->publish_requested);
    }

    public function test_invalid_custom_pricing_and_repeated_scope_do_not_enter_releasable_totals(): void
    {
        [$admin, $repair] = $this->unmatchedDraft();
        $line = $repair->draft->lines->sole();
        $item = $this->customRow($line->id);
        $save = route('admin.repair-requests.save', $repair);
        $this->actingAs($admin)->patchJson($save, $this->reviewData(0, [
            array_replace($item, ['quantity' => '0', 'rate' => '-1']),
        ]))->assertUnprocessable()->assertJsonValidationErrors(['lines.0.quantity', 'lines.0.rate']);
        $this->patchJson($save, $this->reviewData(0, [
            array_replace($item, ['unit' => '123']),
        ]))->assertUnprocessable()->assertJsonValidationErrors('lines.0.unit');

        $new = $this->customRow();
        $response = $this->from(route('admin.estimate-review', $repair))->patch($save, $this->reviewData(0, [
            $item, array_replace($new, ['quantity' => '-1', 'description' => 'Unsaved second repair']),
        ]))->assertRedirect()->assertSessionHasErrors('lines.1.quantity');
        $this->followRedirects($response)->assertSee('Unsaved second repair');

        $this->patch($save, $this->reviewData(0, [$item, $new]))->assertRedirect()->assertSessionHasNoErrors();
        $draft = $repair->draft()->sole();
        $this->assertSame('0.00', $draft->total);
        $this->assertCount(2, $draft->lines->filter(fn ($line) => in_array(DraftPricing::DUPLICATE_SCOPE, $line->flags, true)));
        $this->postJson(route('admin.repair-requests.release', $repair), ['review_version' => 1])->assertUnprocessable();
        $this->patch($save, $this->reviewData(1, [
            $item, array_replace($new, ['line_id' => $draft->lines->last()->id, 'scope' => 'Upstairs hall']),
        ]))->assertRedirect();
        $this->assertSame('75.32', $draft->fresh()->total);
    }

    public function test_saved_gemini_response_survives_pricing_failure_and_queue_redelivery(): void
    {
        $this->actingAs(User::factory()->create())->postJson(route('repair-requests.store'), $this->payload())->assertCreated();
        $repair = RepairRequest::sole();
        $this->fakeAnalysis();
        $failed = false;
        Event::listen('eloquent.creating: '.RepairDraft::class, function () use (&$failed) {
            if (!$failed) {
                $failed = true;
                throw new \RuntimeException('private database persistence fixture');
            }
        });
        $job = (new AnalyzeRepairRequest($repair->id, 1))->withFakeQueueInteractions();
        $job->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        $job->assertReleased(60);
        $attempt = $repair->attempts()->sole();
        $this->assertSame('response_received', $attempt->outcome);
        $this->assertNotNull($attempt->validated_text);
        $this->assertDatabaseCount('repair_drafts', 0);
        $job->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        Http::assertSentCount(1);

        $this->travel(60)->seconds();
        $job->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        $job->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        Http::assertSentCount(1);
        $this->assertDatabaseCount('repair_drafts', 1);
        $this->assertDatabaseCount('repair_ai_attempts', 1);
        $this->assertSame('succeeded', $attempt->fresh()->outcome);
        $this->assertNull($attempt->fresh()->validated_text);
        $this->assertNotNull($attempt->fresh()->response);
    }

    public function test_interrupted_ai_worker_lease_prevents_an_overlapping_provider_call(): void
    {
        $this->actingAs(User::factory()->create())->postJson(route('repair-requests.store'), $this->payload())->assertCreated();
        $repair = RepairRequest::sole();
        $previous = $repair->attempts()->create([
            'run' => 1, 'attempt' => 1, 'outcome' => 'running', 'lease_token' => (string) Str::uuid(),
            'lease_expires_at' => now()->addSeconds(30), 'input' => [
                'instruction' => 'Fixture', 'files' => [], 'evidence' => ['library' => []],
            ],
        ]);
        $this->fakeAnalysis();
        $job = (new AnalyzeRepairRequest($repair->id, 1))->withFakeQueueInteractions();
        $job->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        Http::assertNothingSent();
        $this->travel(31)->seconds();
        $job->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        $job->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        Http::assertSentCount(1);
        $this->assertSame('failed', $previous->fresh()->outcome);
        $this->assertSame('succeeded', $repair->attempts()->where('attempt', 2)->sole()->outcome);
        $this->assertDatabaseCount('repair_drafts', 1);
    }

    public function test_terminal_database_job_failure_waits_for_the_lease_and_preserves_the_checkpoint(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs(User::factory()->create())->postJson(route('repair-requests.store'), $this->payload())->assertCreated();
        $repair = RepairRequest::sole();
        $attempt = $repair->attempts()->create([
            'run' => 1, 'attempt' => 1, 'outcome' => 'response_received',
            'lease_token' => (string) Str::uuid(), 'lease_expires_at' => now()->addSeconds(30),
            'validated_text' => json_encode($this->sampleAnalysis([]), JSON_THROW_ON_ERROR),
            'input' => ['files' => [], 'evidence' => ['library' => []]],
        ]);
        Queue::swap($this->realQueue);
        AnalyzeRepairRequest::dispatch($repair->id, 1)->onConnection('database');
        $queue = Queue::connection('database');
        $removed = $queue->pop();
        $removed->fail(new \RuntimeException('Terminal queue fixture'));
        $this->assertTrue($removed->isDeleted());
        $this->assertSame('ai_pending', $repair->fresh()->status);
        $this->assertNull($queue->pop());
        $this->actingAs($admin)->post(route('admin.repair-requests.retry', $repair))->assertSessionHas('error');
        $this->assertNotNull($attempt->fresh()->lease_token);
        $this->travel(1)->seconds();
        $this->patch(route('admin.repair-requests.nte', $repair), ['nte' => '20.00'])->assertSessionHasNoErrors();

        $this->travel(32)->seconds();
        $finalizer = $queue->pop();
        $this->assertNotNull($finalizer);
        $finalizer->fire();
        $this->assertSame('ai_failed', $repair->fresh()->status);
        $this->assertNull($attempt->fresh()->lease_token);
        $this->assertNotNull($attempt->fresh()->validated_text);
        Http::assertNothingSent();
        Mail::shouldReceive('raw')->once()->andThrow(new \RuntimeException('Private SMTP fixture'));
        try {
            (new SendRepairRequestNotice($repair->id, 'failed', $admin->id))->handle();
            $this->fail('A mail transport failure must surface as a queue error.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Request email delivery failed.', $exception->getMessage());
        }
        $this->assertSame('ai_failed', $repair->fresh()->status);
    }

    public function test_admin_can_recover_an_expired_checkpoint_once_and_stale_finalizers_cannot_interrupt_it(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($owner)->postJson(route('repair-requests.store'), $this->payload())->assertCreated();
        $repair = RepairRequest::sole();
        $attempt = $repair->attempts()->create([
            'run' => 1, 'attempt' => 1, 'outcome' => 'response_received',
            'lease_token' => (string) Str::uuid(), 'lease_expires_at' => now()->addSeconds(30),
            'validated_text' => json_encode($this->sampleAnalysis([]), JSON_THROW_ON_ERROR),
            'input' => ['files' => [], 'evidence' => ['library' => []]],
        ]);
        (new AnalyzeRepairRequest($repair->id, 1))->failed(new \RuntimeException('Worker stopped'));
        $finalizer = Queue::pushed(AnalyzeRepairRequest::class)->last();
        $this->assertNotNull($finalizer->terminalFence);
        $this->travel(32)->seconds();
        $retry = route('admin.repair-requests.retry', $repair);
        $this->postJson($retry)->assertForbidden();
        $this->actingAs($admin)->post($retry)->assertSessionHas('status', 'The saved AI response is queued for recovery.');
        $this->post($retry)->assertSessionHas('error');
        Queue::assertPushed(AnalyzeRepairRequest::class, 3); // Intake, terminal check, and one Admin recovery.
        $this->assertSame(1, $repair->fresh()->ai_run);

        $finalizer->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        $this->assertSame('ai_retrying', $repair->fresh()->status);
        $job = new AnalyzeRepairRequest($repair->id, 1);
        $job->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        $job->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        Http::assertNothingSent();
        $this->assertSame('succeeded', $attempt->fresh()->outcome);
        $this->assertDatabaseCount('repair_drafts', 1);
    }

    public function test_gemini_logs_each_call_and_excludes_provider_bodies_and_customer_data(): void
    {
        $this->actingAs(User::factory()->create())->postJson(route('repair-requests.store'), $this->payload())->assertCreated();
        $repair = RepairRequest::sole();
        $logs = new \Monolog\Handler\TestHandler;
        Log::channel('daily')->getLogger()->pushHandler($logs);
        try {
            Http::fake([
                '*gemini-3.8-flash:generateContent' => Http::response(['error' => 'private provider error fixture'], 503),
                '*gemini-3.1-flash-lite:generateContent' => Http::response($this->analysisResponse()),
            ]);
            (new AnalyzeRepairRequest($repair->id, 1))->withFakeQueueInteractions()->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
            $records = collect($logs->getRecords())->map(fn ($record) => $record->context);
            $calls = $records->where('action', 'ai.provider.completed')->values();
            $this->assertCount(2, $calls);
            $this->assertSame(['try_fallback', 'stop'], $calls->pluck('retry_decision')->all());
            $this->assertSame([503, 200], $calls->pluck('http_status')->all());
            $this->assertSame([$repair->id, $repair->id], $calls->pluck('repair_request_id')->all());
            $this->assertSame([1, 1], $calls->pluck('analysis_run')->all());
            $this->assertSame([1, 1], $calls->pluck('worker_attempt')->all());
            $this->assertCount(2, $records->where('action', 'ai.provider.started'));
            $this->assertGreaterThanOrEqual(0, $calls[0]['duration_ms']);
            $this->assertStringNotContainsString('private provider error fixture', $records->toJson());
            $this->assertStringNotContainsString('test-key', $records->toJson());
            $this->assertStringNotContainsString('First test room', $records->toJson());
            Http::assertSentCount(2);
        } finally {
            Log::channel('daily')->getLogger()->popHandler();
        }
    }

    public function test_review_requires_csrf_and_intake_rejects_unsafe_file_types(): void
    {
        $customer = User::factory()->create();
        $payload = $this->payload();
        $text = UploadedFile::fake()->createWithContent('invalid.jpg', '<p>This is text, not an image.</p>');
        $payload['photos'][0] = new UploadedFile($text->getPathname(), 'invalid.jpg', 'image/jpeg', UPLOAD_ERR_OK, true);
        $this->actingAs($customer)->postJson(route('repair-requests.store'), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('photos.0');
        $this->assertDatabaseCount('repair_requests', 0);

        [$admin, $repair] = $this->unmatchedDraft();
        $this->actingAs($admin);
        $environment = app()->environment();
        app()->instance('env', 'local');
        try {
            $this->patchJson(route('admin.repair-requests.save', $repair), $this->reviewData(0, []))->assertStatus(419);
        } finally {
            app()->instance('env', $environment);
        }
        $this->assertSame(0, $repair->draft()->sole()->review_version);
    }

    public function test_measurement_correction_keeps_customer_inputs_and_reanalysis_keeps_custom_pricing(): void
    {
        [$admin, $repair] = $this->unmatchedDraft();
        $line = $repair->draft->lines->sole();
        $item = $this->customRow($line->id);
        $save = route('admin.repair-requests.save', $repair);
        $measurements = route('admin.repair-requests.measurements', $repair);
        $this->actingAs($admin)->patch($save, $this->reviewData(0, [$item]))->assertRedirect();

        $this->patch($measurements, [
            'measurement_review_version' => '1', 'home_sqft' => '1450', 'stories' => '2',
            'dimensions' => [['label' => 'First room', 'area' => '22']], 'measurement_note' => 'Verified the floor plan.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $repair->refresh();
        $this->assertSame('1500.00', $repair->home_sqft);
        $this->assertSame('1450.00', $repair->estimateMeasurements()['home_sqft']);
        $this->assertContains(DraftPricing::MEASUREMENTS_CHANGED, $line->fresh()->flags);
        $this->assertSame('0.00', $repair->draft->total);
        $this->postJson(route('admin.repair-requests.release', $repair), ['review_version' => 2])->assertUnprocessable();

        $this->patch($save, $this->reviewData(2, [$item + ['confirmed' => true]]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('37.66', $line->fresh()->line_total);
        $this->post(route('admin.repair-requests.retry', $repair))->assertRedirect();
        (new AnalyzeRepairRequest($repair->id, 2))->withFakeQueueInteractions()->handle(app(EstimateAiProvider::class), app(DraftPricing::class));

        Http::assertSent(function ($request) {
            $body = json_decode($request['contents'][0]['parts'][0]['text'], true);
            return $body['home_sqft'] === '1450.00' && $body['damaged_areas'][0]['area'] === '22';
        });
        $this->assertSame('37.66', $line->fresh()->line_total);
        $this->assertDatabaseCount('repair_drafts', 1);
        $this->assertNotSame(3, $repair->draft()->sole()->review_version);
    }

    public function test_existing_draft_keeps_its_library_price_snapshot_when_a_task_changes_pricing_mode(): void
    {
        [$admin, $repair] = $this->unmatchedDraft();
        $line = $repair->draft->lines->sole();
        $quote = ['line_id' => $line->id, 'task_id' => 'BF-T-079', 'quantity' => '2', 'rate' => '15'];
        $fixed = ['task_id' => 'BF-T-001', 'quantity' => '4', 'rate' => '1.50', 'override_reason' => 'Agreed scope adjustment'];
        $save = route('admin.repair-requests.save', $repair);
        $this->actingAs($admin)->patch($save, $this->reviewData(0, [$quote, $fixed]))->assertRedirect()->assertSessionHasNoErrors();
        $fixed['line_id'] = $repair->draft()->sole()->lines()->where('task_id', 'BF-T-001')->sole()->id;
        $library = app(PricingLibrary::class);
        foreach (['BF-T-079' => '50', 'BF-T-001' => 'Quote by scope'] as $taskId => $newRate) {
            $task = LibraryTask::findOrFail($taskId);
            $fields = array_replace($library->format->row($task), ['bidfreq_standard_rate' => $newRate]);
            $library->edit($task, $fields, $admin, (string) $task->library_version_id);
        }

        $this->get(route('admin.estimate-review', $repair))->assertOk()->assertSee('value="15"', false);
        $this->patch($save, $this->reviewData(1, [$quote, $fixed]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('15.000000', $line->fresh()->rate);
        $this->assertSame('1.250000', $repair->draft()->sole()->lines()->whereKey($fixed['line_id'])->sole()->original_rate);
        $this->assertSame('36.00', $repair->draft()->sole()->total);
    }

    public function test_quantity_and_unit_reasons_survive_repeated_unchanged_saves_and_block_release(): void
    {
        [$admin, $repair] = $this->unmatchedDraft();
        $draft = $repair->draft()->sole();
        $draft->lines()->delete();
        $rows = [];
        $reasons = ['Invalid quantity basis', 'Unit does not match the Library', DraftPricing::CONFIRM_UNIT, DraftPricing::MEASUREMENTS_CHANGED];
        foreach ($reasons as $index => $reason) {
            $task = $index === 2 ? 'BF-T-027' : 'BF-T-001';
            $line = $draft->lines()->create([
                'task_id' => $task, 'name' => 'Review fixture', 'quantity' => '2',
                'source' => 'ai', 'evidence' => [], 'flags' => [$reason],
            ]);
            $rows[] = ['line_id' => $line->id, 'task_id' => $task, 'quantity' => '2.000', 'scope' => "Area $index", 'rate' => '5', 'override_reason' => 'Verified repair rate'];
        }
        $this->actingAs($admin);
        $save = route('admin.repair-requests.save', $repair);
        $release = route('admin.repair-requests.release', $repair);
        foreach ([0, 1] as $version) {
            $this->patch($save, $this->reviewData($version, $rows))->assertSessionHasNoErrors();
            foreach ($draft->lines()->get() as $index => $line) {
                $this->assertContains($reasons[$index], $line->flags);
                $this->assertNull($line->line_total);
            }
            $this->postJson($release, ['review_version' => $version + 1])->assertUnprocessable();
        }
        foreach ($rows as &$row) {
            $row['quantity'] = '3';
        }
        unset($row);
        $this->patch($save, $this->reviewData(2, $rows))->assertSessionHasNoErrors();
        $this->assertSame([[], [$reasons[1]], [$reasons[2]], []], $draft->lines()->get()->pluck('flags')->all());
        $this->postJson($release, ['review_version' => 3])->assertUnprocessable();
        $rows[1]['confirmed'] = $rows[2]['confirmed'] = true;
        $this->patch($save, $this->reviewData(3, $rows))->assertSessionHasNoErrors();
        unset($rows[1]['confirmed'], $rows[2]['confirmed']);
        $this->patch($save, $this->reviewData(4, $rows))->assertSessionHasNoErrors();
        $this->post($release, ['review_version' => 5])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('60.00', $repair->releases()->sole()->snapshot['total']);
    }

    public function test_revision_reply_can_be_explicitly_reanalysed_without_overwriting_the_release(): void
    {
        [$admin, $repair] = $this->unmatchedDraft();
        $owner = $repair->customer;
        $row = $this->customRow($repair->draft->lines->sole()->id);
        $releaseRoute = route('admin.repair-requests.release', $repair);
        $decision = route('repair-requests.decision', $repair);
        $retry = route('admin.repair-requests.retry', $repair);
        $this->actingAs($admin)->patch(route('admin.repair-requests.save', $repair), $this->reviewData(0, [$row]))->assertSessionHasNoErrors();
        $this->post($releaseRoute, ['review_version' => 1])->assertSessionHasNoErrors();
        $first = $repair->releases()->sole();
        $this->actingAs($owner)->post($decision, [
            'release_id' => $first->id, 'decision' => 'revise', 'comment' => 'Review the affected area.',
        ])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('admin.repair-requests.disposition', $repair), [
            'action' => 'needs_info', 'message' => 'Please confirm the room.',
        ])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('repair-requests.respond', $repair), ['message' => 'It is the kitchen.'])->assertSessionHasNoErrors();
        $this->assertSame('revision_requested', $repair->fresh()->status);

        $prior = $first->fresh()->toArray();
        $this->actingAs($admin)->get(route('admin.estimate-review', $repair))->assertSee('Analyze revision with AI');
        $this->post($retry, ['analysis_run' => 1])->assertSessionHas('status');
        $this->post($retry, ['analysis_run' => 1])->assertSessionHas('error');
        $this->assertSame('ai_pending', $repair->fresh()->status);
        $job = new AnalyzeRepairRequest($repair->id, 2);
        $job->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        Http::assertSent(function ($request) {
            $evidence = json_decode($request['contents'][0]['parts'][0]['text'], true);
            return ($evidence['revision_request'] ?? null) === 'Review the affected area.'
                && in_array('It is the kitchen.', $evidence['follow_up'], true);
        });
        $this->assertSame('revision_requested', $repair->fresh()->status);
        $this->assertSame($prior, $first->fresh()->toArray());
        $draft = $repair->draft()->sole();
        $rows = $draft->lines->map(fn ($line) => $line->pricing_kind === 'custom' ? $row : [
            'line_id' => $line->id, 'exclude' => true, 'exclusion_reason' => 'outside_scope',
        ])->all();
        $this->patch(route('admin.repair-requests.save', $repair), $this->reviewData($draft->review_version, $rows))->assertSessionHasNoErrors();
        $this->post($releaseRoute, ['review_version' => $draft->fresh()->review_version])->assertSessionHasNoErrors();
        $new = $repair->fresh()->currentRelease;
        $this->assertSame(2, $new->version);
        $this->actingAs($owner)->postJson($decision, [
            'release_id' => $first->id, 'decision' => 'approve', 'signature' => 'Sample Customer', 'acceptance' => '1',
        ])->assertUnprocessable();
        $this->post($decision, [
            'release_id' => $new->id, 'decision' => 'approve', 'signature' => 'Sample Customer', 'acceptance' => '1',
        ])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post($retry, ['analysis_run' => 2])->assertSessionHas('error');
        $this->assertSame($prior, $first->fresh()->toArray());
        $this->assertDatabaseCount('projects', 1);
    }

    public function test_updating_request_nte_preserves_the_verdict_in_a_released_estimate(): void
    {
        [$admin, $repair] = $this->unmatchedDraft();
        $row = $this->customRow($repair->draft->lines->sole()->id);
        $this->actingAs($admin)->patch(route('admin.repair-requests.save', $repair), $this->reviewData(0, [$row]))->assertSessionHasNoErrors();
        $this->post(route('admin.repair-requests.release', $repair), ['review_version' => 1])->assertSessionHasNoErrors();
        $release = $repair->releases()->sole();
        $snapshot = $release->snapshot;
        $this->assertSame('15.00', $snapshot['nte']);
        $this->assertTrue($snapshot['over_nte']);
        $nte = route('admin.repair-requests.nte', $repair);
        $this->patch($nte, ['nte' => '100', 'expected_nte' => '15.00'])->assertSessionHasNoErrors();
        $this->patchJson($nte, ['nte' => '50', 'expected_nte' => '15.00'])->assertUnprocessable();
        $this->assertSame('100.00', $repair->fresh()->nte);
        $this->assertSame($snapshot, $release->fresh()->snapshot);
        $audit = $repair->events()->where('action', 'nte_updated')->sole()->details;
        $this->assertSame('15.00', $audit['before']);
        $this->assertSame('100.00', $audit['after']);
        $this->assertSame(1, $audit['latest_release_version']);
        $this->get(route('admin.estimate-review', $repair))->assertSee('Over released NTE of $15.00')->assertSee('value="100.00"', false);
    }

    public function test_a_second_worker_cannot_start_gemini_while_the_first_worker_is_in_the_provider_call(): void
    {
        $this->actingAs(User::factory()->create())->postJson(route('repair-requests.store'), $this->payload())->assertCreated();
        $repair = RepairRequest::sole();
        $second = (new AnalyzeRepairRequest($repair->id, 1))->withFakeQueueInteractions();
        $enteredProvider = false;
        Http::fake(function () use ($second, &$enteredProvider) {
            $this->assertFalse($enteredProvider, 'Two workers entered the provider call.');
            $enteredProvider = true;
            $second->handle(app(EstimateAiProvider::class), app(DraftPricing::class));

            return Http::response($this->analysisResponse());
        });
        (new AnalyzeRepairRequest($repair->id, 1))->handle(app(EstimateAiProvider::class), app(DraftPricing::class));
        Http::assertSentCount(1);
        $this->assertSame('succeeded', $repair->attempts()->sole()->outcome);
        $this->assertDatabaseCount('repair_drafts', 1);
    }

    private function unmatchedDraft(): array
    {
        $admin = $this->importLibrary();
        $this->actingAs(User::factory()->create())->postJson(route('repair-requests.store'), $this->payload())->assertCreated();
        $repair = RepairRequest::sole();
        $this->fakeAnalysis();
        (new AnalyzeRepairRequest($repair->id, 1))->withFakeQueueInteractions()->handle(app(EstimateAiProvider::class), app(DraftPricing::class));

        return [$admin, $repair];
    }

    private function reviewData(int $version, array $lines): array
    {
        return [
            'review_version' => $version, 'complaint' => 'Sample complaint', 'cause' => 'Private draft cause',
            'correction' => 'Sample repair', 'complications' => 'Sample complications',
            'review_note' => 'Confirmed the repair scope.', 'lines' => $lines,
        ];
    }

    private function customRow(?int $lineId = null): array
    {
        return [
            'line_id' => $lineId, 'pricing_kind' => 'custom', 'description' => 'Specialized ceiling repair',
            'unit' => 'hour', 'scope' => 'Kitchen ceiling', 'quantity' => '1.25', 'rate' => '30.124',
        ];
    }

    private function fakeAnalysis(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->analysisResponse())]);
    }

    private function analysisResponse(): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => json_encode($this->sampleAnalysis([]))]]]]]];
    }

    private function payload(?string $key = null): array
    {
        return [
            'submission_key' => $key ?? (string) Str::uuid(),
            'street_address' => '123 Sample Lane', 'city' => 'Austin', 'state' => 'TX', 'zip' => '78745',
            'home_sqft' => '1500', 'stories' => 2, 'priority' => 'high', 'nte' => '15.00',
            'descriptions' => [['trade' => 'Drywall / Paint', 'description' => 'First test room']],
            'dimensions' => [['label' => 'First room', 'area' => '20.004']],
            'photos' => [UploadedFile::fake()->image('first.jpg'), UploadedFile::fake()->image('second.jpg')],
            'photo_trades' => ['Drywall / Paint', 'Drywall / Paint'],
            'documents' => [UploadedFile::fake()->createWithContent('note.txt', 'Sample supporting evidence.')],
            'consent' => '1',
        ];
    }

    private function sampleAnalysis(array $items): array
    {
        return [
            'complaint' => 'Sample complaint', 'cause' => 'Private draft cause',
            'correction' => 'Sample repair', 'complications' => 'Sample complications',
            'uncertainty' => 'Confirm on review.', 'confidence' => 0.7,
            'items' => $items, 'unmatched' => ['Unmatched sample work'], 'assumptions' => [], 'risk_flags' => [],
            'total' => 999,
        ];
    }

    private function importLibrary(): User
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $library = app(PricingLibrary::class);
        $path = base_path('bidfreq-pricing-data-v3.csv');
        $library->apply($library->preview($path, basename($path), $admin)->id, $admin);

        return $admin;
    }
}
