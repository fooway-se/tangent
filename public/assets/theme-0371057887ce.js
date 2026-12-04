export const THEME_STORAGE_KEY = 'tangent.theme';
export const THEMES = [
    { id: 'putty', label: 'Putty & Screen' },
    { id: 'rainbow', label: 'Rubber & Rainbow' },
    { id: 'breadbin', label: 'Breadbin' },
    { id: 'broadcast', label: 'Broadcast & Beige' },
    { id: 'cassette', label: 'Cassette & Colour' },
    { id: 'mono', label: 'Mono & Membrane' },
    { id: 'stripe', label: 'Stripe & Signal' },
    { id: 'paper', label: 'Paper & Rainbow' },
    { id: 'desk', label: 'Desk & Phosphor' },
    { id: 'silver', label: 'Silver & Speech' },
    { id: 'blue', label: 'Blue & Byte' },
    { id: 'cartridge', label: 'Cartridge & Cobalt' },
    { id: 'nordic', label: 'Nordic & Phosphor' },
    { id: 'desktop', label: 'Icon & Mouse' },
    { id: 'copper', label: 'Copper & Chroma' },
    { id: 'altair', label: 'Switches & Steel' },
    { id: 'atari-st', label: 'Studio & Sound' },
    { id: 'x68000', label: 'Arcade & Towers' },
    { id: 'pc88', label: 'Kana & Keycaps' },
    { id: 'microbee', label: 'Beehive & Beige' },
    { id: 'coleco-adam', label: 'Daisy & Data Pack' },
    { id: 'jupiter-ace', label: 'Ivory & Ink' },
    { id: 'oric-1', label: 'Chroma & Charcoal' },
    { id: 'dragon-32', label: 'Wedge & Raster' },
    { id: 'coco-2', label: 'Color BASIC & RGB' },
    { id: 'acorn-atom', label: 'Ivory & Assembly' },
    { id: 'pet', label: 'PET & Phosphor' },
    { id: 'atari-400', label: 'Membrane & Gold' },
    { id: 'zx80', label: 'White & Inverse' },
    { id: 'sord-m5', label: 'Keys & Cartridge' },
    { id: 'sony-msx2', label: 'Hit Bit & Hotkey' },
    { id: 'sega-sc-3000', label: 'Sega & BASIC' },
    { id: 'fm-towns', label: 'Towns & Hypermedia' },
    { id: 'plus-4', label: 'Lilac & Letters' },
    { id: 'archimedes-a3000', label: 'Red Keys & RISC' },
    { id: 'aquarius', label: 'Blue Keys & BASIC' },
    { id: 'sinclair-ql', label: 'Microdrive & Multitask' },
    { id: 'clean', label: 'Clean' },
    { id: 'clean-dark', label: 'Clean (dark)' },
];
export function normalizeTheme(value) {
    return THEMES.some((theme) => theme.id === value) ? value : 'putty';
}
export function nextTheme(current) {
    const index = THEMES.findIndex((theme) => theme.id === current);
    return THEMES[(index + 1) % THEMES.length].id;
}
export function themeLabel(id) {
    return THEMES.find((theme) => theme.id === id)?.label ?? THEMES[0].label;
}
export function loadTheme() {
    try {
        return normalizeTheme(window.localStorage.getItem(THEME_STORAGE_KEY));
    }
    catch {
        return 'putty';
    }
}
export function applyTheme(id) {
    const root = document.documentElement;
    if (id === 'putty')
        root.removeAttribute('data-theme');
    else
        root.setAttribute('data-theme', id);
    try {
        if (id === 'putty')
            window.localStorage.removeItem(THEME_STORAGE_KEY);
        else
            window.localStorage.setItem(THEME_STORAGE_KEY, id);
    }
    catch {
        /* Storage can be blocked; the choice then lasts for this page only. */
    }
}
