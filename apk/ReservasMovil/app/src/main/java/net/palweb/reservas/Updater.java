package net.palweb.reservas;

import android.content.*;
import android.app.*;
import android.content.pm.PackageInfo;
import android.os.Build;
import org.json.JSONObject;
import java.io.*;
import java.net.HttpURLConnection;
import java.net.URL;
import java.security.MessageDigest;

final class Updater {
    private final Context context;
    private final Api api;
    Updater(Context c) { context=c.getApplicationContext(); api=new Api(context); }
    JSONObject check() throws Exception {
        JSONObject info=new JSONObject(api.request("reservas_movil_version.php",null));
        int version=info.getInt("version_code");
        long size=info.getLong("size");
        if(version<1 || size<1 || size>100L*1024*1024 || !info.getString("sha256").matches("[0-9a-f]{64}")) throw new IOException("Información de actualización inválida.");
        return info;
    }
    int currentVersion() throws Exception {
        PackageInfo p=context.getPackageManager().getPackageInfo(context.getPackageName(),0);
        return Build.VERSION.SDK_INT>=28?(int)p.getLongVersionCode():p.versionCode;
    }
    boolean ready(JSONObject info) throws Exception {
        File target=new File(context.getCacheDir(),"actualizacion.apk");
        if(!target.isFile() || target.length()!=info.getLong("size")) return false;
        MessageDigest hash=MessageDigest.getInstance("SHA-256");
        try(InputStream input=new FileInputStream(target)) {
            byte[] buffer=new byte[8192]; int count;
            while((count=input.read(buffer))!=-1) hash.update(buffer,0,count);
        }
        StringBuilder digest=new StringBuilder();
        for(byte b:hash.digest()) digest.append(String.format(java.util.Locale.US,"%02x",b&255));
        return digest.toString().equals(info.getString("sha256"));
    }
    static synchronized void automatic(Context c) throws Exception {
        SharedPreferences p=c.getSharedPreferences("actualizaciones",0);
        long now=System.currentTimeMillis();
        if(!p.getBoolean("auto",true)||now-p.getLong("comprobada",0)<21600000L) return;
        Updater updater=new Updater(c);
        JSONObject info=updater.check();
        if(info.getInt("version_code")>updater.currentVersion()) {
            updater.download(info);
            if(!p.getBoolean("auto",true)) return;
            p.edit().putString("lista",info.toString()).apply();
            if(Build.VERSION.SDK_INT<33 || c.checkSelfPermission("android.permission.POST_NOTIFICATIONS")==android.content.pm.PackageManager.PERMISSION_GRANTED) {
                NotificationManager nm=c.getSystemService(NotificationManager.class);
                if(Build.VERSION.SDK_INT>=26) nm.createNotificationChannel(new NotificationChannel("actualizar","Actualizaciones",NotificationManager.IMPORTANCE_DEFAULT));
                Notification.Builder n=Build.VERSION.SDK_INT>=26?new Notification.Builder(c,"actualizar"):new Notification.Builder(c);
                PendingIntent pi=PendingIntent.getActivity(c,4705,new Intent(c,MainActivity.class).putExtra("actualizar",true),PendingIntent.FLAG_IMMUTABLE|PendingIntent.FLAG_UPDATE_CURRENT);
                nm.notify(4705,n.setSmallIcon(android.R.drawable.stat_sys_download_done).setContentTitle("Reservas "+info.optString("version_name")+" lista")
                    .setContentText("Toca para revisar e instalar").setContentIntent(pi).setOnlyAlertOnce(true).setAutoCancel(true).build());
            }
        } else p.edit().remove("lista").apply();
        p.edit().putLong("comprobada",now).apply();
    }
    void download(JSONObject info) throws Exception {
        synchronized(Updater.class) {
            if(info.getInt("version_code")<=currentVersion()) throw new IOException("Ya está actualizada.");
            if(!ready(info)) fetch(info);
        }
    }
    private void fetch(JSONObject info) throws Exception {
        File partial=new File(context.getCacheDir(),"actualizacion-descarga.apk"), target=new File(context.getCacheDir(),"actualizacion.apk");
        HttpURLConnection c=(HttpURLConnection)new URL(api.base()+"res.apk").openConnection();
        c.setConnectTimeout(15000); c.setReadTimeout(30000); c.setInstanceFollowRedirects(false);
        if(c.getResponseCode()!=200) throw new IOException("No se pudo descargar la actualización.");
        long expected=info.getLong("size"), total=0; MessageDigest hash=MessageDigest.getInstance("SHA-256");
        try (InputStream in=c.getInputStream(); OutputStream out=new FileOutputStream(partial)) {
            byte[] buf=new byte[8192]; int n;
            while((n=in.read(buf))!=-1) { total+=n; if(total>expected) throw new IOException("Tamaño de actualización incorrecto."); hash.update(buf,0,n); out.write(buf,0,n); }
        } catch(Exception e) { partial.delete(); throw e; } finally { c.disconnect(); }
        StringBuilder digest=new StringBuilder(); for(byte b:hash.digest()) digest.append(String.format(java.util.Locale.US,"%02x",b & 255));
        if(total!=expected || !digest.toString().equals(info.getString("sha256"))) { partial.delete(); throw new IOException("La descarga no superó la comprobación de integridad."); }
        PackageInfo apk=context.getPackageManager().getPackageArchiveInfo(partial.getAbsolutePath(),0);
        long version=apk==null?0:(Build.VERSION.SDK_INT>=28?apk.getLongVersionCode():apk.versionCode);
        if(apk==null || !context.getPackageName().equals(apk.packageName) || version!=info.getInt("version_code") || version<=currentVersion()) { partial.delete(); throw new IOException("El APK no corresponde a una versión nueva de esta aplicación."); }
        if(!partial.renameTo(target)) { partial.delete(); throw new IOException("No se pudo guardar la actualización."); }
    }
}
