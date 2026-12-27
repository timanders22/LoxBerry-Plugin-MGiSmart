#!/bin/bash
# MG iSmart - preupgrade
# command <TEMPFOLDER> <NAME> <FOLDER> <VERSION> <BASEFOLDER>
#
# WAS HIER BIS 1.0.8 FALSCH WAR
# Dieses Skript sicherte "mgismart.json" und "mgismart.log". Gelesen und
# geschrieben werden aber "mg.json" und "mg.log" (mg_paths() in mg_lib.php).
# Die Quelle gab es also gar nicht - das Skript war fuer seinen erklaerten
# Zweck wirkungslos, und das Protokoll ging bei jedem Upgrade verloren. Genau
# derselbe Fehler war fuer postinstall.sh mit 1.0.3 behoben und hier stehen
# geblieben.
#
# WARUM HIER UND NICHT SPAETER
# Der Installer raeumt unmittelbar nach diesem Skript auf:
#   preupgrade -> rm -rf config/plugins/<ordner>/ und data/plugins/<ordner>/
#              -> config/* aus dem Archiv kopieren -> postinstall -> postupgrade
# Wer eine Konfiguration ueber das Upgrade retten will, muss das VOR dem
# Loeschen tun. $1 ist eine Kennung, $6 der Arbeitsordner des Installers.

# [upgrade_daten] Argumente des Installers festhalten - unten sichert der gemeinsame Baustein
# [upgrade_daten] upgrade_daten.sh (neben diesem Skript) den ganzen Datenordner.
UPGD_ORDNER="$3"; UPGD_WURZEL="$5"
[ -f "$(dirname "$0")/upgrade_daten.sh" ] || { echo "<FAIL> Der Baustein upgrade_daten.sh fehlt neben $(basename "$0") - das Paket ist unvollstaendig, nichts angefasst."; exit 2; }
# [upgrade_daten] Einstellungen und Dienstmerker festhalten; nach einem abgebrochenen Update zuerst dessen Stand herstellen.
. "$(dirname "$0")/upgrade_daten.sh" && upgrade_daten_anfang "$UPGD_ORDNER" "$UPGD_WURZEL" "$(dirname "$0")"

PFOLDER="${3:-mgismart}"
# Gruppe 39 (1.1.28, V7-a/T1-3): dieselbe Pruefung wie preinstall.sh - ein Ordnername
# mit "/" oder "." waere ein Pfad hinaus (Marke, Ablage). Bis 1.1.27 lief das Skript weiter.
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
    echo "<WARNING> Das LoxBerry-Wurzelverzeichnis liess sich nicht bestimmen - fuer das Update wurde nichts beiseitegelegt."
    echo "<WARNING> Die Einstellungen holt dann die Zweitschrift neben dem Konfigordner (<ordner>.backup.json) zurueck."
    exit 2
fi
# Seit 1.1.18 (Entscheidung 1 vom 29.09.2026): die Upgrade-Marke NEBEN dem Datenordner, als Erstes nach der
# Wurzel. preinstall.sh erkennt daran die Aktualisierung, postinstall.sh spielt nur mit ihr
# zurueck und raeumt sie ab. Ohne Marke hielte preinstall.sh das Update fuer eine
# Neuinstallation - deshalb Abbruch mit rc 2, VOR purge_installation.
MARKE="$BASE/data/plugins/$PFOLDER.upgrade_laeuft"
{ date +%s > "$MARKE"; } 2>/dev/null
if ! grep -qx '[0-9][0-9]*' "$MARKE" 2>/dev/null; then
    echo "<FAIL> Die Marke $MARKE liess sich nicht anlegen - die Aktualisierung wird abgebrochen,"
    echo "<FAIL> die bisherige Fassung bleibt unveraendert installiert."
    exit 2
fi
if [ -z "$ABLAGE" ]; then
    echo "<WARNING> Kein brauchbarer Ablageort fuer das Update (Argument 1 und 6) - nichts beiseitegelegt."
    echo "<WARNING> Die Einstellungen holt dann die Zweitschrift neben dem Konfigordner (<ordner>.backup.json) zurueck."
    rm -f "$MARKE" 2>/dev/null
    exit 2
fi
mkdir -p "$ABLAGE" 2>/dev/null

