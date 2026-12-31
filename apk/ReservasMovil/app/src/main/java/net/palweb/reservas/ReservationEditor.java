package net.palweb.reservas;

import android.app.AlertDialog;
import android.app.DatePickerDialog;
import android.app.TimePickerDialog;
import android.text.Editable;
import android.text.TextWatcher;
import android.view.View;
import android.widget.*;
import org.json.*;
import java.text.SimpleDateFormat;
import java.util.*;

final class ReservationEditor {
    private final MainActivity host;
    private final JSONObject original;
    private final JSONArray catalog;
    private final String scope;
    private final List<Item> items=new ArrayList<>();
    private final Calendar date=Calendar.getInstance(TimeZone.getTimeZone("America/Havana"));
    private LinearLayout list;
    private EditText shipping,abono;
    private TextView total;
    private boolean cake;
    private String zone="";
    private JSONObject zones;
    private Button selectZone;
    private void chooseZone() {
        List<String> labels=CakeDesign.keys(zones);
        labels.add(0,"Importe manual");
        host.dialogBuilder().setTitle("Municipio y barrio").setItems(labels.toArray(new String[0]),(d,i)->{
            zone=i==0?"":labels.get(i);
            shipping.setEnabled(i==0); selectZone.setText(i==0?"Calcular envío por barrio":zone);
            if(i>0) shipping.setText(zones.optString(zone));
        }).show();
    }
    private void design(JSONObject previous,CakeEditor.Save callback) {
        try { new CakeEditor(host,previous).show(callback); }
        catch(Exception e) { host.message("No se pudo abrir el diseñador. Actualiza el catálogo."); }
    }
    ReservationEditor(MainActivity host,JSONObject row,JSONArray catalog,String scope) { this.host=host; original=row; this.catalog=catalog; this.scope=scope; }
    private EditText field(LinearLayout form,String title,String value,int max,int input) {
        form.addView(host.label(title,14)); EditText edit=new EditText(host); edit.setText(value); edit.setInputType(input);
        edit.setFilters(new android.text.InputFilter[]{new android.text.InputFilter.LengthFilter(max)}); form.addView(edit); return edit;
    }
    private double number(EditText edit) { double value=Double.parseDouble(edit.getText().toString().trim().replace(',','.')); if((Double.isNaN(value) || Double.isInfinite(value)) || value<0) throw new IllegalArgumentException(); return value; }
    private String dateString() { SimpleDateFormat format=new SimpleDateFormat("yyyy-MM-dd HH:mm:ss",Locale.US); format.setTimeZone(date.getTimeZone()); return format.format(date.getTime()); }
    void show() throws Exception {
        cake="Web Cakes".equals(original.optString("canal_origen"));
        String selected=original.optString("fecha_reserva",host.defaultReservationDate());
        SimpleDateFormat parser=new SimpleDateFormat("yyyy-MM-dd HH:mm:ss",Locale.US); parser.setLenient(false); parser.setTimeZone(date.getTimeZone()); date.setTime(parser.parse(selected));
        LinearLayout form=new LinearLayout(host); form.setOrientation(LinearLayout.VERTICAL); form.setPadding(host.dp(16),host.dp(8),host.dp(16),host.dp(8));
        EditText name=field(form,"Nombre del cliente",original.optString("cliente_nombre"),100,android.text.InputType.TYPE_CLASS_TEXT|android.text.InputType.TYPE_TEXT_FLAG_CAP_WORDS);
        EditText phone=field(form,"Teléfono",original.optString("cliente_telefono"),50,android.text.InputType.TYPE_CLASS_PHONE);
        EditText address=field(form,"Dirección",original.optString("cliente_direccion"),255,android.text.InputType.TYPE_CLASS_TEXT|android.text.InputType.TYPE_TEXT_FLAG_CAP_SENTENCES);
        Button day=host.button("Fecha: "+selected.substring(0,10)), hour=host.button("Hora: "+selected.substring(11,16)); form.addView(day); form.addView(hour);
        day.setOnClickListener(v -> {
            DatePickerDialog picker=new DatePickerDialog(host,(view,y,m,d)->{date.set(y,m,d);day.setText("Fecha: "+dateString().substring(0,10));},date.get(Calendar.YEAR),date.get(Calendar.MONTH),date.get(Calendar.DAY_OF_MONTH)); host.trackDialog(picker); picker.show();
        });
        hour.setOnClickListener(v -> {
            TimePickerDialog picker=new TimePickerDialog(host,(view,h,m)->{date.set(Calendar.HOUR_OF_DAY,h);date.set(Calendar.MINUTE,m);date.set(Calendar.SECOND,0);hour.setText("Hora: "+dateString().substring(11,16));},date.get(Calendar.HOUR_OF_DAY),date.get(Calendar.MINUTE),true); host.trackDialog(picker); picker.show();
        });
        EditText notes=field(form,"Notas",original.optString("notas"),1000,android.text.InputType.TYPE_CLASS_TEXT|android.text.InputType.TYPE_TEXT_FLAG_MULTI_LINE);
        EditText method=null;
        list=new LinearLayout(host); list.setOrientation(LinearLayout.VERTICAL);
        if(cake) {
            form.addView(host.label("El diseño, los productos y el precio del pedido web se conservan.",14));
            JSONArray old=original.optJSONArray("items"); if(old!=null) for(int i=0;i<old.length();i++) { JSONObject item=old.getJSONObject(i); form.addView(host.label(item.optString("cantidad")+" × "+item.optString("nombre"),14)); }
        } else {
            method=field(form,"Método de pago",original.optString("metodo_pago","Efectivo"),50,android.text.InputType.TYPE_CLASS_TEXT);
            Button custom=host.button("＋ Cake a medida · Diseñar con IA"); form.addView(custom);
            custom.setOnClickListener(v->design(null,value->add("CAKE-A-MEDIDA",value.optString("descripcion"),1,value.optDouble("precio"),value)));
            form.addView(host.label("Buscar un producto por nombre o código",14));
            AutoCompleteTextView search=new AutoCompleteTextView(host); search.setSingleLine(); search.setThreshold(1); search.setHint("Producto");
            List<String> labels=new ArrayList<>(); Map<String,JSONObject> lookup=new HashMap<>();
            for(int i=0;i<catalog.length();i++) { JSONObject item=catalog.getJSONObject(i); String label=item.optString("nombre")+" · "+item.optString("codigo"); labels.add(label); lookup.put(label,item); }
            ArrayAdapter<String> adapter=new ArrayAdapter<>(host,android.R.layout.simple_dropdown_item_1line,labels); search.setAdapter(adapter); form.addView(search);
            search.setOnItemClickListener((parent,view,position,id)->{ JSONObject product=lookup.get(adapter.getItem(position)); if(product!=null) { String code=product.optString("codigo"), title=product.optString("nombre");
                Runnable plain=()->add(code,title,1,product.optDouble("precio"),null);
                if((title+" "+product.optString("categoria")).toLowerCase(Locale.ROOT).matches(".*(cake|pastel|tarta|torta).*"))
                    host.dialogBuilder().setTitle(title).setMessage("¿Personalizar este producto con los precios de Cakes?")
                        .setNeutralButton("Sin cambios",(a,b)->plain.run()).setPositiveButton("Personalizar",(a,b)->design(null,c->add(code,title,1,c.optDouble("precio"),c))).show();
                else plain.run(); search.setText(""); } });
            if(catalog.length()==0) form.addView(host.label("Sin catálogo guardado. Conéctate para descargar los productos antes de agregar otros.",13));
            form.addView(list);
            shipping=field(form,"Mensajería (CUP)",original.optString("costo_mensajeria","0"),15,8194);
            String stored=host.api.local().meta(scope,"zonas");
            zones=stored.isEmpty()?new JSONObject():new JSONObject(stored);
            zone=original.optString("zona");
            selectZone=host.button(zone.isEmpty()?"Calcular envío por barrio":zone); form.addView(selectZone);
            shipping.setEnabled(zone.isEmpty()); selectZone.setEnabled(zones.length()>0 || !zone.isEmpty());
            selectZone.setOnClickListener(v->chooseZone());
            if(original.optInt("id",0)==0) abono=field(form,"Abono inicial (CUP)","0",15,8194);
        }
        total=host.label("",21); form.addView(total);
        if(!cake) { JSONArray old=original.optJSONArray("items"); if(old!=null) for(int i=0;i<old.length();i++) { JSONObject item=old.getJSONObject(i); add(item.optString("codigo"),item.optString("nombre"),item.optDouble("cantidad"),item.optDouble("precio"),item.optJSONObject("cake")); } shipping.addTextChangedListener(watcher()); }
        updateTotal();
        form.addView(host.label("Se guarda primero en este teléfono y se envía al recuperar conexión. Los cambios pendientes aparecen en el calendario.",13));
        ScrollView scroll=new ScrollView(host); scroll.addView(form);
        int id=original.optInt("id",0); final EditText payment=method;
        AlertDialog dialog=host.dialogBuilder().setTitle(id==0?"Nueva reserva":id<0?"Editar reserva local":"Editar reserva #"+id).setView(scroll).setNegativeButton("Cancelar",null).setPositiveButton("Guardar",null).create();
        dialog.setOnShowListener(v->dialog.getButton(AlertDialog.BUTTON_POSITIVE).setOnClickListener(w->{
            try {
                if(name.getText().toString().trim().isEmpty()) { name.setError("Escribe el nombre."); return; }
                JSONObject values=new JSONObject().put("cliente_nombre",name.getText().toString().trim()).put("cliente_telefono",phone.getText().toString().trim()).put("cliente_direccion",address.getText().toString().trim()).put("fecha_reserva",dateString()).put("notas",notes.getText().toString().trim());
                if(!cake) {
                    if(items.isEmpty()) throw new IllegalArgumentException("Agrega al menos un producto.");
                    JSONArray products=new JSONArray(); for(Item item:items) { double quantity=Math.round(number(item.quantity)*1000.0)/1000.0; if(quantity<=0 || quantity>1000000) throw new IllegalArgumentException("La cantidad debe ser mayor que cero."); double price=Math.round(number(item.price)*100.0)/100.0;if(price>1000000000)throw new IllegalArgumentException("Revisa el precio unitario.");if(item.design!=null && Math.floor(quantity)!=quantity) throw new IllegalArgumentException("Indica una cantidad entera de cakes.");
                        products.put(new JSONObject().put("codigo",item.code).put("nombre",item.design==null?item.name:item.design.getString("descripcion")).put("cantidad",quantity).put("precio",price).put("cake",item.design)); }
                    if(calculateTotal()>1000000000)throw new IllegalArgumentException("El total supera el importe permitido.");
                    values.put("editor_cakes",true).put("zona",zone).put("items",products).put("costo_mensajeria",Math.round(number(shipping)*100.0)/100.0).put("metodo_pago",payment.getText().toString().trim());
                    if(abono!=null) { double paid=Math.round(number(abono)*100.0)/100.0; if(paid>calculateTotal()) throw new IllegalArgumentException("El abono no puede superar el total."); values.put("abono",paid); }
                    else if(original.optDouble("abono",0)>calculateTotal()) throw new IllegalArgumentException("El total no puede ser menor que el abono registrado.");
                }
                Runnable save=()->host.saveReservation(id,values,scope,dialog);
                Calendar now=Calendar.getInstance(date.getTimeZone());
                if(now.get(Calendar.YEAR)!=date.get(Calendar.YEAR) || now.get(Calendar.MONTH)!=date.get(Calendar.MONTH)) {
                    Calendar one=Calendar.getInstance(TimeZone.getTimeZone("UTC")),two=Calendar.getInstance(TimeZone.getTimeZone("UTC")); one.clear();two.clear();one.set(now.get(Calendar.YEAR),now.get(Calendar.MONTH),now.get(Calendar.DAY_OF_MONTH));two.set(date.get(Calendar.YEAR),date.get(Calendar.MONTH),date.get(Calendar.DAY_OF_MONTH)); long days=Math.round((two.getTimeInMillis()-one.getTimeInMillis())/86400000.0);
                    host.dialogBuilder().setMessage("La reserva es para "+dateString()+", "+(days>=0?"dentro de "+days+" días":"hace "+Math.abs(days)+" días")+". ¿Confirmas la fecha y el año?").setNegativeButton("Revisar",null).setPositiveButton("Guardar",(a,b)->save.run()).show();
                } else save.run();
            } catch(Exception error) { host.message(error.getMessage()==null?"Revisa las cantidades y los importes.":error.getMessage()); }
        })); dialog.show();
    }
    private TextWatcher watcher() { return new TextWatcher(){public void beforeTextChanged(CharSequence s,int start,int count,int after){}public void onTextChanged(CharSequence s,int start,int before,int count){updateTotal();}public void afterTextChanged(Editable e){}}; }
    private double calculateTotal() { if(cake) return original.optDouble("total"); double amount=Math.round(number(shipping)*100.0)/100.0; for(Item item:items) amount+=Math.round((Math.round(number(item.quantity)*1000.0)/1000.0)*(Math.round(number(item.price)*100.0)/100.0)*100.0)/100.0; return Math.round(amount*100.0)/100.0; }
    private void updateTotal() { if(total==null) return; try { total.setText(String.format(Locale.US,"Total: %,.2f CUP",calculateTotal())); } catch(Exception e) { total.setText("Revisa las cantidades y los precios"); } }
    private void add(String code,String name,double quantity,double price,JSONObject initial) {
        if(items.size()>=200) { host.message("Puedes agregar hasta 200 productos."); return; }
        LinearLayout box=new LinearLayout(host); box.setOrientation(LinearLayout.VERTICAL); box.setPadding(0,host.dp(8),0,host.dp(8)); TextView title=host.label(name+" · "+code,14); box.addView(title);
        LinearLayout numbers=new LinearLayout(host); box.addView(numbers);
        EditText qty=new EditText(host); qty.setInputType(8194); qty.setHint("Cantidad"); qty.setText(String.valueOf(quantity)); LinearLayout quantityBox=new LinearLayout(host);quantityBox.setOrientation(LinearLayout.VERTICAL);quantityBox.addView(host.label("Cantidad",12));quantityBox.addView(qty);numbers.addView(quantityBox,new LinearLayout.LayoutParams(0,-2,1));
        EditText amount=new EditText(host); amount.setInputType(8194); amount.setHint("Precio"); amount.setText(String.valueOf(price)); LinearLayout priceBox=new LinearLayout(host);priceBox.setOrientation(LinearLayout.VERTICAL);priceBox.addView(host.label("Precio unitario (CUP)",12));priceBox.addView(amount);numbers.addView(priceBox,new LinearLayout.LayoutParams(0,-2,1));
        Item item=new Item(code,name,qty,amount); items.add(item); list.addView(box);
        Button customize=host.button("Personalizar como cake"); box.addView(customize);
        CakeEditor.Save apply=c->{
            item.design=c; title.setText(CakeDesign.summary(c)+" · "+code);
            amount.setText(c.optString("precio")); amount.setEnabled(false);
            customize.setText("Editar diseño del cake"); updateTotal();
        };
        if(initial!=null) apply.accept(initial);
        customize.setOnClickListener(v->design(item.design,apply));
        Button remove=host.button("Quitar"); box.addView(remove);
        qty.addTextChangedListener(watcher()); amount.addTextChangedListener(watcher()); remove.setOnClickListener(v->{items.remove(item);list.removeView(box);updateTotal();}); updateTotal();
    }
    private static final class Item { JSONObject design; final String code,name; final EditText quantity,price; Item(String code,String name,EditText quantity,EditText price){this.code=code;this.name=name;this.quantity=quantity;this.price=price;} }
}
