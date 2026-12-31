package net.palweb.reservas;

import android.content.ContentValues;
import android.content.Context;
import android.database.Cursor;
import android.database.sqlite.SQLiteDatabase;
import android.database.sqlite.SQLiteOpenHelper;
import org.json.JSONArray;
import org.json.JSONObject;
import java.util.*;

final class OfflineStore extends SQLiteOpenHelper {
    OfflineStore(Context context) { super(context,"reservas_trabajo_local.db",null,1); }
    @Override public void onCreate(SQLiteDatabase db) {
        db.execSQL("CREATE TABLE reservas (local_id INTEGER PRIMARY KEY AUTOINCREMENT,scope TEXT NOT NULL,remote_id INTEGER,datos TEXT NOT NULL,UNIQUE(scope,remote_id))");
        db.execSQL("CREATE TABLE cola (seq INTEGER PRIMARY KEY AUTOINCREMENT,scope TEXT NOT NULL,reserva_local INTEGER NOT NULL,op_id TEXT NOT NULL UNIQUE,cuerpo TEXT NOT NULL,depende TEXT,estado TEXT NOT NULL DEFAULT 'pendiente',error TEXT NOT NULL DEFAULT '',servidor TEXT,creado INTEGER NOT NULL)");
        db.execSQL("CREATE INDEX idx_cola_scope ON cola(scope,estado,seq)");
        db.execSQL("CREATE TABLE meta (scope TEXT NOT NULL,clave TEXT NOT NULL,valor TEXT NOT NULL,PRIMARY KEY(scope,clave))");
    }
    @Override public void onUpgrade(SQLiteDatabase db,int from,int to) {}
    private static String[] args(Object... values) { String[] result=new String[values.length]; for(int i=0;i<values.length;i++) result[i]=String.valueOf(values[i]); return result; }
    private JSONObject findRow(SQLiteDatabase db,String scope,long id,boolean local) throws Exception {
        try(Cursor cursor=db.rawQuery("SELECT local_id,remote_id,datos FROM reservas WHERE scope=? AND "+(local?"local_id":"remote_id")+"=?",args(scope,id))) {
            if(!cursor.moveToFirst()) return null;
            JSONObject row=new JSONObject(cursor.getString(2)); row.put("_local_id",cursor.getLong(0)); row.put("id",cursor.isNull(1)?-cursor.getLong(0):cursor.getInt(1)); return row;
        }
    }
    JSONObject detail(String scope,int id) throws Exception {
        SQLiteDatabase db=getReadableDatabase(); db.beginTransactionNonExclusive();
        try { JSONObject row=findRow(db,scope,Math.abs((long)id),id<0); JSONObject result=row==null?null:project(db,scope,row); db.setTransactionSuccessful(); return result; }
        finally { db.endTransaction(); }
    }
    private JSONObject project(SQLiteDatabase db,String scope,JSONObject base) throws Exception {
        JSONObject row=new JSONObject(base.toString()); long local=row.getLong("_local_id"); int pending=0; String status="";
        try(Cursor cursor=db.rawQuery("SELECT cuerpo,estado FROM cola WHERE scope=? AND reserva_local=? ORDER BY seq",args(scope,local))) {
            while(cursor.moveToNext()) {
                JSONObject body=new JSONObject(cursor.getString(0)); String action=body.getString("action");
                if(action.equals("crear") || action.equals("editar")) {
                    JSONObject values=body.getJSONObject("datos"); Iterator<String> keys=values.keys();
                    while(keys.hasNext()) { String key=keys.next(); if(!key.equals("abono") || action.equals("crear")) row.put(key,values.get(key)); }
                    if(!"Web Cakes".equals(row.optString("canal_origen"))) {
                        double total=row.optDouble("costo_mensajeria",0); JSONArray items=row.optJSONArray("items");
                        if(items!=null) for(int i=0;i<items.length();i++) { JSONObject item=items.getJSONObject(i); total+=Math.round(item.optDouble("cantidad")*item.optDouble("precio")*100.0)/100.0; }
                        row.put("total",Math.round(total*100.0)/100.0);
                    }
                } else if(action.equals("estado")) row.put("estado_reserva",body.getString("estado"));
                else if(action.equals("abono")) row.put("abono",Math.round((row.optDouble("abono",0)+body.optDouble("monto",0))*100.0)/100.0);
                pending++;
                String current=cursor.getString(1);
                if(current.equals("conflicto")) status="conflicto";
                else if(current.equals("error") && !status.equals("conflicto")) status="error";
                else if(status.isEmpty()) status="pendiente";
            }
        }
        row.put("_pendientes",pending).put("_sync",status).put("_scope",scope); return row;
    }
    private long putRemote(SQLiteDatabase db,String scope,JSONObject row) throws Exception {
        int id=row.getInt("id"); JSONObject previous=findRow(db,scope,id,false);
        ContentValues values=new ContentValues(); values.put("datos",row.toString());
        if(previous!=null) { long local=previous.getLong("_local_id"); db.update("reservas",values,"scope=? AND local_id=?",args(scope,local)); return local; }
        values.put("scope",scope); values.put("remote_id",id); return db.insertOrThrow("reservas",null,values);
    }
    void saveRemote(String scope,JSONObject row) throws Exception { putRemote(getWritableDatabase(),scope,row); }
    JSONObject known(String scope,String prefix) throws Exception {
        JSONObject result=new JSONObject();
        try(Cursor cursor=getReadableDatabase().rawQuery("SELECT remote_id,datos FROM reservas WHERE scope=? AND remote_id IS NOT NULL",args(scope))) {
            while(cursor.moveToNext()) {
                JSONObject row=new JSONObject(cursor.getString(1));
                String rev=row.optString("revision");
                if(row.optString("fecha_reserva").startsWith(prefix))
                    result.put(cursor.getString(0),rev.substring(0,Math.min(24,rev.length())));
            }
        }
        return result;
    }
    void applyDelta(String scope,String prefix,JSONArray changes,JSONArray removed) throws Exception {
        SQLiteDatabase db=getWritableDatabase(); db.beginTransaction();
        try {
            for(int i=0;i<changes.length();i++) putRemote(db,scope,changes.getJSONObject(i));
            for(int i=0;i<removed.length();i++) {
                JSONObject row=findRow(db,scope,removed.getInt(i),false);
                if(row!=null && row.optString("fecha_reserva").startsWith(prefix))
                    db.delete("reservas","scope=? AND local_id=? AND NOT EXISTS (SELECT 1 FROM cola WHERE reserva_local=reservas.local_id)",args(scope,row.getLong("_local_id")));
            }
            putMeta(db,scope,"mes:"+prefix,String.valueOf(System.currentTimeMillis()));
            db.setTransactionSuccessful();
        } finally { db.endTransaction(); }
    }
    void saveMonth(String scope,String prefix,JSONArray rows) throws Exception {
        SQLiteDatabase db=getWritableDatabase(); db.beginTransaction();
        try {
            Set<Integer> received=new HashSet<>();
            for(int i=0;i<rows.length();i++) { JSONObject row=rows.getJSONObject(i); received.add(row.getInt("id")); putRemote(db,scope,row); }
            try(Cursor cursor=db.rawQuery("SELECT local_id,remote_id,datos FROM reservas WHERE scope=? AND remote_id IS NOT NULL",args(scope))) {
                List<Long> remove=new ArrayList<>();
                while(cursor.moveToNext()) {
                    if(!new JSONObject(cursor.getString(2)).optString("fecha_reserva").startsWith(prefix) || received.contains(cursor.getInt(1))) continue;
                    try(Cursor count=db.rawQuery("SELECT COUNT(*) FROM cola WHERE scope=? AND reserva_local=?",args(scope,cursor.getLong(0)))) { count.moveToFirst(); if(count.getInt(0)==0) remove.add(cursor.getLong(0)); }
                }
                for(long id:remove) db.delete("reservas","scope=? AND local_id=?",args(scope,id));
            }
            putMeta(db,scope,"mes:"+prefix,String.valueOf(System.currentTimeMillis())); db.setTransactionSuccessful();
        } finally { db.endTransaction(); }
    }
    JSONArray month(String scope,String prefix) throws Exception {
        SQLiteDatabase db=getReadableDatabase(); db.beginTransactionNonExclusive();
        try { JSONArray result=projectedMonth(scope,prefix); db.setTransactionSuccessful(); return result; } finally { db.endTransaction(); }
    }
    private JSONArray projectedMonth(String scope,String prefix) throws Exception {
        List<JSONObject> rows=new ArrayList<>(); SQLiteDatabase db=getReadableDatabase();
        try(Cursor cursor=db.rawQuery("SELECT local_id,remote_id,datos FROM reservas WHERE scope=?",args(scope))) {
            while(cursor.moveToNext()) {
                JSONObject base=new JSONObject(cursor.getString(2)); base.put("_local_id",cursor.getLong(0)); base.put("id",cursor.isNull(1)?-cursor.getLong(0):cursor.getInt(1));
                JSONObject row=project(db,scope,base); if(row.optString("fecha_reserva").startsWith(prefix)) rows.add(row);
            }
        }
        Collections.sort(rows,(one,two)->one.optString("fecha_reserva").compareTo(two.optString("fecha_reserva")));
        JSONArray result=new JSONArray(); for(JSONObject row:rows) result.put(row); return result;
    }
    boolean hasMonth(String scope,String prefix) throws Exception { return !meta(scope,"mes:"+prefix).isEmpty() || month(scope,prefix).length()>0; }
    private void putMeta(SQLiteDatabase db,String scope,String key,String value) { ContentValues values=new ContentValues(); values.put("scope",scope); values.put("clave",key); values.put("valor",value); db.insertWithOnConflict("meta",null,values,SQLiteDatabase.CONFLICT_REPLACE); }
    void meta(String scope,String key,String value) { putMeta(getWritableDatabase(),scope,key,value); }
    String meta(String scope,String key) { try(Cursor cursor=getReadableDatabase().rawQuery("SELECT valor FROM meta WHERE scope=? AND clave=?",args(scope,key))) { return cursor.moveToFirst()?cursor.getString(0):""; } }
    int enqueue(String scope,String context,int id,String action,JSONObject values) throws Exception {
        SQLiteDatabase db=getWritableDatabase(); db.beginTransaction();
        try {
            JSONObject base; long local;
            if(action.equals("crear")) {
                base=new JSONObject().put("estado_reserva","PENDIENTE").put("canal_origen","Presencial").put("abono",0).put("estado_pago","pendiente").put("revision","");
                ContentValues data=new ContentValues(); data.put("scope",scope); data.put("datos",base.toString()); local=db.insertOrThrow("reservas",null,data); id=-(int)local;
            } else {
                base=findRow(db,scope,Math.abs((long)id),id<0);
                if(base==null) throw new Exception("Abre esta reserva con conexión antes de modificarla sin internet.");
                local=base.getLong("_local_id");
                if(id>0 && base.optString("revision").isEmpty()) throw new Exception("Descarga esta reserva con conexión una vez para poder editarla sin internet.");
            }
            // Un rechazo de validación no llegó a aplicarse: corregir ese borrador conserva su identidad.
            if(action.equals("editar")) try(Cursor cursor=db.rawQuery("SELECT op_id,cuerpo FROM cola WHERE scope=? AND reserva_local=? AND estado='error' AND depende IS NULL ORDER BY seq LIMIT 1",args(scope,local))) {
                if(cursor.moveToFirst()) {
                    JSONObject rejected=new JSONObject(cursor.getString(1)); String originalAction=rejected.optString("action");
                    if((id<0 && originalAction.equals("crear")) || (id>0 && originalAction.equals("editar"))) {
                        JSONObject corrected=new JSONObject(rejected.getJSONObject("datos").toString()); Iterator<String> keys=values.keys(); while(keys.hasNext()) {String key=keys.next();corrected.put(key,values.get(key));}
                        rejected.put("datos",corrected);ContentValues correction=new ContentValues();correction.put("cuerpo",rejected.toString());correction.put("estado","pendiente");correction.put("error","");correction.putNull("servidor");
                        db.update("cola",correction,"scope=? AND op_id=?",args(scope,cursor.getString(0)));db.setTransactionSuccessful();return id;
                    }
                }
            }
            String dependency=null;
            try(Cursor cursor=db.rawQuery("SELECT op_id FROM cola WHERE scope=? AND reserva_local=? ORDER BY seq DESC LIMIT 1",args(scope,local))) { if(cursor.moveToFirst()) dependency=cursor.getString(0); }
            JSONObject body=new JSONObject().put("operacion_id",UUID.randomUUID().toString()).put("contexto",context).put("action",action);
            if(!action.equals("crear")) body.put("id",id).put("revision",base.optString("revision"));
            if(action.equals("crear") || action.equals("editar")) body.put("datos",values);
            else if(action.equals("estado")) body.put("estado",values.getString("estado"));
            else if(action.equals("abono")) body.put("monto",values.getDouble("monto"));
            ContentValues op=new ContentValues(); op.put("scope",scope); op.put("reserva_local",local); op.put("op_id",body.getString("operacion_id")); op.put("cuerpo",body.toString()); op.put("depende",dependency); op.put("creado",System.currentTimeMillis());
            db.insertOrThrow("cola",null,op); db.setTransactionSuccessful(); return id;
        } finally { db.endTransaction(); }
    }
    JSONArray pending(String scope) throws Exception {
        JSONArray result=new JSONArray();
        try(Cursor cursor=getReadableDatabase().rawQuery("SELECT q.op_id,q.cuerpo,q.estado,q.error,q.servidor,q.reserva_local,q.depende,q.creado,r.datos FROM cola q JOIN reservas r ON r.local_id=q.reserva_local AND r.scope=q.scope WHERE q.scope=? ORDER BY q.seq",args(scope))) {
            while(cursor.moveToNext()) result.put(new JSONObject().put("op_id",cursor.getString(0)).put("cuerpo",new JSONObject(cursor.getString(1))).put("estado",cursor.getString(2)).put("error",cursor.getString(3)).put("servidor",cursor.isNull(4)?JSONObject.NULL:new JSONObject(cursor.getString(4))).put("local",cursor.getLong(5)).put("depende",cursor.isNull(6)?JSONObject.NULL:cursor.getString(6)).put("creado",cursor.getLong(7)).put("reserva",new JSONObject(cursor.getString(8))));
        }
        return result;
    }
    int count(String scope,String state) {
        String where=state.isEmpty()?"scope=?":"scope=? AND estado=?";
        try(Cursor cursor=getReadableDatabase().rawQuery("SELECT COUNT(*) FROM cola WHERE "+where,state.isEmpty()?args(scope):args(scope,state))) { cursor.moveToFirst(); return cursor.getInt(0); }
    }
    void recover(String scope) { ContentValues values=new ContentValues(); values.put("estado","pendiente"); getWritableDatabase().update("cola",values,"scope=? AND estado='enviando'",args(scope)); }
    JSONObject next(String scope) throws Exception {
        JSONArray queue=pending(scope); for(int i=0;i<queue.length();i++) { JSONObject op=queue.getJSONObject(i); if(op.getString("estado").equals("pendiente") && op.isNull("depende")) return op; } return null;
    }
    void mark(String scope,String op,String state,String error,JSONObject server) throws Exception {
        SQLiteDatabase db=getWritableDatabase(); db.beginTransaction();
        try {
            ContentValues values=new ContentValues(); values.put("estado",state); values.put("error",error); if(server!=null) values.put("servidor",server.toString());
            db.update("cola",values,"scope=? AND op_id=?",args(scope,op));
            if(server!=null) putRemote(db,scope,server);
            db.setTransactionSuccessful();
        } finally { db.endTransaction(); }
    }
    void complete(String scope,JSONObject op,JSONObject remote) throws Exception {
        SQLiteDatabase db=getWritableDatabase(); db.beginTransaction();
        try {
            long local=op.getLong("local"); int id=remote.getInt("id"); JSONObject duplicate=findRow(db,scope,id,false);
            if(duplicate!=null && duplicate.getLong("_local_id")!=local) {
                long old=duplicate.getLong("_local_id"); ContentValues moved=new ContentValues(); moved.put("reserva_local",local); db.update("cola",moved,"scope=? AND reserva_local=?",args(scope,old)); db.delete("reservas","scope=? AND local_id=?",args(scope,old));
            }
            ContentValues record=new ContentValues(); record.put("remote_id",id); record.put("datos",remote.toString()); db.update("reservas",record,"scope=? AND local_id=?",args(scope,local));
            db.delete("cola","scope=? AND op_id=?",args(scope,op.getString("op_id")));
            String previous=null;
            try(Cursor cursor=db.rawQuery("SELECT op_id,cuerpo FROM cola WHERE scope=? AND reserva_local=? ORDER BY seq",args(scope,local))) {
                while(cursor.moveToNext()) {
                    JSONObject body=new JSONObject(cursor.getString(1)); body.put("id",id); if(previous==null) body.put("revision",remote.getString("revision"));
                    ContentValues changed=new ContentValues(); changed.put("cuerpo",body.toString()); changed.put("depende",previous); db.update("cola",changed,"scope=? AND op_id=?",args(scope,cursor.getString(0))); previous=cursor.getString(0);
                }
            }
            db.setTransactionSuccessful();
        } finally { db.endTransaction(); }
    }
    void retry(String scope,String op,JSONObject server) throws Exception {
        SQLiteDatabase db=getWritableDatabase(); db.beginTransaction();
        try(Cursor cursor=db.rawQuery("SELECT cuerpo,depende FROM cola WHERE scope=? AND op_id=? AND estado IN ('conflicto','error')",args(scope,op))) {
            if(!cursor.moveToFirst() || !cursor.isNull(1)) throw new Exception("Primero revisa el cambio anterior de esta reserva.");
            JSONObject body=new JSONObject(cursor.getString(0)); if(server!=null) { body.put("revision",server.getString("revision")); putRemote(db,scope,server); }
            ContentValues values=new ContentValues(); values.put("cuerpo",body.toString()); values.put("estado","pendiente"); values.put("error",""); values.putNull("servidor"); db.update("cola",values,"scope=? AND op_id=?",args(scope,op)); db.setTransactionSuccessful();
        } finally { db.endTransaction(); }
    }
    void discard(String scope,long local) {
        SQLiteDatabase db=getWritableDatabase(); db.beginTransaction();
        try { db.delete("cola","scope=? AND reserva_local=?",args(scope,local)); db.delete("reservas","scope=? AND local_id=? AND remote_id IS NULL",args(scope,local)); db.setTransactionSuccessful(); }
        finally { db.endTransaction(); }
    }
}
