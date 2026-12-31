package net.palweb.reservas;

import android.app.*;
import android.content.*;
import android.hardware.*;
import android.os.*;
import java.util.concurrent.*;

public class LocationService extends Service {
    private ScheduledExecutorService executor;
    private SensorManager sensors;
    private Sensor motion;
    private boolean watchingMotion;
    private final TriggerEventListener motionListener = new TriggerEventListener() {
        @Override public void onTrigger(TriggerEvent event) {
            watchingMotion = false;
            if (executor == null || executor.isShutdown()) return;
            executor.execute(() -> {
                Api api = new Api(LocationService.this);
                try {
                    TelemetryMotion.moving(getSharedPreferences("registro_terminal", 0), api.scope());
                    DeviceTelemetry.report(LocationService.this, api);
                } catch (InterruptedException stopped) { Thread.currentThread().interrupt(); }
                catch (Exception ignored) { }
                finally { api.local().close(); }
            });
        }
    };
    static void start(Context context) {
        TelemetryJob.schedule(context);
        if (!DeviceTelemetry.enabled(context) || !DeviceTelemetry.locationGranted(context)) {
            context.stopService(new Intent(context, LocationService.class));
            return;
        }
        // El servicio de ubicación se inicia con la actividad visible y mantiene su notificación.
        if (!MainActivity.visibleForLocation || !context.getSharedPreferences("ajustes", 0).getBoolean("permisos_iniciales", false)) return;
        Intent intent = new Intent(context, LocationService.class);
        try { if (Build.VERSION.SDK_INT >= 26) context.startForegroundService(intent); else context.startService(intent); }
        catch (RuntimeException denied) { TelemetryJob.schedule(context); }
    }
    @Override public void onCreate() {
        super.onCreate();
        NotificationManager manager = getSystemService(NotificationManager.class);
        if (Build.VERSION.SDK_INT >= 26) manager.createNotificationChannel(new NotificationChannel("ubicacion_terminal", "Ubicación del terminal", NotificationManager.IMPORTANCE_LOW));
        PendingIntent open = PendingIntent.getActivity(this, 0, new Intent(this, MainActivity.class), PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE);
        Notification.Builder builder = Build.VERSION.SDK_INT >= 26 ? new Notification.Builder(this, "ubicacion_terminal") : new Notification.Builder(this);
        Notification notification = builder.setSmallIcon(android.R.drawable.ic_menu_mylocation).setContentTitle("Ubicación de Reservas activa")
            .setContentText("Registro con ahorro por movimiento y batería. Configurable en Ajustes.").setContentIntent(open).setOngoing(true).build();
        try {
            if (Build.VERSION.SDK_INT >= 29) startForeground(4708, notification, android.content.pm.ServiceInfo.FOREGROUND_SERVICE_TYPE_LOCATION);
            else startForeground(4708, notification);
        } catch (RuntimeException denied) { stopSelf(); TelemetryJob.schedule(this); return; }
        sensors = (SensorManager) getSystemService(SENSOR_SERVICE);
        if (sensors != null) motion = sensors.getDefaultSensor(Sensor.TYPE_SIGNIFICANT_MOTION);
        executor = Executors.newSingleThreadScheduledExecutor();
        executor.scheduleWithFixedDelay(() -> {
            Api api = new Api(this);
            try {
                if (!DeviceTelemetry.enabled(this) || !api.hasAccess() || !DeviceTelemetry.locationGranted(this)) { stopSelf(); return; }
                DeviceTelemetry.report(this, api);
                boolean stationary = TelemetryMotion.stationary(getSharedPreferences("registro_terminal", 0), api.scope(), System.currentTimeMillis());
                new Handler(Looper.getMainLooper()).post(() -> watchMotion(stationary));
            } catch (InterruptedException stopped) { Thread.currentThread().interrupt(); }
            catch (Exception ignored) { /* Las muestras quedan guardadas hasta confirmar el envío. */ }
            finally { api.local().close(); }
        }, 0, 60, TimeUnit.SECONDS);
    }
    private void watchMotion(boolean stationary) {
        if (sensors == null || motion == null || executor == null || executor.isShutdown()) return;
        if (stationary && !watchingMotion) watchingMotion = sensors.requestTriggerSensor(motionListener, motion);
        else if (!stationary && watchingMotion) { sensors.cancelTriggerSensor(motionListener, motion); watchingMotion = false; }
    }
    @Override public int onStartCommand(Intent intent, int flags, int id) { return START_NOT_STICKY; }
    @Override public void onDestroy() {
        if (executor != null) executor.shutdownNow();
        if (sensors != null && motion != null) sensors.cancelTriggerSensor(motionListener, motion);
        TelemetryJob.schedule(this);
        super.onDestroy();
    }
    @Override public IBinder onBind(Intent intent) { return null; }
}
