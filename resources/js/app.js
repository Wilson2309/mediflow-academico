import Alpine from 'alpinejs';
import { removeKeysWithPrefixes } from './security/browser-storage.js';

window.Alpine = Alpine;


const ONLINE_ONLY_DEFAULT = 'Esta acción requiere conexión con MediFlow.';
const FINANCE_BLOCK_MESSAGE = 'No se puede registrar ni modificar pagos sin conexión. Esta acción se habilitará cuando vuelva la conexión.';
const ADMIN_BLOCK_MESSAGE = 'No se pueden realizar cambios administrativos sin conexión.';
const OFFLINE_MESSAGE = 'Sin conexión. Algunas acciones fueron bloqueadas para evitar pérdida o duplicación de datos.';
const RESTORED_MESSAGE = 'Conexión restablecida.';
const CLINICAL_FORM_OFFLINE_MESSAGE = 'No se puede enviar este formulario sin conexión. La información permanece únicamente en esta pestaña y se perderá si la cierras o recargas.';
const DISABLED_CLASSES = ['opacity-50', 'cursor-not-allowed', 'pointer-events-none'];
const SENSITIVE_ACTION_PATTERNS = [
    { pattern: /\/payments(\/|$)/, message: FINANCE_BLOCK_MESSAGE },
    { pattern: /\/users(\/|$)/, message: 'No se pueden crear ni modificar usuarios sin conexión.' },
    { pattern: /\/settings\/clinic(\/|$)/, message: ADMIN_BLOCK_MESSAGE },
    { pattern: /\/prescriptions\/\d+\/(sign|send-email)(\/|$)/, message: 'No se puede firmar ni enviar recetas sin conexión.' },
];

const CONNECTION_STATES = Object.freeze({
    ONLINE: 'ONLINE',
    OFFLINE: 'OFFLINE',
});
let connection = {
    state: navigator.onLine ? CONNECTION_STATES.ONLINE : CONNECTION_STATES.OFFLINE,
    browserOnline: navigator.onLine,
    lastCheckedAt: null,
};
let toastTimer = null;
let hadConnectivityIssue = false;

function purgeLegacyClinicalDrafts() {
    return removeKeysWithPrefixes(window.localStorage, ['mediflow:draft:']);
}

function isOnlineReady() {
    return connection.state === CONNECTION_STATES.ONLINE;
}

function toast(message, tone = 'warning') {
    const container = document.getElementById('connection-toast-container');
    if (! container || ! message) {
        return;
    }

    window.clearTimeout(toastTimer);
    container.innerHTML = '';

    const card = document.createElement('div');
    const isSuccess = tone === 'success';
    card.className = [
        'translate-x-0 rounded-lg border px-4 py-3 text-sm font-semibold shadow-lg transition-all duration-300',
        isSuccess ? 'border-[#10B981]/30 bg-[#ECFDF5] text-[#047857]' : 'border-[#EF4444]/30 bg-[#FEF2F2] text-[#B91C1C]',
    ].join(' ');
    card.textContent = message;
    container.appendChild(card);

    toastTimer = window.setTimeout(() => {
        card.classList.add('translate-x-full', 'opacity-0');
        window.setTimeout(() => card.remove(), 300);
    }, isSuccess ? 3500 : 6000);
}

function updateIndicator() {
    const indicator = document.getElementById('connection-status');
    if (! indicator) {
        return;
    }

    const label = indicator.querySelector('[data-connection-label]');
    const dot = indicator.querySelector('[data-connection-dot]');
    const states = {
        ONLINE: {
            text: 'Conectado',
            className: 'hidden items-center gap-2 rounded-full border border-[#10B981]/20 bg-[#10B981]/10 px-3 py-2 text-xs font-bold text-[#047857] sm:inline-flex',
            dotClass: 'h-2 w-2 rounded-full bg-[#10B981]',
        },
        OFFLINE: {
            text: 'Sin conexión',
            className: 'hidden items-center gap-2 rounded-full border border-[#EF4444]/20 bg-[#EF4444]/10 px-3 py-2 text-xs font-bold text-[#B91C1C] sm:inline-flex',
            dotClass: 'h-2 w-2 rounded-full bg-[#EF4444]',
        },
    };
    const state = states[connection.state] || states.ONLINE;

    indicator.dataset.status = connection.state.toLowerCase();
    indicator.className = state.className;
    if (label) {
        label.textContent = state.text;
    }
    if (dot) {
        dot.className = state.dotClass;
    }
}

function legacyConnectionStatus(state) {
    if (state === CONNECTION_STATES.ONLINE) {
        return 'connected';
    }
    return 'offline';
}

function publishConnection() {
    window.dispatchEvent(new CustomEvent('mediflow:connection-change', {
        detail: {
            ...connection,
            status: legacyConnectionStatus(connection.state),
        },
    }));
}

