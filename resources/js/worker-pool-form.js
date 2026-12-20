export function workerPoolForm(sizes, mode, providerId) {
    return {
        sizes,
        mode,
        providerId: String(providerId ?? ''),
        get selectedSize() {
            return this.sizes.find(size => String(size.id) === this.providerId) ?? null;
        },
        allowsMode(mode) {
            return !this.selectedSize || this.selectedSize.usage === mode;
        },
        changeProvider(providerId) {
            this.providerId = String(providerId);
            if (this.selectedSize) this.mode = this.selectedSize.usage;
        },
    };
}

if (typeof window !== 'undefined') {
    window.workerPoolForm = workerPoolForm;
}
