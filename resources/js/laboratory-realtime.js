import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

// This JS bundle is loaded only on /laboratory, not in the physician panel.
const root = document.getElementById('lab-realtime');

if (root) {
    const clinicId = root.dataset.clinicId || '';
    const userId = root.dataset.userId || '';
    const channelName = `laboratory.clinic.${clinicId}.user.${userId}`;
    const token = root.dataset.csrfToken || '';
    const authUrl = root.dataset.channelAuthUrl || '';
    const fragmentUrl = root.dataset.fragmentUrl || '';
    const list = document.getElementById('lab-researches-list');
    const status = document.getElementById('lab-realtime-status');
    const notice = document.getElementById('lab-new-research-notice');
    const refreshButton = document.getElementById('lab-refresh-now');

    let inFlight = false;
    let needsRefresh = false;
    let refreshTimer = null;
    let refreshAfterHidden = false;
    let accessRevoked = false;
    let echo = null;

    function showConnection(message, style = 'secondary') {
        if (!status || (accessRevoked && style !== 'danger')) return;
        status.textContent = message;
        status.className = `badge rounded-pill text-bg-${style}`;
    }

    function revokeAccess() {
        accessRevoked = true;
        needsRefresh = false;
        refreshAfterHidden = false;
        clearTimeout(refreshTimer);
        echo?.disconnect();
        list?.replaceChildren();
        notice?.classList.add('d-none');
        showConnection('Войдите повторно', 'danger');
    }

    async function refreshList() {
        if (accessRevoked || !fragmentUrl || !list) return;
        if (inFlight) {
            needsRefresh = true;
            return;
        }
        if (document.visibilityState === 'hidden') {
            refreshAfterHidden = true;
            return;
        }

        inFlight = true;
        refreshAfterHidden = false;
        try {
            const url = new URL(fragmentUrl, window.location.origin);
            // Keep the user's search, status and pagination filters.
            url.search = window.location.search;

            const response = await fetch(url.toString(), {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    'Accept': 'text/html',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            if ([401, 403, 419].includes(response.status) || response.redirected) {
                revokeAccess();
                return;
            }
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const html = await response.text();
            if (accessRevoked) return;
            // All HTML comes from the authenticated Laravel Blade fragment.
            list.innerHTML = html;
            list.setAttribute('data-last-update', new Date().toISOString());
        } catch (error) {
            showConnection('Не удалось обновить', 'warning');
            console.error('[Norhnaim Laboratory] List refresh failed', error);
        } finally {
            inFlight = false;
            if (needsRefresh) {
                needsRefresh = false;
                queueRefresh();
            }
        }
    }

    function queueRefresh() {
        if (accessRevoked) return;
        clearTimeout(refreshTimer);
        refreshTimer = setTimeout(refreshList, 250);
    }

    refreshButton?.addEventListener('click', refreshList);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible' && refreshAfterHidden) {
            queueRefresh();
        }
    });

    const key = root.dataset.reverbKey || import.meta.env.VITE_REVERB_APP_KEY || '';
    const host = import.meta.env.VITE_REVERB_HOST || window.location.hostname;
    const scheme = import.meta.env.VITE_REVERB_SCHEME || window.location.protocol.replace(':', '');
    const useTls = scheme === 'https';
    const port = Number(import.meta.env.VITE_REVERB_PORT || (useTls ? 443 : 8081));

    if (!/^[1-9]\d*$/.test(clinicId) || !/^[1-9]\d*$/.test(userId) || !key || !Number.isInteger(port) || port < 1 || port > 65535 || !token || !authUrl) {
        showConnection('WebSocket не настроен', 'warning');
    } else {
        // Browser keys are public identifiers. The Reverb secret remains server-side.
        window.Pusher = Pusher;
        echo = new Echo({
            broadcaster: 'reverb',
            key,
            wsHost: host,
            wsPort: port,
            wssPort: port,
            forceTLS: useTls,
            enabledTransports: useTls ? ['wss'] : ['ws'],
            authEndpoint: authUrl,
            // Pusher JS v8+ prefers channelAuthorization; authEndpoint/auth
            // are retained for Laravel Echo compatibility.
            channelAuthorization: {
                endpoint: authUrl,
                transport: 'ajax',
                headers: {
                    'X-CSRF-TOKEN': token,
                    'X-Requested-With': 'XMLHttpRequest',
                },
            },
            auth: {
                headers: {
                    'X-CSRF-TOKEN': token,
                    'X-Requested-With': 'XMLHttpRequest',
                },
            },
        });

        echo.private(channelName)
            .listen('.laboratory.research.changed', (event) => {
                if (accessRevoked) return;
                if (event?.change === 'created' && notice) {
                    const current = new URLSearchParams(window.location.search);
                    if ((current.get('q') || '') !== '' || (current.get('status') || '') !== '' || Number(current.get('page') || 1) > 1) {
                        notice.classList.remove('d-none');
                    }
                }
                queueRefresh();
            });

        const socket = echo.connector?.pusher?.connection;
        socket?.bind('connected', () => {
            showConnection('Проверка доступа…', 'secondary');
        });
        for (const state of ['disconnected', 'unavailable', 'failed']) {
            socket?.bind(state, () => showConnection('Нет соединения · обновить вручную', 'warning'));
        }
        socket?.bind('connecting', () => showConnection('Подключение…', 'secondary'));
        socket?.bind('error', (error) => {
            console.warn('[Norhnaim Laboratory] WebSocket connection issue', error);
            showConnection('Ошибка WebSocket', 'warning');
        });
        const subscription = echo.connector?.pusher?.channel(`private-${channelName}`);
        subscription?.bind('pusher:subscription_succeeded', () => {
            if (accessRevoked) return;
            showConnection('В реальном времени', 'success');
            // Reconcile changes after authorization succeeds, including reconnects.
            queueRefresh();
        });
        subscription?.bind('pusher:subscription_error', (error) => {
            if ([401, 403, 419].includes(Number(error?.status))) {
                revokeAccess();
                return;
            }
            showConnection('Нет доступа к каналу', 'danger');
        });

        window.addEventListener('beforeunload', () => echo.disconnect(), { once: true });
    }
}
