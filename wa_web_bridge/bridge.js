'use strict';

const path = require('path');
const fs = require('fs');
const https = require('https');
const qrcode = require('qrcode-terminal');
const { Client, LocalAuth, MessageMedia } = require('whatsapp-web.js');

const POS_BOT_HOST = process.env.POS_BOT_HOST || '';
const API_BASE = process.env.POS_BOT_API_BASE || (POS_BOT_HOST ? `https://${POS_BOT_HOST}` : 'http://127.0.0.1');
const LOOPBACK_API_BASE = process.env.POS_BOT_LOOPBACK_API_BASE || 'http://127.0.0.1';
const API_PATH = process.env.POS_BOT_API_PATH || '/pos_bot_api.php?action=web_incoming';
const API_JOBS_PATH = process.env.POS_BOT_JOBS_PATH || '/pos_bot_api.php?action=bridge_scan_jobs';
const API_STATE_PATH = process.env.POS_BOT_STATE_PATH || '/pos_bot_api.php?action=bridge_autoreply_state';
const API_URL = process.env.POS_BOT_API_URL || `${API_BASE}${API_PATH}`;
const API_JOBS_URL = process.env.POS_BOT_JOBS_URL || (() => {
  if (process.env.POS_BOT_API_URL) {
    try {
      const derived = new URL(process.env.POS_BOT_API_URL);
      derived.pathname = '/pos_bot_api.php';
      derived.search = 'action=bridge_scan_jobs';
      return derived.toString();
    } catch (_) {}
  }
  return `${API_BASE}${API_JOBS_PATH}`;
})();
const API_STATE_URL = process.env.POS_BOT_STATE_URL || (() => {
  if (process.env.POS_BOT_API_URL) {
    try {
      const derived = new URL(process.env.POS_BOT_API_URL);
      derived.pathname = '/pos_bot_api.php';
      derived.search = 'action=bridge_autoreply_state';
      return derived.toString();
    } catch (_) {}
  }
  return `${API_BASE}${API_STATE_PATH}`;
})();
const API_ORIGIN = (() => {
  const publicOrigin = String(process.env.POS_BOT_PUBLIC_ORIGIN || '').trim();
  if (publicOrigin) return publicOrigin.replace(/\/+$/, '');
  if (POS_BOT_HOST) return `https://${POS_BOT_HOST}`;
  try { return new URL(API_URL).origin; } catch (_) { return ''; }
})();
const VERIFY_TOKEN = process.env.POS_BOT_VERIFY_TOKEN || 'palweb_bot_verify';
const INIT_WATCHDOG_MS = Math.max(30000, Math.min(300000, Number(process.env.WA_INIT_WATCHDOG_MS || 120000)));
const SESSION_NAME = String(process.env.WA_SESSION_NAME || 'palweb-pos-bot')
  .replace(/[^a-zA-Z0-9_-]+/g, '-')
  .replace(/-+/g, '-')
  .replace(/^-|-$/g, '') || 'palweb-pos-bot';
const AUTH_PATH = process.env.WA_AUTH_PATH || path.join(__dirname, '.wwebjs_auth');
const STATUS_FILE = process.env.WA_STATUS_FILE || path.join(__dirname, 'status.json');
const RUNTIME_DIR = process.env.WA_RUNTIME_DIR || path.join(__dirname, 'runtime');
const LOG_FILE = process.env.WA_LOG_FILE || path.join(RUNTIME_DIR, 'bridge.log');
const CHATS_FILE = process.env.WA_CHATS_FILE || path.join(RUNTIME_DIR, 'palweb_wa_chats.json');
const PROMO_QUEUE_FILE = process.env.WA_PROMO_QUEUE_FILE || path.join(RUNTIME_DIR, 'palweb_wa_promo_queue.json');
const OUTBOX_QUEUE_FILE = process.env.WA_OUTBOX_QUEUE_FILE || path.join(RUNTIME_DIR, 'palweb_wa_outbox_queue.json');
const CONTROL_FILE = process.env.WA_CONTROL_FILE || path.join(RUNTIME_DIR, 'palweb_wa_bridge_control.json');
const PROMO_TIMEZONE = process.env.WA_PROMO_TIMEZONE || 'America/Havana';
const PROMO_SCHEDULE_GRACE_MINUTES = Math.max(1, Math.min(240, Number(process.env.WA_PROMO_SCHEDULE_GRACE_MINUTES || 90)));
const LOCAL_PRODUCT_IMAGE_DIRS = [
  path.join(__dirname, '..', 'assets', 'product_images'),
  path.join(__dirname, 'assets', 'product_images')
];

try {
  fs.mkdirSync(RUNTIME_DIR, { recursive: true });
} catch (err) {
  console.error('[bridge] No se pudo crear runtime dir:', err.message);
}

function appendBridgeLog(level, args) {
  try {
    const line = [
      new Date().toISOString(),
      `[${level}]`,
      args.map((v) => {
        if (v instanceof Error) {
          return v.stack || v.message || String(v);
        }
        if (typeof v === 'string') return v;
        try { return JSON.stringify(v); } catch (_) { return String(v); }
      }).join(' ')
    ].join(' ') + '\n';
    fs.appendFileSync(LOG_FILE, line);
  } catch (_) {}
}

const origConsoleLog = console.log.bind(console);
const origConsoleError = console.error.bind(console);
console.log = (...args) => {
  appendBridgeLog('INFO', args);
  origConsoleLog(...args);
};
console.error = (...args) => {
  appendBridgeLog('ERROR', args);
  origConsoleError(...args);
};

const client = new Client({
  authStrategy: new LocalAuth({ clientId: SESSION_NAME, dataPath: AUTH_PATH }),
  puppeteer: {
    headless: true,
    protocolTimeout: 180000,
    args: [
      '--no-sandbox',
      '--disable-setuid-sandbox',
      '--disable-dev-shm-usage',
      '--disable-crashpad',
      '--no-first-run',
      '--no-zygote',
      '--disable-gpu'
    ]
  },
  takeoverOnConflict: true,
  takeoverTimeoutMs: 0,
  webVersionCache: {
    type: 'none'
  }
});
let bgLoopsStarted = false;
let initRetryTimer = null;
let initWatchdogTimer = null;
let currentBridgeState = 'starting';
let currentStateMeta = {};
let bridgeStatusHeartbeatTimer = null;
const processedMessageIds = new Map();
let controlCommandBusy = false;
let autoreplyStateCache = { expiresAt: 0, data: null };
let promoTickRunning = false;
let chatsRefreshRunning = false;
let lastBrowserLockRecoveryAt = 0;
let runtimeLoopsStarted = false;

function normalizeWaUserId(rawFrom) {
  const base = String(rawFrom || '').split('@')[0] || '';
  const digits = base.replace(/\D+/g, '');
  if (digits) return digits;
  return base.replace(/[^a-zA-Z0-9._-]/g, '').slice(0, 40);
}

function normalizeTargetId(raw) {
  const value = String(raw || '').trim();
  if (!value) return '';
  if (value.endsWith('@lid')) return value;
  if (value.includes('@')) return value;
  const digits = value.replace(/\D+/g, '');
  if (digits) return `${digits}@c.us`;
  return value;
}

