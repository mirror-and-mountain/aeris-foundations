<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use LogicException;
use MM\Aeris\Organizations\Models\Organization;
use MM\Aeris\Sites\Models\SiteSyncRun;
use MM\Aeris\Support\Problems\OperationFailure;
use MM\Aeris\Support\Problems\OperationProblems;
use MM\Aeris\Support\Problems\Problem;
use RuntimeException;
use Tests\TestCase;

class OperationProblemsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Failures map to fixed problems, and unexpected errors never expose their message.
     *
     * @return void
     */
    public function test_classification_maps_failures_and_hides_unexpected_messages(): void
    {
        $this->assertSame(Problem::WorkerUnreachable, OperationFailure::classify(new ConnectionException('refused'))['problem']);
        $this->assertSame(Problem::OperationFailed, OperationFailure::classify(new RuntimeException('Readable'))['problem']);
        $typed = OperationFailure::classify(OperationFailure::because(Problem::DestinationChanged, 'Changed', 'detail'));
        $this->assertSame([Problem::DestinationChanged, 'Changed', 'detail'], [$typed['problem'], $typed['message'], $typed['detail']]);

        $unexpected = OperationFailure::classify(new LogicException('/private/path/secret'));
        $this->assertSame(Problem::Unexpected, $unexpected['problem']);
        $this->assertSame('LogicException', $unexpected['detail']);
        $this->assertStringNotContainsString('secret', $unexpected['message']);
    }

    /**
     * Retrying problems stay quiet until the failure count or duration threshold is reached.
     *
     * @return void
     */
    public function test_retrying_problems_stay_quiet_until_a_threshold_is_reached(): void
    {
        $run = $this->syncRun();
        $query = SiteSyncRun::query()->whereKey($run->id)->where('state', 'running');

        $this->assertTrue(OperationProblems::attempt($query, $run, new ConnectionException('refused')));
        $run->refresh();
        $this->assertSame(Problem::WorkerUnreachable, OperationProblems::problem($run));
        $this->assertTrue(OperationProblems::quiet($run));
        $this->assertFalse(OperationProblems::visible($run));

        $this->travel(Problem::QUIET_SECONDS + 1)->seconds();
        $this->assertTrue(OperationProblems::visible($run->refresh()));

        $this->travelBack();
        $run->update(['failing_since' => now()]);
        OperationProblems::record($query, new ConnectionException('refused'));
        OperationProblems::record($query, new ConnectionException('refused'));
        $this->assertSame(Problem::QUIET_FAILURES, $run->refresh()->failure_count);
        $this->assertTrue(OperationProblems::visible($run));

        OperationProblems::clear($query);
        $this->assertNull(OperationProblems::problem($run->refresh()));
    }

    /**
     * A problem that needs a decision stops retries and is held as unconfirmed.
     *
     * @return void
     */
    public function test_problems_that_need_a_decision_are_held_instead_of_retried(): void
    {
        $run = $this->syncRun();
        $query = SiteSyncRun::query()->whereKey($run->id)->where('state', 'running');

        $this->assertFalse(OperationProblems::attempt($query, $run,
            OperationFailure::because(Problem::DestinationChanged, 'The destination changed.')));
        $run->refresh();
        $this->assertSame('unknown', $run->state);
        $this->assertSame(Problem::DestinationChanged, OperationProblems::problem($run));
        $this->assertTrue(OperationProblems::visible($run));
        $this->assertFalse(OperationProblems::attempt($query, $run, new ConnectionException('refused')));
    }

    /**
     * Create a running sync run to record problems against.
     *
     * @return SiteSyncRun Running sync run.
     */
    private function syncRun(): SiteSyncRun
    {
        $site = Organization::create(['name' => 'Example organization', 'slug' => 'example-org'])->sites()
            ->create(['application' => 'meros', 'slug' => 'example', 'title' => 'Example']);
        $run = SiteSyncRun::create(['site_id' => $site->id, 'source' => 'development', 'destination' => 'staging']);
        $run->update(['state' => 'running', 'phase' => 'synchronizing']);

        return $run;
    }
}
