package net.palweb.reservas;

import java.util.*;
import org.json.*;

public class DesignRouteTest {
    public static void main(String[] args) throws Exception {
        Scanner scan=new Scanner(System.in,"UTF-8");
        JSONObject options=new JSONObject(scan.nextLine());
        int count=0;
        while(scan.hasNextLine()) {
            JSONObject web=new JSONObject(scan.nextLine());
            JSONObject mobile=CakeDesign.quote(options,web);
            if(web.getInt("precio")!=mobile.getInt("precio") || !web.getString("descripcion").equals(mobile.getString("descripcion"))) throw new AssertionError(web.toString());
            count++;
        }
        if(count<100) throw new AssertionError();
        JSONObject origin=new JSONObject().put("lat",23).put("lon",-82);
        JSONObject near=new JSONObject().put("lat",23.01).put("lon",-82).put("fecha_reserva","2026-12-25 10:30:00");
        JSONObject far=new JSONObject().put("lat",23.2).put("lon",-82).put("fecha_reserva","2026-12-25 10:10:00");
        JSONObject later=new JSONObject().put("lat",23).put("lon",-82).put("fecha_reserva","2026-12-25 11:00:00");
        JSONObject missing=new JSONObject().put("fecha_reserva","2026-12-25 11:10:00");
        List<JSONObject> route=RouteOrder.plan(new JSONArray(Arrays.asList(far,later,missing,near)),origin,true);
        if(!route.equals(Arrays.asList(near,far,later,missing))) throw new AssertionError(route.toString());
        System.out.println(count+" precios y descripciones coinciden con PHP. Orden, horarios y puntos ausentes correctos.");
    }
}
