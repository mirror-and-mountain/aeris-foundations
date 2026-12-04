<div>
    <p><a href="{{ route(\MM\Aeris\Models\PortalSetting::current()->organizationsEnabled() ? 'sites.local' : 'sites.index') }}" wire:navigate>@copy('livewire.create-local-site-form.all-sites')</a></p>
    <h1>@copy('livewire.create-local-site-form.create-a-development-site') @include('aeris::guides.trigger', ['guide' => 'livewire.create-local-site-form.creation', 'title' => \MM\Aeris\Support\Copy::text('livewire.create-local-site-form.guide.creation.heading')])</h1>

    @include('aeris::components.notice-source', ['modelMessages' => $errors->all(), 'noticeSource' => 'create-site'])

    @if ($workers->isEmpty())
        <p class="notice">@copy('livewire.create-local-site-form.register-a') <a href="{{ route('workers.index') }}">@copy('livewire.create-local-site-form.worker')</a> @copy('livewire.create-local-site-form.before-creating-a-site')</p>
    @else
    <form class="card" method="post" action="{{ route('sites.store') }}" x-data="{ busy: false, uncertain: false, themeSource: @js(old('theme_source', 'composer')), customPort: @js(! (bool) old('auto_port', ! filled(old('port')))) }"
        x-on:submit.prevent="if (!busy &amp;&amp; !uncertain) { busy = true; $wire.createSite(Object.fromEntries(new FormData($el))).catch((error) => { console.error('Site creation request could not be confirmed.', error); uncertain = true; window.aerisNotify({source: 'create-site-request', message: @js(\MM\Aeris\Support\Copy::text('common.notices.create-uncertain')), open: true}) }).finally(() => { $el.querySelector('#password').value = ''; $el.querySelector('#password_confirmation').value = ''; $el.querySelector('#theme_repository').value = ''; busy = false }) }">
        @csrf
        @include('aeris::sites.worker-domain-compatibility', [
            'canChooseWorker' => true,
            'workerCheckRoute' => 'integrations.cloudflare.workers.check',
            'workerCheckOrganization' => null,
        ])
        <label for="theme_source">@copy('livewire.create-local-site-form.theme-source')</label>
        <select id="theme_source" name="theme_source" x-model="themeSource">
            <option value="composer" @selected(old('theme_source', 'composer') === 'composer')>@copy('livewire.create-local-site-form.new-meros-theme')</option>
            <option value="git" @selected(old('theme_source') === 'git')>@copy('livewire.create-local-site-form.existing-git-repository')</option>
        </select>
        <div x-show="themeSource === 'git'">
            <label for="theme_repository">@copy('livewire.create-local-site-form.repository-url')</label>
            <input id="theme_repository" name="theme_repository" type="url" maxlength="2048" placeholder="@copy('livewire.create-local-site-form.https-github-com-example-theme-git')" autocomplete="off" :disabled="themeSource !== 'git'" :required="themeSource === 'git'">

            <label for="theme_ref">@copy('livewire.create-local-site-form.branch-or-tag-optional')</label>
            <input id="theme_ref" name="theme_ref" value="{{ old('theme_ref') }}" maxlength="128" :disabled="themeSource !== 'git'">
        </div>
        <label for="title">@copy('livewire.create-local-site-form.site-title')</label>
        <input id="title" name="title" value="{{ old('title') }}" maxlength="160" required>

        <div x-show="themeSource !== 'git'">
            <label for="slug">@copy('livewire.create-local-site-form.theme-slug')</label>
            <input id="slug" name="slug" value="{{ old('slug') }}" maxlength="41" pattern="[a-z0-9][a-z0-9_\-]*" :disabled="themeSource === 'git'" :required="themeSource !== 'git'">

        </div>

        <input type="hidden" name="auto_port" value="{{ old('auto_port', filled(old('port')) ? '0' : '1') }}" :value="customPort ? '0' : '1'">
        <label class="checkbox-label" for="custom_port">
            <input id="custom_port" type="checkbox" role="switch" x-model="customPort" :aria-checked="customPort.toString()" aria-controls="custom_port_fields">
            @copy('livewire.create-local-site-form.use-custom-port')
        </label>

        <div id="custom_port_fields" x-cloak x-show="customPort">
            <label for="port">@copy('livewire.create-local-site-form.worker-host-http-port')</label>
            <input id="port" name="port" type="number" min="1024" max="65535" value="{{ old('port') }}" placeholder="@copy('livewire.create-local-site-form.port-placeholder')" :disabled="!customPort" :required="customPort">
        </div>

        <label for="admin_user">@copy('livewire.create-local-site-form.wordpress-administrator-username')</label>
        <input id="admin_user" name="admin_user" value="{{ old('admin_user', 'admin') }}" maxlength="60" required>

        <label for="admin_email">@copy('livewire.create-local-site-form.wordpress-administrator-email')</label>
        <input id="admin_email" name="admin_email" type="email" value="{{ old('admin_email') }}" maxlength="254" required>

        <label for="password">@copy('livewire.create-local-site-form.wordpress-administrator-password')</label>
        <input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>

        <label for="password_confirmation">@copy('livewire.create-local-site-form.confirm-password')</label>
        <input id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>

        <button class="button" type="submit" :disabled="busy || uncertain" wire:loading.attr="disabled" wire:target="createSite">
            <span wire:loading.remove wire:target="createSite">@copy('livewire.create-local-site-form.create-site')</span>
            <span class="spinner" wire:loading wire:target="createSite" role="status">@copy('livewire.create-local-site-form.requesting-site-creation')</span>
        </button>
        <p class="muted" wire:loading wire:target="createSite">@copy('livewire.create-local-site-form.contacting-the-worker-provisioning-continues-after-the-request-is-accept')</p>
        <div class="progress-track" wire:loading.block wire:target="createSite" aria-hidden="true"></div>
    </form>
    @endif
</div>
