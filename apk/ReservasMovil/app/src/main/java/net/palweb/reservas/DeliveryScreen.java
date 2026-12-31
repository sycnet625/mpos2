package net.palweb.reservas;

import android.app.*;
import android.content.*;
import android.location.*;
import android.net.Uri;
import android.os.*;
import android.webkit.*;
import android.widget.*;
import java.util.*;
import org.json.*;

final class DeliveryScreen {
    private final MainActivity h;
    private final String key,scope;
    private final Handler handler=new Handler(Looper.getMainLooper());
    private String date;
    private AlertDialog dialog;
    private LinearLayout body;
    private JSONArray team=new JSONArray(),stops=new JSONArray();
    private boolean optimized;
    private JSONObject origin;
    private int selected=-1,revision;
    private volatile boolean sharing;
    private volatile LocationListener listener;
    private final Object gpsLock=new Object();
    private long sent;
    private Button share;

    DeliveryScreen(MainActivity host,String driverKey,String day) {
        h=host; key=driverKey; date=day; scope=h.api.scope();
    }
    private boolean visible() {
        return dialog!=null && dialog.isShowing() && (key!=null || h.active(scope));
    }
    void show() {
        LinearLayout form=h.column();
        LinearLayout bar=new LinearLayout(h); form.addView(bar);
        Button change=h.button(date),refresh=h.button("Actualizar");
        bar.addView(change,new LinearLayout.LayoutParams(0,-2,1)); bar.addView(refresh);
        change.setOnClickListener(v->{
            String[] parts=date.split("-");
            DatePickerDialog picker=new DatePickerDialog(h,(dp,y,m,d)->{
                stopSharing(); date=String.format(Locale.US,"%04d-%02d-%02d",y,m+1,d); change.setText(date); reload();
            },Integer.parseInt(parts[0]),Integer.parseInt(parts[1])-1,Integer.parseInt(parts[2]));
            h.trackDialog(picker); picker.show();
        });
        refresh.setOnClickListener(v->reload());
        if(key==null) {
            Button manage=h.button("Repartidores y códigos de acceso"); form.addView(manage); manage.setOnClickListener(v->teamMenu());
        } else {
            share=h.button("Compartir ubicación en ruta");form.addView(share);share.setOnClickListener(v->share());
        }
        body=h.column(); form.addView(body);
        dialog=h.dialogBuilder().setTitle(key==null?"Reparto del día":"Mis entregas").setView(h.scroll(form)).setNegativeButton("Cerrar",null).create();
        dialog.getWindow().addFlags(android.view.WindowManager.LayoutParams.FLAG_SECURE);
        dialog.show(); dialog.setOnDismissListener(d->{h.forget(dialog);stopSharing();handler.removeCallbacksAndMessages(null);});
        reload();
    }

    private void reload() {
        if(!visible()) return;
        int current=++revision; String day=date;
        body.removeAllViews(); body.addView(h.label("Consultando ruta…",15));
        h.background(()->{
            try {
                JSONObject input=new JSONObject().put("fecha",day);
                JSONObject result=key==null?h.api.query("ruta",input):h.api.driver(key,"ruta",input);
                h.postUi(()->{
                    if(!visible()||current!=revision) return;
                    stops=result.optJSONArray("paradas");
                    if(key==null) team=result.optJSONArray("equipo");
                    else dialog.setTitle("Reparto · "+result.optString("nombre"));
                    render();
                });
            } catch(Exception e) {
                h.postUi(()->{
                    if(!visible()||current!=revision) return;
                    stopSharing(); team=new JSONArray(); stops=new JSONArray();
                    body.removeAllViews();body.addView(h.label("No se pudo actualizar. "+e.getMessage(),15));
                });
            }
        });
    }

