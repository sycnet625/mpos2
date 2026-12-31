// ==========================================
// 🔧 SERVICE WORKER - ONLINE FIRST
// Versión POS 3.15 - Continuidad offline, catálogo y recuperación de caja
// ==========================================

const SW_VERSION = 'v3.15-offline';
const CACHE_NAME = 'palweb-pos-v129';
const APP_BASE_URL = new URL('./', self.location.href);
const appUrl = (rel) => new URL(rel, APP_BASE_URL).toString();

async function responseForCache(response) {
    const headers = new Headers(response.headers);
    headers.delete('content-encoding');
    headers.delete('content-length');
    headers.delete('transfer-encoding');

    return new Response(await response.clone().arrayBuffer(), {
        status: response.status,
        statusText: response.statusText,
        headers
    });
}

// Recursos estáticos mínimos para offline
const OFFLINE_ASSETS = [
    './',
    './pos/',
    './pos.php',
    './pos1.js',
    './pos-offline-system.js',
    './manifest-pos.php',
    './00LOGO%20OFICIAL.jpg',
    './icon-pos-192.png',
    './icon-pos-512.png',
    './assets/css/bootstrap.min.css',
    './assets/css/all.min.css',
    './assets/css/lan-mode.css',
    './assets/css/pos-appearance.css',
    './themes.css',
    './assets/js/bootstrap.bundle.min.js',
    './assets/js/pos-sale-editor.js',
    './assets/js/pos-refund-auth.js',
    './assets/js/pos-appearance.js',
    './assets/js/pos-lan-caja.js?v=2',
    './assets/js/qrcode.min.js',
    './assets/js/pos-customer-qr.js',
    './assets/js/chart.umd.js',
    './assets/js/chartjs-plugin-datalabels.min.js',
    './assets/fonts/pos-fonts.css',
    './assets/fonts/l7gdbjpo0cum0ckerWCtkQ.ttf',
    './assets/fonts/yMJMMIlzdpvBhQQL_SC3X9yhF25-T1nyGy6xpg.ttf',
    './assets/fonts/yMJMMIlzdpvBhQQL_SC3X9yhF25-T1nyKS6xpg.ttf',
    './assets/fonts/yMJMMIlzdpvBhQQL_SC3X9yhF25-T1ny_Cmxpg.ttf',
    './assets/fonts/KFOMCnqEu92Fr1ME7kSn66aGLdTylUAMQXC89YmC2DPNWubEbWmT.ttf',
    './assets/fonts/KFOMCnqEu92Fr1ME7kSn66aGLdTylUAMQXC89YmC2DPNWuYjammT.ttf',
    './assets/fonts/KFOMCnqEu92Fr1ME7kSn66aGLdTylUAMQXC89YmC2DPNWuZtammT.ttf',
    './assets/audio/chime_bell.mp3',
    './assets/audio/chime_cuckoo.mp3',
    './assets/audio/chime_church.mp3',
    './assets/audio/chime_halfhour.mp3',
    './assets/img/no-image-50.png',
    './assets/img/inventario-mantenimiento.svg',
    // Miniaturas oficiales para el contador de billetes del cierre de turno.
    ...[10000, 5000, 2000, 1000, 500, 200, 100, 50, 20, 10, 5, 3, 1]
        .map(valor => './assets/img/billetes-cup/' + valor + '.webp'),
    './assets/webfonts/fa-solid-900.woff2',
    './assets/webfonts/fa-regular-400.woff2',
    './assets/webfonts/fa-brands-400.woff2',
    './assets/webfonts/fa-v4compatibility.woff2',
];

// ==========================================
// INSTALACIÓN
// ==========================================
self.addEventListener('install', (event) => {
    console.log('[SW-POS] Instalando Service Worker ' + SW_VERSION + '...');

    event.waitUntil(
        caches.open(CACHE_NAME).then(async (cache) => {
            // Cachear cada asset individualmente: un 404 aislado no arruina toda la instalación
            const results = await Promise.allSettled(
                OFFLINE_ASSETS.map(async (url) => {
                    try {
                        const request = new Request(url, { credentials: 'same-origin' });
                        const response = await fetch(request, { credentials: 'same-origin', cache: 'no-store' });
                        if (response && response.ok && response.type !== 'opaqueredirect') {
                            await cache.put(request, await responseForCache(response));
                        }
                    } catch (err) {
                        console.warn('[SW-POS] No se pudo cachear:', url, err.message);
                    }
                })
            );
            const ok  = results.filter(r => r.status === 'fulfilled').length;
            const bad = results.filter(r => r.status === 'rejected').length;
            console.log(`[SW-POS] Cache: ${ok} OK, ${bad} fallidos de ${OFFLINE_ASSETS.length}`);
            return self.skipWaiting();
        }).catch(err => {
            console.error('[SW-POS] Error abriendo caché:', err);
            return self.skipWaiting(); // continuar igual para no bloquear
        })
    );
});

