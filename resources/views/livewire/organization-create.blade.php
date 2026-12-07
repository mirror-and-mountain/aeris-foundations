<form class="card" wire:submit="create" x-data="{ edited: false }">
    <h2>@copy('forms.organizations.creation.create-organization') @include('aeris::guides.trigger', ['guide' => 'livewire.organization-create.overview', 'title' => \MM\Aeris\Support\Copy::text('forms.organizations.creation.create-organization')])</h2>
    <label for="organization-name">@copy('forms.organizations.creation.organization-name')</label>
    <input id="organization-name" wire:model="name" maxlength="255" required
        x-on:input="if (!edited) $wire.slug = $event.target.value.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 63).replace(/-+$/, '')">
    @error('name') <p class="error" role="alert">{{ $message }}</p> @enderror
    <label for="organization-slug">@copy('forms.organizations.creation.short-name')</label>
    <input id="organization-slug" wire:model="slug" maxlength="63" pattern="[a-z0-9]+(-[a-z0-9]+)*" required x-on:input="edited = true">
    @error('slug') <p class="error" role="alert">{{ $message }}</p> @enderror
    @include('aeris::forms.fields', ['form' => 'organization', 'operation' => 'create', 'record' => null, 'livewire' => true])
    <button class="button" type="submit" wire:loading.attr="disabled">@copy('forms.organizations.creation.create-organization')</button>
</form>
