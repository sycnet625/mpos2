package net.palweb.reservas;

import android.Manifest;
import android.content.Context;
import android.content.Intent;
import android.content.IntentFilter;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.location.Location;
import android.os.Build;
import android.os.BatteryManager;
import android.provider.Settings;
import org.json.JSONObject;
import org.json.JSONArray;
import java.util.Calendar;
import java.util.UUID;

final class DeviceTelemetry {
    static boolean enabled(Context c) { return c.getSharedPreferences("ajustes",0).getBoolean("registro_terminal",true); }
    static boolean locationGranted(Context c) { return c.checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION)==PackageManager.PERMISSION_GRANTED || c.checkSelfPermission(Manifest.permission.ACCESS_COARSE_LOCATION)==PackageManager.PERMISSION_GRANTED; }
    static boolean backgroundGranted(Context c) { return Build.VERSION.SDK_INT<29 || c.checkSelfPermission(Manifest.permission.ACCESS_BACKGROUND_LOCATION)==PackageManager.PERMISSION_GRANTED; }
    static int batteryLevel(Context c) {
        Intent battery=c.registerReceiver(null,new IntentFilter(Intent.ACTION_BATTERY_CHANGED));
        if(battery==null) return -1;
        int level=battery.getIntExtra(BatteryManager.EXTRA_LEVEL,-1), scale=battery.getIntExtra(BatteryManager.EXTRA_SCALE,100);
        return level>=0 && scale>0 ? (int)Math.round(level*100.0/scale) : -1;
    }
    static long nextDelay(Context c,Api api) {
        long now=System.currentTimeMillis();
        SharedPreferences prefs=c.getSharedPreferences("registro_terminal",0);
        String scope=api.scope();
        int battery=batteryLevel(c);
        long capture=TelemetryPolicy.captureInterval(battery,TelemetryMotion.stationary(prefs,scope,now));
        long wait=TelemetryPolicy.remaining(now,prefs.getLong("captura:"+scope,0),capture);
        if(DeviceDiagnostics.connected(c)) {
            long upload=TelemetryPolicy.uploadInterval(battery,Calendar.getInstance().get(Calendar.HOUR_OF_DAY));
            wait=Math.min(wait,TelemetryPolicy.remaining(now,prefs.getLong("intento:"+scope,0),upload));
        }
        return Math.max(TelemetryPolicy.MINUTE,wait);
    }
    static synchronized void report(Context c,Api api) throws Exception {
        if(Thread.currentThread().isInterrupted()) throw new InterruptedException("Registro de ubicación detenido.");
        if(!enabled(c) || !api.hasAccess() || api.contextId().isEmpty() || !c.getSharedPreferences("ajustes",0).getBoolean("permisos_iniciales",false)) return;
        SharedPreferences prefs=c.getSharedPreferences("registro_terminal",0);
        String scope=api.scope(), context=api.contextId();
        long generation=api.authGeneration(), now=System.currentTimeMillis();
        int battery=batteryLevel(c);
        String captureKey="captura:"+scope, attemptKey="intento:"+scope;
        TelemetryBuffer buffer=new TelemetryBuffer(prefs,scope);
        if(TelemetryPolicy.due(now,prefs.getLong(captureKey,0),TelemetryPolicy.captureInterval(battery,TelemetryMotion.stationary(prefs,scope,now)))) {
            JSONObject sample=capture(c,api,now);
            if(Thread.currentThread().isInterrupted()) throw new InterruptedException("Captura de ubicación detenida.");
            if(!enabled(c) || !api.hasAccess() || !scope.equals(api.scope()) || generation!=api.authGeneration()) return;
            buffer.append(sample,captureKey,now);
            TelemetryMotion.observe(prefs,scope,sample,now);
        }
        long interval=TelemetryPolicy.uploadInterval(battery,Calendar.getInstance().get(Calendar.HOUR_OF_DAY));
        if(!TelemetryPolicy.due(now,prefs.getLong(attemptKey,0),interval) || !DeviceDiagnostics.connected(c)) return;
        JSONArray batch=buffer.batch();
        if(Thread.currentThread().isInterrupted()) throw new InterruptedException("Envío de ubicación detenido.");
        if(batch.length()==0 || !enabled(c) || !api.hasAccess() || !scope.equals(api.scope()) || generation!=api.authGeneration()) return;
        if(!prefs.edit().putLong(attemptKey,now).commit()) return;
        // El contexto evita atribuir el búfer de otra cuenta/sucursal a la sesión actual.
        api.terminalLog(new JSONObject().put("contexto",context).put("muestras",batch));
        buffer.acknowledge(batch,"ultimo_"+api.base(),System.currentTimeMillis());
    }
    static JSONObject capture(Context c,Api api,long now) throws Exception {
        SharedPreferences prefs=c.getSharedPreferences("registro_terminal",0);
        String id=prefs.getString("id","");
        if(id.isEmpty()) { id=UUID.randomUUID().toString(); prefs.edit().putString("id",id).commit(); }
        String name="";
        try { name=Settings.Global.getString(c.getContentResolver(),"device_name"); } catch(Exception ignored) {}
        if(name==null || name.trim().isEmpty()) name=Build.MANUFACTURER+" "+Build.MODEL;
        JSONObject data=new JSONObject().put("terminal_id",id).put("nombre",name).put("modelo",Build.MANUFACTURER+" "+Build.MODEL)
            .put("android",Build.VERSION.RELEASE).put("app_version",c.getPackageManager().getPackageInfo(c.getPackageName(),0).versionName);
        data.put("captura_timestamp",now/1000);
        TelemetryLocation.Result result=TelemetryLocation.current(c);
        Location location=result.location;
        String state=result.state;
        if(location!=null) {
            state=now-location.getTime()<=600000?"actual":"ultima_conocida";
            data.put("latitud",location.getLatitude()).put("longitud",location.getLongitude()).put("precision_m",location.hasAccuracy()?location.getAccuracy():JSONObject.NULL).put("ubicacion_timestamp",location.getTime()/1000);
        }
        return data.put("ubicacion_estado",state).put("diagnostico",DeviceDiagnostics.collect(c,api));
    }
}
