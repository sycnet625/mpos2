package net.palweb.reservas;

import android.Manifest;
import android.content.Context;
import android.content.Intent;
import android.content.IntentFilter;
import android.content.pm.PackageManager;
import android.location.LocationManager;
import android.net.ConnectivityManager;
import android.net.Network;
import android.net.NetworkCapabilities;
import android.os.BatteryManager;
import android.os.Build;
import org.json.JSONObject;

final class DeviceDiagnostics {
    static boolean connected(Context context) {
        ConnectivityManager manager=(ConnectivityManager)context.getSystemService(Context.CONNECTIVITY_SERVICE);
        if(manager==null) return false;
        Network active=manager.getActiveNetwork(); NetworkCapabilities caps=active==null?null:manager.getNetworkCapabilities(active);
        return caps!=null && caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET);
    }
    static JSONObject collect(Context context,Api api) throws Exception {
        JSONObject data=new JSONObject();
        Intent battery=context.registerReceiver(null,new IntentFilter(Intent.ACTION_BATTERY_CHANGED));
        if(battery!=null) {
            int level=battery.getIntExtra(BatteryManager.EXTRA_LEVEL,-1), scale=battery.getIntExtra(BatteryManager.EXTRA_SCALE,100);
            if(level>=0 && scale>0) data.put("bateria",Math.round(level*100.0/scale));
            int status=battery.getIntExtra(BatteryManager.EXTRA_STATUS,-1);
            data.put("cargando",status==BatteryManager.BATTERY_STATUS_CHARGING || status==BatteryManager.BATTERY_STATUS_FULL);
        }
        String network="sin_red"; boolean internet=false;
        ConnectivityManager manager=(ConnectivityManager)context.getSystemService(Context.CONNECTIVITY_SERVICE);
        if(manager!=null) {
            Network active=manager.getActiveNetwork(); NetworkCapabilities caps=active==null?null:manager.getNetworkCapabilities(active);
            if(caps!=null) {
                internet=caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_VALIDATED);
                network=caps.hasTransport(NetworkCapabilities.TRANSPORT_WIFI)?"wifi":caps.hasTransport(NetworkCapabilities.TRANSPORT_CELLULAR)?"movil":caps.hasTransport(NetworkCapabilities.TRANSPORT_ETHERNET)?"ethernet":"otra";
            }
        }
        data.put("red",network).put("internet",internet);
        boolean fine=context.checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION)==PackageManager.PERMISSION_GRANTED;
        data.put("permiso_ubicacion",fine?"precisa":DeviceTelemetry.locationGranted(context)?"aproximada":"sin_permiso");
        data.put("ubicacion_fondo",DeviceTelemetry.backgroundGranted(context));
        LocationManager location=(LocationManager)context.getSystemService(Context.LOCATION_SERVICE);
        boolean gps=false; if(location!=null) try { gps=location.isProviderEnabled(LocationManager.GPS_PROVIDER); } catch(Exception ignored) {}
        data.put("gps_activo",gps).put("notificaciones",Build.VERSION.SDK_INT<33 || context.checkSelfPermission("android.permission.POST_NOTIFICATIONS")==PackageManager.PERMISSION_GRANTED);
        data.put("pendientes",api.local().count(api.scope(),""));
        data.put("conflictos",api.local().count(api.scope(),"conflicto"));
        data.put("errores",api.local().count(api.scope(),"error"));
        data.put("ultimo_contacto",api.lastContact()/1000).put("ultima_sincronizacion",api.lastSync()/1000).put("error_sync",api.lastError());
        return data;
    }
}
