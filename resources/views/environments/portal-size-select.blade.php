<label for="environment_size">@copy('pages.infrastructure.choose-size')</label>
<select id="environment_size" name="size" x-model="selected" x-on:change="choose()" required>
    <option value="">@copy('pages.infrastructure.choose-placeholder')</option>
    <template x-for="size in catalog[environmentName()]" :key="size.id">
        <option :value="size.id" x-text="`${size.name} — ${size.cpu_millis}m CPU / ${size.memory_mb} MiB RAM / ${size.disk_mb === 0 ? @js(\MM\Aeris\Support\Copy::text('pages.infrastructure.no-disk-quota')) : size.disk_mb + ' ' + @js(\MM\Aeris\Support\Copy::text('pages.infrastructure.disk-unit'))}`"></option>
    </template>
</select>
