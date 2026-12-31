package net.palweb.reservas;

import org.json.JSONObject;

final class SyncManager {
    static synchronized int flush(Api api) throws Exception {
        if(Thread.currentThread().isInterrupted()) throw new InterruptedException("Sincronización interrumpida por Android.");
        api.verify();
        String scope=api.scope(); OfflineStore store=api.local(); store.recover(scope); int done=0;
        while(api.hasAccess() && api.scope().equals(scope)) {
            if(Thread.currentThread().isInterrupted()) throw new InterruptedException("Sincronización interrumpida por Android.");
            JSONObject op=store.next(scope); if(op==null) break;
            String id=op.getString("op_id"); store.mark(scope,id,"enviando","",null);
            try {
                JSONObject result=api.mutate(new JSONObject(op.getJSONObject("cuerpo").toString()));
                if(!api.hasAccess() || !api.scope().equals(scope)) { store.mark(scope,id,"pendiente","Inicia sesión con la cuenta original para completar el envío.",null); break; }
                store.complete(scope,op,result.getJSONObject("reserva")); done++;
            } catch(Api.RequestException error) {
                if(error.code==409) store.mark(scope,id,"conflicto",error.getMessage(),error.response.optJSONObject("reserva"));
                else if(error.code>=400 && error.code<500 && error.code!=401 && error.code!=403 && error.code!=429) store.mark(scope,id,"error",error.getMessage(),null);
                else { store.mark(scope,id,"pendiente",error.getMessage(),null); api.syncError(error.getMessage()); throw error; }
            } catch(Exception error) {
                store.mark(scope,id,"pendiente",error.getMessage()==null?"Sin conexión":error.getMessage(),null); api.syncError(error.getMessage()); throw error;
            }
        }
        api.syncError(""); return done;
    }
}
