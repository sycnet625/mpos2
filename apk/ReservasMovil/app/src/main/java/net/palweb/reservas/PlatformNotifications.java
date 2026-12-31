package net.palweb.reservas;

import android.app.*;
import android.content.*;
import android.content.pm.PackageManager;
import android.os.Build;
import org.json.*;
import java.util.*;

// Suscripción nativa mediante el servicio existente; cada cuenta y terminal conserva su cursor.
final class PlatformNotifications {
    static final String CHANNEL="eventos_palweb";
    private static SharedPreferences prefs(Context c) { return c.getSharedPreferences("eventos_palweb",0); }
    static boolean enabled(Context c,Api api) { return prefs(c).getBoolean("activa:"+api.scope(),true); }
    static Set<String> selected(Context c,Api api) {
        Set<String> defaults=new HashSet<>(Arrays.asList("reservation_new","reservation_manual_created","reservation_web_new",
            "reservation_no_stock","payment_transfer_pending","cake_builder_new","web_order_new","bot_new_reservation","bot_reservation_no_stock"));
        return new HashSet<>(prefs(c).getStringSet("eventos:"+api.scope(),defaults));
    }
    static LinkedHashMap<String,String> catalog(Context c,Api api) {
        LinkedHashMap<String,String> result=new LinkedHashMap<>();
        String[][] defaults={
            {"purchase_new","Venta en el POS"},{"reservation_new","Nueva reserva"},{"reservation_manual_created","Reserva manual"},
            {"reservation_web_new","Reserva web"},{"reservation_no_stock","Reserva sin stock"},{"payment_transfer_pending","Transferencia pendiente"},
            {"self_order_new","Autopedido"},{"shop_client_new","Nuevo cliente web"},
            {"bot_new_client","Nuevo cliente del bot"},{"bot_campaign_created","Campaña del bot creada"},
            {"bot_first_reply_new_client","Primer mensaje a cliente del bot"},{"bot_new_reservation","Reserva del bot"},
            {"bot_reservation_no_stock","Reserva del bot sin stock"},{"bot_campaign_failed","Campaña del bot fallida"},
            {"bot_campaign_scheduler_queued","Campaña programada en cola"},{"cash_session_opened","Apertura de caja"},
            {"cash_session_closed","Cierre de caja"},{"web_order_new","Pedido web"},{"kitchen_new_ticket","Comanda de cocina"},
            {"cake_builder_new","Pedido de cakes o dulces"},{"__sin_evento__","Avisos sin clasificar y pruebas"}};
        for(String[] item:defaults) result.put(item[0],item[1]);
        try {
            JSONObject cached=new JSONObject(prefs(c).getString("catalogo:"+api.scope(),"{}"));
            Iterator<String> keys=cached.keys(); while(keys.hasNext()) { String key=keys.next(); result.put(key,cached.getString(key)); }
        } catch(JSONException ignored) {}
        for(String key:selected(c,api)) if(!result.containsKey(key)) result.put(key,key);
        return result;
    }
    static void refreshCatalog(Context c,Api api) throws Exception {
        String scope=api.scope(); JSONObject response=api.query("notificaciones_catalogo",new JSONObject());
        synchronized(Api.AUTH_LOCK) {
            if(api.hasAccess() && scope.equals(api.scope())) prefs(c).edit().putString("catalogo:"+scope,response.getJSONObject("eventos").toString()).commit();
        }
    }
    static void save(Context c,Api api,boolean active,Set<String> events) {
        synchronized(Api.AUTH_LOCK) {
            String scope=api.scope();
            if(active==enabled(c,api) && events.equals(selected(c,api))) return;
            prefs(c).edit().putBoolean("activa:"+scope,active).putStringSet("eventos:"+scope,new HashSet<>(events))
                .putLong("revision:"+scope,prefs(c).getLong("revision:"+scope,0)+1).remove("cursor:"+scope).commit();
        }
    }
    private static String terminal(Context c) {
        SharedPreferences p=c.getSharedPreferences("registro_terminal",0);
        String id=p.getString("id",""); if(id.isEmpty()) { id=UUID.randomUUID().toString(); p.edit().putString("id",id).commit(); } return id;
    }
    static void unsubscribe(Context c,Api api) {
        try { api.query("notificaciones",new JSONObject().put("terminal_id",terminal(c)).put("nombre",Build.MANUFACTURER+" "+Build.MODEL)
            .put("activa",false).put("eventos",new JSONArray())); } catch(Exception ignored) {}
    }
    static boolean allowed(Context c) {
        if(Build.VERSION.SDK_INT>=33 && c.checkSelfPermission("android.permission.POST_NOTIFICATIONS")!=PackageManager.PERMISSION_GRANTED) return false;
        NotificationManager nm=c.getSystemService(NotificationManager.class);
        if(nm==null || (Build.VERSION.SDK_INT>=24 && !nm.areNotificationsEnabled())) return false;
        if(Build.VERSION.SDK_INT>=26) {
            NotificationChannel channel=nm.getNotificationChannel(CHANNEL);
            if(channel!=null && channel.getImportance()==NotificationManager.IMPORTANCE_NONE) return false;
        }
        return true;
    }
    static synchronized void check(Context c,Api api) throws Exception {
        String scope=api.scope(); long generation=api.authGeneration();
        SharedPreferences p=prefs(c); long revision=p.getLong("revision:"+scope,0);
        boolean active=enabled(c,api) && allowed(c);
        JSONObject body=new JSONObject().put("terminal_id",terminal(c)).put("nombre",Build.MANUFACTURER+" "+Build.MODEL)
            .put("activa",active).put("eventos",new JSONArray(selected(c,api)));
        if(p.contains("cursor:"+scope)) body.put("cursor",p.getLong("cursor:"+scope,0));
        JSONObject response=api.query("notificaciones",body);
        synchronized(Api.AUTH_LOCK) {
            if(!api.hasAccess() || !scope.equals(api.scope()) || generation!=api.authGeneration()
                || revision!=p.getLong("revision:"+scope,0)) return;
            JSONArray rows=response.getJSONArray("notificaciones");
            for(int i=0;i<rows.length();i++) {
                if(Thread.currentThread().isInterrupted()) throw new InterruptedException("Avisos interrumpidos por Android.");
                JSONObject row=rows.getJSONObject(i);
                if(!allowed(c)) return;
                show(c,scope,row);
                // Un ID estable reemplaza el aviso si el proceso termina antes de guardar el cursor.
                if(!p.edit().putLong("cursor:"+scope,row.getLong("id")).commit()) throw new java.io.IOException("No se pudo guardar el último aviso.");
            }
            p.edit().putLong("cursor:"+scope,response.getLong("cursor")).commit();
            p.edit().putString("error:"+scope,"").apply();
        }
    }
    static void error(Context c,Api api,Exception e) { prefs(c).edit().putString("error:"+api.scope(),"No se pudieron consultar los eventos. Se reintentará.").apply(); }
    static String status(Context c,Api api) { return prefs(c).getString("error:"+api.scope(),""); }
    private static void show(Context c,String scope,JSONObject row) throws JSONException {
        NotificationManager nm=c.getSystemService(NotificationManager.class);
        if(Build.VERSION.SDK_INT>=26) nm.createNotificationChannel(new NotificationChannel(CHANNEL,"Eventos de PalWeb",NotificationManager.IMPORTANCE_DEFAULT));
        PendingIntent pi=PendingIntent.getActivity(c,0,new Intent(c,MainActivity.class),PendingIntent.FLAG_UPDATE_CURRENT|PendingIntent.FLAG_IMMUTABLE);
        Notification.Builder b=Build.VERSION.SDK_INT>=26?new Notification.Builder(c,CHANNEL):new Notification.Builder(c);
        String text=row.optString("cuerpo","");
        nm.notify("palweb:"+scope,row.getInt("id"),b.setSmallIcon(android.R.drawable.ic_menu_my_calendar)
            .setContentTitle(row.getString("titulo")).setContentText(text).setStyle(new Notification.BigTextStyle().bigText(text))
            .setContentIntent(pi).setVisibility(Notification.VISIBILITY_PRIVATE).setOnlyAlertOnce(true).setAutoCancel(true).build());
    }
}
