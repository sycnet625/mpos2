package net.palweb.reservas;

import android.app.AlertDialog;
import android.graphics.*;
import android.text.*;
import android.util.Base64;
import android.view.*;
import android.widget.*;
import org.json.*;
import java.util.*;

final class CakeEditor {
    interface Save { void accept(JSONObject design); }
    private final MainActivity host;
    private final String scope;
    private final JSONObject options,old;
    private final LinearLayout form,steps;
    private final TextView price;
    private final EditText theme,text;
    private final CakePreview preview;
    private final ImageView photo;
    private final Button generate,removePhoto;
    private Spinner models,flavors,fillings,coverage,colors,extras;
    private CheckBox sweets;
    private String reference,identity;
    private JSONObject current;
    private AlertDialog dialog;
    private boolean rebuilding;

    CakeEditor(MainActivity host,JSONObject original) throws Exception {
        this.host=host; scope=host.api.scope();
        String rules=host.api.local().meta(scope,"cakes");
        if(rules.isEmpty()) try(Scanner scan=new Scanner(host.getAssets().open("cakes.json"),"UTF-8")) { rules=scan.useDelimiter("\\A").next(); }
        options=new JSONObject(rules); old=original==null?new JSONObject():original;
        reference=old.optString("referencia"); identity=CakeDesign.identity(old);
        form=host.column(); preview=new CakePreview(host); form.addView(preview,-1,host.dp(175));
        price=host.label("",18); form.addView(price);
        models=spinner(form,"Modelo",CakeDesign.keys(options.getJSONObject("modelos")),old.optString("model"),true);
        steps=host.column(); form.addView(steps);
        theme=field("Decoración o tema, sin datos personales","tema",180);
        text=field("Dedicatoria sobre el cake","dedicatoria",80);
        photo=new ImageView(host); photo.setAdjustViewBounds(true); photo.setVisibility(View.GONE); form.addView(photo,-1,-2);
        removePhoto=host.button("Quitar propuesta de IA");
        removePhoto.setOnClickListener(v->{reference="";update();}); form.addView(removePhoto);
        generate=host.button("Generar propuesta con IA"); form.addView(generate);
        generate.setOnClickListener(v->host.dialogBuilder().setTitle("Propuesta de diseño")
            .setMessage("Se enviarán el modelo, las opciones y el tema a OpenAI. No incluyas datos personales en el tema. La dedicatoria queda fuera de la imagen. Esta operación puede generar un cargo al negocio.")
            .setNegativeButton("Cancelar",null).setPositiveButton("Generar",(d,w)->generate()).show());
        form.addView(host.label("La imagen es orientativa. Al guardar se adjunta la propuesta visible. El precio se calcula con las opciones del catálogo.",13));
        rebuild();
    }

    void show(Save save) {
        dialog=host.dialogBuilder().setTitle("Personalizar cake").setView(host.scroll(form)).setNegativeButton("Cancelar",null)
            .setPositiveButton("Usar diseño",(d,w)->{ if(current!=null) save.accept(current); }).show();
        update();
        if(!reference.isEmpty()) loadPhoto(host,scope,reference,photo);
    }

    private EditText field(String label,String key,int max) {
        form.addView(host.label(label,14));
        EditText input=new EditText(host); input.setFilters(new InputFilter[]{new InputFilter.LengthFilter(max)});
        input.setText(old.optString(key)); form.addView(input);
        input.addTextChangedListener(new TextWatcher(){
            public void beforeTextChanged(CharSequence s,int start,int count,int after){}
            public void onTextChanged(CharSequence s,int start,int before,int count){}
            public void afterTextChanged(Editable e){ update(); }
        });
        return input;
    }

    private List<String> list(String key) throws Exception {
        JSONArray data=options.getJSONArray(key); List<String> values=new ArrayList<>();
        for(int i=0;i<data.length();i++) values.add(data.getString(i));
        return values;
    }

    private Spinner spinner(LinearLayout parent,String title,List<String> values,String initial,boolean model) throws Exception {
        LinearLayout box=new LinearLayout(host); box.setOrientation(LinearLayout.VERTICAL);
        parent.addView(box); box.addView(host.label(title,14));
        Spinner picker=new Spinner(host); List<String> labels=new ArrayList<>();
        for(String key:values) labels.add(model?options.getJSONObject("modelos").getJSONObject(key).getString("nombre"):key);
        ArrayAdapter<String> adapter=new ArrayAdapter<>(host,android.R.layout.simple_spinner_item,labels);
        adapter.setDropDownViewResource(android.R.layout.simple_spinner_dropdown_item);
        picker.setAdapter(adapter); picker.setTag(values);
        picker.setSelection(Math.max(0,values.indexOf(initial))); box.addView(picker,-1,host.dp(48));
        picker.setOnItemSelectedListener(new AdapterView.OnItemSelectedListener(){
            public void onNothingSelected(AdapterView<?> p){}
            public void onItemSelected(AdapterView<?> p,View v,int i,long id){
                if(rebuilding) return;
                if(model && !value(picker).equals(steps.getTag())) rebuild(); else update();
            }
        });
        return picker;
    }
    private String value(Spinner picker) { return ((List<?>)picker.getTag()).get(picker.getSelectedItemPosition()).toString(); }

