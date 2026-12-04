let activeTrigger = null;
let activeDialog = null;
let previousOverflow = '';

const drawer = () => document.getElementById('aeris-guide-drawer');
const restorePage = dialog => {
    if (activeDialog !== dialog || dialog.open) return;
    document.body.style.overflow = previousOverflow;
    activeTrigger?.setAttribute('aria-expanded', 'false');
    if (activeTrigger?.isConnected) activeTrigger.focus();
    activeTrigger = null;
    activeDialog = null;
};
const closeGuide = dialog => {
    dialog.close();
    restorePage(dialog);
};

document.addEventListener('click', event => {
    if (!(event.target instanceof Element)) return;
    const dialog = drawer();
    if (!(dialog instanceof HTMLDialogElement)) return;
    if (event.target.closest('[data-close-guide]')) {
        closeGuide(dialog);
        return;
    }
    const trigger = event.target.closest('[data-aeris-guide]');
    if (trigger) {
        const template = document.getElementById(trigger.dataset.aerisGuide);
        if (!(template instanceof HTMLTemplateElement)) {
            throw new Error('The requested Aeris help guide is missing.');
        }
        activeTrigger?.setAttribute('aria-expanded', 'false');
        activeTrigger = trigger;
        dialog.querySelector('#aeris-guide-title').textContent = trigger.dataset.guideTitle;
        dialog.querySelector('[data-guide-content]').replaceChildren(template.content.cloneNode(true));
        if (!dialog.open) {
            previousOverflow = document.body.style.overflow;
            dialog.showModal();
            activeDialog = dialog;
            document.body.style.overflow = 'hidden';
        }
        trigger.setAttribute('aria-expanded', 'true');
        dialog.querySelector('[data-guide-content]').scrollTop = 0;
        return;
    }
    if (event.target === dialog) {
        const rect = dialog.getBoundingClientRect();
        if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) {
            closeGuide(dialog);
        }
    }
});

document.addEventListener('close', event => {
    restorePage(event.target);
}, true);

document.addEventListener('keydown', event => {
    const dialog = drawer();
    if (event.key === 'Escape' && !event.defaultPrevented && dialog?.open && dialog.contains(event.target)) {
        event.preventDefault();
        closeGuide(dialog);
    }
});

document.addEventListener('livewire:navigating', () => {
    const dialog = drawer();
    if (dialog?.open) {
        closeGuide(dialog);
    }
});
