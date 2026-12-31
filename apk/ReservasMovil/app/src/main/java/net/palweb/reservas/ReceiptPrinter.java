package net.palweb.reservas;

import android.Manifest;
import android.bluetooth.*;
import android.content.pm.PackageManager;
import android.os.Build;
import java.io.*;
import java.text.Normalizer;
import java.util.*;
import org.json.*;

final class ReceiptPrinter {
    private static final UUID SERIAL=UUID.fromString("00001101-0000-1000-8000-00805F9B34FB");
    static boolean allowed(MainActivity h) { return Build.VERSION.SDK_INT<31 || h.checkSelfPermission(Manifest.permission.BLUETOOTH_CONNECT)==PackageManager.PERMISSION_GRANTED; }
    static void choose(MainActivity h,JSONObject r) {
        if(!allowed(h)) { h.printPending=r; h.requestPermissions(new String[]{Manifest.permission.BLUETOOTH_CONNECT},91); return; }
        try {
        BluetoothManager manager=h.getSystemService(BluetoothManager.class);
        BluetoothAdapter adapter=manager==null?null:manager.getAdapter();
        if(adapter==null || !adapter.isEnabled()) { h.message("Activa Bluetooth y vincula una impresora térmica."); return; }
        List<BluetoothDevice> devices=new ArrayList<>(adapter.getBondedDevices());
        if(devices.isEmpty()) {h.message("Vincula primero una impresora Bluetooth en los ajustes de Android.");return;}
        String[] names=new String[devices.size()];
        for(int i=0;i<devices.size();i++) names[i]=devices.get(i).getName()+"\n"+devices.get(i).getAddress();
        h.dialogBuilder().setTitle("Impresora Bluetooth ESC/POS").setItems(names,(d,i)->
            h.dialogBuilder().setTitle("Imprimir en "+names[i]).setItems(new String[]{"Comprobante","Orden de producción"},(a,k)->{
                String scope=h.api.scope();
                h.background(()->{
                    try(BluetoothSocket socket=devices.get(i).createRfcommSocketToServiceRecord(SERIAL)) {
                        socket.connect(); if(!h.active(scope)) return;
                        OutputStream out=socket.getOutputStream();
                        out.write(new byte[]{27,64});
                        out.write(ticket(r,k==1).getBytes("US-ASCII")); out.flush();
                        h.postUi(()->h.message("Enviado a la impresora."));
                    } catch(IOException | SecurityException ex) { h.postUi(()->h.message("No se pudo imprimir. Revisa la conexión y la compatibilidad ESC/POS.")); }
                });
            }).show()).show();
        } catch(SecurityException denied) { h.message("Android retiró el permiso de Bluetooth. Vuelve a concederlo para imprimir."); }
    }
    private static String clean(String value) {
        return Normalizer.normalize(value,Normalizer.Form.NFD).replaceAll("\\p{M}","").replaceAll("[^ -~]"," ");
    }
    static String ticket(JSONObject r,boolean kitchen) {
        StringBuilder b=new StringBuilder(kitchen?"ORDEN DE PRODUCCION":"COMPROBANTE DE RESERVA");
        b.append(" #").append(r.optInt("id")).append("\n").append(clean(r.optString("fecha_reserva"))).append("\n").append(clean(r.optString("cliente_nombre"))).append("\n");
        if(r.optInt("_pendientes")>0)b.append("PENDIENTE DE SINCRONIZAR\n");
        JSONArray items=r.optJSONArray("items");
        if(items!=null) for(int i=0;i<items.length();i++) {
            JSONObject x=items.optJSONObject(i);
            b.append("------------------------------\n").append(clean(x.optString("cantidad"))).append(" x ").append(clean(x.optString("nombre"))).append("\n");
            JSONObject cake=x.optJSONObject("cake");
            if(cake!=null) b.append(clean(cake.optString("tema"))).append("\n").append(clean(cake.optString("dedicatoria"))).append("\n");
            if(!kitchen) b.append("Precio unitario ").append(clean(x.optString("precio"))).append("\n");
        }
        if(kitchen) b.append(clean(r.optString("notas")));
        else b.append(String.format(Locale.US,"Envio %.2f\nTotal %.2f CUP\nAbono %.2f CUP",r.optDouble("costo_mensajeria",0),r.optDouble("total",0),r.optDouble("abono",0)));
        return b.append("\n\n\n\n").toString();
    }
}