    private String name(int id) {
        for(int i=0;i<team.length();i++) if(team.optJSONObject(i).optInt("id")==id) return team.optJSONObject(i).optString("nombre");
        return "Sin asignar";
    }
    private void render() {
        body.removeAllViews(); JSONArray filtered=new JSONArray(); boolean moving=false;
        for(int i=0;i<stops.length();i++) {
            JSONObject row=stops.optJSONObject(i);
            if("EN_CAMINO".equals(row.optString("estado_reserva"))) moving=true;
            if(selected<0 || row.optInt("repartidor",0)==selected) filtered.put(row);
        }
        if(!moving) stopSharing();
        if(key==null) {
            Button filter=h.button(selected<0?"Todas las entregas":name(selected));body.addView(filter);
            filter.setOnClickListener(v->{
                String[] choices=new String[team.length()+2]; choices[0]="Todas las entregas";choices[1]="Sin asignar";
                for(int i=0;i<team.length();i++) choices[i+2]=team.optJSONObject(i).optString("nombre");
                h.dialogBuilder().setItems(choices,(d,i)->{selected=i<2?i-1:team.optJSONObject(i-2).optInt("id");render();}).show();
            });
        }
        List<JSONObject> route=RouteOrder.plan(filtered,origin,optimized);
        Button map=h.button("Ver mapa y posiciones"); body.addView(map); map.setOnClickListener(v->map(route,null,false));
        Button order=h.button(optimized?"Volver al orden por hora":"Optimizar desde un punto"); body.addView(order);
        order.setOnClickListener(v->{if(optimized){optimized=false;render();}else map(Collections.emptyList(),null,true);});
        int missing=0; double distance=0; JSONObject last=origin;
        for(JSONObject row:route) {
            if(!RouteOrder.located(row)) {missing++;continue;}
            distance+=RouteOrder.distance(last,row);last=row;
        }
        body.addView(h.label(route.size()+" entregas · "+missing+" sin punto"+(optimized?String.format(Locale.US,"\n%.1f km en línea recta entre puntos. Orden sugerido por hora y cercanía.",distance):""),14));
        for(int i=0;i<team.length();i++){
            JSONObject r=team.optJSONObject(i);
            if(RouteOrder.located(r))body.addView(h.label("R"+(i+1)+" · "+r.optString("nombre")+" · "+r.optString("visto"),14));
        }
        int n=0;
        for(JSONObject row:route) {
            Button stop=h.button((++n)+"   "+Agenda.time(row)+" · "+row.optString("cliente_nombre")+" · #"+row.optInt("id")+"\n"
                +row.optString("cliente_direccion")+"\n"+ReservationStatus.label(row.optString("estado_reserva"))
                +(key==null?" · "+name(row.optInt("repartidor")):"")+(RouteOrder.located(row)?"":" · Sin punto"));
            stop.setGravity(android.view.Gravity.START|android.view.Gravity.CENTER_VERTICAL); body.addView(stop); stop.setOnClickListener(v->manage(row));
        }
    }
    void manage(JSONObject row) {
        if(key==null) {
            h.dialogBuilder().setTitle("Entrega #"+row.optInt("id")).setItems(new String[]{"Asignar repartidor","Marcar destino en mapa","Buscar dirección y confirmar","Navegar"},(d,i)->{
                if(i==0) assign(row);
                if(i==1) map(Collections.emptyList(),row,false);
                if(i==2) locate(row);
                if(i==3) navigate(row);
            }).show();
        } else {
            String state=row.optString("estado_reserva");
            List<String> choices=new ArrayList<>(Arrays.asList("Navegar","Llamar"));
            if("LISTO".equals(state)) choices.add("Marcar en camino");
            if("EN_CAMINO".equals(state)) choices.add("Confirmar entrega");
            h.dialogBuilder().setTitle("Entrega #"+row.optInt("id")).setItems(choices.toArray(new String[0]),(d,i)->{
                if(i==0) navigate(row);
                else if(i==1) {
                    String phone=row.optString("cliente_telefono").replaceAll("[^0-9+]","");
                    if(phone.isEmpty()){h.message("Sin teléfono.");return;}
                    try{h.startActivity(new Intent(Intent.ACTION_DIAL,Uri.parse("tel:"+phone)));}catch(Exception e){h.message("No se pudo abrir el teléfono.");}
                } else h.dialogBuilder().setMessage(choices.get(i)+" · #"+row.optInt("id")+" · "+row.optString("cliente_nombre")+"?")
                    .setNegativeButton("Cancelar",null).setPositiveButton("Confirmar",(a,b)->h.background(()->{
                        h.api.driver(key,"estado",new JSONObject().put("id",row.getInt("id")).put("estado","LISTO".equals(state)?"EN_CAMINO":"ENTREGADO"));
                        h.postUi(this::reload);
                    })).show();
            }).show();
        }
    }
    private void navigate(JSONObject r) {
        String q=RouteOrder.located(r)?r.optString("lat")+","+r.optString("lon"):r.optString("cliente_direccion");
        try {h.startActivity(new Intent(Intent.ACTION_VIEW,Uri.parse("geo:0,0?q="+Uri.encode(q))));}
        catch(Exception e) {h.message("Instala una aplicación de mapas para navegar.");}
    }
    private void locate(JSONObject row) {
        h.dialogBuilder().setMessage("¿Consultar esta dirección con el servicio geográfico de Android? Confirma el resultado antes de guardarlo.")
            .setNegativeButton("Cancelar",null).setPositiveButton("Buscar",(d,i)->h.background(()->{
                List<Address> found=new Geocoder(h).getFromLocationName(row.optString("cliente_direccion"),1);
                if(found==null || found.isEmpty()) throw new Exception("No se encontró la dirección. Marca el punto en el mapa.");
                JSONObject copy=new JSONObject(row.toString()).put("lat",found.get(0).getLatitude()).put("lon",found.get(0).getLongitude());
                h.postUi(()->{if(h.active(scope)) map(Collections.emptyList(),copy,false);});
            })).show();
    }
    private void assign(JSONObject row) {
        h.background(()->{
            JSONArray people=h.api.query("ruta",new JSONObject().put("fecha",date)).getJSONArray("equipo");
            h.postUi(()->{
                if(!h.active(scope)) return;
                team=people; String[] names=new String[team.length()+1]; names[0]="Sin asignar";
                for(int i=1;i<names.length;i++)names[i]=team.optJSONObject(i-1).optString("nombre");
                h.dialogBuilder().setTitle("Repartidor").setItems(names,(d,index)->h.background(()->{
                    int id=index==0?0:people.getJSONObject(index-1).getInt("id");
                    h.api.query("asignar",new JSONObject().put("id",row.optInt("id")).put("repartidor",id));
                    h.postUi(()->{h.message("Asignación guardada.");reload();});
                })).show();
            });
        });
    }
    private void teamMenu() {
        String[] names=new String[team.length()+1]; names[0]="＋ Crear acceso";
        for(int i=1;i<names.length;i++) names[i]="Revocar · "+team.optJSONObject(i-1).optString("nombre");
        h.dialogBuilder().setTitle("Equipo de reparto").setItems(names,(d,index)->{
            if(index==0){
                EditText input=new EditText(h); input.setHint("Nombre del repartidor");
                h.dialogBuilder().setTitle("Nuevo repartidor").setView(input).setNegativeButton("Cancelar",null).setPositiveButton("Crear",(a,b)->{
                    String name=input.getText().toString();
                    h.background(()->{
                        String code=h.api.query("alta",new JSONObject().put("nombre",name)).getString("clave");
                        h.postUi(()->{
                            if(!h.active(scope)) return;
                            TextView secret=h.label(code,18);secret.setTextIsSelectable(true);
                            AlertDialog info=h.dialogBuilder().setTitle("Código privado de "+name)
                                .setMessage("Se muestra una sola vez. Entrégalo en privado. En el otro teléfono usa Entrar como repartidor.")
                                .setView(secret).setPositiveButton("Cerrar",null).create();
                            info.getWindow().addFlags(android.view.WindowManager.LayoutParams.FLAG_SECURE);info.show();reload();
                        });
                    });
                }).show();
            } else {
                int id=team.optJSONObject(index-1).optInt("id");
                h.dialogBuilder().setMessage("¿Revocar el acceso y liberar sus entregas?").setNegativeButton("Cancelar",null)
                    .setPositiveButton("Revocar",(a,b)->h.background(()->{
                        h.api.query("baja",new JSONObject().put("repartidor",id)); h.postUi(()->{selected=-1;reload();});
                    })).show();
            }
        }).show();
    }
    private void refreshRiders(AlertDialog popup,WebView view,TextView legend) {
        if(!visible() || !popup.isShowing()) return;
        h.background(()->{
            JSONArray markers=new JSONArray();
            StringBuilder names=new StringBuilder();
            try {
                JSONArray live=h.api.query("ruta",new JSONObject().put("fecha",date)).getJSONArray("equipo");
                for(int i=0;i<live.length();i++) {
                    JSONObject row=live.getJSONObject(i);
                    if(!RouteOrder.located(row)) continue;
                    markers.put(new JSONArray(Arrays.asList(row.getDouble("lat"),row.getDouble("lon"),i+1)));
                    names.append("\nR").append(i+1).append(" · ").append(row.optString("nombre")).append(" · ").append(row.optString("visto"));
                }
            } catch(Exception e) {names.append("\nPosiciones no disponibles");}
            h.postUi(()->{
                if(!visible() || !popup.isShowing()) return;
                legend.setText("Trayecto orientativo entre paradas"+names);
                view.evaluateJavascript("positions("+markers+")",null);
                handler.postDelayed(()->refreshRiders(popup,view,legend),60000);
            });
        });
    }

