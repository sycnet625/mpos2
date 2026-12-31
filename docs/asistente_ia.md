# Asistente IA de PalWeb

Entrada: `pos_ai.php`, también en **Reportes → Asistente IA**. Requiere sesión de administrador. Las consultas locales se restringen a la empresa, sucursal y almacén del contexto de sesión, aplicado por `config_loader.php`. La comparación de sucursales es una consulta administrativa de la misma empresa, autorizada por el servidor; no acepta otra empresa del navegador o del modelo.

## Activación

1. Preparar una sola vez el directorio privado `.palweb_ai_runtime`, propietario `root:www-data`, modo `0750`, y `clave.php`, modo `0640`, propietario `root:www-data`. Este archivo PHP debe devolver una cadena hexadecimal aleatoria de 64 caracteres, generada con `bin2hex(random_bytes(32))`. Conservarlo al migrar; perderlo impide descifrar las claves guardadas. No subirlo a Git. La instalación actual ya está preparada.
2. En **Configuración de IA**, introducir una clave de OpenAI API, activar el asistente y guardar. La clave se cifra con libsodium antes de persistir en `pos_ai_config`. Nunca se devuelve por la API. Alternativamente configurar `OPENAI_API_KEY` en el entorno de PHP-FPM; esa clave tiene prioridad y no se elimina desde la interfaz.
3. Modelo inicial: `gpt-6.1-terra`, configurable según disponibilidad de la cuenta. Se utiliza `POST https://api.openai.com/v1/responses`, `store:false`, sin servicios externos adicionales. Documentación: https://developers.openai.com/api/docs/guides/function-calling y https://developers.openai.com/api/docs/models/gpt-6.1-terra.
4. El límite inicial es de **200.000 tokens mensuales por empresa**, compartido entre sucursales. Es un límite de tokens, no un presupuesto monetario ni el total de consumo de la cuenta OpenAI. Cada llamada reserva conservadoramente bytes de entrada más margen y salida máxima; se reconcilia con el uso devuelto por el proveedor. Sin respuesta se conserva la reserva, porque podría haber consumo. El proveedor factura la API por separado de ChatGPT.

Los informes directos y el seguimiento automático funcionan sin activar IA ni configurar una clave. El POS no depende de esta integración para cobrar. El seguimiento guarda avisos internos en el panel; no envía mensajes externos ni consume API de IA.

El formulario de preguntas permanece bloqueado hasta que se carga el estado y se comprueba que el asistente está activado y hay una clave configurada. Si está apagado, muestra **Configurar IA** y explica cómo activarlo; guardar solamente una clave no activa el chat. Si otra sesión lo desactiva, la API devuelve `ia_desactivada` junto al estado público actualizado y el navegador bloquea nuevos envíos. Los informes directos siguen disponibles. La pantalla y el estado del asistente se consultan siempre por red, sin usar la caché offline del service worker del POS.

## Seis análisis adicionales

- **Alertas automáticas:** costos ausentes/cero, ventas por debajo del costo, precios al menos 20 % distintos del catálogo actual, diferencias de caja, pagos para revisar y caídas de ganancia. El umbral de caída se configura por sucursal/almacén y se aplica a días terminados sin cajas abiertas. Las diferencias con el catálogo actual son indicios, no errores demostrados.
- **Resumen diario:** guarda el día anterior, compara con el precedente y muestra ventas, costo, ganancia, gastos excluidos y productos destacados. Si hay una caja abierta, se indica provisional. El botón de informe diario usa la fecha **Hasta** del filtro y recalcula los datos al consultar.
- **Compras sugeridas:** el botón usa 14 días por defecto, seleccionables entre 7, 14 y 30 hasta la fecha **Hasta**. Fórmula: máximo entre mínimo y venta neta media por día × (entrega + cobertura), menos existencia actual. Descuenta devoluciones y excluye gastos de casa/reservas pendientes. Parámetros iniciales: 3 días de entrega y 7 de cobertura. Redondea cantidades hacia arriba y muestra costos desconocidos. No incluye compras en tránsito, estacionalidad ni días de desabastecimiento; con poco historial o sin ventas usa el mínimo y lo declara. No crea pedidos.
- **Auditoría de caja:** compara contado y sistema de cierres registrados; cajas abiertas no tienen diferencia final. Detecta sumas de pagos distintas al ticket y métodos/importes repetidos para comprobar. Lista reversiones y distingue las anulaciones `void_` del resto de devoluciones. No acusa fraude ni reconstruye retiros/gastos de caja. Sin pagos desglosados no se inventa una incidencia.
- **Simulador de precio:** usa el costo y precio actuales de la sucursal. Compara ganancia bruta y margen a igual cantidad y calcula cantidad equivalente. No modifica el catálogo ni predice cómo cambiarían las ventas.
- **Comparación de sucursales:** hasta 20 sucursales activas de la misma empresa, con todos sus almacenes. Ordena por ganancia; excluye gastos de casa y presenta devoluciones por separado. Sugiere hasta 15 transferencias por mínimos: el origen conserva dos veces su mínimo. No ejecuta transferencias ni usa estas sugerencias como pronóstico de demanda. Si hay más de 4.000 combinaciones de existencias, omite las sugerencias.

