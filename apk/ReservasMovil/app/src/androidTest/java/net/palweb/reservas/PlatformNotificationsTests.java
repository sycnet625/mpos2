package net.palweb.reservas;

import android.content.Context;
import java.util.*;

final class PlatformNotificationsTests {
    private static void check(boolean value,String message) { if(!value) throw new AssertionError(message); }
    static void run(Context c) throws Exception {
        c.getSharedPreferences("eventos_palweb",0).edit().clear().commit();
        Api api=new Api(c);
        c.getSharedPreferences("reservas",0).edit().putString("contexto","10:6:3").commit();
        check(PlatformNotifications.enabled(c,api),"No inscribió la APK por defecto");
        check(!PlatformNotifications.selected(c,api).contains("purchase_new"),"Activó ventas sin selección");
        Set<String> events=new HashSet<>(Arrays.asList("cash_session_closed","kitchen_new_ticket"));
        PlatformNotifications.save(c,api,true,events);
        events.clear();
        check(PlatformNotifications.selected(c,api).size()==2,"Las preferencias no copiaron la selección");
        check(PlatformNotifications.catalog(c,api).containsKey("kitchen_new_ticket"),"Falta el evento de cocina");
        c.getSharedPreferences("reservas",0).edit().putString("contexto","10:7:3").commit();
        check(!PlatformNotifications.selected(c,api).contains("cash_session_closed"),"Mezcló selecciones de sucursales");
        c.getSharedPreferences("reservas",0).edit().putString("contexto","10:6:3").commit();
        check(PlatformNotifications.selected(c,api).contains("cash_session_closed"),"Perdió las preferencias al volver");
        PlatformNotifications.save(c,api,false,Collections.emptySet());
        check(!PlatformNotifications.enabled(c,api) && PlatformNotifications.selected(c,api).isEmpty(),"No desactivó la suscripción");
        api.local().close();
        c.getSharedPreferences("eventos_palweb",0).edit().clear().commit();
    }
}
