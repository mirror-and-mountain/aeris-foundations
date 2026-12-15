<?php

namespace MM\Aeris\Portal\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Portal\Services\PortalLogs;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class PortalLogsController extends Controller
{
    /**
     * Read a bounded, filtered window from the selected local audit channel.
     *
     * @param  Request  $request  Validated log-view filters.
     * @param  PortalLogs  $logs  Local log reader.
     * @return Response
     */
    public function index(Request $request, PortalLogs $logs): Response
    {
        $levels = ['DEBUG', 'INFO', 'NOTICE', 'WARNING', 'ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'];
        $channels = [];
        $selected = null;
        $result = null;
        $error = null;
        try {
            $channels = $logs->channels();
            $stripeVisible = (bool) PortalSetting::current()->customer_portals_enabled;
            if (! $stripeVisible) {
                unset($channels['aeris-stripe']);
            }
            $filters = $request->validate([
                'channel' => ['nullable', 'string', Rule::in(array_keys($channels))],
                'severity' => ['nullable', 'string', Rule::in($levels)],
                'from' => ['nullable', 'date_format:Y-m-d'],
                'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
                'q' => ['nullable', 'string', 'max:200'],
                'view' => ['nullable', 'string', Rule::in(['simple', 'verbose', 'mail', 'stripe'])],
            ]);
            $selected = $filters['channel'] ?? (isset($channels['aeris-operations']) ? 'aeris-operations' : array_key_first($channels));
            $view = $filters['view'] ?? ($selected === 'aeris-operations' ? 'simple' : 'verbose');
            if ($view === 'simple' && isset($channels['aeris-operations'])) {
                $selected = 'aeris-operations';
            } elseif ($view === 'mail' && isset($channels['aeris-mail'])) {
                $selected = 'aeris-mail';
            } elseif ($view === 'mail') {
                throw new RuntimeException('The dedicated mail log channel is unavailable.');
            } elseif ($view === 'stripe' && isset($channels['aeris-stripe']) && $stripeVisible) {
                $selected = 'aeris-stripe';
            } elseif ($view === 'stripe') {
                throw new RuntimeException('The Stripe log channel is unavailable. Enable Customer Services to review Stripe operations.');
            } elseif ($view === 'simple') {
                $view = 'verbose';
            }
            if ($selected !== null) {
                $filters['view'] = $view;
                $filters['allow_empty'] = in_array($view, ['mail', 'stripe'], true);
                $result = $logs->read($channels[$selected], $filters);
            }
        } catch (RuntimeException $exception) {
            $error = $exception->getMessage();
        }

        return response()->view('aeris::logs.index', [
            'channels' => array_keys($channels), 'selected' => $selected,
            'levels' => $levels, 'result' => $result, 'error' => $error, 'viewMode' => $view ?? 'verbose',
            'stripeVisible' => $stripeVisible ?? false,
        ], $error ? 503 : 200)->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