    private void map(List<JSONObject> route,JSONObject target,boolean start) {
        boolean edit=start||target!=null;
        JSONArray points=new JSONArray(); int n=0;
        for(JSONObject row:route){
            n++; if(RouteOrder.located(row)) points.put(new JSONArray(Arrays.asList(row.optDouble("lat"),row.optDouble("lon"),n,false)));
        }
        if(!edit) for(int i=0;i<team.length();i++) {
            JSONObject r=team.optJSONObject(i); if(RouteOrder.located(r))points.put(new JSONArray(Arrays.asList(r.optDouble("lat"),r.optDouble("lon"),i+1,true)));
        }
        JSONObject initial=start?origin:target;
        if(initial!=null && RouteOrder.located(initial))points.put(new JSONArray(Arrays.asList(initial.optDouble("lat"),initial.optDouble("lon"))));
        WebView view=new WebView(h);
        view.getSettings().setAllowFileAccess(false); view.getSettings().setAllowContentAccess(false);
        view.getSettings().setJavaScriptEnabled(true);
        view.getSettings().setUserAgentString(view.getSettings().getUserAgentString()+" PalWebReservas/2.0");
        view.setWebViewClient(new WebViewClient(){
            @Override public boolean shouldOverrideUrlLoading(WebView v,String url){return true;}
            @Override public WebResourceResponse shouldInterceptRequest(WebView v,WebResourceRequest request) {
                Uri url=request.getUrl();
                if("https".equals(url.getScheme()) && "tile.openstreetmap.org".equals(url.getHost())) return null;
                String path=url.getPath();
                if("appassets.androidplatform.net".equals(url.getHost()) && Arrays.asList("/route.html","/leaflet.css","/leaflet.js").contains(path)) {
                    try {return new WebResourceResponse(path.endsWith("html")?"text/html":path.endsWith("css")?"text/css":"application/javascript","UTF-8",h.getAssets().open(path.substring(1)));}
                    catch(Exception ignored){}
                }
                return new WebResourceResponse("text/plain","UTF-8",null);
            }
            @Override public void onPageFinished(WebView v,String url) { v.evaluateJavascript("draw("+points+","+edit+")",null); }
        });
        view.loadUrl("https://appassets.androidplatform.net/route.html");
        LinearLayout form=h.column();
        TextView legend=h.label(edit?"Toca el mapa para elegir el punto.":"Números de entrega · R para repartidores. Línea orientativa, sin tráfico ni calles.",13);
        legend.setMaxLines(4);form.addView(legend);
        form.addView(view,-1,(int)(h.getResources().getDisplayMetrics().heightPixels*0.53));
        AlertDialog.Builder builder=h.dialogBuilder().setTitle(start?"Punto de salida":edit?target.optString("cliente_direccion"):"Mapa · "+date).setView(form).setNegativeButton("Cerrar",null);
        if(edit) builder.setPositiveButton("Confirmar punto",null);
        AlertDialog popup=builder.create();
        popup.setOnDismissListener(d->{h.forget(popup);view.destroy();});
        popup.show();
        if(!edit && key==null && date.equals(Agenda.date(Agenda.today()))) handler.postDelayed(()->refreshRiders(popup,view,legend),1500);
        if(edit) popup.getButton(AlertDialog.BUTTON_POSITIVE).setOnClickListener(v->view.evaluateJavascript("chosen",result->{
            try {
                JSONArray p=new JSONArray(result); JSONObject point=new JSONObject().put("lat",p.getDouble(0)).put("lon",p.getDouble(1));
                if(!popup.isShowing())return;
                popup.dismiss();
                if(start) {origin=point;optimized=true;render();}
                else h.background(()->{
                    h.api.query("punto",point.put("id",target.getInt("id")).put("direccion",target.optString("cliente_direccion")));
                    h.postUi(()->{h.message("Punto guardado.");reload();});
                });
            } catch(Exception error) {h.message("Selecciona primero el punto en el mapa.");}
        }));
    }

