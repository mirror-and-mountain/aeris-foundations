<div>
    <p><a href="{{ route(\MM\Aeris\Models\PortalSetting::current()->organizationsEnabled() ? 'sites.local' : 'sites.index') }}" wire:navigate>← All sites</a></p>
    <h1>Create a development site</h1>
    <p class="muted">Create a fresh Meros theme or clone a trusted existing theme. Existing site files and databases are never overwritten.</p>

    @if ($errors->any())
        <div class="notice error" role="alert">
            <strong>Could not create the site.</strong>
            <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    @if ($workers->isEmpty())
        <p class="notice">Register a <a href="{{ route('workers.index') }}">worker</a> before creating a site.</p>
    @else
    <form class="card" method="post" action="{{ route('sites.store') }}" x-data="{ busy: false, uncertain: false, themeSource: @js(old('theme_source', 'composer')), customPort: @js(! (bool) old('auto_port', ! filled(old('port')))) }"
        x-on:submit.prevent="if (!busy &amp;&amp; !uncertain) { busy = true; $wire.createSite(Object.fromEntries(new FormData($el))).catch(() => { uncertain = true }).finally(() => { $el.querySelector('#password').value = ''; $el.querySelector('#password_confirmation').value = ''; $el.querySelector('#theme_repository').value = ''; busy = false }) }">
        @csrf
        <label for="worker_connection_id">Worker</label>
        <select id="worker_connection_id" name="worker_connection_id" required>
            <option value="">Select a worker</option>
            @foreach ($workers as $worker)
                <option value="{{ $worker->id }}" @selected(old('worker_connection_id', $defaultWorkerId) == $worker->id)>{{ $worker->name }}</option>
            @endforeach
        </select>
        <label for="theme_source">Theme source</label>
        <select id="theme_source" name="theme_source" x-model="themeSource">
            <option value="composer" @selected(old('theme_source', 'composer') === 'composer')>New Meros theme</option>
            <option value="git" @selected(old('theme_source') === 'git')>Existing Git repository</option>
        </select>
        <div x-show="themeSource === 'git'">
            <label for="theme_repository">Repository URL</label>
            <input id="theme_repository" name="theme_repository" type="url" maxlength="2048" placeholder="https://github.com/example/theme.git" autocomplete="off" :disabled="themeSource !== 'git'" :required="themeSource === 'git'" aria-describedby="theme_repository_help">
            <small id="theme_repository_help">Public credential-free HTTPS repositories on the worker's allowed hosts only. The repository name becomes the theme slug and worker identifier, and must be unique. Only use trusted code; private repository authentication is not yet supported.</small>
            <label for="theme_ref">Branch or tag (optional)</label>
            <input id="theme_ref" name="theme_ref" value="{{ old('theme_ref') }}" maxlength="128" :disabled="themeSource !== 'git'">
        </div>
        <label for="title">Site title</label>
        <input id="title" name="title" value="{{ old('title') }}" maxlength="160" required>

        <div x-show="themeSource !== 'git'">
            <label for="slug">Theme slug</label>
            <input id="slug" name="slug" value="{{ old('slug') }}" maxlength="41" pattern="[a-z0-9][a-z0-9_\-]*" :disabled="themeSource === 'git'" :required="themeSource !== 'git'">
            <small>Used for the theme folder and worker identifier. Lowercase letters, numbers, hyphens and underscores; must be unique.</small>
        </div>

        <input type="hidden" name="auto_port" value="{{ old('auto_port', filled(old('port')) ? '0' : '1') }}" :value="customPort ? '0' : '1'">
        <label class="checkbox-label" for="custom_port">
            <input id="custom_port" type="checkbox" role="switch" x-model="customPort" :aria-checked="customPort.toString()" aria-controls="custom_port_fields">
            Use custom port
        </label>
        <p class="muted" x-show="!customPort">The worker selects an available port and reports it back to the portal.</p>
        <div id="custom_port_fields" x-cloak x-show="customPort">
            <label for="port">Worker-host HTTP port</label>
            <input id="port" name="port" type="number" min="1024" max="65535" value="{{ old('port') }}" placeholder="8082" :disabled="!customPort" :required="customPort">
        </div>

        <label for="admin_user">WordPress administrator username</label>
        <input id="admin_user" name="admin_user" value="{{ old('admin_user', 'admin') }}" maxlength="60" required>

        <label for="admin_email">WordPress administrator email</label>
        <input id="admin_email" name="admin_email" type="email" value="{{ old('admin_email') }}" maxlength="254" required>

        <label for="password">WordPress administrator password</label>
        <input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
        <small>At least 12 characters. The portal does not save this password.</small>

        <label for="password_confirmation">Confirm password</label>
        <input id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>

        <p class="notice error" x-cloak x-show="uncertain" role="alert">The request could not be confirmed. Check the worker and local sites before retrying.</p>
        <button class="button" type="submit" :disabled="busy || uncertain" wire:loading.attr="disabled" wire:target="createSite">
            <span wire:loading.remove wire:target="createSite">Create site</span>
            <span class="spinner" wire:loading wire:target="createSite" role="status">Requesting site creation…</span>
        </button>
        <p class="muted" wire:loading wire:target="createSite">Contacting the worker. Provisioning continues after the request is accepted.</p>
        <div class="progress-track" wire:loading.block wire:target="createSite" aria-hidden="true"></div>
    </form>
    @endif
</div>