// ==========================================
// ACTIVACIÓN - Limpiar cachés viejas
// ==========================================
self.addEventListener('activate', (event) => {
    console.log('[SW-POS] Activando Service Worker ' + SW_VERSION + '...');
    
    event.waitUntil(
        caches.keys()
            .then((keyList) => {
                return Promise.all(
                    keyList.map((key) => {
                        // Solo eliminar cachés propias (palweb-pos-*), nunca la caché de la tienda
                        if (key.startsWith('palweb-pos-') && key !== CACHE_NAME) {
                            console.log('[SW] Eliminando caché vieja:', key);
                            return caches.delete(key);
                        }
                    })
                );
            })
            .then(() => {
                console.log('[SW-POS] Activación completada - ONLINE FIRST activo');
                return self.clients.claim();
            })
    );
});

// ==========================================
// INTERCEPCIÓN DE FETCH - ONLINE FIRST
// ==========================================
self.addEventListener('fetch', (event) => {
    const url = new URL(event.request.url);
    
    // Ignorar requests que no sean HTTP/HTTPS
    if (!event.request.url.startsWith('http')) {
        return;
    }
    
    // POST requests - siempre al servidor directo
    if (event.request.method !== 'GET') {
        return;
    }
    
    const swUrl = new URL(event.request.url);
    const authPagePaths = new Set([
        appUrl('login').replace(swUrl.origin, ''),
        appUrl('login/').replace(swUrl.origin, ''),
        appUrl('login.php').replace(swUrl.origin, ''),
        appUrl('dashboard').replace(swUrl.origin, ''),
        appUrl('dashboard/').replace(swUrl.origin, ''),
        appUrl('dashboard.php').replace(swUrl.origin, ''),
        appUrl('dashboard_rt_api.php').replace(swUrl.origin, ''),
        appUrl('pos_config2.php').replace(swUrl.origin, ''),
        appUrl('pos_ai.php').replace(swUrl.origin, ''),
        appUrl('pos_ai_api.php').replace(swUrl.origin, ''),
        appUrl('logout.php').replace(swUrl.origin, '')
    ]);

    if (authPagePaths.has(swUrl.pathname)) {
        event.respondWith(fetch(event.request, { credentials: 'same-origin', cache: 'no-store' }));
        return;
    }

    // Autenticación POS y CSRF: nunca almacenar ni devolver respuestas cacheadas.
    if (swUrl.pathname.endsWith('/pos_cash.php')) {
        event.respondWith(fetch(event.request, { credentials: 'same-origin', cache: 'no-store' }));
        return;
    }

    // Otras PWAs tienen sus propios service workers. No permitir que el SW del POS
    // sirva HTML/cache de esas rutas, aunque el scope del POS sea raiz por sus APIs/assets.
    if (
        swUrl.pathname === appUrl('shop/').replace(swUrl.origin, '') ||
        swUrl.pathname === appUrl('products/').replace(swUrl.origin, '') ||
        swUrl.pathname === appUrl('clock/').replace(swUrl.origin, '')
    ) {
        event.respondWith(fetch(event.request, { credentials: 'same-origin', cache: 'no-store' }));
        return;
    }
    
    // simple_weather.php: siempre a la red, nunca cachear
    if (swUrl.pathname.includes('simple_weather.php')) {
        event.respondWith(
            fetch(event.request, { credentials: 'same-origin' })
                .then(r => r)
                .catch(() => new Response('{}', { headers: { 'Content-Type': 'application/json' } }))
        );
        return;
    }

    // Cargar juntos la lógica y las preferencias actuales, también en servidores LAN.
    if (swUrl.pathname.endsWith('/pos1.js') ||
        swUrl.pathname.endsWith('/assets/js/pos-appearance.js') ||
        swUrl.pathname.endsWith('/assets/css/pos-appearance.css')) {
        event.respondWith(
            fetch(event.request, { credentials: 'same-origin', cache: 'no-store' })
                .then(async (response) => {
                    if (response && response.ok) {
                        const cache = await caches.open(CACHE_NAME);
                        cache.put(event.request, await responseForCache(response));
                    }
                    return response;
                })
                .catch(async () => await caches.match(event.request) || await caches.match(event.request, { ignoreSearch: true }))
        );
        return;
    }

    // ?netcheck=1 / ?ping=1 — NUNCA servir desde caché: debe indicar estado real de red
    // Si está offline → JSON con offline:true para que el monitor detecte la caída
    if (swUrl.search.includes('netcheck') || swUrl.search.includes('ping')) {
        event.respondWith(
            fetch(event.request, { credentials: 'same-origin', cache: 'no-store' })
                .catch(() => new Response(
                    JSON.stringify({ pong: false, offline: true }),
                    { status: 200, headers: { 'Content-Type': 'application/json' } }
                ))
        );
        return;
    }

    // load_cashiers — nunca cachear: contiene PINs sensibles
    if (swUrl.search.includes('load_cashiers')) {
        event.respondWith(
            fetch(event.request, { credentials: 'same-origin', cache: 'no-store' })
                .catch(() => new Response(
                    JSON.stringify({ status: 'offline', offline: true }),
                    { status: 200, headers: { 'Content-Type': 'application/json' } }
                ))
        );
        return;
    }
    
    // ESTRATEGIA: ONLINE FIRST para TODO
    // 1. Intentar servidor primero
    // 2. Si falla (offline), usar caché
    event.respondWith(onlineFirst(event.request));
});

