package net.palweb.reservas;

import android.app.PendingIntent;
import android.appwidget.*;
import android.content.*;
import android.widget.RemoteViews;
import org.json.*;
import java.util.*;

public final class ReservationWidget extends AppWidgetProvider {
    @Override public void onUpdate(Context context,AppWidgetManager manager,int[] ids) {
        PendingResult pending=goAsync();
        new Thread(()->{try{refresh(context);}finally{pending.finish();}}).start();
    }
    static synchronized void refresh(Context c) {
        AppWidgetManager manager=AppWidgetManager.getInstance(c);
        if(manager==null) return;
        int[] ids=manager.getAppWidgetIds(new ComponentName(c,ReservationWidget.class));
        if(ids.length==0) return;
        Api api=new Api(c);
        String body="Abre la app para iniciar sesión";
        try {
            if(api.hasAccess()) {
                String scope=api.scope();
                Calendar now=Agenda.today(),next=(Calendar)now.clone(); next.add(Calendar.MONTH,1);
                StringBuilder lines=new StringBuilder(); int count=0;
                for(Calendar month:new Calendar[]{now,next}) {
                    JSONArray rows=api.cachedMonth(month); if(rows==null) continue;
                    for(int i=0;i<rows.length() && count<3;i++) {
                        JSONObject row=rows.getJSONObject(i); String date=row.optString("fecha_reserva");
                        if(!Agenda.open(row)||date.length()<16||date.compareTo(Agenda.date(now))<0) continue;
                        if(count++>0) lines.append("\n");
                        lines.append(date.startsWith(Agenda.date(now))?"Hoy":date.substring(8,10)+"/"+date.substring(5,7))
                            .append("  ").append(Agenda.time(row)).append("   ").append(ReservationStatus.label(row.optString("estado_reserva")));
                    }
                }
                if(api.hasAccess()&&scope.equals(api.scope())) body=count==0?"Sin próximas reservas guardadas":lines.toString();
            }
        } catch(Exception ignored) { body="Abre Reservas para actualizar"; }
        finally {api.local().close();}
        RemoteViews views=new RemoteViews(c.getPackageName(),R.layout.widget);
        views.setTextViewText(R.id.upcoming,body);
        views.setOnClickPendingIntent(R.id.widget_root,PendingIntent.getActivity(c,42,new Intent(c,MainActivity.class),PendingIntent.FLAG_IMMUTABLE|PendingIntent.FLAG_UPDATE_CURRENT));
        manager.updateAppWidget(ids,views);
    }
}
