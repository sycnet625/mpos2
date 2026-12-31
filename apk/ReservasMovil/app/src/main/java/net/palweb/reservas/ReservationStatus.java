package net.palweb.reservas;

import java.util.ArrayList;
import java.util.Arrays;
import java.util.List;
import java.util.Locale;

final class ReservationStatus {
    static String normalize(String value) {
        String state = value == null ? "" : value.trim().toUpperCase(Locale.ROOT);
        if (state.isEmpty() || state.equals("NULL")) return "PENDIENTE";
        if (Arrays.asList("COMPLETADO", "COMPLETADA", "FINALIZADO", "FINALIZADA").contains(state)) return "ENTREGADO";
        if (Arrays.asList("ANULADO", "ANULADA").contains(state)) return "CANCELADO";
        return state;
    }

    static String[] available(String current, boolean cake) {
        String state = normalize(current);
        if (state.equals("CANCELADO") || state.equals("ENTREGADO")) return new String[0];
        if (!cake) {
            List<String> states = new ArrayList<>(Arrays.asList("PENDIENTE", "CONFIRMADO", "EN_PREPARACION", "LISTO", "EN_CAMINO", "ENTREGADO", "CANCELADO"));
            states.remove(state);
            return states.toArray(new String[0]);
        }
        switch (state) {
            case "PENDIENTE": return new String[]{"CONFIRMADO", "ENTREGADO", "CANCELADO"};
            case "CONFIRMADO": return new String[]{"EN_PREPARACION", "ENTREGADO", "CANCELADO"};
            case "EN_PREPARACION": return new String[]{"LISTO", "ENTREGADO", "CANCELADO"};
            case "LISTO": return new String[]{"EN_CAMINO", "ENTREGADO", "CANCELADO"};
            case "EN_CAMINO": return new String[]{"ENTREGADO", "CANCELADO"};
            default: return new String[0];
        }
    }

    // Los días mixtos conservan el azul hasta que todas las reservas activas terminen.
    static String dayState(List<String> states) {
        boolean pending = false, active = false, delivered = false, cancelled = false, ready = false;
        for (String value : states) {
            switch (normalize(value)) {
                case "PENDIENTE": pending = true; break;
                case "LISTO": ready = true; break;
                case "ENTREGADO": delivered = true; break;
                case "CANCELADO": cancelled = true; break;
                default: active = true;
            }
        }
        if (active || (pending && (delivered || cancelled || ready))) return "CONFIRMADO";
        if (ready) return "LISTO";
        if (pending) return "PENDIENTE";
        if (delivered) return "ENTREGADO";
        if (cancelled) return "CANCELADO";
        return "";
    }

    static String label(String value) {
        switch (normalize(value)) {
            case "PENDIENTE": return "Pendiente";
            case "CONFIRMADO": return "Confirmada";
            case "EN_PREPARACION": return "En preparación";
            case "LISTO": return "Lista";
            case "EN_CAMINO": return "En camino";
            case "ENTREGADO": return "Completada / entregada";
            case "CANCELADO": return "Cancelada";
            default: return value;
        }
    }
}