function resolveKnownChatId(raw) {
  const value = String(raw || '').trim();
  if (!value || value.includes('@')) return normalizeTargetId(value);
  const digits = value.replace(/\D+/g, '');
  if (!digits) return normalizeTargetId(value);
  const cache = readJsonFile(CHATS_FILE, { rows: [] });
  const rows = Array.isArray(cache.rows) ? cache.rows : [];
  for (const row of rows) {
    const id = String(row?.id || '').trim();
    if (id === `${digits}@lid`) return id;
  }
  for (const row of rows) {
    const id = String(row?.id || '').trim();
    if (id === `${digits}@c.us`) return id;
  }
  return normalizeTargetId(digits);
}

function isUsefulContactName(raw) {
  const name = String(raw || '').trim();
  if (!name) return false;
  const lowered = name.toLowerCase();
  if (lowered === 'unknown' || lowered === 'cliente') return false;
  if (/^\+?\d[\d\s()-]{5,}$/.test(name)) return false;
  return /[a-záéíóúñ]/i.test(name);
}

async function resolveIncomingContactName(message) {
  try {
    const contact = await message.getContact();
    const candidates = [
      contact?.name,
      contact?.shortName,
      contact?.pushname,
      contact?.verifiedName,
      contact?.formattedName
    ];
    for (const candidate of candidates) {
      if (isUsefulContactName(candidate)) return String(candidate).trim();
    }
  } catch (_) {}

  const fallbackCandidates = [
    message?._data?.notifyName,
    message?._data?.pushname
  ];
  for (const candidate of fallbackCandidates) {
    if (isUsefulContactName(candidate)) return String(candidate).trim();
  }
  return 'Cliente';
}

function writeStatus(state, extra = {}) {
  const payload = {
    state,
    promo_timezone: PROMO_TIMEZONE,
    updated_at: new Date().toISOString(),
    ...extra
  };
  try {
    fs.writeFileSync(STATUS_FILE, JSON.stringify(payload, null, 2));
  } catch (err) {
    console.error('[bridge] No se pudo escribir status:', err.message);
  }
}

function setBridgeState(state, extra = {}) {
  currentBridgeState = state;
  currentStateMeta = { ...currentStateMeta, ...extra };
  writeStatus(state, currentStateMeta);
}

function ensureBridgeStatusHeartbeat() {
  if (bridgeStatusHeartbeatTimer) return;
  bridgeStatusHeartbeatTimer = setInterval(() => {
    try {
      writeStatus(currentBridgeState, {
        ...currentStateMeta,
        heartbeat_at: new Date().toISOString()
      });
    } catch (_) {}
  }, 15000);
}

function getClientIdentity() {
  try {
    const info = client.info || {};
    const wid = String(info?.wid?._serialized || info?.wid?.user || info?.me?._serialized || info?.me?.user || '').trim();
    const phone = wid.split('@')[0] || '';
    const pushname = String(info?.pushname || info?.wid?.name || info?.me?.name || '').trim();
    const platform = String(info?.platform || '').trim();
    return {
      owner_phone: phone,
      owner_jid: wid,
      owner_name: pushname,
      owner_platform: platform
    };
  } catch (_) {
    return {
      owner_phone: '',
      owner_jid: '',
      owner_name: '',
      owner_platform: ''
    };
  }
}

function readJsonFile(file, fallback) {
  try {
    if (!fs.existsSync(file)) return fallback;
    const raw = fs.readFileSync(file, 'utf8');
    if (!raw.trim()) return fallback;
    const parsed = JSON.parse(raw);
    return parsed && typeof parsed === 'object' ? parsed : fallback;
  } catch (_) {
    return fallback;
  }
}

function writeJsonFile(file, data) {
  try {
    const tmp = `${file}.tmp`;
    fs.writeFileSync(tmp, JSON.stringify(data, null, 2), 'utf8');
    fs.renameSync(tmp, file);
    return true;
  } catch (err) {
    console.error('[bridge] Error escribiendo JSON:', file, err.message);
    return false;
  }
}

function getAuthSessionPaths() {
  const sessionDir = path.join(AUTH_PATH, `session-${SESSION_NAME}`);
  return [
    sessionDir,
    path.join(sessionDir, 'Default')
  ];
}

function clearChromeSingletonLocks() {
  const removed = [];
  const lockNames = ['SingletonLock', 'SingletonCookie', 'SingletonSocket'];
  for (const dir of getAuthSessionPaths()) {
    for (const lockName of lockNames) {
      const file = path.join(dir, lockName);
      try {
        if (fs.existsSync(file)) {
          fs.rmSync(file, { force: true });
          removed.push(file);
        }
      } catch (err) {
        console.error('[bridge] No se pudo limpiar lock de Chromium:', file, err.message);
      }
    }
  }
  return removed;
}

function shouldRecoverBrowserLock(message) {
  const text = String(message || '').toLowerCase();
  return text.includes('browser is already running');
}

function scheduleInitRetry(delayMs) {
  if (initRetryTimer) return;
  initRetryTimer = setTimeout(() => {
    initRetryTimer = null;
    safeInit();
  }, delayMs);
}

function clearInitWatchdog() {
  if (!initWatchdogTimer) return;
  clearTimeout(initWatchdogTimer);
  initWatchdogTimer = null;
}

function armInitWatchdog() {
  clearInitWatchdog();
  initWatchdogTimer = setTimeout(async () => {
    initWatchdogTimer = null;
    if (!['starting', 'disconnected'].includes(String(currentBridgeState || ''))) return;
    const msg = `init_timeout_${Math.round(INIT_WATCHDOG_MS / 1000)}s`;
    setBridgeState('disconnected', { reason: msg, qr: '', session_ok: false });
    console.error('[bridge] Inicializacion de WhatsApp Web sin respuesta:', msg);
    try {
      await client.destroy();
    } catch (err) {
      console.warn('[bridge] destroy init watchdog:', err.message || err);
    }
    scheduleInitRetry(3000);
  }, INIT_WATCHDOG_MS);
}

async function tryRecoverBrowserLock(message) {
  if (!shouldRecoverBrowserLock(message)) return false;
  const now = Date.now();
  if ((now - lastBrowserLockRecoveryAt) < 60000) {
    return false;
  }
  lastBrowserLockRecoveryAt = now;
  try {
    await client.destroy();
  } catch (_) {}
  const removed = clearChromeSingletonLocks();
  setBridgeState('starting', {
    reason: 'browser_lock_recovery',
    message: String(message || ''),
    recovered_lock_files: removed,
    qr: '',
    session_ok: false
  });
  console.error('[bridge] Recuperando sesion bloqueada de Chromium. Locks limpiados:', removed);
  scheduleInitRetry(3000);
  return true;
}

