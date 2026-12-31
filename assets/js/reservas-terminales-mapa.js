(() => {
    'use strict';
    const data = JSON.parse(document.getElementById('terminal-map-data').textContent);
    const points = data.puntos;
    const status = document.getElementById('map-status');
    if (!points.length) {
        status.textContent = 'No hay coordenadas disponibles para dibujar este terminal en el mapa.';
        return;
    }
    if (!window.L) {
        status.textContent = 'No se pudo cargar el mapa. Las coordenadas siguen disponibles en el historial.';
        return;
    }
    const map = L.map('map', {preferCanvas: true}).setView([points[0].lat, points[0].lon], 15);
    if (data.solo_lan) {
        status.textContent = 'LAN: se muestran las coordenadas y el recorrido sin descargar un mapa externo.';
    } else {
        const tiles = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
        }).addTo(map);
        tiles.on('tileerror', () => { status.textContent = 'No se pudo cargar el mapa base. Los puntos y el trazado siguen disponibles.'; });
    }
    const coordinates = points.map(point => [point.lat, point.lon]);
    const route = L.polyline(coordinates, {color: '#087da8', weight: 3, opacity: 0.8}).addTo(map);
    const markers = new Map();
    const select = document.getElementById('location');
    const info = document.getElementById('selected-info');
    let selectedMarker = null;
    let accuracy = null;
    const showAll = () => {
        const bounds = L.latLngBounds(coordinates);
        if (bounds.getSouthWest().equals(bounds.getNorthEast())) map.setView(coordinates[0], 16);
        else map.fitBounds(bounds, {padding: [32, 32], maxZoom: 16});
    };
    function choose(id, center = true) {
        const point = points.find(value => String(value.id) === String(id));
        if (!point) return;
        if (selectedMarker) selectedMarker.setStyle({radius: 6, color: '#066e83', fillColor: '#5adcc3'});
        selectedMarker = markers.get(String(point.id));
        selectedMarker.setStyle({radius: 10, color: '#8f3908', fillColor: '#ffb34d'}).bringToFront().openPopup();
        if (accuracy) { map.removeLayer(accuracy); accuracy = null; }
        if (point.precision !== null && point.precision > 0) accuracy = L.circle([point.lat, point.lon], {radius: point.precision, color: '#c16b16', weight: 1, fillOpacity: 0.08, interactive: false}).addTo(map);
        if (center) map.setView([point.lat, point.lon], 16);
        select.value = String(point.id);
        info.hidden = false;
        info.textContent = 'Hora del registro: ' + point.hora + ' · Ubicación capturada: ' + (point.fechaUbicacion || 'Sin fecha') + ' · ' + point.estado + ' · ' + point.lat + ', ' + point.lon + (point.precision !== null ? ' · Precisión: ' + point.precision + ' m' : '');
        if (point.diagnostico) info.textContent += ' · Pendientes: ' + (point.diagnostico.pendientes || 0) + (point.diagnostico.bateria !== undefined ? ' · Batería: ' + point.diagnostico.bateria + '%' : '');
        document.querySelectorAll('[data-location-id]').forEach(row => {
            const selected = row.dataset.locationId === String(point.id);
            row.classList.toggle('selected', selected);
            if (selected) row.setAttribute('aria-selected', 'true'); else row.removeAttribute('aria-selected');
        });
        const url = new URL(window.location.href);
        url.searchParams.set('ubicacion', point.id);
        window.history.replaceState(null, '', url);
    }
    points.forEach((point, index) => {
        const popup = document.createElement('div');
        popup.textContent = (index + 1) + ' · ' + point.hora + '\n' + point.estado + '\nUbicación: ' + (point.fechaUbicacion || 'Sin fecha') + '\n' + point.lat + ', ' + point.lon;
        popup.style.whiteSpace = 'pre-line';
        const marker = L.circleMarker([point.lat, point.lon], {radius: 6, color: '#066e83', fillColor: '#5adcc3', fillOpacity: 0.9, weight: 2}).addTo(map).bindPopup(popup);
        marker.on('click', () => choose(point.id));
        markers.set(String(point.id), marker);
    });
    select.addEventListener('change', () => choose(select.value));
    document.querySelectorAll('[data-show-location]').forEach(button => button.addEventListener('click', () => {
        choose(button.dataset.showLocation);
        document.getElementById('map').scrollIntoView({behavior: 'smooth', block: 'center'});
    }));
    document.getElementById('show-route').addEventListener('change', event => {
        if (event.target.checked) route.addTo(map); else map.removeLayer(route);
    });
    document.getElementById('show-all').addEventListener('click', showAll);
    showAll();
    const chosen = points.find(point => String(point.id) === String(data.elegida));
    choose(chosen ? chosen.id : points[points.length - 1].id, Boolean(chosen));
    status.textContent = (data.solo_lan ? 'LAN sin mapa externo. ' : '') + points.length + (points.length === 1 ? ' ubicación disponible.' : ' ubicaciones disponibles. Selecciona un punto para consultar su hora y precisión.');
})();