# Gruppe 39 (1.1.28, 2.2): die Befehlsbruecke vor dem Austausch der Dateien anhalten.
# Die Marke liegt schon - der Waechter im Minutenlauf startet sie bis zum Ende des
# Updates nicht neu. Bis 1.1.27 gab es keine Bruecke (dann fehlt die Datei).
BBSH="$BASE/bin/plugins/$PFOLDER/befehlsbruecke.sh"
if [ -f "$BBSH" ]; then
    echo "<INFO> Befehlsbruecke: $(timeout 40 bash "$BBSH" stop 2>&1 | head -n 1)"
fi

# Gemeldet wird, was nachgesehen wurde: bis 1.1.16 lief jedes cp stumm, auch
# wenn es scheiterte (unter "ulimit -f 0" gemessen, Pruefung-MGiSmart-1.1.17,
# Fall A6). Die Ablage raeumt der Installer mit seinem Arbeitsordner weg.
MG_FEHL=0
mg_ablegen() {   # $1 Quelle, $2 Name in der Ablage
    [ -f "$1" ] || return 0
    if cp -p "$1" "$ABLAGE/$2" 2>/dev/null && cmp -s "$1" "$ABLAGE/$2"; then
        echo "<OK> $2 fuer das Update beiseitegelegt."
    else
        MG_FEHL=1
        echo "<WARNING> $2 liess sich nicht beiseitelegen ($ABLAGE)."
    fi
}
mg_ablegen "$BASE/config/plugins/$PFOLDER/mg.json" mg.json
MG_FEHL_VOR=$MG_FEHL
mg_ablegen "$BASE/log/plugins/$PFOLDER/mg.log" mg.log
# Das Protokoll ist nichts, wofuer das Update abbricht.
MG_FEHL=$MG_FEHL_VOR
# Die mitgeschriebenen Ladevorgaenge liegen unter data/ und werden vom
# Installer ebenfalls entfernt. Sie sind kein Zustand, den das Plugin
# wiederherstellen koennte - also mitnehmen.
mg_ablegen "$BASE/data/plugins/$PFOLDER/ladungen.json" ladungen.json
# Gruppe 39 (1.1.28, 3.1): die Mitschrift einer laufenden Ladung (Preis je Minute) -
# der Installer leert den Datenordner; ohne sie gaebe es nach dem Update keine Kosten.
# 1.1.30 (Fremdpruefung T1-4): auch Fahrzeug 10 bis 99 (bis 1.1.29 nur [0-9]); nicht [0-9]* - das traefe
# auch ladung_laufend<n>_letzte.json.
for MG_LL in "$BASE/data/plugins/$PFOLDER"/ladung_laufend[0-9].json \
             "$BASE/data/plugins/$PFOLDER"/ladung_laufend[0-9][0-9].json; do
    [ -f "$MG_LL" ] && mg_ablegen "$MG_LL" "$(basename "$MG_LL")"
done
if [ "$MG_FEHL" != 0 ]; then
    # 05.11.2026: bis hierher Warnung und exit 0 - die Zweitschrift schreibt dieser Haken gar nicht frisch.
    echo "<FAIL> Nicht alles liess sich beiseitelegen ($ABLAGE) - die Aktualisierung wird abgebrochen, damit der Purge die"
    echo "<FAIL> Originale nicht loescht. Die bisherige Fassung bleibt installiert."
    rm -f "$MARKE" 2>/dev/null
    exit 2
fi
# befehle/ ueberlebt das Update bewusst nicht: die Befehlsbruecke legt den Ordner samt Optionsdatei beim
# Start neu an (Regeln/06, Entscheidung des Hausherrn 15.11.2026). Alles andere im Datenordner traegt der
# Baustein unten ueber das Update.
UPGD_OHNE="befehle"
# [upgrade_daten] Gemeinsamer Baustein (Werkzeuge/gemeinsam/upgrade_daten.sh): den ganzen Datenordner
# [upgrade_daten] neben den Ordner sichern; misslingt das, bricht die Aktualisierung mit Rueckgabe 2 ab.
if [ -f "$(dirname "$0")/upgrade_daten.sh" ] && . "$(dirname "$0")/upgrade_daten.sh"; then
    upgrade_daten_sichern "$UPGD_ORDNER" "$UPGD_WURZEL" || exit 2
else
    echo "<FAIL> Der Baustein upgrade_daten.sh fehlt neben $(basename "$0") - die Aktualisierung wird abgebrochen,"
    echo "<FAIL> die bisherige Fassung bleibt installiert."
    exit 2
fi
exit 0