async function apiFetch(url, options = {}) {
  const headers = { ...(options.headers || {}) };
  if (POS_BOT_HOST && !headers.Host) headers.Host = POS_BOT_HOST;
  if (POS_BOT_HOST && !headers['X-Forwarded-Host']) headers['X-Forwarded-Host'] = POS_BOT_HOST;
  if (POS_BOT_HOST && !headers['X-Forwarded-Proto']) headers['X-Forwarded-Proto'] = 'https';
  const attempts = [];
  if (POS_BOT_HOST) {
    try {
      const parsed = new URL(url);
      if (parsed.protocol === 'https:' && parsed.hostname === POS_BOT_HOST) {
        attempts.push({ mode: 'local_https', url });
      }
    } catch (_) {}
  }
  attempts.push({ mode: 'fetch', url });
  let lastErr = null;
  for (let i = 0; i < attempts.length; i += 1) {
    const attempt = attempts[i];
    try {
      if (attempt.mode === 'fetch') {
        return await fetch(attempt.url, { ...options, headers });
      }
      return await new Promise((resolve, reject) => {
        const req = https.request(attempt.url, {
          method: options.method || 'GET',
          headers,
          servername: POS_BOT_HOST,
          lookup: (_hostname, _options, callback) => callback(null, '127.0.0.1', 4),
          timeout: 15000
        }, (res) => {
          const chunks = [];
          res.on('data', (chunk) => chunks.push(chunk));
          res.on('end', () => {
            const body = Buffer.concat(chunks);
            resolve({
              ok: (res.statusCode || 0) >= 200 && (res.statusCode || 0) < 300,
              status: res.statusCode || 0,
              headers: {
                get(name) {
                  const value = res.headers[String(name).toLowerCase()];
                  return Array.isArray(value) ? value.join(', ') : (value || null);
                }
              },
              async json() {
                return JSON.parse(body.toString('utf8') || 'null');
              },
              async text() {
                return body.toString('utf8');
              }
            });
          });
        });
        req.on('timeout', () => req.destroy(new Error('Tiempo de espera agotado para API local')));
        req.on('error', reject);
        if (options.body) req.write(options.body);
        req.end();
      });
    } catch (err) {
      lastErr = err;
      const cause = err && typeof err === 'object' && err.cause
        ? ` cause=${err.cause.code || err.cause.message || String(err.cause)}`
        : '';
      if (i < attempts.length - 1) {
        console.error(`[bridge] fetch intento ${i + 1}/${attempts.length} falló (${attempt.mode}) ${attempt.url}:`, `${err.message || err}${cause}`);
      }
    }
  }
  throw lastErr || new Error(`fetch failed for ${url}`);
}

async function getAutoreplyState() {
  const now = Date.now();
  if (autoreplyStateCache.data && autoreplyStateCache.expiresAt > now) {
    return autoreplyStateCache.data;
  }
  const res = await apiFetch(API_STATE_URL, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ verify_token: VERIFY_TOKEN })
  });
  const data = await res.json();
  const state = data && typeof data === 'object' ? (data.state || null) : null;
  autoreplyStateCache = {
    expiresAt: now + 30000,
    data: state
  };
  return state;
}

function removePathIfExists(targetPath) {
  try {
    if (!fs.existsSync(targetPath)) return;
    fs.rmSync(targetPath, { recursive: true, force: true });
  } catch (err) {
    console.error('[bridge] No se pudo borrar:', targetPath, err.message);
  }
}

async function processControlFileTick() {
  if (controlCommandBusy) return;
  if (!fs.existsSync(CONTROL_FILE)) return;
  controlCommandBusy = true;
  try {
    const raw = fs.readFileSync(CONTROL_FILE, 'utf8');
    if (!raw.trim()) {
      fs.unlinkSync(CONTROL_FILE);
      return;
    }
    const command = JSON.parse(raw);
    const action = String(command?.action || '').trim();
    fs.unlinkSync(CONTROL_FILE);
    if (!action) return;
    if (action === 'diagnose_group') {
      const groupId = String(command.target_id || '');
      const internal = await client.pupPage.evaluate(async (id) => {
        const wid = window.require('WAWebWidFactory').createWid(id);
        await window.require('WAWebGroupQueryJob').queryAndUpdateGroupMetadataById({ id: wid });
        const raw = await window.WWebJS.getChat(id, { getAsModel: false });
        return { internal_admin: typeof raw?.iAmAdmin === 'function' ? raw.iAmAdmin() : null, internal_read_only: raw?.isReadOnly ?? null };
      }, groupId);
      const chat = await client.getChatById(groupId);
      const meta = chat?.groupMetadata || {};
      const me = client.info?.wid?._serialized || '';
      const member = Array.isArray(meta.participants) ? meta.participants.find((p) => p.id?._serialized === me) : null;
      console.log('[bridge] Diagnóstico de grupo:', JSON.stringify({ found: !!chat, is_group: !!chat?.isGroup, read_only: chat?.isReadOnly ?? null, admins_only: meta.announce ?? null, member_found: !!member, member_admin: member ? !!(member.isAdmin || member.isSuperAdmin) : null, member_fields: member ? Object.keys(member) : [], ...internal }));
      return;
    }
    if (action === 'restart') {
      setBridgeState('starting', { control_action: 'restart', session_ok: false, qr: '' });
      try { await client.destroy(); } catch (err) { console.warn('[bridge] destroy restart:', err.message); }
      setTimeout(() => { safeInit().catch(() => {}); }, 1200);
      return;
    }
    if (action === 'reset_session') {
      setBridgeState('starting', { control_action: 'reset_session', session_ok: false, qr: '' });
      try { await client.logout(); } catch (err) { console.warn('[bridge] logout reset_session:', err.message); }
      try { await client.destroy(); } catch (err) { console.warn('[bridge] destroy reset_session:', err.message); }
      removePathIfExists(path.join(AUTH_PATH, `session-${SESSION_NAME}`));
      // La caché web está desactivada; no borrar la carpeta antigua compartida.
      removePathIfExists(STATUS_FILE);
      setTimeout(() => { safeInit().catch(() => {}); }, 1500);
    }
  } catch (err) {
    console.error('[bridge] Error procesando control file:', err.message);
  } finally {
    controlCommandBusy = false;
  }
}

function ensureRuntimeLoopsStarted() {
  if (runtimeLoopsStarted) return;
  runtimeLoopsStarted = true;
  setInterval(() => { processControlFileTick().catch(() => {}); }, 1500);
}

async function refreshChatsCache() {
  if (chatsRefreshRunning) return;
  chatsRefreshRunning = true;
  try {
    // Evitar descargar el historial y consultar en paralelo los metadatos de cada grupo.
    const rows = await client.pupPage.evaluate(() => {
      return window.require('WAWebCollections').Chat.getModelsArray().map(chat => {
        const id = chat.id?._serialized || chat.id?.$1 || '';
        const group = id.endsWith('@g.us');
        let admin = null;
        if (group && chat.groupMetadata && typeof chat.iAmAdmin === 'function') {
          try { admin = chat.iAmAdmin(); } catch (_) {}
        }
        return {
          id, name: String(chat.name || chat.formattedTitle || chat.id?.user || id),
          is_group: group, is_contact: !group, is_admin: admin,
          admins_only: chat.groupMetadata?.announce ?? null
        };
      }).filter(row => row.id);
    });
    writeJsonFile(CHATS_FILE, { updated_at: new Date().toISOString(), rows });
  } catch (err) {
    console.error('[bridge] No se pudo refrescar chats:', err.message);
  } finally {
    chatsRefreshRunning = false;
  }
}

function randomInt(min, max) {
  const a = Math.max(0, Number(min || 0));
  const b = Math.max(a, Number(max || a));
  return Math.floor(Math.random() * (b - a + 1)) + a;
}

