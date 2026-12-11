import assert from 'node:assert/strict';
import test from 'node:test';

import { removeKeysWithPrefixes } from '../../resources/js/security/browser-storage.js';

const SENSITIVE_PREFIXES = [
    'mediflow:draft:',
    'mediflow:assistant:history:',
];

class FakeStorage {
    constructor(entries = {}) {
        this.entries = new Map(Object.entries(entries));
        this.getItemCalls = 0;
        this.clearCalls = 0;
    }

    get length() {
        return this.entries.size;
    }

    key(index) {
        return Array.from(this.entries.keys())[index] ?? null;
    }

    getItem() {
        this.getItemCalls += 1;
        throw new Error('La purga no debe leer valores.');
    }

    removeItem(key) {
        this.entries.delete(key);
    }

    clear() {
        this.clearCalls += 1;
        throw new Error('La purga no debe usar clear().');
    }
}

test('elimina todas las claves de borradores clínicos', () => {
    const storage = new FakeStorage({
        'mediflow:draft:clinic:user:patients:new': 'PHI_CANARY_BROWSER_STORAGE',
        'mediflow:draft:other:user:consultations:42': 'PHI_CANARY_BROWSER_STORAGE',
    });

    assert.equal(removeKeysWithPrefixes(storage, SENSITIVE_PREFIXES), 2);
    assert.equal(storage.length, 0);
});

test('elimina todos los historiales heredados del asistente', () => {
    const storage = new FakeStorage({
        'mediflow:assistant:history:clinic:user:medico': 'ASSISTANT_CANARY_BROWSER_STORAGE',
        'mediflow:assistant:history:other:user:recepcionista': 'ASSISTANT_CANARY_BROWSER_STORAGE',
    });

    assert.equal(removeKeysWithPrefixes(storage, SENSITIVE_PREFIXES), 2);
    assert.equal(storage.length, 0);
});

test('conserva la posición visual del asistente', () => {
    const storage = new FakeStorage({
        'mediflow:assistant:position:clinic:user:medico': '{"x":10,"y":20}',
    });

    assert.equal(removeKeysWithPrefixes(storage, SENSITIVE_PREFIXES), 0);
    assert.equal(storage.length, 1);
});

test('conserva el indicador visual de sugerencia', () => {
    const storage = new FakeStorage({
        'mediflow:assistant:suggestion:clinic:user:patients': 'shown',
    });

    assert.equal(removeKeysWithPrefixes(storage, SENSITIVE_PREFIXES), 0);
    assert.equal(storage.length, 1);
});

test('conserva claves ajenas a MediFlow', () => {
    const storage = new FakeStorage({
        'another-application:preference': 'unchanged',
    });

    assert.equal(removeKeysWithPrefixes(storage, SENSITIVE_PREFIXES), 0);
    assert.equal(storage.length, 1);
});

test('funciona con almacenamiento vacío', () => {
    const storage = new FakeStorage();

    assert.equal(removeKeysWithPrefixes(storage, SENSITIVE_PREFIXES), 0);
});

test('tolera una excepción al consultar length', () => {
    const storage = {
        get length() {
            throw new Error('Storage bloqueado');
        },
    };

    assert.doesNotThrow(() => removeKeysWithPrefixes(storage, SENSITIVE_PREFIXES));
    assert.equal(removeKeysWithPrefixes(storage, SENSITIVE_PREFIXES), 0);
});

test('tolera excepciones de key y removeItem', () => {
    const keyBlockedStorage = new FakeStorage({
        'mediflow:draft:first': 'PHI_CANARY_BROWSER_STORAGE',
    });
    keyBlockedStorage.key = () => {
        throw new Error('key bloqueado');
    };

    const removeBlockedStorage = new FakeStorage({
        'mediflow:draft:second': 'PHI_CANARY_BROWSER_STORAGE',
    });
    removeBlockedStorage.removeItem = () => {
        throw new Error('removeItem bloqueado');
    };

    assert.doesNotThrow(() => removeKeysWithPrefixes(keyBlockedStorage, SENSITIVE_PREFIXES));
    assert.doesNotThrow(() => removeKeysWithPrefixes(removeBlockedStorage, SENSITIVE_PREFIXES));
});

test('no lee valores ni utiliza clear', () => {
    const storage = new FakeStorage({
        'mediflow:draft:clinic:user:medical-records:new': 'PHI_CANARY_BROWSER_STORAGE',
        'mediflow:assistant:history:clinic:user:medico': 'ASSISTANT_CANARY_BROWSER_STORAGE',
    });

    assert.equal(removeKeysWithPrefixes(storage, SENSITIVE_PREFIXES), 2);
    assert.equal(storage.getItemCalls, 0);
    assert.equal(storage.clearCalls, 0);
});
