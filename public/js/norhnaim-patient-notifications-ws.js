(() => {
  'use strict';

  if (window.__norhnaimPatientNotificationsWsV1) return;
  window.__norhnaimPatientNotificationsWsV1 = true;

  const configUrl = '/patient/notifications/realtime-config';
  const syncInterval = 30000;
  const syncMinGap = 3000;
  let config = null;
  let socket = null;
  let subscribed = false;
  let accessRevoked = false;
  let pageSuspended = false;
  let retryDelay = 1000;
  let reconnectTimer = null;
  let handshakeTimer = null;
  let syncTimer = null;
  let pollTimer = null;
  let syncInFlight = false;
  let syncRequested = false;
  let listRequested = false;
  let lastSyncStart = -Infinity;
  let wsEventRevision = 0;
  let lastCounts = null;

  function onNotificationsPage() {
    return location.pathname.replace(/\/$/, '') === '/patient/notifications';
  }

  function clinicConfigUrl() {
    const uri = new URL(configUrl, location.origin);
    if (onNotificationsPage()) {
      const id = new URL(location.href).searchParams.get('clinic_id');
      if (id && /^[1-9][0-9]*$/.test(id)) uri.searchParams.set('clinic_id', id);
    }
    return uri.toString();
  }

  function validCounts(data) {
    return Number.isSafeInteger(data?.unread) && data.unread >= 0
      && Number.isSafeInteger(data?.read) && data.read >= 0;
  }

  function notificationLinks() {
    return Array.from(document.querySelectorAll('a.patient-sidebar__link')).filter((link) => {
      try {
        return new URL(link.getAttribute('href') || '', location.href).pathname.replace(/\/$/, '') === '/patient/notifications';
      } catch (_) { return false; }
    });
  }

  function updateCounters(data) {
    if (accessRevoked || !validCounts(data)) return;
    const { unread } = data;
    // Global counters belong to the sidebar only. The server decides clinic scope,
    // even when no explicit clinic_id is present in the URL.
    notificationLinks().forEach((link) => {
      let badge = link.querySelector('.patient-notification-count');
      if (!badge) {
        badge = document.createElement('span');
        badge.className = 'patient-notification-count';
        link.appendChild(badge);
      }
      badge.textContent = unread > 99 ? '99+' : String(unread);
      badge.hidden = unread === 0;
      badge.style.display = unread === 0 ? 'none' : '';
      link.setAttribute('aria-label', `Уведомления, непрочитанных: ${unread}`);
    });
    const scoped = data.selectedCounts;
    if (!validCounts(scoped)) return;
    document.querySelectorAll('[data-notification-count="read"]').forEach((badge) => {
      badge.textContent = String(scoped.read);
    });
    document.querySelectorAll('[data-notification-count="unread"]').forEach((badge) => {
      badge.textContent = String(scoped.unread);
    });
    document.querySelectorAll('.patient-notifications-tabs a').forEach((link) => {
      const isUnread = new URL(link.href, location.href).searchParams.get('filter') === 'unread';
      link.setAttribute('aria-label', `${isUnread ? 'Непрочитанные' : 'Прочитанные'} уведомления: ${isUnread ? scoped.unread : scoped.read}`);
    });
    const form = document.querySelector('[data-notification-read-all-form]');
    if (form) {
      form.hidden = scoped.unread === 0;
      form.style.display = scoped.unread === 0 ? 'none' : '';
    }
  }

  function closeSocket() {
    clearTimeout(handshakeTimer);
    handshakeTimer = null;
    const ws = socket;
    socket = null;
    subscribed = false;
    if (ws) {
      try { ws.close(); } catch (_) { /* already closed */ }
    }
  }

  function revokeAccess() {
    if (accessRevoked) return;
    accessRevoked = true;
    config = null;
    lastCounts = null;
    syncRequested = false;
    listRequested = false;
    clearTimeout(reconnectTimer);
    clearTimeout(syncTimer);
    clearInterval(pollTimer);
    reconnectTimer = syncTimer = pollTimer = null;
    closeSocket();
    notificationLinks().forEach((link) => {
      link.querySelector('.patient-notification-count')?.remove();
      link.setAttribute('aria-label', 'Уведомления');
    });
    if (onNotificationsPage()) {
      document.querySelector('.patient-notifications-toolbar')?.remove();
      document.querySelector('.patient-activity-pagination')?.remove();
      const list = document.querySelector('.patient-notifications-list');
      if (list) {
        const notice = document.createElement('div');
        notice.className = 'alert alert-warning';
        notice.setAttribute('role', 'alert');
        notice.textContent = 'Доступ к уведомлениям прекращён. Войдите повторно.';
        list.replaceChildren(notice);
      }
    }
  }

  function denied(response) {
    // Login and registration middleware can return redirects instead of JSON.
    if (response.redirected || [401, 403, 419].includes(response.status)) {
      revokeAccess();
      return true;
    }
    return false;
  }

  async function refreshVisibleNotifications(revision) {
    if (accessRevoked || pageSuspended || !onNotificationsPage() || document.hidden) return;
    try {
      const response = await fetch(location.href, {
        credentials: 'same-origin', cache: 'no-store',
        headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
      });
      if (accessRevoked || pageSuspended || denied(response) || !response.ok) return;
      const html = await response.text();
      if (accessRevoked || pageSuspended) return;
      if (revision !== wsEventRevision) { queueSync(true); return; }
      const doc = new DOMParser().parseFromString(html, 'text/html');
      if (!doc.querySelector('.patient-notifications-list')) return;
      for (const selector of ['.patient-notifications-toolbar', '.patient-notifications-list', '.patient-activity-pagination']) {
        const oldElement = document.querySelector(selector);
        const newElement = doc.querySelector(selector);
        if (oldElement && newElement) oldElement.replaceWith(document.importNode(newElement, true));
        else if (oldElement && !newElement && selector === '.patient-activity-pagination') oldElement.remove();
        else if (!oldElement && newElement && selector === '.patient-activity-pagination') {
          document.querySelector('.patient-notifications-list')?.insertAdjacentElement('afterend', document.importNode(newElement, true));
        }
      }
      // Do not overwrite server-rendered clinic counts with global WS counters.
    } catch (error) {
      console.debug('[NORHNAIM notifications] Refresh postponed:', error);
    }
  }

  function parseData(data) {
    if (typeof data === 'string') {
      try { return JSON.parse(data); } catch (_) { return null; }
    }
    return data && typeof data === 'object' ? data : null;
  }

  function validConfig(data) {
    if (!data || !/^private-patient\.notifications\.[1-9][0-9]*$/.test(data.channel || '')
        || data.event !== 'patient.notifications.counts.updated' || !validCounts(data.counts)
        || typeof data.enabled !== 'boolean') return false;
    if (!data.enabled) return true;
    try {
      const auth = new URL(data.authUrl, location.origin);
      return auth.origin === location.origin && auth.pathname === '/patient/notifications/broadcasting/auth'
        && typeof data.csrf === 'string' && data.csrf.length > 0
        && typeof data.key === 'string' && data.key.length > 0
        && typeof data.host === 'string' && data.host.length > 0
        && Number.isInteger(data.port) && data.port > 0 && data.port <= 65535
        && typeof data.secure === 'boolean';
    } catch (_) { return false; }
  }

  function scheduleReconnect() {
    if (accessRevoked || pageSuspended || document.hidden || reconnectTimer !== null) return;
    reconnectTimer = setTimeout(() => {
      reconnectTimer = null;
      queueSync(true); // Refresh HTTP authorization/config before opening a new socket.
    }, retryDelay);
    retryDelay = Math.min(30000, Math.round(retryDelay * 1.8));
  }

  function failSocket(ws) {
    if (socket !== ws || accessRevoked) return;
    closeSocket();
    scheduleReconnect();
  }

  async function authAndSubscribe(socketId, ws, connectionConfig) {
    try {
      const response = await fetch(connectionConfig.authUrl, {
        method: 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: {
          'Accept': 'application/json',
          'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
          'X-CSRF-TOKEN': connectionConfig.csrf,
          'X-Requested-With': 'XMLHttpRequest',
        },
        body: new URLSearchParams({ socket_id: socketId, channel_name: connectionConfig.channel }),
      });
      if (accessRevoked || socket !== ws) return;
      if (denied(response)) return;
      if (!response.ok) throw new Error(`Channel authorization failed: ${response.status}`);
      const data = await response.json();
      if (accessRevoked || socket !== ws) return;
      if (ws.readyState !== WebSocket.OPEN || typeof data.auth !== 'string' || !data.auth) throw new Error('Invalid subscription authorization');
      ws.send(JSON.stringify({ event: 'pusher:subscribe', data: { channel: connectionConfig.channel, auth: data.auth } }));
    } catch (error) {
      console.debug('[NORHNAIM notifications]', error.message);
      failSocket(ws);
    }
  }

  function connect() {
    if (accessRevoked || pageSuspended || document.hidden || !config?.enabled || socket || reconnectTimer !== null) return;
    const connectionConfig = config;
    const protocol = connectionConfig.secure ? 'wss' : 'ws';
    if (location.protocol === 'https:' && protocol === 'ws') return;
    const host = connectionConfig.host;
    const authority = host.includes(':') && !host.startsWith('[') ? `[${host}]` : host;
    const url = `${protocol}://${authority}:${connectionConfig.port}/app/${encodeURIComponent(connectionConfig.key)}?protocol=7&client=js&version=8.4.0&flash=false`;
    let ws;
    try { ws = new WebSocket(url); }
    catch (_) { scheduleReconnect(); return; }
    socket = ws;
    subscribed = false;
    let authStarted = false;
    handshakeTimer = setTimeout(() => failSocket(ws), 15000);
    ws.onmessage = (message) => {
      if (accessRevoked || socket !== ws) return;
      let frame;
      try { frame = JSON.parse(message.data); } catch (_) { return; }
      if (frame.event === 'pusher:connection_established' && !authStarted) {
        const data = parseData(frame.data);
        if (typeof data?.socket_id === 'string' && data.socket_id) {
          authStarted = true;
          void authAndSubscribe(data.socket_id, ws, connectionConfig);
        } else failSocket(ws);
      } else if (frame.event === 'pusher_internal:subscription_succeeded' && authStarted && frame.channel === connectionConfig.channel) {
        clearTimeout(handshakeTimer);
        handshakeTimer = null;
        subscribed = true;
        retryDelay = 1000; // A TCP/WebSocket open alone does not mean authorization succeeded.
        queueSync(true);
      } else if (frame.event === 'pusher:ping') {
        if (ws.readyState === WebSocket.OPEN) ws.send(JSON.stringify({ event: 'pusher:pong', data: {} }));
      } else if (frame.event === 'pusher:error' || frame.event === 'pusher:subscription_error' || frame.event === 'pusher_internal:subscription_error') {
        failSocket(ws);
      } else if (subscribed && frame.event === connectionConfig.event && frame.channel === connectionConfig.channel) {
        const data = parseData(frame.data);
        if (!validCounts(data)) return;
        wsEventRevision += 1;
        // Only the global sidebar badge changes immediately; clinic counts come from HTTP.
        lastCounts = { unread: data.unread, read: data.read };
        updateCounters(lastCounts);
        queueSync(true);
      }
    };
    ws.onclose = () => {
      if (socket !== ws) return;
      closeSocket();
      scheduleReconnect();
    };
    ws.onerror = () => failSocket(ws);
  }

  function queueSync(refreshList = false) {
    if (accessRevoked) return;
    syncRequested = true;
    listRequested ||= refreshList;
    if (pageSuspended || document.hidden || syncInFlight || syncTimer !== null) return;
    const delay = Math.max(0, lastSyncStart + syncMinGap - Date.now());
    syncTimer = setTimeout(() => { syncTimer = null; void synchronize(); }, delay);
  }

  async function synchronize() {
    if (accessRevoked || pageSuspended || document.hidden || syncInFlight || !syncRequested) return;
    syncRequested = false;
    const refreshList = listRequested;
    listRequested = false;
    syncInFlight = true;
    lastSyncStart = Date.now();
    const revision = wsEventRevision;
    try {
      const response = await fetch(clinicConfigUrl(), {
        credentials: 'same-origin', cache: 'no-store',
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      });
      if (accessRevoked || pageSuspended || denied(response)) return;
      if (!response.ok) throw new Error(`HTTP ${response.status}`);
      const payload = await response.json();
      if (accessRevoked || pageSuspended) return;
      if (!validConfig(payload)) throw new Error('Invalid realtime configuration');
      const pageUserId = document.body?.dataset.patientUserId;
      if (pageUserId && payload.channel !== `private-patient.notifications.${pageUserId}`) { revokeAccess(); return; }
      // If another login changed the account in this tab, never switch its old DOM
      // to the new account's channel; require a fresh page.
      if (config && config.channel !== payload.channel) { revokeAccess(); return; }
      const changedConnection = config && ['enabled', 'key', 'host', 'port', 'secure', 'authUrl', 'csrf'].some((key) => config[key] !== payload[key]);
      if (changedConnection) closeSocket();
      config = payload;
      if (!config.enabled) closeSocket();
      if (revision === wsEventRevision) {
        const counts = { ...payload.counts, selectedCounts: payload.selectedCounts };
        const changed = !lastCounts || ['unread', 'read'].some((key) => lastCounts[key] !== counts[key]
          || lastCounts.selectedCounts?.[key] !== counts.selectedCounts?.[key]);
        lastCounts = counts;
        updateCounters(counts);
        if (refreshList || changed || !subscribed) await refreshVisibleNotifications(revision);
      } else queueSync(true);
      if (!accessRevoked) connect();
    } catch (error) {
      console.debug('[NORHNAIM notifications] Synchronization postponed:', error.message);
      if (!socket && (!config || config.enabled)) scheduleReconnect();
    } finally {
      syncInFlight = false;
      if (syncRequested) queueSync();
    }
  }

  function start() {
    queueSync(true);
    pollTimer = setInterval(() => {
      if (!document.hidden) queueSync(!subscribed);
    }, syncInterval);
  }

  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) queueSync(true);
  });
  window.addEventListener('online', () => queueSync(true));
  window.addEventListener('pagehide', () => {
    pageSuspended = true;
    clearTimeout(syncTimer);
    syncTimer = null;
    clearTimeout(reconnectTimer);
    reconnectTimer = null;
    closeSocket();
  });
  window.addEventListener('pageshow', (event) => {
    if (event.persisted) { pageSuspended = false; queueSync(true); }
  });

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true });
  else start();
})();