function localDateInfo(date = new Date()) {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: PROMO_TIMEZONE,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    weekday: 'short',
    hour: '2-digit',
    minute: '2-digit',
    hour12: false,
    hourCycle: 'h23'
  }).formatToParts(date);

  const map = {};
  for (const p of parts) {
    if (p && p.type && p.type !== 'literal') map[p.type] = p.value;
  }

  const weekdayMap = { Sun: 0, Mon: 1, Tue: 2, Wed: 3, Thu: 4, Fri: 5, Sat: 6 };
  const weekday = String(map.weekday || 'Sun').slice(0, 3);
  const day = weekdayMap[weekday] ?? 0;
  const y = String(map.year || '');
  const m = String(map.month || '').padStart(2, '0');
  const d = String(map.day || '').padStart(2, '0');
  const hhRaw = String(map.hour || '').padStart(2, '0');
  const hh = hhRaw === '24' ? '00' : hhRaw;
  const mm = String(map.minute || '').padStart(2, '0');
  const minutesOfDay = (Number(hh) * 60) + Number(mm);
  const dateKey = `${y}-${m}-${d}`;

  return { day, hm: `${hh}:${mm}`, key: `${dateKey}_${hh}:${mm}`, dateKey, minutesOfDay };
}

function parseScheduleMinutes(hm) {
  const raw = String(hm || '').trim();
  const match = raw.match(/^(\d{2}):(\d{2})$/);
  if (!match) return null;
  const hour = Number(match[1]);
  const minute = Number(match[2]);
  if (!Number.isInteger(hour) || !Number.isInteger(minute) || hour < 0 || hour > 23 || minute < 0 || minute > 59) return null;
  return (hour * 60) + minute;
}

function scheduledCampaignDue(job, nowInfo) {
  const days = Array.isArray(job.schedule_days) ? job.schedule_days.map((x) => Number(x)) : [];
  if (!days.includes(nowInfo.day)) return { due: false, reason: 'day' };

  const scheduleTime = String(job.schedule_time || '').trim();
  const scheduleMinutes = parseScheduleMinutes(scheduleTime);
  if (scheduleMinutes === null) return { due: false, reason: 'bad_time' };

  const elapsedMinutes = Number(nowInfo.minutesOfDay) - scheduleMinutes;
  if (elapsedMinutes < 0) return { due: false, reason: 'early' };
  if (elapsedMinutes > PROMO_SCHEDULE_GRACE_MINUTES) return { due: false, reason: 'expired' };

  return {
    due: true,
    key: `${nowInfo.dateKey}_${scheduleTime}`,
    lateMinutes: elapsedMinutes
  };
}

function normalizeProductImageUrl(rawUrl, productId = '') {
  let mediaUrl = String(rawUrl || '').trim();
  if (mediaUrl === '') return '';
  mediaUrl = mediaUrl.replace('image.php?id=', 'image.php?code=');
  if (/image\.php(?:\?|$)/i.test(mediaUrl) && !/[?&]code=/i.test(mediaUrl) && productId) {
    const sep = mediaUrl.includes('?') ? '&' : '?';
    mediaUrl = `${mediaUrl}${sep}code=${encodeURIComponent(String(productId))}`;
  }
  if (/image\.php(?:\?|$)/i.test(mediaUrl) && !/[?&]fmt=/i.test(mediaUrl)) {
    const sep = mediaUrl.includes('?') ? '&' : '?';
    mediaUrl = `${mediaUrl}${sep}fmt=jpg`;
  }
  if (!/^https?:\/\//i.test(mediaUrl) && API_ORIGIN) {
    mediaUrl = mediaUrl.startsWith('/') ? `${API_ORIGIN}${mediaUrl}` : `${API_ORIGIN}/${mediaUrl}`;
  }
  return mediaUrl;
}

function extractProductCodeFromImageUrl(rawUrl) {
  const mediaUrl = String(rawUrl || '').trim();
  if (!mediaUrl) return '';
  try {
    const parsed = new URL(normalizeProductImageUrl(mediaUrl, ''), API_ORIGIN || 'http://127.0.0.1');
    if (!/image\.php$/i.test(parsed.pathname)) return '';
    return String(parsed.searchParams.get('code') || '').trim();
  } catch (_) {
    return '';
  }
}

function resolveLocalProductImage(productId = '') {
  const sku = String(productId || '').trim();
  if (!sku) return null;
  const exts = [
    ['.jpg', 'image/jpeg'],
    ['.jpeg', 'image/jpeg'],
    ['.webp', 'image/webp'],
    ['.avif', 'image/avif'],
    ['.gif', 'image/gif'],
    ['.png', 'image/png']
  ];
  for (const baseDir of LOCAL_PRODUCT_IMAGE_DIRS) {
    for (const [ext, mime] of exts) {
      const filePath = path.join(baseDir, `${sku}${ext}`);
      if (fs.existsSync(filePath)) {
        return { filePath, mime, ext: ext.slice(1) };
      }
    }
  }
  return null;
}

async function sendPromoMessage(targetId, content, options) {
  try {
    const message = await client.sendMessage(targetId, content, { ...options, waitUntilMsgSent: true });
    if (!message || !message.id || !message.id._serialized || Number(message.ack) < 0) {
      throw new Error('WhatsApp no confirmó la creación del mensaje; verifica el grupo y sus permisos');
    }
    if (!(Number(message.ack) >= 1)) {
      await new Promise((resolve, reject) => {
        let finished = false;
        const finish = (err) => {
          if (finished) return;
          finished = true;
          clearTimeout(timer);
          client.off('message_ack', onAck);
          if (err) reject(err); else resolve();
        };
        const onAck = (updated, ack) => {
          if (updated?.id?._serialized !== message.id._serialized) return;
          if (Number(ack) >= 1) finish();
          else if (Number(ack) < 0) finish(new Error('WhatsApp rechazó el mensaje'));
        };
        const timer = setTimeout(() => finish(new Error('WhatsApp no confirmó la recepción del mensaje; comprueba el grupo antes de reenviar')), 30000);
        client.on('message_ack', onAck);
        client.getMessageById(message.id._serialized).then((updated) => {
          if (updated) onAck(updated, updated.ack);
        }).catch(() => {});
      });
    }
    return message;
  } catch (err) {
    const failure = new Error(String(err?.message || err || 'Error al enviar el mensaje'));
    failure.promoSendFailed = true;
    throw failure;
  }
}

