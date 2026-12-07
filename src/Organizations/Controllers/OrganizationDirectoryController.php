<?php

namespace MM\Aeris\Organizations\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use MM\Aeris\Enums\PortalRole;
use MM\Aeris\Http\Controllers\Controller;
use MM\Aeris\Support\Models;

class OrganizationDirectoryController extends Controller
{
    /**
     * Show the dedicated organization creation page.
     *
     * @return View The creation page.
     */
    public function create(): View
    {
        return view('aeris::organizations.create');
    }

    /**
     * Show the full directory to super admins and a scoped read-only directory to other users.
     *
     * @param  Request  $request
     * @return View
     */
    public function index(Request $request): View
    {
        $user = $request->user('web');
        if ($user->role === PortalRole::SuperAdmin) {
            return view('aeris::organizations.index');
        }
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'sites' => ['nullable', Rule::in(['with', 'without'])]]);
        $query = Models::organization()::query()->withCount('sites');
        if ($user->role === PortalRole::OrganizationManager) {
            $query->whereIn('id', $user->organizationAssignments()->pluck('organization_id')->all());
        }
        if ($search = $filters['q'] ?? null) {
            $query->where(fn ($query) => $query->where('name', 'like', '%'.$search.'%')->orWhere('slug', 'like', '%'.$search.'%'));
        }
        if (($filters['sites'] ?? null) === 'with') {
            $query->has('sites');
        } elseif (($filters['sites'] ?? null) === 'without') {
            $query->doesntHave('sites');
        }

        return view('aeris::organizations.directory', ['organizations' => $query->orderBy('name')->orderBy('id')->paginate(25)->withQueryString()]);
    }
}
