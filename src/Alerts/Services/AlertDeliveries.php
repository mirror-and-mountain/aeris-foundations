<?php

namespace MM\Aeris\Alerts\Services;

use Exception;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use LogicException;
use MM\Aeris\Alerts\AlertType;
use MM\Aeris\Alerts\Jobs\SendAlert;
use MM\Aeris\Alerts\Mail\AlertMessage;
use MM\Aeris\Alerts\Models\AlertDelivery;
use MM\Aeris\CustomerPortal\Models\PortalUser;
use MM\Aeris\CustomerPortal\Services\CustomerAlertSubscriptions;
use MM\Aeris\Integrations\Cloudflare\Services\CloudflareEmail;
use MM\Aeris\Portal\Services\MailLog;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Support\Models;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class AlertDeliveries
{
    /**
     * Queue due outbox messages and recover leases abandoned by stopped consumers.
     *
     * @return int Number of messages queued.
     */
    public function dispatchDue(): int
    {
        $connection = config('aeris.alert_queue_connection', 'database');
        if (! in_array(config('queue.connections.'.$connection.'.driver'), ['database', 'redis'], true)
            || (int) config('queue.connections.'.$connection.'.retry_after', 0) <= 60) {
            throw new LogicException('Email alerts require a database/Redis queue with retry_after greater than 60 seconds.');
        }
        $lock = Cache::lock('aeris.alert-dispatch', 55);
        if (! $lock->get()) {
            return 0;
        }
        try {
            AlertDelivery::where('state', 'pending')->where('attempts', '>=', 8)
                ->where(fn ($query) => $query->whereNull('lease')->orWhere('leased_until', '<=', now()))
                ->update(['state' => 'failed', 'lease' => null, 'leased_until' => null, 'next_attempt_at' => null,
                    'error' => 'Email attempt limit reached. The last transport outcome may be unconfirmed.']);
            $slots = max(0, 20 - AlertDelivery::where('state', 'pending')->where('leased_until', '>', now())->count());
            $ids = AlertDelivery::where('state', 'pending')->where('next_attempt_at', '<=', now())
                ->where(fn ($query) => $query->whereNull('lease')->orWhere('leased_until', '<=', now()))
                ->orderBy('next_attempt_at')->limit(min(10, $slots))->pluck('id');
            $count = 0;
            foreach ($ids as $id) {
                $lease = (string) Str::uuid();
                if (! AlertDelivery::whereKey($id)->where('state', 'pending')
                    ->where(fn ($query) => $query->whereNull('lease')->orWhere('leased_until', '<=', now()))
                    ->update(['lease' => $lease, 'leased_until' => now()->addMinutes(5), 'started_at' => null])) {
                    continue;
                }
                try {
                    Bus::dispatch((new SendAlert($id, $lease))->onConnection($connection)
                        ->onQueue(config('aeris.alert_queue') ?: config('queue.connections.'.$connection.'.queue', 'default')));
                    $count++;
                } catch (Exception $exception) {
                    $this->failed($id, $lease);
                    report(new RuntimeException('Email alert dispatch failed ('.class_basename($exception).'). Check the durable queue configuration.'));
                    break;
                }
            }

            return $count;
        } finally {
            $lock->release();
        }
    }

    /**
     * Revalidate current subscriptions and access before using the configured mailer.
     *
     * @param  string  $id  Outbox message.
     * @param  string  $lease  Active dispatch lease.
     * @return void
     */
    public function send(string $id, string $lease): void
    {
        if (! AlertDelivery::whereKey($id)->where('state', 'pending')->where('lease', $lease)
            ->where('leased_until', '>', now())->whereNull('started_at')->where('attempts', '<', 8)
            ->update(['started_at' => now(), 'attempts' => DB::raw('attempts + 1')])) {
            return;
        }
        $delivery = AlertDelivery::find($id);
        if ($delivery === null) {
            return;
        }
        $customerDelivery = $delivery->audience === 'customer' || $delivery->portal_user_id !== null;
        $user = $customerDelivery ? PortalUser::find($delivery->portal_user_id) : Models::user()::find($delivery->user_id);
        $monitoringActive = true;
        if (in_array($delivery->type, [AlertType::EnvironmentDown->value, AlertType::EnvironmentRecovered->value], true)) {
            $monitoringActive = SiteEnvironment::whereKey($delivery->context['environment_id'])
                ->where('uptime_enabled', true)->where('uptime_token', $delivery->context['uptime_token'])
                ->where('worker_connection_id', $delivery->context['worker_id'])->exists();
        }
        $authorized = $delivery->audience !== null
            ? app(AlertRecipientGroups::class)->wants($delivery->audience, $delivery->recipient, AlertType::from($delivery->type),
                $delivery->organization_id, isset($delivery->context['site_id']) ? (int) $delivery->context['site_id'] : null)
            : ($user !== null && $user->email === $delivery->recipient && ($customerDelivery
                ? app(CustomerAlertSubscriptions::class)->wants($user, AlertType::from($delivery->type),
                    $delivery->organization_id, isset($delivery->context['site_id']) ? (int) $delivery->context['site_id'] : null)
                : app(AlertSubscriptions::class)->wants($user, AlertType::from($delivery->type), $delivery->organization_id)));
        if (! $monitoringActive || ! $authorized) {
            $delivery->update(['state' => 'cancelled', 'lease' => null, 'leased_until' => null, 'next_attempt_at' => null,
                'error' => 'Recipient, subscription or access changed before delivery.']);
            MailLog::record('cancelled', [$delivery->recipient], $id, (new AlertMessage($delivery))->envelope()->subject);

            return;
        }
        try {
            $cloudflare = app(CloudflareEmail::class);
            $mailer = ($customerDelivery ? $cloudflare->customerMailer() : $cloudflare->mailer()) ?? Mail::mailer();
            $sent = $mailer->to($delivery->recipient)->send(new AlertMessage($delivery));
        } catch (TransportExceptionInterface) {
            $this->failed($id, $lease);

            return;
        }
        if ($sent === null) {
            $this->failed($id, $lease);

            return;
        }
        AlertDelivery::whereKey($id)->where('lease', $lease)->update(['state' => 'sent', 'sent_at' => now(),
            'lease' => null, 'leased_until' => null, 'next_attempt_at' => null, 'error' => null]);
    }

    /**
     * Record bounded retry state without storing transport exceptions or credentials.
     *
     * @param  string  $id  Outbox message.
     * @param  string  $lease  Current fence.
     * @return void
     */
    public function failed(string $id, string $lease): void
    {
        DB::transaction(function () use ($id, $lease): void {
            $delivery = AlertDelivery::whereKey($id)->where('lease', $lease)->lockForUpdate()->first();
            if ($delivery === null) {
                return;
            }
            $delivery->update(['state' => $delivery->attempts >= 8 ? 'failed' : 'pending',
                'next_attempt_at' => $delivery->attempts >= 8 ? null : now()->addSeconds(min(3600, 60 * (2 ** max(0, $delivery->attempts - 1)))),
                'lease' => null, 'leased_until' => null, 'started_at' => null,
                'error' => 'Email could not be processed. Check the mail transport and queue logs.']);
            MailLog::record('failed', [$delivery->recipient], $id, (new AlertMessage($delivery))->envelope()->subject);
            report(new RuntimeException('Email alert '.$id.' failed. Check mail transport and queue configuration.'));
        });
    }
}