async function sendMediaUrl(targetId, rawUrl, caption = '', fileBase = 'banner') {
  const mediaUrl = normalizeProductImageUrl(rawUrl, '');
  if (!mediaUrl) {
    if (caption) {
      await sendPromoMessage(targetId, caption);
      return 1;
    }
    return 0;
  }
  const productCode = extractProductCodeFromImageUrl(mediaUrl);
  if (productCode) {
    const localImage = resolveLocalProductImage(productCode);
    if (localImage) {
      try {
        const bytes = fs.readFileSync(localImage.filePath);
        const b64 = Buffer.from(bytes).toString('base64');
        if (!b64) throw new Error('imagen local vacía');
        const fileName = `${productCode.replace(/[^a-zA-Z0-9._-]/g, '_')}.${localImage.ext || 'jpg'}`;
        const media = new MessageMedia(localImage.mime, b64, fileName);
        if (caption) {
          await sendPromoMessage(targetId, media, { caption });
        } else {
          await sendPromoMessage(targetId, media);
        }
        return 1;
      } catch (err) {
        if (err.promoSendFailed) throw err;
        console.error('[bridge] No se pudo enviar imagen local detectada por URL:', productCode, localImage.filePath, err.message || err);
      }
    }
  }
  try {
    const res = await fetch(mediaUrl, {
      method: 'GET',
      redirect: 'follow',
      headers: { 'User-Agent': 'Mozilla/5.0 (PalWebBot/1.0)' }
    });
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    const contentType = String(res.headers.get('content-type') || '').split(';')[0].trim();
    if (!contentType.startsWith('image/')) throw new Error(`MIME inválido: ${contentType}`);
    if (contentType === 'image/svg+xml') throw new Error('MIME no compatible para WhatsApp: image/svg+xml');
    const bytes = await res.arrayBuffer();
    const b64 = Buffer.from(bytes).toString('base64');
    if (!b64) throw new Error('imagen vacía');
    const ext = contentType.split('/')[1] || 'jpg';
    const fileName = `${String(fileBase || 'banner').replace(/[^a-zA-Z0-9._-]/g, '_')}.${ext}`;
    const media = new MessageMedia(contentType, b64, fileName);
    if (caption) {
      await sendPromoMessage(targetId, media, { caption });
    } else {
      await sendPromoMessage(targetId, media);
    }
    return 1;
  } catch (err) {
    if (err.promoSendFailed) throw err;
    const fallback = [caption, mediaUrl].filter(Boolean).join('\n');
    await sendPromoMessage(targetId, fallback);
    return 1;
  }
}

async function sendButtonsMessage(targetId, body, buttons, title = '', footer = '') {
  const labelButtons = Array.isArray(buttons) ? buttons.map((b) => String(b || '').trim()).filter(Boolean).slice(0, 3) : [];
  const textBody = String(body || '').trim();
  if (!labelButtons.length) {
    if (textBody) {
      await client.sendMessage(targetId, textBody);
      return 1;
    }
    return 0;
  }
  const lines = [];
  if (title) lines.push(String(title).trim());
  lines.push(textBody || 'Opciones rápidas:');
  lines.push(...labelButtons.map((txt, idx) => `${idx + 1}. ${txt}`));
  if (footer) lines.push(String(footer).trim());
  await client.sendMessage(targetId, lines.filter(Boolean).join('\n'));
  return 1;
}

async function sendProductCards(targetId, text, products, outroText, bannerImages) {
  let sentCount = 0;
  const intro = String(text || '').trim();
  const banners = Array.isArray(bannerImages) ? bannerImages.slice(0, 3) : [];
  if (banners.length) {
    for (let i = 0; i < banners.length; i += 1) {
      const b = banners[i] || {};
      const caption = i === 0 ? intro : '';
      sentCount += await sendMediaUrl(targetId, String(b.url || b).trim(), caption, String(b.name || `banner_${i + 1}`));
    }
  } else if (intro) {
    await sendPromoMessage(targetId, intro);
    sentCount += 1;
  }

  for (const p of (products || [])) {
    const name = String(p?.name || p?.id || 'Producto');
    const sku = String(p?.id || '').trim();
    const price = Number(p?.price || 0);
    const caption = `${name}\nPrecio: $${price.toFixed(2)}`;
    const imageUrl = String(p?.image || '').trim();
    const localImage = resolveLocalProductImage(sku);
    if (localImage) {
      try {
        const bytes = fs.readFileSync(localImage.filePath);
        const b64 = Buffer.from(bytes).toString('base64');
        if (!b64) throw new Error('imagen local vacía');
        const fileName = `${(sku || 'producto').replace(/[^a-zA-Z0-9._-]/g, '_')}.${localImage.ext || 'jpg'}`;
        const media = new MessageMedia(localImage.mime, b64, fileName);
        await sendPromoMessage(targetId, media, { caption });
        sentCount += 1;
        continue;
      } catch (err) {
        if (err.promoSendFailed) throw err;
        console.error('[bridge] No se pudo enviar imagen local de producto:', sku || name, localImage.filePath, err.message || err);
      }
    }
    if (imageUrl) {
      sentCount += await sendMediaUrl(targetId, imageUrl, caption, sku || name || 'producto');
      continue;
    }
    await sendPromoMessage(targetId, caption);
    sentCount += 1;
  }
  const outro = String(outroText || '').trim();
  if (outro) {
    await sendPromoMessage(targetId, outro);
    sentCount += 1;
  }
  return sentCount;
}

function promoJobEnsureMeta(job) {
  if (!job || typeof job !== 'object') return;
  if (!Array.isArray(job.log)) job.log = [];
  if (typeof job.last_success_at !== 'string') job.last_success_at = '';
  if (typeof job.last_success_summary !== 'string') job.last_success_summary = '';
  if (typeof job.last_error_at !== 'string') job.last_error_at = '';
  if (typeof job.last_error !== 'string') job.last_error = '';
  if (typeof job.last_error_verbose !== 'string') job.last_error_verbose = '';
  if (typeof job.error !== 'string') job.error = '';
  if (typeof job.last_run_started_at !== 'string') job.last_run_started_at = '';
  if (typeof job.last_run_finished_at !== 'string') job.last_run_finished_at = '';
  if (typeof job.last_run_status !== 'string') job.last_run_status = '';
  if (typeof job.last_run_summary !== 'string') job.last_run_summary = '';
  if (typeof job.current_run_started_at !== 'string') job.current_run_started_at = '';
  if (!Number.isFinite(Number(job.current_run_success_count))) job.current_run_success_count = 0;
  if (!Number.isFinite(Number(job.current_run_error_count))) job.current_run_error_count = 0;
  if (!Number.isFinite(Number(job.total_success_runs))) job.total_success_runs = 0;
  if (!Number.isFinite(Number(job.total_failed_runs))) job.total_failed_runs = 0;
  if (typeof job.queue_note !== 'string') job.queue_note = '';
}

function promoFormatVerboseError(err) {
  if (!err) return 'Error desconocido';
  const parts = [];
  const name = String(err?.name || '').trim();
  const message = String(err?.message || err || '').trim();
  if (name) parts.push(`name: ${name}`);
  if (message) parts.push(`message: ${message}`);
  const cause = err?.cause ? String(err.cause?.message || err.cause).trim() : '';
  if (cause) parts.push(`cause: ${cause}`);
  const stack = String(err?.stack || '').trim();
  if (stack) parts.push(`stack:\n${stack}`);
  return parts.filter(Boolean).join('\n');
}

function promoBeginRun(job, nowIso) {
  promoJobEnsureMeta(job);
  if (!job.current_run_started_at) {
    job.current_run_started_at = nowIso;
    job.current_run_success_count = 0;
    job.current_run_error_count = 0;
    job.last_run_started_at = nowIso;
  }
}

