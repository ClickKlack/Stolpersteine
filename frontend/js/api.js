/**
 * Zentraler HTTP-Client.
 * Alle Anfragen laufen über diese Methoden – Cookie-Auth via credentials: 'include'.
 * Fehler werden als { status, message } geworfen.
 */
const api = (() => {
    async function request(method, path, data = null) {
        const opts = {
            method,
            credentials: 'include',
            headers: {},
        };

        if (data instanceof FormData) {
            // Kein Content-Type setzen – Browser setzt multipart/form-data inkl. Boundary
            opts.body = data;
        } else if (data !== null) {
            opts.headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(data);
        }

        const res = await fetch(CONFIG.apiBase + path, opts);

        if (res.status === 204) return null;

        const json = await res.json().catch(() => ({ error: res.statusText }));

        if (!res.ok) {
            if (res.status === 401 && !path.startsWith('/auth/login') && !path.startsWith('/auth/passwort')) {
                window.dispatchEvent(new CustomEvent('auth:session-expired'));
            }
            throw { status: res.status, message: json.error || res.statusText, details: json.details ?? null };
        }

        // Backend gibt immer { success: true, data: ... } zurück
        return json.data ?? json;
    }

    return {
        get:    (path)       => request('GET',    path),
        post:   (path, data) => request('POST',   path, data),
        put:    (path, data) => request('PUT',    path, data),
        delete: (path)       => request('DELETE', path),
        upload: (path, form) => request('POST',   path, form),
    };
})();

/**
 * Adresse eines Vorschaubilds (verkleinerte Variante statt Original).
 * typ: 'stein' | 'ortfoto' | 'zuschnitt'; groesse: 320 | 800 | 1600.
 * pfad (Dateipfad des Originals) kommt als Version in die Adresse: ein ersetztes Foto
 * hat einen neuen Pfad und wird so nicht aus dem Browser-Cache gezeigt.
 */
window.bildVorschau = function (typ, id, pfad, groesse = 320) {   // groesse 'original': unveränderte Datei
    if (!id) return null;
    return CONFIG.apiBase + '/bilder/' + typ + '/' + id + '/' + groesse + (pfad ? '?v=' + encodeURIComponent(pfad) : '');
};
