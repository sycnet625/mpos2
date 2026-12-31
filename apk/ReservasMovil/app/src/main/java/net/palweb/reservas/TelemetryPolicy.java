package net.palweb.reservas;

// Intervalos de ubicación; las consultas de reservas conservan su frecuencia propia.
final class TelemetryPolicy {
    static final long MINUTE = 60000L;
    static long captureInterval(int battery) {
        if (battery >= 0 && battery <= 10) return 120 * MINUTE;
        if (battery >= 0 && battery <= 20) return 60 * MINUTE;
        return 5 * MINUTE;
    }
    static long captureInterval(int battery, boolean stationary) {
        return Math.max(captureInterval(battery), (stationary ? 15 : 5) * MINUTE);
    }
    static long uploadInterval(int battery, int hour) {
        long interval = captureInterval(battery);
        return Math.max(interval, (hour >= 1 && hour < 6 ? 60 : 20) * MINUTE);
    }
    static boolean due(long now, long previous, long interval) {
        return previous <= 0 || now < previous || now - previous >= interval;
    }
    static long remaining(long now, long previous, long interval) {
        return due(now, previous, interval) ? 0 : interval - (now - previous);
    }
}