function promoFinalizeRun(job, now, scheduled) {
  promoJobEnsureMeta(job);
  const nowIso = new Date(now * 1000).toISOString();
  const okCount = Number(job.current_run_success_count || 0);
  const failCount = Number(job.current_run_error_count || 0);
  const totalTargets = Array.isArray(job.targets) ? job.targets.length : 0;
  const summary = `${okCount} OK / ${failCount} fallo(s) / ${totalTargets} destino(s)`;
  job.last_run_finished_at = nowIso;
  job.last_run_status = failCount > 0 ? 'error' : 'success';
  job.last_run_summary = summary;
  if (failCount > 0) {
    job.total_failed_runs = Number(job.total_failed_runs || 0) + 1;
  } else {
    job.total_success_runs = Number(job.total_success_runs || 0) + 1;
    job.last_success_at = nowIso;
    job.last_success_summary = summary;
    job.last_success_verification = 'server_ack';
    job.error = '';
  }
  job.current_run_started_at = '';
  job.current_run_success_count = 0;
  job.current_run_error_count = 0;
  job.queue_note = '';

  if (scheduled) {
    job.status = 'scheduled';
    job.current_index = 0;
    job.next_run_at = now + 20;
  } else if (failCount > 0) {
    job.status = 'error';
    job.done_at = nowIso;
  } else {
    job.status = 'done';
    job.done_at = nowIso;
  }
}

function isWhatsAppReady() {
  return currentBridgeState === 'ready'
    && !!client.info
    && !!client.pupPage && !client.pupPage.isClosed()
    && !!client.pupBrowser && client.pupBrowser.isConnected();
}

async function processPromoQueueTick() {
  if (promoTickRunning || !isWhatsAppReady()) return;
  promoTickRunning = true;
  try {
    const queue = readJsonFile(PROMO_QUEUE_FILE, { jobs: [] });
    const jobs = Array.isArray(queue.jobs) ? queue.jobs : [];
    if (!jobs.length) return;

    let changed = false;
    const now = Math.floor(Date.now() / 1000);
    const nowIso = new Date(now * 1000).toISOString();
    const nowInfo = localDateInfo();

    jobs.forEach((job) => promoJobEnsureMeta(job));

    const activeCandidates = jobs.filter((job) => job && typeof job === 'object' && ['queued', 'running'].includes(String(job.status || '')));
    activeCandidates.sort((a, b) => Number(a.next_run_at || 0) - Number(b.next_run_at || 0));
    let activeJobId = activeCandidates[0] ? String(activeCandidates[0].id || '') : '';
    if (activeCandidates.length > 1) {
      for (let i = 1; i < activeCandidates.length; i += 1) {
        const extra = activeCandidates[i];
        extra.status = 'waiting';
        extra.queue_note = `En espera; campaña activa: ${activeCandidates[0]?.name || activeJobId || 'otra campaña'}`;
        extra.next_run_at = now + 20;
        changed = true;
      }
    }

    for (const job of jobs) {
      if (!job || typeof job !== 'object') continue;
      if (job.status === 'done' || job.status === 'error' || job.status === 'paused') continue;
      if ((job.next_run_at || 0) > now) continue;

      const scheduled = Number(job.schedule_enabled || 0) === 1;
      const isCycleStart = Number(job.current_index || 0) === 0;
      if (scheduled && isCycleStart && !['running', 'queued', 'waiting'].includes(String(job.status || ''))) {
        const dueInfo = scheduledCampaignDue(job, nowInfo);
        if (!dueInfo.due) {
          job.status = 'scheduled';
          job.next_run_at = now + 20;
          if (dueInfo.reason === 'expired' && job.last_missed_schedule_key !== `${nowInfo.dateKey}_${String(job.schedule_time || '').trim()}`) {
            job.last_missed_schedule_key = `${nowInfo.dateKey}_${String(job.schedule_time || '').trim()}`;
            job.queue_note = `Horario vencido; ventana de ${PROMO_SCHEDULE_GRACE_MINUTES} min superada`;
          }
          changed = true;
          continue;
        }
        if (String(job.last_schedule_key || '') === dueInfo.key) {
          job.status = 'scheduled';
          job.next_run_at = now + 20;
          changed = true;
          continue;
        }
        job.last_schedule_key = dueInfo.key;
        if (activeJobId && activeJobId !== String(job.id || '')) {
          job.status = 'waiting';
          job.queue_note = `Aplazada: ${activeCandidates[0]?.name || activeJobId} está en ejecución`;
          job.next_run_at = now + 20;
        } else {
          job.status = 'queued';
          job.queue_note = dueInfo.lateMinutes > 0 ? `Lista para ejecutar (${dueInfo.lateMinutes} min tarde)` : 'Lista para ejecutar';
          job.next_run_at = now;
          activeJobId = String(job.id || '');
        }
        changed = true;
      }

      const jobId = String(job.id || '');
      if (activeJobId && activeJobId !== jobId) {
        if (String(job.status || '') === 'waiting') {
          job.queue_note = `En espera; campaña activa: ${activeCandidates[0]?.name || activeJobId || 'otra campaña'}`;
          job.next_run_at = now + 20;
          changed = true;
        }
        continue;
      }

      const targets = Array.isArray(job.targets) ? job.targets : [];
      const products = Array.isArray(job.products) ? job.products : [];
      const idx = Number(job.current_index || 0);

      if (idx >= targets.length) {
        promoFinalizeRun(job, now, scheduled);
        changed = true;
        activeJobId = '';
        continue;
      }

      promoBeginRun(job, nowIso);

      const target = targets[idx] || {};
      const targetId = String(target.id || '').trim();
      const targetName = String(target.name || targetId).trim();
      if (!targetId) {
        job.log.push({ at: nowIso, target_id: '', target_name: '', ok: false, messages_sent: 0, error: 'target_id vacío', error_verbose: 'target_id vacío en el destino actual' });
        job.current_run_error_count = Number(job.current_run_error_count || 0) + 1;
        job.last_error_at = nowIso;
        job.last_error = 'target_id vacío';
        job.last_error_verbose = 'target_id vacío en el destino actual';
        job.error = 'target_id vacío';
        job.current_index = idx + 1;
        if (job.current_index >= targets.length) {
          promoFinalizeRun(job, now, scheduled);
          activeJobId = '';
        } else {
          job.status = 'running';
          job.queue_note = `Continuando ${job.current_index}/${targets.length}`;
          job.next_run_at = now + randomInt(job.min_seconds || 60, job.max_seconds || 120);
        }
        changed = true;
        break;
      }

      try {
        if (targetId.endsWith('@g.us')) {
          const restricted = await client.pupPage.evaluate(async id => {
            const current = await window.WWebJS.getChat(id, { getAsModel: false });
            if (!current?.groupMetadata?.announce || current.iAmAdmin?.() !== false) return false;
            const wid = window.require('WAWebWidFactory').createWid(id);
            await window.require('WAWebGroupQueryJob').queryAndUpdateGroupMetadataById({ id: wid });
            const chat = await window.WWebJS.getChat(id, { getAsModel: false });
            return chat?.groupMetadata?.announce === true && chat.iAmAdmin?.() === false;
          }, targetId);
          if (restricted) throw new Error('Solo administradores pueden publicar en ' + targetName + ' (' + targetId + '). La cuenta vinculada figura como participante. Revisa el destino.');
        }
        const sentCount = await sendProductCards(targetId, job.text || '', products, job.outro_text || '', job.banner_images || []);
        job.log.push({
          at: nowIso,
          target_id: targetId,
          target_name: targetName,
          ok: true,
          verification: 'server_ack',
          messages_sent: sentCount,
          error: '',
          error_verbose: ''
        });
        job.current_run_success_count = Number(job.current_run_success_count || 0) + 1;
        job.current_index = idx + 1;
        if (job.current_index >= targets.length) {
          promoFinalizeRun(job, now, scheduled);
          activeJobId = '';
        } else {
          job.status = 'running';
          job.queue_note = `Continuando ${job.current_index}/${targets.length}`;
          job.next_run_at = now + randomInt(job.min_seconds || 60, job.max_seconds || 120);
        }
        changed = true;
      } catch (err) {
        const shortError = String(err?.message || err || 'error').trim();
        const verboseError = promoFormatVerboseError(err);
        job.log.push({
          at: nowIso,
          target_id: targetId,
          target_name: targetName,
          ok: false,
          messages_sent: 0,
          error: shortError,
          error_verbose: verboseError
        });
        job.current_run_error_count = Number(job.current_run_error_count || 0) + 1;
        job.last_error_at = nowIso;
        job.last_error = shortError;
        job.last_error_verbose = verboseError;
        job.error = shortError;
        job.current_index = idx + 1;
        if (job.current_index >= targets.length) {
          promoFinalizeRun(job, now, scheduled);
          activeJobId = '';
        } else {
          job.status = 'running';
          job.queue_note = `Continuando tras error ${job.current_index}/${targets.length}`;
          job.next_run_at = now + randomInt(job.min_seconds || 60, job.max_seconds || 120);
        }
        changed = true;
      }
      break;
    }

    if (changed) {
      writeJsonFile(PROMO_QUEUE_FILE, { jobs });
    }
  } finally {
    promoTickRunning = false;
  }
}

