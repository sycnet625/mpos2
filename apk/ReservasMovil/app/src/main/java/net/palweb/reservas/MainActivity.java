package net.palweb.reservas;

import android.app.*;
import android.content.*;
import android.net.Uri;
import android.os.*;
import android.graphics.Color;
import android.graphics.Typeface;
import android.graphics.drawable.GradientDrawable;
import android.view.*;
import android.widget.*;
import org.json.*;
import java.text.*;
import java.util.*;

public class MainActivity extends Activity {
    Api api;
    boolean active(String scope) { return !locked && api.hasAccess() && scope.equals(api.scope()); }
    LinearLayout column() {
        LinearLayout form=new LinearLayout(this);
        form.setOrientation(LinearLayout.VERTICAL);
        form.setPadding(dp(14),dp(8),dp(14),dp(8));
        return form;
    }
    ScrollView scroll(View content) { ScrollView sc=new ScrollView(this); sc.addView(content); return sc; }
    private SecureStore secure;
    JSONObject printPending;
    private CancellationSignal biometric;
    private DeliveryScreen delivery;
    static volatile boolean visibleForLocation=false;
    private boolean locked=false;
    private boolean permissionSetup=false;
    private int accessGeneration=0;
    private final List<AlertDialog> dialogs=new ArrayList<>();
    private LinearLayout root, content;
    private TextView syncLabel;
    private Calendar month = Agenda.today();
    private JSONArray reservations = new JSONArray();
    private int selected = month.get(Calendar.DAY_OF_MONTH);
    private boolean offline=false, visible=false, calendarVisible=false;
    private final Handler handler = new Handler(Looper.getMainLooper());
    interface Work { void run() throws Exception; }
    void background(Work w) { new Thread(() -> { try { w.run(); } catch (Exception e) { postUi(() -> message(e.getMessage() == null ? "No se pudo conectar." : e.getMessage())); } }).start(); }
    void postUi(Runnable action) { handler.post(()->{if(!isFinishing() && !isDestroyed()) action.run();}); }
    void message(String s) { Toast.makeText(this, s, Toast.LENGTH_LONG).show(); }
    @Override public void onCreate(Bundle b) {
        setTheme(dark() ? android.R.style.Theme_Material_NoActionBar : android.R.style.Theme_Material_Light_NoActionBar);
        super.onCreate(b); api = new Api(this); secure=new SecureStore(this);
        ReminderJob.schedule(this);
        // El PIN propio sustituye el bloqueo anterior mediante credenciales del teléfono.
        if(secure.pinEnabled()) { locked=true; showPinScreen(); } else startApp();
    }
    AlertDialog.Builder dialogBuilder() {
        return new AlertDialog.Builder(this) {
            @Override public AlertDialog create() {
                AlertDialog dialog=super.create(); dialogs.add(dialog);
                dialog.setOnDismissListener(d -> dialogs.remove(dialog)); return dialog;
            }
        };
    }
    void forget(AlertDialog dialog) {dialogs.remove(dialog);}
    void trackDialog(AlertDialog dialog) { dialogs.add(dialog); dialog.setOnDismissListener(d->dialogs.remove(dialog)); }
    String defaultReservationDate() { return String.format(Locale.US,"%04d-%02d-%02d 12:00:00",month.get(Calendar.YEAR),month.get(Calendar.MONTH)+1,selected); }
    String syncBadge(JSONObject row) { String state=row.optString("_sync"); return state.equals("conflicto")?" · CONFLICTO":state.equals("error")?" · REVISAR ENVÍO":row.optInt("_pendientes")>0?" · PENDIENTE DE ENVÍO":""; }
    EditText pinField(String hint) {
        EditText field=new EditText(this); field.setSingleLine(); field.setHint(hint);
        field.setInputType(android.text.InputType.TYPE_CLASS_NUMBER|android.text.InputType.TYPE_NUMBER_VARIATION_PASSWORD);
        field.setFilters(new android.text.InputFilter[]{new android.text.InputFilter.LengthFilter(4)});
        return field;
    }
    private void unlockBiometric() {
        if(Build.VERSION.SDK_INT<28 || !locked || secure.pinWaitSeconds()>0) return;
        int generation=accessGeneration;
        if(biometric!=null) biometric.cancel();
        CancellationSignal signal=new CancellationSignal(); biometric=signal;
        new android.hardware.biometrics.BiometricPrompt.Builder(this).setTitle("Desbloquear Reservas")
            .setNegativeButton("Usar PIN",getMainExecutor(),(d,w)->{}).build()
            .authenticate(signal,getMainExecutor(),new android.hardware.biometrics.BiometricPrompt.AuthenticationCallback(){
                @Override public void onAuthenticationSucceeded(android.hardware.biometrics.BiometricPrompt.AuthenticationResult result) {
                    if(locked && !signal.isCanceled() && generation==accessGeneration && secure.pinEnabled()) { locked=false; startApp(); }
                }
                @Override public void onAuthenticationError(int code,CharSequence error) {
                    if(!signal.isCanceled() && locked) message("Puedes usar el PIN. "+error);
                }
            });
    }
    void showPinScreen() {
        setup(); getWindow().addFlags(WindowManager.LayoutParams.FLAG_SECURE);
        root.addView(label("Desbloquear Reservas",24)); root.addView(label("Introduce tu PIN de 4 dígitos",15));
        EditText pin=pinField("PIN"); root.addView(pin); Button open=button("Desbloquear"); root.addView(open);
        if(Build.VERSION.SDK_INT>=28 && getSharedPreferences("ajustes",0).getBoolean("biometria",false)) {
            Button bio=button("Huella o biometría"); root.addView(bio); bio.setOnClickListener(v->unlockBiometric());
        }
        TextView error=label("",14); root.addView(error);
        open.setOnClickListener(v -> {
            try {
                long wait=secure.pinWaitSeconds();
                if(wait>0) { error.setText("Espera "+wait+" segundos antes de volver a intentarlo."); return; }
                if(!pin.getText().toString().matches("[0-9]{4}")) { error.setText("Introduce los 4 dígitos del PIN."); return; }
                if(!secure.checkPin(pin.getText().toString())) { pin.setText(""); error.setText(secure.pinWaitSeconds()>0?"Demasiados intentos. Espera 30 segundos.":"PIN incorrecto."); return; }
                pin.setText(""); locked=false; startApp();
            } catch(Exception e) { error.setText("No se pudo comprobar el PIN guardado en este teléfono."); }
        });
    }
    void configurePin(boolean initial, Runnable afterSave) {
        LinearLayout form=new LinearLayout(this); form.setOrientation(LinearLayout.VERTICAL); form.setPadding(dp(20),dp(8),dp(20),dp(8));
        form.addView(label("Elige un PIN de 4 dígitos. Con 0000 la app abre directamente sin pedir PIN.",15));
        EditText pin=pinField("Nuevo PIN"); EditText repeat=pinField("Repite el PIN");
        if(initial) { pin.setText("0000"); repeat.setText("0000"); }
        form.addView(pin); form.addView(repeat);
        AlertDialog dialog=dialogBuilder().setTitle(initial?"PIN de acceso opcional":"Cambiar PIN de la app")
            .setView(form).setNegativeButton(initial?"Abrir sin PIN":"Cancelar",(d,w) -> {
                if(initial) try { secure.setPin("0000"); afterSave.run(); } catch(Exception e) { message("No se pudo guardar el PIN."); }
            }).setPositiveButton("Guardar",null).create();
        dialog.setCancelable(!initial);
        dialog.setOnShowListener(v -> dialog.getButton(AlertDialog.BUTTON_POSITIVE).setOnClickListener(w -> {
            String value=pin.getText().toString();
            if(!value.matches("[0-9]{4}")) { pin.setError("Introduce exactamente 4 dígitos."); return; }
            if(!value.equals(repeat.getText().toString())) { repeat.setError("Los PIN no coinciden."); return; }
            try { secure.setPin(value); if(value.equals("0000"))getSharedPreferences("ajustes",0).edit().putBoolean("biometria",false).apply(); dialog.dismiss(); if(value.equals("0000")) getWindow().clearFlags(WindowManager.LayoutParams.FLAG_SECURE); else getWindow().addFlags(WindowManager.LayoutParams.FLAG_SECURE); message(value.equals("0000")?"Acceso directo activado.":"PIN activado."); afterSave.run(); }
            catch(Exception e) { message("No se pudo guardar el PIN."); }
        })); dialog.show();
    }
    void finishLogin() {
        if(locked || isFinishing() || isDestroyed()) return;
        Runnable open=() -> { SyncService.start(this); loadMonth(); checkUpdates(getIntent().getBooleanExtra("actualizar",false)); getIntent().removeExtra("actualizar"); };
        if(!secure.pinConfigured()) configurePin(true,open); else open.run();
    }
    void startApp() {
        if(locked) return;
        if(!getSharedPreferences("ajustes",MODE_PRIVATE).getBoolean("permisos_iniciales",false)) { if(!permissionSetup) initialPermissions(); return; }
        if(!secure.pinEnabled()) getWindow().clearFlags(WindowManager.LayoutParams.FLAG_SECURE); else getWindow().addFlags(WindowManager.LayoutParams.FLAG_SECURE);
        if(!api.hasAccess()) {
            if(secure.contains("reparto")) {
                try { openDriver(secure.get("reparto")); return; }
                catch(Exception e) { secure.remove("reparto"); }
            }
            loginScreen(); return;
        }
        boolean shown=false;
        try { JSONArray cached=api.cachedMonth(month); if(cached!=null) { reservations=cached; offline=true; showCalendar(); shown=true; } } catch(Exception ignored) {}
        if(!shown) { setup(); root.addView(label("Abriendo reservas…",20)); }
        final int generation=accessGeneration;
        background(() -> {
            try { api.verify(); postUi(() -> { if(locked) return; if(generation==accessGeneration && !locked) finishLogin(); }); }
            catch(Exception e) {
                JSONArray cached=api.cachedMonth(month);
                postUi(() -> { if(locked) return;
                    if(generation!=accessGeneration || locked) return;
                    if(e instanceof Api.SessionExpiredException) { loginScreen(); return; }
                    if(cached!=null) { reservations=cached; offline=true; showCalendar(); return; }
                    setup(); root.addView(label("No se pudo conectar. Tu acceso sigue guardado.",18));
                    Button retry=button("Reintentar"); root.addView(retry); retry.setOnClickListener(v -> startApp());
                    Button exit=button("Salir de la cuenta"); root.addView(exit); exit.setOnClickListener(v -> signOut());
                });
            }
        });
    }
    void signOut() {
        int pending=api.local().count(api.scope(),"");
        if(pending>0) { dialogBuilder().setTitle("Cambios pendientes").setMessage("Hay "+pending+" cambios guardados en este teléfono. Se conservarán para enviarlos al volver a entrar con esta misma cuenta.").setNegativeButton("Seguir trabajando",null).setPositiveButton("Salir",(d,w)->performSignOut()).show(); return; }
        performSignOut();
    }
    void performSignOut() {
        accessGeneration++;
        setup(); root.addView(label("Cerrando sesión…",20));
        stopService(new Intent(this,SyncService.class));
        stopService(new Intent(this,LocationService.class));
        background(() -> { PlatformNotifications.unsubscribe(this,api); api.logout(); getSystemService(NotificationManager.class).cancelAll(); ReservationWidget.refresh(this); postUi(() -> { if(locked) return; if(!locked) loginScreen(); }); });
    }
    @Override protected void onResume() { super.onResume(); visible=true; visibleForLocation=true; if(api!=null && api.hasAccess() && getSharedPreferences("ajustes",MODE_PRIVATE).getBoolean("permisos_iniciales",false)) SyncService.start(this); if(locked) showPinScreen(); handler.post(refreshVisible); }
    @Override protected void onPause() { visible=false; visibleForLocation=false; handler.removeCallbacks(refreshVisible); super.onPause(); }
    @Override protected void onStop() {
        super.onStop();
        if(biometric!=null) biometric.cancel();
        if(delivery!=null) delivery.stopSharing();
        if(!permissionSetup && secure!=null && secure.pinEnabled() && !isChangingConfigurations()) {
            locked=true; accessGeneration++;
            for(AlertDialog dialog:new ArrayList<>(dialogs)) dialog.dismiss();
            showPinScreen();
        }
    }
    private final Runnable refreshVisible=new Runnable() { public void run() {
        if(!visible) return;
        if(calendarVisible) { final int generation=accessGeneration; Calendar requested=(Calendar)month.clone(); background(() -> { try { api.verify(); SyncManager.flush(api); JSONArray data=api.month(requested); postUi(() -> { if(locked) return; if(generation==accessGeneration && visible && calendarVisible && month.get(Calendar.YEAR)==requested.get(Calendar.YEAR) && month.get(Calendar.MONTH)==requested.get(Calendar.MONTH)) { boolean changed=!reservations.toString().equals(data.toString()) || offline; reservations=data; offline=false; if(changed) showCalendar(); else if(syncLabel!=null) syncLabel.setText(syncSummary()); } }); } catch(Exception ignored) {} }); }
        handler.postDelayed(this,60000);
    }};
    TextView label(String text, int size) { TextView v = new TextView(this); v.setText(text); v.setTextSize(size); v.setTextColor(dark() ? Color.rgb(232,238,247) : Color.rgb(30,45,62)); v.setPadding(12,12,12,12); return v; }
    Button button(String text) { Button b = new Button(this); b.setText(text); b.setAllCaps(false); return b; }
    int themeMode() {
        SharedPreferences p=getSharedPreferences("apariencia",MODE_PRIVATE);
        return p.getInt("modo",p.contains("oscuro")?(p.getBoolean("oscuro",false)?2:1):0);
    }
    boolean dark() {
        int mode=themeMode();
        return mode==2 || (mode==0 && (getResources().getConfiguration().uiMode & android.content.res.Configuration.UI_MODE_NIGHT_MASK)==android.content.res.Configuration.UI_MODE_NIGHT_YES);
    }
    void toggleTheme() {
        dialogBuilder().setTitle("Apariencia").setSingleChoiceItems(new String[]{"Automático · seguir al teléfono","Claro","Oscuro"},themeMode(),(d,i)->{
            getSharedPreferences("apariencia",0).edit().putInt("modo",i).apply(); d.dismiss(); recreate();
        }).show();
    }
    void setup() {
        calendarVisible=false;
        ScrollView outer=new ScrollView(this); outer.setFillViewport(true);
        outer.setVerticalScrollBarEnabled(true); outer.setScrollbarFadingEnabled(false); outer.setScrollBarStyle(View.SCROLLBARS_INSIDE_INSET);
        if(Build.VERSION.SDK_INT>=35) {
            outer.setOnApplyWindowInsetsListener((view,insets)->{
                android.graphics.Insets safe=insets.getInsets(WindowInsets.Type.systemBars()|WindowInsets.Type.displayCutout()|WindowInsets.Type.ime());
                view.setPadding(safe.left,safe.top,safe.right,safe.bottom); return insets;
            });
        }
        root=new LinearLayout(this); root.setOrientation(LinearLayout.VERTICAL); root.setPadding(dp(20),dp(20),dp(20),dp(20));
        root.setBackgroundColor(dark()?Color.rgb(20,26,35):Color.rgb(246,248,251));
        outer.setBackgroundColor(dark()?Color.rgb(20,26,35):Color.rgb(246,248,251));
        outer.addView(root); setContentView(outer);
        if(Build.VERSION.SDK_INT>=35) {
            WindowInsetsController controller=getWindow().getInsetsController();
            if(controller!=null) {
                int flags=WindowInsetsController.APPEARANCE_LIGHT_STATUS_BARS|WindowInsetsController.APPEARANCE_LIGHT_NAVIGATION_BARS;
                controller.setSystemBarsAppearance(dark()?0:flags,flags);
            }
            outer.requestApplyInsets();
        }
    }
    void loginScreen() {
        if(locked) return;
        setup(); TextView title = label("Reservas PalWeb", 26); title.setTypeface(null, Typeface.BOLD); root.addView(title);
        root.addView(label("Conéctese con su cuenta de administrador", 15));
        Button theme = button("Apariencia"); root.addView(theme); theme.setOnClickListener(v -> toggleTheme());
        EditText url = new EditText(this); url.setSingleLine(); url.setText(api.base()); url.setHint("Dirección HTTPS de PalWeb"); root.addView(url);
        EditText user = new EditText(this); user.setSingleLine(); user.setHint("Usuario"); user.setText(api.savedUser()); root.addView(user);
        EditText pass = new EditText(this); pass.setSingleLine(); pass.setHint("Contraseña"); pass.setInputType(129); root.addView(pass);
        Button login = button("Iniciar sesión"); root.addView(login);
        Button driver=button("Entrar como repartidor"); root.addView(driver);
        driver.setOnClickListener(v->{
            EditText key=new EditText(this); key.setHint("Código de reparto"); key.setSingleLine(); key.setInputType(129);
            dialogBuilder().setTitle("Acceso de repartidor").setView(key).setNegativeButton("Cancelar",null).setPositiveButton("Entrar",(d,w)->{
                String code=key.getText().toString().trim(),server=url.getText().toString().trim();
                if(!code.matches("[a-f0-9]{32}")) {message("Código inválido.");return;}
                login.setEnabled(false); driver.setEnabled(false);
                background(()->{
                    try {
                        api.logout(); api.saveBase(server); api.driver(code,"ruta",new JSONObject().put("fecha",Agenda.date(Agenda.today())));
                        secure.put("reparto",code);
                        postUi(()->{if(!locked)openDriver(code);});
                    } finally {postUi(()->{login.setEnabled(true);driver.setEnabled(true);});}
                });
            }).show();
        });
        login.setOnClickListener(v -> { String u=user.getText().toString(), p=pass.getText().toString(), address=url.getText().toString().trim(); login.setEnabled(false); driver.setEnabled(false);
            background(() -> { try { api.saveBase(address); api.login(u,p); postUi(() -> { if(locked) return; pass.setText(""); if(!locked) finishLogin(); }); }
                finally { postUi(() -> {login.setEnabled(true);driver.setEnabled(true);}); } }); });
    }
    void openDriver(String key) {
        setup(); root.addView(label("PalWeb · Reparto",24));
        delivery=new DeliveryScreen(this,key,Agenda.date(Agenda.today()));
        Button route=button("Mis entregas"); root.addView(route); route.setOnClickListener(v->delivery.show());
        Button update=button("Actualizar app"); root.addView(update); update.setOnClickListener(v->checkUpdates(true));
        Button exit=button("Salir de reparto"); exit.setTextColor(Color.WHITE); exit.setBackground(shape(Color.rgb(190,35,45),0,12)); root.addView(exit);
        exit.setOnClickListener(v->{delivery.stopSharing(); delivery=null; secure.remove("reparto"); loginScreen();});
        delivery.show();
    }
    void loadMonth() {
        if(locked) return;
        final int generation=accessGeneration;
        Calendar requested = (Calendar) month.clone();
        boolean cachedShown=false;
        try { JSONArray cached=api.cachedMonth(requested); if(cached!=null) { reservations=cached; showCalendar(); cachedShown=true; } } catch(Exception ignored) {}
        if(!cachedShown) { setup(); root.addView(label("Cargando reservas…",20)); }
        background(() -> { try { api.verify(); SyncManager.flush(api); JSONArray data=api.month(requested); postUi(() -> { if(locked) return; if(!locked && generation==accessGeneration && sameMonth(requested)) { reservations=data; offline=false; showCalendar(); } });
            try { ReminderJob.check(this); } catch(Exception ignored) {} }
            catch(Exception e) { JSONArray cached=api.cachedMonth(requested); postUi(() -> { if(locked) return; if(locked || generation!=accessGeneration) return; if(cached!=null && (e.getMessage()==null || (e.getMessage()==null || !e.getMessage().contains("sesión")))) { reservations=cached; offline=true; showCalendar(); } else if(e instanceof Api.SessionExpiredException) { loginScreen(); } else { setup(); root.addView(label("No se pudo conectar. Tu acceso sigue guardado.",18)); Button retry=button("Reintentar"); root.addView(retry); retry.setOnClickListener(v -> loadMonth()); } }); } });
    }
    boolean sameMonth(Calendar requested) { return month.get(Calendar.YEAR)==requested.get(Calendar.YEAR) && month.get(Calendar.MONTH)==requested.get(Calendar.MONTH); }
    int dp(float value) { return Math.round(value * getResources().getDisplayMetrics().density); }
    GradientDrawable shape(int fill, int border, int radius) {
        GradientDrawable d = new GradientDrawable(); d.setColor(fill); d.setCornerRadius(dp(radius));
        if (border != 0) d.setStroke(dp(2), border); return d;
    }
    TextView action(String text) {
        TextView v=label(text,14); v.setGravity(Gravity.CENTER); v.setTypeface(null,Typeface.BOLD);
        v.setPadding(dp(8),dp(8),dp(8),dp(8));
        v.setBackground(shape(dark()?Color.rgb(43,54,72):Color.WHITE,0,12)); return v;
    }
    String syncSummary() { String time=new SimpleDateFormat("dd/MM HH:mm",new Locale("es")).format(new Date(api.cacheTime(month))); return reservations.length()+" reservas · "+api.local().count(api.scope(),"")+" cambios pendientes · "+(offline?"SIN CONEXIÓN · ":"Actualizado ")+time; }
    void showCalendar() {
        if(locked) return;
        setup(); calendarVisible=true;
        TextView eyebrow=label("PALWEB  /  RESERVAS",11); eyebrow.setTypeface(null,Typeface.BOLD);
        eyebrow.setTextColor(dark()?Color.rgb(166,185,210):Color.rgb(94,114,142)); root.addView(eyebrow);
        LinearLayout bar=new LinearLayout(this); bar.setGravity(Gravity.CENTER_VERTICAL); root.addView(bar);
        TextView prev=action("‹"); prev.setTextSize(23); bar.addView(prev,new LinearLayout.LayoutParams(dp(42),dp(42)));
        String heading=new SimpleDateFormat("MMMM yyyy",new Locale("es")).format(month.getTime());
        heading=heading.substring(0,1).toUpperCase(new Locale("es"))+heading.substring(1);
        TextView title=label(heading,21); title.setGravity(Gravity.CENTER); title.setTypeface(null,Typeface.BOLD);
        bar.addView(title,new LinearLayout.LayoutParams(0,-2,1));
        TextView next=action("›"); next.setTextSize(23); bar.addView(next,new LinearLayout.LayoutParams(dp(42),dp(42)));
        prev.setOnClickListener(v -> { month.add(Calendar.MONTH,-1); selected=1; loadMonth(); });
        next.setOnClickListener(v -> { month.add(Calendar.MONTH,1); selected=1; loadMonth(); });
        TextView summary=label(syncSummary(),12); syncLabel=summary;
        summary.setTextColor(dark()?Color.rgb(176,191,210):Color.rgb(97,111,130)); root.addView(summary);
        LinearLayout actions=new LinearLayout(this); root.addView(actions);
        TextView refresh=action("↻ Actualizar"), theme=action("◐ Tema"), logout=action("Salir");
        for(TextView a:new TextView[]{refresh,theme,logout}) { LinearLayout.LayoutParams p=new LinearLayout.LayoutParams(0,dp(38),1); p.setMargins(dp(2),0,dp(2),dp(7)); actions.addView(a,p); }
        logout.setBackground(shape(Color.rgb(190,35,45),0,12)); logout.setTextColor(Color.WHITE);
        refresh.setOnClickListener(v -> loadMonth()); theme.setOnClickListener(v -> toggleTheme());
        logout.setOnClickListener(v -> signOut());
        LinearLayout links=new LinearLayout(this); root.addView(links);
        TextView agenda=action("☷ Agenda"), settings=action("⚙ Ajustes"), update=action("⬆ Actualizar app");
        for(TextView v:new TextView[]{agenda,settings,update}) { LinearLayout.LayoutParams p=new LinearLayout.LayoutParams(0,dp(38),1); p.setMargins(dp(2),0,dp(2),dp(7)); links.addView(v,p); }
        agenda.setOnClickListener(v -> showAgenda()); settings.setOnClickListener(v -> settings()); update.setOnClickListener(v -> checkUpdates(true));
        LinearLayout work=new LinearLayout(this); root.addView(work);
        TextView create=action("＋ Nueva"), pending=action("☷ Pendientes"), diagnosis=action("ⓘ Diagnóstico");
        for(TextView action:new TextView[]{create,pending,diagnosis}) { LinearLayout.LayoutParams params=new LinearLayout.LayoutParams(0,dp(42),1); params.setMargins(dp(2),0,dp(2),dp(7)); work.addView(action,params); }
        create.setOnClickListener(v->editReservation(new JSONObject())); pending.setOnClickListener(v->showPending()); diagnosis.setOnClickListener(v->showDiagnostics());
        LinearLayout tools=new LinearLayout(this); root.addView(tools);
        TextView panel=action("Panel"),find=action("Buscar"),routes=action("Reparto");
        for(TextView a:new TextView[]{panel,find,routes}) {
            LinearLayout.LayoutParams p=new LinearLayout.LayoutParams(0,dp(42),1); p.setMargins(dp(2),0,dp(2),dp(7));tools.addView(a,p);
        }
        panel.setOnClickListener(v->Agenda.dashboard(this));
        find.setOnClickListener(v->Agenda.search(this));
        routes.setOnClickListener(v->{delivery=new DeliveryScreen(this,null,defaultReservationDate().substring(0,10)); delivery.show();});
        TextView legend=label("Amarillo: pendientes · Azul: confirmadas, en curso o mixtas\nVerde agua: listas · Verde: completadas · Rojo: canceladas",12); root.addView(legend);
        GridLayout grid=new GridLayout(this); grid.setColumnCount(7); root.addView(grid);
        for(String d:new String[]{"LUN","MAR","MIÉ","JUE","VIE","SÁB","DOM"}) {
            TextView h=label(d,10); h.setPadding(0,dp(5),0,dp(5)); h.setGravity(Gravity.CENTER);
            h.setTypeface(null,Typeface.BOLD); h.setTextColor(dark()?Color.rgb(153,169,191):Color.rgb(105,119,138)); grid.addView(h,cell());
        }
        Calendar first=(Calendar)month.clone(); first.set(Calendar.DAY_OF_MONTH,1);
        int offset=(first.get(Calendar.DAY_OF_WEEK)+5)%7;
        for(int i=0;i<offset;i++) { TextView empty=label("",10); empty.setPadding(0,0,0,0); grid.addView(empty,cell()); }
        Calendar now=Calendar.getInstance();
        for(int d=1;d<=first.getActualMaximum(Calendar.DAY_OF_MONTH);d++) {
            final int day=d; int n=countDay(d); boolean today=now.get(Calendar.YEAR)==month.get(Calendar.YEAR) && now.get(Calendar.MONTH)==month.get(Calendar.MONTH) && now.get(Calendar.DAY_OF_MONTH)==d;
            LinearLayout box=new LinearLayout(this); box.setOrientation(LinearLayout.VERTICAL); box.setGravity(Gravity.CENTER); box.setPadding(0,dp(4),0,dp(4));
            int fill=statusColor(dayState(d));
            int border=d==selected?(dark()?Color.rgb(135,190,255):Color.rgb(41,104,191)):(today?(dark()?Color.rgb(139,156,179):Color.rgb(148,165,187)):0);
            box.setBackground(shape(fill,border,10));
            TextView number=label(String.valueOf(d),15); number.setGravity(Gravity.CENTER); number.setPadding(0,0,0,0); number.setTypeface(null,Typeface.BOLD);
            if(n>0) number.setTextColor(Color.rgb(25,43,61)); box.addView(number);
            TextView badge=label(n>0?(n==1?"1 reserva":n+" reservas"):(today?"HOY":" "),9); badge.setGravity(Gravity.CENTER); badge.setPadding(0,0,0,0);
            badge.setTextColor(n>0?Color.rgb(25,43,61):(dark()?Color.rgb(168,184,204):Color.rgb(112,127,148))); box.addView(badge);
            GridLayout.LayoutParams p=cell(); p.height=dp(48); grid.addView(box,p); box.setOnClickListener(v -> { selected=day; showCalendar(); });
        }
        TextView sub=label("Reservas del día " + selected,18); sub.setTypeface(null,Typeface.BOLD); root.addView(sub);
        content=new LinearLayout(this); content.setOrientation(LinearLayout.VERTICAL); root.addView(content);
        int found=0;
        for(int i=0;i<reservations.length();i++) {
            JSONObject r=reservations.optJSONObject(i); if(r==null || !matches(r,selected)) continue; found++;
            String date=r.optString("fecha_reserva"); String time=date.length()>=16?date.substring(11,16):"";
            TextView item=label(time+"   "+r.optString("cliente_nombre","Cliente")+"\n"+ReservationStatus.label(r.optString("estado_reserva"))+syncBadge(r)+"     ›",15);
            item.setPadding(dp(16),dp(12),dp(12),dp(12)); item.setBackground(shape(statusColor(r.optString("estado_reserva")),0,12)); item.setTextColor(Color.rgb(25,43,61));
            LinearLayout.LayoutParams p=new LinearLayout.LayoutParams(-1,-2); p.setMargins(0,0,0,dp(7)); content.addView(item,p); item.setOnClickListener(v -> detail(r.optInt("id")));
        }
        if(found==0) content.addView(label("No hay reservas para este día.",15));
    }
    GridLayout.LayoutParams cell() { GridLayout.LayoutParams p=new GridLayout.LayoutParams(); p.width=0; p.height=-2; p.columnSpec=GridLayout.spec(GridLayout.UNDEFINED,1f); p.setMargins(dp(2),dp(2),dp(2),dp(2)); return p; }
    boolean matches(JSONObject r,int day) { String date=String.format(Locale.US,"%04d-%02d-%02d",month.get(Calendar.YEAR),month.get(Calendar.MONTH)+1,day); return r.optString("fecha_reserva").startsWith(date); }
    String dayState(int day) {
        List<String> states=new ArrayList<>();
        for(int i=0;i<reservations.length();i++) { JSONObject r=reservations.optJSONObject(i); if(r!=null && matches(r,day)) states.add(r.optString("estado_reserva")); }
        return ReservationStatus.dayState(states);
    }
    int statusColor(String state) {
        if(state.isEmpty()) return dark()?Color.rgb(38,48,64):Color.WHITE;
        switch(ReservationStatus.normalize(state)) {
            case "PENDIENTE": return Color.rgb(255,216,92);
            case "LISTO": return Color.rgb(90,220,195);
            case "ENTREGADO": return Color.rgb(134,220,163);
            case "CANCELADO": return Color.rgb(255,150,150);
            default: return Color.rgb(145,198,255);
        }
    }
    int countDay(int d) { int n=0; for(int i=0;i<reservations.length();i++){ JSONObject r=reservations.optJSONObject(i); if(r!=null && matches(r,d)) n++; } return n; }
    void checkUpdates(boolean manual) {
        android.content.SharedPreferences p=getSharedPreferences("actualizaciones",MODE_PRIVATE);
        if(!manual && System.currentTimeMillis()-p.getLong("ultima",0)<24L*60*60*1000) return;
        background(() -> { try {
            Updater updater=new Updater(this); JSONObject info; int current=updater.currentVersion();
            try { info=updater.check(); }
            catch(Exception disconnected) {
                JSONObject saved=new JSONObject(p.getString("lista","{}"));
                if(saved.optInt("version_code")<=current || !updater.ready(saved)) throw disconnected;
                info=saved;
            }
            final JSONObject release=info;
            if(info.optInt("version_code")>current && !manual && p.getBoolean("auto",true)) updater.download(info);
            boolean ready=updater.ready(info);
            p.edit().putLong("ultima",System.currentTimeMillis()).apply();
            postUi(() -> { if(locked) return;
                if(locked || isFinishing() || isDestroyed()) return;
                if(release.optInt("version_code")<=current) { if(manual) message("La aplicación está actualizada."); return; }
                dialogBuilder().setTitle("Actualización disponible")
                    .setMessage("Está disponible la versión "+release.optString("version_name")+(ready?". Descarga verificada. ¿Instalar ahora?":". ¿Desea descargarla e instalarla?"))
                    .setNegativeButton("Ahora no",null).setPositiveButton("Actualizar",(d,w) -> beginUpdate(release)).show();
            });
        } catch(Exception e) { if(manual) postUi(() -> message("No se pudo comprobar la actualización. Revise la conexión.")); } });
    }
    void beginUpdate(JSONObject info) {
        if(Build.VERSION.SDK_INT>=26 && !getPackageManager().canRequestPackageInstalls()) {
            dialogBuilder().setTitle("Permitir instalación")
                .setMessage("Active el permiso para instalar actualizaciones de Reservas. Después vuelva a pulsar Actualizar app.")
                .setNegativeButton("Cancelar",null).setPositiveButton("Abrir ajustes",(d,w) -> {
                    try { startActivity(new Intent(android.provider.Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,Uri.parse("package:"+getPackageName()))); }
                    catch(Exception e) { message("No se pudieron abrir los ajustes de instalación."); }
                }).show(); return;
        }
        message("Preparando actualización…");
        background(() -> { new Updater(this).download(info); postUi(() -> { if(locked) return;
            try {
                Uri uri=Uri.parse("content://net.palweb.reservas.actualizaciones/actualizacion.apk");
                Intent install=new Intent(Intent.ACTION_VIEW).setDataAndType(uri,"application/vnd.android.package-archive").addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
                install.setClipData(ClipData.newRawUri("Actualización",uri)); startActivity(install);
            } catch(Exception e) { message("No se pudo abrir el instalador de Android."); }
        }); });
    }
    void initialPermissions() {
        permissionSetup=true;
        setup(); root.addView(label("Permisos de Reservas",24));
        root.addView(label("La app pedirá permiso para notificaciones, ubicación y actualizaciones. El registro del terminal está activado por defecto: captura cada 5 minutos en movimiento o cada 15 en reposo y envía cada 20, con ahorro adicional por horario y batería. Puedes desactivarlo en Ajustes.",16));
        Button approve=button("Configurar permisos"); root.addView(approve);
        Button later=button("Ahora no"); root.addView(later);
        later.setOnClickListener(v -> completeInitialPermissions());
        approve.setOnClickListener(v -> {
            approve.setEnabled(false); later.setEnabled(false);
            List<String> permissions=new ArrayList<>();
            if(Build.VERSION.SDK_INT>=33 && checkSelfPermission("android.permission.POST_NOTIFICATIONS")!=android.content.pm.PackageManager.PERMISSION_GRANTED) permissions.add("android.permission.POST_NOTIFICATIONS");
            if(!DeviceTelemetry.locationGranted(this)) {
                permissions.add(android.Manifest.permission.ACCESS_FINE_LOCATION);
                permissions.add(android.Manifest.permission.ACCESS_COARSE_LOCATION);
            }
            if(permissions.isEmpty()) initialBackgroundPermission();
            else requestPermissions(permissions.toArray(new String[0]),80);
        });
    }
    void initialBackgroundPermission() {
        if(!DeviceTelemetry.locationGranted(this) || DeviceTelemetry.backgroundGranted(this)) { initialInstallPermission(); return; }
        dialogBuilder().setTitle("Ubicación con la app cerrada")
            .setMessage("Para registrar la ubicación también con la app cerrada, permite la ubicación en segundo plano. Android puede pedirte elegir Permitir siempre dentro de los permisos de ubicación. Puedes desactivar el envío en Ajustes de la app.")
            .setNegativeButton("Ahora no",(d,w) -> initialInstallPermission())
            .setPositiveButton("Configurar ubicación",(d,w) -> {
                if(Build.VERSION.SDK_INT==29) requestPermissions(new String[]{android.Manifest.permission.ACCESS_BACKGROUND_LOCATION},81);
                else {
                    try { startActivityForResult(new Intent(android.provider.Settings.ACTION_APPLICATION_DETAILS_SETTINGS,Uri.parse("package:"+getPackageName())),82); }
                    catch(Exception e) { message("No se pudieron abrir los permisos de ubicación."); initialInstallPermission(); }
                }
            }).setCancelable(false).show();
    }
    void initialInstallPermission() {
        if(Build.VERSION.SDK_INT<26 || getPackageManager().canRequestPackageInstalls()) { completeInitialPermissions(); return; }
        dialogBuilder().setTitle("Permitir actualizaciones de la app")
            .setMessage("Android pide autorizar a Reservas para instalar sus actualizaciones. Activa Permitir desde esta fuente en la siguiente pantalla y vuelve a la app. Cada instalación seguirá pidiendo tu confirmación.")
            .setNegativeButton("Ahora no",(d,w) -> completeInitialPermissions())
            .setPositiveButton("Configurar permiso",(d,w) -> {
                try { startActivityForResult(new Intent(android.provider.Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,Uri.parse("package:"+getPackageName())),83); }
                catch(Exception e) { message("No se pudieron abrir los permisos de instalación."); completeInitialPermissions(); }
            }).setCancelable(false).show();
    }
    void completeInitialPermissions() {
        getSharedPreferences("ajustes",MODE_PRIVATE).edit().putBoolean("permisos_iniciales",true).apply();
        permissionSetup=false; startApp();
    }
    @Override protected void onActivityResult(int request,int result,Intent data) {
        super.onActivityResult(request,result,data);
        if(!permissionSetup) return;
        if(request==82) initialInstallPermission();
        else if(request==83) completeInitialPermissions();
    }
    void requestLocationAccess() {
        if(!DeviceTelemetry.locationGranted(this)) {
            requestPermissions(new String[]{android.Manifest.permission.ACCESS_FINE_LOCATION,android.Manifest.permission.ACCESS_COARSE_LOCATION},73);
        } else SyncService.start(this);
    }
    void requestBackgroundLocation() {
        if(!DeviceTelemetry.locationGranted(this)) { requestLocationAccess(); return; }
        if(DeviceTelemetry.backgroundGranted(this)) { message("La ubicación en segundo plano ya está permitida."); return; }
        dialogBuilder().setTitle("Ubicación en segundo plano")
            .setMessage("Si activas el registro del terminal, la app guardará su ubicación cada 5 minutos en movimiento o cada 15 en reposo y la enviará cada 20, también con la app cerrada cuando Android lo permita. De 1:00 a 6:00 envía cada hora; con batería ≤20 % captura y envía cada hora, y con ≤10 % cada 2 horas. Puedes desactivarlo en Ajustes. En los permisos de ubicación elige Permitir siempre si deseas este funcionamiento.")
            .setNegativeButton("Cancelar",null).setPositiveButton("Configurar permiso",(d,w) -> {
                if(Build.VERSION.SDK_INT==29) requestPermissions(new String[]{android.Manifest.permission.ACCESS_BACKGROUND_LOCATION},74);
                else startActivity(new Intent(android.provider.Settings.ACTION_APPLICATION_DETAILS_SETTINGS,Uri.parse("package:"+getPackageName())));
            }).show();
    }
    @Override public void onRequestPermissionsResult(int request,String[] permissions,int[] results) {
        super.onRequestPermissionsResult(request,permissions,results);
        if(request==92) {
            message(DeviceTelemetry.locationGranted(this)?"Pulsa Compartir para iniciar la ruta.":"Se requiere ubicación para compartir la ruta.");
            return;
        }
        if(request==91) {
            JSONObject job=printPending; printPending=null;
            if(job!=null && !locked && ReceiptPrinter.allowed(this)) ReceiptPrinter.choose(this,job);
            else message("La impresión requiere permiso de Bluetooth.");
            return;
        }
        if(request==80 && permissionSetup) { initialBackgroundPermission(); return; }
        if(request==81 && permissionSetup) { initialInstallPermission(); return; }
        if(request==73 || request==74) {
            if(DeviceTelemetry.locationGranted(this)) { SyncService.start(this); message("Permiso de ubicación actualizado."); }
            else message("Sin permiso de ubicación, el registro no enviará coordenadas.");
        }
    }
    void settings() {
        SharedPreferences prefs=getSharedPreferences("ajustes",MODE_PRIVATE);
        LinearLayout form=new LinearLayout(this); form.setOrientation(LinearLayout.VERTICAL); form.setPadding(dp(20),dp(8),dp(20),dp(8));
        CheckBox platform=new CheckBox(this); platform.setText("Recibir eventos de PalWeb en este teléfono"); platform.setChecked(PlatformNotifications.enabled(this,api)); form.addView(platform);
        Set<String> platformEvents=PlatformNotifications.selected(this,api);
        Button eventPicker=button("Elegir eventos ("+platformEvents.size()+")"); form.addView(eventPicker);
        eventPicker.setOnClickListener(v -> choosePlatformEvents(platformEvents,eventPicker));
        form.addView(label("Avisos de ventas, caja, reservas, cocina y bot. Se consultan aproximadamente cada minuto con el servicio activo; Android puede retrasarlos en segundo plano. La selección se aplica a los eventos nuevos después de sincronizar.",13));
        if(!PlatformNotifications.allowed(this)) {
            Button permission=button("Permitir notificaciones de Android"); form.addView(permission);
            permission.setOnClickListener(v -> {
                if(Build.VERSION.SDK_INT>=33 && checkSelfPermission("android.permission.POST_NOTIFICATIONS")!=android.content.pm.PackageManager.PERMISSION_GRANTED)
                    requestPermissions(new String[]{"android.permission.POST_NOTIFICATIONS"},84);
                else if(Build.VERSION.SDK_INT>=26) startActivity(new Intent("android.settings.APP_NOTIFICATION_SETTINGS").putExtra("android.provider.extra.APP_PACKAGE",getPackageName()));
                else startActivity(new Intent(android.provider.Settings.ACTION_APPLICATION_DETAILS_SETTINGS,Uri.parse("package:"+getPackageName())));
            });
        }
        String eventError=PlatformNotifications.status(this,api); if(!eventError.isEmpty()) form.addView(label(eventError,13));
        form.addView(label("Recordatorios del calendario",16));
        CheckBox news=new CheckBox(this); news.setText("Avisar de reservas nuevas"); news.setChecked(prefs.getBoolean("nuevas",true)); form.addView(news);
        CheckBox changes=new CheckBox(this); changes.setText("Avisar de cambios de estado"); changes.setChecked(prefs.getBoolean("cambios",true)); form.addView(changes);
        CheckBox reminders=new CheckBox(this); reminders.setText("Recordatorios de reservas"); reminders.setChecked(prefs.getBoolean("recordatorios",true)); form.addView(reminders);
        form.addView(label("Días de antelación (1 a 30)",14)); EditText days=new EditText(this); days.setInputType(2); days.setText(String.valueOf(prefs.getInt("dias",1))); form.addView(days);
        form.addView(label("Hora del aviso (0 a 23)",14)); EditText hour=new EditText(this); hour.setInputType(2); hour.setText(String.valueOf(prefs.getInt("hora",8))); form.addView(hour);
        Button changePin=button(secure.pinEnabled()?"Cambiar o desactivar PIN":"Configurar PIN de 4 dígitos"); form.addView(changePin);
        TextView pinSummary=label(secure.pinEnabled()?"PIN activado al abrir la app.":"PIN 0000: acceso directo, sin pedir PIN.",14); form.addView(pinSummary);
        changePin.setOnClickListener(v -> configurePin(false,() -> pinSummary.setText(secure.pinEnabled()?"PIN activado al abrir la app.":"PIN 0000: acceso directo, sin pedir PIN.")));
        CheckBox bio=new CheckBox(this); bio.setText("Usar huella o biometría si hay PIN");
        bio.setChecked(prefs.getBoolean("biometria",false)); if(Build.VERSION.SDK_INT>=28) form.addView(bio);
        CheckBox auto=new CheckBox(this); auto.setText("Descargar actualizaciones en segundo plano");
        auto.setChecked(getSharedPreferences("actualizaciones",0).getBoolean("auto",true)); form.addView(auto);
        CheckBox terminalLog=new CheckBox(this); terminalLog.setText("Registrar ubicación y enviar al servidor con ahorro de batería"); terminalLog.setChecked(prefs.getBoolean("registro_terminal",true)); form.addView(terminalLog);
        form.addView(label("Captura cada 5 min en movimiento o cada 15 min tras confirmar reposo. Envía cada 20 min y prioriza la posición reciente al reconectar. De 1:00 a 6:00 envía cada hora. Batería ≤20 %: captura y envío cada hora; ≤10 %: cada 2 horas. Conserva las muestras sin conexión. Android puede retrasar las tareas. Puedes desactivarlo aquí.",13));
        Button locationPermission=button("Permitir ubicación con la app cerrada"); form.addView(locationPermission); locationPermission.setOnClickListener(v -> requestBackgroundLocation());
        ScrollView sc=new ScrollView(this); sc.addView(form);
        AlertDialog dialog=dialogBuilder().setTitle("Avisos y seguridad").setView(sc).setNegativeButton("Cancelar",null).setPositiveButton("Guardar",null).create();
        dialog.setOnShowListener(v -> dialog.getButton(AlertDialog.BUTTON_POSITIVE).setOnClickListener(w -> {
            try { int d=Integer.parseInt(days.getText().toString()), h=Integer.parseInt(hour.getText().toString());
                if(d<1 || d>30 || h<0 || h>23) throw new Exception();
                if(bio.isChecked() && !secure.pinEnabled()) { message("Activa un PIN de respaldo para usar la biometría."); bio.setChecked(false); return; }
                getSharedPreferences("actualizaciones",0).edit().putBoolean("auto",auto.isChecked()).apply();
                prefs.edit().putBoolean("biometria",bio.isChecked()).putInt("dias",d).putInt("hora",h).putBoolean("nuevas",news.isChecked()).putBoolean("cambios",changes.isChecked()).putBoolean("recordatorios",reminders.isChecked()).putBoolean("registro_terminal",terminalLog.isChecked()).apply();
                PlatformNotifications.save(this,api,platform.isChecked(),platformEvents);
                dialog.dismiss(); message("Preferencias guardadas.");
                if(terminalLog.isChecked()) requestLocationAccess(); else SyncService.start(this);
                background(() -> { try { ReminderJob.check(this); } catch(Exception ignored) {} });
            } catch(Exception ex) { message("Introduzca días entre 1 y 30 y una hora entre 0 y 23."); }
        })); dialog.show();
    }
    void choosePlatformEvents(Set<String> selected,Button summary) {
        final String scope=api.scope(); final int generation=accessGeneration;
        summary.setEnabled(false); summary.setText("Actualizando eventos…");
        background(() -> {
            boolean refreshed=true;
            try { PlatformNotifications.refreshCatalog(this,api); } catch(Exception error) { refreshed=false; }
            final boolean updated=refreshed;
            postUi(() -> {
                summary.setEnabled(true); summary.setText("Elegir eventos ("+selected.size()+")");
                if(generation!=accessGeneration || !active(scope) || !summary.isAttachedToWindow()) return;
                if(!updated) message("Sin conexión: se muestra la lista guardada de eventos.");
                showPlatformEvents(selected,summary);
            });
        });
    }
    void showPlatformEvents(Set<String> selected,Button summary) {
        LinkedHashMap<String,String> catalog=PlatformNotifications.catalog(this,api);
        String[] keys=catalog.keySet().toArray(new String[0]), labels=catalog.values().toArray(new String[0]);
        boolean[] checks=new boolean[keys.length]; Set<String> draft=new HashSet<>(selected);
        for(int i=0;i<keys.length;i++) checks[i]=draft.contains(keys[i]);
        dialogBuilder().setTitle("Eventos que deseas recibir")
            .setMultiChoiceItems(labels,checks,(d,index,checked) -> { if(checked) draft.add(keys[index]); else draft.remove(keys[index]); })
            .setNeutralButton("Todos",(d,w) -> { selected.clear(); selected.addAll(catalog.keySet()); summary.setText("Elegir eventos ("+selected.size()+")"); })
            .setNegativeButton("Cancelar",null).setPositiveButton("Elegir",(d,w) -> {
                selected.clear(); selected.addAll(draft); summary.setText("Elegir eventos ("+selected.size()+")");
            }).show();
    }
    void showAgenda() {
        final int generation=accessGeneration;
        calendarVisible=false; setup(); root.addView(label("Próximas reservas",23)); TextView back=action("‹ Volver al almanaque"); root.addView(back); back.setOnClickListener(v -> showCalendar());
        TextView status=label("Cargando agenda…",14); root.addView(status);
        background(() -> { Calendar now=Calendar.getInstance(), next=(Calendar)now.clone(); next.add(Calendar.MONTH,1); JSONArray one,two; boolean cached=false;
            try { api.verify(); one=api.month(now); two=api.month(next); } catch(Exception ex) { if(ex.getMessage()!=null && ex.getMessage().contains("sesión")) throw ex; one=api.cachedMonth(now); two=api.cachedMonth(next); cached=true; }
            final JSONArray first=one, second=two; final boolean isCached=cached;
            postUi(() -> { if(locked || generation!=accessGeneration) return; status.setText(isCached?"Sin conexión · datos guardados":"Hoy y el próximo mes");
                String today=new SimpleDateFormat("yyyy-MM-dd",Locale.US).format(new Date()); int n=0;
                for(JSONArray list:new JSONArray[]{first,second}) { if(list==null) continue; for(int i=0;i<list.length();i++) { JSONObject r=list.optJSONObject(i); if(r==null || r.optString("fecha_reserva").compareTo(today)<0) continue;
                    n++; TextView row=label(r.optString("fecha_reserva")+"  ·  "+r.optString("cliente_nombre")+"\n"+ReservationStatus.label(r.optString("estado_reserva"))+syncBadge(r)+"   ›",15);
                    row.setBackground(shape(dark()?Color.rgb(38,48,64):Color.WHITE,0,12)); LinearLayout.LayoutParams lp=new LinearLayout.LayoutParams(-1,-2); lp.setMargins(0,dp(4),0,dp(4)); root.addView(row,lp); row.setOnClickListener(v -> detail(r.optInt("id")));
                }} if(n==0) root.addView(label("No hay próximas reservas guardadas.",15));
            });
        });
    }
    void detail(int id) { final int generation=accessGeneration; background(() -> { JSONObject r; boolean cached=false;
        JSONObject saved=api.cachedDetail(id);
        try { if(saved!=null && (id<0 || offline || saved.optInt("_pendientes")>0 || !DeviceDiagnostics.connected(this))) {r=saved;cached=true;} else r=api.detail(id); } catch(Exception ex) { if(ex.getMessage()!=null && ex.getMessage().contains("sesión")) throw ex; r=api.cachedDetail(id); cached=true; if(r==null) throw new Exception("El detalle no está guardado. Conéctese para consultarlo."); }
        final JSONObject data=r; final boolean isCached=cached; StringBuilder s=new StringBuilder();
        if(isCached) s.append("COPIA LOCAL · información guardada y cambios pendientes\n\n");
        add(s,"Fecha",r.optString("fecha_reserva")); add(s,"Cliente",r.optString("cliente_nombre")); add(s,"Teléfono",r.optString("cliente_telefono")); add(s,"Dirección",r.optString("cliente_direccion")); add(s,"Estado",ReservationStatus.label(r.optString("estado_reserva"))+syncBadge(r)); add(s,"Pago",r.optString("estado_pago")); add(s,"Total",r.optString("total")); add(s,"Abono",r.optString("abono"));
        if(r.has("total")) add(s,"Saldo",String.format(Locale.US,"%.2f",r.optDouble("total",0)-r.optDouble("abono",0)));
        add(s,"Barrio",r.optString("zona")); add(s,"Envío",r.optString("costo_mensajeria")); add(s,"Notas",r.optString("notas")); JSONArray items=r.optJSONArray("items"); if(items!=null && items.length()>0){ s.append("\nProductos:\n"); for(int i=0;i<items.length();i++){ JSONObject x=items.optJSONObject(i); if(x!=null) s.append("• ").append(x.optString("cantidad")).append(" × ").append(x.optJSONObject("cake")==null?x.optString("nombre"):CakeDesign.summary(x.optJSONObject("cake"))).append(" — ").append(x.optString("precio")).append("\n"); }}
        postUi(() -> { if(locked || generation!=accessGeneration) return; dialogBuilder().setTitle(id<0?"Reserva local":"Reserva #"+id).setMessage(s.toString()).setPositiveButton("Cerrar",null).setNeutralButton("Opciones",(d,w) -> detailActions(data,isCached)).show(); }); }); }
    void detailActions(JSONObject r, boolean cached) {
        String[] options={"Llamar", "Abrir WhatsApp", "Cambiar estado", "Registrar abono", "Editar reserva","Imprimir por Bluetooth","Ver diseños de cakes","Asignar reparto o marcar ubicación"};
        dialogBuilder().setTitle("Opciones de reserva").setItems(options,(d,index) -> {
            String phone=r.optString("cliente_telefono","").replaceAll("[^0-9+]","");
            if(index==0 || index==1) { if(phone.isEmpty()) { message("La reserva no tiene teléfono."); return; }
                Intent intent=index==0?new Intent(Intent.ACTION_DIAL,Uri.parse("tel:"+phone)):new Intent(Intent.ACTION_VIEW,Uri.parse("https://wa.me/"+phone.replace("+","")));
                try { startActivity(intent); } catch(Exception e) { message("No hay una aplicación disponible."); } return; }
            if(index==5) {ReceiptPrinter.choose(this,r);return;}
            if(index==6) {CakeEditor.gallery(this,r.optJSONArray("items")==null?new JSONArray():r.optJSONArray("items"));return;}
            if(index==7) {
                if(r.optInt("id")<=0 || r.optInt("_pendientes")>0 || !Agenda.open(r)) {message("Se requiere una reserva activa y sincronizada.");return;}
                delivery=new DeliveryScreen(this,null,r.optString("fecha_reserva").substring(0,10)); delivery.manage(r);return;
            }
            if(index==4) {
                if(Arrays.asList("ENTREGADO","CANCELADO").contains(ReservationStatus.normalize(r.optString("estado_reserva")))) { message("Esta reserva ya está finalizada."); return; }
                editReservation(r); return;
            }
            if(index==2) {
                String[] states=ReservationStatus.available(r.optString("estado_reserva"),"Web Cakes".equals(r.optString("canal_origen")));
                if(states.length==0) { message("Esta reserva ya está completada o cancelada; no tiene cambios de estado disponibles."); return; }
                String[] labels=new String[states.length]; for(int i=0;i<states.length;i++) labels[i]=ReservationStatus.label(states[i]);
                AlertDialog.Builder picker=dialogBuilder().setTitle("Cambiar estado · "+ReservationStatus.label(r.optString("estado_reserva")));
                picker.setItems(labels,(x,i) -> dialogBuilder().setMessage("¿Cambiar el estado a "+labels[i]+"?").setNegativeButton("Cancelar",null).setPositiveButton("Confirmar",(y,z) -> performAction(r,"estado",states[i])).show()).show();
            } else { EditText amount=new EditText(this); amount.setInputType(8194); dialogBuilder().setTitle("Importe del abono").setView(amount).setNegativeButton("Cancelar",null).setPositiveButton("Registrar",(x,i) -> { String value=amount.getText().toString().replace(',','.'); dialogBuilder().setMessage("¿Registrar el abono de "+value+"?").setNegativeButton("Cancelar",null).setPositiveButton("Confirmar",(y,z) -> performAction(r,"abono",value)).show(); }).show(); }
        }).show();
    }
    void performAction(JSONObject r,String operation,String value) { final int generation=accessGeneration; background(() -> {
        if(!r.optString("_scope",api.scope()).equals(api.scope())) throw new Exception("La cuenta cambió. Vuelve a abrir la reserva.");
        JSONObject values=new JSONObject();
        if(operation.equals("estado")) values.put("estado",value);
        else { double amount=Double.parseDouble(value.replace(',','.')); if((Double.isNaN(amount) || Double.isInfinite(amount)) || amount<=0 || r.optDouble("abono",0)+amount>r.optDouble("total",0)+0.0001) throw new Exception("Revisa el importe del abono y el saldo."); values.put("monto",amount); }
        api.queue(r.getInt("id"),operation,values);
        postUi(() -> { if(locked || generation!=accessGeneration) return; message("Cambio guardado en el teléfono. Se enviará automáticamente."); refreshLocal(); });
        trySync();
    }); }
    void refreshLocal() {
        try { JSONArray data=api.cachedMonth(month); if(data!=null) { reservations=data; showCalendar(); } } catch(Exception e) { message("No se pudo leer la copia local."); }
    }
    void trySync() {
        final int generation=accessGeneration; final String scope=api.scope(); final Calendar requested=(Calendar)month.clone();
        SyncService.start(this);
        background(() -> {
            try { SyncManager.flush(api); JSONArray data=api.month(requested); postUi(()->{if(!locked && generation==accessGeneration && scope.equals(api.scope()) && sameMonth(requested) && calendarVisible){reservations=data;offline=false;showCalendar();}}); }
            catch(Exception e) { api.syncError(e.getMessage()); postUi(()->{if(!locked && generation==accessGeneration && scope.equals(api.scope()) && sameMonth(requested) && calendarVisible){offline=true;refreshLocal();}}); }
        });
    }
    void editReservation(JSONObject row) {
        final String scope=api.scope();
        JSONArray cached;
        try { cached=api.catalog(false); } catch(Exception e) { cached=new JSONArray(); }
        final JSONArray products=cached;
        if((products.length()>0 && !api.local().meta(scope,"cakes").isEmpty()) || !DeviceDiagnostics.connected(this) || "Web Cakes".equals(row.optString("canal_origen"))) {
            try { new ReservationEditor(this,row,products,scope).show(); } catch(Exception e) { message("No se pudo abrir el formulario."); }
        } else { message("Descargando catálogo de productos…"); background(()->{
            JSONArray fetched; try { fetched=api.catalog(true); } catch(Exception error) { fetched=products; }
            final JSONArray available=fetched;
            postUi(()->{if(locked || !scope.equals(api.scope()))return;try {new ReservationEditor(this,row,available,scope).show();}catch(Exception e){message("No se pudo abrir el formulario.");}});
        }); }
    }
    void saveReservation(int id,JSONObject data,String scope,AlertDialog dialog) {
        dialog.getButton(AlertDialog.BUTTON_POSITIVE).setEnabled(false);
        background(()->{
            try {
                if(!scope.equals(api.scope())) throw new Exception("La cuenta o sucursal cambió. Vuelve a abrir el formulario.");
                api.queue(id,id==0?"crear":"editar",data);
                postUi(()->{dialog.dismiss();if(locked)return;message("Reserva guardada en el teléfono.");String date=data.optString("fecha_reserva");month.set(Calendar.DAY_OF_MONTH,1);month.set(Calendar.YEAR,Integer.parseInt(date.substring(0,4)));month.set(Calendar.MONTH,Integer.parseInt(date.substring(5,7))-1);selected=Integer.parseInt(date.substring(8,10));refreshLocal();});
                trySync();
            } finally { postUi(()->dialog.getButton(AlertDialog.BUTTON_POSITIVE).setEnabled(true)); }
        });
    }
    String describeReservation(JSONObject row) {
        if(row==null)return "Sin datos del servidor";
        StringBuilder text=new StringBuilder(row.optString("cliente_nombre"));
        for(String[] field:new String[][]{{"cliente_telefono","Teléfono"},{"cliente_direccion","Dirección"},{"fecha_reserva","Fecha"},{"total","Total"},{"abono","Abono"},{"metodo_pago","Pago"},{"costo_mensajeria","Mensajería"},{"notas","Notas"}}) if(row.has(field[0])) text.append("\n").append(field[1]).append(": ").append(row.optString(field[0]));
        if(row.has("estado_reserva")) text.append("\nEstado: ").append(ReservationStatus.label(row.optString("estado_reserva")));
        JSONArray products=row.optJSONArray("items"); if(products!=null) for(int i=0;i<products.length();i++) {JSONObject item=products.optJSONObject(i);if(item!=null)text.append("\n• ").append(item.optString("cantidad")).append(" × ").append(item.optString("nombre",item.optString("codigo"))).append(" · ").append(item.optString("precio")).append(" CUP");}
        return text.toString();
    }
    void showPending() {
        try {
            JSONArray queue=api.local().pending(api.scope());
            if(queue.length()==0) { message("No hay cambios pendientes."); return; }
            String[] labels=new String[queue.length()];
            for(int i=0;i<queue.length();i++) { JSONObject op=queue.getJSONObject(i),body=op.getJSONObject("cuerpo");JSONObject data=body.optJSONObject("datos");labels[i]=body.optString("action")+" · "+(data==null?op.getJSONObject("reserva").optString("cliente_nombre"):data.optString("cliente_nombre"))+" · "+op.optString("estado"); }
            dialogBuilder().setTitle("Cambios guardados en este teléfono").setItems(labels,(d,index)->{try{reviewPending(queue.getJSONObject(index));}catch(Exception e){message("No se pudo abrir el cambio.");}}).setPositiveButton("Sincronizar ahora",(d,w)->trySync()).setNegativeButton("Cerrar",null).show();
        } catch(Exception e) { message("No se pudo leer la cola de cambios."); }
    }
    void reviewPending(JSONObject op) throws Exception {
        JSONObject body=op.getJSONObject("cuerpo");String scope=api.scope();
        String local=body.optString("action");
        if(body.has("datos"))local+="\n"+describeReservation(body.getJSONObject("datos"));
        if(body.has("estado"))local+=" → "+ReservationStatus.label(body.optString("estado"));
        if(body.has("monto"))local+=": "+body.optString("monto")+" CUP";
        String text="Cambio local:\n"+local+"\n\n"+op.optString("error");
        JSONObject server=op.optJSONObject("servidor");if(server!=null)text+="\n\nÚltimos datos recibidos del servidor:\n"+describeReservation(server);
        AlertDialog.Builder dialog=dialogBuilder().setTitle("Revisar cambio pendiente").setMessage(text).setNegativeButton("Cerrar",null)
            .setNeutralButton("Descartar",(d,w)->dialogBuilder().setTitle("Descartar cambios de esta reserva")
                .setMessage("Se eliminarán todos los cambios pendientes de esta reserva en este teléfono. Una reserva nueva aún no enviada también se eliminará de la copia local. Los datos del servidor se conservarán.")
                .setNegativeButton("Cancelar",null).setPositiveButton("Descartar cambios locales",(x,y)->background(()->{api.local().discard(scope,op.getLong("local"));postUi(()->{if(!locked&&scope.equals(api.scope()))refreshLocal();});})).show());
        if(op.optString("estado").equals("conflicto") || op.optString("estado").equals("error")) dialog.setPositiveButton("Revisar y reintentar",(d,w)->background(()->{
            JSONObject latest=null;if(!body.optString("action").equals("crear"))latest=api.serverDetail(body.getInt("id"));
            final JSONObject current=latest;final String preview="Datos actuales del servidor:\n"+describeReservation(current)+"\n\nSe volverá a intentar aplicar el cambio local que acabas de revisar. Si la reserva vuelve a cambiar, se pedirá otra revisión.";
            postUi(()->{if(locked||!scope.equals(api.scope()))return;dialogBuilder().setTitle("Confirmar reintento").setMessage(preview).setNegativeButton("Cancelar",null).setPositiveButton("Aplicar cambio local",(x,y)->background(()->{api.local().retry(scope,op.getString("op_id"),current);trySync();})).show();});
        })); else dialog.setPositiveButton("Sincronizar",(d,w)->trySync());
        dialog.show();
    }
    String readableTime(long value) { return value<=0?"Todavía no disponible":new java.text.SimpleDateFormat("dd/MM/yyyy HH:mm",new Locale("es")).format(new Date(value)); }
    void showDiagnostics() {
        try {
            JSONObject data=DeviceDiagnostics.collect(this,api);StringBuilder text=new StringBuilder();
            add(text,"Versión",getPackageManager().getPackageInfo(getPackageName(),0).versionName);add(text,"Servidor",api.base());
            add(text,"Batería",data.has("bateria")?data.optInt("bateria")+"%"+(data.optBoolean("cargando")?" · cargando":""):"No disponible");
            add(text,"Red",data.optString("red")+(data.optBoolean("internet")?" · internet disponible":" · sin internet validado"));
            add(text,"Última comunicación",readableTime(api.lastContact()));add(text,"Última sincronización",readableTime(api.lastSync()));
            add(text,"Permiso de ubicación",data.optString("permiso_ubicacion"));add(text,"Ubicación en segundo plano",data.optBoolean("ubicacion_fondo")?"Permitida":"No permitida");add(text,"GPS",data.optBoolean("gps_activo")?"Activado":"Desactivado");
            add(text,"Envíos pendientes",String.valueOf(data.optInt("pendientes")));add(text,"Conflictos",String.valueOf(data.optInt("conflictos")));add(text,"Cambios con error",String.valueOf(data.optInt("errores")));add(text,"Último error",api.lastError());
            long sent=getSharedPreferences("registro_terminal",MODE_PRIVATE).getLong("ultimo_"+api.base(),0);add(text,"Último registro del terminal",readableTime(sent));
            dialogBuilder().setTitle("Diagnóstico del terminal").setMessage(text.toString()).setNegativeButton("Cerrar",null).setNeutralButton("Ver pendientes",(d,w)->showPending()).setPositiveButton("Comprobar y sincronizar",(d,w)->trySync()).show();
        } catch(Exception e) { message("No se pudo consultar el diagnóstico."); }
    }
    void add(StringBuilder b,String name,String value){ if(value!=null && !value.isEmpty() && !value.equals("null")) b.append(name).append(": ").append(value).append("\n"); }
}
