import { describe, it, expect } from 'vitest';
import { lesen } from './laden.js';

describe('index.html', () => {
    // Alpine 3 ruft init() einer x-data-Komponente selbst auf; x-init="init()" führte sie ein zweites Mal aus
    // (doppelte API-Anfragen, doppelte Listener und $watch)
    it('kein x-init="init()" neben x-data', () => {
        expect(lesen('frontend/index.html')).not.toMatch(/x-init="init\(\)"/);
    });
});
