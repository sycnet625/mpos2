package net.palweb.reservas;

import android.app.job.JobInfo;
import android.app.job.JobParameters;
import android.app.job.JobScheduler;
import android.app.job.JobService;
import android.content.ComponentName;
import android.content.Context;

// Respaldo sin requisito de red: también conserva las capturas sin conexión.
public class TelemetryJob extends JobService {
    static final int JOB = 4707;
    private volatile int generation;
    private Thread worker;
    static void schedule(Context context) {
        schedule(context, false);
    }
    private static void schedule(Context context, boolean replace) {
        JobScheduler scheduler = context.getSystemService(JobScheduler.class);
        if (scheduler == null) return;
        if (!DeviceTelemetry.enabled(context) || !context.getSharedPreferences("ajustes",0).getBoolean("permisos_iniciales",false)) { scheduler.cancel(JOB); return; }
        if (!replace) for (JobInfo job : scheduler.getAllPendingJobs()) if (job.getId() == JOB) return;
        Api api = new Api(context);
        long interval;
        try {
            if (!api.hasAccess()) { scheduler.cancel(JOB); return; }
            interval = DeviceTelemetry.nextDelay(context, api);
        } finally { api.local().close(); }
        scheduler.schedule(new JobInfo.Builder(JOB, new ComponentName(context, TelemetryJob.class))
            .setMinimumLatency(interval).setPersisted(true).build());
    }
    @Override public boolean onStartJob(JobParameters parameters) {
        final int current = ++generation;
        worker = new Thread(() -> {
            Api api = new Api(this);
            try { DeviceTelemetry.report(this, api); }
            catch (InterruptedException stopped) { Thread.currentThread().interrupt(); }
            catch (Exception ignored) { /* El búfer se conserva hasta confirmar el envío. */ }
            finally {
                api.local().close();
                if (current == generation) { jobFinished(parameters, false); if (api.hasAccess()) schedule(this, true); }
            }
        }, "reservas-ubicacion");
        worker.start();
        return true;
    }
    @Override public boolean onStopJob(JobParameters parameters) { generation++; if (worker != null) worker.interrupt(); return true; }
    @Override public void onDestroy() { generation++; if (worker != null) worker.interrupt(); super.onDestroy(); }
}