let outboundTickRunning = false;
async function processOutboundQueueTick() {
  if (outboundTickRunning || !isWhatsAppReady()) return;
  outboundTickRunning = true;
  try {
  const queue = readJsonFile(OUTBOX_QUEUE_FILE, { jobs: [] });
  const jobs = Array.isArray(queue.jobs) ? queue.jobs : [];
  let changed = false;
  for (const job of jobs) {
    if (!isWhatsAppReady()) break;
    if (String(job.status || 'queued') !== 'queued') continue;
    if (String(job.job_kind || '') === 'cart_recovery') {
      try {
        const state = await getAutoreplyState();
        if (!state || !Number(state.effective_enabled || 0)) {
          job.status = 'skipped';
          job.error = 'Autorepuesta desactivada; recordatorio de carrito descartado';
          changed = true;
          continue;
        }
      } catch (err) {
        console.error('[bridge] No se pudo validar estado de autorepuesta para recordatorio:', err.message || err);
      }
    }
    let targetId = resolveKnownChatId(job.target_id || job.wa_user_id || '');
    if (!targetId) {
      job.status = 'error';
      job.error = 'target_id vacío';
      changed = true;
      continue;
    }
    try {
      const type = String(job.type || 'text').toLowerCase();
      if (type === 'image') {
        await sendMediaUrl(targetId, String(job.url || '').trim(), String(job.caption || job.text || '').trim(), 'bot_reply');
      } else if (type === 'document') {
        const media = new MessageMedia(
          String(job.mimetype || 'application/pdf'),
          String(job.file_base64 || ''),
          String(job.filename || 'documento.pdf')
        );
        await client.sendMessage(targetId, media, { caption: String(job.caption || '').trim() });
      } else if (type === 'buttons') {
        await sendButtonsMessage(targetId, String(job.text || '').trim(), Array.isArray(job.buttons) ? job.buttons : [], String(job.title || '').trim(), String(job.footer || '').trim());
      } else {
        const text = String(job.text || '').trim();
        if (text && job.job_kind === 'money_counter') {
          const number = await client.getNumberId(String(job.target_id || '').replace(/\D/g, ''));
          if (!number?._serialized) throw new Error('El número no está registrado en WhatsApp.');
          targetId = number._serialized;
          await sendPromoMessage(targetId, text);
          job.verification = 'server_ack';
        } else if (text) await client.sendMessage(targetId, text);
      }
      console.log(`[bridge] outbound to=${targetId} type=${type} status=sent`);
      job.status = 'sent';
      job.sent_at = new Date().toISOString();
      changed = true;
    } catch (err) {
      job.status = 'error';
      job.error = String(err.message || err);
      changed = true;
    }
  }
  if (changed) {
    // Conservar los trabajos añadidos mientras WhatsApp confirma el envío.
    const updates = new Map(jobs.filter(job => String(job.status || '') !== 'queued').map(job => [job.id, job]));
    const latest = readJsonFile(OUTBOX_QUEUE_FILE, { jobs: [] });
    const merged = (Array.isArray(latest.jobs) ? latest.jobs : []).map(job => updates.get(job.id) || job);
    const kept = merged.filter((job) => {
      if (job.job_kind === 'money_counter' && job.status === 'sent') {
        return Date.now() - Date.parse(job.sent_at || '') < 86400000;
      }
      return !['sent', 'skipped'].includes(String(job.status || ''));
    });
    writeJsonFile(OUTBOX_QUEUE_FILE, { jobs: kept });
  }
  } finally {
    outboundTickRunning = false;
  }
}

async function scanDueJobs() {
  try {
    await apiFetch(API_JOBS_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ verify_token: VERIFY_TOKEN })
    });
  } catch (err) {
    console.error('[bridge] No se pudo escanear jobs del bot:', err.message);
  }
}