// ==========================================
// ESTRATEGIA ONLINE FIRST
// ==========================================
async function onlineFirst(request) {
    const url = new URL(request.url);
    const LOCAL_NO_IMAGE = appUrl('assets/img/no-image-50.png');
    const isPosStart = /\/pos\/?$/.test(url.pathname);
    const isPosShell = isPosStart || url.pathname.endsWith('/pos.php');
    const isProductImage = url.pathname.endsWith('/image.php') && url.searchParams.has('code');

    // Sustituye placeholders externos por imagen local para evitar ruido offline.
    if (url.hostname === 'via.placeholder.com') {
        const localReq = new Request(LOCAL_NO_IMAGE, { credentials: 'same-origin' });
        const localCached = await caches.match(localReq) || await caches.match(LOCAL_NO_IMAGE);
        if (localCached) return localCached;
        try {
            const localResp = await fetch(localReq);
            if (localResp && localResp.ok) {
                const cache = await caches.open(CACHE_NAME);
                await cache.put(localReq, await responseForCache(localResp));
                return localResp;
            }
        } catch (e) {}
        return new Response('', { status: 204 });
    }
    
    try {
        // Siempre intentar el servidor primero
        const networkResponse = await fetch(request, {
            credentials: 'same-origin'
        });
        
        // Si es exitoso, actualizar caché para uso offline
        if (networkResponse.ok && networkResponse.type !== 'opaqueredirect' && !networkResponse.redirected) {
            const cache = await caches.open(CACHE_NAME);
            
            // Solo cachear recursos estáticos (no PHP dinámico con parámetros)
            const shouldCache = 
                isPosShell ||
                isProductImage ||
                request.url.endsWith('.js') ||
                request.url.endsWith('.css') ||
                request.url.endsWith('.jpg') ||
                request.url.endsWith('.jpeg') ||
                request.url.endsWith('.png') ||
                request.url.endsWith('.webp') ||
                request.url.endsWith('.svg') ||
                request.url.endsWith('.woff2') ||
                request.url.endsWith('.ttf') ||
                request.url.endsWith('.mp3') ||
                request.url.includes('bootstrap') ||
                request.url.includes('fontawesome');
            
            if (shouldCache) {
                await cache.put(request, await responseForCache(networkResponse));
            }
        }
        
        return networkResponse;
        
    } catch (error) {
        // OFFLINE: Servidor no disponible, usar caché
        console.log('[SW-POS] Offline - buscando en caché:', request.url);

        // ignoreSearch permite que la pantalla POS resuelva desde cache al estar offline.
        const cachedResponse = await caches.match(request) ||
                               await caches.match(request, { ignoreSearch: true }) ||
                               (isPosStart ? await caches.match(appUrl('pos/')) : null) ||
                               (isPosShell ? await caches.match(appUrl('pos.php')) : null) ||
                               (isProductImage ? await caches.match(LOCAL_NO_IMAGE) : null);
        
        if (cachedResponse && cachedResponse.type !== 'opaqueredirect') {
            console.log('[SW-POS] Servido desde caché:', request.url);
            return responseForCache(cachedResponse);
        }
        
        // Si es un PHP con parámetros (API), devolver respuesta offline
        if (request.url.includes('.php')) {
            return new Response(
                JSON.stringify({ 
                    status: 'offline', 
                    message: 'Sin conexión al servidor',
                    offline: true 
                }),
                { 
                    status: 200,
                    headers: { 'Content-Type': 'application/json' }
                }
            );
        }
        
        // Para otros recursos no encontrados
        return new Response('Offline - Recurso no disponible', { 
            status: 503,
            statusText: 'Offline' 
        });
    }
}