    private void share() {
        if(sharing){stopSharing();return;}
        if(!DeviceTelemetry.locationGranted(h)) {h.requestPermissions(new String[]{android.Manifest.permission.ACCESS_FINE_LOCATION,android.Manifest.permission.ACCESS_COARSE_LOCATION},92);return;}
        boolean moving=false;
        for(int i=0;i<stops.length();i++) if("EN_CAMINO".equals(stops.optJSONObject(i).optString("estado_reserva"))) moving=true;
        if(!moving || !date.equals(Agenda.date(Agenda.today()))) {h.message("Primero marca una entrega de hoy en camino.");return;}
        h.dialogBuilder().setTitle("Compartir durante el reparto")
            .setMessage("Mientras esta pantalla esté abierta, se enviará tu posición al negocio aproximadamente cada minuto. Administración verá la última posición reciente. Al cerrar la pantalla o pulsar Detener se deja de enviar.")
            .setNegativeButton("Cancelar",null).setPositiveButton("Compartir",(d,i)->startSharing()).show();
    }
    private void startSharing() {
        if(!visible()||!DeviceTelemetry.locationGranted(h)) return;
        LocationManager manager=h.getSystemService(LocationManager.class);
        sharing=true;sent=0;
        listener=new LocationListener(){
            public void onLocationChanged(Location loc) {
                long now=SystemClock.elapsedRealtime();
                if(!sharing || (sent>0 && now-sent<55000) || now-loc.getElapsedRealtimeNanos()/1000000>90000) return;
                sent=now;
                h.background(()->{
                    synchronized(gpsLock) {
                        if(!sharing || listener!=this) return;
                        try {h.api.driver(key,"ubicacion",new JSONObject().put("lat",loc.getLatitude()).put("lon",loc.getLongitude()));}
                        catch(Exception e) {h.postUi(()->{if(listener==this)stopSharing();});throw e;}
                    }
                    h.postUi(()->{if(listener==this)share.setText("Ubicación enviada · Detener");});
                });
            }
            public void onStatusChanged(String p,int status,Bundle b){}
            public void onProviderEnabled(String p){}
            public void onProviderDisabled(String p){}
        };
        boolean requested=false;
        for(String provider:new String[]{"gps","network"}) try {
            if(manager.isProviderEnabled(provider)){manager.requestLocationUpdates(provider,60000,0,listener);requested=true;}
        } catch(SecurityException ignored){}
        if(!requested){stopSharing();h.message("Activa la ubicación del teléfono.");return;}
        share.setText("Compartiendo · Detener");
    }
    void stopSharing() {
        if(!sharing) return;
        sharing=false; share.setText("Compartir ubicación en ruta");
        try {h.getSystemService(LocationManager.class).removeUpdates(listener);} catch(Exception ignored){}
        listener=null;
        h.background(()->{synchronized(gpsLock){if(!sharing)h.api.driver(key,"parar",new JSONObject());}});
    }
}
