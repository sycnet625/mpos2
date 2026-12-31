package net.palweb.reservas;

import android.content.SharedPreferences;
import org.json.JSONObject;

// La inmovilidad requiere posiciones recientes y precisas; la falta de GPS no la confirma.
final class TelemetryMotion {
    private static String key(String scope) { return "movimiento:" + scope; }
    static synchronized boolean stationary(SharedPreferences prefs, String scope, long now) {
        try {
            JSONObject state = new JSONObject(prefs.getString(key(scope), "{}"));
            long since = state.optLong("desde", 0), last = state.optLong("ultima", 0);
            return since > 0 && now >= last && now - last <= 20 * TelemetryPolicy.MINUTE
                && last - since >= 10 * TelemetryPolicy.MINUTE && state.optInt("muestras", 0) >= 3;
        } catch (Exception ignored) { return false; }
    }
    static synchronized void moving(SharedPreferences prefs, String scope) { prefs.edit().putString(key(scope), "{}").apply(); }
    static synchronized void observe(SharedPreferences prefs, String scope, JSONObject sample, long now) throws Exception {
        long timestamp = sample.optLong("ubicacion_timestamp", 0) * 1000;
        double accuracy = sample.optDouble("precision_m", Double.POSITIVE_INFINITY);
        if (!sample.has("latitud") || Double.isNaN(accuracy) || Double.isInfinite(accuracy) || accuracy > 100 || timestamp > now + 30000 || now - timestamp > 120000) {
            moving(prefs, scope);
            return;
        }
        JSONObject state = new JSONObject(prefs.getString(key(scope), "{}"));
        if (timestamp <= state.optLong("gps", 0)) return; // Una posición repetida no confirma inmovilidad.
        double lat = sample.getDouble("latitud"), lon = sample.getDouble("longitud");
        double distance = distance(lat, lon, state.optDouble("lat", lat), state.optDouble("lon", lon));
        boolean reset = !state.has("desde") || now < state.optLong("ultima")
            || now - state.optLong("ultima") > 20 * TelemetryPolicy.MINUTE
            || distance > Math.max(75, accuracy + state.optDouble("precision", 0));
        if (reset) state = new JSONObject().put("desde", now).put("lat", lat).put("lon", lon).put("precision", accuracy).put("muestras", 0);
        state.put("ultima", now).put("gps", timestamp).put("muestras", state.optInt("muestras") + 1);
        prefs.edit().putString(key(scope), state.toString()).apply();
    }
    static double distance(double lat1, double lon1, double lat2, double lon2) {
        double dlat = Math.toRadians(lat2 - lat1), dlon = Math.toRadians(lon2 - lon1);
        double a = Math.pow(Math.sin(dlat / 2), 2) + Math.cos(Math.toRadians(lat1)) * Math.cos(Math.toRadians(lat2)) * Math.pow(Math.sin(dlon / 2), 2);
        return 6371000 * 2 * Math.asin(Math.sqrt(Math.min(1, a)));
    }
}
