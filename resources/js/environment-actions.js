window.environmentActions = () => ({
    open: false,
    overflowCount: 0,
    visibleCount: -1,
    items: [],
    observer: null,
    mobile: null,
    viewportChanged: null,
    init() {
        this.$nextTick(() => {
            this.items = Array.from(this.$el.children).filter(item => item !== this.$refs.overflow);
            for (const item of this.items) {
                const control = item.matches('form') ? item.querySelector('button') : item;
                const label = document.createElement('span');
                label.className = 'environment-action-label';
                label.textContent = control.getAttribute('aria-label') || control.title;
                control.append(label);
            }
            this.observer = new ResizeObserver(() => this.fit());
            this.observer.observe(this.$el);
            this.mobile = matchMedia('(max-width: 700px)');
            this.viewportChanged = () => this.fit();
            this.mobile.addEventListener('change', this.viewportChanged);
            this.fit();
        });
    },
    fit() {
        const gap = parseFloat(getComputedStyle(this.$el).columnGap) || 0;
        const width = parseFloat(getComputedStyle(this.$refs.toggle).width);
        const available = this.$el.clientWidth;
        const count = this.mobile.matches ? 0 : (
            this.items.length * (width + gap) - gap <= available
                ? this.items.length
                : Math.max(0, Math.floor((available + gap) / (width + gap)) - 1)
        );
        if (count === this.visibleCount) return;
        const focused = document.activeElement;
        const hadFocus = this.$el.contains(focused);
        this.visibleCount = count;
        this.overflowCount = this.items.length - count;
        for (const [index, item] of this.items.entries()) {
            if (index < count) this.$el.insertBefore(item, this.$refs.overflow);
            else this.$refs.menu.append(item);
        }
        if (!this.overflowCount) this.open = false;
        if (hadFocus) this.$nextTick(() => {
            if (!this.open && this.$refs.menu.contains(focused)) this.$refs.toggle.focus();
            else if (!this.overflowCount && focused === this.$refs.toggle) {
                Array.from(this.$el.querySelectorAll(':scope > a[href], :scope > button:not(:disabled), :scope > form button:not(:disabled)')).at(-1)?.focus();
            }
            else focused.focus();
        });
    },
    show() {
        this.open = true;
        this.$nextTick(() => this.$refs.menu.querySelector('a[href], button:not(:disabled)')?.focus());
    },
    close(restoreFocus = false) {
        if (!this.open) return;
        this.open = false;
        if (restoreFocus) this.$refs.toggle.focus();
    },
    destroy() {
        this.observer?.disconnect();
        this.mobile?.removeEventListener('change', this.viewportChanged);
    },
});
