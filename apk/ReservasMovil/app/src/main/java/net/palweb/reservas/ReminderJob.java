package net.palweb.reservas;

import android.app.*;
import android.app.job.*;
import android.content.*;
import android.os.Build;
import org.json.*;
import java.text.SimpleDateFormat;
import java.util.*;

public class ReminderJob extends JobService {
    static final int JOB=4702;
    private volatile int generation;
    private Thread worker;
    static void schedule(Context context) {
        TelemetryJob.schedule(context);
        JobScheduler scheduler=context.getSystemService(JobScheduler.class); if(scheduler==null) return;
        for(JobInfo existing:scheduler.getAllPendingJobs()) if(existing.getId()==JOB && existing.getExtras().getInt("revision",0)==2) return;
        android.os.PersistableBundle extras=new android.os.PersistableBundle();extras.putInt("revision",2);
        JobInfo job=new JobInfo.Builder(JOB,new ComponentName(context,ReminderJob.class))
            .setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY).setPersisted(true).setExtras(extras)
            .setBackoffCriteria(30000L,JobInfo.BACKOFF_POLICY_EXPONENTIAL).setPeriodic(15*60*1000L).build();
        scheduler.schedule(job);
    }
    @Override public boolean onStartJob(JobParameters parameters) {
        final int current=++generation;
        worker=new Thread(()->{
            boolean retry=false;
            try { check(this); } catch(InterruptedException stopped) { Thread.currentThread().interrupt();retry=true; } catch(Exception error) {retry=true;}
            if(current==generation) jobFinished(parameters,retry);
        },"reservas-sync-programada");worker.start();return true;
    }
    @Override public boolean onStopJob(JobParameters parameters) { generation++;if(worker!=null)worker.interrupt();return true; }
    @Override public void onDestroy() { generation++;if(worker!=null)worker.interrupt();super.onDestroy(); }
    private static void checkRunning() throws InterruptedException { if(Thread.currentThread().isInterrupted()) throw new InterruptedException("Sincronización interrumpida por Android."); }
    static synchronized void check(Context c) throws Exception {
        checkRunning();
        Api api = new Api(c); if(!api.hasAccess()) return;
        try {
        api.verify();
        checkRunning();
        try { PlatformNotifications.check(c,api); }
        catch(InterruptedException stopped) { throw stopped; }
        catch(Exception error) { PlatformNotifications.error(c,api,error); }
        SyncManager.flush(api);
        String catalogDate=api.local().meta(api.scope(),"catalogo_fecha");
        if(api.local().meta(api.scope(),"cakes").isEmpty() || catalogDate.isEmpty() || System.currentTimeMillis()-Long.parseLong(catalogDate)>21600000) try { api.catalog(true); } catch(Exception ignored) {}
        checkRunning();
        checkRunning();
        notifyNew(c, api);
        SharedPreferences settings=c.getSharedPreferences("ajustes", MODE_PRIVATE);
        Calendar today=Agenda.today();
        int days=settings.getInt("dias",1), hour=settings.getInt("hora",8);
        Calendar upcoming=(Calendar)today.clone(); upcoming.add(Calendar.DAY_OF_MONTH,days);
        checkRunning();
        JSONArray current=api.month(today);
        checkRunning();
        JSONArray future=today.get(Calendar.MONTH)==upcoming.get(Calendar.MONTH) && today.get(Calendar.YEAR)==upcoming.get(Calendar.YEAR)?current:api.month(upcoming);
        if(settings.getBoolean("cambios",true)) { notifyChanges(c,api,current); if(future!=current) notifyChanges(c,api,future); }
        if(settings.getBoolean("recordatorios",true) && today.get(Calendar.HOUR_OF_DAY)>=hour) {
            notifyFor(c,current,today,false);
            notifyFor(c,future,upcoming,true);
        }
        checkRunning();
        ReservationWidget.refresh(c);
        try { Updater.automatic(c); } catch(Exception ignored) {}
        } finally { api.local().close(); }
    }
    static void notifyChanges(Context c, Api api, JSONArray data) throws Exception {
        if (Build.VERSION.SDK_INT >= 33 && c.checkSelfPermission("android.permission.POST_NOTIFICATIONS") != android.content.pm.PackageManager.PERMISSION_GRANTED) return;
        SharedPreferences prefs=c.getSharedPreferences("estados", MODE_PRIVATE);
        NotificationManager nm=c.getSystemService(NotificationManager.class);
        if (Build.VERSION.SDK_INT >= 26) nm.createNotificationChannel(new NotificationChannel("reservas", "Recordatorios de reservas", NotificationManager.IMPORTANCE_DEFAULT));
        for(int i=0;i<data.length();i++) {
            checkRunning();
            JSONObject r=data.getJSONObject(i); String id=r.optString("id"), state=r.optString("estado_reserva"), key=api.base()+id;
            String snapshot=state+"|"+r.optString("fecha_reserva")+"|"+r.optString("cliente_nombre")+"|"+r.optString("total")+"|"+r.optString("abono");
            String before=prefs.getString(key, "");
            if(!before.isEmpty() && !before.equals(snapshot)) {
                PendingIntent pi=PendingIntent.getActivity(c,0,new Intent(c,MainActivity.class),PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
                Notification.Builder b=Build.VERSION.SDK_INT>=26?new Notification.Builder(c,"reservas"):new Notification.Builder(c);
                nm.notify(("estado"+key).hashCode(),b.setSmallIcon(android.R.drawable.ic_menu_my_calendar).setContentTitle("Reserva actualizada")
                    .setContentText(r.optString("cliente_nombre","Cliente")+" · "+state).setContentIntent(pi).setAutoCancel(true).build());
            }
            prefs.edit().putString(key,snapshot).apply();
        }
    }
    static void notifyNew(Context c, Api api) throws Exception {
        SharedPreferences prefs = c.getSharedPreferences("sincronizacion", MODE_PRIVATE);
        String key = "cursor_" + api.base();
        boolean initialized = prefs.contains(key);
        long cursor = prefs.getLong(key, 0);
        JSONObject response = api.newReservations(initialized ? cursor : null);
        if (!initialized) { prefs.edit().putLong(key, response.getLong("cursor")).apply(); return; }
        if (Build.VERSION.SDK_INT >= 33 && c.checkSelfPermission("android.permission.POST_NOTIFICATIONS") != android.content.pm.PackageManager.PERMISSION_GRANTED) return;
        NotificationManager nm = c.getSystemService(NotificationManager.class);
        if (Build.VERSION.SDK_INT >= 26) nm.createNotificationChannel(new NotificationChannel("reservas", "Recordatorios de reservas", NotificationManager.IMPORTANCE_DEFAULT));
        JSONArray rows = response.getJSONArray("reservas");
        for (int i = 0; i < rows.length(); i++) {
            checkRunning();
            JSONObject r = rows.getJSONObject(i);
            long id = r.getLong("id");
            String state = r.optString("estado_reserva");
            if (c.getSharedPreferences("ajustes", MODE_PRIVATE).getBoolean("nuevas",true) && !state.equalsIgnoreCase("CANCELADO") && !state.equalsIgnoreCase("ENTREGADO")) {
                PendingIntent pi = PendingIntent.getActivity(c, 0, new Intent(c, MainActivity.class), PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
                Notification.Builder b = Build.VERSION.SDK_INT >= 26 ? new Notification.Builder(c, "reservas") : new Notification.Builder(c);
                String description = r.optString("cliente_nombre", "Cliente") + " · " + r.optString("fecha_reserva", "");
                nm.notify(("nueva_" + api.base() + id).hashCode(), b.setSmallIcon(android.R.drawable.ic_menu_my_calendar).setContentTitle("Nueva reserva")
                    .setContentText(description).setStyle(new Notification.BigTextStyle().bigText(description)).setContentIntent(pi).setAutoCancel(true).build());
            }
            // Guardar por cada reserva evita avisos repetidos si se interrumpe el lote.
            prefs.edit().putLong(key, id).commit();
        }
    }
    static void notifyFor(Context c, JSONArray data, Calendar day, boolean previous) throws Exception {
        String date = new SimpleDateFormat("yyyy-MM-dd", Locale.US).format(day.getTime());
        String key = (previous ? "prev_" : "today_") + date;
        android.content.SharedPreferences prefs = c.getSharedPreferences("avisos", MODE_PRIVATE);
        Set<String> sent = new HashSet<>(prefs.getStringSet(key, Collections.emptySet()));
        NotificationManager nm = c.getSystemService(NotificationManager.class);
        if (Build.VERSION.SDK_INT >= 26) nm.createNotificationChannel(new NotificationChannel("reservas", "Recordatorios de reservas", NotificationManager.IMPORTANCE_DEFAULT));
        for (int i=0; i<data.length(); i++) {
            checkRunning();
            JSONObject r = data.getJSONObject(i);
            String state = r.optString("estado_reserva", "PENDIENTE");
            if (!r.optString("fecha_reserva").startsWith(date) || state.equalsIgnoreCase("CANCELADO") || state.equalsIgnoreCase("ENTREGADO")) continue;
            String id = r.optString("id"); if (id.isEmpty() || sent.contains(id)) continue;
            Intent intent = new Intent(c, MainActivity.class);
            PendingIntent pi = PendingIntent.getActivity(c, 0, intent, PendingIntent.FLAG_UPDATE_CURRENT | (Build.VERSION.SDK_INT >= 23 ? PendingIntent.FLAG_IMMUTABLE : 0));
            Notification.Builder b = Build.VERSION.SDK_INT >= 26 ? new Notification.Builder(c, "reservas") : new Notification.Builder(c);
            String time = r.optString("fecha_reserva"); if (time.length() >= 16) time = time.substring(11,16);
            b.setSmallIcon(android.R.drawable.ic_menu_my_calendar).setContentTitle(previous ? "Reserva próxima: " + date : "Reserva para hoy")
                .setContentText(r.optString("cliente_nombre", "Cliente") + " · " + time).setContentIntent(pi).setAutoCancel(true);
            if (Build.VERSION.SDK_INT >= 33 && c.checkSelfPermission("android.permission.POST_NOTIFICATIONS") != android.content.pm.PackageManager.PERMISSION_GRANTED) continue;
            nm.notify((id + key).hashCode(), b.build()); sent.add(id);
        }
        prefs.edit().putStringSet(key, sent).apply();
    }
}