async function processIncoming(message) {
  const messageId = String(message?.id?._serialized || message?.id?.id || '');
  if (messageId) {
    const now = Date.now();
    const prev = processedMessageIds.get(messageId) || 0;
    if (now - prev < 180000) return;
    processedMessageIds.set(messageId, now);
    if (processedMessageIds.size > 4000) {
      const cutoff = now - 180000;
      for (const [k, ts] of processedMessageIds.entries()) {
        if (ts < cutoff) processedMessageIds.delete(k);
      }
    }
  }

  let text = String(message.body || '').trim();
  const msgType = String(message.type || 'text');
  const ignoredTypes = new Set([
    'e2e_notification',
    'notification_template',
    'protocol',
    'ciphertext',
    'gp2',
    'revoked'
  ]);
  if (ignoredTypes.has(msgType)) return;
  if (!text) {
    if (msgType === 'buttons_response') text = String(message.selectedButtonId || '').trim();
    else if (msgType === 'list_response') text = String(message.selectedRowId || '').trim();
    else if (msgType === 'image') text = '[imagen]';
    else if (msgType === 'video') text = '[video]';
    else if (msgType === 'audio' || msgType === 'ptt') text = '[audio]';
    else if (msgType === 'document') text = '[documento]';
    else if (msgType === 'sticker') text = '[sticker]';
    else text = `[${msgType}]`;
  }
  if (/^\[(e2e_notification|notification_template|protocol|ciphertext|gp2|revoked)\]$/i.test(text)) return;

  const wa_user_id = normalizeWaUserId(message.from);
  if (!wa_user_id) return;

  const wa_name = await resolveIncomingContactName(message);
  setBridgeState('message_in', { last_from: String(message.from || ''), last_text_preview: text.slice(0, 80) });
  console.log(`[bridge] inbound from=${String(message.from || '')} type=${msgType} text="${text.slice(0, 80)}"`);

  const res = await apiFetch(API_URL, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      verify_token: VERIFY_TOKEN,
      wa_user_id,
      wa_name,
      text
    })
  });

  let data;
  try {
    data = await res.json();
  } catch (err) {
    console.error('[bridge] respuesta no JSON desde API', err);
    return;
  }

  if (!res.ok || data.status === 'error') {
    console.error('[bridge] API error', res.status, data);
    return;
  }

  const responses = Array.isArray(data.responses) ? data.responses : [];
  const replyTarget = resolveKnownChatId(message.from);
  if (!replyTarget) {
    throw new Error(`Destino inválido para responder: ${String(message.from || '')}`);
  }
  for (const out of responses) {
    const type = String(out?.type || 'text').trim().toLowerCase();
    if (type === 'image') {
      const url = String(out?.url || '').trim();
      const caption = String(out?.caption || out?.text || '').trim();
      if (!url) {
        if (caption) await client.sendMessage(replyTarget, caption);
        continue;
      }
      await sendMediaUrl(replyTarget, url, caption, 'bot_reply');
      continue;
    }
    if (type === 'buttons') {
      await sendButtonsMessage(replyTarget, String(out?.text || '').trim(), Array.isArray(out?.buttons) ? out.buttons : [], String(out?.title || '').trim(), String(out?.footer || '').trim());
      continue;
    }
    const outText = String(out?.text || '').trim();
    if (!outText) continue;
    await client.sendMessage(replyTarget, outText);
  }
}

client.on('qr', (qr) => {
  clearInitWatchdog();
  setBridgeState('qr_required', { qr: String(qr || ''), session_ok: false });
  console.log('\n[bridge] Escanea este QR con tu telefono (WhatsApp > Dispositivos vinculados):\n');
  qrcode.generate(qr, { small: true });
});

client.on('ready', () => {
  clearInitWatchdog();
  setBridgeState('ready', { qr: '', session_ok: true, ...getClientIdentity() });
  console.log('[bridge] WhatsApp Web conectado y listo.');
  ensureRuntimeLoopsStarted();
  ensureBridgeStatusHeartbeat();
  if (!bgLoopsStarted) {
    bgLoopsStarted = true;
    refreshChatsCache();
    setInterval(refreshChatsCache, 120000);
    setInterval(() => { processPromoQueueTick().catch(() => {}); }, 5000);
    setInterval(() => { processOutboundQueueTick().catch(() => {}); }, 3000);
    setInterval(() => { scanDueJobs().catch(() => {}); }, 60000);
    setInterval(() => {
      // client.info puede conservar datos aunque Chromium ya esté cerrado.
      if (currentBridgeState !== 'ready') return;
      const connected = isWhatsAppReady();
      if (connected) {
        setBridgeState('ready', { qr: '', session_ok: true, ...getClientIdentity() });
      } else {
        setBridgeState('disconnected', { reason: 'heartbeat_no_client_info', qr: '', session_ok: false });
      }
    }, 15000);
  }
});

client.on('authenticated', () => {
  clearInitWatchdog();
  setBridgeState('authenticated', { qr: '', session_ok: true, ...getClientIdentity() });
  console.log('[bridge] Sesion autenticada.');
});

client.on('auth_failure', (msg) => {
  clearInitWatchdog();
  setBridgeState('auth_failure', { message: String(msg || ''), qr: '', session_ok: false });
  console.error('[bridge] Fallo autenticacion:', msg);
});

client.on('disconnected', (reason) => {
  clearInitWatchdog();
  setBridgeState('disconnected', { reason: String(reason || ''), qr: '', session_ok: false });
  console.warn('[bridge] Desconectado:', reason);
});

client.on('change_state', (waState) => {
  const stateText = String(waState || '');
  const upper = stateText.toUpperCase();
  if (upper.includes('UNPAIRED') || upper.includes('CONFLICT') || upper.includes('UNLAUNCHED')) {
    setBridgeState('disconnected', { reason: `wa_state_${stateText}`, wa_state: stateText, qr: '', session_ok: false });
    return;
  }
  if (upper === 'CONNECTED' && isWhatsAppReady()) {
    setBridgeState('ready', { wa_state: stateText, qr: '', session_ok: !!client.info, ...getClientIdentity() });
    return;
  }
  setBridgeState(currentBridgeState, { wa_state: stateText });
});

client.on('message', async (message) => {
  try {
    if (message.fromMe) return;
    const from = String(message.from || '');
    if (!(from.endsWith('@c.us') || from.endsWith('@lid'))) return;
    await processIncoming(message);
  } catch (err) {
    console.error('[bridge] Error procesando mensaje:', err);
  }
});

async function shutdown(signal) {
  setBridgeState('stopped', { signal, qr: '', session_ok: false });
  console.log(`[bridge] Cerrando por ${signal}...`);
  // Dar tiempo a WhatsApp para confirmar el envío activo antes de cerrar Chromium.
  const deadline = Date.now() + 45000;
  while ((outboundTickRunning || promoTickRunning) && Date.now() < deadline) {
    await new Promise(resolve => setTimeout(resolve, 100));
  }
  try {
    await client.destroy();
  } catch (err) {
    console.error('[bridge] Error al cerrar cliente:', err);
  }
  process.exit(0);
}

process.on('SIGINT', () => shutdown('SIGINT'));
process.on('SIGTERM', () => shutdown('SIGTERM'));
process.on('unhandledRejection', (err) => {
  const msg = String(err?.message || err || 'unknown');
  console.error('[bridge] unhandledRejection:', msg);
  setBridgeState('disconnected', { reason: 'unhandled_rejection', message: msg, qr: '', session_ok: false });
  if (!initRetryTimer) {
    initRetryTimer = setTimeout(() => {
      initRetryTimer = null;
      safeInit();
    }, 7000);
  }
});
process.on('uncaughtException', (err) => {
  const msg = String(err?.message || err || 'unknown');
  console.error('[bridge] uncaughtException:', msg);
  setBridgeState('disconnected', { reason: 'uncaught_exception', message: msg, qr: '', session_ok: false });
  if (!initRetryTimer) {
    initRetryTimer = setTimeout(() => {
      initRetryTimer = null;
      safeInit();
    }, 7000);
  }
});

ensureRuntimeLoopsStarted();
ensureBridgeStatusHeartbeat();
async function safeInit() {
  setBridgeState('starting', { session_ok: false });
  armInitWatchdog();
  try {
    await client.initialize();
  } catch (err) {
    clearInitWatchdog();
    const msg = String(err?.message || err || 'init_error');
    console.error('[bridge] initialize error:', msg);
    if (await tryRecoverBrowserLock(msg)) {
      return;
    }
    setBridgeState('disconnected', { reason: 'init_error', message: msg, qr: '', session_ok: false });
    if (!initRetryTimer) {
      initRetryTimer = setTimeout(() => {
        initRetryTimer = null;
        safeInit();
      }, 7000);
    }
  }
}

safeInit();
