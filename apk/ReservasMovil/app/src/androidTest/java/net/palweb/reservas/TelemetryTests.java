package net.palweb.reservas;

import android.content.Context;
import android.content.SharedPreferences;
import org.json.JSONObject;

final class TelemetryTests {
    private static void check(boolean value, String message) { if (!value) throw new AssertionError(message); }
    static void run(Context context) throws Exception {
        long minute = TelemetryPolicy.MINUTE;
        check(TelemetryPolicy.captureInterval(21) == 5 * minute, "Captura normal");
        check(TelemetryPolicy.captureInterval(-1) == 5 * minute, "Batería desconocida");
        check(TelemetryPolicy.captureInterval(20) == 60 * minute, "Batería baja");
        check(TelemetryPolicy.captureInterval(11) == 60 * minute, "Límite de batería baja");
        check(TelemetryPolicy.captureInterval(10) == 120 * minute, "Batería muy baja");
        check(TelemetryPolicy.captureInterval(0) == 120 * minute, "Batería agotada");
        check(TelemetryPolicy.captureInterval(80, true) == 15 * minute, "Ahorro en reposo");
        check(TelemetryPolicy.captureInterval(80, false) == 5 * minute, "Frecuencia en movimiento");
        check(TelemetryPolicy.captureInterval(20, true) == 60 * minute, "Batería baja prima sobre reposo");
        check(TelemetryPolicy.captureInterval(10, false) == 120 * minute, "Batería crítica prima sobre movimiento");
        check(TelemetryPolicy.uploadInterval(80, 0) == 20 * minute, "Medianoche");
        check(TelemetryPolicy.uploadInterval(80, 1) == 60 * minute, "Inicio de madrugada");
        check(TelemetryPolicy.uploadInterval(80, 5) == 60 * minute, "Fin de madrugada");
        check(TelemetryPolicy.uploadInterval(80, 6) == 20 * minute, "Regreso a frecuencia diurna");
        check(TelemetryPolicy.uploadInterval(20, 12) == 60 * minute, "Envío con batería baja");
        check(TelemetryPolicy.uploadInterval(10, 3) == 120 * minute, "Batería muy baja prima sobre madrugada");
        check(!TelemetryPolicy.due(1199999, 1, 20 * minute), "Envío anticipado");
        check(TelemetryPolicy.due(1200001, 1, 20 * minute), "Límite de envío");
        check(TelemetryPolicy.due(1, 2, minute), "Cambio de reloj");
        check(TelemetryPolicy.remaining(10 * minute, 5 * minute, 15 * minute) == 10 * minute, "Programación de reposo");
        check(TelemetryPolicy.remaining(20 * minute, 5 * minute, 15 * minute) == 0, "Tarea vencida");
        SharedPreferences prefs = context.getSharedPreferences("prueba_buffer_telemetria", 0);
        prefs.edit().clear().commit();
        try {
            TelemetryBuffer buffer = new TelemetryBuffer(prefs, "servidor|10:6:3");
            for (int i = 0; i < 5; i++) buffer.append(new JSONObject().put("captura_timestamp", i), "captura", i + 1);
            TelemetryBuffer reopened = new TelemetryBuffer(prefs, "servidor|10:6:3");
            check(reopened.batch().length() == 5, "Se perdió el búfer al reabrir");
            check(new TelemetryBuffer(prefs, "servidor|10:7:3").batch().length() == 0, "Se mezclaron sucursales");
            check(new TelemetryBuffer(prefs, "servidor|10:6:4").batch().length() == 0, "Se mezclaron cuentas");
            check(new TelemetryBuffer(prefs, "otro|10:6:3").batch().length() == 0, "Se mezclaron servidores");
            // Leer un lote o fallar el envío no confirma ni elimina muestras.
            reopened.batch();
            check(reopened.read().length() == 5, "Se borró un envío sin confirmar");
            org.json.JSONArray sent = reopened.batch();
            check(sent.getJSONObject(0).getInt("captura_timestamp") == 4, "No priorizó la captura reciente");
            reopened.append(new JSONObject().put("captura_timestamp", 5), "captura", 6);
            reopened.acknowledge(sent, "ultimo", 42);
            check(reopened.read().length() == 1 && reopened.read().getJSONObject(0).getInt("captura_timestamp") == 5, "Borró una muestra que no estaba en el envío confirmado");
            check(prefs.getLong("ultimo", 0) == 42, "Falta fecha de confirmación");
            org.json.JSONArray full = new org.json.JSONArray();
            for (int i = 0; i < TelemetryBuffer.MAX_SAMPLES; i++) full.put(new JSONObject().put("captura_timestamp", i));
            prefs.edit().putString("buffer:servidor|10:6:3", full.toString()).commit();
            reopened.append(new JSONObject().put("captura_timestamp", 9999), "captura", 99);
            check(reopened.read().length() == TelemetryBuffer.MAX_SAMPLES, "Búfer sin límite");
            check(reopened.read().getJSONObject(0).getInt("captura_timestamp") == 1, "No retuvo las muestras recientes");
            check(reopened.batch().length() == 100, "Lote mayor que el permitido por el servidor");
            check(reopened.batch().getJSONObject(0).getInt("captura_timestamp") == 9999, "El historial atrasado oculta la posición actual");
            check(reopened.batch().getJSONObject(1).getInt("captura_timestamp") == 1, "No recuperó también el historial antiguo");
            reopened.append(new JSONObject().put("captura_timestamp", 10000).put("latitud", 23.1), "captura", 100);
            reopened.append(new JSONObject().put("captura_timestamp", 10001), "captura", 101);
            check(reopened.batch().getJSONObject(1).getInt("captura_timestamp") == 10000, "Una muestra sin GPS oculta la posición reciente disponible");
            reopened.acknowledge(reopened.batch(), "ultimo", 102);
            check(reopened.read().length() == TelemetryBuffer.MAX_SAMPLES - 100, "No confirmó exactamente el lote priorizado");
            long now = 1700000000000L;
            String scope = "servidor|10:6:3";
            for (int i = 0; i < 3; i++) {
                long time = now + i * 5 * minute;
                TelemetryMotion.observe(prefs, scope, new JSONObject().put("latitud", 23.1).put("longitud", -82.4).put("precision_m", 15).put("ubicacion_timestamp", time / 1000), time);
                check(TelemetryMotion.stationary(prefs, scope, time) == (i == 2), "Inmovilidad sin confirmar tres posiciones");
            }
            check(!TelemetryMotion.stationary(prefs, scope, now + 31 * minute), "La inmovilidad caducada sigue activa");
            TelemetryMotion.observe(prefs, scope, new JSONObject().put("latitud", 23.12).put("longitud", -82.4).put("precision_m", 15).put("ubicacion_timestamp", (now + 15 * minute) / 1000), now + 15 * minute);
            check(!TelemetryMotion.stationary(prefs, scope, now + 15 * minute), "No detectó desplazamiento");
            TelemetryMotion.moving(prefs, scope);
            check(!TelemetryMotion.stationary(prefs, scope, now + 15 * minute), "El sensor no reactivó la frecuencia normal");
            for (int i = 0; i < 3; i++) TelemetryMotion.observe(prefs, scope, new JSONObject().put("latitud", 23.1).put("longitud", -82.4).put("precision_m", 500).put("ubicacion_timestamp", (now + i * 5 * minute) / 1000), now + i * 5 * minute);
            check(!TelemetryMotion.stationary(prefs, scope, now + 10 * minute), "Una ubicación imprecisa confirmó reposo");
        } finally { prefs.edit().clear().commit(); }
    }
}
