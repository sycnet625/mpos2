package net.palweb.reservas;

import android.app.*;
import android.content.*;
import android.os.*;
import java.util.concurrent.*;

public class SyncService extends Service {
    private ScheduledExecutorService executor;
    static void start(Context context) {
        LocationService.start(context);
        ReminderJob.schedule(context);
        // Los arranques en segundo plano continúan con JobScheduler, sin forzar un servicio foreground.
        if(!MainActivity.visibleForLocation) return;
        Intent intent=new Intent(context,SyncService.class);
        try {
            if(Build.VERSION.SDK_INT>=26) context.startForegroundService(intent);
            else context.startService(intent);
        } catch(RuntimeException denied) { ReminderJob.schedule(context); }
    }
    @Override public void onCreate() {
        super.onCreate();
        NotificationManager nm=getSystemService(NotificationManager.class);
        if(Build.VERSION.SDK_INT>=26) nm.createNotificationChannel(new NotificationChannel("sincronizacion","Sincronización de reservas",NotificationManager.IMPORTANCE_LOW));
        try { updateNotification(); }
        catch(RuntimeException unavailable) { stopAndSchedule(); return; }
        executor=Executors.newSingleThreadScheduledExecutor();
        executor.scheduleWithFixedDelay(()->{
            try { ReminderJob.check(this); }
            catch(InterruptedException interrupted) { Thread.currentThread().interrupt(); }
            catch(Exception error) { if(error.getMessage()!=null && error.getMessage().contains("sesión")) sessionExpired(); }
        },0,60,TimeUnit.SECONDS);
    }
    private void sessionExpired() {
        if(Build.VERSION.SDK_INT>=33 && checkSelfPermission("android.permission.POST_NOTIFICATIONS")!=android.content.pm.PackageManager.PERMISSION_GRANTED) return;
        NotificationManager nm=getSystemService(NotificationManager.class);
        if(Build.VERSION.SDK_INT>=26) nm.createNotificationChannel(new NotificationChannel("reservas","Recordatorios de reservas",NotificationManager.IMPORTANCE_DEFAULT));
        PendingIntent pi=PendingIntent.getActivity(this,0,new Intent(this,MainActivity.class),PendingIntent.FLAG_UPDATE_CURRENT|PendingIntent.FLAG_IMMUTABLE);
        Notification.Builder b=Build.VERSION.SDK_INT>=26?new Notification.Builder(this,"reservas"):new Notification.Builder(this);
        nm.notify(4704,b.setSmallIcon(android.R.drawable.ic_menu_my_calendar).setContentTitle("Sesión de reservas caducada")
            .setContentText("Abra la aplicación e inicie sesión para recuperar los avisos.").setContentIntent(pi).setAutoCancel(true).build());
    }
    private void updateNotification() {
        PendingIntent pi=PendingIntent.getActivity(this,0,new Intent(this,MainActivity.class),PendingIntent.FLAG_UPDATE_CURRENT|PendingIntent.FLAG_IMMUTABLE);
        Notification.Builder builder=Build.VERSION.SDK_INT>=26?new Notification.Builder(this,"sincronizacion"):new Notification.Builder(this);
        Notification notification=builder.setSmallIcon(android.R.drawable.ic_menu_my_calendar).setContentTitle("Reservas PalWeb")
            .setContentText("Sincronizando...")
            .setContentIntent(pi).setOngoing(true).build();
        if(Build.VERSION.SDK_INT>=29) {
            int type=android.content.pm.ServiceInfo.FOREGROUND_SERVICE_TYPE_DATA_SYNC;
            startForeground(4703,notification,type);
        } else startForeground(4703,notification);
    }
    private void stopAndSchedule() {
        if(executor!=null) executor.shutdownNow();
        ReminderJob.schedule(this);
        if(Build.VERSION.SDK_INT>=24) stopForeground(STOP_FOREGROUND_REMOVE); else stopForeground(true);
        stopSelf();
    }
    @Override public void onTimeout(int startId,int foregroundServiceType) {
        // API 35+: detenerse dentro del plazo evita el cierre forzado al agotar el cupo dataSync.
        stopAndSchedule();
    }
    @Override public int onStartCommand(Intent intent,int flags,int startId) {
        if(executor==null || executor.isShutdown()) { stopAndSchedule(); return START_NOT_STICKY; }
        try { updateNotification(); } catch(RuntimeException unavailable) { stopAndSchedule(); }
        return START_NOT_STICKY;
    }
    @Override public void onDestroy() { if(executor!=null) executor.shutdownNow(); super.onDestroy(); }
    @Override public IBinder onBind(Intent intent) { return null; }
}
