import './bootstrap';
import { initFlightRadarMap } from './radar/flightradar-map';
import { initTourSpotlight } from './tutorial/tour-spotlight';

window.initFlightRadarMap = initFlightRadarMap;
initTourSpotlight();

window.getAviationTheme = function getAviationTheme() {
    try {
        const saved = localStorage.getItem('color-scheme');
        if (saved === 'light' || saved === 'dark') return saved;
    } catch (_) {}
    return document.documentElement.dataset.theme === 'corporate' ? 'light' : 'dark';
};

window.applyAviationTheme = function applyAviationTheme(scheme, persist = false) {
    const resolved = scheme === 'light' ? 'light' : 'dark';
    const meta = document.querySelector('meta[name="color-scheme"]');
    if (meta) meta.content = resolved;
    document.documentElement.dataset.theme = resolved === 'light' ? 'corporate' : 'night';

    if (persist) {
        try {
            localStorage.setItem('color-scheme', resolved);
        } catch (_) {}
    }

    window.dispatchEvent(new CustomEvent('aviation-theme-changed', { detail: { theme: resolved } }));
};

window.toggleAviationTheme = function toggleAviationTheme() {
    const current = window.getAviationTheme();
    const next = current === 'dark' ? 'light' : 'dark';
    window.applyAviationTheme(next, true);
};

// Re-apply persisted theme after Livewire wire:navigate transitions
document.addEventListener('livewire:navigated', () => {
    window.applyAviationTheme(window.getAviationTheme(), false);
});

// Sync theme across browser tabs
window.addEventListener('storage', (e) => {
    if (e.key !== 'color-scheme') return;
    if (e.newValue === 'light' || e.newValue === 'dark') {
        window.applyAviationTheme(e.newValue, false);
    }
});
