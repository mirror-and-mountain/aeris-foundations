/**
 * Keep a pool's machine size, location and automatic profile consistent.
 *
 * @param {object} options
 * @param {Array<{id: number, usage: string, label: string}>} options.sizes Machine sizes.
 * @param {Array<{id: number, name: string}>} options.locations Locations.
 * @param {Array<{id: number, provider_size_id: number, location_id: number}>} options.profiles Profiles with pinned releases.
 * @param {string[]} options.taken "sizeId:locationId" pairs that already have a pool.
 * @param {number|string|null} options.sizeId Selected machine size.
 * @param {number|string|null} options.locationId Selected location.
 * @param {string} options.name Current pool name.
 * @returns {object} Alpine component state.
 */
export function workerPoolForm({sizes, locations, profiles = [], taken = [], sizeId = '', locationId = '', name = ''}) {
    return {
        sizes,
        locations,
        profiles,
        taken,
        sizeId: String(sizeId ?? ''),
        locationId: String(locationId ?? ''),
        name,
        nameEdited: name !== '',
        get selectedSize() {
            return this.sizes.find(size => String(size.id) === this.sizeId) ?? null;
        },
        get selectedLocation() {
            return this.locations.find(location => String(location.id) === this.locationId) ?? null;
        },
        get mode() {
            return this.selectedSize?.usage ?? '';
        },
        get matchingProfiles() {
            return this.profiles.filter(profile => String(profile.provider_size_id) === this.sizeId
                && String(profile.location_id) === this.locationId);
        },
        isTaken(sizeId, locationId) {
            return this.taken.includes(`${sizeId}:${locationId}`);
        },
        locationTaken(locationId) {
            return this.sizeId !== '' && this.isTaken(this.sizeId, locationId);
        },
        select() {
            if (this.locationTaken(this.locationId)) this.locationId = '';
            if (!this.nameEdited && this.selectedSize && this.selectedLocation) {
                this.name = `${this.selectedSize.label} · ${this.selectedLocation.name}`;
            }
        },
    };
}

if (typeof window !== 'undefined') {
    window.workerPoolForm = workerPoolForm;
}
