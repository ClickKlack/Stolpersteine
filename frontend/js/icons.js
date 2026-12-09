/**
 * Wiederverwendbare SVG-Icons als HTML-Strings.
 * Verwendung in Alpine.js: <span x-html="ICONS.wikidata"></span>
 */
const ICONS = {
    // Dashboard-Icons (Outline, 20px, currentColor)
    dashPerson: `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>`,
    dashStein: `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M7 8h10M7 12h10M7 16h6"/></svg>`,
    dashOrt: `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/></svg>`,
    dashDokument: `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M16 13H8M16 17H8M10 9H8"/></svg>`,

    // Wikidata-Barcode-Logo (vereinfacht, Originalfarben #990000 / #339966)
    wikidata: `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="14" height="14" aria-hidden="true">
        <rect x="1"  y="1" width="4" height="22" fill="#990000"/>
        <rect x="7"  y="1" width="2" height="22" fill="#990000"/>
        <rect x="11" y="1" width="5" height="22" fill="#339966"/>
        <rect x="18" y="1" width="2" height="22" fill="#990000"/>
        <rect x="22" y="1" width="2" height="22" fill="#339966"/>
    </svg>`,

    // OpenStreetMap-Pin in OSM-Grün (#7EBC6F)
    osm: `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="14" height="14" aria-hidden="true">
        <path d="M12 2C8.686 2 6 4.686 6 8c0 4.418 6 12 6 12s6-7.582 6-12c0-3.314-2.686-6-6-6z" fill="#7EBC6F"/>
        <circle cx="12" cy="8" r="2.2" fill="white"/>
    </svg>`,

    // Kamera-Symbol für lokales Foto
    foto: `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" width="14" height="14" fill="currentColor" aria-hidden="true">
        <path fill-rule="evenodd" d="M4 5a2 2 0 00-2 2v8a2 2 0 002 2h12a2 2 0 002-2V7a2 2 0 00-2-2h-1.586a1 1 0 01-.707-.293l-1.121-1.121A2 2 0 0011.172 3H8.828a2 2 0 00-1.414.586L6.293 4.707A1 1 0 015.586 5H4zm6 9a3 3 0 100-6 3 3 0 000 6z" clip-rule="evenodd"/>
    </svg>`,

    // Wikimedia Commons-Logo (vereinfacht, Commons-Blau #006699)
    commons: `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="14" height="14" aria-hidden="true">
        <circle cx="12" cy="12" r="11" fill="#006699"/>
        <text x="12" y="17" text-anchor="middle" font-family="serif" font-size="14" font-weight="bold" fill="white">W</text>
    </svg>`,

    // Wikipedia-Logo (vereinfacht, Wikipedia-Blau #3366CC)
    wikipedia: `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="14" height="14" aria-hidden="true">
        <circle cx="12" cy="12" r="11" fill="#3366CC"/>
        <text x="12" y="17" text-anchor="middle" font-family="serif" font-size="14" font-weight="bold" fill="white">W</text>
    </svg>`,
};
