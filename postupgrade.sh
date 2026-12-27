#!/bin/bash
# MG iSmart - postupgrade
# command <TEMPFOLDER> <NAME> <FOLDER> <VERSION> <BASEFOLDER>
#
# Laeuft als LETZTES, nach postinstall. Das ist der Grund, warum hier bis 1.0.8
# etwas Unangenehmes geschah: Das Skript legte eine "mgismart.json" aus der
# Sicherung an - also genau die verwaiste Datei, die postinstall.sh eine Zeile
# vorher aufraeumen sollte. Sie enthielt Broker-Passwort und Merkwort, wurde von
# niemandem gelesen und kam bei jedem Upgrade neu. Die README behauptete
# derweil, sie werde aufgeraeumt.
#
# Jetzt: die RICHTIGEN Dateinamen (mg.json, mg.log), und nichts wird angelegt,
# was das Plugin nicht auch liest.

# [upgrade_daten] Argumente des Installers festhalten und den Baustein laden; am Ende raeumt er den Stand
# [upgrade_daten] fuer den Abbruchfall ab.
UPGD_ORDNER="$3"; UPGD_WURZEL="$5"
[ -f "$(dirname "$0")/upgrade_daten.sh" ] && . "$(dirname "$0")/upgrade_daten.sh"

ARGV3=$3
PFOLDER="${ARGV3:-mgismart}"
# Gruppe 39 (1.1.28, V7-a/T1-3): dieselbe Pruefung wie preinstall.sh.
case "$PFOLDER" in
    ''|.|..|*/*) echo "<FAIL> Unbrauchbarer Ordnername '$PFOLDER' - nichts angelegt."; exit 2 ;;
esac

# DIE WURZEL - gelesen, nicht angenommen (Regeln/06). Bis 1.1.16 stand hier
# BASE="${5:-$LBHOMEDIR}", allenfalls mit "-d": ein fremder Baum ohne
# general.json wurde Wurzel, und ohne beides griff dieses Skript ab / zu (in
# WSL gemessen, Pruefung-MGiSmart-1.1.17, Faelle H1-H3). Wurzel ist, was
# config/plugins, data/plugins UND config/system/general.json traegt - erst
# $5, dann $LBHOMEDIR, dann vom eigenen Ablageort aufwaerts. Ohne brauchbare
# Wurzel wird gewarnt, nicht gehandelt.
mg_ist_wurzel() {
    [ -n "$1" ] && [ -d "$1/config/plugins" ] && [ -d "$1/data/plugins" ] \
        && [ -f "$1/config/system/general.json" ]
}
lb_wurzel_suchen() {
    v=$(cd "$(dirname "$(readlink -f "$0")")" 2>/dev/null && pwd)
    i=0
    while [ -n "$v" ] && [ "$v" != "/" ] && [ $i -lt 8 ]; do
        if mg_ist_wurzel "$v"; then
            echo "$v"; return 0
        fi
        v=$(dirname "$v"); i=$((i + 1))
    done
    return 1
}
BASE=""
for MG_K in "$5" "$LBHOMEDIR"; do
    if mg_ist_wurzel "$MG_K"; then BASE="$MG_K"; break; fi
done
[ -n "$BASE" ] || BASE=$(lb_wurzel_suchen)

# DIE ABLAGE - ein ABSOLUTER Pfad. Der Installer ruft jeden Haken als
#   cd "$tempfolder" && "$script" "$tempfile" ... "$lbhomedir" "$tempfolder"
# (plugininstall.pl:853, :1311, :1337, LoxBerry 4.0.0.15, Geraet/2026-09-05):
# $1 ist eine Kennung, kein Pfad, $6 der Arbeitsordner, und das Skript selbst
# liegt in eben diesem Ordner. Bis 1.1.16 lag die Ablage unter dem RELATIVEN
# $1 - am Arbeitsordner, den kein Skript prueft (aus einem anderen Ordner
# gerufen, legte preupgrade.sh dort ab und postupgrade.sh fand nichts), und
# ein $1 mit "../" fuehrte hinaus (in WSL gemessen, Pruefung-MGiSmart-1.1.17,
# Faelle A1-A5). Jetzt: $6/$1, ersatzweise <Ordner dieses Skripts>/$1; $1 nur
# als schlichter Name.
MG_SELBST=$(cd "$(dirname "$(readlink -f "$0")")" 2>/dev/null && pwd -P)
ABLAGE=""
case "$1" in
    ''|.|..|*/*) ;;
    *)  for MG_A in "$6" "$MG_SELBST"; do
            case "$MG_A" in
                /*) if [ -d "$MG_A" ]; then ABLAGE="$MG_A/$1"; break; fi ;;
            esac
        done ;;
esac

if [ -z "$BASE" ]; then
    echo "<WARNING> Das LoxBerry-Wurzelverzeichnis liess sich nicht bestimmen - nichts zurueckgeholt."
    exit 1
fi
# Unten heisst die Ablage ARGV1; leer, wenn es keine gibt - dann wird aus ihr
# nichts gelesen (sonst stuende "$ARGV1/mg.json" fuer /mg.json).
ARGV1="$ABLAGE"

CDIR="$BASE/config/plugins/$PFOLDER"
LDIR="$BASE/log/plugins/$PFOLDER"
DDIR="$BASE/data/plugins/$PFOLDER"
mkdir -p "$CDIR" "$LDIR" "$DDIR" 2>/dev/null

# Traegt die Datei INHALT - also ein lesbares JSON-Objekt UND das Merkwort?
#
# "[ -s "$CF" ]" heisst nur "nicht leer" und ist zu schwach: eine beim
# Schreiben ABGESCHNITTENE mg.json ist nicht leer und nicht "{}", fuer
# json_decode aber unbrauchbar - sie lief hier bis 1.1.13 als brauchbare
# Konfiguration durch, und die weggelegte Fassung wurde nicht zurueckgeholt
# (gemessen 18.09.2026 in WSL, Fall hook_postupgrade). Regeln/05: nach Inhalt
# entscheiden, nicht nach Form. Wortgleich mit postinstall.sh.
hat_inhalt() {
    [ -f "$1" ] || return 1
    if command -v python3 >/dev/null 2>&1; then
        python3 - "$1" <<'PYEOF'
import json, sys
try:
    d = json.load(open(sys.argv[1]))
except Exception:
    sys.exit(1)
sys.exit(0 if isinstance(d, dict) and str(d.get("aktionstoken") or "").strip() else 1)
PYEOF
        return $?
    fi
    if command -v php >/dev/null 2>&1; then
        php -r '$d = json_decode((string) file_get_contents($argv[1]), true);
            exit((is_array($d) && $d !== array()
                  && trim((string) (isset($d["aktionstoken"]) ? $d["aktionstoken"] : "")) !== "")
                 ? 0 : 1);' "$1"
        return $?
    fi
    # Weder python3 noch php: die Frage laesst sich nicht beantworten. Ein
    # blosses grep nach dem Merkwort waere die falsche Antwort - eine
    # ABGESCHNITTENE Datei traegt es woertlich ebenfalls und liefe damit als
    # brauchbar durch (gemessen 18.09.2026). Also lieber gar keine Antwort:
    # "nein" fuer JEDE Datei bedeutet, dass hier nichts zurueckgeholt und
    # nichts ueberschrieben wird. Die Selbstheilung der Bibliothek holt die
    # Zweitschrift beim ersten Seitenaufruf ohnehin. Auf einem LoxBerry kommt
    # dieser Zweig nicht vor - dort liegen python3 und php beide.
    return 1
}

# Kopieren ueber eine Nebendatei: umbenannt wird erst, wenn die Nebendatei
# byteweise der Quelle gleicht. Ein cp unmittelbar aufs Ziel kuerzt es zuerst
# auf null; scheitert das Schreiben danach (volle Karte), ist der alte Stand
# fort und der neue halb. Bis 1.1.14 stand hier genau das, und gemeldet wurde
# ohne Blick auf die Wirkung - gemessen am 18.09.2026 in WSL unter
# "ulimit -f 0" (Pruefung-MGiSmart-1.1.14, Faelle K2/K4): mg.json danach
# 0 Byte, gemeldet "wiederhergestellt" und "liegt unter ...kaputt".
# Rueckgabe 0 nur, wenn das Ziel danach der Quelle gleicht.
mg_kopieren() {   # $1 Quelle, $2 Ziel, $3 Rechte
    mg_neu="$2.neu.$$"
    if ( umask 077 && cp -p "$1" "$mg_neu" ) 2>/dev/null \
       && cmp -s "$1" "$mg_neu" \
       && chmod "$3" "$mg_neu" 2>/dev/null \
       && mv -f "$mg_neu" "$2" 2>/dev/null \
       && cmp -s "$1" "$2"; then
        return 0
    fi
    rm -f "$mg_neu" 2>/dev/null
    return 1
}

# Zurueckholen, was preupgrade weggelegt hat - aber nur, wenn nicht schon eine
# brauchbare Konfiguration dasteht. postinstall hat sie moeglicherweise bereits
# aus der Sicherung neben dem Ordner wiederhergestellt.
CF="$CDIR/mg.json"
# Dieselbe Frage wie am Ende von postinstall.sh: iSMART-Benutzername oder
# Fahrzeug-Kennung eingetragen?
mg_eingerichtet() {
    [ -s "$1" ] || return 1
    if command -v python3 >/dev/null 2>&1; then
        python3 - "$1" <<'PYEOF'
import json, sys
try:
    d = json.load(open(sys.argv[1]))
except Exception:
    sys.exit(1)
def voll(w):
    return isinstance(w, str) and w.strip() != ""
if not isinstance(d, dict):
    sys.exit(1)
vins = d.get("vins") if isinstance(d.get("vins"), list) else []
sys.exit(0 if voll(d.get("saic_user")) or voll(d.get("vin")) or any(voll(v) for v in vins) else 1)
PYEOF
        return $?
    fi
    if command -v php >/dev/null 2>&1; then
        php -r '$d = json_decode((string) @file_get_contents($argv[1]), true);
            if (!is_array($d)) { exit(1); }
            $voll = function ($w) { return is_string($w) && trim($w) !== ""; };
            $v = isset($d["vins"]) && is_array($d["vins"]) ? $d["vins"] : array();
            exit(($voll(isset($d["saic_user"]) ? $d["saic_user"] : null)
                  || $voll(isset($d["vin"]) ? $d["vin"] : null)
                  || count(array_filter($v, $voll)) > 0) ? 0 : 1);' "$1" 2>/dev/null
        return $?
    fi
    return 1
}
MG_VORHER=0; mg_eingerichtet "$CF" && MG_VORHER=1
MG_GESICHERT=0; [ -n "$ARGV1" ] && mg_eingerichtet "$ARGV1/mg.json" && MG_GESICHERT=1
if [ -n "$ARGV1" ] && [ -f "$ARGV1/mg.json" ] && ! hat_inhalt "$CF" && hat_inhalt "$ARGV1/mg.json"; then
    if [ -s "$CF" ] && [ "$(tr -d ' \t\r\n' < "$CF" 2>/dev/null)" != "{}" ]; then
        if mg_kopieren "$CF" "$CF.kaputt" 600; then
            echo "<INFO> Der vorherige Inhalt liegt unter $CF.kaputt"
        else
            echo "<WARNING> Der vorherige Inhalt liess sich nicht nach $CF.kaputt legen."
        fi
    fi
    if mg_kopieren "$ARGV1/mg.json" "$CF" 600; then
        echo "<OK> Konfiguration aus dem Upgrade uebernommen."
        # 1.1.30 (Fremdpruefung T1-1 B): fehlt die Zweitschrift neben dem Konfigordner, entsteht sie jetzt
        # aus demselben Stand. Bis 1.1.29 entstand sie erst beim naechsten Speichern; bis dahin haette ein
        # weiteres Update ohne Ablage nichts zum Zurueckholen gehabt.
        MG_BK="$BASE/config/plugins/$PFOLDER.backup.json"
        if [ ! -e "$MG_BK" ]; then
            if mg_kopieren "$CF" "$MG_BK" 600; then
                echo "<OK> Die fehlende Zweitschrift $(basename "$MG_BK") wurde angelegt."
            else
                echo "<WARNING> Die fehlende Zweitschrift $MG_BK liess sich nicht anlegen - sie entsteht beim naechsten Speichern."
            fi
        fi
    else
        echo "<WARNING> Die Konfiguration von vor dem Upgrade liess sich nicht nach $CF kopieren."
    fi
fi
# Eine UNBRAUCHBARE, nicht leere Ablage (etwa eine beim Schreiben abgeschnittene
# mg.json) wurde bis 1.1.17 ohne Meldung verworfen - und mit ihr die letzte
# Stelle, an der das alte Merkwort fuer die Loxone-Adressen noch stand
# (Installer-Pruefer 30.09.2026, Fall C3, Bauliste I5). Seit 1.1.18 kommt sie
# nach mg.json.kaputt (0600), mit einer <WARNING> samt Pfad. Ein Merkwort in
# mg.json sagt dabei nichts: der Takt kann dort in der Luecke schon ein NEUES
# erzeugt haben.
if [ -n "$ARGV1" ] && [ -s "$ARGV1/mg.json" ] && ! hat_inhalt "$ARGV1/mg.json" \
   && [ "$(tr -d ' \t\r\n' < "$ARGV1/mg.json" 2>/dev/null)" != "{}" ]; then
    if mg_kopieren "$ARGV1/mg.json" "$CF.kaputt" 600; then
        echo "<WARNING> Die vor dem Upgrade beiseitegelegte Konfiguration ist unbrauchbar und wurde nicht eingespielt. Sie liegt unter $CF.kaputt - dort laesst sich zum Beispiel das alte Merkwort von Hand nachlesen."
    else
        echo "<WARNING> Die vor dem Upgrade beiseitegelegte Konfiguration ist unbrauchbar und liess sich nicht nach $CF.kaputt legen."
    fi
fi
if [ -n "$ARGV1" ] && [ -f "$ARGV1/mg.log" ] && [ ! -s "$LDIR/mg.log" ]; then
    if cp -p "$ARGV1/mg.log" "$LDIR/mg.log" 2>/dev/null \
       && cmp -s "$ARGV1/mg.log" "$LDIR/mg.log"; then
        echo "<OK> Protokoll aus dem Upgrade uebernommen."
    else
        echo "<WARNING> Das Protokoll von vor dem Upgrade liess sich nicht uebernehmen."
    fi
fi

# Die mitgeschriebenen Ladevorgaenge - nach INHALT, und zusammengefuehrt.
#
# Bis 1.1.14 hiess es "Ziel leer? dann kopieren" (Groesse). Zwei Faelle, beide
# gemessen am 18.09.2026 in WSL (Pruefung-MGiSmart-1.1.14):
#  * Im Upgrade laeuft der Minutentakt schon vor postinstall.sh (Regeln/06,
#    Einspeisebremse 0.9.19). Endet in dieser Minute eine Ladung, schreibt
#    cron.php eine ladungen.json mit genau diesem einen Eintrag - und die
#    gesicherten fielen weg (Fall K6: 1 statt 4 Eintraege).
#  * Eine abgeschnittene Ablage wurde als "uebernommen" gemeldet und lag
#    danach unlesbar im Datenordner (Fall K7).
# Zusammengefuehrt wird ueber die Kennung, wie mg_ladung_pruefen() sie
# vergibt; die Obergrenze zieht der naechste Eintrag nach (array_slice auf
# ladungen_max in mg_lib.php). php braucht das Plugin ohnehin - cron.php ist PHP.
mg_ladungen_lesbar() {   # $1 Datei -> Zahl der Eintraege; 1 = unlesbar, 2 = kein php
    command -v php >/dev/null 2>&1 || return 2
    php -r '
        $d = json_decode((string) @file_get_contents($argv[1]), true);
        if (!is_array($d) || !isset($d["liste"]) || !is_array($d["liste"])) { exit(1); }
        echo count($d["liste"]);
        exit(0);' -- "$1" 2>/dev/null
}
mg_ladungen_zusammen() {   # $1 Ablage, $2 Datei im Datenordner, $3 Ausgabe
    php -r '
        $lies = function ($f) {
            if (!is_file($f)) { return array(); }
            $d = json_decode((string) @file_get_contents($f), true);
            return (is_array($d) && isset($d["liste"]) && is_array($d["liste"])) ? $d["liste"] : array();
        };
        $liste = $lies($argv[1]);
        $da = array();
        foreach ($liste as $e) {
            if (is_array($e) && isset($e["id"])) { $da[(string) $e["id"]] = true; }
        }
        foreach ($lies($argv[2]) as $e) {
            if (!is_array($e) || !isset($e["id"]) || !isset($da[(string) $e["id"]])) { $liste[] = $e; }
        }
        $j = json_encode(array("liste" => array_values($liste)),
                         JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($j === false || @file_put_contents($argv[3], $j) !== strlen($j)) { exit(1); }
        exit(0);' -- "$1" "$2" "$3" 2>/dev/null
}
LA="$ARGV1/ladungen.json"
LZ="$DDIR/ladungen.json"
if [ -n "$ARGV1" ] && [ -f "$LA" ]; then
    MG_N=$(mg_ladungen_lesbar "$LA"); MG_RC=$?
    if [ "$MG_RC" = 2 ]; then
        echo "<WARNING> php fehlt - die gesicherten Ladevorgaenge wurden nicht uebernommen."
    elif [ "$MG_RC" != 0 ]; then
        echo "<WARNING> Die gesicherten Ladevorgaenge sind nicht lesbar und wurden nicht uebernommen."
        if mg_kopieren "$LA" "$LZ.kaputt" 600; then
            echo "<WARNING> Der Stand liegt unter $LZ.kaputt"
        fi
    else
        # Was im Datenordner liegt und nicht lesbar ist, kommt vorher beiseite.
        if [ -f "$LZ" ] && ! mg_ladungen_lesbar "$LZ" >/dev/null; then
            if mg_kopieren "$LZ" "$LZ.kaputt" 600; then
                echo "<INFO> Die unlesbare ladungen.json liegt unter $LZ.kaputt"
            fi
        fi
        MG_NEU="$LZ.neu.$$"
        if mg_ladungen_zusammen "$LA" "$LZ" "$MG_NEU" && chmod 644 "$MG_NEU" 2>/dev/null \
           && mv -f "$MG_NEU" "$LZ" 2>/dev/null && MG_Z=$(mg_ladungen_lesbar "$LZ"); then
            echo "<OK> Aufgezeichnete Ladevorgaenge uebernommen ($MG_Z Eintraege, davon $MG_N gesichert)."
        else
            rm -f "$MG_NEU" 2>/dev/null
            echo "<WARNING> Die gesicherten Ladevorgaenge ($MG_N Eintraege) liessen sich nicht uebernehmen."
        fi
    fi
fi

# Gruppe 39 (1.1.28, 3.1): die Mitschrift einer laufenden Ladung zurueck - nur, wenn
# der Minutentakt in der Luecke keine neue begonnen hat.
if [ -n "$ARGV1" ]; then
    # 1.1.30 (Fremdpruefung T1-4): auch Fahrzeug 10 bis 99 - bis 1.1.29 nur [0-9]. Nicht [0-9]*: das
    # traefe auch die abgeschlossene Mitschrift ladung_laufend<n>_letzte.json.
    for MG_LL in "$ARGV1"/ladung_laufend[0-9].json "$ARGV1"/ladung_laufend[0-9][0-9].json; do
        [ -f "$MG_LL" ] || continue
        MG_LZ="$DDIR/$(basename "$MG_LL")"
        # 1.1.44: der gemeinsame Baustein upgrade_daten.sh (am Anfang von postinstall.sh) hat sie womoeglich schon zurueckgespielt.
        if [ -f "$MG_LZ" ] && cmp -s "$MG_LL" "$MG_LZ"; then
            echo "<OK> Mitschrift der laufenden Ladung ist zurueck ($(basename "$MG_LL"))."
        elif [ -e "$MG_LZ" ]; then
            echo "<INFO> $(basename "$MG_LL"): im Datenordner liegt schon eine neue Mitschrift - die alte bleibt in der Ablage."
        elif mg_kopieren "$MG_LL" "$MG_LZ" 644; then
            echo "<OK> Mitschrift der laufenden Ladung uebernommen ($(basename "$MG_LL"))."
        else
            echo "<WARNING> Die Mitschrift $(basename "$MG_LL") liess sich nicht uebernehmen."
        fi
    done
fi

# Gruppe 39 (1.1.28, 2.3/E-E1): endpunkt_ein. Eine Neuinstallation hat ihn aus
# (Vorgabe 0); der BESTAND behaelt seinen offenen Endpunkt - fehlt der Schluessel
# in mg.json oder in der Zweitschrift, wird er auf 1 gesetzt. Ein vorhandener Wert
# bleibt, wie er ist. Atomar, Rechte 0600 bleiben.
mg_endpunkt_bestand() {   # $1 Datei
    [ -f "$1" ] && hat_inhalt "$1" || return 0
    # 1.1.30 (Fremdpruefung T1-1 A): Bestand ist nur eine EINGERICHTETE Anlage (iSMART-Benutzer oder VIN).
    # hat_inhalt() fragt nur nach dem Merkwort - bis 1.1.29 bekam so auch eine nie eingerichtete Anlage den
    # offenen Endpunkt. Sie wird jetzt wie eine Neuinstallation behandelt (Schluessel fehlt = 0 = aus).
    mg_eingerichtet "$1" || return 0
    command -v php >/dev/null 2>&1 || { echo "<WARNING> php fehlt - endpunkt_ein in $(basename "$1") nicht gesetzt."; return 0; }
    php -r '
        $f = $argv[1];
        $d = json_decode((string) @file_get_contents($f), true);
        if (!is_array($d)) { exit(1); }
        if (array_key_exists("endpunkt_ein", $d)) { exit(3); }
        $d["endpunkt_ein"] = 1;
        $j = json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $t = $f . ".neu." . getmypid();
        if ($j === false || @file_put_contents($t, "") === false) { exit(1); }
        @chmod($t, 0600);
        if (@file_put_contents($t, $j) !== strlen($j) || !@rename($t, $f)) { @unlink($t); exit(1); }
        exit(0);' -- "$1" 2>/dev/null
    case $? in
        0) echo "<OK> endpunkt_ein = 1 gesetzt ($(basename "$1"), Bestand: der HTTP-Endpunkt bleibt offen)." ;;
        3) ;;
        *) echo "<WARNING> endpunkt_ein liess sich in $(basename "$1") nicht setzen." ;;
    esac
}
mg_endpunkt_bestand "$CF"
mg_endpunkt_bestand "$BASE/config/plugins/$PFOLDER.backup.json"

# Altlast aus 1.0.2: cron.php lag im UNANGEMELDETEN Webordner und war damit
# fuer jeden erreichbar, der die LoxBerry-Oberflaeche im Netz sieht. Jeder
# Aufruf startet mosquitto_sub mit -W 3, haelt also drei Sekunden lang einen
# PHP-Arbeiter fest. Seit 1.0.3 liegt die Datei unter bin/.
ALT="$BASE/webfrontend/html/plugins/$PFOLDER/cron.php"
# Gemeldet wird, was nachgesehen wurde: bis 1.1.14 kam die <OK>-Zeile auch,
# wenn rm scheiterte (gemessen 18.09.2026 in WSL, Pruefung-MGiSmart-1.1.14,
# Fall K10) - hier also ein unangemeldet erreichbarer Endpunkt als "entfernt".
if [ -f "$ALT" ]; then
    rm -f "$ALT" 2>/dev/null
    if [ -e "$ALT" ]; then
        echo "<WARNING> Die alte, ueber HTTP erreichbare cron.php liess sich nicht entfernen: $ALT"
    else
        echo "<OK> Alte, ueber HTTP erreichbare cron.php entfernt."
    fi
fi

# Altlast aus 1.0.2 bis 1.0.8: die nie gelesene Datei unter falschem Namen.
# Sie entstand bis dahin GENAU HIER, in diesem Skript.
if [ -f "$CDIR/mgismart.json" ]; then
    rm -f "$CDIR/mgismart.json" 2>/dev/null
    if [ -e "$CDIR/mgismart.json" ]; then
        echo "<WARNING> Die verwaiste mgismart.json liess sich nicht entfernen: $CDIR/mgismart.json"
    else
        echo "<OK> Verwaiste mgismart.json entfernt (sie wurde bis 1.0.8 hier angelegt)."
    fi
fi

# Das Schlusswort zur Konfiguration steht hier nur, wenn postinstall.sh es
# hierher verwiesen hat: dort war mg.json noch nicht eingerichtet, die
# Ablage von preupgrade.sh aber schon.
if [ $MG_VORHER = 0 ] && [ $MG_GESICHERT = 1 ]; then
    if mg_eingerichtet "$CF"; then
        echo "<OK> Aktualisierung abgeschlossen, Einstellungen uebernommen."
    else
        echo "<WARNING> Die Einstellungen liessen sich nicht zurueckholen."
        echo "<WARNING> Bitte die Plugin-Oberflaeche oeffnen. Im Reiter MQTT gehoeren die"
        echo "<WARNING> Zugangsdaten des Brokers, der iSMART-Benutzername und die"
        echo "<WARNING> Fahrzeug-Kennung (VIN) hinein."
    fi
fi

# Gruppe 39 (1.1.28, 2.2): die Befehlsbruecke starten - als Letztes, nach dem
# Zurueckholen der Konfiguration. Die Marke hat postinstall.sh schon abgeraeumt
# (trap); befehlsbruecke.sh startet nur mit dem Haken "Befehle ueber MQTT
# annehmen" (ab Werk aus, auch beim Update) und misst danach, ob sie laeuft.
BBSH="$BASE/bin/plugins/$PFOLDER/befehlsbruecke.sh"
if [ -f "$BBSH" ]; then
    BB_AUS=$(timeout 40 bash "$BBSH" start 2>&1 | head -n 1)
    case "$BB_AUS" in
        *gestartet*|*laeuft*) echo "<OK> Befehlsbruecke: $BB_AUS" ;;
        "Haken aus - kein Start.") echo "<INFO> Befehlsbruecke: aus (Reiter MQTT, Haken 'Befehle ueber MQTT annehmen')." ;;
        *) echo "<WARNING> Befehlsbruecke: $BB_AUS - der Minutentakt versucht es erneut." ;;
    esac
fi

# [upgrade_daten] Alles ist zurueckgespielt: den Stand fuer den Abbruchfall abraeumen.
if command -v upgrade_daten_fertig >/dev/null 2>&1; then upgrade_daten_fertig "$UPGD_ORDNER" "$UPGD_WURZEL"; fi
exit 0
