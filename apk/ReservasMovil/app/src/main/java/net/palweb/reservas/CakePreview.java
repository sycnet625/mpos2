package net.palweb.reservas;

import android.graphics.*;
import android.view.View;
import org.json.JSONObject;
import java.util.*;

final class CakePreview extends View {
    JSONObject cake;
    private final Paint p=new Paint(Paint.ANTI_ALIAS_FLAG);
    CakePreview(MainActivity host) { super(host); }
    private int tone(String label) {
        switch(label) {
            case "Azul":return 0xff69adea; case "Verde":return 0xff72c899;
            case "Rojo":return 0xffdf4057; case "Rosado":case "Fresa":return 0xfff598ba;
            case "Naranja":return 0xfff39951; case "Amarillo":case "Limón":return 0xfff2da65;
            case "Morado":return 0xffae89e5; case "Celeste":return 0xff9fdae7;
            case "Negro":return 0xff39303f; case "Vainilla":return 0xffffdfa5;
            case "Chocolate":case "Ganache de chocolate":return 0xff784236;
            case "Mantecado":return 0xfff7c788; case "Frutas mixtas":return 0xffed8970;
            default:return 0xfffff8ef;
        }
    }
    @Override protected void onDraw(Canvas c) {
        if(cake==null) return;
        c.drawColor(0xfff4ece8);
        float scale=Math.min(getWidth()/340f,getHeight()/204f);
        c.translate(getWidth()/2f,getHeight()/2f); c.scale(scale,scale);
        String model=cake.optString("model"),extra=cake.optString("extra");
        int n=model.equals("two")?2:model.equals("three")?3:1;
        boolean high=model.equals("cake22alto"), rectangle=model.equals("large");
        int base=tone(cake.optString("meringue_color",cake.optString("coverage",cake.optString("flavor"))));
        int glaze=extra.contains("blanco")?0xfffff4db:extra.contains("Fanguito")?0xffc27d43:0xff542b26;
        boolean drip=!extra.equals("Sin extra") && !extra.equals("Confituras mixtas") && !extra.isEmpty();
        p.setColor(0x33492a23); c.drawOval(-134,39,134,83,p);
        p.setColor(Color.WHITE); c.drawOval(-137,33,137,77,p);
        float y=n==1?40:53,h=n==3?41:n==2?57:high?94:68;
        for(int i=0;i<n;i++,y-=h) {
            float w=(rectangle?118:model.equals("mini")?75:103)-i*24, t=y-h;
            p.setShader(new LinearGradient(-w,0,w,0,new int[]{base,base,Color.rgb(Color.red(base)*3/4,Color.green(base)*3/4,Color.blue(base)*3/4)},null,Shader.TileMode.CLAMP));
            if(!rectangle) c.drawOval(-w,y-19,w,y+19,p);
            c.drawRect(-w,t,w,y,p); p.setShader(null);
            p.setColor(drip?glaze:base);
            if(rectangle)c.drawRoundRect(-w,t-9,w,t+9,6,6,p); else c.drawOval(-w,t-19,w,t+19,p);
            if(drip) for(int j=0;j<17;j++){
                double a=j*Math.PI/16;
                float x=(float)Math.cos(a)*(w-4),z=rectangle?6:(float)Math.sin(a)*17;
                c.drawRoundRect(x-4,t+z-3,x+4,t+z+5+(j*17%19),4,4,p);
            }
            for(int j=0;j<26;j++) {
                double a=j*Math.PI/13;
                float x=(float)Math.cos(a)*(w-8),z=(float)Math.sin(a)*(rectangle?7:17);
                p.setColor(0x33492a23); c.drawCircle(x,t+z+2,6,p);
                p.setColor(base); c.drawCircle(x,t+z,6,p);
                p.setColor(0x88ffffff); c.drawCircle(x-1,t+z-2,2,p);
            }
            if(extra.contains("Confituras")) for(int j=0;j<32;j++) {
                p.setColor(Color.HSVToColor(new float[]{j*47%360,0.7f,0.94f}));
                c.drawCircle((j*23%89-44)*w/65,t+(j*7%11)-5,2.6f,p);
            }
        }
        // Una porción de referencia muestra las capas y el relleno, aunque la cobertura los oculte.
        if(cake.has("filling") && !cake.isNull("filling")) {
            int sx=77,sy=22,sw=67,sh=40;
            p.setColor(0x33000000);c.drawOval(sx-10,sy+30,sx+sw+9,sy+54,p);
            p.setColor(Color.WHITE);c.drawOval(sx-10,sy+28,sx+sw+9,sy+51,p);
            p.setColor(tone(cake.optString("flavor")));c.drawRect(sx,sy,sx+sw,sy+sh,p);
            p.setColor(tone(cake.optString("filling")));
            int layers=high?2:1;
            for(int k=1;k<=layers;k++){
                float center=sy+sh*k/(layers+1f);
                c.drawRect(sx,center-3,sx+sw,center+3,p);
            }
            p.setColor(base);c.drawRect(sx,sy-4,sx+sw,sy+2,p);
            p.setColor(drip?glaze:base);c.drawRoundRect(sx,sy-8,sx+sw,sy-3,3,3,p);
        }
        p.setTextAlign(Paint.Align.CENTER); p.setTextSize(13); p.setColor(0xff503d44);
        String text=cake.optString("dedicatoria");
        if(text.isEmpty())text=cake.optString("flavor")+"  ·  "+cake.optString("filling","3 pisos");
        c.drawText(android.text.TextUtils.ellipsize(text,new android.text.TextPaint(p),310,android.text.TextUtils.TruncateAt.END).toString(),0,96,p);
    }
}
