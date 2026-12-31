package net.palweb.reservas;

import org.json.*;
import java.util.*;

final class CakeDesign {
    static JSONObject quote(JSONObject options,JSONObject selection) throws Exception {
        JSONObject choice=new JSONObject(selection.toString());
        String model=choice.getString("model"), flavor=choice.getString("flavor");
        JSONObject rule=options.getJSONObject("modelos").getJSONObject(model);
        int price=flavor.equals("Chocolate")?options.getJSONObject("recargo").getInt(model):0;
        String description=rule.getString("nombre")+" · Panetela: "+flavor;
        if("flavor".equals(rule.getString("kind"))) {
            price+=rule.getJSONObject("flavors").getInt(flavor);
            for(String key:new String[]{"filling","coverage","meringue_color","extra"}) choice.remove(key);
        } else {
            String cover=choice.getString("coverage");
            price+=rule.getInt("base")+rule.getJSONObject("coverage").getInt(cover);
            for(String extra:choice.getString("extra").split(" \\+ ")) price+=rule.getJSONObject("extras").getInt(extra);
            description+=" · Relleno: "+choice.getString("filling")+" · Cobertura: "+cover;
            if(cover.equals("Merengue incluido")) description+=" ("+choice.getString("meringue_color")+")";
            else choice.remove("meringue_color");
            description+=" · Extra: "+choice.getString("extra");
        }
        return choice.put("descripcion",description).put("precio",price);
    }
    static String summary(JSONObject cake) {
        StringBuilder info=new StringBuilder(cake.optString("descripcion"));
        if(!cake.optString("tema").isEmpty()) info.append("\nDiseño · ").append(cake.optString("tema"));
        if(!cake.optString("dedicatoria").isEmpty()) info.append("\nTexto · ").append(cake.optString("dedicatoria"));
        return info.toString();
    }
    static String identity(JSONObject cake) { return cake.optString("descripcion")+"\n"+cake.optString("tema"); }
    static List<String> keys(JSONObject object) {
        List<String> keys=new ArrayList<>();
        Iterator<String> iterator=object.keys();
        while(iterator.hasNext()) keys.add(iterator.next());
        return keys;
    }
}
