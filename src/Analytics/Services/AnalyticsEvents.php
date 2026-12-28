<?php

namespace MM\Aeris\Analytics\Services;

use Illuminate\Database\Eloquent\Model;
use MM\Aeris\Analytics\Jobs\DeleteAnalyticsResource;
use MM\Aeris\Analytics\Jobs\ReconcileAnalytics;
use MM\Aeris\CustomerPortal\Models\PortalMembership;
use MM\Aeris\CustomerPortal\Models\PortalPlan;
use MM\Aeris\CustomerPortal\Models\PortalSiteRequest;
use MM\Aeris\Integrations\Umami\Services\Umami;
use MM\Aeris\Sites\Models\Site;
use MM\Aeris\Sites\Models\SiteEnvironment;
use MM\Aeris\Support\Models;
use MM\Aeris\Users\Models\PortalOrganizationAssignment;

class AnalyticsEvents
{
    /**
     * Reconcile analytics soon after changes that affect tracking or dashboard access.
     *
     * @return void
     */
    public static function observe(): void
    {
        $reconcile = fn () => self::reconcile();
        $changed = fn (array $attributes) => function (Model $model) use ($attributes): void {
            if ($model->wasChanged($attributes)) {
                self::reconcile();
            }
        };
        foreach ([PortalMembership::class, PortalOrganizationAssignment::class] as $class) {
            $class::saved($reconcile);
            $class::deleted($reconcile);
        }
        Models::user()::updated($changed(['role']));
        Models::user()::deleted($reconcile);
        PortalSiteRequest::updated($changed(['portal_plan_id', 'site_id']));
        PortalPlan::updated($changed(['includes_analytics']));
        Site::updated($changed(['title', 'organization_id']));
        Site::deleted(function (Site $site): void {
            if ($site->analytics_team_id !== null) {
                DeleteAnalyticsResource::dispatch(DeleteAnalyticsResource::TEAM, $site->analytics_team_id)->afterCommit();
            }
            self::reconcile();
        });
        SiteEnvironment::created(function (SiteEnvironment $environment): void {
            if ($environment->name === 'production') {
                self::reconcile();
            }
        });
        SiteEnvironment::updated(function (SiteEnvironment $environment): void {
            if ($environment->name === 'production'
                && $environment->wasChanged(['url', 'status', 'worker_action_pending', 'worker_claim_confirmed', 'worker_connection_id'])) {
                self::reconcile();
            }
        });
        SiteEnvironment::deleted(function (SiteEnvironment $environment): void {
            if ($environment->analytics_website_id !== null) {
                DeleteAnalyticsResource::dispatch(DeleteAnalyticsResource::WEBSITE, $environment->analytics_website_id)->afterCommit();
            }
        });
    }

    /**
     * Queue a reconciliation pass after the surrounding transaction commits; the schedule covers deconfiguration.
     *
     * @return void
     */
    public static function reconcile(): void
    {
        if (app(Umami::class)->configured()) {
            ReconcileAnalytics::dispatch()->afterCommit();
        }
    }
}
