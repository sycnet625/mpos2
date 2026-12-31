#!/usr/bin/env python3
"""Ejecuta la política y el búfer reales con preferencias persistentes simuladas.
Requiere JDK y org.json: --json /ruta/json.jar. No consulta datos reales.
"""
import argparse
from pathlib import Path
import subprocess
import tempfile

parser = argparse.ArgumentParser()
parser.add_argument('--json', required=True, type=Path)
options = parser.parse_args()
repo = Path(__file__).resolve().parents[1]
sources = {
    'android/content/SharedPreferences.java': '''
package android.content;
public interface SharedPreferences {
    String getString(String key,String fallback); long getLong(String key,long fallback); Editor edit();
    interface Editor { Editor putString(String key,String value); Editor putLong(String key,long value); Editor clear(); boolean commit(); void apply(); }
}
''',
    'android/content/Context.java': '''
package android.content;
import java.util.*;
public class Context {
    private final Map<String,SharedPreferences> preferences=new HashMap<>();
    public SharedPreferences getSharedPreferences(String name,int mode) { return preferences.computeIfAbsent(name,key -> new Prefs()); }
    static class Prefs implements SharedPreferences {
        private final Map<String,Object> values=new HashMap<>();
        public String getString(String key,String fallback) { return (String)values.getOrDefault(key,fallback); }
        public long getLong(String key,long fallback) { return ((Number)values.getOrDefault(key,fallback)).longValue(); }
        public Editor edit() { return new Editor() {
            final Map<String,Object> pending=new HashMap<>(); boolean clear;
            public Editor putString(String key,String value) { pending.put(key,value); return this; }
            public Editor putLong(String key,long value) { pending.put(key,value); return this; }
            public Editor clear() { clear=true; return this; }
            public boolean commit() { if(clear)values.clear();values.putAll(pending);return true; }
            public void apply() { commit(); }
        }; }
    }
}
''',
    'net/palweb/reservas/TelemetryHostTest.java': '''
package net.palweb.reservas;
public class TelemetryHostTest {
    public static void main(String[] args) throws Exception {
        TelemetryTests.run(new android.content.Context());
        System.out.println("OK: intervalos diurnos/nocturnos, límites de batería, reloj, persistencia, aislamiento, confirmación y límite del búfer.");
    }
}
''',
}
with tempfile.TemporaryDirectory(prefix='palweb-telemetry-test-') as directory:
    root = Path(directory)
    for name, source in sources.items():
        target = root / name
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text(source)
    production = repo / 'apk/ReservasMovil/app/src/main/java/net/palweb/reservas'
    checks = repo / 'apk/ReservasMovil/app/src/androidTest/java/net/palweb/reservas/TelemetryTests.java'
    classes = root / 'classes'
    classes.mkdir()
    files = [str(path) for path in root.rglob('*.java')] + [str(production / name) for name in ('TelemetryPolicy.java', 'TelemetryBuffer.java', 'TelemetryMotion.java')] + [str(checks)]
    subprocess.run(['javac', '-cp', str(options.json), '-d', str(classes), *files], check=True)
    subprocess.run(['java', '-cp', str(classes) + ':' + str(options.json), 'net.palweb.reservas.TelemetryHostTest'], check=True)
