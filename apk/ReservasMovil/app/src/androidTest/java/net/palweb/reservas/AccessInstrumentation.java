package net.palweb.reservas;

import android.app.Instrumentation;
import android.content.Context;
import android.content.ContextWrapper;
import android.content.SharedPreferences;
import android.os.Bundle;
import android.database.sqlite.SQLiteDatabase;
import android.database.DatabaseErrorHandler;
import java.io.IOException;

// Pruebas aisladas: usa preferencias propias y respuestas simuladas; no consulta el servidor.
public class AccessInstrumentation extends Instrumentation {
    @Override public void onCreate(Bundle arguments) { super.onCreate(arguments); start(); }
    private static void check(boolean value,String message) { if(!value) throw new AssertionError(message); }
    @Override public void onStart() {
        Bundle result=new Bundle();
        Context context=new ContextWrapper(getTargetContext()) {
            @Override public SharedPreferences getSharedPreferences(String name,int mode) { return super.getSharedPreferences("prueba_acceso_"+name,mode); }
            @Override public SQLiteDatabase openOrCreateDatabase(String name,int mode,SQLiteDatabase.CursorFactory factory) { return super.openOrCreateDatabase("prueba_acceso_"+name,mode,factory); }
            @Override public SQLiteDatabase openOrCreateDatabase(String name,int mode,SQLiteDatabase.CursorFactory factory,DatabaseErrorHandler handler) { return super.openOrCreateDatabase("prueba_acceso_"+name,mode,factory,handler); }
            @Override public boolean deleteDatabase(String name) { return super.deleteDatabase("prueba_acceso_"+name); }
        };
        try {
            context.deleteDatabase("reservas_trabajo_local.db");
            for(String name:new String[]{"reservas","reservas_cache","acceso_seguro","ajustes"}) context.getSharedPreferences(name,0).edit().clear().commit();
            check(DeviceTelemetry.enabled(context),"El registro debe estar activado por defecto");
            context.getSharedPreferences("ajustes",0).edit().putBoolean("registro_terminal",false).commit();
            check(!DeviceTelemetry.enabled(context),"No respetó la desactivación manual del registro");
            SecureStore secure=new SecureStore(context);
            secure.setPin("1234");
            check(secure.pinEnabled(),"PIN no activado");
            check(!context.getSharedPreferences("acceso_seguro",0).getString("pin","").equals("1234"),"PIN sin cifrar");
            check(!secure.checkPin("9999"),"Aceptó un PIN incorrecto");
            check(secure.checkPin("1234"),"Rechazó el PIN correcto");
            for(int i=0;i<5;i++) secure.checkPin("9999");
            check(secure.pinWaitSeconds()>0,"Falta pausa tras intentos incorrectos");
            check(!secure.checkPin("1234"),"No respetó la pausa");
            context.getSharedPreferences("acceso_seguro",0).edit().putLong("esperar_pin",0).commit();
            check(secure.checkPin("1234"),"No permitió desbloquear tras la pausa");
            secure.setPin("0000"); check(!secure.pinEnabled(),"0000 debe desactivar PIN");
            check(secure.pinConfigured(),"No guardó la configuración inicial");
            try { secure.setPin("123"); throw new AssertionError("Aceptó un PIN corto"); } catch(IllegalArgumentException expected) {}
            FakeApi api=new FakeApi(context); api.login("prueba","clave & demo");
            check(api.hasAccess(),"No guardó la sesión");
            String encrypted=context.getSharedPreferences("acceso_seguro",0).getString("credenciales","");
            check(!encrypted.contains("clave") && !encrypted.contains("prueba"),"Credenciales sin cifrar");
            FakeApi reopened=new FakeApi(context); reopened.verify();
            check(reopened.logins==0,"Pidió login al reabrir una sesión válida");
            reopened.authenticated=false; reopened.verify();
            check(reopened.logins==1,"No renovó la sesión caducada");
            reopened.verify(); check(reopened.logins==1,"Renovó una sesión válida innecesariamente");
            reopened.network=false;
            try { reopened.verify(); throw new AssertionError("Falta error de red"); } catch(IOException expected) {}
            check(reopened.hasAccess() && secure.contains("credenciales"),"La falta de red borró el acceso");
            reopened.network=true; reopened.logout();
            check(!reopened.hasAccess() && !secure.contains("credenciales"),"Salir no borró el acceso");
            reopened.authenticated=false;
            try { reopened.verify(); throw new AssertionError("Se autenticó tras Salir"); } catch(Api.SessionExpiredException expected) {}
            reopened.login("prueba","clave & demo"); reopened.authenticated=false; reopened.acceptLogin=false;
            try { reopened.verify(); throw new AssertionError("Aceptó credenciales revocadas"); } catch(Api.SessionExpiredException expected) {}
            check(!reopened.hasAccess(),"Conservó un acceso rechazado por el servidor");
            OfflineInstrumentationTests.run(context);
            PlatformNotificationsTests.run(context);
            TelemetryTests.run(context);
            result.putString("resultado","OK: PIN, 0000, pausa, cifrado, reapertura, renovación automática, desconexión, cierre de sesión y credenciales rechazadas.");
            finish(android.app.Activity.RESULT_OK,result);
        } catch(Throwable error) { result.putString("error",error.toString()); finish(android.app.Activity.RESULT_CANCELED,result); }
        finally { for(String name:new String[]{"reservas","reservas_cache","acceso_seguro","ajustes"}) context.getSharedPreferences(name,0).edit().clear().commit(); }
    }
    static class FakeApi extends Api {
        final SharedPreferences prefs;
        boolean authenticated,network=true,acceptLogin=true;
        int logins=0;
        FakeApi(Context context) { super(context); prefs=context.getSharedPreferences("reservas",0); authenticated=!prefs.getString("cookie","").isEmpty(); }
        @Override String request(String path,String post) throws Exception {
            if(!network) throw new IOException("Sin conexión");
            if(path.equals("login.php")) {
                logins++;
                authenticated=acceptLogin && "user=prueba&pass=clave+%26+demo".equals(post);
                if(authenticated) prefs.edit().putString("cookie","PHPSESSID=prueba").commit();
                return "";
            }
            if(!authenticated) throw new SessionExpiredException();
            return "{\"ok\":true,\"csrf_token\":\"prueba\",\"usuario_id\":3,\"contexto\":\"10:6:3\"}";
        }
    }
}
