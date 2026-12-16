/**
 * Lädt klassische Browser-Skripte (ohne Module, ohne Build) in die jsdom-Umgebung des Tests.
 *
 * - Alpine wird durch einen Stub ersetzt: Alpine.data/store sammeln die Komponenten,
 *   danach wird „alpine:init“ ausgelöst. Komponenten erhält man über komponente(name, …args).
 * - Konstanten/Funktionen auf oberster Ebene (const Lageplan, function ungespeichertMixin)
 *   sind bei eval nur lokal sichtbar; über `exporte` werden sie an globalThis gehängt.
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const WURZEL = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

export function alpineStub() {
    const daten = {}, stores = {};
    globalThis.Alpine = {
        data: (name, fn) => { daten[name] = fn; },
        store: (name, wert) => (wert === undefined ? stores[name] : (stores[name] = wert)),
    };
    return { daten, stores };
}

/**
 * @param {string[]} dateien Pfade relativ zum Projektverzeichnis
 * @param {string[]} exporte Namen auf oberster Ebene, die nach globalThis sollen
 */
export function laden(dateien, exporte = []) {
    const alpine = alpineStub();
    const code = dateien.map(d => readFileSync(path.join(WURZEL, d), 'utf8')).join('\n;\n')
        + '\n;' + exporte.map(n => `globalThis.${n} = ${n};`).join('\n');
    (0, eval)(code);
    document.dispatchEvent(new Event('alpine:init'));
    return {
        ...alpine,
        komponente: (name, ...args) => {
            if (!alpine.daten[name]) throw new Error(`Alpine-Komponente ${name} nicht registriert`);
            return alpine.daten[name](...args);
        },
    };
}

export function lesen(datei) {
    return readFileSync(path.join(WURZEL, datei), 'utf8');
}
