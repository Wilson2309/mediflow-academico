export function removeKeysWithPrefixes(storage, prefixes) {
    if (! storage || ! Array.isArray(prefixes) || prefixes.length === 0) {
        return 0;
    }

    const allowedPrefixes = prefixes.filter((prefix) => typeof prefix === 'string' && prefix.length > 0);
    if (allowedPrefixes.length === 0) {
        return 0;
    }

    let storageLength;
    try {
        storageLength = storage.length;
    } catch (_error) {
        return 0;
    }

    let removed = 0;
    for (let index = storageLength - 1; index >= 0; index -= 1) {
        let key;
        try {
            key = storage.key(index);
        } catch (_error) {
            continue;
        }

        if (typeof key !== 'string' || ! allowedPrefixes.some((prefix) => key.startsWith(prefix))) {
            continue;
        }

        try {
            storage.removeItem(key);
            removed += 1;
        } catch (_error) {
            // La purga continúa con las demás claves si el navegador bloquea una eliminación.
        }
    }

    return removed;
}
