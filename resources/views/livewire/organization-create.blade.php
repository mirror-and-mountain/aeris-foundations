<form class="card" wire:submit="create" x-data="{ edited: false }">
    <label for="organization-name">@copy('forms.organizations.creation.organization-name')</label>
    <input id="organization-name" wire:model="name" maxlength="255" required
        x-on:input="if (!edited) $wire.slug = $event.target.value.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 63).replace(/-+$/, '')">
    @error('name') <p class="error" role="alert">{{ $message }}</p> @enderror
    <label for="organization-slug">@copy('forms.organizations.creation.short-name')</label>
    <input id="organization-slug" wire:model="slug" maxlength="63" pattern="[a-z0-9]+(-[a-z0-9]+)*" required x-on:input="edited = true">
    @error('slug') <p class="error" role="alert">{{ $message }}</p> @enderror
    @if ($billingRequired)
        <label for="organization-billing-name">@copy('forms.organizations.creation.billing-name')</label>
        <input id="organization-billing-name" wire:model="billingName" maxlength="100" autocomplete="off" required aria-describedby="organization-billing-help">
        @error('billingName') <p class="error" role="alert">{{ $message }}</p> @enderror
        <label for="organization-billing-email">@copy('forms.organizations.creation.billing-email')</label>
        <input id="organization-billing-email" type="email" wire:model="billingEmail" maxlength="254" autocomplete="off" required aria-describedby="organization-billing-help">
        @error('billingEmail') <p class="error" role="alert">{{ $message }}</p> @enderror
        <p class="muted field-help" id="organization-billing-help">@copy('forms.organizations.creation.billing-help')</p>
        <label class="checkbox-label"><input type="checkbox" wire:model.live="inviteBillingContact"> @copy('forms.organizations.creation.invite-billing-contact')</label>
        <p class="muted field-help">@copy('forms.organizations.creation.invite-help')</p>
        @if ($inviteBillingContact)
            <label for="billing-contact-role">@copy('forms.organizations.creation.invite-role')</label>
            <select id="billing-contact-role" wire:model="billingContactRole">
                <option value="reader">@copy('pages.customer-portals.reader')</option>
                <option value="owner">@copy('pages.customer-portals.owner')</option>
            </select>
            <p class="muted field-help">@copy('forms.organizations.creation.invite-role-help')</p>
            @error('billingContactRole') <p class="error" role="alert">{{ $message }}</p> @enderror
        @endif
    @endif
    @error('inviteBillingContact') <p class="error" role="alert">{{ $message }}</p> @enderror
    @include('aeris::forms.fields', ['form' => 'organization', 'operation' => 'create', 'record' => null, 'livewire' => true])
    <button class="button" type="submit" wire:loading.attr="disabled">@copy('forms.organizations.creation.create-organization')</button>
</form>
