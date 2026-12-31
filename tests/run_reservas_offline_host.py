#!/usr/bin/env python3
"""Ejecuta OfflineStore y SyncManager reales con SQLite y respuestas simuladas.
Los adaptadores sustituyen solo las interfaces Android; no usan reservas reales.
Requiere JDK, Python y org.json: --json /ruta/json.jar.
"""
import argparse
from pathlib import Path
import subprocess
import tempfile

parser=argparse.ArgumentParser()
parser.add_argument('--json',required=True,type=Path)
options=parser.parse_args()
repo=Path(__file__).resolve().parents[1]
files={
'bridge.py':r'''
import sys,json,sqlite3
connection=sqlite3.connect(sys.argv[1],isolation_level=None,timeout=15)
for line in sys.stdin:
    try:
        data=json.loads(line)
        cursor=connection.execute(data['sql'],data.get('params',[]))
        print(json.dumps({'rows':cursor.fetchall() if cursor.description else [],'id':cursor.lastrowid or 0,'count':max(0,cursor.rowcount)}),flush=True)
    except Exception as error:
        print(json.dumps({'error':str(error)}),flush=True)
''',
'android/content/Context.java':r'''
package android.content;
import java.io.File;
public class Context { public final File directory; public Context(String path){directory=new File(path);directory.mkdirs();} public File getDatabasePath(String name){return new File(directory,name);} }
''',
'android/content/ContentValues.java':r'''
package android.content;
public class ContentValues extends java.util.LinkedHashMap<String,Object> { public void putNull(String name){put(name,null);} }
''',
'android/database/Cursor.java':r'''
package android.database;
import org.json.*;
public class Cursor implements AutoCloseable {
    private final JSONArray rows;private int position=-1;
    public Cursor(JSONArray rows){this.rows=rows;}
    public boolean moveToFirst(){position=0;return rows.length()>0;}
    public boolean moveToNext(){return ++position<rows.length();}
    private Object get(int column){return rows.getJSONArray(position).get(column);}
    public boolean isNull(int column){return get(column)==JSONObject.NULL;}
    public String getString(int column){return isNull(column)?null:String.valueOf(get(column));}
    public int getInt(int column){return ((Number)get(column)).intValue();}
    public long getLong(int column){return ((Number)get(column)).longValue();}
    public void close(){}
}
''',
'android/database/sqlite/SQLiteDatabase.java':r'''
package android.database.sqlite;
import java.io.*;import java.util.*;import android.content.ContentValues;import android.database.Cursor;import org.json.*;
public class SQLiteDatabase {
    public static final int CONFLICT_REPLACE=5;
    private final Process process;private final BufferedReader reader;private final BufferedWriter writer;private boolean success;
    public SQLiteDatabase(File file){try{process=new ProcessBuilder("python3",System.getProperty("sqlite.bridge"),file.toString()).redirectError(ProcessBuilder.Redirect.INHERIT).start();reader=new BufferedReader(new InputStreamReader(process.getInputStream(),"UTF-8"));writer=new BufferedWriter(new OutputStreamWriter(process.getOutputStream(),"UTF-8"));}catch(Exception e){throw new RuntimeException(e);}}
    private synchronized JSONObject execute(String sql,Object[] params){try{writer.write(new JSONObject().put("sql",sql).put("params",new JSONArray(Arrays.asList(params))).toString());writer.newLine();writer.flush();JSONObject result=new JSONObject(reader.readLine());if(result.has("error"))throw new RuntimeException(result.getString("error")+" ["+sql+"]");return result;}catch(Exception e){throw new RuntimeException(e);}}
    public void execSQL(String sql){execute(sql,new Object[0]);}
    public Cursor rawQuery(String sql,String[] params){return new Cursor(execute(sql,params==null?new Object[0]:params).getJSONArray("rows"));}
    public void beginTransaction(){success=false;execSQL("BEGIN IMMEDIATE");}
    public void beginTransactionNonExclusive(){beginTransaction();}
    public void setTransactionSuccessful(){success=true;}
    public void endTransaction(){execSQL(success?"COMMIT":"ROLLBACK");}
    private long insert(String mode,String table,ContentValues values){List<String> columns=new ArrayList<>(values.keySet());String placeholders=String.join(",",Collections.nCopies(columns.size(),"?"));return execute(mode+" INTO "+table+" ("+String.join(",",columns)+") VALUES ("+placeholders+")",values.values().toArray()).getLong("id");}
    public long insertOrThrow(String table,String nullColumn,ContentValues values){return insert("INSERT",table,values);}
    public long insertWithOnConflict(String table,String nullColumn,ContentValues values,int conflict){return insert("INSERT OR REPLACE",table,values);}
    public int update(String table,ContentValues values,String where,String[] params){List<String> fields=new ArrayList<>();for(String key:values.keySet())fields.add(key+"=?");List<Object> args=new ArrayList<>(values.values());if(params!=null)Collections.addAll(args,params);return execute("UPDATE "+table+" SET "+String.join(",",fields)+" WHERE "+where,args.toArray()).getInt("count");}
    public int delete(String table,String where,String[] params){return execute("DELETE FROM "+table+" WHERE "+where,params).getInt("count");}
    public void close(){try{writer.close();process.waitFor();}catch(Exception e){throw new RuntimeException(e);}}
}
''',
'android/database/sqlite/SQLiteOpenHelper.java':r'''
package android.database.sqlite;
import android.content.Context;import android.database.Cursor;
public abstract class SQLiteOpenHelper {
    private final Context context;private final String name;private SQLiteDatabase database;
    public SQLiteOpenHelper(Context context,String name,Object factory,int version){this.context=context;this.name=name;}
    public abstract void onCreate(SQLiteDatabase db);public abstract void onUpgrade(SQLiteDatabase db,int before,int after);
    public synchronized SQLiteDatabase getWritableDatabase(){if(database==null){database=new SQLiteDatabase(context.getDatabasePath(name));try(Cursor cursor=database.rawQuery("PRAGMA user_version",null)){cursor.moveToFirst();if(cursor.getInt(0)==0){onCreate(database);database.execSQL("PRAGMA user_version=1");}}}return database;}
    public SQLiteDatabase getReadableDatabase(){return getWritableDatabase();}
    public synchronized void close(){if(database!=null){database.close();database=null;}}
}
''',
'net/palweb/reservas/Api.java':r'''
package net.palweb.reservas;
import android.content.Context;import org.json.*;import java.io.IOException;
class Api {
    private final OfflineStore store;private static boolean authenticated=false;
    boolean network=true;
    Api(Context context){store=new OfflineStore(context);}
    String base(){return "https://prueba.invalid/";}String scope(){return base()+"|10:6:3";}
    boolean hasAccess(){return authenticated;}void login(String user,String password){authenticated=true;}void logout(){authenticated=false;}
    String verify() throws IOException {if(!authenticated)throw new IOException("Sin sesión");return "csrf";}
    OfflineStore local(){return store;}void syncError(String value){}
    int queue(int id,String action,JSONObject values)throws Exception{return store.enqueue(scope(),"10:6:3",id,action,values);}
    JSONObject cachedDetail(int id)throws Exception{return store.detail(scope(),id);}
    JSONObject mutate(JSONObject body)throws Exception{throw new IOException("Sin servidor simulado");}
    static class RequestException extends IOException {final int code;final JSONObject response;RequestException(int code,JSONObject response){super(response.optString("msg"));this.code=code;this.response=response;}}
}
''',
'net/palweb/reservas/AccessInstrumentation.java':r'''
package net.palweb.reservas;
import android.content.Context;
class AccessInstrumentation {static class FakeApi extends Api {FakeApi(Context context){super(context);}}}
''',
'net/palweb/reservas/OfflineHostTest.java':r'''
package net.palweb.reservas;
import android.content.Context;
public class OfflineHostTest {public static void main(String[] args)throws Exception{OfflineInstrumentationTests.run(new Context(args[0]));System.out.println("OK: SQLite real; proyección sin conexión, creación/edición encadenadas, pérdida de respuesta y reapertura sin duplicados, conflictos, aislamiento de cuenta y conservación al salir.");}}
'''
}
with tempfile.TemporaryDirectory(prefix='palweb-offline-test-') as directory:
    root=Path(directory)
    for name,source in files.items():
        target=root/name;target.parent.mkdir(parents=True,exist_ok=True);target.write_text(source)
    production=repo/'apk/ReservasMovil/app/src/main/java/net/palweb/reservas'
    checks=repo/'apk/ReservasMovil/app/src/androidTest/java/net/palweb/reservas/OfflineInstrumentationTests.java'
    classes=root/'classes';classes.mkdir()
    sources=[str(path) for path in root.rglob('*.java')]+[str(production/'OfflineStore.java'),str(production/'SyncManager.java'),str(checks)]
    subprocess.run(['javac','-cp',str(options.json),'-d',str(classes),*sources],check=True)
    subprocess.run(['java',f'-Dsqlite.bridge={root/"bridge.py"}','-cp',str(classes)+':'+str(options.json),'net.palweb.reservas.OfflineHostTest',str(root/'datos')],check=True)
