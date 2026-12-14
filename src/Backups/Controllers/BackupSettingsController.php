<?php

namespace MM\Aeris\Backups\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use MM\Aeris\Backups\Services\BackupLocations;
use MM\Aeris\Backups\Services\ScheduledSiteBackups;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Support\Copy;

class BackupSettingsController extends Controller
{
    /**
     * Show backup policies, the default location for new sites and recent scheduled attempts.
     *
     * @param  BackupLocations  $locations  Advertised backup locations.
     * @return View The Backups settings tab.
     */
    public function edit(BackupLocations $locations): View
    {
        $available = $locations->available();
        $default = $locations->selectedDefault();

        return view('aeris::settings.backups', [
            'locations' => $available,
            'defaultLocation' => $default,
            'defaultLocationLabel' => isset($available[$default]) ? null : $locations->label($default),
            'policies' => ScheduledSiteBackups::policies(),
            'attempts' => SiteEnvironment::with('site')->whereNotNull('scheduled_backup_attempted_at')
                ->orderByDesc('scheduled_backup_attempted_at')->limit(50)->get(),
        ]);
    }

    /**
     * Save scheduled backup frequency and retention policies.
     *
     * @param  Request  $request  Policy submission.
     * @return RedirectResponse The Backups settings tab.
     */
    public function update(Request $request): RedirectResponse
    {
        $rules = [];
        foreach (ScheduledSiteBackups::ENVIRONMENTS as $environment) {
            $rules["policies.$environment.frequency_hours"] = ['required', 'integer', 'between:0,8760'];
            $rules["policies.$environment.max_count"] = ['required', 'integer', 'between:1,1000'];
            $rules["policies.$environment.max_age_days"] = ['required', 'integer', 'between:1,3650'];
        }
        $data = $request->validate($rules);
        Cache::lock('scheduled-backup-policy', 1200)->block(5, function () use ($data): void {
            $settings = PortalSetting::current();
            $settings->id = 1;
            $settings->backup_policies = $data['policies'];
            $settings->saveOrFail();
        });

        return redirect()->route('settings.backups')->with('status', Copy::text('pages.settings.backups.saved'));
    }

    /**
     * Change the default location for new sites, pinning sites that inherited the previous default.
     *
     * @param  Request  $request  Location submission.
     * @param  BackupLocations  $locations  Advertised backup locations.
     * @return RedirectResponse The Backups settings tab.
     */
    public function updateLocation(Request $request, BackupLocations $locations): RedirectResponse
    {
        $data = $request->validate(['default_backup_location' => ['required', 'string', Rule::in(array_keys($locations->available()))]]);
        DB::transaction(function () use ($data, $locations): void {
            PortalSetting::query()->whereKey(1)->lockForUpdate()->first();
            if (! isset($locations->available()[$data['default_backup_location']])) {
                throw ValidationException::withMessages(['default_backup_location' => Copy::text('forms.sites.backup-location.unavailable-error')]);
            }
            $locations->pinInheritingSites();
            $settings = PortalSetting::current();
            $settings->id = 1;
            $settings->default_backup_location = $data['default_backup_location'] === BackupLocations::LOCAL ? null : $data['default_backup_location'];
            $settings->saveOrFail();
        });

        return redirect()->route('settings.backups')->with('status', Copy::text('pages.settings.backups.location-saved'));
    }
}
