<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use MM\Aeris\Forms\FormFields;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Rules\ValidUserPassword;
use MM\Aeris\Services\AerisWorker;
use MM\Aeris\Services\EnvironmentStatusMonitor;
use MM\Aeris\Services\WorkerBundleArchive;
use MM\Aeris\Services\WorkerStatusMonitor;
use MM\Aeris\Support\Models;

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

Artisan::command('aeris:portal-user', function () {
    $name = trim((string) $this->ask('Name'));
    $email = strtolower(trim((string) $this->ask('Email')));
    $password = $this->secret('Password (at least 12 characters)');
    $confirmation = $this->secret('Confirm password');
    $validator = Validator::make(
        ['name' => $name, 'email' => $email, 'password' => $password, 'password_confirmation' => $confirmation],
        [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email:rfc', 'max:255', Rule::unique('portal_users', 'email')],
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
    $request = Request::create('/management/portal-users', 'POST');
    $attributes = [];
    foreach ($fields->fields('portal_user', 'create', $request) as $key => $field) {
        $attributes[$key] = match ($field['type'] ?? 'text') {
            'checkbox' => $this->confirm($field['label'], (bool) ($field['default'] ?? false)),
            'select' => $this->choice($field['label'], array_keys($field['options'] ?? [])),
            default => $this->ask($field['label'], $field['default'] ?? null),
        };
    }
    $request->merge($attributes);
    $extensions = $fields->validate('portal_user', 'create', $request);
    DB::transaction(function () use ($name, $email, $password, $fields, $extensions): void {
        $user = new (Models::portalUser())(['name' => $name, 'email' => $email, 'password' => $password]);
        $fields->save($user, $extensions);
    });
    $this->info('Portal account created.');

    return 0;
})->purpose('Create a portal account using an interactive password prompt');
