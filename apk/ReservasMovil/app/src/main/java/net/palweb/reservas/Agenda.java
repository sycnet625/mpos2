package net.palweb.reservas;

import android.app.AlertDialog;
import android.text.InputFilter;
import android.widget.*;
import java.text.*;
import java.util.*;
import org.json.*;

final class Agenda {
    static Calendar today() { return Calendar.getInstance(TimeZone.getTimeZone("America/Havana")); }
    static String date(Calendar c) {
        SimpleDateFormat f=new SimpleDateFormat("yyyy-MM-dd",Locale.US); f.setTimeZone(c.getTimeZone()); return f.format(c.getTime());
    }
    static String time(JSONObject r) {
        String value=r.optString("fecha_reserva"); return value.length()>=16?value.substring(11,16):"";
    }
    static boolean open(JSONObject r) {
        String state=ReservationStatus.normalize(r.optString("estado_reserva"));
        return !state.equals("ENTREGADO") && !state.equals("CANCELADO");
    }
    static String metrics(JSONArray data,Calendar today) {
        Calendar tomorrow=(Calendar)today.clone(); tomorrow.add(Calendar.DAY_OF_MONTH,1);
        String now=date(today),next=date(tomorrow);
        String instant=now+String.format(Locale.US," %02d:%02d",today.get(Calendar.HOUR_OF_DAY),today.get(Calendar.MINUTE));
        int count=0,upcoming=0,pending=0,late=0; double total=0,paid=0;
        for(int i=0;i<data.length();i++) {
            JSONObject row=data.optJSONObject(i);
            String state=ReservationStatus.normalize(row.optString("estado_reserva")),when=row.optString("fecha_reserva");
            if(state.equals("CANCELADO")) continue;
            if(when.startsWith(now)){
                count++;
                double amount=row.optDouble("total",0); total+=amount;
                paid+=Arrays.asList("pagado","confirmado").contains(row.optString("estado_pago").toLowerCase(Locale.ROOT))?amount:row.optDouble("abono",0);
            }
            if(when.startsWith(next)) upcoming++;
            if(state.equals("PENDIENTE")) pending++;
            if(open(row) && when.length()>=16 && when.compareTo(instant)<0) late++;
        }
        return String.format(new Locale("es"),"Hoy  %d     ·     Mañana  %d\nPedidos de hoy  %,.2f CUP\nPagos y abonos registrados  %,.2f CUP\nPendientes  %d     ·     Atrasadas  %d",count,upcoming,total,paid,pending,late);
    }
    static void dashboard(MainActivity h) {
        String scope=h.api.scope(); Calendar now=today(),next=(Calendar)now.clone(); next.add(Calendar.DAY_OF_MONTH,1);
        TextView summary=h.label("Consultando reservas…",16);
        LinearLayout box=h.column(); box.addView(summary);
        box.addView(h.label("Importes de reservas para hoy. Las cifras de la sucursal incluyen solo operaciones sincronizadas.",13));
        LinearLayout list=h.column(); box.addView(list);
        AlertDialog dialog=h.dialogBuilder().setTitle("Panel · "+date(now)).setView(h.scroll(box)).setPositiveButton("Cerrar",null).show();
        h.background(()->{
            JSONObject panel=null;
            try {
                h.api.month(now);
                if(now.get(Calendar.MONTH)!=next.get(Calendar.MONTH)) h.api.month(next);
                panel=h.api.query("panel",new JSONObject()).getJSONObject("panel");
            } catch(Api.SessionExpiredException error) { throw error; }
            catch(Exception disconnected) { panel=null; }
            JSONArray rows=h.api.local().month(scope,"");
            String title=panel==null?"Solo meses guardados en el teléfono\n"+metrics(rows,now):
                String.format(new Locale("es"),"Sucursal · todas las fechas\nHoy  %d     ·     Mañana  %d\nPedidos de hoy  %,.2f CUP\nPagos y abonos registrados  %,.2f CUP\nPendientes  %d     ·     Atrasadas  %d",
                    panel.getInt("hoy"),panel.getInt("manana"),panel.getDouble("pedidos"),panel.getDouble("pagos"),panel.getInt("pendientes"),panel.getInt("atrasadas"));
            h.postUi(()->{
                if(!h.active(scope)||!dialog.isShowing()) return;
                summary.setText(title);
                for(int i=0;i<rows.length();i++) {
                    JSONObject r=rows.optJSONObject(i); String stamp=r.optString("fecha_reserva");
                    if(open(r) && (stamp.startsWith(date(now)) || stamp.startsWith(date(next)))) addRow(h,list,r);
                }
            });
        });
    }
    private static void addRow(MainActivity h,LinearLayout list,JSONObject r) {
        TextView row=h.label("#"+r.optInt("id")+"  ·  "+r.optString("fecha_reserva")+"\n"+r.optString("cliente_nombre")+"  ›  "+ReservationStatus.label(r.optString("estado_reserva"))+h.syncBadge(r),15);
        row.setOnClickListener(v->h.detail(r.optInt("id"))); list.addView(row);
    }
    static void search(MainActivity h) {
        String scope=h.api.scope();
        LinearLayout box=h.column(); EditText text=new EditText(h); text.setSingleLine();
        text.setFilters(new InputFilter[]{new InputFilter.LengthFilter(100)});
        text.setHint("Cliente, teléfono, dirección, producto o #"); box.addView(text);
        Button go=h.button("Buscar en todas las fechas"); box.addView(go);
        TextView info=h.label("",13); box.addView(info); LinearLayout list=h.column(); box.addView(list);
        AlertDialog dialog=h.dialogBuilder().setTitle("Buscar reservas").setView(h.scroll(box)).setNegativeButton("Cerrar",null).show();
        go.setOnClickListener(v->{
            String term=text.getText().toString().trim(); if(term.isEmpty()) return;
            list.removeAllViews(); go.setEnabled(false); info.setText("Buscando…");
            h.background(()->{
                try {
                    Map<Integer,JSONObject> hits=new LinkedHashMap<>(); boolean offline=false;
                    JSONArray saved=h.api.local().month(scope,"");
                    for(int i=saved.length()-1;i>=0;i--) {
                        JSONObject r=saved.getJSONObject(i);
                        String index=r.optString("cliente_nombre")+" "+r.optString("cliente_telefono")+" "+r.optString("cliente_direccion")+" "+r.optJSONArray("items");
                        if(("#"+r.optInt("id")).equals("#"+term.replace("#","")) || index.toLowerCase(Locale.ROOT).contains(term.toLowerCase(Locale.ROOT))) hits.put(r.optInt("id"),r);
                        if(hits.size()==100) break;
                    }
                    try {
                        JSONArray rows=h.api.query("buscar",new JSONObject().put("texto",term)).getJSONArray("reservas");
                        for(int i=0;i<rows.length();i++){
                            JSONObject r=rows.getJSONObject(i); int id=r.getInt("id");
                            if(!hits.containsKey(id)||hits.get(id).optInt("_pendientes")==0) hits.put(id,r);
                        }
                    } catch(Api.SessionExpiredException e){ throw e; } catch(Exception e){offline=true;}
                    String title=(offline?"Solo datos guardados":"Servidor y teléfono")+" · "+hits.size()+" resultados (hasta 100 por origen)";
                    h.postUi(()->{
                        if(!h.active(scope)||!dialog.isShowing()) return;
                        info.setText(title); for(JSONObject r:hits.values()) addRow(h,list,r);
                    });
                } finally { h.postUi(()->go.setEnabled(true)); }
            });
        });
        text.setOnEditorActionListener((v,i,e)->go.performClick());
    }
}
