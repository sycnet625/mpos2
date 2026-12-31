package net.palweb.reservas;

import java.util.Arrays;

public final class ReservationStatusTest {
    private static void day(String expected, String... states) {
        String actual=ReservationStatus.dayState(Arrays.asList(states));
        if (!expected.equals(actual)) throw new AssertionError(Arrays.toString(states)+": "+actual);
    }
    private static void options(String state, String... expected) {
        if (!Arrays.equals(expected,ReservationStatus.available(state,true))) throw new AssertionError(state);
    }
    public static void main(String[] args) {
        day("");
        day("PENDIENTE","PENDIENTE","PENDIENTE");
        day("CONFIRMADO","PENDIENTE","CONFIRMADO");
        day("CONFIRMADO","PENDIENTE","EN_PREPARACION","CANCELADO");
        day("CONFIRMADO","PENDIENTE","ENTREGADO");
        day("LISTO","LISTO","ENTREGADO");
        day("LISTO","LISTO","LISTO");
        day("CONFIRMADO","LISTO","CONFIRMADO");
        day("CONFIRMADO","EN_CAMINO");
        day("ENTREGADO","ENTREGADO","COMPLETADO");
        day("ENTREGADO","ENTREGADO","CANCELADO");
        day("CANCELADO","CANCELADO","ANULADA");
        options("PENDIENTE","CONFIRMADO","ENTREGADO","CANCELADO");
        options("CONFIRMADO","EN_PREPARACION","ENTREGADO","CANCELADO");
        options("EN_PREPARACION","LISTO","ENTREGADO","CANCELADO");
        options("LISTO","EN_CAMINO","ENTREGADO","CANCELADO");
        options("EN_CAMINO","ENTREGADO","CANCELADO");
        options("ENTREGADO"); options("CANCELADO");
        if (!Arrays.asList(ReservationStatus.available("CONFIRMADO",false)).contains("ENTREGADO")) throw new AssertionError("Entrega de reserva habitual no disponible");
        System.out.println("OK: colores de días vacíos, pendientes, mixtos, completados y cancelados; transiciones de estados.");
    }
}
