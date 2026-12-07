<?php

namespace MM\Aeris\Api\Services;

use Exception;
use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use LogicException;
use MM\Aeris\Api\Jobs\DeliverWebhook;
use MM\Aeris\Api\Models\WebhookDelivery;
use MM\Aeris\Api\Models\WebhookEndpoint;
use MM\Aeris\Api\Models\WebhookEvent;
use MM\Aeris\Portal\Models\PortalSetting;
use RuntimeException;

class WebhookDeliveries
{
    /**
     * Recover due outbox entries, including abandoned queue leases, in bounded batches.
     *
     * @return int Number queued.
     */
    public function dispatchDue(): int
    {
        $connection = config('aeris.webhook_queue_connection', 'database');
        if (! in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis'], true)
            || (int) config('queue.connections.'.$connection.'.retry_after', 0) <= 20) {
            throw new LogicException('Webhook delivery requires a durable database/Redis queue with retry_after greater than 20 seconds.');
        }
        $lock = Cache::lock('aeris.webhook-dispatch', 55);
        if (! $lock->get()) {
            return 0;
        }
        try {
            $queue = config('aeris.webhook_queue') ?: config('queue.connections.'.$connection.'.queue', 'default');
            WebhookDelivery::where('state', 'pending')->where('attempts', '>=', 8)
                ->where(fn ($query) => $query->whereNull('lease')->orWhere('leased_until', '<=', now()))
                ->update(['state' => 'failed', 'next_attempt_at' => null, 'lease' => null, 'leased_until' => null,
                    'error' => 'The delivery attempt limit was reached; the last attempt may have completed without acknowledgement.']);
            $slots = min(10, max(0, 20 - Queue::connection($connection)->size($queue)),
                max(0, 20 - WebhookDelivery::where('state', 'pending')->whereNotNull('lease')->where('leased_until', '>', now())->count()));
            $ids = WebhookDelivery::where('state', 'pending')->where('next_attempt_at', '<=', now())
                ->where(fn ($query) => $query->whereNull('lease')->orWhere('leased_until', '<=', now()))
                ->orderBy('next_attempt_at')->limit($slots)->pluck('id');
            $count = 0;
            foreach ($ids as $id) {
                $lease = (string) Str::uuid();
                $claimed = WebhookDelivery::whereKey($id)->where('state', 'pending')
                    ->where(fn ($query) => $query->whereNull('lease')->orWhere('leased_until', '<=', now()))
                    ->update(['lease' => $lease, 'leased_until' => now()->addMinutes(5), 'started_at' => null]);
                if (! $claimed) {
                    continue;
                }
                try {
                    Bus::dispatch((new DeliverWebhook($id, $lease))->onConnection($connection)->onQueue($queue));
                    $count++;
                } catch (Exception $exception) {
                    WebhookDelivery::whereKey($id)->where('lease', $lease)->update([
                        'lease' => null, 'leased_until' => null, 'next_attempt_at' => now()->addMinute(),
                        'error' => 'Delivery could not be queued; the scheduler will retry.',
                    ]);
                    report(new RuntimeException('Webhook delivery could not be queued ('.class_basename($exception).'). Check queue connectivity and migrations.'));
                    break;
                }
            }

            return $count;
        } finally {
            $lock->release();
        }
    }

    /**
     * Send one leased delivery, signing the exact bytes with the current endpoint secret.
     *
     * @param  string  $id  The durable delivery UUID.
     * @param  string  $lease  The dispatch fence.
     * @return void
     */
    public function deliver(string $id, string $lease): void
    {
        $claimed = WebhookDelivery::whereKey($id)->where('state', 'pending')->where('lease', $lease)
            ->where('leased_until', '>', now())->whereNull('started_at')->where('attempts', '<', 8)
            ->update(['started_at' => now(), 'attempts' => DB::raw('attempts + 1')]);
        if (! $claimed) {
            return;
        }
        $delivery = WebhookDelivery::findOrFail($id);
        $endpoint = WebhookEndpoint::find($delivery->webhook_endpoint_id);
        $event = WebhookEvent::find($delivery->webhook_event_id);
        if (! $endpoint || ! $event) {
            return; // Cascading subscription/organization deletion cancels queued deliveries.
        }
        if (! $endpoint->enabled || ! in_array($event->type, $endpoint->events, true)
            || ($endpoint->organization_id !== null && ($endpoint->organization_id !== $event->organization_id
                || ! PortalSetting::current()->organizationsEnabled()))) {
            WebhookDelivery::whereKey($id)->where('lease', $lease)->update(['state' => 'cancelled',
                'error' => 'Subscription disabled, event deselected or organization scope unavailable.', 'lease' => null, 'leased_until' => null]);

            return;
        }
        try {
            $options = app(WebhookDestination::class)->options($endpoint->url);
            $options['progress'] = function (int|float $total, int|float $downloaded): void {
                if ($downloaded > 65536) {
                    throw new RuntimeException('The receiver response exceeded the 64 KiB limit.');
                }
            };
            $body = json_encode($event->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $timestamp = (string) now()->timestamp;
            $signature = hash_hmac('sha256', $timestamp.'.'.$body, $endpoint->signing_secret);
            // The stream handler cannot enforce cURL DNS pins.
            $response = Http::withOptions($options)->setHandler(new CurlHandler)->connectTimeout(3)->timeout(10)
                ->withHeaders(['X-Aeris-Event' => $event->type, 'X-Aeris-Event-Id' => $event->id,
                    'X-Aeris-Delivery-Id' => $id, 'X-Aeris-Signature' => 't='.$timestamp.',v1='.$signature])
                ->withBody($body, 'application/json')->post($endpoint->url);
            if (! $response->successful()) {
                $this->failed($id, $lease, 'Receiver returned HTTP '.$response->status().'. Redirects are not followed.', $response->status());

                return;
            }
        } catch (ConnectionException) {
            $this->failed($id, $lease, 'The receiver could not be reached or timed out.');

            return;
        } catch (RuntimeException $exception) {
            $this->failed($id, $lease, $exception->getMessage());

            return;
        }
        WebhookDelivery::whereKey($id)->where('lease', $lease)->update([
            'state' => 'delivered', 'delivered_at' => now(), 'http_status' => $response->status(),
            'error' => null, 'lease' => null, 'leased_until' => null,
        ]);
    }

    /**
     * Persist bounded retries without storing response bodies or credentials in logs.
     *
     * @param  string  $id  The durable delivery UUID.
     * @param  string  $lease  The active dispatch fence.
     * @param  string  $error  A safe actionable failure message.
     * @param  int|null  $status  The receiver's HTTP status when known.
     * @return void
     */
    public function failed(string $id, string $lease, string $error, ?int $status = null): void
    {
        DB::transaction(function () use ($id, $lease, $error, $status): void {
            $delivery = WebhookDelivery::whereKey($id)->where('lease', $lease)->lockForUpdate()->first();
            if (! $delivery) {
                return;
            }
            $delivery->update(['state' => $delivery->attempts >= 8 ? 'failed' : 'pending',
                'next_attempt_at' => $delivery->attempts >= 8 ? null : now()->addSeconds(min(3600, 60 * (2 ** max(0, $delivery->attempts - 1)))),
                'error' => $error, 'http_status' => $status, 'lease' => null, 'leased_until' => null, 'started_at' => null]);
            report(new RuntimeException('Webhook delivery '.$id.' failed: '.$error));
        });
    }
}
