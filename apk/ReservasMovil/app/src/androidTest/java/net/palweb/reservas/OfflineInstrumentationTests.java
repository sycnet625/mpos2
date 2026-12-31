package net.palweb.reservas;

import android.content.Context;
import org.json.*;
import java.io.IOException;
import java.util.*;

final class OfflineInstrumentationTests {
    private static void check(boolean ok,String error) { if(!ok)throw new AssertionError(error); }
    static void run(Context context) throws Exception {
        FakeSyncApi api=new FakeSyncApi(context);api.login("prueba","clave & demo");String scope=api.scope();
        JSONObject remote=api.seed(10,"Servidor");api.local().saveMonth(scope,"2026-12",new JSONArray().put(remote));
        api.queue(10,"estado",new JSONObject().put("estado","CONFIRMADO"));api.queue(10,"abono",new JSONObject().put("monto",20));
        check(api.local().known(scope,"2026-12").has("10"),"Falta la revisión local");
        api.local().applyDelta(scope,"2026-12",new JSONArray().put(api.seed(100,"Temporal")),new JSONArray().put(10));
        check(api.cachedDetail(10)!=null && api.cachedDetail(100)!=null,"No conservó pendientes al mover una cita");
        api.local().applyDelta(scope,"2026-12",new JSONArray(),new JSONArray().put(100));
        check(api.cachedDetail(100)==null,"No retiró la reserva sin cambios locales");
        JSONObject projected=api.cachedDetail(10);check(projected.getInt("_pendientes")==2 && projected.getDouble("abono")==20 && projected.getString("estado_reserva").equals("CONFIRMADO"),"No proyectó los cambios sin conexión");
        SyncManager.flush(api);check(api.local().count(scope,"")==0,"No vació la cola");check(api.server.get(10).getDouble("abono")==20,"No encadenó el abono");
        JSONObject values=new JSONObject().put("cliente_nombre","Creación local").put("fecha_reserva","2026-12-26 12:00:00").put("items",new JSONArray().put(new JSONObject().put("codigo","SERV").put("nombre","Servicio").put("cantidad",1).put("precio",100))).put("abono",0).put("costo_mensajeria",0);
        int localId=api.queue(0,"crear",values);api.queue(localId,"editar",new JSONObject(values.toString()).put("cliente_nombre","Edición local"));api.queue(localId,"estado",new JSONObject().put("estado","CONFIRMADO"));
        check(api.cachedDetail(localId).getString("cliente_nombre").equals("Edición local"),"No editó una reserva local");SyncManager.flush(api);
        check(api.creates==1 && api.local().count(scope,"")==0,"Duplicó o dejó bloqueada la creación");check(api.server.get(11).getString("cliente_nombre").equals("Edición local") && api.server.get(11).getString("estado_reserva").equals("CONFIRMADO"),"No sustituyó el identificador local por el remoto");
        int lost=api.queue(0,"crear",values);api.loseResponse=true;
        try {SyncManager.flush(api);throw new AssertionError("Falta pérdida simulada de respuesta");}catch(IOException expected){}
        check(api.local().count(scope,"")==1,"Perdió el cambio al interrumpirse la respuesta");api.local().close();
        FakeSyncApi reopened=new FakeSyncApi(context,api);reopened.verify();reopened.local().saveRemote(scope,reopened.server.get(12));SyncManager.flush(reopened);
        check(reopened.creates==2 && reopened.local().count(scope,"")==0,"Repitió una creación ya aceptada tras reabrir");
        reopened.queue(10,"estado",new JSONObject().put("estado","LISTO"));reopened.server.get(10).put("revision","cambio_web").put("notas","Cambio desde web");
        reopened.seed(20,"Otra reserva");reopened.local().saveRemote(scope,reopened.server.get(20));reopened.queue(20,"estado",new JSONObject().put("estado","CONFIRMADO"));SyncManager.flush(reopened);
        check(reopened.local().count(scope,"conflicto")==1,"No detectó el conflicto");check(reopened.server.get(20).getString("estado_reserva").equals("CONFIRMADO"),"El conflicto bloqueó otras reservas");
        JSONObject conflict=reopened.local().pending(scope).getJSONObject(0);reopened.local().retry(scope,conflict.getString("op_id"),reopened.server.get(10));SyncManager.flush(reopened);check(reopened.local().count(scope,"")==0,"No permitió revisar y reintentar");
        check(reopened.local().pending(api.base()+"|10:6:99").length()==0,"Mostró datos de otra cuenta");
        int draft=reopened.queue(0,"crear",values);JSONObject pending=reopened.local().pending(scope).getJSONObject(0);reopened.local().discard(scope,pending.getLong("local"));check(reopened.cachedDetail(draft)==null,"No descartó la reserva local");
        int rejected=reopened.queue(0,"crear",values);reopened.rejectNext=true;SyncManager.flush(reopened);check(reopened.local().count(scope,"error")==1,"Falta rechazo de validación");
        reopened.queue(rejected,"editar",new JSONObject(values.toString()).put("cliente_nombre","Borrador corregido"));check(reopened.local().count(scope,"")==1,"La corrección dejó un cambio bloqueado");SyncManager.flush(reopened);check(reopened.local().count(scope,"")==0,"No envió el borrador corregido");
        reopened.seed(30,"Reserva para detener envío");reopened.local().saveRemote(scope,reopened.server.get(30));
        reopened.queue(30,"estado",new JSONObject().put("estado","CONFIRMADO"));reopened.queue(30,"abono",new JSONObject().put("monto",10));reopened.interruptAfterResponse=true;
        try {SyncManager.flush(reopened);throw new AssertionError("No respetó la interrupción de Android");}catch(InterruptedException expected){Thread.interrupted();}
        check(reopened.local().count(scope,"")==1,"La detención perdió o repitió cambios");check(reopened.server.get(30).getDouble("abono")==0,"Continuó enviando tras la interrupción");
        SyncManager.flush(reopened);check(reopened.local().count(scope,"")==0 && reopened.server.get(30).getDouble("abono")==10,"No reanudó el envío interrumpido");
        reopened.queue(0,"crear",values);reopened.logout();check(reopened.local().count(scope,"")==1,"Salir borró un cambio pendiente");reopened.login("prueba","clave & demo");SyncManager.flush(reopened);check(reopened.local().count(scope,"")==0,"No recuperó la cola al volver a la misma cuenta");reopened.local().close();
    }
    private static class FakeSyncApi extends AccessInstrumentation.FakeApi {
        final Map<Integer,JSONObject> server;
        final Map<String,JSONObject> receipts;
        int creates=0,nextId=11,version=1;
        boolean loseResponse=false,rejectNext=false,interruptAfterResponse=false;
        FakeSyncApi(Context c) {super(c);server=new HashMap<>();receipts=new HashMap<>();}
        FakeSyncApi(Context c,FakeSyncApi previous) {super(c);server=previous.server;receipts=previous.receipts;creates=previous.creates;nextId=previous.nextId;version=previous.version;}
        JSONObject seed(int id,String name) throws Exception {
            JSONObject row=new JSONObject().put("id",id).put("revision","r"+version++).put("cliente_nombre",name).put("fecha_reserva","2026-12-25 12:00:00").put("estado_reserva","PENDIENTE").put("canal_origen","Presencial").put("abono",0).put("total",100).put("items",new JSONArray());server.put(id,row);return new JSONObject(row.toString());
        }
        @Override JSONObject mutate(JSONObject body) throws Exception {
            if(!network)throw new IOException("Sin conexión");if(rejectNext){rejectNext=false;throw new RequestException(422,new JSONObject().put("msg","Revisa el producto"));}String op=body.getString("operacion_id");if(receipts.containsKey(op))return new JSONObject(receipts.get(op).toString());
            String action=body.getString("action");int id;JSONObject row;
            if(action.equals("crear")){id=nextId++;row=seed(id,"Local");JSONObject values=body.getJSONObject("datos");Iterator<String> keys=values.keys();while(keys.hasNext()){String key=keys.next();row.put(key,values.get(key));}creates++;}
            else {id=body.getInt("id");row=new JSONObject(server.get(id).toString());if(!row.getString("revision").equals(body.getString("revision")))throw new RequestException(409,new JSONObject().put("status","conflict").put("msg","Cambio desde otro equipo").put("reserva",row));
                if(action.equals("estado"))row.put("estado_reserva",body.getString("estado"));
                else if(action.equals("abono"))row.put("abono",row.getDouble("abono")+body.getDouble("monto"));
                else {JSONObject values=body.getJSONObject("datos");Iterator<String> keys=values.keys();while(keys.hasNext()){String key=keys.next();row.put(key,values.get(key));}}
            }
            row.put("revision","r"+version++);server.put(id,row);JSONObject result=new JSONObject().put("status","success").put("id",id).put("reserva",row);receipts.put(op,new JSONObject(result.toString()));
            if(loseResponse){loseResponse=false;throw new IOException("Respuesta perdida después de guardar");}if(interruptAfterResponse){interruptAfterResponse=false;Thread.currentThread().interrupt();}return new JSONObject(result.toString());
        }
    }
}
