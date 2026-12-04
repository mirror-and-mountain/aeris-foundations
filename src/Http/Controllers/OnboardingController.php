<?php

namespace MM\Aeris\Http\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Enums\OrganizationRole;
use MM\Aeris\Mail\OrganizationInvitationMail;
use MM\Aeris\Models\OnboardingRequest;
use MM\Aeris\Models\Organization;
use MM\Aeris\Models\WorkerConnection;
use MM\Aeris\Support\Copy;
use MM\Aeris\Support\Models;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class OnboardingController extends Controller
{
    /**
     * Create an organization and reserve a single owner invitation for an external request.
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function store(Request $request): JsonResponse
    {
        $keyHash = $this->keyHash($request);
        $data = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:63', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'],
            'owner_email' => ['required', 'email:rfc', 'max:255'],
            'domain_limit' => ['nullable', 'integer', 'between:0,100000'],
            'site_limit' => ['nullable', 'integer', 'between:0,100000'],
            'worker_connection_id' => ['nullable', 'integer', 'min:1'],
        ])->validate();
        $siteLimit = isset($data['site_limit']) ? (int) $data['site_limit'] : null;
        $data = [
            'name' => $data['name'],
            'slug' => $data['slug'],
            'owner_email' => strtolower($data['owner_email']),
            'domain_limit' => isset($data['domain_limit']) ? (int) $data['domain_limit'] : null,
            'worker_connection_id' => isset($data['worker_connection_id']) ? (int) $data['worker_connection_id'] : null,
        ];
        if ($siteLimit !== null) {
            $data['site_limit'] = $siteLimit;
        }
        $payloadHash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $existing = OnboardingRequest::where('key_hash', $keyHash)->first();
        if ($existing) {
            return $this->existing($existing, $payloadHash);
        }
        if (! in_array(config('mail.mailers.'.config('mail.default').'.transport'), ['smtp', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun'], true)) {
            throw ValidationException::withMessages(['owner_email' => Copy::text('messages.onboarding-controller.configure-a-non-logging-mail-delivery-transport-933f2e9')]);
        }

        $token = bin2hex(random_bytes(32));
        $create = function () use ($data, $keyHash, $payloadHash, $token): OnboardingRequest {
            return DB::transaction(function () use ($data, $keyHash, $payloadHash, $token): OnboardingRequest {
                $organization = Models::organization()::create([
                    'name' => $data['name'], 'slug' => $data['slug'], 'domain_limit' => $data['domain_limit'], 'site_limit' => $data['site_limit'] ?? null,
                ]);
                if ($data['worker_connection_id'] !== null) {
                    $organization->workerAssignments()->create(['worker_connection_id' => $data['worker_connection_id']]);
                }
                $invitation = $organization->invitations()->create([
                    'email' => $data['owner_email'], 'role' => OrganizationRole::Owner->value,
                    'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHours(48),
                ]);

                return OnboardingRequest::create([
                    'key_hash' => $keyHash, 'payload_hash' => $payloadHash,
                    'organization_id' => $organization->id, 'invitation_id' => $invitation->id, 'state' => 'pending',
                ]);
            });
        };
        try {
            $record = $data['worker_connection_id'] === null
                ? $create()
                : DB::connection()->transaction(function () use ($data, $create): OnboardingRequest {
                    WorkerConnection::query()->lockForUpdate()->findOrFail($data['worker_connection_id']);

                    return $create();
                });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = OnboardingRequest::where('key_hash', $keyHash)->first();
            if ($existing) {
                return $this->existing($existing, $payloadHash);
            }
            if (! Models::organization()::where('slug', $data['slug'])->exists()) {
                throw $exception;
            }
            report($exception);
            throw ValidationException::withMessages(['slug' => Copy::text('messages.onboarding-controller.this-organization-slug-is-already-in-use-e000182')]);
        }

        try {
            Mail::to($data['owner_email'])->send(new OrganizationInvitationMail(
                $data['name'],
                route('user.invitations.accept').'#'.$token,
            ));
        } catch (TransportExceptionInterface $exception) {
            report($exception);

            return response()->json(['organization_id' => $record->organization_id, 'state' => 'delivery_unconfirmed'], 503);
        }
        $state = DB::transaction(function () use ($record): string {
            Models::organization()::query()->lockForUpdate()->findOrFail($record->organization_id);
            $current = OnboardingRequest::query()->lockForUpdate()->findOrFail($record->id);
            abort_unless($current->state === 'pending', 409, Copy::text('messages.guards.the-onboarding-request-was-reviewed-while-delivery-e4e68af'));
            $current->state = 'sent';
            $current->saveOrFail();

            return $current->invitation_id === null ? 'invitation_revoked' : 'sent';
        });

        return response()->json(['organization_id' => $record->organization_id, 'state' => $state], 201);
    }

    /**
     * Return the original delivery and invitation states without revealing its token.
     *
     * @param  Request  $request
     * @return JsonResponse
     */
    public function status(Request $request): JsonResponse
    {
        $record = OnboardingRequest::query()->with('invitation')->where('key_hash', $this->keyHash($request))->firstOrFail();
        abort_if($record->organization_id === null, 409, Copy::text('messages.guards.the-original-organization-was-deleted-this-key-19c798c'));
        $invitation = $record->invitation;

        return response()->json([
            'organization_id' => $record->organization_id,
            'delivery_state' => match ($record->state) {
                'pending' => 'delivery_unconfirmed',
                'reviewed' => 'delivery_reviewed',
                'sent' => 'sent',
                default => throw new \LogicException(Copy::text('messages.onboarding-controller.invalid-onboarding-state-67b2a73')),
            },
            'invitation_state' => match (true) {
                $invitation === null => 'revoked',
                $invitation->accepted_at !== null => 'accepted',
                ! $invitation->expires_at->isFuture() => 'expired',
                default => 'pending',
            },
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * Validate and hash the caller's idempotency key.
     *
     * @param  Request  $request
     * @return string
     */
    private function keyHash(Request $request): string
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || ! preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $key)) {
            throw ValidationException::withMessages(['idempotency_key' => Copy::text('messages.onboarding-controller.supply-an-idempotency-key-of-1-128-6558f65')]);
        }

        return hash('sha256', $key);
    }

    /**
     * Return a prior result without resending the invitation.
     *
     * @param  OnboardingRequest  $record
     * @param  string  $payloadHash
     * @return JsonResponse
     */
    private function existing(OnboardingRequest $record, string $payloadHash): JsonResponse
    {
        abort_unless(hash_equals($record->payload_hash, $payloadHash), 409, Copy::text('messages.guards.this-idempotency-key-was-already-used-for-46ba4d5'));
        abort_if($record->organization_id === null, 409, Copy::text('messages.guards.the-original-organization-was-deleted-this-key-19c798c'));

        return response()->json([
            'organization_id' => $record->organization_id,
            'state' => $record->invitation_id === null ? 'invitation_revoked' : match ($record->state) {
                'pending' => 'delivery_unconfirmed',
                'reviewed' => 'delivery_reviewed',
                'sent' => 'sent',
                default => throw new \LogicException(Copy::text('messages.onboarding-controller.invalid-onboarding-state-67b2a73')),
            },
        ]);
    }
}