// ==========================================
// MENSAJES DESDE LA APP
// ==========================================
self.addEventListener('message', (event) => {
    if (event.data && event.data.type === 'SKIP_WAITING') {
        self.skipWaiting();
    }
    
    if (event.data && event.data.type === 'CLEAR_CACHE') {
        console.log('[SW] Limpiando todas las cachés...');
        caches.keys().then((keyList) => {
            return Promise.all(keyList.map((key) => caches.delete(key)));
        }).then(() => {
            console.log('[SW] ✅ Cachés limpiadas');
        });
    }
    
    if (event.data && event.data.type === 'GET_VERSION') {
        event.ports[0].postMessage({ version: SW_VERSION });
    }
});

console.log('[SW-POS] Service Worker ' + SW_VERSION + ' (ONLINE FIRST + POS offline completo) cargado');

// ══════════════════════════════════════════════════════════════════════════
// PUSH NOTIFICATIONS
// El servidor envía un ping vacío (VAPID). El SW lee el tipo guardado en
// Cache API, obtiene la notificación pendiente de push_api.php y la muestra.
// ══════════════════════════════════════════════════════════════════════════

const PUSH_CACHE = 'push-config-v1';
const BASE        = APP_BASE_URL.toString();
const POS_START_URL = appUrl('pos/');

// Leer tipo desde Cache API (guardado por el frontend al suscribirse)
async function getPushTipo() {
    try {
        const cache = await caches.open(PUSH_CACHE);
        const resp  = await cache.match('push-tipo');
        return resp ? (await resp.text()) : 'operador';
    } catch (e) {
        return 'operador';
    }
}

self.addEventListener('push', event => {
    event.waitUntil(
        getPushTipo().then(tipo =>
            fetch(appUrl('push_api.php') + '?action=latest&tipo=' + encodeURIComponent(tipo), {
                credentials: 'same-origin',
                cache: 'no-store',
            })
            .then(r => r.ok ? r.json() : null)
            .then(data => {
                if (!data || !data.titulo) return;
                
                const options = {
                    body:    data.cuerpo || '',
                    icon:    appUrl('icon-pos-192.png'),
                    badge:   appUrl('icon-pos-192.png'),
                    data:    { 
                        url: data.url || POS_START_URL,
                        chat_id: data.chat_id || null, // Guardar chat_id para acciones
                        agente: data.agente || 'claude'
                    },
                    tag:     'palweb-' + (data.id || Date.now()),
                    renotify: true,
                    vibrate: [200, 100, 200],
                    actions: data.acciones || [] // Soporte para botones
                };

                return self.registration.showNotification(data.titulo, options);
            })
            .catch(err => console.error('[SW Push] fetch error:', err))
        )
    );
});

self.addEventListener('notificationclick', event => {
    const notification = event.notification;
    const action = event.action; // 'approve', 'deny' o null (clic normal)
    const data = notification.data || {};

    notification.close();

    // Comportamiento normal: abrir/enfocar app
    const target = data.url || POS_START_URL;
    event.waitUntil(
        clients.matchAll({ type: 'window', includeUncontrolled: true }).then(list => {
            for (const client of list) {
                if (client.url === target && 'focus' in client) return client.focus();
            }
            return clients.openWindow(target);
        })
    );
});
