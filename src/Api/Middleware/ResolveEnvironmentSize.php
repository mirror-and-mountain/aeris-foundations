<?php

namespace MM\Aeris\Api\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use MM\Aeris\Sites\Services\EnvironmentSizes;
use MM\Aeris\Sites\Services\ResourcePlans;
use Symfony\Component\HttpFoundation\Response;

class ResolveEnvironmentSize
{
    /**
     * Translate a selected portal size into the provisioning inputs used by the portal.
     *
     * @param  Request  $request  Authenticated API provisioning request.
     * @param  Closure  $next  The provisioning endpoint.
     * @return Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->exists('size_id')) {
            return $next($request);
        }

        $siteCreation = $request->routeIs('api.v1.sites.store');
        $environmentField = $siteCreation ? 'environment' : 'name';
        $data = $request->validate([
            'size_id' => ['required', 'string', 'alpha_dash:ascii', 'max:64'],
            $environmentField => [$siteCreation ? 'sometimes' : 'required', 'in:development,staging,production'],
        ]);
        foreach (array_keys($request->all()) as $key) {
            if ($key === 'size' || $key === 'resource_plan' || str_starts_with($key, 'resource_')) {
                throw ValidationException::withMessages([$key => 'Do not combine a size ID with explicit resource limits.']);
            }
        }

        $environment = $data[$environmentField] ?? 'development';
        try {
            $size = EnvironmentSizes::find($environment, $data['size_id']);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['size_id' => $exception->errors()['size']]);
        }
        $allocation = EnvironmentSizes::allocation($size, $environment);
        $input = ['size' => $data['size_id']];
        if ($siteCreation) {
            $input['resource_plan'] = ResourcePlans::fromAllocation($allocation, $environment);
        } else {
            foreach ($allocation as $service => $limits) {
                if ($service === 'disk_mb') {
                    $input['resource_disk_mb'] = $limits;
                } else {
                    foreach ($limits as $unit => $value) {
                        $input["resource_{$service}_{$unit}"] = $value;
                    }
                }
            }
        }
        $request->merge($input);

        return $next($request);
    }
}
