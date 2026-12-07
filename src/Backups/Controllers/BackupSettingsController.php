<?php

namespace MM\Aeris\Backups\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;
use MM\Aeris\Backups\Services\ScheduledSiteBackups;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Portal\Models\PortalSetting;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Support\Copy;

class BackupSettingsController extends Controller
{
    public function edit(): View
    {
        return view('aeris::settings.backups', [
            'policies' => ScheduledSiteBackups::policies(),
            'attempts' => SiteEnvironment::with('site')->whereNotNull('scheduled_backup_attempted_at')
                ->orderByDesc('scheduled_backup_attempted_at')->limit(50)->get(),
        ]);
    }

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
}