## Ejecución automática

`pos_ai_tasks.php` solo admite CLI. Registra el contexto local y procesa los contextos registrados al abrir el asistente, verificando pertenencia de almacén/sucursal/empresa y su estado activo. Lee los datos comerciales en transacciones de solo lectura y escribe exclusivamente las tablas del asistente.

Instalación del temporizador (una vez, como administrador del servidor):

```bash
install -m 0644 migrations/palweb-ai-insights.service /etc/systemd/system/palweb-ai-insights.service
install -m 0644 migrations/palweb-ai-insights.timer /etc/systemd/system/palweb-ai-insights.timer
systemctl daemon-reload
systemctl enable --now palweb-ai-insights.timer
systemctl start palweb-ai-insights.service
```

El temporizador revisa cada cinco minutos, con un retraso aleatorio de hasta 10 segundos. Escanea hoy y ayer por fecha contable y actualiza el resumen de ayer. Los avisos tienen una huella estable para evitar duplicados; recalcular conserva la marca de revisión y desactiva avisos corregidos en ese intervalo. El panel muestra los últimos siete días, hasta 50 avisos, y se actualiza cada minuto mientras está visible. **Actualizar revisión** permite una ejecución manual, con espera mínima de 30 segundos entre ejecuciones.

**Configurar seguimiento** permite desactivar alertas/resúmenes y cambiar entrega, cobertura y caída porcentual por contexto. Desactivar el chat no desactiva estos análisis. Para detener todo el seguimiento del servidor: `systemctl disable --now palweb-ai-insights.timer`.

Para ejecución manual: `php pos_ai_tasks.php`. Para diagnosticar: `systemctl status palweb-ai-insights.timer palweb-ai-insights.service` y `journalctl -u palweb-ai-insights.service`.

## Datos y permisos

- `pos_ai_api.php`: autenticación administrativa y CSRF en POST; no acepta empresa/sucursal/almacén del navegador.
- `pos_ai_data.php` y `pos_ai_insights.php`: lista cerrada de doce consultas preparadas; no ejecutan SQL del modelo. Cada llamada de datos se ejecuta en una transacción de solo lectura.
- `resumen_periodo` reutiliza `business_metrics.php`. Ganancia bruta = venta positiva menos costo; gastos de casa excluidos; devoluciones informadas por separado. No es ganancia neta después de gastos y mermas.
- Comparaciones y alertas muestran detalles y tickets. Los precios y costos actuales son una referencia: una diferencia con el histórico no prueba un error. Si faltan fichas/costos se informa la limitación.
- Inventario actual y mínimos; no reconstruye existencias históricas. Las compras usan una estimación explícita basada en promedio reciente, no un modelo de demanda entrenado.
- No se envían nombres, teléfonos, direcciones ni notas de clientes desde las consultas automáticas. El administrador debe evitar incluirlos en su pregunta.
- El historial se conserva únicamente en memoria del navegador, hasta seis mensajes. No se guardan preguntas/respuestas en la base de datos ni se incluyen claves en registros. La tabla de consumo guarda empresa, sucursal, usuario, fecha, tokens y estado.
- Las tablas `pos_ai_config`, `pos_ai_consumo`, `pos_ai_operaciones`, `pos_ai_alertas` y `pos_ai_resumenes` se crean al consultar el estado o ejecutar el proceso. Las dos últimas guardan únicamente resultados comerciales sin datos personales de clientes. No se modifica ninguna tabla de ventas, caja o inventario.
- Máximo 31 días por período, 3.000 tickets, cinco herramientas por pregunta, cuatro llamadas al proveedor, 48 segundos de plazo para nuevas llamadas y 12 llamadas por minuto/empresa. Las reservas mensuales se serializan mediante bloqueo de la configuración de empresa.

## Verificación

```bash
php -l pos_ai.php
php -l pos_ai_api.php
php -l pos_ai_helpers.php
php -l pos_ai_data.php
php -l pos_ai_insights.php
php -l pos_ai_automation.php
php -l pos_ai_tasks.php
node --check assets/js/pos-ai.js
php tests/pos_ai_test.php
php tests/pos_ai_test.php --db
php tests/pos_ai_insights_test.php --db
node tests/pos_ai_ui.cjs
```

La prueba con `--db` usa tablas temporales que ocultan las tablas reales solamente en su conexión; no modifica ventas ni existencias reales. El transporte de IA se simula en las pruebas: no consume saldo ni envía datos al proveedor.

Validación manual: abrir el asistente con sesión administrativa, consultar informes directos; guardar la configuración y comprobar una pregunta con la cuenta OpenAI habilitada. Sin clave o saldo, la interfaz debe explicar el error y mantener disponibles los informes directos. Para desactivar, quitar **Activar asistente** y guardar.
