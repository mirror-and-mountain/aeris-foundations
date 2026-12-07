export const THEME_KEY = 'aeris-theme';
export const SIDEBAR_KEY = 'aeris-sidebar-collapsed';
export const THEME_MODES = ['system', 'light', 'dark'];

// Mirrors the inline script in layouts/partials/theme-init.blade.php, which runs before first paint.
export const normalizeThemeMode = value => THEME_MODES.includes(value) ? value : 'system';

export const resolveTheme = (mode, prefersDark) => mode === 'dark' || (mode === 'system' && prefersDark) ? 'dark' : 'light';

export function applyTheme(mode, prefersDark, root = document.documentElement) {
    const theme = resolveTheme(mode, prefersDark);
    root.classList.toggle('dark', theme === 'dark');
    root.style.colorScheme = theme;
    return theme;
}

function readStorage(key) {
    try {
        return localStorage.getItem(key);
    } catch (error) {
        console.warn(`Could not read the ${key} preference.`, error);
        return null;
    }
}

function writeStorage(key, value) {
    try {
        localStorage.setItem(key, value);
    } catch (error) {
        console.warn(`Could not save the ${key} preference.`, error);
    }
}

window.portalShell = () => ({
    collapsed: false,
    mobileOpen: false,
    themeMode: 'system',
    colorScheme: null,
    schemeChanged: null,
    init() {
        this.collapsed = readStorage(SIDEBAR_KEY) === 'true';
        this.themeMode = normalizeThemeMode(readStorage(THEME_KEY));
        this.colorScheme = matchMedia('(prefers-color-scheme: dark)');
        this.schemeChanged = () => this.applyTheme();
        this.colorScheme.addEventListener('change', this.schemeChanged);
        this.applyTheme();
    },
    destroy() {
        this.colorScheme?.removeEventListener('change', this.schemeChanged);
    },
    applyTheme() {
        applyTheme(this.themeMode, this.colorScheme.matches);
    },
    setTheme(mode) {
        this.themeMode = normalizeThemeMode(mode);
        writeStorage(THEME_KEY, this.themeMode);
        this.applyTheme();
    },
    toggleSidebar() {
        this.collapsed = !this.collapsed;
        writeStorage(SIDEBAR_KEY, String(this.collapsed));
    },
    closeMobileNavigation() {
        if (this.mobileOpen) {
            this.mobileOpen = false;
            this.$refs.mobileMenuToggle.focus();
        }
    },
});
