package net.palweb.reservas;

import android.content.SharedPreferences;
import org.json.JSONArray;
import org.json.JSONObject;
import java.io.IOException;
import java.util.HashSet;
import java.util.Set;

final class TelemetryBuffer {
    static final int MAX_SAMPLES = 2016; // Una semana de muestras cada cinco minutos.
    static final int BATCH_SIZE = 100;
    private final SharedPreferences prefs;
    private final String key;
    TelemetryBuffer(SharedPreferences prefs, String scope) { this.prefs = prefs; key = "buffer:" + scope; }
    JSONArray read() throws Exception { return new JSONArray(prefs.getString(key, "[]")); }
    void append(JSONObject sample, String captureKey, long now) throws Exception {
        JSONArray saved = read(), next = new JSONArray();
        for (int i = Math.max(0, saved.length() - MAX_SAMPLES + 1); i < saved.length(); i++) next.put(saved.getJSONObject(i));
        next.put(sample);
        if (!prefs.edit().putString(key, next.toString()).putLong(captureKey, now).commit()) throw new IOException("No se pudo guardar la ubicación en el teléfono.");
    }
    JSONArray batch() throws Exception {
        JSONArray saved = read(), batch = new JSONArray();
        // La posición reciente llega primero; el resto del lote recupera el historial más antiguo.
        if (saved.length() > 0) batch.put(saved.getJSONObject(saved.length() - 1));
        int latestPosition = -1;
        if (saved.length() > 0 && !saved.getJSONObject(saved.length() - 1).has("latitud")) {
            for (int i = saved.length() - 2; i >= 0; i--) if (saved.getJSONObject(i).has("latitud")) {
                latestPosition = i;
                batch.put(saved.getJSONObject(i));
                break;
            }
        }
        for (int i = 0; i < saved.length() - 1 && batch.length() < BATCH_SIZE; i++)
            if (i != latestPosition) batch.put(saved.getJSONObject(i));
        return batch;
    }
    void acknowledge(JSONArray batch, String successKey, long now) throws Exception {
        Set<Long> confirmed = new HashSet<>();
        for (int i = 0; i < batch.length(); i++) confirmed.add(batch.getJSONObject(i).getLong("captura_timestamp"));
        JSONArray saved = read(), next = new JSONArray();
        for (int i = 0; i < saved.length(); i++) {
            JSONObject sample = saved.getJSONObject(i);
            if (!confirmed.contains(sample.getLong("captura_timestamp"))) next.put(sample);
        }
        if (!prefs.edit().putString(key, next.toString()).putLong(successKey, now).commit()) throw new IOException("No se pudo confirmar el envío de ubicaciones.");
    }
}
