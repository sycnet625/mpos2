package net.palweb.reservas;

import android.content.Context;
import android.content.SharedPreferences;
import android.security.keystore.KeyGenParameterSpec;
import android.security.keystore.KeyProperties;
import android.util.Base64;
import java.nio.charset.StandardCharsets;
import java.security.KeyStore;
import java.security.MessageDigest;
import javax.crypto.Cipher;
import javax.crypto.KeyGenerator;
import javax.crypto.SecretKey;
import javax.crypto.spec.GCMParameterSpec;

final class SecureStore {
    private static final String KEY = "palweb_reservas_acceso_v1";
    private final SharedPreferences prefs;
    SecureStore(Context context) { prefs=context.getSharedPreferences("acceso_seguro",Context.MODE_PRIVATE); }
    private static synchronized SecretKey key() throws Exception {
        KeyStore store=KeyStore.getInstance("AndroidKeyStore"); store.load(null);
        if(store.containsAlias(KEY)) return (SecretKey)store.getKey(KEY,null);
        KeyGenerator generator=KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES,"AndroidKeyStore");
        generator.init(new KeyGenParameterSpec.Builder(KEY,KeyProperties.PURPOSE_ENCRYPT|KeyProperties.PURPOSE_DECRYPT)
            .setBlockModes(KeyProperties.BLOCK_MODE_GCM).setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE).build());
        return generator.generateKey();
    }
    void put(String name,String value) throws Exception {
        Cipher cipher=Cipher.getInstance("AES/GCM/NoPadding"); cipher.init(Cipher.ENCRYPT_MODE,key());
        cipher.updateAAD(name.getBytes(StandardCharsets.UTF_8));
        String encrypted=Base64.encodeToString(cipher.getIV(),Base64.NO_WRAP)+":"+Base64.encodeToString(cipher.doFinal(value.getBytes(StandardCharsets.UTF_8)),Base64.NO_WRAP);
        if(!prefs.edit().putString(name,encrypted).commit()) throw new Exception("No se pudo guardar el acceso en este teléfono.");
    }
    String get(String name) throws Exception {
        String value=prefs.getString(name,""); if(value.isEmpty()) return "";
        String[] pieces=value.split(":",2);
        if(pieces.length!=2) throw new Exception("No se pudo leer el acceso guardado.");
        Cipher cipher=Cipher.getInstance("AES/GCM/NoPadding");
        cipher.init(Cipher.DECRYPT_MODE,key(),new GCMParameterSpec(128,Base64.decode(pieces[0],Base64.NO_WRAP)));
        cipher.updateAAD(name.getBytes(StandardCharsets.UTF_8));
        return new String(cipher.doFinal(Base64.decode(pieces[1],Base64.NO_WRAP)),StandardCharsets.UTF_8);
    }
    boolean contains(String name) { return prefs.contains(name); }
    void remove(String name) { prefs.edit().remove(name).commit(); }
    boolean pinConfigured() { return prefs.getBoolean("pin_configurado",false); }
    boolean pinEnabled() { return contains("pin"); }
    void setPin(String pin) throws Exception {
        if(!pin.matches("[0-9]{4}")) throw new IllegalArgumentException("El PIN debe tener exactamente 4 dígitos.");
        if(pin.equals("0000")) remove("pin"); else put("pin",pin);
        prefs.edit().putBoolean("pin_configurado",true).remove("intentos_pin").remove("esperar_pin").commit();
    }
    long pinWaitSeconds() { return Math.max(0,(prefs.getLong("esperar_pin",0)-System.currentTimeMillis()+999)/1000); }
    boolean checkPin(String pin) throws Exception {
        if(!pinEnabled()) return true;
        if(pinWaitSeconds()>0) return false;
        boolean valid=MessageDigest.isEqual(get("pin").getBytes(StandardCharsets.UTF_8),pin.getBytes(StandardCharsets.UTF_8));
        if(valid) prefs.edit().remove("intentos_pin").remove("esperar_pin").commit();
        else {
            int attempts=prefs.getInt("intentos_pin",0)+1;
            SharedPreferences.Editor edit=prefs.edit().putInt("intentos_pin",attempts);
            if(attempts>=5) edit.putLong("esperar_pin",System.currentTimeMillis()+30000).putInt("intentos_pin",0);
            edit.commit();
        }
        return valid;
    }
}
