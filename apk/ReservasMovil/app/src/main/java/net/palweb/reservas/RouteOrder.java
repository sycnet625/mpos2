package net.palweb.reservas;

import java.util.*;
import org.json.*;

final class RouteOrder {
    static boolean located(JSONObject row) {
        return !row.isNull("lat") && !row.isNull("lon") && Math.abs(row.optDouble("lat"))<=90 && Math.abs(row.optDouble("lon"))<=180;
    }
    static double distance(JSONObject origin,JSONObject row) {
        if(!located(row)) return Double.POSITIVE_INFINITY;
        if(origin==null) return 0;
        double y=Math.toRadians(row.optDouble("lat")-origin.optDouble("lat"));
        double x=Math.toRadians(row.optDouble("lon")-origin.optDouble("lon"));
        double h=Math.pow(Math.sin(y/2),2)+Math.cos(Math.toRadians(row.optDouble("lat")))*Math.cos(Math.toRadians(origin.optDouble("lat")))*Math.pow(Math.sin(x/2),2);
        return 12742*Math.asin(Math.sqrt(Math.min(1,h)));
    }
    // Se conservan las franjas horarias y se elige la parada más próxima dentro de cada franja.
    static List<JSONObject> plan(JSONArray stops,JSONObject origin,boolean optimize) {
        List<JSONObject> remaining=new ArrayList<>(),route=new ArrayList<>();
        for(int i=0;i<stops.length();i++) remaining.add(stops.optJSONObject(i));
        Collections.sort(remaining,(a,b)->a.optString("fecha_reserva").compareTo(b.optString("fecha_reserva")));
        if(!optimize) return remaining;
        while(!remaining.isEmpty()) {
            JSONObject best=remaining.get(0);
            String slot=best.optString("fecha_reserva").substring(0,13);
            for(JSONObject candidate:remaining) {
                if(!candidate.optString("fecha_reserva").startsWith(slot)) break;
                if(distance(origin,candidate)<distance(origin,best)) best=candidate;
            }
            remaining.remove(best); route.add(best);
            if(located(best)) origin=best;
        }
        return route;
    }
}
