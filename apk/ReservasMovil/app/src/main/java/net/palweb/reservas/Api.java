package net.palweb.reservas;

import android.content.Context;
import android.content.SharedPreferences;
import org.json.JSONArray;
import org.json.JSONObject;
import java.io.*;
import java.net.*;
import java.nio.charset.StandardCharsets;
import java.util.Calendar;

class Api {
    static final Object AUTH_LOCK=new Object();
    private final SecureStore secure;
    private final OfflineStore local;
    private final Context context;
    private final SharedPreferences prefs;
    private final SharedPreferences cache;
    Api(Context context) { this.context=context; local=new OfflineStore(context); secure=new SecureStore(context); prefs = context.getSharedPreferences("reservas", Context.MODE_PRIVATE); cache = context.getSharedPreferences("reservas_cache", Context.MODE_PRIVATE); }
    String base() { return prefs.getString("base", "https://www.palweb.net/"); }
    void saveBase(String url) throws Exception {
        if (!url.endsWith("/")) url += "/";
        URL parsed = new URL(url);
        if (!"https".equalsIgnoreCase(parsed.getProtocol()) || parsed.getHost().isEmpty() || parsed.getUserInfo() != null || parsed.getQuery() != null || parsed.getRef() != null) throw new Exception("Introduzca una dirección HTTPS válida.");
        synchronized(AUTH_LOCK) {
            if(!url.equals(base())) { logout(); prefs.edit().putString("base",url).commit(); }
        }
    }
    String request(String path, String post) throws Exception {
        long generation=prefs.getLong("auth_generation",0);
        URL url = new URL(base() + path);
        HttpURLConnection c = (HttpURLConnection) url.openConnection();
        c.setConnectTimeout(15000); c.setReadTimeout(15000); c.setInstanceFollowRedirects(false);
        String cookie = prefs.getString("cookie", "");
        if (!cookie.isEmpty()) c.setRequestProperty("Cookie", cookie);
        if (post != null) {
            c.setRequestMethod("POST"); c.setDoOutput(true);
            c.setRequestProperty("Content-Type", "application/x-www-form-urlencoded; charset=UTF-8");
            try (OutputStream out = c.getOutputStream()) { out.write(post.getBytes(StandardCharsets.UTF_8)); }
        }
        int status = c.getResponseCode();
        for (int i = 1; ; i++) {
            String key = c.getHeaderFieldKey(i), value = c.getHeaderField(i);
            if (key == null && value == null) break;
            if (key != null && key.equalsIgnoreCase("Set-Cookie") && value != null && value.startsWith("PHPSESSID=")) { synchronized(AUTH_LOCK) { if(generation==prefs.getLong("auth_generation",0)) prefs.edit().putString("cookie", value.split(";", 2)[0]).commit(); } }
        }
        if(status==401 || status==403) throw new SessionExpiredException();
        if(status>=400) throw new IOException("Error del servidor: "+status);
        if (status >= 300) return "";
        ByteArrayOutputStream out = new ByteArrayOutputStream();
        try (InputStream in = c.getInputStream()) { byte[] buf = new byte[4096]; int n; while ((n = in.read(buf)) != -1) out.write(buf, 0, n); }
        contact(); return out.toString("UTF-8");
    }
    static final class SessionExpiredException extends IOException {
        SessionExpiredException() { super("La sesión ha caducado. Inicie sesión de nuevo."); }
    }
    boolean hasAccess() { return !prefs.getString("cookie","").isEmpty() || secure.contains("credenciales"); }
    String savedUser() { try { return new JSONObject(secure.get("credenciales")).optString("user"); } catch(Exception e) { return ""; } }
    void logout() {
        synchronized(AUTH_LOCK) {
            secure.remove("credenciales");
            prefs.edit().remove("cookie").putLong("auth_generation",prefs.getLong("auth_generation",0)+1).commit();
            clearCache();
        }
    }
    private void loginSession(String user,String password) throws Exception {
        prefs.edit().remove("cookie").commit();
        request("login.php","user="+URLEncoder.encode(user,"UTF-8")+"&pass="+URLEncoder.encode(password,"UTF-8"));
        verifySession();
    }
    void login(String user,String password) throws Exception {
        synchronized(AUTH_LOCK) {
            secure.remove("credenciales");
            loginSession(user,password);
            secure.put("credenciales",new JSONObject().put("base",base()).put("user",user).put("password",password).toString());
        }
    }
    private String verifySession() throws Exception {
        JSONObject result=new JSONObject(request("reservas_movil_sesion.php",null));
        if(!result.optBoolean("ok")) throw new SessionExpiredException();
        String scope=result.optString("contexto");
        if(scope.isEmpty() || result.optInt("usuario_id",0)<=0) throw new IOException("Actualiza los servicios móviles del servidor para continuar.");
        prefs.edit().putString("contexto",scope).apply();
        return result.getString("csrf_token");
    }
    String verify() throws Exception {
        synchronized(AUTH_LOCK) {
            if(!hasAccess()) throw new SessionExpiredException();
            try { return verifySession(); }
            catch(SessionExpiredException expired) {
                if(!secure.contains("credenciales")) throw expired;
                JSONObject credentials=new JSONObject(secure.get("credenciales"));
                if(!base().equals(credentials.optString("base"))) throw expired;
                try { loginSession(credentials.getString("user"),credentials.getString("password")); }
                catch(SessionExpiredException rejected) { logout(); throw rejected; }
                return verifySession();
            }
        }
    }
    OfflineStore local() { return local; }
    String contextId() { return prefs.getString("contexto",""); }
    long authGeneration() { return prefs.getLong("auth_generation",0); }
    String scope() { return base()+"|"+contextId(); }
    void contact() { prefs.edit().putLong("contacto:"+scope(),System.currentTimeMillis()).apply(); }
    long lastContact() { return prefs.getLong("contacto:"+scope(),0); }
    long lastSync() { return prefs.getLong("sync:"+scope(),0); }
    String lastError() { return prefs.getString("error:"+scope(),""); }
    void syncError(String value) { prefs.edit().putString("error:"+scope(),value==null?"":value).apply(); }
    JSONObject detail(int id) throws Exception {
        if(id<0) return cachedDetail(id);
        serverDetail(id); return local.detail(scope(),id);
    }
    JSONObject serverDetail(int id) throws Exception { synchronized(SyncManager.class) { return fetchServerDetail(id); } }
    private JSONObject fetchServerDetail(int id) throws Exception {
        verify(); String expected=scope(); long generation=prefs.getLong("auth_generation",0);
        JSONObject result=new JSONObject(request("reservas_movil_api.php?action=detalle&id="+id,null));
        if(!expected.equals(scope()) || generation!=prefs.getLong("auth_generation",0) || !contextId().equals(result.optString("contexto"))) throw new SessionExpiredException();
        JSONObject data=result.getJSONObject("reserva"); local.saveRemote(expected,data); return data;
    }
    JSONObject cachedDetail(int id) throws Exception {
        JSONObject stored=local.detail(scope(),id); if(stored!=null) return stored;
        String value=cache.getString(base()+"detail_"+id,""); return value.isEmpty()?null:new JSONObject(value);
    }
    int queue(int id,String action,JSONObject values) throws Exception {
        if(!hasAccess() || contextId().isEmpty()) throw new Exception("Inicia sesión con conexión una vez antes de trabajar sin internet.");
        return local.enqueue(scope(),contextId(),id,action,values);
    }
    JSONArray catalog(boolean refresh) throws Exception {
        String cached=local.meta(scope(),"catalogo");
        if(refresh) try {
            verify(); JSONObject result=new JSONObject(request("reservas_movil_api.php?action=catalogo",null));
            if(!contextId().equals(result.optString("contexto"))) throw new SessionExpiredException();
            local.meta(scope(),"cakes",result.getJSONObject("cakes").toString());
            local.meta(scope(),"zonas",result.getJSONObject("zonas").toString());
            JSONArray products=result.getJSONArray("productos"); local.meta(scope(),"catalogo",products.toString()); local.meta(scope(),"catalogo_fecha",String.valueOf(System.currentTimeMillis())); return products;
        } catch(SessionExpiredException e) { throw e; } catch(Exception e) { if(cached.isEmpty()) throw e; }
        return cached.isEmpty()?new JSONArray():new JSONArray(cached);
    }
    String monthKey(Calendar date) { return base()+"month_"+date.get(Calendar.YEAR)+"_"+date.get(Calendar.MONTH); }
    String prefix(Calendar date) { return String.format(java.util.Locale.US,"%04d-%02d",date.get(Calendar.YEAR),date.get(Calendar.MONTH)+1); }
    JSONArray cachedMonth(Calendar date) throws Exception {
        String prefix=prefix(date); if(local.hasMonth(scope(),prefix)) return local.month(scope(),prefix);
        String value=cache.getString(monthKey(date),"");
        if(value.isEmpty()) return null;
        local.saveMonth(scope(),prefix,new JSONArray(value)); return local.month(scope(),prefix);
    }
    long cacheTime(Calendar date) { String value=local.meta(scope(),"mes:"+prefix(date)); return value.isEmpty()?cache.getLong(monthKey(date)+"_time",0):Long.parseLong(value); }
    void clearCache() { cache.edit().clear().apply(); }
    void action(JSONObject body) throws Exception { postJson("reservas_movil_acciones.php",body); }
    void terminalLog(JSONObject body) throws Exception {
        JSONObject result=postJson("reservas_movil_log.php",body);
        if(body.has("muestras") && result.optInt("recibidas",-1)!=body.getJSONArray("muestras").length()) throw new IOException("El servidor no confirmó todas las ubicaciones.");
    }
    static final class RequestException extends IOException {
        final int code; final JSONObject response;
        RequestException(int code,JSONObject response) { super(response.optString("msg","No se pudo realizar la operación.")); this.code=code; this.response=response; }
    }
    JSONObject mutate(JSONObject body) throws Exception { return postJson("reservas_movil_api.php",body); }
    JSONObject query(String action,JSONObject body) throws Exception {
        String expected=scope();
        JSONObject response=mutate(body.put("action",action).put("contexto",contextId()));
        if(!hasAccess() || !scope().equals(expected) || !contextId().equals(response.optString("contexto"))) throw new SessionExpiredException();
        return response;
    }
    JSONObject driver(String key,String action,JSONObject body) throws Exception {
        return send("reservas_movil_repartidor_api.php",body.put("clave",key).put("action",action),false);
    }
    private JSONObject postJson(String path,JSONObject body) throws Exception {
        body.put("csrf_token", verify());
        if(body.has("contexto") && !body.optString("contexto").equals(contextId())) throw new SessionExpiredException();
        return send(path,body,true);
    }
    private JSONObject send(String path,JSONObject body,boolean session) throws Exception {
        HttpURLConnection c=(HttpURLConnection)new URL(base()+path).openConnection();
        c.setInstanceFollowRedirects(false);
        c.setConnectTimeout(15000); c.setReadTimeout("generar".equals(body.optString("action"))?120000:15000); c.setRequestMethod("POST"); c.setDoOutput(true);
        if(session) c.setRequestProperty("Cookie",prefs.getString("cookie", "")); c.setRequestProperty("Content-Type","application/json; charset=UTF-8");
        try(OutputStream out=c.getOutputStream()) { out.write(body.toString().getBytes(StandardCharsets.UTF_8)); }
        int code=c.getResponseCode(); InputStream stream=code>=400?c.getErrorStream():c.getInputStream();
        if(stream==null) throw new IOException("No se pudo realizar la operación.");
        ByteArrayOutputStream bytes=new ByteArrayOutputStream(); try(InputStream in=stream){ byte[] b=new byte[4096]; int n; while((n=in.read(b))!=-1) bytes.write(b,0,n); }
        JSONObject response=new JSONObject(bytes.toString("UTF-8"));
        if(!"success".equals(response.optString("status"))) throw new RequestException(code,response);
        contact(); return response;
    }
    JSONObject newReservations(Long cursor) throws Exception {
        return new JSONObject(request("reservas_movil_nuevas.php" + (cursor == null ? "" : "?desde=" + cursor), null));
    }
    JSONArray month(Calendar date) throws Exception { synchronized(SyncManager.class) { return fetchMonth(date); } }
    private JSONArray fetchMonth(Calendar date) throws Exception {
        long generation=prefs.getLong("auth_generation",0); String expected=scope();
        JSONObject result=query("delta",new JSONObject().put("year",date.get(Calendar.YEAR)).put("month",date.get(Calendar.MONTH)+1)
            .put("conocidas",local.known(expected,prefix(date))));
        synchronized(AUTH_LOCK) {
            if(generation!=prefs.getLong("auth_generation",0) || !expected.equals(scope()) || !contextId().equals(result.optString("contexto"))) throw new SessionExpiredException();
            local.applyDelta(expected,prefix(date),result.getJSONArray("reservas"),result.getJSONArray("retiradas")); prefs.edit().putLong("sync:"+expected,System.currentTimeMillis()).apply();
        }
        return local.month(expected,prefix(date));
    }
}