    private void rebuild() {
        rebuilding=true;
        try {
            steps.removeAllViews(); String model=value(models); steps.setTag(model);
            JSONObject rule=options.getJSONObject("modelos").getJSONObject(model);
            boolean custom=rule.has("coverage");
            flavors=spinner(steps,custom?"Panetela":"Sabor",custom?list("panetelas"):CakeDesign.keys(rule.getJSONObject("flavors")),old.optString("flavor"),false);
            if(custom) {
                fillings=spinner(steps,"Relleno",list("rellenos"),old.optString("filling","Fresa"),false);
                coverage=spinner(steps,"Cobertura",CakeDesign.keys(rule.getJSONObject("coverage")),old.optString("coverage"),false);
                colors=spinner(steps,"Color del merengue",list("colores"),old.optString("meringue_color"),false);
                List<String> choices=CakeDesign.keys(rule.getJSONObject("extras")); choices.remove("Confituras mixtas");
                extras=spinner(steps,"Extra",choices,old.optString("extra").split(" \\+ ")[0],false);
                sweets=new CheckBox(host); sweets.setText("Confituras mixtas"); sweets.setChecked(old.optString("extra").contains("Confituras mixtas"));
                sweets.setOnCheckedChangeListener((v,b)->update()); steps.addView(sweets);
            } else fillings=null;
        } catch(Exception e) { host.message("No se pudo abrir el modelo."); }
        finally { rebuilding=false; }
        update();
    }

    private void update() {
        if(rebuilding) return;
        try {
            JSONObject data=new JSONObject().put("model",value(models)).put("flavor",value(flavors))
                .put("tema",theme.getText().toString().trim()).put("dedicatoria",text.getText().toString().trim());
            if(fillings!=null) {
                String cover=value(coverage), extra=value(extras);
                ((View)colors.getParent()).setVisibility(cover.equals("Merengue incluido")?View.VISIBLE:View.GONE);
                if(sweets.isChecked()) extra=extra.equals("Sin extra")?"Confituras mixtas":extra+" + Confituras mixtas";
                data.put("filling",value(fillings)).put("coverage",cover).put("meringue_color",value(colors)).put("extra",extra);
            }
            current=CakeDesign.quote(options,data);
            if(!reference.isEmpty() && identity.equals(CakeDesign.identity(current))) current.put("referencia",reference);
            else { reference=""; photo.setTag(null); photo.setVisibility(View.GONE); }
            removePhoto.setVisibility(reference.isEmpty()?View.GONE:View.VISIBLE);
            if(dialog!=null && dialog.isShowing()) dialog.getButton(AlertDialog.BUTTON_POSITIVE).setText("Usar · "+current.getInt("precio")+" CUP");
            preview.cake=current; preview.invalidate(); price.setText(current.getInt("precio")+" CUP por unidad");
        } catch(Exception error) { current=null; price.setText("Revisa el modelo y sus opciones."); }
    }
    private void generate() {
        if(current==null) return;
        JSONObject request=current; generate.setEnabled(false); generate.setText("Generando propuesta…");
        dialog.getButton(AlertDialog.BUTTON_POSITIVE).setEnabled(false);
        host.background(()->{
            try {
                JSONObject data=host.api.query("generar",new JSONObject().put("cake",request));
                Bitmap image=decode(data);
                host.postUi(()->{
                    if(!host.active(scope)||!dialog.isShowing()) return;
                    if(current==null || !CakeDesign.identity(request).equals(CakeDesign.identity(current))) {host.message("Cambió el diseño. Genera otra propuesta.");return;}
                    reference=data.optString("referencia"); photo.setTag(reference); identity=CakeDesign.identity(request);
                    photo.setImageBitmap(image); photo.setVisibility(View.VISIBLE); update();
                });
            } finally { host.postUi(()->{generate.setEnabled(true); generate.setText("Generar propuesta con IA"); dialog.getButton(AlertDialog.BUTTON_POSITIVE).setEnabled(true);}); }
        });
    }
    private static Bitmap decode(JSONObject data) throws Exception {
        byte[] bytes=Base64.decode(data.getString("imagen"),Base64.DEFAULT);
        Bitmap image=BitmapFactory.decodeByteArray(bytes,0,bytes.length);
        if(image==null) throw new Exception("No se pudo abrir la propuesta.");
        return image;
    }
    static void loadPhoto(MainActivity host,String scope,String ref,ImageView target) {
        target.setTag(ref);
        host.background(()->{
            Bitmap image=decode(host.api.query("imagen",new JSONObject().put("referencia",ref)));
            host.postUi(()->{
                if(host.active(scope) && ref.equals(target.getTag())) {target.setImageBitmap(image);target.setVisibility(View.VISIBLE);}
            });
        });
    }
    static void gallery(MainActivity host,JSONArray items) {
        LinearLayout form=host.column();
        for(int i=0;i<items.length();i++) {
            JSONObject cake=items.optJSONObject(i).optJSONObject("cake"); if(cake==null) continue;
            CakePreview preview=new CakePreview(host); preview.cake=cake; form.addView(preview,-1,host.dp(180));
            form.addView(host.label(CakeDesign.summary(cake),15));
            if(cake.has("referencia")) {
                ImageView photo=new ImageView(host); photo.setAdjustViewBounds(true); form.addView(photo,-1,-2);
                loadPhoto(host,host.api.scope(),cake.optString("referencia"),photo);
            }
        }
        if(form.getChildCount()==0) {host.message("Esta reserva no tiene diseños móviles.");return;}
        host.dialogBuilder().setTitle("Diseños de la reserva").setView(host.scroll(form)).setPositiveButton("Cerrar",null).show();
    }
}
