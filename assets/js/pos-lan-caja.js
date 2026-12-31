(() => {
    const botones = document.querySelectorAll('[data-lan-caja]');
    if (!botones.length) return;

    const registrarEnLan = document.currentScript?.dataset.registrarLan === '1';
    const clave = 'palweb_pos_caja_lan';
    let caja;
    let enviando = false;
    let cambioPendiente = false;
    const estadoLocal = () => {
        try {
            const datos = JSON.parse(localStorage.getItem(clave));
            if (typeof datos?.dispositivo === 'string' && typeof datos.nombre === 'string') return datos;
        } catch (error) {}
        return null;
    };
    const guardarCaja = datos => {
        localStorage.setItem(clave, JSON.stringify(datos));
        caja = datos;
    };
    const render = () => {
        botones.forEach(boton => {
            boton.textContent = caja.nombre ? 'Caja: ' + caja.nombre : 'Elegir nombre de caja';
            boton.title = 'Cambiar nombre de esta caja';
        });
    };

    async function registrar() {
        if (!registrarEnLan || enviando || !window.posServerAvailable()) return;
        enviando = true;
        cambioPendiente = false;
        try {
            const enviar = () => fetch('pos.php?caja_lan=1', {
                method: 'POST',
                credentials: 'same-origin',
                headers: getPosJsonHeaders(),
                body: JSON.stringify(caja),
                signal: typeof window.posFetchTimeoutSignal === 'function'
                    ? window.posFetchTimeoutSignal(8000) : undefined
            });
            const respuesta = await enviar();
            if (respuesta.status === 403 && await ensurePosCsrfToken(true)) await enviar();
        } catch (error) {
            // El próximo aviso recupera el registro sin afectar la sesión de ventas.
        } finally {
            enviando = false;
            if (cambioPendiente) registrar();
        }
    }

    try {
        caja = estadoLocal();
        if (!caja) {
            const bytes = crypto.getRandomValues(new Uint8Array(16));
            bytes[6] = (bytes[6] & 15) | 64;
            bytes[8] = (bytes[8] & 63) | 128;
            const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
            const dispositivo = [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
            guardarCaja({dispositivo, nombre: ''});
        }
    } catch (error) {
        botones.forEach(boton => {
            boton.textContent = 'Nombre de caja no disponible';
            boton.disabled = true;
        });
        return;
    }

    function cambiarCaja() {
        const nombre = prompt('Nombre de esta caja (hasta 48 caracteres). Deje el nombre vacío para borrarlo.', caja.nombre);
        if (nombre === null) return;
        try {
            guardarCaja({...caja, nombre: Array.from(nombre.replace(/[\u0000-\u001f\u007f]/g, '').trim()).slice(0, 48).join('')});
        } catch (error) {
            alert('El navegador no pudo guardar el nombre de esta caja.');
            return;
        }
        render();
        cambioPendiente = true;
        registrar();
    }
    botones.forEach(boton => boton.addEventListener('click', cambiarCaja));
    window.addEventListener('storage', evento => {
        if (evento.key !== clave) return;
        const datos = estadoLocal();
        if (!datos) return;
        caja = datos;
        render();
    });
    render();
    if (registrarEnLan) {
        registrar();
        setInterval(registrar, 60000);
    }
})();
