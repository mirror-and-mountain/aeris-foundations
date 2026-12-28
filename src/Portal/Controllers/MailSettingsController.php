<?php

namespace MM\Aeris\Portal\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Alerts\Models\AlertRecipientGroup;
use MM\Aeris\Alerts\Services\AlertRecipientGroups;
use MM\Aeris\Features\Features;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Portal\Services\PortalMail;
use MM\Aeris\Support\Copy;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class MailSettingsController extends Controller
{
    /**
     * Show the operator and customer mail senders.
     *
     * @param  PortalMail  $mail  Portal mail routing.
     * @return View The Mail settings tab.
     */
    public function edit(PortalMail $mail): View
    {
        $settings = PortalSetting::current();
        $audiences = [];
        foreach ($this->audiences() as $audience) {
            $selected = $mail->selected($audience);
            $senders = $mail->senders();
            if (! isset($senders[$selected])) {
                $senders[$selected] = $mail->sender($selected)?->title ?? $selected;
            }
            $audiences[$audience] = ['senders' => $senders, 'selected' => $selected, 'problem' => $mail->problem($audience),
                'from' => $settings->{$audience.'_mail_from'}, 'from_name' => $settings->{$audience.'_mail_from_name'}];
        }

        return view('aeris::settings.mail', ['audiences' => $audiences,
            'defaultFrom' => config('mail.from.address'), 'portalName' => $settings->portal_name,
            'alertGroup' => AlertRecipientGroup::where('scope', AlertRecipientGroups::operatorPortalScope())->first()]);
    }

    /**
     * Save one audience's sender and from identity after checking a newly selected sender.
     *
     * @param  Request  $request  Mail settings submission.
     * @param  PortalMail  $mail  Portal mail routing.
     * @return RedirectResponse The Mail settings tab.
     */
    public function update(Request $request, PortalMail $mail): RedirectResponse
    {
        $audience = $request->validate(['audience' => ['required', Rule::in($this->audiences())]])['audience'];
        $settings = PortalSetting::current();
        $current = $mail->selected($audience);
        $data = $request->validate([
            'mailer' => ['required', 'string', Rule::in(array_unique([...array_keys($mail->senders()), $current]))],
            'from' => ['nullable', 'string', 'email', 'max:254'],
            'from_name' => ['nullable', 'string', 'max:120'],
        ]);
        if ($data['mailer'] !== $current || $mail->problem($audience) !== null) {
            try {
                $mail->verify($data['mailer']);
            } catch (TransportExceptionInterface $exception) {
                throw ValidationException::withMessages(['mailer' => $exception->getMessage()]);
            }
        }
        $settings->id = 1;
        $settings->fill([$audience.'_mailer' => $data['mailer'] === PortalMail::DEFAULT ? null : $data['mailer'],
            $audience.'_mail_from' => $data['from'] ?? null, $audience.'_mail_from_name' => $data['from_name'] ?? null]);
        $settings->saveOrFail();

        return redirect()->route('settings.mail')->with('status', Copy::text('pages.settings.mail.saved'));
    }

    /**
     * Send a test email to the signed-in operator through an audience's saved sender.
     *
     * @param  Request  $request  Test request.
     * @param  PortalMail  $mail  Portal mail routing.
     * @return RedirectResponse The Mail settings tab.
     */
    public function test(Request $request, PortalMail $mail): RedirectResponse
    {
        $audience = $request->validate(['audience' => ['required', Rule::in($this->audiences())]])['audience'];
        $email = $request->user()->email;
        try {
            $mail->raw($audience, Copy::text('pages.settings.mail.test-body', ['audience' => Copy::text('pages.settings.mail.'.$audience.'.title')]),
                fn ($message) => $message->to($email)->subject(Copy::text('pages.settings.mail.test-subject')));
        } catch (TransportExceptionInterface $exception) {
            report($exception);

            return redirect()->route('settings.mail')->withErrors([$audience.'_test' => Copy::text('messages.mail.test-failed', ['reason' => $exception->getMessage()])]);
        }

        return redirect()->route('settings.mail')->with('status', Copy::text('messages.mail.test-sent', ['email' => $email]));
    }

    /**
     * List the audiences configurable with the current features.
     *
     * @return array<int, string> Operator, plus customer when Customer Services are enabled.
     */
    private function audiences(): array
    {
        return app(Features::class)->enabled('aeris.customer-services') ? PortalMail::AUDIENCES : ['operator'];
    }
}
