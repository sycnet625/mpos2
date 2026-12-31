// Generar los códigos de pedido sin enviar la URL a servicios externos.
(function () {
    'use strict';
    const images = new Map();
    document.querySelectorAll('img[data-order-url]').forEach(function (image) {
        const url = image.dataset.orderUrl;
        if (!url) return;
        try {
            if (!images.has(url)) {
                const container = document.createElement('div');
                new QRCode(container, {
                    text: url,
                    width: 300,
                    height: 300,
                    correctLevel: QRCode.CorrectLevel.M
                });
                images.set(url, container.querySelector('canvas').toDataURL('image/png'));
            }
            image.src = images.get(url);
            image.alt = 'Código QR para pedidos';
        } catch (error) {
            image.alt = 'No se pudo generar el código QR para pedidos';
            console.warn('No se pudo generar el QR local:', error);
        }
    });
})();