function setConnection(nextConnection, notify = true) {
    const previousState = connection.state;
    const stateChanged = previousState !== nextConnection.state;
    connection = { ...nextConnection };
    updateIndicator();
    updateOnlineOnlyElements();
    publishConnection();

    if (connection.state !== CONNECTION_STATES.ONLINE) {
        hadConnectivityIssue = true;
    }

    if (! notify || ! stateChanged) {
        return;
    }

    if (connection.state === CONNECTION_STATES.OFFLINE) {
        toast(OFFLINE_MESSAGE);
    } else if (previousState !== CONNECTION_STATES.ONLINE || hadConnectivityIssue) {
        hadConnectivityIssue = false;
        toast(RESTORED_MESSAGE, 'success');
    }
}

function checkConnection(notify = true) {
    const browserOnline = navigator.onLine;
    setConnection({
        state: browserOnline ? CONNECTION_STATES.ONLINE : CONNECTION_STATES.OFFLINE,
        browserOnline,
        lastCheckedAt: new Date().toISOString(),
    }, notify);

    return connection;
}

function markSensitiveElements() {
    document.querySelectorAll('form[action], a[href]').forEach((element) => {
        const target = element.getAttribute('action') || element.getAttribute('href') || '';
        const match = SENSITIVE_ACTION_PATTERNS.find((entry) => entry.pattern.test(target));

        if (! match) {
            return;
        }

        element.dataset.requiresOnline = element.dataset.requiresOnline || 'true';
        element.dataset.offlineBlockMessage = element.dataset.offlineBlockMessage || match.message;
    });

    document.querySelectorAll('a[href*="/reports/"][href*="/export"], a[href*="/reports/"][href*="/print"]').forEach((element) => {
        element.dataset.requiresOnline = element.dataset.requiresOnline || 'true';
        element.dataset.offlineBlockMessage = element.dataset.offlineBlockMessage || 'No se pueden generar reportes sin conexión.';
    });
}

function setDisabled(element, disabled) {
    if (disabled) {
        if (! element.dataset.originalTabIndex && element.hasAttribute('tabindex')) {
            element.dataset.originalTabIndex = element.getAttribute('tabindex');
        }
        element.dataset.offlineDisabled = 'true';
        element.setAttribute('aria-disabled', 'true');
        element.setAttribute('tabindex', '-1');
        if ('disabled' in element) {
            element.disabled = true;
        }
        element.classList.add(...DISABLED_CLASSES);
        return;
    }

    if (element.dataset.offlineDisabled !== 'true') {
        return;
    }

    element.removeAttribute('aria-disabled');
    if (element.dataset.originalTabIndex) {
        element.setAttribute('tabindex', element.dataset.originalTabIndex);
        delete element.dataset.originalTabIndex;
    } else {
        element.removeAttribute('tabindex');
    }
    if ('disabled' in element) {
        element.disabled = false;
    }
    element.classList.remove(...DISABLED_CLASSES);
    delete element.dataset.offlineDisabled;
}

function updateOnlineOnlyElements() {
    const shouldDisable = ! isOnlineReady();
    document.querySelectorAll('[data-requires-online="true"]').forEach((element) => {
        setDisabled(element, shouldDisable);
        if (element.matches('form')) {
            element.querySelectorAll('button[type="submit"], input[type="submit"]').forEach((button) => setDisabled(button, shouldDisable));
        }
    });
}

function blockMessageFor(element) {
    return element.dataset.offlineBlockMessage || element.closest('[data-offline-block-message]')?.dataset.offlineBlockMessage || ONLINE_ONLY_DEFAULT;
}

function preventOnlineOnlyAction(event) {
    const target = event.target instanceof Element ? event.target : null;
    const element = target?.closest('[data-requires-online="true"]');

    if (! element || isOnlineReady()) {
        return;
    }

    event.preventDefault();
    event.stopPropagation();
    toast(blockMessageFor(element));
}

function initOfflineProtection() {
    purgeLegacyClinicalDrafts();
    markSensitiveElements();
    updateIndicator();
    updateOnlineOnlyElements();

    document.addEventListener('click', preventOnlineOnlyAction, true);
    document.addEventListener('submit', preventOnlineOnlyAction, true);

    window.addEventListener('offline', () => checkConnection(true));
    window.addEventListener('online', () => checkConnection(true));
    checkConnection(false);
}

document.addEventListener('DOMContentLoaded', () => {
    initOfflineProtection();
});
window.MediFlowConnection = {
    check: checkConnection,
    states: CONNECTION_STATES,
    get state() {
        return connection.state;
    },
    get status() {
        return legacyConnectionStatus(connection.state);
    },
    get browserOnline() {
        return connection.browserOnline;
    },
    get lastCheckedAt() {
        return connection.lastCheckedAt;
    },
    messages: {
        clinicalFormBlocked: CLINICAL_FORM_OFFLINE_MESSAGE,
        financeBlocked: FINANCE_BLOCK_MESSAGE,
    },
};

Alpine.start();
