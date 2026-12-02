<form class="card" wire:submit="create" x-data="{ edited: false }">
    <label for="organization-name">Organization name</label>
    <input id="organization-name" wire:model="name" maxlength="255" required
        x-on:input="if (!edited) $wire.slug = $event.target.value.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 63).replace(/-+$/, '')">
    @error('name') <p class="error" role="alert">{{ $message }}</p> @enderror
    <label for="organization-slug">Short name</label>
    <input id="organization-slug" wire:model="slug" maxlength="63" pattern="[a-z0-9]+(-[a-z0-9]+)*" required x-on:input="edited = true" aria-describedby="organization-slug-help">
    <small id="organization-slug-help">A unique identifier for this organization. Use lowercase letters and numbers, separated by hyphens.</small>
    @error('slug') <p class="error" role="alert">{{ $message }}</p> @enderror
    @include('aeris::forms.fields', ['form' => 'organization', 'operation' => 'create', 'record' => null, 'livewire' => true])
    <button class="button" type="submit" wire:loading.attr="disabled">Create organization</button>
</form>
