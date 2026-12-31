package net.palweb.reservas;

import android.Manifest;
import android.content.Context;
import android.content.pm.PackageManager;
import android.location.Location;
import android.location.LocationListener;
import android.location.LocationManager;
import android.os.Bundle;
import android.os.Looper;
import com.google.android.gms.common.ConnectionResult;
import com.google.android.gms.common.GoogleApiAvailabilityLight;
import com.google.android.gms.location.CurrentLocationRequest;
import com.google.android.gms.location.LocationServices;
import com.google.android.gms.location.Priority;
import com.google.android.gms.tasks.CancellationTokenSource;
import com.google.android.gms.tasks.Tasks;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicReference;

final class TelemetryLocation {
    static final class Result {
        final Location location;
        final String state;
        Result(Location location, String state) { this.location = location; this.state = state; }
    }
    static Result current(Context context) throws InterruptedException {
        if (!DeviceTelemetry.locationGranted(context)) return new Result(null, "sin_permiso");
        LocationManager manager = (LocationManager) context.getSystemService(Context.LOCATION_SERVICE);
        if (manager == null) return new Result(null, "sin_ubicacion");
        try {
            boolean gps = manager.isProviderEnabled(LocationManager.GPS_PROVIDER);
            boolean network = manager.isProviderEnabled(LocationManager.NETWORK_PROVIDER);
            if (!gps && !network) return new Result(null, "ubicacion_desactivada");
            Location fused = combined(context);
            if (fused != null) return new Result(fused, "actual");
            // Alternativa nativa para equipos sin Google Play Services o sin respuesta del proveedor combinado.
            AtomicReference<Location> best = new AtomicReference<>();
            for (String provider : manager.getProviders(true)) {
                try { Location cached = manager.getLastKnownLocation(provider); if (better(cached, best.get())) best.set(cached); }
                catch (SecurityException ignored) { }
            }
            long now = System.currentTimeMillis();
            if (best.get() == null || now - best.get().getTime() >= 60000) {
                CountDownLatch ready = new CountDownLatch(1);
                LocationListener listener = new LocationListener() {
                    @Override public void onLocationChanged(Location location) { if (better(location, best.get())) best.set(location); ready.countDown(); }
                    @Override public void onStatusChanged(String provider, int status, Bundle extras) { }
                    @Override public void onProviderEnabled(String provider) { }
                    @Override public void onProviderDisabled(String provider) { ready.countDown(); }
                };
                boolean requested = false;
                try {
                    if (network) try { manager.requestSingleUpdate(LocationManager.NETWORK_PROVIDER, listener, Looper.getMainLooper()); requested = true; } catch (SecurityException ignored) { }
                    if (gps && context.checkSelfPermission(Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED)
                        try { manager.requestSingleUpdate(LocationManager.GPS_PROVIDER, listener, Looper.getMainLooper()); requested = true; } catch (SecurityException ignored) { }
                    if (requested) ready.await(12, TimeUnit.SECONDS);
                } finally { manager.removeUpdates(listener); }
            }
            return new Result(best.get(), "sin_ubicacion");
        } catch (SecurityException denied) { return new Result(null, "sin_permiso"); }
    }
    private static Location combined(Context context) throws InterruptedException {
        CancellationTokenSource cancellation = new CancellationTokenSource();
        try {
            if (GoogleApiAvailabilityLight.getInstance().isGooglePlayServicesAvailable(context) != ConnectionResult.SUCCESS) return null;
            CurrentLocationRequest request = new CurrentLocationRequest.Builder()
                .setPriority(Priority.PRIORITY_BALANCED_POWER_ACCURACY).setMaxUpdateAgeMillis(60000).setDurationMillis(10000).build();
            return Tasks.await(LocationServices.getFusedLocationProviderClient(context).getCurrentLocation(request, cancellation.getToken()), 11, TimeUnit.SECONDS);
        } catch (InterruptedException stopped) { throw stopped; }
        catch (SecurityException denied) { return null; }
        catch (Exception unavailable) { return null; }
        finally { cancellation.cancel(); }
    }
    private static boolean better(Location candidate, Location current) {
        if (candidate == null) return false;
        if (current == null) return true;
        long difference = candidate.getTime() - current.getTime();
        if (Math.abs(difference) > 60000) return difference > 0;
        return candidate.hasAccuracy() && (!current.hasAccuracy() || candidate.getAccuracy() < current.getAccuracy())
            || difference > 0 && (!current.hasAccuracy() || candidate.hasAccuracy() && candidate.getAccuracy() <= current.getAccuracy());
    }
}
