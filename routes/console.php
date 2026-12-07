<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use MM\Aeris\Alerts\Services\AlertDeliveries;
use MM\Aeris\Api\Services\WebhookDeliveries;
use MM\Aeris\Auth\Rules\ValidUserPassword;
use MM\Aeris\Backups\Services\ScheduledSiteBackups;
use MM\Aeris\Backups\Services\SiteBackups;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Portal\Services\PortalLogRetention;
use MM\Aeris\Sites\Services\EnvironmentStatusMonitor;
use MM\Aeris\Support\Models;
use MM\Aeris\Workers\Models\WorkerConnection;
use MM\Aeris\Workers\Services\AerisWorker;
use MM\Aeris\Workers\Services\WorkerBundleArchive;
use MM\Aeris\Workers\Services\WorkerStatusMonitor;

Artisan::command('aeris:worker-check {worker : The registered worker ID}', function () {
    try {
        $connection = WorkerConnection::findOrFail($this->argument('worker'));
        AerisWorker::forConnection($connection)->check();
    } catch (RuntimeException $exception) {
        $this->error($exception->getMessage());

        return 1;
    }

    $this->info('Worker connection verified.');

    return 0;
})->purpose('Verify the configured Aeris worker connection');

Artisan::command('aeris:worker-bundles-clean', function () {
    app(WorkerBundleArchive::class)->expire();
    $this->info('Expired worker bundle downloads removed.');
})->purpose('Expire private worker bundle downloads');

Artisan::command('aeris:workers-monitor', function () {
    try {
        $count = app(WorkerStatusMonitor::class)->dispatchDue();
    } catch (Exception $exception) {
        $message = 'Worker monitoring could not dispatch ('.class_basename($exception).'). Check queue/cache migrations, durable connection and retry_after greater than 20 seconds.';
        report(new RuntimeException($message));
        $this->error($message);

        return 1;
    }
    $this->info("Queued {$count} worker status checks.");

    return 0;
})->purpose('Queue bounded automatic worker connection and update checks');

Artisan::command('aeris:environments-monitor', function () {
    try {
        $count = app(EnvironmentStatusMonitor::class)->dispatchDue();
    } catch (Exception $exception) {
        $message = 'Environment monitoring could not dispatch ('.class_basename($exception).'). Check queue/cache migrations, durable connection and retry_after greater than 20 seconds.';
        report(new RuntimeException($message));
        $this->error($message);

        return 1;
    }
    $this->info("Queued {$count} environment status checks.");

    return 0;
})->purpose('Queue bounded automatic environment status checks');

Artisan::command('aeris:backups-schedule', function () {
    $count = app(ScheduledSiteBackups::class)->dispatchDue();
    $this->info("Queued {$count} scheduled backups; inspect backup settings for skipped attempts.");
})->purpose('Queue due environment backups');

Artisan::command('aeris:webhooks-dispatch', function () {
    try {
        $count = app(WebhookDeliveries::class)->dispatchDue();
    } catch (Exception $exception) {
        report(new RuntimeException('Webhook dispatch failed ('.class_basename($exception).'). Check the durable queue configuration and migrations.'));
        $this->error('Webhook dispatch failed. Check logs, migrations and the durable queue configuration.');

        return 1;
    }
    $this->info("Queued {$count} webhook deliveries.");

    return 0;
})->purpose('Recover and queue due webhook outbox deliveries');

Artisan::command('aeris:alerts-dispatch', function () {
    try {
        $count = app(AlertDeliveries::class)->dispatchDue();
    } catch (Exception $exception) {
        report(new RuntimeException('Email alert dispatch failed ('.class_basename($exception).'). Check the durable queue configuration and migrations.'));
        $this->error('Email alert dispatch failed. Check logs, migrations and queue configuration.');

        return 1;
    }
    $this->info("Queued {$count} email alerts.");

    return 0;
})->purpose('Recover and queue due opt-in email alerts');
Artisan::command('aeris:backups-retain', function () {
    $count = app(ScheduledSiteBackups::class)->prune();
    $this->info("Pruned {$count} scheduled backups; inspect logs for protected or failed removals.");
})->purpose('Apply scheduled backup retention');

Artisan::command('aeris:sync-backup-cleanup', function () {
    $count = app(SiteBackups::class)->retrySyncWorkerCleanup();
    $this->info("Removed {$count} settled synchronization worker backups; inspect logs for failed removals.");
})->purpose('Retry cleanup of settled synchronization worker backups');

Artisan::command('aeris:logs-prune', function () {
    try {
        $result = app(PortalLogRetention::class)->prune();
    } catch (Throwable $exception) {
        report(new RuntimeException('Portal log cleanup failed ('.class_basename($exception).'). Check the local log configuration and permissions.'));
        $this->error('Portal log cleanup failed. Check the local log configuration and permissions.');

        return 1;
    }
    $this->info("Removed {$result['removed']} expired log files; {$result['busy']} recently written or locked files were retained.");

    return 0;
})->purpose('Remove expired local portal log files');

Artisan::command('aeris:user', function () {
    $name = trim((string) $this->ask('Name'));
    $email = strtolower(trim((string) $this->ask('Email')));
    $password = $this->secret('Password (at least 12 characters)');
    $confirmation = $this->secret('Confirm password');
    $validator = Validator::make(
        ['name' => $name, 'email' => $email, 'password' => $password, 'password_confirmation' => $confirmation],
        [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email:rfc', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'min:12', 'confirmed', new ValidUserPassword],
        ],
    );
    if ($validator->fails()) {
        foreach ($validator->errors()->all() as $error) {
            $this->error($error);
        }

        return 1;
    }

    $fields = app(FormFields::class);
    $request = Request::create('/users', 'POST');
    $attributes = [];
    foreach ($fields->fields('user', 'create', $request) as $key => $field) {
        $attributes[$key] = match ($field['type'] ?? 'text') {
            'checkbox' => $this->confirm($field['label'], (bool) ($field['default'] ?? false)),
            'select' => $this->choice($field['label'], array_keys($field['options'] ?? [])),
            default => $this->ask($field['label'], $field['default'] ?? null),
        };
    }
    $request->merge($attributes);
    $extensions = $fields->validate('user', 'create', $request);
    DB::transaction(function () use ($name, $email, $password, $fields, $extensions): void {
        $user = new (Models::user())(['name' => $name, 'email' => $email, 'password' => $password, 'role' => 'super_admin']);
        $fields->save($user, $extensions);
    });
    $this->info('User created.');

    return 0;
})->purpose('Create a super administrator using an interactive password prompt');
