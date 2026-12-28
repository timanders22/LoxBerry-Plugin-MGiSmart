<?php
/**
 * MG iSmart - gemeinsame Bibliothek
 *
 * Bringt die Daten eines oder mehrerer MG-Elektrofahrzeuge (iSMART / SAIC)
 * nach Loxone und schickt Befehle zurueck.
 *
 * ARCHITEKTUR
 * Es gibt keine offizielle Schnittstelle von MG/SAIC. Die Daten holt das
 * quelloffene "SAIC MQTT Gateway" (Docker-Container) und veroeffentlicht sie
 * per MQTT. Dieses Plugin liest die Werte vom MQTT-Broker (mosquitto_sub),
 * uebersetzt sie in kompakte Loxone-Zeilen, veroeffentlicht sie auf Wunsch
 * unter eigenen, lesbaren Themen und schickt Befehle zurueck (mosquitto_pub).
 *
 * DIE TOPIC-NAMEN SIND GEMESSEN, NICHT GERATEN.
 * Alle unten benutzten Themen stehen woertlich in src/mqtt_topics.py des
 * Gateways (Zweig main, Abruf 23.08.2026). Bis 1.0.8 enthielt die Liste neun
 * Namen, die es dort nie gab (battery/soc, drivetrain/targetSoc,
 * chargingState, chargingConnected, chargingPower, chargingTimeRemaining,
 * odometer, batteryVoltage, rangeElectric) - sie sind entfernt. Der einzige
 * Ersatzname, der wirklich gebraucht wurde, war falsch geschrieben:
 * drivetrain/soc_kwh, nicht socKwh.
 *
 * Kompatibel mit PHP 7.4 und PHP 8.x (LoxBerry 3.x/4.x).
 * Alle Funktionen tragen das Praefix mg_ (LBWeb::lbheader() setzt SDK-Globals).
 */

error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
date_default_timezone_set('Europe/Berlin');

/** Sekunden zwischen dem 01.01.1970 und dem 01.01.2009 (Loxone-Zeitrechnung). */
if (!defined('MG_LOXONE_EPOCHE')) {
    define('MG_LOXONE_EPOCHE', 1230768000);
}

/* Ab welchem Alter der Momentaufnahme (Minuten) OK auf 0 faellt: das
 * Dreifache des Abruftakts (cron.01min, also 3 min) - Entscheidung 4 vom
 * 29.09.2026. Dieselbe Grenze nutzen die Selbstpruefung und die Ampel im
 * Reiter "Gateway einrichten"; sie steht deshalb genau hier und nirgends
 * sonst. Bis 1.1.17 blieb OK=1 bei jedem Alter stehen. */
if (!defined('MG_OK_ALTER_MIN')) {
    define('MG_OK_ALTER_MIN', 3);
}

/* Der Gateway-Container, den das Plugin selbst anlegt (Entscheidung 7 vom
 * 30.09.2026). Das Abbild steht in der README des Gateways
 * (github.com/SAIC-iSmart-API/saic-python-mqtt-gateway, gelesen 30.09.2026).
 * MG_GW_DEF ist die Fassung der Container-Beschreibung (Labels, Variablen,
 * Netz): weicht sie am laufenden Container ab, zeigt die Ampel "veraltet". */
if (!defined('MG_GW_BILD')) {
    define('MG_GW_BILD', 'saicismartapi/saic-python-mqtt-gateway');
}
if (!defined('MG_GW_DEF')) {
    define('MG_GW_DEF', '1');
}
/* Zeitgrenze fuer docker pull beim Aktualisieren (A4, seit 1.1.19): so lang
 * wie docker run beim Anlegen, das das Abbild ebenfalls holt. */
if (!defined('MG_GW_PULL_SEK')) {
    define('MG_GW_PULL_SEK', 900);
}
/* b1 (seit 1.1.23): Anmeldung bei MG aus dem Protokoll des Gateways.
 * MG_ANM_PROT_ZEILEN - so viele letzte Zeilen liest die Ampel (docker logs
 * --tail); MG_ANM_PROT_STARTFENSTER - so viele Sekunden nach dem Start des
 * Containers liest sie zusaetzlich (dort steht die Anmeldung, gemessen
 * 02.10.2026); MG_ANM_LAEUFT_S - ab diesem Alter einer Zeile "Logging in"
 * ohne folgendes "Logged in" zeigt die Ampel gelb "Anmeldung laeuft". */
if (!defined('MG_ANM_PROT_ZEILEN')) {
    define('MG_ANM_PROT_ZEILEN', 2000);
}
if (!defined('MG_ANM_PROT_STARTFENSTER')) {
    define('MG_ANM_PROT_STARTFENSTER', 900);
}
if (!defined('MG_ANM_LAEUFT_S')) {
    define('MG_ANM_LAEUFT_S', 120);
}
/* Gruppe 39 (1.1.28): die Grenzen der neuen Teile - jede genau einmal (Regeln/04 :146).
 *   MG_SCHON_SO_FRISCH       V1: "Zielzustand liegt schon an" gilt nur bei einem Fahrzeugstand bis 10 min.
 *   MG_VORKLIMA_VERSUCHE     V2: hoechstens drei Versuche je Abfahrt (Senden, Auffrischen vor dem zweiten
 *                            Senden, Senden), Abstand MG_VORKLIMA_ABSTAND Sekunden.
 *   MG_VORKLIMA_FRISCH       3.2: der Aussenwert des Fahrzeugs gilt nur bis 60 min Fahrzeugstand.
 *   MG_AUSSEN_LOXONE_FRISCH  E-E4: die Aussentemperatur aus Loxone (mg/befehl/aussentemp) gilt 30 min.
 *   MG_HAUS_FRIST            2.4: ein Haus-Thema gilt, solange sein Zaehler sich binnen 120 s live aendert.
 *   MG_HAUS_LESEFENSTER      2.4: so lange wartet der abgekoppelte Leser hoechstens am Broker (Phasenfalle).
 *   MG_ANKUNFT_ABSTAND       2.4: hoechstens eine Ankunftsabfrage je Fahrzeug in 30 min,
 *   MG_ANKUNFT_FZALTER       nur wenn der Fahrzeugstand aelter als 5 min ist.
 *   MG_LADUNG_TAKT/_LUECKE   3.1: eine Probe steht fuer 60 s; ein Loch ueber 120 s ist eine Luecke.
 *   MG_LADUNG_ABDECKUNG      3.1: unter 90 % Energie mit Preis keine Kosten (-1), nie geschaetzt. */
if (!defined('MG_SCHON_SO_FRISCH')) {
    define('MG_SCHON_SO_FRISCH', 10);
    define('MG_VORKLIMA_VERSUCHE', 3);
    define('MG_VORKLIMA_ABSTAND', 120);
    define('MG_VORKLIMA_FRISCH', 60);
    define('MG_AUSSEN_LOXONE_FRISCH', 1800);
    define('MG_HAUS_FRIST', 120);
    define('MG_HAUS_LESEFENSTER', 65);
    define('MG_ANKUNFT_ABSTAND', 1800);
    define('MG_ANKUNFT_FZALTER', 5);
    define('MG_LADUNG_TAKT', 60);
    define('MG_LADUNG_LUECKE', 120);
    define('MG_LADUNG_ABDECKUNG', 0.9);
}


/* Den LoxBerry-Wurzelordner ohne festen Systempfad bestimmen.
 *
 * Vom eigenen Ablageort aufwaerts, bis ein Verzeichnis gefunden ist, das
 * config/plugins, data/plugins UND config/system/general.json enthaelt
 * (Regeln/06). Bis 1.1.14 genuegten config/plugins und webfrontend: gemessen
 * am 18.09.2026 in WSL (Pruefung-MGiSmart-1.1.14, Fall P1) hielt die
 * Bibliothek eines ausgepackten Archivs einen fremden Baum mit diesen beiden
 * Ordnern fuer die Wurzel und legte dort beim ersten Oeffnen der Oberflaeche
 * Konfiguration und Zweitschrift an. Ein LoxBerry hat immer general.json.
 */
if (!function_exists('lb_wurzel_ermitteln')) {
    function lb_wurzel_ermitteln()
    {
        $d = __DIR__;
        for ($i = 0; $i < 8; $i++) {
            if (is_dir($d . '/config/plugins') && is_dir($d . '/data/plugins')
                && is_file($d . '/config/system/general.json')) {
                return $d;
            }
            $eltern = dirname($d);
            if ($eltern === $d) { break; }
            $d = $eltern;
        }
        return '';
    }
}

/* 1.1.31: die gemeinsame Sprachausgabe (Stamm 1.3.0), neben dieser Datei - wie sie selbst in html/ (kein Endpunkt, 403). */
require_once __DIR__ . '/sprachausgabe.php';
require_once __DIR__ . '/meldung.php';     // Statusmeldungen an SignalBot (seit 1.1.51)
/* 1.1.43: Das gemeinsame Sicherungsmodul (Abschrift von Werkzeuge/gemeinsam/sicherung.php, Auftrag des
 * Hausherrn 12.11.2026): Einstellungen sichern und zurueckspielen nach denselben Regeln wie in den
 * anderen Linien. Die Beschreibung dieser Linie steht in mg_sicherung_beschreibung(). */
require_once __DIR__ . '/sicherung.php';
require_once __DIR__ . '/schaubild.php';
require_once __DIR__ . '/haus_bereiche.php';     // gemeinsame Bereiche unter haus/ (seit 1.1.51, Regeln/07)
require_once __DIR__ . '/gesund.php';

/* Die LoxBerry-Wurzel: $LBHOMEDIR, wenn dort config/plugins, data/plugins und
 * config/system/general.json liegen, sonst die Aufwaertssuche
 * lb_wurzel_ermitteln() (mit general.json). '' heisst: keine Wurzel.
 * Gruppe 39 (1.1.28, V7-g/T3-4): bis 1.1.27 genuegten unter $LBHOMEDIR die
 * beiden Ordner - ein fremder Baum ohne general.json galt als Wurzel, waehrend
 * die Aufwaertssuche sie seit 1.1.15 verlangt (Regeln/06). */
function mg_lbhome()
{
    $h = rtrim((string) getenv('LBHOMEDIR'), '/');
    if ($h !== '' && is_dir($h . '/config/plugins') && is_dir($h . '/data/plugins')
        && is_file($h . '/config/system/general.json')) {
        return $h;
    }
    return lb_wurzel_ermitteln();
}

function mg_paths()
{
    $home = mg_lbhome();
    /* Der Ordnername. LBPPLUGINDIR ist die Auskunft von LoxBerry SELBST und
     * hat Vorrang; von ihr zaehlt nur der letzte Pfadteil, und Namen, die
     * nachweislich kein Pluginordner sind, gelten auch dort nicht. Sonst der
     * eigene Ablageort: installiert liegt diese Datei unter
     * webfrontend/html/plugins/<ordner>/ - auch in der Upgrade-Luecke, in der
     * purge_installation config/plugins/<ordner>/ geloescht hat (Regeln/06).
     * Der feste Name greift nur, wo der abgeleitete kein Pluginordner sein
     * KANN - aus dem ausgepackten Archiv heisst er 'html'. */
    $nie = array('', '.', '/', 'html', 'htmlauth', 'bin', 'plugins', 'webfrontend');
    $lbp = basename(rtrim((string) getenv('LBPPLUGINDIR'), '/'));
    $lbp_gilt = !in_array($lbp, $nie, true);
    $ordner = basename(__DIR__);
    if ($lbp_gilt) {
        $ordner = $lbp;
    } elseif (in_array($ordner, $nie, true)) {
        $ordner = 'mgismart';
    }
    /* ARCHIVMODUS. Die Pfade DER ANLAGE gelten nur, wenn diese Bibliothek dort
     * installiert liegt (<Wurzel>/webfrontend/html/plugins/<ordner>, physisch
     * verglichen) oder der Aufrufer Wurzel UND Ordner ausdruecklich nennt
     * ($LBHOMEDIR und $LBPPLUGINDIR - so arbeiten die Pruefwerkzeuge mit ihrer
     * Attrappe, und so ruft uninstall/uninstall die Bibliothek). Sonst ist das
     * ein ausgepacktes Archiv oder ein Pruefordner.
     *
     * Bis 1.1.16 nahm ein Archiv unterhalb einer echten Wurzel diese Wurzel
     * und ueber den Rueckfall den Ordner 'mgismart' - Konfiguration, Daten,
     * Protokoll der Anlage; mit $LBHOMEDIR allein, wie es am Geraet in
     * /etc/environment steht, ebenso; tmp war in beiden Zweigen
     * /tmp/mgismart (in WSL gemessen, Pruefung-MGiSmart-1.1.17, Faelle B1,
     * B2, B5, B6). Bauart awm_paths() (AWM-Abfuhr 1.4.13), dort aus
     * tb_paths() (Spotpreis-Tibber 0.9.19). */
    $gefunden = $home;
    if ($home !== '') {
        $soll = @realpath($home . '/webfrontend/html/plugins/' . basename(__DIR__));
        $ist = @realpath(__DIR__);
        $installiert = ($soll !== false && $ist !== false && $soll === $ist);
        $ausdruecklich = $lbp_gilt && $home === rtrim((string) getenv('LBHOMEDIR'), '/');
        if (!$installiert && !$ausdruecklich) {
            $home = '';
        }
    }
    if ($home !== '') {
        return array(
            'config' => $home . '/config/plugins/' . $ordner . '/mg.json',
            'backup' => $home . '/config/plugins/' . $ordner . '.backup.json',
            'log' => $home . '/log/plugins/' . $ordner . '/mg.log',
            // Fehlerausgabe des Minutentakts (cron/cron.01min, seit 1.1.18).
            'cronerr' => $home . '/log/plugins/' . $ordner . '/cron.err',
            'datadir' => $home . '/data/plugins/' . $ordner,
            /* Je Ordner ein eigener Zwischenspeicher: bis 1.1.16 teilten
             * sich eine Zweitinstallation (mgismart01) und die erste
             * /tmp/mgismart - Drosselung, Meldungen, Veroeffentlichungsstand. */
            'tmp' => '/tmp/' . $ordner,
            'lbhome' => $home,
            'plugin' => $ordner,
            'archiv' => '',
        );
    }
    /* Keine Wurzel (Entwicklung, Pruefstand, fremder Baum) oder Archivmodus:
     * die Ersatzpfade unter dem Temp-Ordner, unter einem EIGENEN Namen - nie
     * ein Pfad der Anlage, nie einer ab der Laufwerkswurzel und nie der
     * Zwischenspeicher /tmp/<ordner> der Anlage. bin/cron.php steigt in beiden
     * Faellen vorher aus. */
    $tmp = sys_get_temp_dir() . '/mgismart-archiv';
    return array(
        'config' => $tmp . '/mg.json',
        'backup' => $tmp . '/mg.backup.json',
        'log' => $tmp . '/mg.log',
        'cronerr' => $tmp . '/cron.err',
        'datadir' => $tmp . '/data',
        'tmp' => $tmp,
        'lbhome' => '',
        'plugin' => $ordner,
        // Die gefundene Wurzel, wenn diese Datei NICHT darin installiert liegt
        // (Archivmodus) - fuer die Meldung von bin/cron.php; sonst leer.
        'archiv' => $gefunden,
    );
}

/* ==================================================================
 * Atomar schreiben
 *
 * file_put_contents() kuerzt die Datei zuerst auf null und schreibt dann.
 * Wer in diesem Augenblick liest, bekommt eine leere oder halbe Datei.
 *
 * Nachgemessen mit gleichzeitigem Lesen und Schreiben ueber sechs Sekunden:
 *   unmittelbar:  5.490 halbe und 818.249 LEERE Lesevorgaenge
 *   atomar:       0 halbe, 0 leere
 * ================================================================== */

function mg_write_atomic($datei, $inhalt, $rechte = 0644)
{
    // json_encode liefert bei ungueltigem UTF-8 false, und
    // file_put_contents($p, false) schreibt klaglos 0 Bytes und meldet Erfolg.
    if ($inhalt === false || $inhalt === null) {
        return false;
    }
    $inhalt = (string) $inhalt;
    $ordner = dirname($datei);
    if (!is_dir($ordner) && !@mkdir($ordner, 0775, true) && !is_dir($ordner)) {
        return false;
    }
    $tmp = $datei . '.' . getmypid() . '.' . mt_rand(1000, 9999) . '.tmp';
    /* Rechte VOR dem Inhalt setzen, nicht erst danach. Sonst liegt das
     * Aktionstoken einen Augenblick lang mit 0644 im Ordner - kurz, aber
     * lesbar. Erst anlegen, dann beschraenken, dann fuellen. */
    if (@file_put_contents($tmp, '') === false) {
        return false;
    }
    @chmod($tmp, $rechte);
    if (@file_put_contents($tmp, $inhalt) !== strlen($inhalt)) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $datei)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function mg_write_json($datei, $daten, $rechte = 0644)
{
    return mg_write_atomic($datei, json_encode($daten,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $rechte);
}

function mg_json_lesen($pfad)
{
    if (!is_file($pfad)) {
        return array();
    }
    $d = json_decode((string) @file_get_contents($pfad), true);
    return is_array($d) ? $d : array();
}

/**
 * Zeichen statt Bytes kuerzen - aber nur, wenn mbstring da ist.
 *
 * Bis 1.0.8 stand hier unmittelbar mb_substr(). mbstring ist eine Erweiterung
 * und steht nicht in dpkg/apt; ohne sie brachen die Debug-Ansicht und der
 * Rohdatenblock des Reiters Test mit einem Fatal error ab (gemessen). Die
 * Pflichtpruefung nennt genau diesen Fall.
 */
function mg_kuerzen($s, $n)
{
    $s = (string) $s;
    if (function_exists('mb_substr')) {
        return mb_substr($s, 0, $n);
    }
    return substr($s, 0, $n);
}

/* ==================================================================
 * Konfiguration
 *
 * ALLE Vorgabewerte stehen in mg_vorgaben(), an genau einer Stelle. Ein
 * zweiter Vorgabewert im Speicher-Handler ist die klassische Falle: beim
 * ersten Anlauf wird nur einer von beiden geaendert.
 * ================================================================== */

function mg_vorgaben()
{
    return array(
        // --- Broker (Reiter MQTT) ---
        'broker_host' => '127.0.0.1',
        'broker_port' => 1883,
        'broker_user' => '',
        'broker_pass' => '',
        'prefix' => 'saic',             // MQTT_TOPIC des Gateways
        'saic_user' => '',              // Benutzername (Teil des Topic-Pfads)
        /* iSMART-Kennwort, seit 1.1.18: das Plugin legt den Gateway-Container
         * selbst an und braucht es fuer "neu anlegen" (FRAGEN_7UHR Nr. 8).
         * Es liegt wie broker_pass in dieser 0600-Datei, in der Zweitschrift
         * und in der Sicherungsdatei - und wird nie ausgegeben. */
        'saic_pass' => '',
        'vins' => array(),              // Fahrzeug-Kennungen, ab 1.1.0 mehrere
        'vin' => '',                    // Altbestand bis 1.0.8, wird uebernommen

        // --- Fahrzeug ---
        'capacity' => 61.1,             // nutzbare Kapazitaet, nur Rueckfallebene
        'namen' => array(),             // Anzeigenamen je Fahrzeug

        // --- Steuerung ---
        'commands' => 1,                // Steuerbefehle erlauben
        // ZWEITER Haken, ab Werk AUS: Befehle, die in den Betrieb eingreifen
        // (Licht und Hupe, Ver- und Entriegeln). Bis 1.0.8 stand "Auto finden"
        // hinter demselben Haken wie "Ladestrom 6 A".
        'gefahr_ein' => 0,
        // Drosselung. Das Schalten weckt die Fahrzeugelektronik; ein
        // virtueller Ausgang, der bei jedem Zyklus feuert, sendet sonst bei
        // jedem Zyklus ans Auto.
        'befehl_abstand' => 60,         // Sekunden zwischen zwei gleichen Befehlen
        'strom_abstand' => 300,         // Sekunden fuer die Ladestromgrenze
        'befehle_stunde' => 30,         // Obergrenze je Stunde ueber alle Befehle
        'wirkung_pruefen' => 1,         // nach dem Senden nachsehen, ob es wirkte
        'wartezeit' => 6,               // Sekunden, die dafuer gewartet wird

        // --- Heimzone (Standort) ---
        'ort_ein' => 1,
        'heim_breite' => '',
        'heim_laenge' => '',
        'heim_radius' => 150,           // Meter

        // --- Benachrichtigungen ---
        'notify' => array(),

        // --- Sprachansagen (1.1.31): ab Werk EIN; gilt nur, solange der Schluessel nie gespeichert wurde (mg_config(): $cfg += Vorgaben) ---
        'tts' => ansage_werk_block(),
        'ansage_regeln' => ansage_regeln_vorgaben(),
        'ansage_haken' => mg_ansage_haken_vorgabe(),
        'meldung' => meld_vorgaben(mg_meld_haken_vorgabe(), mg_meld_haken_vorgabe()),     // 1.1.51: Meldungen an SignalBot, ab Werk aus
        'schaubild' => schaubild_vorgaben(),
        'ansage_token_herkunft' => array(),     // Feldname => 'nachbar': uebernommen, nicht von Hand (Stamm 1.3.1)

        // --- Kabel vergessen (1.1.31) ---
        'kabel_soc' => 30,
        'kabel_uhr' => '20:00',
        'kabel_abfahrt_min' => 60,
        'signal_kabel' => 0,
        'signal_praefix' => 'signalbot',

        // --- Vorklimatisierung: Mindest-Akku (1.1.31) ---
        'vorklima_min_soc' => 20,
        'vorklima_nur_kabel' => 0,

        // --- Sammelthemen haus/fahrzeug/<name>/... (1.1.31, ab Werk an) ---
        'haus_fahrzeug_ein' => 1,

        // --- Eigene MQTT-Veroeffentlichung (Regelweg laut Hausregeln) ---
        'mqtt_ein' => 0,
        'mqtt_praefix' => 'mg',

        // --- Vorklimatisierung ueber den Abfahrts-Assistenten ---
        'abfahrt_ein' => 0,
        'abfahrt_praefix' => 'abfahrt',
        'abfahrt_vorlauf' => 20,        // Minuten vor der Abfahrt
        'abfahrt_temp' => 21,
        'abfahrt_fahrzeug' => 1,

        // --- Ladeempfehlung aus einem fremden Thema (PV, Spotpreis) ---
        'ladeempf_ein' => 0,
        'ladeempf_thema' => '',
        'ladeempf_grenze' => 0,
        'ladeempf_unter' => 0,          // 1 = ausloesen, wenn UNTER der Grenze
        'ladeempf_hoch' => 'strom_max', // Befehl bei "Ueberschuss da"
        'ladeempf_runter' => 'strom_6', // Befehl bei "kein Ueberschuss"
        'ladeempf_fahrzeug' => 1,

        /* --- Ladeplan und Batterieheizplan ---
         *
         * AB WERK AUS, und das ist kein Zufall. Die Gestalt der Nutzlast ist
         * belegt (siehe mg_nutzlast()), aber ob das FAHRZEUG sie annimmt, ist
         * hier nie an einem Auto erprobt worden - und das kann keine Quelle
         * beantworten. Ein Schalter, der das sagt, ist ehrlicher als eine
         * Funktion, die so tut, als sei sie gemessen. */
        'plan_ein' => 0,
        'plan_von' => '22:00',
        'plan_bis' => '06:00',
        'plan_modus' => 'until_configured_soc',
        'heizplan_von' => '05:30',

        // --- Ladungen mitschreiben ---
        'ladungen_ein' => 1,
        'ladungen_max' => 200,

        // --- Endpunkt ---
        'aktionstoken' => '',

        /* --- Gruppe 39 (1.1.28): alle neuen Schalter ab Werk AUS ---
         * Befehle ueber MQTT (Befehlsbruecke 1.0.2, Abschnitt 2.2). Der zweite
         * Haken gilt fuer die eingreifenden Befehle (Finden, Ver- und
         * Entriegeln, Kofferraum - E-E2); er wirkt nur zusammen mit gefahr_ein. */
        'befehle_mqtt_ein' => 0,
        'befehle_mqtt_steuern' => 0,
        /* Der HTTP-Endpunkt mg.php (E-E1): 0 sperrt alles ausser ?selftest.
         * postupgrade.sh setzt 1 fuer den Bestand, wenn der Schluessel fehlt. */
        'endpunkt_ein' => 0,
        // Haus-Themen (Abschnitt 2.4, Nr. 15), je eigener Haken, lesen nur.
        'haus_abfahrt_ein' => 0,
        'vorklima_anwesend_ein' => 0,
        'ankunft_ein' => 0,
        // je Fahrzeug (Index 0 = Fahrzeug 1): '', 'tag:<name>' oder 'person:<name>'
        'ankunft_quellen' => array(),
        'haus_strompreis_ein' => 0,
        // Vorklimatisierung nur bei Kaelte oder Hitze (Abschnitt 3.2)
        'vorklima_wetter_ein' => 0,
        'vorklima_kalt_unter' => 5,
        'vorklima_heiss_ueber' => 25,
    );
}

/**
 * Nur-Lesen fuer den ganzen Vorgang an- oder abfragen.
 *
 * mg.php - der unangemeldete Endpunkt - setzt das einmal ganz oben.
 * Danach legt mg_config() nichts mehr an, gleich ueber welchen der
 * 27 Aufrufwege es erreicht wird. Ein Beiwert an einzelnen
 * Aufrufstellen haette die 25 mittelbaren nicht gedeckt und waere beim
 * naechsten Umbau vergessen worden.
 */
function mg_nur_lesen($setzen = null)
{
    static $an = false;
    if ($setzen !== null) {
        $an = (bool) $setzen;
    }
    return $an;
}

/**
 * Traegt diese Datei ueberhaupt etwas?
 *
 * Nicht "ist sie leer oder {}?", sondern "laesst sie sich als JSON-Objekt mit
 * mindestens einem Schluessel lesen?". Der Unterschied ist gemessen
 * (18.09.2026, WSL, Fall "kaputt"): eine ABGESCHNITTENE mg.json - nicht leer,
 * nicht "{}", fuer json_decode aber unbrauchbar - ging bis 1.1.13 an der
 * Selbstheilung vorbei. mg_json_lesen() gab daraus array(), mg_config()
 * lieferte die blanken Vorgaben, die Oberflaeche wuerfelte ein NEUES
 * Aktionstoken und mg_config_save() schrieb es samt Zweitschrift: das alte
 * Merkwort war fort, jede Loxone-Adresse bekam HTTP 403.
 *
 * Rueckgabe: die gelesenen Daten oder null, wenn die Datei nichts traegt.
 * Bauart: sp_inhalt_oder_null() aus Sprachsteuerung 0.11.7/0.11.8.
 */
function mg_inhalt_oder_null($pfad)
{
    if (!is_file($pfad)) {
        return null;
    }
    $roh = trim((string) @file_get_contents($pfad));
    if ($roh === '') {
        return null;
    }
    $d = json_decode($roh, true);
    if (!is_array($d) || $d === array()) {
        return null;
    }
    return $d;
}

/**
 * Traegt diese Konfiguration das, was nur sie tragen kann?
 *
 * Das Aktionstoken. Es steht in JEDER Loxone-Adresse dieses Plugins (Reiter
 * "Einbindung in Loxone"); geht es verloren, scheitern alle virtuellen
 * Eingaenge im Miniserver, und es gibt keinen Weg, es zurueckzurechnen. Alles
 * andere - Broker, Praefix, VIN - laesst sich in der Oberflaeche noch einmal
 * eintragen.
 *
 * Eine gespeicherte Konfiguration OHNE Merkwort gibt es auf keinem Weg der
 * Oberflaeche: index.php fuellt es beim ersten Seitenaufbau. Steht dort
 * keines, ist die Datei nicht aus einem gespeicherten Stand hervorgegangen.
 */
function mg_config_hat_inhalt($c)
{
    return is_array($c) && $c !== array()
        && trim((string) (isset($c['aktionstoken']) ? $c['aktionstoken'] : '')) !== '';
}

/**
 * Den verdraengten Stand beiseitelegen, statt ihn wegzuwerfen.
 *
 * 0600, denn in der Datei koennen Broker-Passwort und Merkwort stehen. Eine
 * leere Datei und eine mit "{}" sind nichts wert und werden nicht abgelegt.
 * Rueckgabe: der Ablageort, oder '' wenn nichts abzulegen war.
 */
function mg_kaputt_beiseite($datei)
{
    if (!is_file($datei)) {
        return '';
    }
    $roh = @file_get_contents($datei);
    if ($roh === false) {
        return '';
    }
    $rest = preg_replace('/\s+/', '', $roh);
    if ($rest === '' || $rest === '{}' || $rest === '[]') {
        return '';
    }
    /* Ueber eine Nebendatei, nicht mit copy(): copy() kuerzt ein schon
     * liegendes .kaputt zuerst auf null. Scheitert das Schreiben danach
     * (volle Karte), bleibt ein HALBER Stand - gemessen am 18.09.2026 in WSL
     * unter "ulimit -f 1" (Pruefung-MGiSmart-1.1.14, Fall L1: 1024 von 3000
     * Byte). mg_write_atomic() setzt die Rechte vor dem Inhalt. */
    $ziel = $datei . '.kaputt';
    if (!mg_write_atomic($ziel, $roh, 0600)) {
        return '';
    }
    return $ziel;
}

/**
 * Der ZUERST festgestellte Zustand der Konfiguration.
 *
 * Er wird fuer die Dauer des Vorgangs festgehalten und von einem spaeteren
 * "ok" NICHT ueberschrieben: der erste Aufruf von mg_config() heilt die Datei,
 * der zweite - den der Reiter Test macht - saehe sonst eine heile Datei und
 * meldete "in Ordnung", obwohl beim selben Seitenaufruf etwas kaputt war
 * (Regeln/05, Robonect 1.1.0). Werte: ok, leer, aus der Zweitschrift, kaputt,
 * kaputt ohne Zweitschrift.
 */
function mg_config_lage($setzen = null)
{
    static $lage = '';
    if ($setzen !== null && $lage === '') {
        $lage = (string) $setzen;
    }
    return $lage;
}

/**
 * Die Konfiguration lesen.
 *
 * Geheilt wird nach INHALT (mg_inhalt_oder_null(), mg_config_hat_inhalt()),
 * nicht nach Form: eine fehlende, eine leere, eine "{}" und eine
 * ABGESCHNITTENE mg.json sind derselbe Fall, naemlich "traegt nichts". Geheilt
 * wird nur aus einer Zweitschrift, die selbst Inhalt traegt - ein Stand ohne
 * Inhalt darf keinen anderen ersetzen, in keine der beiden Richtungen. Was
 * vorher in der Datei stand, liegt danach als <datei>.kaputt daneben.
 *
 * Im Nur-Lesen-Betrieb (mg.php, der unangemeldete Endpunkt) wird NICHTS
 * geschrieben - auch kein .kaputt. Gelesen wird dann die Zweitschrift
 * unmittelbar; die Tokenpruefung bleibt also moeglich, nur der Schreibzugriff
 * faellt weg. Eine einzige tokenlose Anfrage hat sonst auf jeder Anlage, die
 * schon einmal gespeichert hat, die mg.json angelegt.
 */
function mg_config()
{
    $p = mg_paths();
    /* Erst fragen, dann oeffnen. Ein @file_get_contents() auf eine fehlende
     * Datei ist stumm, aber nicht folgenlos: ein gesetzter Fehlerbehandler
     * sieht die Warnung trotzdem - im Pruefstand steht sie dann als Befund
     * da. Und die Konfigurationsdatei fehlt regelmaessig, naemlich vor dem
     * ersten Speichern. Dasselbe gilt fuer mkdir() auf einen Ordner, den es
     * schon gibt. */
    static $gemeldet = false;
    $quelle = $p['config'];
    $eigen = mg_inhalt_oder_null($p['config']);
    if (mg_config_hat_inhalt($eigen)) {
        mg_config_lage('ok');
    } else {
        $zweit = mg_inhalt_oder_null($p['backup']);
        $hat_zweit = mg_config_hat_inhalt($zweit);
        /* "leer" heisst: es war ohnehin nichts da (fehlende Datei,
         * Aktualisierungsfall "{}"). Nur dann ist der Zustand harmlos. */
        $rest = is_file($p['config'])
            ? preg_replace('/\s+/', '', (string) @file_get_contents($p['config'])) : '';
        $leer = ($rest === '' || $rest === '{}' || $rest === '[]');
        if (mg_nur_lesen()) {
            mg_config_lage($hat_zweit ? 'aus der Zweitschrift' : ($leer ? 'leer' : 'kaputt'));
            if ($hat_zweit) {
                $quelle = $p['backup'];
            }
        } else {
            /* Nur EINMAL je Vorgang ablegen und melden - mg_config() wird auf
             * 27 Wegen gerufen, und eine Zeile je Weg waere ein volles
             * Protokoll ohne einen einzigen neuen Messwert (Regeln/05,
             * "einmal wiederherstellen, einmal melden"). */
            $erstmals = !$gemeldet;
            $abgelegt = '';
            if ($erstmals) {
                $gemeldet = true;
                $abgelegt = mg_kaputt_beiseite($p['config']);
            }
            if ($hat_zweit) {
                if (!is_dir(dirname($p['config']))) {
                    @mkdir(dirname($p['config']), 0775, true);
                }
                /* Ueber mg_write_atomic(), nicht copy() + chmod(): copy() legt die
                 * Datei mit den Rechten der umask an (0644/0664), schreibt Merkwort
                 * und Broker-Passwort hinein und setzt 0600 erst danach - und es
                 * kuerzt eine vorhandene Datei zuerst auf null (bis 1.1.17; Befund
                 * C8/I4 des Durchgangs 29.09.2026). mg_write_atomic() setzt die
                 * Rechte vor dem Inhalt und benennt erst den fertigen Stand um. */
                $mg_heil = @file_get_contents($p['backup']);
                if ($mg_heil !== false && mg_write_atomic($p['config'], $mg_heil, 0600)) {
                    mg_config_lage($leer ? 'aus der Zweitschrift' : 'kaputt');
                    if ($erstmals) {
                        mg_log('Die Konfiguration trug kein Merkwort und wurde aus der '
                            . 'Zweitschrift wiederhergestellt: ' . $p['backup']
                            . ($abgelegt !== '' ? ' (der vorherige Inhalt liegt unter '
                                . $abgelegt . ')' : '') . '.');
                    }
                } else {
                    mg_config_lage('kaputt');
                }
            } else {
                mg_config_lage($leer ? 'leer' : 'kaputt ohne Zweitschrift');
                if ($erstmals && $abgelegt !== '') {
                    mg_log('WARNUNG: Die Konfiguration war unbrauchbar und es liegt keine '
                        . 'Zweitschrift mit Merkwort daneben. Der vorherige Inhalt liegt '
                        . 'unter ' . $abgelegt . '.');
                }
            }
        }
    }
    $cfg = mg_json_lesen($quelle);
    $mg_mb = mg_meld_aus_bestand($cfg);     // 1.1.51: signal_kabel -> Block 'meldung' (F1), vor den Vorgaben
    if ($mg_mb !== null) { $cfg['meldung'] = $mg_mb; }
    $cfg += mg_vorgaben();

    /* Altbestand: bis 1.0.8 gab es genau eine VIN in 'vin'. Sie wandert in die
     * Liste, ohne dass jemand etwas anklicken muss - und 'vin' bleibt stehen,
     * damit eine zurueckgerollte Fassung sie noch findet. */
    if (!is_array($cfg['vins'])) {
        $cfg['vins'] = array();
    }
    /* Typfest: nur Zeichenketten und Zahlen gehen durch trim(). Bis 1.1.17
     * stand hier array_map('trim') unmittelbar - eine Sicherung mit
     * "vins": [["x"]] warf unter PHP 8 "TypeError: trim(): Argument #1 must
     * be of type string, array given", und zwar bei JEDEM Aufruf: Oberflaeche,
     * Endpunkt und Takt waren tot (Befund C5/U3 vom 30.09.2026). */
    $cfg['vins'] = array_values(array_filter(array_map('trim',
        array_filter($cfg['vins'], 'is_scalar')), 'strlen'));
    if (!$cfg['vins'] && trim((string) $cfg['vin']) !== '') {
        $cfg['vins'] = array(trim((string) $cfg['vin']));
    }
    if (!is_array($cfg['namen'])) {
        $cfg['namen'] = array();
    }
    if (!is_array($cfg['notify'])) {
        $cfg['notify'] = array();
    }
    if (!is_array($cfg['ansage_haken'])) {      // 1.1.31: eine verbogene Datei schaltet keinen Haken still ab oder um
        $cfg['ansage_haken'] = array();
    }
    $cfg['ansage_haken'] += mg_ansage_haken_vorgabe();
    if (!is_array($cfg['ansage_token_herkunft'])) {
        $cfg['ansage_token_herkunft'] = array();
    }
    if (!is_array($cfg['ankunft_quellen'])) {   // Gruppe 39 (1.1.28)
        $cfg['ankunft_quellen'] = array();
    }
    $cfg['notify'] += array(
        'push' => 1,
        'soc_voll' => 1,      // melden, wenn der Ziel-SoC erreicht ist
        'stecker' => 1,       // melden, wenn der Stecker steckt/gezogen wurde
        'offen' => 1,         // melden, wenn das Auto unverschlossen steht
        'fenster' => 1,       // melden, wenn ein Fenster offen steht
        'fehler' => 1,        // melden, wenn ein Befehl scheiterte
        'kabel_vergessen' => 1,   // 1.1.31: zu Hause, Kabel nicht gesteckt, Akku niedrig
        'push_minutes' => 5,
    );
    return $cfg;
}

/** Rueckt ein Geraet auf eine andere Nummer oder bekommt eine Nummer ein anderes Geraet, zieht das unter der Nummer Gemerkte mit.
 *  $vor, $nach: Nummer => Anschrift, $dateien: Pfade mit %d. */
function mg_merker_umziehen(array $vor, array $nach, array $dateien)
{
    $inhalt = array();
    $weg = array_diff_assoc($vor, $nach);
    $dazu = array_diff_assoc($nach, $vor);
    foreach ($weg + $dazu as $n => $a) {
        foreach ($dateien as $f) {
            if (isset($weg[$n])) { $inhalt[$a][$f] = meld_merker_lesen(sprintf($f, $n)); }
            meld_merker_schreiben(sprintf($f, $n), '');
        }
    }
    foreach ($dazu as $n => $a) {
        foreach (isset($inhalt[$a]) ? $inhalt[$a] : array() as $f => $text) {
            if ($text !== '') { meld_merker_schreiben(sprintf($f, $n), $text, 0600); }
        }
    }
}

function mg_config_save(array $cfg)
{
    $p = mg_paths();
    if (!is_dir(dirname($p['config']))) {
        @mkdir(dirname($p['config']), 0775, true);
    }
    // 'vin' mitfuehren: siehe mg_config().
    $cfg['vin'] = isset($cfg['vins'][0]) ? (string) $cfg['vins'][0] : '';
    $json = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $liste = function ($c) { $l = isset($c['vins']) && is_array($c['vins']) ? array_values($c['vins']) : array(); return $l ? array_combine(range(1, count($l)), $l) : array(); };
    $vorher = $liste(mg_json_lesen($p['config']));
    // 0600, weil das Broker-Passwort darin steht.
    if (!mg_write_atomic($p['config'], $json, 0600)) {
        return false;
    }
    $nachher = $liste($cfg);
    mg_merker_umziehen($vorher, $nachher, array($p['tmp'] . '/vorher%d.json', $p['tmp'] . '/meldung%d.json', $p['datadir'] . '/zustand%d.json',
        $p['datadir'] . '/ansage_still%d.json', $p['datadir'] . '/ansage_offen%d.json', $p['datadir'] . '/kabel%d.json', $p['datadir'] . '/ladung_laufend%d.json'));
    meld_umziehen($vorher, $nachher, mg_ansage_k(), ':');
    foreach ($vorher ? array_diff($nachher, $vorher) : array() as $nr => $u) {     // was am neuen Fahrzeug schon ansteht, wird einmal gemeldet
        mg_merker_schreiben('ansage_still' . $nr . '.json', array('fenster' => 1, 'fehler' => 1));
    }
    /* Die Sicherung wird GEPRUEFT geschrieben.
     *
     * Bis 1.0.8 stand hier ein blankes @copy() und danach return true. Diese
     * Sicherung liegt neben dem Konfigordner und ist damit der einzige Weg,
     * der ein Upgrade uebersteht - ein misslungenes copy() haette dem
     * Anwender beim naechsten Upgrade stillschweigend Passwort und Merkwort
     * eines aelteren Standes zurueckgegeben.
     *
     * Seit 1.1.13 geht sie ausserdem durch mg_zweitschrift_ziehen(): ein
     * Stand OHNE Merkwort ersetzt keine Zweitschrift MIT Merkwort. Das
     * Speichern selbst wird dadurch nicht verhindert - nur der einzige
     * Rueckweg nicht zerstoert; das Protokoll sagt es. */
    if (!mg_zweitschrift_ziehen($json, $cfg)) {
        mg_log('FEHLER: Sicherung ' . $p['backup'] . ' liess sich nicht schreiben.');
        return false;
    }
    // Die Optionsdatei fuer mosquitto traegt dieselben Zugangsdaten.
    mg_broker_optionsdatei(true);
    return true;
}

/** Leere Objekte des Rohtextes ($o, json_decode ohne true) im Feld $a wieder als Objekt fuehren (11.11.2026),
 *  damit json_encode() sie als {} und nicht als [] schreibt - oben wie verschachtelt, auch unter fremden
 *  Schluesseln. Nur fuer mg_config_vervollstaendigen(); das Speichern im Formular bleibt, wie es ist.
 *  Bauart Bewaesserung 0.9.56 (bw_json_leere_objekte()). */
function mg_json_leere_objekte($a, $o)
{
    if (!is_array($a)) { return $a; }
    if (is_object($o)) {
        if (!get_object_vars($o) && $a === array()) { return new stdClass(); }
        foreach ($a as $k => $v) {
            $ks = (string) $k;
            if (is_array($v) && property_exists($o, $ks)) { $a[$k] = mg_json_leere_objekte($v, $o->$ks); }
        }
    } elseif (is_array($o)) {
        foreach ($a as $k => $v) {
            if (is_array($v) && array_key_exists($k, $o)) { $a[$k] = mg_json_leere_objekte($v, $o[$k]); }
        }
    }
    return $a;
}

/**
 * Fehlende Vorgaben EINMAL in die Datei schreiben (seit 1.1.41, Regeln/05).
 *
 * Bis 1.1.40 ergaenzte mg_config() fehlende Schluessel bei jedem Aufruf nur
 * im Speicher; in die Datei kamen sie erst beim naechsten Speichern im
 * Formular. Aufgerufen vom Minutentakt (bin/cron.php) vor dem ersten Lesen
 * der Konfiguration; weil nur bei FEHLENDEN Schluesseln geschrieben wird,
 * bleibt es bei einem Schreibvorgang.
 *
 * Nur, wenn die Datei ein lesbares Objekt mit Merkwort ist
 * (mg_config_hat_inhalt()). Eine fehlende oder beschaedigte Datei ist Sache
 * der Selbstheilung in mg_config() - hier wird nichts angelegt. Im
 * Nur-Lesen-Betrieb und ohne Anlage (Archivmodus) wird nichts geschrieben.
 *
 * Geschrieben werden die Werte AUS DER DATEI, nicht die von mg_config()
 * aufbereiteten (vins, vin, notify, ansage_haken) - plus die fehlenden
 * Vorgaben. Fremde Schluessel bleiben stehen. Geschrieben wird wie in
 * mg_config_save(): mg_write_atomic() mit 0600 und die Zweitschrift ueber
 * mg_zweitschrift_ziehen(); 'vin' wird hier nicht aus 'vins' nachgezogen.
 * Das normale Speichern schreibt jeden Schluessel aus mg_vorgaben() (es
 * speichert mg_config()), also auch dieses.
 *
 * Rueckgabe: Liste der eingetragenen Schluessel (leer = nichts zu tun oder
 * nicht geschrieben).
 */
function mg_config_vervollstaendigen()
{
    if (mg_nur_lesen()) {
        return array();
    }
    $p = mg_paths();
    if ($p['lbhome'] === '') {
        return array();
    }
    clearstatcache(true, $p['config']);
    $datei = mg_inhalt_oder_null($p['config']);
    if (!mg_config_hat_inhalt($datei)) {
        return array();
    }
    // Ein leeres Objekt der Datei ({}) bliebe nach json_decode(..., true) ein leeres Feld und kaeme beim
    // Schreiben als [] zurueck - der Rohwert wird erhalten, bevor ergaenzt wird (11.11.2026).
    $datei = mg_json_leere_objekte($datei, json_decode(trim((string) @file_get_contents($p['config']))));
    $fehlend = array();
    $mg_mb = mg_meld_aus_bestand($datei);     // 1.1.51: wie mg_config() - nicht die Vorgabe 'aus' festschreiben
    if ($mg_mb !== null) { $datei['meldung'] = $mg_mb; $fehlend[] = 'meldung'; }
    foreach (mg_vorgaben() as $k => $w) {
        /* endpunkt_ein bleibt aussen vor (11.11.2026): den Uebergang fuer Bestandsanlagen setzt das
         * Update; ein hier festgeschriebenes "aus" koennte ein spaeteres Update nicht mehr berichtigen. */
        if ($k === 'endpunkt_ein') {
            continue;
        }
        if (!array_key_exists($k, $datei)) {
            $datei[$k] = $w;
            $fehlend[] = $k;
        }
    }
    if (!$fehlend) {
        return array();
    }
    $json = json_encode($datei, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!mg_write_atomic($p['config'], $json, 0600)) {
        mg_log('FEHLER: Konfiguration nicht vervollstaendigt - ' . $p['config'] . ' liess sich nicht schreiben.');
        return array();
    }
    if (!mg_zweitschrift_ziehen($json, $datei)) {
        mg_log('FEHLER: Sicherung ' . $p['backup'] . ' liess sich nicht schreiben.');
    }
    mg_log('Konfiguration vervollstaendigt - ' . count($fehlend)
        . ' fehlende Vorgabe(n) in die Datei geschrieben: ' . implode(', ', $fehlend));
    return $fehlend;
}

/**
 * Was die Zweitschrift traegt und der neue Stand nicht.
 *
 * Leere Rueckgabe heisst: die Zweitschrift darf erneuert werden. Verglichen
 * wird, ob ein SCHLUESSEL fehlt oder leer ist, nicht ob sich ein Wert
 * geaendert hat - ein geleertes Broker-Passwort ist ein gewolltes Loeschen und
 * wird nachgezogen. Ein leeres Aktionstoken gibt es auf keinem Weg der
 * Oberflaeche und gilt deshalb als fehlend.
 *
 * Bauart uebernommen aus Sprachsteuerung 0.11.8 / Intercom 2.2.11.
 */
function mg_zweitschrift_fehlt(array $neu, array $felder)
{
    $p = mg_paths();
    $z = mg_inhalt_oder_null($p['backup']);
    if ($z === null) {
        return array();
    }
    $fehlt = array();
    foreach ($felder as $feld) {
        if (!array_key_exists($feld, $z)) {
            continue;
        }
        if (trim((string) $z[$feld]) === '') {
            continue;
        }
        if (!array_key_exists($feld, $neu) || trim((string) $neu[$feld]) === '') {
            $fehlt[] = $feld;
        }
    }
    return $fehlt;
}

/**
 * Die Zweitschrift erneuern - oder begruendet nicht.
 *
 * Rueckgabe false heisst NUR: das Schreiben ist misslungen. Eine begruendete
 * Verweigerung gibt true zurueck und steht im Protokoll - der gespeicherte
 * Stand ist ja da, es fehlt nur der Rueckweg, und den hat gerade diese
 * Verweigerung erhalten.
 */
function mg_zweitschrift_ziehen($json, array $neu)
{
    $p = mg_paths();
    $fehlt = mg_zweitschrift_fehlt($neu, array('aktionstoken'));
    if ($fehlt) {
        mg_log('WARNUNG: Die Zweitschrift bleibt unveraendert - der gespeicherte Stand '
            . 'traegt nicht, was dort steht (' . implode(', ', $fehlt) . '): ' . $p['backup']);
        return true;
    }
    /* Eine Zweitschrift, die kein lesbares Objekt mehr ist, kann das alte
     * Merkwort woertlich noch tragen (abgeschnitten beim Schreiben). Bevor sie
     * ersetzt wird, kommt sie als .kaputt daneben. */
    if (is_file($p['backup']) && mg_inhalt_oder_null($p['backup']) === null) {
        mg_kaputt_beiseite($p['backup']);
    }
    return mg_write_atomic($p['backup'], $json, 0600);
}

/**
 * Ein neues Merkwort erzeugen.
 *
 * random_bytes ist die kryptografisch geeignete Quelle; faellt sie aus, wird
 * nicht stillschweigend auf rand() ausgewichen - ein vorhersagbares Merkwort
 * waere schlechter als gar keins.
 */
function mg_token_erzeugen()
{
    return bin2hex(random_bytes(12));
}

/**
 * Das Merkwort aus der Zweitschrift holen - auch aus einer abgeschnittenen.
 *
 * DER DRITTE WEG, gemessen an FerienFeiertage 1.2.13 (18.09.2026): eine
 * Heilung nach Inhalt und eine Wache vor der Zweitschrift genuegen NICHT.
 * Sind BEIDE Dateien abgeschnitten, traegt keine von beiden "Inhalt" im Sinne
 * von mg_config_hat_inhalt() - geheilt wird also nicht, ein frisch
 * gewuerfeltes Merkwort ist aber ein voellig gueltiger Wert und kommt durch
 * jede Wache, die nur den zu schreibenden Stand ansieht. Das alte Merkwort
 * steht in der abgeschnittenen Zweitschrift woertlich da und ist das, was in
 * den Adressen des Miniservers steht; es wird deshalb von dort geholt.
 *
 * Gesucht wird die Form, die mg_token_erzeugen() liefert: bin2hex von zwoelf
 * Zufallsbytes, also 24 Stellen aus [0-9a-f]. Die Obergrenze 64 laesst ein
 * laenger gesetztes Merkwort zu, eine ganze Datei aber nicht.
 *
 * Rueckgabe: das Merkwort, oder '' wenn nebenan keines liegt - dann und nur
 * dann darf ein neues entstehen.
 */
function mg_token_aus_zweitschrift()
{
    $p = mg_paths();
    $z = mg_inhalt_oder_null($p['backup']);
    if (mg_config_hat_inhalt($z)) {
        return trim((string) $z['aktionstoken']);
    }
    if (!is_file($p['backup'])) {
        return '';
    }
    $roh = (string) @file_get_contents($p['backup']);
    if (preg_match('/"aktionstoken"\s*:\s*"([0-9a-fA-F]{24,64})"/', $roh, $t)) {
        return $t[1];
    }
    return '';
}

/**
 * Merkmal gegen fremde Absender (Formulartoken).
 *
 * Der angemeldete Bereich ist durch die Anmeldung des LoxBerry geschuetzt -
 * gegen eine fremde Seite schuetzt das nicht: der Browser schickt die
 * hinterlegten Zugangsdaten bei einer Anfrage von aussen mit. Bis 1.0.8
 * konnte ein untergeschobenes Formular im angemeldeten Browser "Auto finden"
 * ausloesen, also Licht und Hupe.
 *
 * Fail closed: ohne hinterlegtes Merkwort gibt es nichts zu vergleichen, und
 * hash_equals('', '') waere wahr.
 */
function mg_formtoken($cfg = null)
{
    if ($cfg === null) {
        $cfg = mg_config();
    }
    $grund = isset($cfg['aktionstoken']) ? (string) $cfg['aktionstoken'] : '';
    if ($grund === '') {
        return '';
    }
    return hash_hmac('sha256', 'formular-v1', $grund);
}

function mg_formtoken_ok($cfg = null)
{
    $soll = mg_formtoken($cfg);
    $ist = isset($_POST['fmt']) && is_string($_POST['fmt']) ? (string) $_POST['fmt'] : '';
    return ($soll !== '' && hash_equals($soll, $ist));
}

/**
 * Die laufende Fassung des Plugins.
 *
 * Erste Wahl ist LBSystem::pluginversion() - sie liest die
 * plugindatabase.json, also das, was LoxBerry TATSAECHLICH installiert hat.
 * Rueckfallebene ist die VERSION-Zeile der plugin.cfg, und die wird
 * ZEILENWEISE gelesen: LoxBerry schreibt '#'-Kommentare, PHP erkennt seit 7.0
 * nur ';', und das Ausrufezeichen in der zweiten Zeile jeder plugin.cfg
 * laesst parse_ini_file fuer die GANZE Datei scheitern.
 */
function mg_pluginversion()
{
    /* 21.11.2026 (Fassung im Titel, Entscheidung des Hausherrn): aus dem gemeinsamen Stueck fassung.php,
     * fuer alle Linien gleich - LBSystem::pluginversion(<ordner>), Plugin-Datenbank ueber den Ordnernamen,
     * plugin.cfg des entpackten Archivs; nichts gefunden: ''. */
    require_once __DIR__ . '/fassung.php';
    return plugin_fassung(__DIR__);
}

/* ---------------- Protokoll ---------------- */

function mg_log($msg)
{
    $p = mg_paths();
    $f = $p['log'];
    if (!is_dir(dirname($f))) {
        @mkdir(dirname($f), 0775, true);
    }
    clearstatcache(true, $f);
    if (is_file($f) && filesize($f) > 512000) {
        $tail = array_slice(file($f, FILE_IGNORE_NEW_LINES) ?: array(), -200);
        mg_write_atomic($f, implode("\n", $tail) . "\n");
    }
    $cfg = mg_config();
    /* Maskiert wird jedes Geheimnis, das das Plugin kennt: seit 1.1.18 auch
     * das iSMART-Kennwort und das Broker-Kennwort des LoxBerry (general.json),
     * das mg_broker_zugang() benutzt, wenn keine eigenen Angaben stehen. */
    $mg_geheim = array($cfg['broker_pass'], $cfg['aktionstoken'], $cfg['saic_pass']);
    foreach (array('alexa_token', 'google_token') as $mg_s) {     // 1.1.31: Sprechtoken
        if (isset($cfg['tts'][$mg_s])) { $mg_geheim[] = $cfg['tts'][$mg_s]; }
    }
    $mg_lb = mg_general_mqtt();
    if ($mg_lb !== null) {
        $mg_geheim[] = $mg_lb['pass'];
    }
    foreach ($mg_geheim as $geheim) {
        if (is_scalar($geheim) && (string) $geheim !== '') {
            $msg = str_replace((string) $geheim, '********', $msg);
        }
    }
    @file_put_contents($f, '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n", FILE_APPEND);
}

function mg_log_if_changed($key, $line)
{
    $p = mg_paths();
    if (!is_dir($p['tmp'])) {
        @mkdir($p['tmp'], 0775, true);
    }
    $f = $p['tmp'] . '/last_' . $key . '.txt';
    $prev = is_file($f) ? (string) file_get_contents($f) : '';
    if ($line !== $prev) {
        mg_log($key . ': ' . $line);
        mg_write_atomic($f, $line);
    }
}

/**
 * Die letzten Zeilen des Protokolls - RUECKWAERTS gelesen.
 *
 * Bis 1.0.8 wurde die ganze Datei mit file() eingelesen und umgedreht. Auf
 * einem LoxBerry mit SD-Karte ist eine halbe Megabyte grosse Datei bei jedem
 * Seitenaufbau kein Schoenheitsfehler.
 */
function mg_log_tail($datei, $anzahl = 300, $block = 8192)
{
    if (!is_file($datei)) {
        return array();
    }
    $fh = @fopen($datei, 'rb');
    if (!$fh) {
        return array();
    }
    fseek($fh, 0, SEEK_END);
    $pos = ftell($fh);
    $rest = '';
    $zeilen = array();
    while ($pos > 0 && count($zeilen) <= $anzahl) {
        $lese = (int) min($block, $pos);
        $pos -= $lese;
        fseek($fh, $pos, SEEK_SET);
        $rest = fread($fh, $lese) . $rest;
        $teile = explode("\n", $rest);
        $rest = array_shift($teile);   // kann eine halbe Zeile sein
        $zeilen = array_merge($teile, $zeilen);
    }
    fclose($fh);
    if ($rest !== '') {
        array_unshift($zeilen, $rest);
    }
    $zeilen = array_values(array_filter($zeilen, 'strlen'));
    return array_slice(array_reverse($zeilen), 0, $anzahl);
}

/* ---------------- MQTT ---------------- */

function mg_has_mosquitto()
{
    static $da = null;
    if ($da === null) {
        $out = array();
        @exec('command -v mosquitto_sub 2>/dev/null', $out);
        $da = !empty($out);
    }
    return $da;
}

/** Die eingerichteten Fahrzeuge als Liste (1-basiert nummeriert). */
function mg_fahrzeuge($cfg = null)
{
    if ($cfg === null) {
        $cfg = mg_config();
    }
    $aus = array();
    foreach ($cfg['vins'] as $i => $vin) {
        $nr = $i + 1;
        $name = isset($cfg['namen'][$i]) ? trim((string) $cfg['namen'][$i]) : '';
        $aus[$nr] = array('nr' => $nr, 'vin' => (string) $vin,
                          'name' => $name !== '' ? $name : ('MG ' . $nr));
    }
    return $aus;
}

function mg_fahrzeug_anzahl($cfg = null)
{
    return count(mg_fahrzeuge($cfg));
}

/** Basis-Topic eines Fahrzeugs, z. B. saic/user@example.org/vehicles/LSJ... */
function mg_base_topic($nr = 1, $cfg = null)
{
    if ($cfg === null) {
        $f = &mg_fest();
        if (is_array($f)) {
            if (!isset($f['cfg'])) {
                $f['cfg'] = mg_config();
            }
            $cfg = $f['cfg'];
        } else {
            $cfg = mg_config();
        }
    }
    $prefix = trim((string) $cfg['prefix']) !== '' ? trim((string) $cfg['prefix']) : 'saic';
    $user = trim((string) $cfg['saic_user']);
    $fz = mg_fahrzeuge($cfg);
    if ($user === '' || !isset($fz[(int) $nr])) {
        return '';
    }
    return $prefix . '/' . $user . '/vehicles/' . $fz[(int) $nr]['vin'];
}

/* ==================================================================
 * Zugangsdaten des Brokers - NICHT ueber die Kommandozeile
 *
 * Bis 1.0.2 stand das Passwort als "-P <passwort>" in der Aufrufzeile.
 * /proc/<pid>/cmdline hat die Rechte 444 - jeder lokale Benutzer liest dort
 * mit, und der minuetliche Cron laesst mosquitto_sub rund 5 % der Zeit
 * laufen. Dazu verwirft escapeshellarg() Bytes, die im eingestellten
 * Zeichensatz kein gueltiges Zeichen ergeben: ein Passwort mit Umlaut haette
 * unter PHP 7.4 mit LC_ALL=C still versagt.
 *
 * mosquitto_sub und mosquitto_pub lesen Vorgabeoptionen aus
 * $XDG_CONFIG_HOME/mosquitto_sub bzw. .../mosquitto_pub, eine Option je
 * Zeile. Auf der Kommandozeile steht dann nur noch der PFAD.
 * ================================================================== */

function mg_broker_optionsordner()
{
    $p = mg_paths();
    return $p['datadir'] . '/mosquitto';
}

/**
 * Eine Zeile fuer die Optionsdatei absichern.
 *
 * Die Datei ist zeilenorientiert - ein Zeilenumbruch im Wert erzeugt eine
 * ZUSAETZLICHE Option. Bis 1.0.8 wurde der Benutzername beschnitten, das
 * Passwort nicht: ein aus der Zwischenablage eingefuegtes Passwort mit
 * angehaengtem \r ergab ein stilles Falschpasswort, und das Plugin meldete
 * danach nur noch "keine Werte vom Broker".
 */
function mg_optionswert($v)
{
    return trim(str_replace(array("\r", "\n", "\t"), '', is_scalar($v) ? (string) $v : ''));
}

/**
 * Der MQTT-Abschnitt der general.json des LoxBerry, feldweise gelesen.
 *
 * Rueckgabe null, wenn es keine Wurzel, keine lesbare Datei oder keinen
 * Abschnitt Mqtt gibt - sonst array(host, port, user, pass). Beide
 * Schreibweisen der Schluessel (Brokeruser/brokeruser), Bauart
 * abfahrt_mqtt_behalten_liste() aus Abfahrts-Assistent 1.6.17. Das Kennwort
 * wird nur zurueckgegeben, nie ausgegeben oder protokolliert.
 */
function mg_general_mqtt()
{
    $p = mg_paths();
    if ($p['lbhome'] === '') {
        return null;
    }
    $f = $p['lbhome'] . '/config/system/general.json';
    if (!is_file($f)) {
        return null;
    }
    $g = json_decode((string) @file_get_contents($f), true);
    if (!is_array($g)) {
        return null;
    }
    $m = null;
    if (isset($g['Mqtt']) && is_array($g['Mqtt'])) {
        $m = $g['Mqtt'];
    } elseif (isset($g['mqtt']) && is_array($g['mqtt'])) {
        $m = $g['mqtt'];
    }
    if ($m === null) {
        return null;
    }
    $hol = function ($gross, $klein) use ($m) {
        $w = isset($m[$gross]) ? $m[$gross] : (isset($m[$klein]) ? $m[$klein] : '');
        return is_scalar($w) ? (string) $w : '';
    };
    $host = mg_optionswert($hol('Brokerhost', 'brokerhost'));
    $port = (int) $hol('Brokerport', 'brokerport');
    return array(
        'host' => $host !== '' ? $host : '127.0.0.1',
        'port' => ($port > 0 && $port < 65536) ? $port : 1883,
        'user' => mg_optionswert($hol('Brokeruser', 'brokeruser')),
        'pass' => mg_optionswert($hol('Brokerpass', 'brokerpass')),
    );
}

/**
 * Mit welchen Daten meldet sich das Plugin beim Broker an?
 *
 * Entscheidung 7 vom 30.09.2026 (Befund C1/M1): ohne eigene Angaben nimmt
 * das Plugin die Broker-Daten des LoxBerry. Am Geraet stand bis 1.1.17 ein
 * leerer broker_user in mg.json, der Broker des LoxBerry verlangt eine
 * Anmeldung, und mosquitto_sub endete mit rc 5 "not authorised" - es kam nie
 * ein Wert an, obwohl der LoxBerry die Zugangsdaten die ganze Zeit kannte.
 *
 * "Eigene Angaben" heisst: broker_user ist gesetzt (der Haken im Reiter MQTT
 * setzt oder leert ihn). Dann gelten Host, Port, Benutzer und Kennwort aus
 * mg.json; sonst alle vier aus general.json -> Mqtt.
 *
 * Rueckgabe array(host, port, user, pass, quelle) mit quelle
 * 'eigen' | 'loxberry' | 'keine' (general.json ohne Mqtt: Host und Port aus
 * mg.json, ohne Anmeldung). Speist die Optionsdatei von mosquitto_sub/_pub,
 * die Aufrufzeile, die Rueckfrage beim Broker und den Gateway-Container.
 */
/** Zeigt die Adresse auf diesen LoxBerry? Leer zaehlt als lokal. */
function mg_broker_host_lokal($host)
{
    $h = strtolower(trim((string) $host));
    return in_array($h, array('', '127.0.0.1', 'localhost', '::1', '[::1]'), true);
}

function mg_broker_zugang($cfg = null)
{
    if ($cfg === null) {
        $cfg = mg_config();
    }
    $u = mg_optionswert($cfg['broker_user']);
    $host = mg_optionswert($cfg['broker_host']);
    $port = is_numeric($cfg['broker_port']) ? (int) $cfg['broker_port'] : 1883;
    /* Eigene Angaben gelten, wenn ein Benutzer eingetragen ist ODER die
     * Adresse auf einen anderen Rechner zeigt (Nacharbeit 30.09., N2): so
     * bleibt ein anonymer Broker anderswo einstellbar, ohne neuen Schluessel.
     * Nur ohne beides greift der Rueckfall auf general.json. */
    $fremd = !mg_broker_host_lokal($host);
    if ($host === '') { $host = '127.0.0.1'; }
    if ($port <= 0 || $port > 65535) { $port = 1883; }
    if ($u !== '' || $fremd) {
        return array('host' => $host, 'port' => $port, 'user' => $u,
                     'pass' => mg_optionswert($cfg['broker_pass']), 'quelle' => 'eigen');
    }
    $g = mg_general_mqtt();
    if ($g === null) {
        return array('host' => $host, 'port' => $port, 'user' => '', 'pass' => '',
                     'quelle' => 'keine');
    }
    $g['quelle'] = 'loxberry';
    return $g;
}

/**
 * Die Optionsdateien schreiben. $erzwingen = true schreibt immer neu,
 * sonst nur, wenn sie fehlen oder aelter als die Konfiguration sind.
 */
function mg_broker_optionsdatei($erzwingen = false)
{
    $p = mg_paths();
    $ordner = mg_broker_optionsordner();
    if (!is_dir($ordner) && !@mkdir($ordner, 0700, true) && !is_dir($ordner)) {
        mg_log('FEHLER: Ordner fuer die Broker-Zugangsdaten nicht anlegbar: ' . $ordner);
        return '';
    }
    @chmod($ordner, 0700);

    $zugang = mg_broker_zugang();
    $zeilen = '';
    $u = $zugang['user'];
    $pw = $zugang['pass'];
    if ($u !== '') {
        $zeilen .= '-u ' . $u . "\n";
    }
    if ($pw !== '') {
        $zeilen .= '-P ' . $pw . "\n";
    }

    /* Neu geschrieben wird auch, wenn die general.json juenger ist: die
     * Zugangsdaten koennen seit 1.1.18 aus ihr stammen, und nach einem neuen
     * Broker-Kennwort im LoxBerry bliebe sonst das alte in der Optionsdatei
     * stehen (Befund C1/M1, :957-958 in 1.1.17 verglich nur mit mg.json). */
    $gen = $p['lbhome'] !== '' ? $p['lbhome'] . '/config/system/general.json' : '';
    clearstatcache();
    foreach (array('mosquitto_sub', 'mosquitto_pub') as $name) {
        $datei = $ordner . '/' . $name;
        if (!$erzwingen && is_file($datei) && is_file($p['config'])
            && filemtime($datei) >= filemtime($p['config'])
            && ($gen === '' || !is_file($gen) || filemtime($datei) >= filemtime($gen))) {
            continue;
        }
        // Auch wenn nichts drinsteht, wird die Datei geschrieben (leer) -
        // sonst bliebe eine alte mit den vorherigen Zugangsdaten liegen.
        //
        // Der Rueckgabewert wurde frueher verworfen. Schlaegt das
        // Schreiben fehl, bleibt genau die alte Datei mit den
        // VORHERIGEN Zugangsdaten liegen - der Fall, den der Absatz
        // darueber verhindern soll. Das gehoert ins Protokoll.
        if (!mg_write_atomic($datei, $zeilen, 0600)) {
            mg_log('Zugangsdatei nicht schreibbar: ' . $datei
                   . ' - es gilt weiter der vorherige Stand');
        }
    }
    return $ordner;
}

/**
 * Ein Argument fuer die Schale anfuehren, Byte fuer Byte. Fuer alles, was einen Text traegt: Thema und Wert von mosquitto_pub und mosquitto_sub.
 *
 * escapeshellarg() verwirft unter PHP 7.4 jedes Byte, das im eingestellten LC_CTYPE kein gueltiges Zeichen ist. Apache startet mit LANG=C
 * (/etc/apache2/envvars), eine Befehlsbruecke nach einer Installation laeuft ohne LANG: aus "22:00–06:00" wurde "22:0006:00", aus "Prüfwagen"
 * "Prfwagen", ohne Fehler (am Geraet gemessen 01.11.2026; ab PHP 8.1 stellt PHP beim Start selbst C.UTF-8 ein). setlocale() waere nur ein
 * halber Schutz: Es fehlt, wo keine UTF-8-Locale erzeugt ist, und es aendert nebenbei basename() und die Zeichentabellen von PCRE. Einfache
 * Anfuehrungszeichen sind fuer sh und dash byte-erhaltend; ein Nullbyte kann kein Argument tragen und entfaellt. Nur fuer POSIX-Schalen,
 * das Plugin laeuft auf keiner anderen.
 */
function mg_shell_arg($s)
{
    return "'" . str_replace("'", "'\\''", str_replace("\0", '', (string) $s)) . "'";
}

/** Der Teil der Aufrufzeile, der oeffentlich sein darf: Rechner und Port. */
function mg_broker_args()
{
    $z = mg_broker_zugang();
    return ' -h ' . escapeshellarg((string) $z['host'])
         . ' -p ' . (int) $z['port'];
}

/** Vorspann fuer den Aufruf: setzt XDG_CONFIG_HOME auf den Optionsordner. */
function mg_broker_umgebung()
{
    $ordner = mg_broker_optionsdatei();
    return $ordner !== '' ? 'XDG_CONFIG_HOME=' . escapeshellarg($ordner) . ' ' : '';
}

/**
 * Auf eine Liste von Themen horchen und die empfangenen Werte zurueckgeben.
 * Gemeinsame Grundlage von mg_snapshot() und mg_horcher_lesen().
 */
function mg_sub($themen, $sekunden)
{
    if (!mg_has_mosquitto() || !$themen) {
        return array(array(), 1, 'mosquitto-clients fehlt');
    }
    $t = '';
    foreach ((array) $themen as $thema) {
        $t .= ' -t ' . mg_shell_arg((string) $thema);
    }
    /* Die Fehlerausgabe geht in eine EIGENE Datei (Befund C2/M2). Bis 1.1.17
     * stand hier "2>&1", und jede Zeile mit einem Leerzeichen galt als
     * "Thema Wert": aus "Connection error: Connection Refused: not
     * authorised." wurde das Thema "Connection", das danach wegfiel - uebrig
     * blieb die nackte Zahl "rc=5". Eine Fehlerzeile ist nie ein Thema. */
    $p = mg_paths();
    if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
    $errdatei = $p['tmp'] . '/sub_fehler.' . getmypid() . '.' . mt_rand(1000, 9999) . '.txt';
    $cmd = mg_broker_umgebung() . 'mosquitto_sub' . mg_broker_args() . $t
         . ' -v -W ' . max(1, min(15, (int) $sekunden)) . ' 2>' . escapeshellarg($errdatei);
    $out = array();
    $rc = 0;
    @exec($cmd, $out, $rc);
    $fehler = array();
    if (is_file($errdatei)) {
        foreach (preg_split('/\r?\n/', (string) @file_get_contents($errdatei)) as $fz) {
            if (trim($fz) !== '') { $fehler[] = trim($fz); }
        }
        @unlink($errdatei);
    }
    /* Gruppe 39 (1.1.28, V3/T2-3): mosquitto_sub -v gibt eine mehrzeilige
     * Nutzlast (das Gateway schreibt chargingSchedule und command/error mit
     * indent=2) als mehrere Zeilen aus. Bis 1.1.27 galt jede Zeile mit einem
     * Leerzeichen als "Thema Wert": aus dem Ladeplan wurde "{", und die
     * Folgezeilen landeten unter dem Thema '' oder "startTime":. Die Zerlegung
     * steht jetzt in der reinen Funktion mg_sub_zerlegen(). */
    list($werte) = mg_sub_zerlegen($out, (array) $themen);
    return array($werte, (int) $rc, implode(' ', array_slice($fehler, 0, 3)));
}

/**
 * Passt ein Thema auf einen MQTT-Filter? '+' steht fuer genau eine Ebene, '#'
 * am Ende fuer den ganzen Rest (auch fuer keine weitere Ebene). Rein.
 */
function mg_thema_passt($filter, $thema)
{
    $f = explode('/', (string) $filter);
    $t = explode('/', (string) $thema);
    foreach ($f as $i => $x) {
        if ($x === '#') {
            return $i === count($f) - 1;
        }
        if (!isset($t[$i]) || ($x !== '+' && $x !== $t[$i])) {
            return false;
        }
    }
    return count($f) === count($t);
}

/**
 * Die Ausgabe von "mosquitto_sub -v" in Thema => Nutzlast zerlegen (Gruppe 39,
 * 1.1.28, V3). Eine Zeile beginnt eine neue Nachricht genau dann, wenn ihr
 * Anfang bis zum ersten Leerzeichen ein Thema ist, das auf einen der
 * abonnierten Filter passt; jede andere Zeile ist Fortsetzung der vorigen
 * Nutzlast und wird mit "\n" angehaengt. Fortsetzungen vor der ersten
 * Nachricht werden verworfen und gezaehlt. Werte werden nicht beschnitten - nur
 * das Zeilenende (\r) faellt weg. Eine Zeile ohne Leerzeichen, die ein Thema
 * ist, traegt eine leere Nutzlast und wird uebergangen (wie bis 1.1.27).
 * Rein: kein Dateizugriff, keine Schale. Rueckgabe array(werte, verworfen).
 */
function mg_sub_zerlegen(array $zeilen, array $themen)
{
    $werte = array();
    $verworfen = 0;
    $aktuell = null;
    foreach ($zeilen as $zeile) {
        $zeile = rtrim((string) $zeile, "\r");
        $pos = strpos($zeile, ' ');
        $kopf = ($pos === false) ? $zeile : substr($zeile, 0, $pos);
        $neu = false;
        if ($kopf !== '' && strpbrk($kopf, "\t\"{}[]") === false) {
            foreach ($themen as $filter) {
                if (mg_thema_passt($filter, $kopf)) {
                    $neu = true;
                    break;
                }
            }
        }
        if ($neu) {
            if ($pos === false) {
                $aktuell = null;   // ein Thema ohne Nutzlast traegt nichts
                continue;
            }
            $aktuell = $kopf;
            $werte[$aktuell] = (string) substr($zeile, $pos + 1);
            continue;
        }
        if ($aktuell === null) {
            $verworfen++;
            continue;
        }
        $werte[$aktuell] .= "\n" . $zeile;
    }
    return array($werte, $verworfen);
}

/**
 * Lade- oder Heizplan lesbar machen (Gruppe 39, 1.1.28, V3). Das Gateway
 * veroeffentlicht drivetrain/chargingSchedule als JSON {startTime, endTime,
 * mode} (chrg_mgmt_data.py:201-207) und drivetrain/batteryHeatingSchedule als
 * {mode, startTime} (vehicle.py:747-750), mit indent=2 ueber mehrere Zeilen.
 *   chargingSchedule        -> "22:00–06:00, UNTIL_CONFIGURED_TIME"
 *   batteryHeatingSchedule  -> "05:30, on"
 *   kein JSON (kein "{" vorn) -> der Text wie bisher; kaputtes JSON -> "-".
 * Rein.
 */
function mg_json_plan_text($roh)
{
    $roh = trim((string) $roh);
    if ($roh === '' || $roh[0] !== '{') {
        return $roh;
    }
    $d = json_decode($roh, true);
    if (!is_array($d)) {
        return '-';
    }
    $hol = function ($k) use ($d) {
        return (isset($d[$k]) && is_scalar($d[$k])) ? trim((string) $d[$k]) : '';
    };
    $von = $hol('startTime');
    $bis = $hol('endTime');
    $modus = $hol('mode');
    $teile = array();
    if ($von !== '' && $bis !== '') {
        $teile[] = substr($von, 0, 5) . "\u{2013}" . substr($bis, 0, 5);
    } elseif ($von !== '') {
        $teile[] = substr($von, 0, 5);
    }
    if ($modus !== '') {
        $teile[] = $modus;
    }
    return $teile ? implode(', ', $teile) : '-';
}

/**
 * Den Fehlertext des Gateways lesbar machen (Gruppe 39, 1.1.28, V3):
 * command/error traegt JSON {event_type, command, detail}
 * (vehicle_command.py:85-92) - daraus wird detail. Sonst der Rohtext, auf eine
 * Zeile gebracht und auf 200 Zeichen gekuerzt; leer bleibt leer. Rein.
 */
function mg_json_fehler_text($roh)
{
    $roh = trim((string) $roh);
    if ($roh === '') {
        return '';
    }
    if ($roh[0] === '{') {
        $d = json_decode($roh, true);
        if (is_array($d) && isset($d['detail']) && is_scalar($d['detail']) && trim((string) $d['detail']) !== '') {
            return mg_kuerzen(trim(preg_replace('/\s+/', ' ', (string) $d['detail'])), 200);
        }
    }
    return mg_kuerzen(trim(preg_replace('/\s+/', ' ', $roh)), 200);
}

/**
 * Der Rueckgabewert von mosquitto_sub als ganzer Satz - EIN Satzvorrat fuer
 * die Meldung nach "Werte jetzt einlesen", die Zeile im Reiter Test und die
 * Ampel im Reiter "Gateway einrichten" (Befund C2/M2).
 *
 * Belegt am echten Programm ist nur rc 5 (am Geraet 30.09.2026, "not
 * authorised"). 4, 14 und 27 folgen mosquitto.h bzw. dem CONNACK-Code und
 * sind am Geraet noch nachzumessen (BAUBERICHT, Anmerkungen).
 *   5, 4  der Broker weist die Anmeldung ab
 *   14    der Broker ist nicht erreichbar
 *   27    Zeitablauf - angemeldet, aber unter <prefix>/ liegt nichts
 *   sonst die Nummer und die Fehlerzeile des Programms
 */
function mg_sub_klartext($rc, $fehlertext = '', $cfg = null)
{
    if ($cfg === null) {
        $cfg = mg_config();
    }
    $z = mg_broker_zugang($cfg);
    $prefix = trim((string) $cfg['prefix']) !== '' ? trim((string) $cfg['prefix']) : 'saic';
    $rc = (int) $rc;
    if ($rc === 5 || $rc === 4) {
        $woher = ($z['quelle'] === 'eigen') ? mg_t('RC.QUELLE_EIGEN')
            : (($z['quelle'] === 'loxberry') ? sprintf(mg_t('RC.QUELLE_LOXBERRY'), $z['user'])
                                              : mg_t('RC.QUELLE_KEINE'));
        return sprintf(mg_t('RC.ABGEWIESEN'), $rc, $woher);
    }
    if ($rc === 14) {
        return sprintf(mg_t('RC.NICHT_ERREICHBAR'), $z['host'], (int) $z['port']);
    }
    if ($rc === 27) {
        return sprintf(mg_t('RC.LEER'), $prefix);
    }
    return sprintf(mg_t('RC.ANDERS'), $rc) . ($fehlertext !== '' ? ' ' . $fehlertext : '');
}

/** Die Lage des letzten Einlesens (fuer Reiter Test und Ampel, ohne Netz). */
function mg_lesen_lage_datei()
{
    return mg_paths()['tmp'] . '/lesen_lage.json';
}

function mg_lesen_lage()
{
    $d = mg_json_lesen(mg_lesen_lage_datei());
    return array(
        'zeit' => isset($d['zeit']) ? (int) $d['zeit'] : 0,
        'rc' => isset($d['rc']) ? (int) $d['rc'] : -1,
        'ok' => !empty($d['ok']) ? 1 : 0,
        'text' => isset($d['text']) ? (string) $d['text'] : '',
    );
}

/**
 * Alle behaltenen (retained) Werte unterhalb des Prefix einlesen und als
 * Momentaufnahme ablegen.
 *
 * PLAUSIBILITAET (neu in 1.1.0): Bis 1.0.8 genuegte EIN empfangenes Thema,
 * damit die Momentaufnahme als gelungen galt und die alte vollstaendig
 * ersetzte. Gemessen mit vier Themen lieferte die Loxone-Zeile danach
 * OK=1 - also "Fahrzeugdaten gueltig" - waehrend fast alles Platzhalter war.
 * Bricht die Themenzahl gegenueber dem letzten Stand um mehr als die Haelfte
 * ein, bleibt die alte Momentaufnahme stehen; ein uebersprungener Lauf ist
 * kein Fehler, ein halber Datensatz ist einer.
 */
function mg_snapshot($sekunden = 3)
{
    $cfg = mg_config();
    if (!mg_has_mosquitto()) {
        mg_log_if_changed('mosquitto', 'FEHLER: mosquitto_sub fehlt - Paket mosquitto-clients nachinstallieren.');
        return array(0, 'mosquitto-clients fehlt');
    }
    $prefix = trim((string) $cfg['prefix']) !== '' ? trim((string) $cfg['prefix']) : 'saic';
    // Der letzte Wille des Gateways liegt AUSSERHALB des Benutzerpfads, aber
    // unterhalb desselben Prefix - "saic/#" deckt ihn mit ab.
    list($alle, $rc, $fehler) = mg_sub(array($prefix . '/#'), $sekunden);
    $werte = array();
    foreach ($alle as $topic => $wert) {
        if (strpos($topic, $prefix . '/') === 0) {
            $werte[$topic] = $wert;
        }
    }
    $p = mg_paths();
    if (!$werte) {
        $text = mg_sub_klartext($rc, $fehler, $cfg);
        mg_lesen_lage_merken($rc, 0, $text);
        return array(0, $text);
    }
    $alt = mg_raw();
    /* Die Verwerfung ist BEGRENZT (Befund C4/M7). Bis 1.1.17 blieb ein
     * dauerhaft kleinerer Stand fuer immer verworfen - ein entferntes zweites
     * Fahrzeug oder ein neu aufgesetztes Gateway, und das Plugin las bis zum
     * naechsten Update nie wieder ein. Jetzt gilt: dreimal hintereinander
     * derselbe kleinere Stand, dann ist er der neue. Gezaehlt wird im
     * Zwischenspeicher; ein vollstaendiger Stand setzt die Zaehlung zurueck. */
    $vf = $p['tmp'] . '/verwurf.json';
    if ((int) $alt['anzahl'] > 4 && count($werte) * 2 < (int) $alt['anzahl']) {
        $v = mg_json_lesen($vf);
        $folge = (isset($v['anzahl'], $v['folge']) && (int) $v['anzahl'] === count($werte))
            ? (int) $v['folge'] + 1 : 1;
        if ($folge < 3) {
            if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
            mg_write_json($vf, array('anzahl' => count($werte), 'folge' => $folge));
            mg_log_if_changed('verwurf', 'Momentaufnahme verworfen: nur ' . count($werte)
                . ' von zuletzt ' . (int) $alt['anzahl'] . ' Themen - alter Stand bleibt stehen;'
                . ' bleibt es dreimal hintereinander bei dieser Zahl, gilt der neue Stand.');
            $text = 'unvollstaendig (' . count($werte) . ' von ' . (int) $alt['anzahl'] . ')';
            mg_lesen_lage_merken($rc, 0, $text);
            return array(0, $text);
        }
        mg_log('Momentaufnahme: dreimal hintereinander nur ' . count($werte) . ' von zuletzt '
            . (int) $alt['anzahl'] . ' Themen - der neue Stand gilt ab jetzt.');
    }
    foreach (array($vf, $p['tmp'] . '/last_verwurf.txt') as $mg_weg) {
        // die Zaehlung und die Meldebremse zuruecksetzen
        if (is_file($mg_weg)) { @unlink($mg_weg); }
    }
    if (!is_dir($p['datadir'])) {
        @mkdir($p['datadir'], 0775, true);
    }
    mg_write_json($p['datadir'] . '/werte.json', array(
        'zeit' => date('c'), 'anzahl' => count($werte), 'werte' => $werte,
    ));
    mg_lesen_lage_merken($rc, 1, count($werte) . ' Themen');
    return array(1, count($werte) . ' Themen');
}

function mg_lesen_lage_merken($rc, $ok, $text)
{
    $p = mg_paths();
    if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
    mg_write_json(mg_lesen_lage_datei(), array('zeit' => time(), 'rc' => (int) $rc,
        'ok' => (int) $ok, 'text' => (string) $text));
}

/** Fester Stand fuer die Dauer eines Aufbaus (null = aus): dann lesen mg_raw() und mg_base_topic() einmal statt je Wert. */
function &mg_fest()
{
    static $f = null;
    return $f;
}

/** Rohwerte der letzten Momentaufnahme. */
function mg_raw()
{
    $f = &mg_fest();
    if (is_array($f)) {
        if (!isset($f['roh'])) {
            $f['roh'] = mg_raw_lesen();
        }
        return $f['roh'];
    }
    return mg_raw_lesen();
}

function mg_raw_lesen()
{
    $p = mg_paths();
    $d = mg_json_lesen($p['datadir'] . '/werte.json');
    // Nicht nur "ist ein Feld", sondern "hat die erwartete Form".
    if (!isset($d['werte']) || !is_array($d['werte'])) {
        return array('zeit' => '', 'anzahl' => 0, 'werte' => array());
    }
    $d += array('zeit' => '', 'anzahl' => count($d['werte']));
    return $d;
}

/**
 * Einen Wert eines Fahrzeugs holen.
 *
 * Ab 1.1.0 wird NUR noch unter dem Basispfad des angefragten Fahrzeugs
 * gesucht. Der Ersatzweg von 1.0.8 - "irgendein Thema, das so endet" - war
 * bei einem Fahrzeug bequem und bei zweien falsch: er griff willkuerlich
 * eines heraus.
 */
function mg_pick($suffix, $default = null, $nr = 1)
{
    $roh = mg_raw();
    $base = mg_base_topic($nr);
    if ($base === '') {
        return $default;
    }
    foreach ((array) $suffix as $s) {
        if (isset($roh['werte'][$base . '/' . $s])) {
            $v = $roh['werte'][$base . '/' . $s];
            if (trim((string) $v) !== '') {
                return $v;
            }
        }
    }
    return $default;
}

/** Ein Thema ausserhalb des Fahrzeugpfads, z. B. saic/_internal/lwt. */
function mg_pick_abs($topic, $default = null)
{
    $roh = mg_raw();
    return isset($roh['werte'][$topic]) ? $roh['werte'][$topic] : $default;
}

function mg_num($suffix, $default = -1, $nr = 1)
{
    $v = mg_pick($suffix, null, $nr);
    if ($v === null || $v === '') {
        return $default;
    }
    $v = str_replace(',', '.', (string) $v);
    return is_numeric($v) ? (float) $v : $default;
}

function mg_bool($suffix, $default = -1, $nr = 1)
{
    return mg_bool_wert(mg_pick($suffix, null, $nr), $default);
}

function mg_bool_wert($v, $default = -1)
{
    if ($v === null || $v === '') {
        return $default;
    }
    $v = strtolower(trim((string) $v));
    if (in_array($v, array('true', '1', 'on', 'yes', 'locked', 'charging', 'online', 'open'), true)) {
        return 1;
    }
    if (in_array($v, array('false', '0', 'off', 'no', 'unlocked', 'offline', 'closed'), true)) {
        return 0;
    }
    return is_numeric($v) ? ((float) $v > 0 ? 1 : 0) : $default;
}

function mg_txt($suffix, $default = '', $nr = 1)
{
    $v = mg_pick($suffix, null, $nr);
    return $v === null ? $default : (string) $v;
}

/**
 * Wie viele der uebergebenen Themen stehen auf "offen"?
 * Rueckgabe: array(anzahl, namen) - anzahl -1, wenn KEINES bekannt ist.
 */
function mg_zaehle_offen($paare, $nr)
{
    $anzahl = 0;
    $bekannt = 0;
    $namen = array();
    foreach ($paare as $suffix => $name) {
        $b = mg_bool($suffix, -1, $nr);
        if ($b === -1) {
            continue;
        }
        $bekannt++;
        if ($b === 1) {
            $anzahl++;
            $namen[] = $name;
        }
    }
    return $bekannt === 0 ? array(-1, array()) : array($anzahl, $namen);
}

/** Entfernung zweier Punkte in Metern (Haversine, PHP-Bordmittel). */
function mg_entfernung($b1, $l1, $b2, $l2)
{
    $r = 6371000.0;
    $p1 = deg2rad((float) $b1);
    $p2 = deg2rad((float) $b2);
    $db = deg2rad((float) $b2 - (float) $b1);
    $dl = deg2rad((float) $l2 - (float) $l1);
    $a = sin($db / 2) * sin($db / 2) + cos($p1) * cos($p2) * sin($dl / 2) * sin($dl / 2);
    return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
}

/* ==================================================================
 * Die Feldliste - EINE Quelle fuer alles
 *
 * Aus ihr entstehen: die Loxone-Zeilen, die Vorlage fuer Loxone Config, die
 * Tabelle der Befehlserkennungen im Reiter "Einbindung in Loxone", die
 * Themenliste der eigenen MQTT-Veroeffentlichung und die Kacheln im Reiter
 * Test. Bis 1.0.8 standen die Suchtexte an 39 Stellen woertlich im Bestand.
 *
 * 'min' traegt den UNBEKANNT-Wert, wenn es einen gibt. Ein Feld, das -1 als
 * "nicht bekannt" sendet, braucht MinVal="-1" - sonst zeigt Loxone eine 0,
 * und 0 heisst bei "verschlossen" das Gegenteil von "unbekannt".
 *
 * EIN NEUES FELD GEHOERT ANS ENDE. Die Reihenfolge dieser Liste ist die
 * Reihenfolge in der Statuszeile; eine Einfuegung in der Mitte verschiebt
 * jede beim Anwender eingetragene Befehlserkennung.
 * ================================================================== */

function mg_felder()
{
    static $f = null;
    if ($f !== null) {
        return $f;
    }
    // analog, min, max, Einheit, Zeilen, MQTT-Name
    $roh = array(
        // ---- Bestand bis 1.0.8, Reihenfolge unveraendert ----
        'OK'           => array(0, 0, 1,       '',     'mg,laden,ort,technik', 'ok'),
        'SOC'          => array(1, -1, 100,    '%',    'mg,laden', 'soc'),
        'SOCKWH'       => array(1, -1, 200,    'kWh',  'mg,laden', 'energie'),
        'ZIEL'         => array(1, -1, 100,    '%',    'mg,laden', 'ziel'),
        'REICHWEITE'   => array(1, -1, 1000,   'km',   'mg', 'reichweite'),
        'LAEDT'        => array(0, -1, 1,      '',     'mg,laden', 'laedt'),
        'STECKER'      => array(0, -1, 1,      '',     'mg,laden', 'stecker'),
        'LEISTUNG'     => array(1, -100, 350,  'kW',   'mg,laden', 'leistung'),
        'RESTZEIT'     => array(1, -1, 3000,   'min',  'mg,laden', 'restzeit'),
        'KM'           => array(1, -1, 1000000, 'km',  'mg,ort', 'kilometerstand'),
        'BATT12V'      => array(1, -1, 20,     'V',    'mg,technik', 'batterie12v'),
        'ZU'           => array(0, -1, 1,      '',     'mg', 'verschlossen'),
        'KOFFER'       => array(0, -1, 1,      '',     'mg', 'kofferraum'),
        'INNEN'        => array(1, -99, 80,    '°C',   'mg', 'innentemperatur'),
        'AUSSEN'       => array(1, -99, 80,    '°C',   'mg', 'aussentemperatur'),
        'VOLL'         => array(0, -1, 1,      '',     'mg,laden', 'voll'),
        'ALTER'        => array(1, -1, 100000, 'min',  'mg,technik', 'alter'),
        'THEMEN'       => array(1, 0, 1000,    '',     'mg,technik', 'themen'),
        'PUSH'         => array(0, 0, 1,       '',     'mg', 'push'),
        'PUSHAKTIV'    => array(0, 0, 1,       '',     'mg', 'push_aktiv'),
        'PTEST'        => array(0, 0, 1,       '',     'mg', 'push_test'),

        // ---- Neu in 1.1.0: Erreichbarkeit ----
        'ERREICHBAR'   => array(0, -1, 1,      '',     'mg,technik', 'erreichbar'),
        'GATEWAY'      => array(0, -1, 1,      '',     'mg,technik', 'gateway'),
        'FZALTER'      => array(1, -1, 100000, 'min',  'mg,technik', 'fahrzeugalter'),
        'FEHLER'       => array(0, -1, 1,      '',     'mg,technik', 'fehler'),

        // ---- Neu: Fahrt und Ort ----
        'LAEUFT'       => array(0, -1, 1,      '',     'mg,ort', 'laeuft'),
        'TEMPO'        => array(1, -1, 250,    'km/h', 'mg,ort', 'tempo'),
        'ZUHAUSE'      => array(0, -1, 1,      '',     'mg,ort', 'zuhause'),
        'ENTFERNUNG'   => array(1, -1, 20000,  'km',   'mg,ort', 'entfernung'),
        'KMTAG'        => array(1, -1, 3000,   'km',   'mg,ort', 'km_tag'),
        'KMLADUNG'     => array(1, -1, 3000,   'km',   'mg,ort', 'km_seit_ladung'),

        // ---- Neu: Oeffnungen ----
        'TUEROFFEN'    => array(1, -1, 5,      '',     'mg', 'tueren_offen'),
        'FENSTEROFFEN' => array(1, -1, 5,      '',     'mg', 'fenster_offen'),

        // ---- Neu: Reifendruck ----
        'RDVL'         => array(1, -1, 6,      'bar',  'mg,technik', 'reifen_vl'),
        'RDVR'         => array(1, -1, 6,      'bar',  'mg,technik', 'reifen_vr'),
        'RDHL'         => array(1, -1, 6,      'bar',  'mg,technik', 'reifen_hl'),
        'RDHR'         => array(1, -1, 6,      'bar',  'mg,technik', 'reifen_hr'),

        // ---- Neu: Ladetechnik ----
        'ACLEISTUNG'   => array(1, -1, 25000,  'W',    'mg,laden', 'ac_leistung'),
        'ACSTROM'      => array(1, -1, 64,     'A',    'mg,laden', 'ac_strom'),
        'ACSPANNUNG'   => array(1, -1, 500,    'V',    'mg,laden', 'ac_spannung'),
        'LADEART'      => array(1, -1, 99,     '',     'mg,laden', 'ladeart'),
        'KABELVERR'    => array(0, -1, 1,      '',     'mg,laden', 'kabel_verriegelt'),
        'STROMGRENZE'  => array(1, -1, 64,     'A',    'mg,laden', 'stromgrenze'),
        'KAPAZITAET'   => array(1, -1, 200,    'kWh',  'mg,laden,technik', 'kapazitaet'),
        'VERBRTAG'     => array(1, -1, 200,    'kWh',  'mg,laden', 'verbrauch_tag'),
        'VERBRLADUNG'  => array(1, -1, 200,    'kWh',  'mg,laden', 'verbrauch_seit_ladung'),
        'FERTIGUM'     => array(1, -1, 2000000000, 's', 'mg,laden', 'fertig_um'),
        'BATTHEIZ'     => array(0, -1, 1,      '',     'mg,laden', 'batterieheizung'),

        // ---- Neu: Klima ----
        'KLIMA'        => array(0, -1, 1,      '',     'mg', 'klima'),
        'KLIMASOLL'    => array(1, -1, 40,     '°C',   'mg', 'klima_soll'),
        'HECKSCHEIBE'  => array(0, -1, 1,      '',     'mg', 'heckscheibe'),
        'FRONTSCHEIBE' => array(0, -1, 1,      '',     'mg', 'frontscheibe'),
        'SITZHL'       => array(1, -1, 3,      '',     'mg', 'sitzheizung_l'),
        'SITZHR'       => array(1, -1, 3,      '',     'mg', 'sitzheizung_r'),

        // Ein neues Feld gehoert ANS ENDE - eine Einfuegung in der Mitte
        // verschiebt jede beim Anwender eingetragene Befehlserkennung.
        'STECKERFZ'    => array(0, -1, 1,      '',     'mg,laden', 'stecker_fahrzeug'),
        'STECKERSAEULE' => array(0, -1, 1,     '',     'mg,laden', 'stecker_saeule'),
        /* Welle Bild 19 (1.1.26, E4): das Lebenszeichen der HTTP-Zeile, in
         * allen vier Zeilen hinten. MQTT-Name leer: kein eigenes Thema je
         * Fahrzeug (das Lebenszeichen des Dienstes ist status/zaehler). */
        'ZAEHLER'      => array(1, -1, 999,    '',     'mg,laden,ort,technik', ''),
        /* Gruppe 39 (1.1.28): hinten angehaengt (Regeln/07 :476 - keiner der
         * Namen steckt in einem anderen: ";LKWH=", ";LKOSTEN=", ";LPREIS=",
         * ";VORKLIMA=" - ";KLIMA=" trifft ";VORKLIMA=" wegen des Semikolons
         * nicht). Die letzte Ladung zu Hause (3.1, Endpreis ohne Grundpreis)
         * und der Stand der Vorklimatisierung (3.2: 0 nichts faellig, 1
         * gesendet, 2 uebersprungen (mild), 3 wartet auf Wiederholung, 4 wartet
         * auf Anwesenheit, -1 gescheitert). */
        'LKOSTEN'      => array(1, -1, 1000,   'EUR',  'laden', 'ladung_kosten'),
        'LKWH'         => array(1, -1, 200,    'kWh',  'laden', 'ladung_kwh'),
        'LPREIS'       => array(1, -1, 500,    'ct/kWh', 'laden', 'ladung_preis'),
        'VORKLIMA'     => array(1, -1, 6,      '',     'mg', 'vorklima'),
    );
    $f = array();
    foreach ($roh as $name => $r) {
        $f[$name] = array(
            'analog' => $r[0], 'min' => $r[1], 'max' => $r[2], 'einheit' => $r[3],
            'bez' => 'FELD.' . $name, 'zeilen' => explode(',', $r[4]), 'mqtt' => $r[5],
        );
    }
    return $f;
}

/**
 * Die Befehlserkennung fuer ein Feld - an GENAU EINER Stelle.
 *
 * Das Semikolon gehoert hinein. "\iKM=" trifft in einer Zeile, die auch
 * "INSPKM=" enthaelt, die falsche Fundstelle - Loxone nimmt die erste. Der
 * Fehler ist die teuerste Sorte: beide Zahlen sehen aus wie ein
 * Kilometerstand. In jeder Antwortzeile dieses Plugins steht vor jedem
 * Feldnamen ein Semikolon, auch vor dem ersten (MG;OK=...).
 */
function mg_check($feld)
{
    return '\i;' . $feld . '=\i\v';
}

/** Die Zeilenarten. */
function mg_zeilen()
{
    return array(
        'mg' => array('kopf' => 'MG', 'bez' => 'ZEILE.MG', 'takt' => 300),
        'laden' => array('kopf' => 'MGL', 'bez' => 'ZEILE.LADEN', 'takt' => 120),
        'ort' => array('kopf' => 'MGO', 'bez' => 'ZEILE.ORT', 'takt' => 60),
        'technik' => array('kopf' => 'MGT', 'bez' => 'ZEILE.TECHNIK', 'takt' => 1800),
    );
}

function mg_felder_von($zeile)
{
    $aus = array();
    foreach (mg_felder() as $name => $info) {
        if (in_array($zeile, $info['zeilen'], true)) {
            $aus[$name] = $info;
        }
    }
    return $aus;
}

/* ---------------- Zustand ---------------- */

/**
 * Der vollstaendige Zustand eines Fahrzeugs, mit den Feldnamen als
 * Schluessel. So gibt es keine zweite Liste, die auseinanderlaufen kann.
 */
function mg_state($nr = 1)
{
    $cfg = mg_config();
    $roh = mg_raw();
    $st = array();
    foreach (mg_felder() as $name => $info) {
        $st[$name] = -1;
    }

    $soc = mg_num('drivetrain/soc', -1, $nr);
    $ziel = mg_num('drivetrain/socTarget', -1, $nr);

    /* Kapazitaet und Energieinhalt kommen vom Auto, wenn es sie liefert.
     * Bis 1.0.8 wurde beides aus dem Handeintrag gerechnet, und der gesuchte
     * Name war falsch geschrieben (socKwh statt soc_kwh) - der echte Wert
     * wurde also nie getroffen. */
    $kapazitaet = mg_num('drivetrain/totalBatteryCapacity', -1, $nr);
    if ($kapazitaet <= 0) {
        $kapazitaet = (float) $cfg['capacity'];
    }
    $kwh = mg_num('drivetrain/soc_kwh', -1, $nr);
    if ($kwh < 0 && $soc >= 0 && $kapazitaet > 0) {
        $kwh = round($soc / 100 * $kapazitaet, 1);
    }

    /* Restladezeit: das Gateway veroeffentlicht SEKUNDEN.
     * Belegt in src/status_publisher/charge/chrg_mgmt_data.py:
     *     transform=lambda x: x * 60
     * Der Rohwert des Autos ist in Minuten, veroeffentlicht wird mal 60.
     * Bis 1.0.8 ging der Wert unveraendert als "min" nach Loxone - eine
     * Ladezeit von 90 Minuten erschien dort als 5400 min, also 90 Stunden. */
    $restsek = mg_num('drivetrain/remainingChargingTime', -1, $nr);
    $restmin = $restsek >= 0 ? (float) round($restsek / 60) : -1;

    $st['SOC'] = $soc;
    $st['SOCKWH'] = $kwh;
    $st['ZIEL'] = $ziel;
    $st['KAPAZITAET'] = $kapazitaet > 0 ? round($kapazitaet, 1) : -1;
    $st['REICHWEITE'] = mg_num('drivetrain/range', -1, $nr);
    $st['LAEDT'] = mg_bool('drivetrain/charging', -1, $nr);
    $st['STECKER'] = mg_bool('drivetrain/chargerConnected', -1, $nr);
    $st['LEISTUNG'] = mg_num('drivetrain/power', -1, $nr);
    $st['RESTZEIT'] = $restmin;
    $st['KM'] = mg_num('drivetrain/mileage', -1, $nr);
    $st['BATT12V'] = mg_num('drivetrain/auxiliaryBatteryVoltage', -1, $nr);
    $st['ZU'] = mg_bool('doors/locked', -1, $nr);
    $st['KOFFER'] = mg_bool('doors/boot', -1, $nr);
    $st['INNEN'] = mg_num('climate/interiorTemperature', -99, $nr);
    $st['AUSSEN'] = mg_num('climate/exteriorTemperature', -99, $nr);

    // --- Erreichbarkeit ---
    $st['ERREICHBAR'] = mg_bool('available', -1, $nr);
    $prefix = trim((string) $cfg['prefix']) !== '' ? trim((string) $cfg['prefix']) : 'saic';
    $st['GATEWAY'] = mg_bool_wert(mg_pick_abs($prefix . '/_internal/lwt'), -1);
    // Gruppe 39 (1.1.28, V1): dieselbe Rechnung wie mg_send() - eine Stelle (mg_fzalter()).
    $st['FZALTER'] = mg_fzalter($nr);
    // V3: command/error traegt JSON {event_type, command, detail} - lesbar gemacht.
    $fehlertext = mg_json_fehler_text(mg_txt('command/error', '', $nr));
    $st['FEHLER'] = $fehlertext !== '' ? 1 : (($st['ERREICHBAR'] === -1) ? -1 : 0);

    // --- Fahrt und Ort ---
    $st['LAEUFT'] = mg_bool('drivetrain/running', -1, $nr);
    $st['TEMPO'] = mg_num('location/speed', -1, $nr);
    $st['KMTAG'] = mg_num('drivetrain/mileageOfTheDay', -1, $nr);
    $st['KMLADUNG'] = mg_num('drivetrain/mileageSinceLastCharge', -1, $nr);
    if (!empty($cfg['ort_ein']) && (string) $cfg['heim_breite'] !== ''
        && (string) $cfg['heim_laenge'] !== '') {
        $b = mg_num('location/latitude', -999, $nr);
        $l = mg_num('location/longitude', -999, $nr);
        if ($b > -900 && $l > -900 && !($b == 0 && $l == 0)) {
            $m = mg_entfernung($cfg['heim_breite'], $cfg['heim_laenge'], $b, $l);
            $st['ENTFERNUNG'] = round($m / 1000, 2);
            $st['ZUHAUSE'] = $m <= max(20, (float) $cfg['heim_radius']) ? 1 : 0;
        }
    }

    // --- Oeffnungen ---
    list($ta, $tn) = mg_zaehle_offen(array(
        'doors/driver' => 'TEIL.TUER_VL', 'doors/passenger' => 'TEIL.TUER_VR',
        'doors/rearLeft' => 'TEIL.TUER_HL', 'doors/rearRight' => 'TEIL.TUER_HR',
        'doors/bonnet' => 'TEIL.HAUBE',
    ), $nr);
    $st['TUEROFFEN'] = $ta;
    list($fa, $fn) = mg_zaehle_offen(array(
        'windows/driver' => 'TEIL.FENSTER_VL', 'windows/passenger' => 'TEIL.FENSTER_VR',
        'windows/rearLeft' => 'TEIL.FENSTER_HL', 'windows/rearRight' => 'TEIL.FENSTER_HR',
        'windows/sunRoof' => 'TEIL.SCHIEBEDACH',
    ), $nr);
    $st['FENSTEROFFEN'] = $fa;

    // --- Reifendruck (Gateway rechnet bereits in bar: Rohwert mal 0,04) ---
    $st['RDVL'] = mg_num('tyres/frontLeftPressure', -1, $nr);
    $st['RDVR'] = mg_num('tyres/frontRightPressure', -1, $nr);
    $st['RDHL'] = mg_num('tyres/rearLeftPressure', -1, $nr);
    $st['RDHR'] = mg_num('tyres/rearRightPressure', -1, $nr);

    // --- Ladetechnik ---
    $ein = mg_num('obc/powerSinglePhase', -1, $nr);
    $drei = mg_num('obc/powerThreePhase', -1, $nr);
    $st['ACLEISTUNG'] = $drei > 0 ? $drei : $ein;
    $st['ACSTROM'] = mg_num('obc/current', -1, $nr);
    $st['ACSPANNUNG'] = mg_num('obc/voltage', -1, $nr);
    $st['LADEART'] = mg_num('drivetrain/chargingType', -1, $nr);
    /* Stecker am Fahrzeug und an der Saeule. Zusammen mit LADEART die Antwort
     * auf die Frage, ob gerade an einer Gleichstromsaeule geladen wird - eine
     * Ueberschussregelung darf dort NICHT eingreifen. Die Zuordnung der
     * Zahlenwerte von chargingType zu Wechsel- und Gleichstrom steht in der
     * Bibliothek des Gateways, nicht im Gateway selbst; sie ist deshalb
     * NICHT nachgemessen und wird als Rohwert durchgereicht. */
    $st['STECKERFZ'] = mg_bool('ccu/onboardChargerPlugStatus', -1, $nr);
    $st['STECKERSAEULE'] = mg_bool('ccu/offboardChargerPlugStatus', -1, $nr);
    $st['KABELVERR'] = mg_bool('drivetrain/chargingCableLock', -1, $nr);
    $grenze = mg_txt('drivetrain/chargeCurrentLimit', '', $nr);
    $st['STROMGRENZE'] = mg_stromgrenze_zahl($grenze);
    $st['VERBRTAG'] = mg_num('drivetrain/powerUsageOfDay', -1, $nr);
    $st['VERBRLADUNG'] = mg_num('drivetrain/powerUsageSinceLastCharge', -1, $nr);
    $st['BATTHEIZ'] = mg_bool('drivetrain/batteryHeating', -1, $nr);
    // Fertig um: Loxone rechnet in Sekunden seit dem 01.01.2009.
    $st['FERTIGUM'] = ($restmin > 0 && (int) $st['LAEDT'] === 1)
        ? (float) (time() + (int) round($restmin * 60) - MG_LOXONE_EPOCHE) : -1;

    // --- Klima ---
    $st['KLIMASOLL'] = mg_num('climate/remoteTemperature', -1, $nr);
    $klima = strtolower(mg_txt('climate/remoteClimateState', '', $nr));
    $st['KLIMA'] = $klima === '' ? -1 : (in_array($klima, array('off', 'false', '0'), true) ? 0 : 1);
    $st['HECKSCHEIBE'] = mg_bool('climate/rearWindowDefrosterHeating', -1, $nr);
    $st['FRONTSCHEIBE'] = mg_bool('climate/frontWindowDefrosterHeating', -1, $nr);
    $st['SITZHL'] = mg_num('climate/heatedSeatsFrontLeftLevel', -1, $nr);
    $st['SITZHR'] = mg_num('climate/heatedSeatsFrontRightLevel', -1, $nr);

    // --- Abgeleitetes ---
    $st['THEMEN'] = (float) mg_themen_anzahl($nr);
    /* ALTER misst, wie alt die Momentaufnahme des Plugins ist - also den Weg
     * zum Broker. Es sagt NICHTS darueber, wann das Auto zuletzt geantwortet
     * hat: die Werte liegen retained auf dem Broker und stehen auch dann noch
     * da, wenn der Container tot ist. Wer wissen will, wie alt die
     * FAHRZEUGDATEN sind, nimmt FZALTER. */
    $st['ALTER'] = $roh['zeit'] !== ''
        ? max(0, (float) round((time() - strtotime($roh['zeit'])) / 60)) : -1;
    $st['VOLL'] = ($ziel > 0 && $soc >= 0) ? ($soc >= $ziel ? 1 : 0) : -1;
    /* OK heisst "Fahrzeugdaten gueltig". Dazu gehoert seit 1.1.0 auch, dass
     * das Gateway das Fahrzeug ueberhaupt erreicht hat - ERREICHBAR=0 mit
     * retained Werten von vorgestern ist kein gueltiger Datensatz.
     *
     * Seit 1.1.18 zwei weitere Bedingungen:
     *   - die Momentaufnahme ist hoechstens MG_OK_ALTER_MIN (3) Minuten alt
     *     (Entscheidung 4 vom 29.09.2026, Befund C3). Bis 1.1.17 blieb OK=1
     *     bei jedem Alter stehen: scheiterte das Einlesen, las Loxone
     *     "Fahrzeugdaten gueltig" mit dem Stand von gestern - in den Zeilen
     *     laden und ort sogar ohne ALTER daneben. ALTER selbst bleibt.
     *   - der Letzte Wille des Gateways sagt nicht "offline" (Befund M4):
     *     GATEWAY=0 heisst, der Container ist tot, und jeder Wert ist ein
     *     stehengebliebener Retain. */
    $st['OK'] = ($st['THEMEN'] > 0 && $soc >= 0 && (int) $st['ERREICHBAR'] !== 0
                 && (int) $st['GATEWAY'] !== 0
                 && $st['ALTER'] >= 0 && $st['ALTER'] <= MG_OK_ALTER_MIN) ? 1 : 0;

    $st['PUSH'] = empty($cfg['notify']['push']) ? 0 : 1;
    $st['PUSHAKTIV'] = mg_push_active($nr);
    $st['PTEST'] = mg_ptest_active();
    $st['ZAEHLER'] = mg_laufzaehler();   // Welle Bild 19 (1.1.26, E4): nur gelesen

    // Nicht-Feld-Angaben tragen einen Unterstrich und landen nie in der Zeile.
    $st['_nr'] = (int) $nr;
    $st['_zeit'] = $roh['zeit'];
    $st['_fehlertext'] = $fehlertext;
    $st['_klimatext'] = $klima;
    $st['_grenze'] = $grenze;
    $st['_tueren'] = $tn;
    $st['_fenster'] = $fn;
    /* Drei Textwerte, die in keine Statuszeile gehoeren, aber ueber MQTT und
     * in ?json=1 brauchbar sind.
     *
     * Der Ladeplan wird nur GELESEN. Setzen waere ueber
     * drivetrain/chargingSchedule/set moeglich, aber die genaue Gestalt der
     * Nutzlast ({startTime,endTime,mode}) ist in der Anleitung des Gateways
     * nicht festgelegt und hier NICHT nachgemessen - ein geratener
     * JSON-Aufbau waere eine Behauptung, keine Funktion. */
    /* Gruppe 39 (1.1.28, V3): der Plan kommt als JSON ueber mehrere Zeilen;
     * hier steht der lesbare Satz ("22:00–06:00, UNTIL_CONFIGURED_TIME"),
     * nie mehr "{". */
    $st['_ladeplan'] = mg_json_plan_text(mg_txt('drivetrain/chargingSchedule', '', $nr));
    $st['_heizplan'] = mg_json_plan_text(mg_txt('drivetrain/batteryHeatingSchedule', '', $nr));
    /* Gruppe 39 (1.1.28): die letzte Ladung (3.1) und die Vorklimatisierung
     * (3.2) - hinten angehaengte Felder, je -1 ohne Aussage. */
    $lz = mg_ladung_letzte($nr);
    $st['LKOSTEN'] = $lz['kosten_eur'];
    $st['LKWH'] = $lz['kwh_netz'];
    $st['LPREIS'] = $lz['preis_ct'];
    $st['VORKLIMA'] = mg_vorklima_feld($nr);
    $st['_abbruchgrund'] = mg_txt('drivetrain/chargingStopReason', '', $nr);
    $st['_fahrzeugmeldung'] = mg_txt(array('info/lastMessage/title',
        'events/vehicleMessage'), '', $nr);
    return $st;
}

/** Wie viele Themen liegen fuer dieses Fahrzeug vor? */
function mg_themen_anzahl($nr = 1)
{
    $roh = mg_raw();
    $base = mg_base_topic($nr);
    if ($base === '') {
        return 0;
    }
    $n = 0;
    $pfad = $base . '/';
    $len = strlen($pfad);
    foreach ($roh['werte'] as $t => $v) {
        if (strncmp($t, $pfad, $len) === 0) {
            $n++;
        }
    }
    return $n;
}

/** "16A" -> 16, "MAX" -> 32. Fuer Loxone ist eine Zahl brauchbarer als Text. */
function mg_stromgrenze_zahl($s)
{
    $s = strtoupper(trim((string) $s));
    if ($s === '') {
        return -1;
    }
    if ($s === 'MAX') {
        return 32;
    }
    return preg_match('/^(\d+)\s*A?$/', $s, $t) ? (float) $t[1] : -1;
}

/**
 * Eine Loxone-Zeile bilden.
 *
 * Kopf und Felder kommen aus mg_zeilen() und mg_felder(); es gibt keine
 * zweite Aufzaehlung. Vor jedem Feldnamen steht ein Semikolon - dieselbe
 * Bedingung, die mg_check() voraussetzt.
 */
function mg_line($zeile = 'mg', $nr = 1, $st = null)
{
    $zn = mg_zeilen();
    if (!isset($zn[$zeile])) {
        $zeile = 'mg';
    }
    if ($st === null) {
        $st = mg_state($nr);
    }
    $aus = $zn[$zeile]['kopf'];
    if ((int) $nr > 1) {
        $aus .= ';FZ=' . (int) $nr;
    }
    foreach (mg_felder_von($zeile) as $name => $info) {
        $v = isset($st[$name]) ? $st[$name] : -1;
        $aus .= ';' . $name . '=' . ($info['analog']
            ? rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.')
            : (string) (int) $v);
    }
    return $aus . "\n";
}

/* ==================================================================
 * Befehle
 *
 * Bewusst eine feste Liste - ueber den Endpunkt kann nichts anderes ins
 * Fahrzeug geschickt werden. 'zusatz' macht aus fuenf festen Zielwerten
 * einen Befehl mit einem Zahlenwert; die alten Namen bleiben als Aliasse.
 * 'gefahr' = 1 verlangt den zweiten Haken.
 * 'sollwert' = 1 (seit 1.1.21, X-7): derselbe Wert geht innerhalb von 60 s
 * nicht erneut hinaus - siehe mg_sollwert_sperren().
 * 'zustand' = 1 (seit 1.1.22, X-7): dasselbe fuer einen festen Zustand
 * (Laden starten/stoppen, Klima, Scheiben- und Batterieheizung an/aus).
 * 'pruef' nennt das Thema, an dem sich nachsehen laesst, ob es gewirkt hat.
 * ================================================================== */

function mg_befehle()
{
    return array(
        'auffrischen' => array('topic' => 'refresh/mode/set', 'wert' => 'force',
            'bez' => 'BEFEHL.AUFFRISCHEN', 'gefahr' => 0, 'gegen' => '',
            'pruef' => '', 'abstand' => 60),
        'laden_start' => array('topic' => 'drivetrain/charging/set', 'wert' => 'true',
            'bez' => 'BEFEHL.LADEN_START', 'gefahr' => 0, 'gegen' => 'laden_stopp',
            'pruef' => 'drivetrain/charging', 'erwartet' => '1', 'abstand' => 60, 'zustand' => 1),
        'laden_stopp' => array('topic' => 'drivetrain/charging/set', 'wert' => 'false',
            'bez' => 'BEFEHL.LADEN_STOPP', 'gefahr' => 0, 'gegen' => '',
            'pruef' => 'drivetrain/charging', 'erwartet' => '0', 'abstand' => 60, 'zustand' => 1),
        'ziel' => array('topic' => 'drivetrain/socTarget/set', 'zusatz' => 'prozent',
            'werte' => array(40, 50, 60, 70, 80, 90, 100),
            'bez' => 'BEFEHL.ZIEL', 'gefahr' => 0, 'gegen' => '',
            'pruef' => 'drivetrain/socTarget', 'abstand' => 60, 'sollwert' => 1),
        /* 'norm' => 'ampere': Ein ANALOGER virtueller Ausgang in Loxone sendet
         * eine Zahl - aus <v> wird also "16", nie "16A". Ohne diese
         * Umschrift haette die eigene Ausgangsvorlage einen Befehl erzeugt,
         * den der eigene Endpunkt abweist. Gemessen an der erzeugten
         * VQ_mgismart.xml, bevor es jemand am Miniserver gemerkt haette. */
        'strom' => array('topic' => 'drivetrain/chargeCurrentLimit/set', 'zusatz' => 'ampere',
            'werte' => array('6A', '8A', '16A', 'MAX'), 'norm' => 'ampere',
            'bez' => 'BEFEHL.STROM', 'gefahr' => 0, 'gegen' => '',
            'pruef' => 'drivetrain/chargeCurrentLimit', 'abstand' => 300, 'sollwert' => 1),
        /* 'gegen' leer seit 1.1.26 (Welle Bild 19, E9): mit klima_aus als
         * Ausbefehl schaltete das Loslassen einer Taste bzw. das Ende einer
         * Schaltuhr das Standklima sofort wieder ab. klima_aus ist jetzt ein
         * eigener Ausgang der Vorlage; der Endpunkt bleibt gleich. */
        'klima_an' => array('topic' => 'climate/remoteClimateState/set', 'wert' => 'on',
            'bez' => 'BEFEHL.KLIMA_AN', 'gefahr' => 0, 'gegen' => '',
            'pruef' => 'climate/remoteClimateState', 'erwartet' => 'on', 'abstand' => 60, 'zustand' => 1),
        'klima_aus' => array('topic' => 'climate/remoteClimateState/set', 'wert' => 'off',
            'bez' => 'BEFEHL.KLIMA_AUS', 'gefahr' => 0, 'gegen' => '',
            'pruef' => 'climate/remoteClimateState', 'erwartet' => 'off', 'abstand' => 60, 'zustand' => 1),
        'klima_vorn' => array('topic' => 'climate/remoteClimateState/set', 'wert' => 'front',
            'bez' => 'BEFEHL.KLIMA_VORN', 'gefahr' => 0, 'gegen' => '',
            'pruef' => 'climate/remoteClimateState', 'erwartet' => 'front', 'abstand' => 60, 'zustand' => 1),
        'klima_geblaese' => array('topic' => 'climate/remoteClimateState/set', 'wert' => 'blowingonly',
            'bez' => 'BEFEHL.KLIMA_GEBLAESE', 'gefahr' => 0, 'gegen' => '',
            'pruef' => 'climate/remoteClimateState', 'erwartet' => 'blowingonly', 'abstand' => 60, 'zustand' => 1),
        'klimatemp' => array('topic' => 'climate/remoteTemperature/set', 'zusatz' => 'temp',
            'bereich' => array(16, 30),
            'bez' => 'BEFEHL.KLIMATEMP', 'gefahr' => 0, 'gegen' => '',
            'pruef' => 'climate/remoteTemperature', 'abstand' => 60, 'sollwert' => 1),
        'sitzheizung_l' => array('topic' => 'climate/heatedSeatsFrontLeftLevel/set', 'zusatz' => 'stufe',
            'bereich' => array(0, 3),
            'bez' => 'BEFEHL.SITZHEIZUNG_L', 'gefahr' => 0, 'gegen' => '',
            'pruef' => 'climate/heatedSeatsFrontLeftLevel', 'abstand' => 60, 'sollwert' => 1),
        'sitzheizung_r' => array('topic' => 'climate/heatedSeatsFrontRightLevel/set', 'zusatz' => 'stufe',
            'bereich' => array(0, 3),
            'bez' => 'BEFEHL.SITZHEIZUNG_R', 'gefahr' => 0, 'gegen' => '',
            'pruef' => 'climate/heatedSeatsFrontRightLevel', 'abstand' => 60, 'sollwert' => 1),
        'heckscheibe_an' => array('topic' => 'climate/rearWindowDefrosterHeating/set', 'wert' => 'on',
            'bez' => 'BEFEHL.HECKSCHEIBE_AN', 'gefahr' => 0, 'gegen' => 'heckscheibe_aus',
            'pruef' => 'climate/rearWindowDefrosterHeating', 'erwartet' => 'on', 'abstand' => 60, 'zustand' => 1),
        'heckscheibe_aus' => array('topic' => 'climate/rearWindowDefrosterHeating/set', 'wert' => 'off',
            'bez' => 'BEFEHL.HECKSCHEIBE_AUS', 'gefahr' => 0, 'gegen' => '',
            'pruef' => 'climate/rearWindowDefrosterHeating', 'erwartet' => 'off', 'abstand' => 60, 'zustand' => 1),
        'frontscheibe_an' => array('topic' => 'climate/frontWindowDefrosterHeating/set', 'wert' => 'on',
            'bez' => 'BEFEHL.FRONTSCHEIBE_AN', 'gefahr' => 0, 'gegen' => 'frontscheibe_aus',
            'pruef' => 'climate/frontWindowDefrosterHeating', 'erwartet' => 'on', 'abstand' => 60, 'zustand' => 1),
        'frontscheibe_aus' => array('topic' => 'climate/frontWindowDefrosterHeating/set', 'wert' => 'off',
            'bez' => 'BEFEHL.FRONTSCHEIBE_AUS', 'gefahr' => 0, 'gegen' => '',
            'pruef' => 'climate/frontWindowDefrosterHeating', 'erwartet' => 'off', 'abstand' => 60, 'zustand' => 1),
        'batterieheizung_an' => array('topic' => 'drivetrain/batteryHeating/set', 'wert' => 'true',
            'bez' => 'BEFEHL.BATTHEIZ_AN', 'gefahr' => 0, 'gegen' => 'batterieheizung_aus',
            'pruef' => 'drivetrain/batteryHeating', 'erwartet' => '1', 'abstand' => 300, 'zustand' => 1),
        'batterieheizung_aus' => array('topic' => 'drivetrain/batteryHeating/set', 'wert' => 'false',
            'bez' => 'BEFEHL.BATTHEIZ_AUS', 'gefahr' => 0, 'gegen' => '',
            'pruef' => 'drivetrain/batteryHeating', 'erwartet' => '0', 'abstand' => 300, 'zustand' => 1),
        /* 'textwert' => 1: die zulaessigen Werte sind Woerter, keine Zahlen.
         * Ein analoger Ausgang kann sie nicht senden - die Ausgangsvorlage
         * macht daraus je Wert einen eigenen DIGITALEN Befehl. */
        'abfrage_modus' => array('topic' => 'refresh/mode/set', 'zusatz' => 'modus',
            'werte' => array('periodic', 'off', 'charging_detection'), 'textwert' => 1,
            'bez' => 'BEFEHL.ABFRAGE_MODUS', 'gefahr' => 0, 'gegen' => '',
            'pruef' => 'refresh/mode', 'abstand' => 60, 'sollwert' => 1),
        'abfrage_ruhe' => array('topic' => 'refresh/period/inActive/set', 'zusatz' => 'sekunden',
            'bereich' => array(300, 604800),
            'bez' => 'BEFEHL.ABFRAGE_RUHE', 'gefahr' => 0, 'gegen' => '',
            'pruef' => 'refresh/period/inActive', 'abstand' => 300, 'sollwert' => 1),
        'abfrage_aktiv' => array('topic' => 'refresh/period/active/set', 'zusatz' => 'sekunden',
            'bereich' => array(30, 86400),
            'bez' => 'BEFEHL.ABFRAGE_AKTIV', 'gefahr' => 0, 'gegen' => '',
            'pruef' => 'refresh/period/active', 'abstand' => 300, 'sollwert' => 1),

        /* ---- Ladeplan und Batterieheizplan ----
         *
         * Eigener, dritter Haken (plan_ein). 'pruef' bleibt LEER: das
         * Zustandsthema traegt JSON, und ein Textvergleich zwischen
         * Gesendetem und Veroeffentlichtem wuerde zufaellig mal passen und
         * mal nicht. Diese Befehle melden deshalb ehrlich OK=2 - abgesetzt,
         * Ergebnis unbekannt - statt einen Erfolg zu behaupten. */
        'ladeplan' => array('topic' => 'drivetrain/chargingSchedule/set',
            'nutzlast' => 'ladeplan', 'plan' => 1,
            'bez' => 'BEFEHL.LADEPLAN', 'gefahr' => 0, 'gegen' => '',
            'pruef' => '', 'abstand' => 300),
        'ladeplan_ein' => array('topic' => 'drivetrain/chargingSchedule/set',
            'nutzlast' => 'ladeplan_config', 'plan' => 1,
            'bez' => 'BEFEHL.LADEPLAN_EIN', 'gefahr' => 0, 'gegen' => 'ladeplan_aus',
            'pruef' => '', 'abstand' => 300),
        'ladeplan_aus' => array('topic' => 'drivetrain/chargingSchedule/set',
            'nutzlast' => 'ladeplan_aus', 'plan' => 1,
            'bez' => 'BEFEHL.LADEPLAN_AUS', 'gefahr' => 0, 'gegen' => '',
            'pruef' => '', 'abstand' => 300),
        'heizplan' => array('topic' => 'drivetrain/batteryHeatingSchedule/set',
            'nutzlast' => 'heizplan', 'plan' => 1,
            'bez' => 'BEFEHL.HEIZPLAN', 'gefahr' => 0, 'gegen' => '',
            'pruef' => '', 'abstand' => 300),
        'heizplan_ein' => array('topic' => 'drivetrain/batteryHeatingSchedule/set',
            'nutzlast' => 'heizplan_config', 'plan' => 1,
            'bez' => 'BEFEHL.HEIZPLAN_EIN', 'gefahr' => 0, 'gegen' => 'heizplan_aus',
            'pruef' => '', 'abstand' => 300),
        'heizplan_aus' => array('topic' => 'drivetrain/batteryHeatingSchedule/set',
            'nutzlast' => 'heizplan_aus', 'plan' => 1,
            'bez' => 'BEFEHL.HEIZPLAN_AUS', 'gefahr' => 0, 'gegen' => '',
            'pruef' => '', 'abstand' => 300),

        // ---- Ab hier: eingreifend. Zweiter Haken noetig. ----
        'finden' => array('topic' => 'location/findMyCar/set', 'wert' => 'activate',
            'bez' => 'BEFEHL.FINDEN', 'gefahr' => 1, 'gegen' => 'finden_stopp',
            'pruef' => '', 'abstand' => 60),
        'finden_licht' => array('topic' => 'location/findMyCar/set', 'wert' => 'lights_only',
            'bez' => 'BEFEHL.FINDEN_LICHT', 'gefahr' => 1, 'gegen' => '',
            'pruef' => '', 'abstand' => 60),
        'finden_hupe' => array('topic' => 'location/findMyCar/set', 'wert' => 'horn_only',
            'bez' => 'BEFEHL.FINDEN_HUPE', 'gefahr' => 1, 'gegen' => '',
            'pruef' => '', 'abstand' => 60),
        'finden_stopp' => array('topic' => 'location/findMyCar/set', 'wert' => 'stop',
            'bez' => 'BEFEHL.FINDEN_STOPP', 'gefahr' => 1, 'gegen' => '',
            'pruef' => '', 'abstand' => 5),
        'verriegeln' => array('topic' => 'doors/locked/set', 'wert' => 'true',
            'bez' => 'BEFEHL.VERRIEGELN', 'gefahr' => 1, 'gegen' => 'entriegeln',
            'pruef' => 'doors/locked', 'erwartet' => '1', 'abstand' => 60),
        'entriegeln' => array('topic' => 'doors/locked/set', 'wert' => 'false',
            'bez' => 'BEFEHL.ENTRIEGELN', 'gefahr' => 1, 'gegen' => '',
            'pruef' => 'doors/locked', 'erwartet' => '0', 'abstand' => 60),
        'kofferraum_auf' => array('topic' => 'doors/boot/set', 'wert' => 'false',
            'bez' => 'BEFEHL.KOFFERRAUM_AUF', 'gefahr' => 1, 'gegen' => '',
            'pruef' => '', 'abstand' => 60),
    );
}

/**
 * Die alten Befehlsnamen aus 1.0.8.
 *
 * Sie bleiben gueltig, sonst braechen alle beim Anwender eingetragenen
 * Loxone-Adressen. Jeder loest denselben Befehl mit festem Zusatzwert aus.
 */
function mg_aliasse()
{
    $a = array();
    foreach (array(60, 70, 80, 90, 100) as $p) {
        $a['ziel_' . $p] = array('ziel', (string) $p);
    }
    foreach (array('6' => '6A', '8' => '8A', '16' => '16A', 'max' => 'MAX') as $k => $v) {
        $a['strom_' . $k] = array('strom', $v);
    }
    return $a;
}

/**
 * Eine Uhrzeit pruefen und auf HH:MM bringen.
 *
 * Das Gateway liest sie mit time.fromisoformat(); das nimmt HH:MM und
 * HH:MM:SS. Alles andere wird ABGEWIESEN, nicht zurechtgebogen - eine still
 * auf 00:00 gerundete Ladezeit waere eine Falschaussage gegenueber dem, der
 * sie geschickt hat.
 */
function mg_uhrzeit($v)
{
    $v = trim((string) $v);
    if (!preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])(:[0-5][0-9])?$/', $v, $t)) {
        return '';
    }
    return $t[1] . ':' . $t[2];
}

/** Die zulaessigen Werte fuer mode des Ladeplans. */
function mg_planmodi()
{
    /* Belegt in saic_ismart_client_ng, api/vehicle_charging/schema.py:
     *     class ScheduledChargingMode(Enum):
     *         DISABLED = 2
     *         UNTIL_CONFIGURED_SOC = 3
     *         UNTIL_CONFIGURED_TIME = 1
     * Der Handler des Gateways schreibt den Wert selbst gross
     * (payload_json["mode"].upper()), Kleinschreibung ist also erlaubt. */
    return array('disabled', 'until_configured_soc', 'until_configured_time');
}

/**
 * Die JSON-Nutzlast fuer Lade- und Heizplan bauen.
 *
 * GESTALT BELEGT, WIRKUNG NICHT.
 * Die Felder stammen aus den Handlern des Gateways:
 *   src/handlers/command/drivetrain/drivetrain_charging_schedule.py
 *       time.fromisoformat(payload["startTime"])
 *       time.fromisoformat(payload["endTime"])
 *       ScheduledChargingMode[payload["mode"].upper()]
 *   src/handlers/command/drivetrain/drivetrain_battery_heating_schedule.py
 *       time.fromisoformat(payload["startTime"])
 *       payload["mode"].upper() == "ON"
 * Was NICHT belegt ist: ob das FAHRZEUG den Plan annimmt. Das kann keine
 * Quelle beantworten, nur ein Auto. Deshalb der eigene Haken plan_ein, ab
 * Werk aus, und deshalb tragen diese Befehle kein "pruef" - sie melden OK=2
 * (abgesetzt, Ergebnis unbekannt), statt einen Erfolg zu behaupten.
 *
 * Rueckgabe: array(ok, code, jsontext)
 */
function mg_nutzlast($art, $wert, $cfg = null)
{
    if ($cfg === null) {
        $cfg = mg_config();
    }
    $feld = is_array($wert) ? $wert : array();
    $hol = function ($name) use ($feld) {
        return (isset($feld[$name]) && !is_array($feld[$name])) ? (string) $feld[$name] : '';
    };

    if ($art === 'ladeplan' || $art === 'ladeplan_config' || $art === 'ladeplan_aus') {
        if ($art === 'ladeplan') {
            $von = mg_uhrzeit($hol('von'));
            $bis = mg_uhrzeit($hol('bis'));
            $modus = strtolower(trim($hol('modus')));
            if (trim($hol('von')) === '' || trim($hol('bis')) === '' || $modus === '') {
                return array(0, 'WERT_FEHLT', '');
            }
            if ($von === '' || $bis === '') {
                return array(0, 'WERT_UNZULAESSIG', '');
            }
        } else {
            $von = mg_uhrzeit($cfg['plan_von']);
            $bis = mg_uhrzeit($cfg['plan_bis']);
            $modus = ($art === 'ladeplan_aus')
                ? 'disabled' : strtolower(trim((string) $cfg['plan_modus']));
            if ($von === '' || $bis === '') {
                return array(0, 'WERT_UNZULAESSIG', '');
            }
        }
        if (!in_array($modus, mg_planmodi(), true)) {
            return array(0, 'WERT_UNZULAESSIG', '');
        }
        return array(1, '', json_encode(array(
            'startTime' => $von, 'endTime' => $bis, 'mode' => strtoupper($modus),
        ), JSON_UNESCAPED_SLASHES));
    }

    if ($art === 'heizplan' || $art === 'heizplan_config' || $art === 'heizplan_aus') {
        if ($art === 'heizplan') {
            $von = mg_uhrzeit($hol('von'));
            $modus = strtolower(trim($hol('modus')));
            if (trim($hol('von')) === '' || $modus === '') {
                return array(0, 'WERT_FEHLT', '');
            }
            if ($von === '') {
                return array(0, 'WERT_UNZULAESSIG', '');
            }
        } else {
            $von = mg_uhrzeit($cfg['heizplan_von']);
            $modus = ($art === 'heizplan_aus') ? 'off' : 'on';
            if ($von === '') {
                return array(0, 'WERT_UNZULAESSIG', '');
            }
        }
        if (!in_array($modus, array('on', 'off'), true)) {
            return array(0, 'WERT_UNZULAESSIG', '');
        }
        return array(1, '', json_encode(array(
            'startTime' => $von, 'mode' => strtoupper($modus),
        ), JSON_UNESCAPED_SLASHES));
    }
    return array(0, 'UNBEKANNT', '');
}

/** Aus Befehlsname und Zusatzwert das Paar (Thema, Wert) bilden - oder einen Fehler. */
function mg_befehl_aufloesen($befehl, $wert = null)
{
    $befehl = (string) $befehl;
    $alias = mg_aliasse();
    if (isset($alias[$befehl])) {
        $wert = $alias[$befehl][1];
        $befehl = $alias[$befehl][0];
    }
    $liste = mg_befehle();
    if (!isset($liste[$befehl])) {
        return array(0, 'UNBEKANNT', $befehl, '', '');
    }
    $b = $liste[$befehl];
    if (!empty($b['nutzlast'])) {
        list($nok, $ncode, $njson) = mg_nutzlast($b['nutzlast'], $wert);
        return $nok ? array(1, '', $befehl, $b['topic'], $njson)
                    : array(0, $ncode, $befehl, '', '');
    }
    /* Kommt der Zusatzwert als Feld (so sammelt ihn der Endpunkt), wird
     * daraus der Eintrag genommen, den DIESER Befehl braucht. */
    if (is_array($wert)) {
        $wert = (!empty($b['zusatz']) && isset($wert[$b['zusatz']])
                 && !is_array($wert[$b['zusatz']])) ? $wert[$b['zusatz']] : null;
    }
    if (empty($b['zusatz'])) {
        return array(1, '', $befehl, $b['topic'], (string) $b['wert']);
    }
    /* Ein Wert ausserhalb der Liste wird ABGEWIESEN, nicht zurechtgebogen.
     * Ein stillschweigend gerundeter Zielladestand waere eine Falschaussage
     * gegenueber dem, der ihn geschickt hat. */
    $wert = trim((string) $wert);
    if ($wert === '') {
        return array(0, 'WERT_FEHLT', $befehl, '', '');
    }
    if (isset($b['norm']) && $b['norm'] === 'ampere' && preg_match('/^\d+$/', $wert)) {
        // 32 und mehr heisst MAX; 0 waere kein gueltiger Ladestrom.
        $wert = ((int) $wert >= 32) ? 'MAX' : ((int) $wert . 'A');
    }
    if (isset($b['werte'])) {
        foreach ($b['werte'] as $zul) {
            if (strcasecmp((string) $zul, $wert) === 0) {
                return array(1, '', $befehl, $b['topic'], (string) $zul);
            }
        }
        return array(0, 'WERT_UNZULAESSIG', $befehl, '', '');
    }
    if (isset($b['bereich'])) {
        if (!preg_match('/^-?\d+(\.\d+)?$/', $wert)) {
            return array(0, 'WERT_UNZULAESSIG', $befehl, '', '');
        }
        $z = (float) $wert;
        if ($z < $b['bereich'][0] || $z > $b['bereich'][1]) {
            return array(0, 'WERT_AUSSER_BEREICH', $befehl, '', '');
        }
        return array(1, '', $befehl, $b['topic'], (string) (int) round($z));
    }
    return array(0, 'UNBEKANNT', $befehl, '', '');
}

/**
 * Einen Zusatzwert lesbar machen - auch wenn er ein Feld ist.
 *
 * WARUM DAS EINE EIGENE FUNKTION IST:
 * Seit der Endpunkt alle Zusatzwerte als Feld einsammelt, ist $wert bei den
 * Planbefehlen ein Feld. Ein "(string) $wert" darauf ergibt woertlich "Array"
 * und unter PHP 8 zusaetzlich eine Warning - und die wird AUSGEGEBEN, bevor
 * http_response_code() laufen kann. Gemessen: die Abweisung eines falschen
 * Ladeplans ging ohne Statuscode hinaus, also als HTTP 200.
 *
 * Das ist dieselbe Fehlerklasse, die in mg.php schon einmal behoben wurde
 * (mg_get()). Sie ist hier ein zweites Mal entstanden, weil sich der Typ des
 * Parameters geaendert hat - und das ist die Lehre: wer einen Typ erweitert,
 * sucht jede Stelle, die ihn in eine Zeichenkette zwingt.
 */
function mg_wert_text($wert)
{
    if (!is_array($wert)) {
        return (string) $wert;
    }
    $teile = array();
    foreach ($wert as $k => $v) {
        if (!is_array($v)) {
            $teile[] = $k . '=' . (string) $v;
        }
    }
    return implode(' ', $teile);
}

/** Merkdatei der zuletzt gesendeten Befehle (fuer die Drosselung). */
function mg_gesendet_lesen()
{
    $d = mg_json_lesen(mg_paths()['tmp'] . '/gesendet.json');
    return isset($d['liste']) && is_array($d['liste']) ? $d : array('liste' => array());
}

/**
 * Darf dieser Befehl jetzt gesendet werden?
 *
 * Zwei Bremsen. Erstens ein Mindestabstand je Befehl und Fahrzeug: ein
 * virtueller Ausgang, der bei jedem Zyklus feuert, sendet sonst bei jedem
 * Zyklus ans Auto - und jedes Senden weckt die Fahrzeugelektronik.
 * Zweitens eine Obergrenze je Stunde ueber alle Befehle.
 *
 * Rueckgabe: array(darf, restsekunden) - restsekunden -1 heisst
 * "Stundengrenze erreicht".
 */
function mg_drossel_pruefen($befehl, $nr, $cfg = null)
{
    if ($cfg === null) {
        $cfg = mg_config();
    }
    $liste = mg_befehle();
    $abstand = isset($liste[$befehl]['abstand']) ? (int) $liste[$befehl]['abstand'] : 60;
    if ($befehl === 'strom') {
        $abstand = max($abstand, (int) $cfg['strom_abstand']);
    } else {
        $abstand = max($abstand, (int) $cfg['befehl_abstand']);
    }
    $d = mg_gesendet_lesen();
    $jetzt = time();
    $schluessel = (int) $nr . ':' . $befehl;
    if (isset($d['liste'][$schluessel]) && $jetzt - (int) $d['liste'][$schluessel] < $abstand) {
        return array(0, (int) ($abstand - ($jetzt - (int) $d['liste'][$schluessel])));
    }
    $stunde = 0;
    foreach ($d['liste'] as $z) {
        if ($jetzt - (int) $z < 3600) { $stunde++; }
    }
    if ($stunde >= max(1, (int) $cfg['befehle_stunde'])) {
        return array(0, -1);
    }
    return array(1, 0);
}

function mg_drossel_merken($befehl, $nr)
{
    $d = mg_gesendet_lesen();
    $jetzt = time();
    $d['liste'][(int) $nr . ':' . $befehl] = $jetzt;
    foreach ($d['liste'] as $k => $z) {
        if ($jetzt - (int) $z > 7200) { unset($d['liste'][$k]); }
    }
    $p = mg_paths();
    if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
    mg_write_json($p['tmp'] . '/gesendet.json', $d);
}

/* ---------------- X-7: Gleichwert-Bremse fuer Sollwerte (seit 1.1.21) ----------------
 *
 * Entscheidung Nr. 19 (X-7): ein Sollwert-Befehl (Kennzeichen 'sollwert' in
 * mg_befehle(): Ziel-Ladestand, Ladestromgrenze, Klima-Zieltemperatur,
 * Sitzheizung, Abfragemodus und die beiden Abfragetakte) mit demselben Wert,
 * der an dasselbe Thema desselben Fahrzeugs vor weniger als 60 s GESENDET
 * wurde, geht nicht erneut hinaus. Die Antwort ist OK=1 mit UNVERAENDERT=1.
 * Bis 1.1.20 fing die Drossel einen solchen Befehl zwar auch ab, antwortete
 * aber mit 409 GEDROSSELT - fuer Loxone ein Fehler, obwohl nichts zu tun war.
 *
 * Seit 1.1.22 auch die Zustaende (Kennzeichen 'zustand': Laden starten/
 * stoppen, Klima an/aus/vorn/Geblaese, Heck- und Frontscheibenheizung,
 * Batterieheizung): derselbe Zustand an dasselbe Fahrzeug binnen 60 s ist
 * UNVERAENDERT statt 409. Verglichen wird mit dem zuletzt an das Thema
 * gesendeten Wert - nach "Laden stoppen" ist "Laden starten" ein anderer
 * Zustand. Laesst sich der Merker nicht oeffnen, gehen Zustaende weiter wie
 * bis 1.1.21 (die Drossel je Befehl haelt jedes zweite Senden im
 * Mindestabstand ohnehin auf); 503 bekommen nur Sollwerte.
 *
 * Ereignisse und Taster (Auffrischen, Finden, Ver- und Entriegeln, Plaene)
 * bremst X-7 nicht. Die Drossel
 * (Mindestabstand je Befehl, Obergrenze je Stunde) bleibt, wie sie war; ein
 * anderer Wert innerhalb des Mindestabstands bekommt weiter 409 GEDROSSELT,
 * es kommt kein zusaetzliches 429 hinzu.
 *
 * Gemerkt wird JEDES erfolgreiche Senden (mosquitto_pub mit Rueckgabe 0),
 * gleich von welchem Befehl und Aufrufer (Endpunkt, Reiter Test,
 * Abfahrts-Automatik): verglichen wird immer mit dem zuletzt an dieses Thema
 * gesendeten Wert. Ein gescheitertes Senden wird nicht gemerkt.
 *
 * Der Merker liegt unter flock (LOCK_EX vom Pruefen bis nach dem Senden):
 * zwei gleichzeitige gleiche Befehle laufen nacheinander, der zweite ist
 * UNVERAENDERT. Laesst sich der Merker nicht oeffnen, faellt die Bremse fuer
 * Sollwerte geschlossen aus (BREMSE_MERKER, HTTP 503, eine Protokollzeile);
 * Ereignisse gehen weiter. Muster: EVCC 0.9.34 (Befehlsbremse C3).
 */
function mg_sollwert_merkerdatei()
{
    return mg_paths()['tmp'] . '/sollwerte.json';
}

/** Den Merker oeffnen und sperren. Rueckgabe: Dateizeiger oder false. */
function mg_sollwert_sperren()
{
    $mg_tmp = mg_paths()['tmp'];
    if (!is_dir($mg_tmp)) {
        @mkdir($mg_tmp, 0775, true);
    }
    $fh = @fopen(mg_sollwert_merkerdatei(), 'c+');
    if ($fh === false) {
        return false;
    }
    if (!@flock($fh, LOCK_EX)) {
        fclose($fh);
        return false;
    }
    return $fh;
}

function mg_sollwert_lesen($fh)
{
    if (!is_resource($fh)) {
        return array();
    }
    rewind($fh);
    $d = json_decode((string) stream_get_contents($fh), true);
    return is_array($d) ? $d : array();
}

/** Ging derselbe Wert an dieses Thema vor weniger als 60 s hinaus? */
function mg_sollwert_gleich($merker, $nr, $topic, $wert, $jetzt = null)
{
    $k = (int) $nr . '|' . $topic;
    if (!isset($merker[$k]) || !is_array($merker[$k])
        || !isset($merker[$k]['w']) || !isset($merker[$k]['t'])) {
        return false;
    }
    $seit = ($jetzt === null ? time() : (int) $jetzt) - (int) $merker[$k]['t'];
    // Eine zurueckgestellte Uhr (negativer Abstand) bremst nicht.
    return (string) $merker[$k]['w'] === (string) $wert && $seit >= 0 && $seit < 60;
}

/** Den gesendeten Wert merken; Eintraege aelter als eine Stunde fallen weg. */
function mg_sollwert_merken($fh, $nr, $topic, $wert)
{
    if (!is_resource($fh)) {
        return false;
    }
    $jetzt = time();
    $d = mg_sollwert_lesen($fh);
    foreach ($d as $k => $e) {
        if (!is_array($e) || !isset($e['t']) || $jetzt - (int) $e['t'] > 3600) {
            unset($d[$k]);
        }
    }
    $d[(int) $nr . '|' . $topic] = array('w' => (string) $wert, 't' => $jetzt);
    // Erfolg ist nur die VOLLE Laenge - eine kurze Schreibung gilt nicht (Regeln/03).
    $roh = (string) json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $ok = ftruncate($fh, 0) && rewind($fh)
        && fwrite($fh, $roh) === strlen($roh)
        && fflush($fh);
    if (!$ok) {
        mg_log_if_changed('sollwertbremse', 'FEHLER: Der Merker der Sollwert-Bremse ('
            . mg_sollwert_merkerdatei() . ') liess sich nicht schreiben - die Bremse kennt den '
            . 'zuletzt gesendeten Wert nicht.');
    }
    return $ok;
}

function mg_sollwert_freigeben($fh)
{
    if (is_resource($fh)) {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/**
 * Einen Befehl absetzen.
 *
 * Rueckgabe array(ok, meldung, code):
 *   ok = 1  die Wirkung wurde gesehen (oder der Zielzustand lag schon an)
 *   ok = 2  abgesetzt, Ergebnis in der Wartezeit unbekannt
 *   ok = 0  abgewiesen oder das Gateway hat einen Fehler gemeldet
 *
 * Bis 1.0.8 galt der Rueckgabewert von mosquitto_pub als Erfolg. Der beweist
 * genau eines: die Nachricht hat den BROKER erreicht. Ob das Gateway sie
 * angenommen und ob das Auto sie ausgefuehrt hat, sagt er nicht - und die
 * eigene Anleitung schreibt ausdruecklich, dass "Laden starten" unzuverlaessig
 * ist. Geprueft wird deshalb die Wirkung am Zustandsthema.
 *
 * Gruppe 39 (1.1.28):
 *  - $warten (2.2): false fuer die Befehlsbruecke (Quelle mqtt). Dann kommt nach
 *    gelungenem mosquitto_pub sofort array(2, ..., 'ABGESETZT') zurueck - ohne
 *    Wartezeit und ohne zweite Momentaufnahme; die Bruecke ist ereignisgetrieben,
 *    und 6-20 s je Befehl stauten jeden folgenden. Die Wirkung zeigt der naechste
 *    Minutenlauf.
 *  - E-E5/F7: mit $warten und "Wirkung pruefen" horcht vor dem Senden ein
 *    mosquitto_sub -C 1 auf <thema ohne /set>/result. Das Gateway antwortet dort
 *    fluechtig "Success" oder "Failed: <detail>" (vehicle_command.py:78, :146,
 *    :173). Das Ergebnis bestimmt OK bzw. GATEWAY_FEHLER; kommt keines, gilt der
 *    bisherige Weg (Momentaufnahme, command/error, Wirkung am Zustandsthema).
 *  - V1/F1: "Zielzustand liegt schon an" (SCHON_SO) nur bei einem Fahrzeugstand
 *    bis MG_SCHON_SO_FRISCH Minuten; ist er aelter oder unbekannt, wird gesendet.
 */
function mg_send($befehl, $wert = null, $nr = 1, $warten = true)
{
    $cfg = mg_config();
    if (empty($cfg['commands'])) {
        return array(0, mg_t('MELDUNG.GESPERRT'), 'GESPERRT');
    }
    list($ok, $code, $name, $topic, $sendewert) = mg_befehl_aufloesen($befehl, $wert);
    if (!$ok) {
        /* Die Meldung nennt, WAS abgewiesen wurde: bei einem unbekannten
         * Namen den Namen, bei einem unzulaessigen Zusatzwert den Wert.
         * "nicht zulaessig: ziel" schickt den Leser sonst auf die Suche nach
         * einem Fehler im Befehlsnamen, den es nicht gibt. */
        $was = ($code === 'UNBEKANNT') ? $befehl : ($befehl . ' = ' . mg_wert_text($wert));
        return array(0, mg_t('MELDUNG.' . $code) . ': ' . mg_kuerzen($was, 60), $code);
    }
    $liste = mg_befehle();
    if (!empty($liste[$name]['gefahr']) && empty($cfg['gefahr_ein'])) {
        return array(0, mg_t('MELDUNG.EINGREIFEND_GESPERRT'), 'EINGREIFEND_GESPERRT');
    }
    if (!empty($liste[$name]['plan']) && empty($cfg['plan_ein'])) {
        return array(0, mg_t('MELDUNG.PLAN_GESPERRT'), 'PLAN_GESPERRT');
    }
    if (!mg_has_mosquitto()) {
        return array(0, mg_t('MELDUNG.KEIN_MOSQUITTO'), 'KEIN_MOSQUITTO');
    }
    $base = mg_base_topic($nr);
    if ($base === '') {
        return array(0, mg_t('MELDUNG.NICHT_EINGERICHTET'), 'NICHT_EINGERICHTET');
    }

    /* X-7 (Entscheidung Nr. 19, seit 1.1.21): derselbe Sollwert innerhalb von
     * 60 s geht nicht erneut hinaus - siehe mg_sollwert_sperren(). Die Sperre
     * bleibt bis nach dem Senden gehalten. */
    $mg_x7 = mg_sollwert_sperren();
    if ($mg_x7 === false) {
        mg_log_if_changed('sollwertbremse', 'FEHLER: Der Merker der Sollwert-Bremse ('
            . mg_sollwert_merkerdatei() . ') laesst sich nicht oeffnen - Sollwert-Befehle werden '
            . 'mit 503 abgewiesen, bis das behoben ist. Pruefen: Platz und Eigentuemer (loxberry).');
        if (!empty($liste[$name]['sollwert'])) {
            return array(0, mg_t('MELDUNG.BREMSE_MERKER'), 'BREMSE_MERKER');
        }
    } elseif ((!empty($liste[$name]['sollwert']) || !empty($liste[$name]['zustand']))
              && mg_sollwert_gleich(mg_sollwert_lesen($mg_x7), $nr, $topic, $sendewert)) {
        mg_sollwert_freigeben($mg_x7);
        mg_log_if_changed('x7', 'Nicht gesendet (Fahrzeug ' . (int) $nr . '): ' . $name . ' = '
            . $sendewert . ' - UNVERAENDERT=1, derselbe Wert ging vor weniger als 60 s hinaus (X-7).');
        return array(1, mg_t('MELDUNG.UNVERAENDERT'), 'UNVERAENDERT');
    }

    /* Kein erneutes Senden, wenn der Zielzustand schon anliegt. "Ziel 80 %"
     * an ein Auto, das auf 80 steht, ist eine vermeidbare Weckung. */
    if (!empty($liste[$name]['pruef'])) {
        $ist = mg_txt($liste[$name]['pruef'], '', $nr);
        if ($ist !== '' && mg_wirkung_gleich($ist, $liste[$name], $sendewert)) {
            /* Gruppe 39 (1.1.28, V1/F1): nur bei frischem Stand. Bis 1.1.27
             * genuegte der Cache in jedem Alter - ein Stand von gestern ("Klima
             * an") hielt "Klima an" und die Vorklimatisierung auf, obwohl das
             * Auto laengst aus war. */
            $mg_fza = mg_fzalter($nr);
            if (mg_schon_so_erlaubt($mg_fza)) {
                mg_sollwert_freigeben($mg_x7);
                return array(1, mg_t('MELDUNG.SCHON_SO'), 'SCHON_SO');
            }
            mg_log_if_changed('schon_so_alt' . (int) $nr, 'Zielzustand liegt laut Cache an, der Stand ist aber '
                . ($mg_fza < 0 ? 'unbekannt alt' : ((int) $mg_fza . ' min alt')) . ' - gesendet (' . $name . ').');
        }
    }

    list($darf, $rest) = mg_drossel_pruefen($name, $nr, $cfg);
    if (!$darf) {
        mg_sollwert_freigeben($mg_x7);
        return array(0, $rest >= 0
            ? mg_t('MELDUNG.GEDROSSELT') . ' (' . $rest . ' s)'
            : mg_t('MELDUNG.STUNDENGRENZE'), 'GEDROSSELT');
    }

    /* E-E5 (Gruppe 39): VOR dem Senden auf das Ergebnisthema horchen - es ist
     * fluechtig, ein spaeteres Abo saehe es nie. Nur auf den Wegen mit Warten. */
    $mg_wz = max(2, min(20, (int) $cfg['wartezeit']));
    $mg_hor = ($warten && !empty($cfg['wirkung_pruefen']))
        ? mg_ergebnis_horchen($base . '/' . mg_ergebnis_thema($topic), $mg_wz) : null;
    $cmd = mg_broker_umgebung() . 'mosquitto_pub' . mg_broker_args()
         . ' -t ' . mg_shell_arg($base . '/' . $topic)
         . ' -m ' . mg_shell_arg($sendewert) . ' 2>&1';
    $out = array();
    @exec($cmd, $out, $rc);
    mg_drossel_merken($name, $nr);
    // X-7: nur ein gelungenes Senden wird gemerkt; danach ist die Sperre frei.
    if ($rc === 0) {
        mg_sollwert_merken($mg_x7, $nr, $topic, $sendewert);
    }
    mg_sollwert_freigeben($mg_x7);
    if ($rc !== 0) {
        mg_ergebnis_ende($mg_hor);
        $text = trim(implode(' ', $out));
        mg_log('FEHLER Befehl "' . $name . '": ' . ($text !== '' ? $text : 'Fehlercode ' . $rc));
        return array(0, $text !== '' ? $text : ('Fehlercode ' . $rc), 'BROKER');
    }
    mg_log('Befehl gesendet (Fahrzeug ' . (int) $nr . '): ' . $name
        . ' -> ' . $topic . ' = ' . $sendewert);

    // 2.2: die Bruecke wartet nie - die Wirkung zeigt der naechste Minutenlauf.
    if (!$warten || empty($cfg['wirkung_pruefen'])) {
        return array(2, mg_t('MELDUNG.ABGESETZT'), 'ABGESETZT');
    }

    /* E-E5: das Ergebnis des Gateways. "Success" -> OK, "Failed: <detail>" ->
     * GATEWAY_FEHLER. Kommt nichts, bleibt der bisherige Weg. */
    $mg_t0 = microtime(true);
    list($mg_eok, $mg_edetail) = mg_ergebnis_deuten(mg_ergebnis_warten($mg_hor, $mg_wz + 1));
    if ($mg_eok === 0) {
        mg_log('Gateway meldet Fehler zu "' . $name . '" (result): ' . $mg_edetail);
        return array(0, mg_t('MELDUNG.GATEWAY_FEHLER') . ': ' . mg_kuerzen($mg_edetail, 120),
            'GATEWAY_FEHLER');
    }
    if ($mg_eok === 1) {
        mg_log('Gateway bestaetigt "' . $name . '" (result: Success).');
        if (empty($liste[$name]['pruef'])) {
            return array(1, mg_t('MELDUNG.GATEWAY_OK'), 'OK');
        }
    } elseif (empty($liste[$name]['pruef'])) {
        return array(2, mg_t('MELDUNG.ABGESETZT'), 'ABGESETZT');
    }

    // Die Wirkung nachsehen. Das Gateway braucht dafuer einige Sekunden.
    $mg_rest = ($mg_hor === null) ? $mg_wz : (int) ceil($mg_wz - (microtime(true) - $mg_t0));
    if ($mg_eok !== 1 && $mg_rest > 0) {
        sleep($mg_rest);
    }
    mg_snapshot(3);
    $fehler = mg_json_fehler_text(mg_txt('command/error', '', $nr));
    if ($fehler !== '' && $mg_eok !== 1) {
        mg_log('Gateway meldet Fehler zu "' . $name . '": ' . $fehler);
        return array(0, mg_t('MELDUNG.GATEWAY_FEHLER') . ': ' . mg_kuerzen($fehler, 120),
            'GATEWAY_FEHLER');
    }
    if ($mg_eok === 1) {
        $ist = mg_txt($liste[$name]['pruef'], '', $nr);
        return array(1, mg_t(($ist !== '' && mg_wirkung_gleich($ist, $liste[$name], $sendewert))
            ? 'MELDUNG.GEWIRKT' : 'MELDUNG.GATEWAY_OK'), 'OK');
    }
    $ist = mg_txt($liste[$name]['pruef'], '', $nr);
    if ($ist !== '' && mg_wirkung_gleich($ist, $liste[$name], $sendewert)) {
        return array(1, mg_t('MELDUNG.GEWIRKT'), 'OK');
    }
    return array(2, mg_t('MELDUNG.ABGESETZT'), 'ABGESETZT');
}

/** Passt der gelesene Ist-Wert zu dem, was gesendet wurde? */
function mg_wirkung_gleich($ist, $bdef, $sendewert)
{
    $ist = trim((string) $ist);
    if (isset($bdef['erwartet'])) {
        $e = (string) $bdef['erwartet'];
        if ($e === '1' || $e === '0') {
            return mg_bool_wert($ist, -1) === (int) $e;
        }
        return strcasecmp($ist, $e) === 0;
    }
    if (is_numeric($ist) && is_numeric($sendewert)) {
        return abs((float) $ist - (float) $sendewert) < 0.51;
    }
    return strcasecmp($ist, (string) $sendewert) === 0;
}

/* ---------------- Sprachansagen (1.1.31, Stamm sprachausgabe.php 1.3.0) ----------------
 *
 * Die Regeln (Nachtruhe, Sperre, Schalter "Ansagen aus") stehen im Stamm. Hier stehen nur die Anlaesse.
 * Sprechtoken: mg_ansage_token_pflegen() (Stamm 1.3.1). Ab Werk EIN: der Block tts steht in mg_vorgaben(); mg_config() ergaenzt ihn NUR, wenn der Schluessel in der
 * gespeicherten Konfiguration fehlt (nie gesetzt, Entscheidung des Hausherrn 01.11.2026, auch nach einem Update). Ein
 * gespeicherter Block bleibt - auch 'aus'; ein ungueltiger gilt als 'aus' (ansage_block_oder_aus()).
 *
 * Der Minutenlauf spricht nie selbst: ein Lautsprecher darf bis zu 30 s brauchen. Er legt die Anlaesse in
 * <tmp>/ansage_warte.json und startet hoechstens einen abgekoppelten Sender (cron.php --ansage-senden).
 */

/** "steht unverschlossen" nach so vielen Minuten (Entscheidung des Hausherrn 01.11.2026). */
define('MG_ANSAGE_OFFEN_MIN', 10);
/** Aelter wird nichts mehr angesagt (ein aufgestauter Anlass nach einem Update oder Hang). */
define('MG_ANSAGE_HOECHSTALTER', 600);

/** Die Anlaesse: Name => Beschriftung. Kabel ein/ab ist keine Ansage (Entscheidung 01.11.2026). */
function mg_ansage_anlaesse()
{
    return array('unverschlossen' => mg_t('ANSAGEMG.L_UNVERSCHLOSSEN'), 'ladeziel' => mg_t('ANSAGEMG.L_LADEZIEL'),
                 'ladung_ende' => mg_t('ANSAGEMG.L_LADUNG_ENDE'), 'ladung_abbruch' => mg_t('ANSAGEMG.L_LADUNG_ABBRUCH'),
                 'fenster' => mg_t('ANSAGEMG.L_FENSTER'), 'fehler' => mg_t('ANSAGEMG.L_FEHLER'),
                 'kabel_vergessen' => mg_t('ANSAGEMG.L_KABEL'));
}

/** Haken je Anlass ab Werk: alle an. */
function mg_ansage_haken_vorgabe()
{
    return array('unverschlossen' => 1, 'ladeziel' => 1, 'ladung_ende' => 1, 'ladung_abbruch' => 1, 'fenster' => 1, 'fehler' => 1, 'kabel_vergessen' => 1);
}

/** Alle Ausgabearten ausser 'audioserver': die Linie gibt keinen Text an Loxone. */
function mg_ansage_modi()
{
    return array_values(array_diff(ansage_modi(), array('audioserver')));
}

/** Optionen fuer das Formular: Tabelle der Ziele; kein Sprechtoken noetig (es steht im Zielplugin); "aus" genuegt zum Ausschalten. */
function mg_ansage_opt()
{
    return array('modi' => mg_ansage_modi(), 'ziele' => true, 'token_vor_ort' => true, 'aus_gewinnt' => true);
}

/** Der Block tts: geprueft und vervollstaendigt, ein ungueltiger gilt als aus. */
function mg_tts($cfg = null)
{
    if ($cfg === null) { $cfg = mg_config(); }
    return ansage_block_oder_aus(isset($cfg['tts']) ? $cfg['tts'] : array('mode' => 'aus'), mg_ansage_modi());
}

/** Die Regeln: geprueft; ein ungueltiger Block gilt als Vorgabe (mit Nachtruhe). */
function mg_ansage_regeln($cfg = null)
{
    if ($cfg === null) { $cfg = mg_config(); }
    $g = '';
    $r = ansage_regeln_wert(isset($cfg['ansage_regeln']) ? $cfg['ansage_regeln'] : array(), $g);
    return $r === null ? ansage_regeln_vorgaben() : $r;
}

/** Der Kontext des Moduls. */
function mg_ansage_k()
{
    $p = mg_paths();
    return array(
        'port' => $p['lbhome'] !== '' ? ansage_webport($p['lbhome'] . '/config/system/general.json') : 80,
        'home' => $p['lbhome'],
        'kopf' => array('User-Agent: LoxBerry MG iSmart'),
        'ordner' => @is_dir($p['datadir']) ? $p['datadir'] : '',
        't' => function ($s) { return mg_t($s); },
        'absender' => 'mgismart',
        'werk' => ansage_werk_modus(),
    );
}

/** Wohin ein Tabellenfeld des Moduls in der Einmalmeldung reist: name[N] -> name.N (X-2). */
function mg_ziele_x2_name($n)
{
    return is_string($n) ? (string) preg_replace('/^(tts_ziel_[a-z]+)\[([2-9])\]\z/', '$1.$2', $n) : $n;
}

/** Die Tabelle aus den gesammelten Eingaben zurueck in die Form des POST (X-2); null, wenn keine da ist. */
function mg_ziele_x2_post(array $werte)
{
    $p = array();
    foreach ($werte as $k => $v) {
        if (is_string($v) && preg_match('/^(tts_ziel_[a-z]+)\.([2-9])\z/', (string) $k, $m)) { $p[$m[1]][(int) $m[2]] = $v; }
    }
    return isset($p['tts_ziel_art']) ? $p : null;
}

/** Die Tabellenfelder flach: name.N fuer N = 2..6. */
function mg_ziele_x2_felder()
{
    $f = array();
    foreach (array('tts_ziel_art', 'tts_ziel_wo', 'tts_ziel_laut', 'tts_ziel_sprache', 'tts_ziel_ein', 'tts_ziel_loeschen') as $n) {
        for ($i = 2; $i <= 6; $i++) { $f[] = $n . '.' . $i; }
    }
    return $f;
}

/**
 * Der Zeitgeber "steht unverschlossen": true genau einmal je Stand, wenn ZU seit MG_ANSAGE_OFFEN_MIN Minuten 0 ist und das
 * Auto nicht faehrt. ZU = 1 raeumt ab; ZU unbekannt laesst den Stand stehen und meldet nichts. Fahrt beginnt die Frist neu,
 * ebenso mehr als 10 Minuten ohne Messung.
 */
function mg_ansage_zeitgeber(array $st, $nr, $jetzt)
{
    $name = 'ansage_offen' . (int) $nr . '.json';
    $zu = isset($st['ZU']) ? (int) $st['ZU'] : -1;
    if ($zu === -1) { return false; }
    $m = mg_merker_lesen($name);
    if ($zu === 1 || (isset($st['LAEUFT']) && (int) $st['LAEUFT'] === 1)) {
        if ($m) { mg_merker_schreiben($name, array()); }
        return false;
    }
    if (!empty($m['gesagt'])) { return false; }
    $gesehen = isset($m['gesehen']) ? (int) $m['gesehen'] : (isset($m['seit']) ? (int) $m['seit'] : 0);
    $seit = (empty($m['seit']) || (int) $jetzt - $gesehen > 600) ? (int) $jetzt : (int) $m['seit'];
    $sagen = (int) $jetzt - $seit >= MG_ANSAGE_OFFEN_MIN * 60;
    return mg_merker_schreiben($name, array('seit' => $seit, 'gesagt' => $sagen ? 1 : 0, 'gesehen' => (int) $jetzt)) && $sagen;
}

/** Ein Merker "schon gemeldet" im Datenordner als Feld (meld_merker_lesen()). */
function mg_merker_lesen($name)
{
    $m = json_decode(meld_merker_lesen(mg_paths()['datadir'] . '/' . $name), true);
    return is_array($m) ? $m : array();
}

/** Einen Merker schreiben, ein leeres Feld loescht ihn; false nur, wenn auch der Ersatz des Moduls misslingt. */
function mg_merker_schreiben($name, array $m)
{
    $wo = meld_merker_schreiben(mg_paths()['datadir'] . '/' . $name, $m ? (string) json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '', 0600);
    if ($wo !== 'daten') { mg_log_if_changed('merker', 'Merker der Meldungen nicht geschrieben: Rechte und Platz im Datenordner pruefen.'); }
    return $wo !== '';
}

/** Haelt der Zustand hinter einem Anlass an? 1 ja, 0 nein, null unbekannt. Rein. */
function mg_ansage_haelt($anlass, array $st)
{
    $w = function ($k) use ($st) { return isset($st[$k]) ? (int) $st[$k] : -1; };
    if ($anlass === 'fenster' || $anlass === 'fehler') {
        $x = $w($anlass === 'fenster' ? 'FENSTEROFFEN' : 'FEHLER');
        return $x < 0 ? null : (int) ($x > 0);
    }
    if ($w('LAEUFT') === 1) { return 0; }
    if ($anlass === 'unverschlossen') { return $w('ZU') < 0 ? null : 1 - $w('ZU'); }
    if ($w('ZUHAUSE') === 0 || $w('STECKER') === 1) { return 0; }
    return $w('ZUHAUSE') === 1 && $w('STECKER') === 0 ? 1 : null;
}

/** Eintraege aus den Ereignissen eines Durchgangs: Liste von array('schluessel', 'text'). Rein bis auf die Sprachdatei. */
function mg_ansage_eintraege(array $ereignisse, array $st, $vorher, $nr, array $haken, $wagen, $offen_faellig, $kabel = false)
{
    $v_laedt = (is_array($vorher) && isset($vorher['LAEDT'])) ? (int) $vorher['LAEDT'] : -1;
    $soc = isset($st['SOC']) ? (float) $st['SOC'] : -1;
    $ziel = isset($st['ZIEL']) ? (float) $st['ZIEL'] : -1;
    $bekannt = $soc >= 0 && $ziel > 0;
    $aus = array();
    $dazu = function ($anlass, $text) use (&$aus, $haken, $nr) {
        if (!empty($haken[$anlass])) { $aus[] = array('schluessel' => $anlass . ':' . (int) $nr, 'text' => $text); }
    };
    // Ladeziel nur aus einer Ladung heraus: ein gesenktes Ziel am stehenden Auto ist keine Nachricht.
    if (in_array('soc_voll', $ereignisse, true) && ((int) $st['LAEDT'] === 1 || $v_laedt === 1)) {
        $dazu('ladeziel', sprintf(mg_t('ANSAGEMG.S_LADEZIEL'), $wagen, (int) round($soc)));
    }
    if (in_array('ladung_ende', $ereignisse, true)) {
        if ($bekannt && $soc < $ziel - 1) {
            $dazu('ladung_abbruch', sprintf(mg_t('ANSAGEMG.S_LADUNG_ABBRUCH'), $wagen, (int) round($soc), (int) round($ziel)));
        } elseif ((int) $st['VOLL'] !== 1 || empty($haken['ladeziel'])) {   // sonst hat "Ladeziel erreicht" es schon gesagt
            $dazu('ladung_ende', $soc >= 0 ? sprintf(mg_t('ANSAGEMG.S_LADUNG_ENDE'), $wagen, (int) round($soc))
                                           : sprintf(mg_t('ANSAGEMG.S_LADUNG_ENDE_OHNE'), $wagen));
        }
    }
    if (in_array('fenster', $ereignisse, true)) { $dazu('fenster', sprintf(mg_t('ANSAGEMG.S_FENSTER'), $wagen)); }
    if (in_array('fehler', $ereignisse, true)) { $dazu('fehler', sprintf(mg_t('ANSAGEMG.S_FEHLER'), $wagen)); }
    if ($offen_faellig) { $dazu('unverschlossen', sprintf(mg_t('ANSAGEMG.S_UNVERSCHLOSSEN'), $wagen, MG_ANSAGE_OFFEN_MIN)); }
    if ($kabel) { $dazu('kabel_vergessen', sprintf(mg_t('ANSAGEMG.S_KABEL'), $wagen, (int) round($soc))); }
    return $aus;
}

/** Die Warteliste unter einer Dateisperre aendern: $fn(Liste) -> array(neue Liste, Ergebnis). */
function mg_ansage_warte($fn)
{
    $p = mg_paths();
    if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
    $h = meld_auf($p['tmp'] . '/ansage_warte.json');
    if ($h === null) { return null; }
    $alt = json_decode((string) stream_get_contents($h), true);
    list($neu, $erg) = call_user_func($fn, is_array($alt) ? $alt : array());
    meld_fuellen($h, $neu);
    fclose($h);
    return $erg;
}

/** 1.1.51: ein Ereignis ausserhalb der Ansage (heute notify_ext()) fuer die Meldung an SignalBot in die Warteliste - nur
 *  mit dem Haken dieses Anlasses; der Sender des Laufs (mg_ansage_starten()) schickt es. Rueckgabe 1 gelegt, 0 nicht. */
function mg_meld_legen($anlass, $schluessel, $text, $cfg = null)
{
    if ($cfg === null) { $cfg = mg_config(); }
    if (!meld_anlass_an(mg_meld_block($cfg), (string) $anlass)) { return 0; }
    $jetzt = time();
    mg_ansage_warte(function ($alt) use ($schluessel, $text, $jetzt) {
        $alt[] = array('schluessel' => (string) $schluessel, 'text' => (string) $text, 'zeit' => $jetzt, 'weg' => 'm');
        return array(array_slice($alt, -50), null);
    });
    return 1;
}

/** Der Teil des Minutenlaufs: Anlaesse dieses Fahrzeugs in die Warteliste. Spricht nicht, wartet auf nichts. */
function mg_ansage_pruefen(array $ereignisse, array $st, $vorher, $nr, array $cfg, $wagen, $jetzt = null, $kabel = false)
{
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    /* 1.1.51 (Signal-Welle): Ansage und Meldung an SignalBot je mit ihren eigenen Haken; jeder Eintrag traegt seinen Weg
     * ('weg' a|m), die Module trennen sie wieder. Ohne Ausgabeart und ohne Meldung wie bisher: nichts. */
    $wege = array('a' => ansage_hoerbar(mg_tts($cfg), mg_ansage_regeln($cfg), mg_ansage_k()) && isset($cfg['ansage_haken']) && is_array($cfg['ansage_haken']) ? $cfg['ansage_haken'] : array(),
                  'm' => mg_meld_aktiv($cfg) ? mg_meld_block($cfg)['haken'] : array());
    $will = function ($a) use ($wege) { return !empty($wege['a'][$a]) || !empty($wege['m'][$a]); };
    /* Fenster offen oder Befehlsfehler, waehrend kein Weg eingeschaltet war: nach dem Einschalten einmal. */
    $still = $alt_still = mg_merker_lesen('ansage_still' . (int) $nr . '.json');
    foreach (array('fenster', 'fehler') as $a) {
        $haelt = mg_ansage_haelt($a, $st);
        if ($haelt === 1 && $will($a) && !empty($still[$a])) { $ereignisse[] = $a; }
        if ($haelt === 1 && !$will($a)) { $still[$a] = 1; } elseif ($haelt !== null) { unset($still[$a]); }
    }
    if ($still !== $alt_still) { mg_merker_schreiben('ansage_still' . (int) $nr . '.json', $still); }
    $offen = mg_ansage_zeitgeber($will('unverschlossen') ? $st : array('ZU' => 1), $nr, $jetzt);     // ohne Haken faellt der Stand weg
    $l = array();
    foreach ($wege as $w => $haken) {
        foreach (mg_ansage_eintraege($ereignisse, $st, $vorher, $nr, $haken, $wagen, $offen, $kabel) as $e) { $l[] = $e + array('weg' => $w); }
    }
    $neu = array('unverschlossen' => $offen, 'kabel_vergessen' => $kabel, 'fenster' => in_array('fenster', $ereignisse, true), 'fehler' => in_array('fehler', $ereignisse, true));
    foreach ($neu as $a => $gelegt) {
        $haelt = mg_ansage_haelt($a, $st);
        if ($haelt === null) { continue; }
        if ($a === 'kabel_vergessen' && $haelt === 1 && !$gelegt && $will($a) && ansage_nachtruhe(mg_ansage_regeln($cfg), $jetzt)) { continue; }
        $nach = mg_meld_nachholen($a . ':' . (int) $nr, $will($a) ? ($gelegt ? 2 : $haelt) : 0, $jetzt);
        foreach ($wege as $w => $haken) {
            if (strpos($nach, $w) === false || empty($haken[$a])) { continue; }
            foreach (mg_ansage_eintraege(array($a), $st, $vorher, $nr, array($a => 1), $wagen, $a === 'unverschlossen', $a === 'kabel_vergessen') as $e) { $l[] = $e + array('weg' => $w); }
        }
    }
    if (!$l) { return 0; }
    mg_ansage_warte(function ($alt) use ($l, $jetzt) {
        foreach ($l as $e) { $alt[] = $e + array('zeit' => $jetzt); }
        return array(array_slice($alt, -50), null);
    });
    return count($l);
}

/**
 * Den abgekoppelten Sender starten, wenn etwas wartet - hoechstens einen, der Minutenlauf wartet nie. Die Schale schliesst
 * vor dem exec jede Deskriptor-Nummer ueber 2 (sonst erbte er cron.lock; wie mg_haus_abnehmer_starten()).
 * Rueckgabe: nichts | laeuft | gestartet | kein_start.
 */
function mg_ansage_starten($skript)
{
    $p = mg_paths();
    $w = $p['tmp'] . '/ansage_warte.json';
    clearstatcache(true, $w);
    if (!is_file($w) || filesize($w) < 3) { return 'nichts'; }
    $fh = @fopen($p['tmp'] . '/ansage_senden.lock', 'ce');
    if ($fh === false) { return 'kein_start'; }
    if (!flock($fh, LOCK_EX | LOCK_NB)) {
        fclose($fh);
        return 'laeuft';
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY)) ? PHP_BINARY : 'php';
    $befehl = 'for f in /proc/$$/fd/*; do n=${f##*/}; [ "$n" -gt 2 ] 2>/dev/null && eval "exec $n>&-"; done; '
            . 'exec ' . escapeshellarg($php) . ' ' . escapeshellarg($skript) . ' --ansage-senden';
    $aus = array();
    $rc = 1;
    @exec('bash -c ' . escapeshellarg($befehl) . ' </dev/null >/dev/null 2>&1 &', $aus, $rc);
    return $rc === 0 ? 'gestartet' : 'kein_start';
}

/**
 * Der Sender (cron.php --ansage-senden): eigene Sperre, nimmt die Warteliste und spricht nach den Regeln.
 * "kein Ziel eingerichtet" und "aus" hinterlassen keine Zeile; ein gescheitertes Ziel genau eine je Aenderung
 * (ab Werk EIN darf kein Protokoll vollaufen, etwa wenn der Music Server gerade aus ist).
 */
function mg_ansage_lauf($jetzt = null)
{
    $p = mg_paths();
    if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
    $fh = @fopen($p['tmp'] . '/ansage_senden.lock', 'ce');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) { return 'laeuft'; }
    $erg = 'nichts';
    $l = mg_ansage_warte(function ($alt) { return array(array(), $alt); });
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $frisch = array();
    foreach (is_array($l) ? $l : array() as $e) {
        if (is_array($e) && isset($e['zeit']) && $jetzt - (int) $e['zeit'] <= MG_ANSAGE_HOECHSTALTER) { $frisch[] = $e; }
    }
    if ($frisch) {
        mg_meld_senden($frisch, mg_config());
        mg_ansage_token_pflegen();
        $cfg = mg_config();
        $a = ansage_regel_sprechen($frisch, mg_tts($cfg), mg_ansage_regeln($cfg), mg_ansage_k());
        $erg = $a['regel'] !== '' ? $a['regel'] : 'gesprochen';
        if ($a['r'] !== null) {
            mg_log_if_changed('ansage_lage', $a['r']['stand'] === 0 ? ansage_kurz($a['r']) : 'gesprochen');
            if ($a['r']['stand'] === 1) { mg_log('Ansage: ' . ansage_regel_kurz($a)); }
        } elseif (!in_array($a['regel'], array('AUS', 'KEIN_ZIEL', 'KEIN_TEXT'), true)) {     // KEIN_TEXT: alles war nur fuer SignalBot
            mg_log('Ansage entfaellt: ' . ansage_regel_kurz($a));
        }
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    return $erg;
}

/**
 * Das Sprechtoken aus Alexa-NG und Chromecast4lox uebernehmen (Stamm 1.3.1, Entscheidung des Hausherrn 01.11.2026). Vom Minutenlauf und
 * vom Sender gerufen; liest zwei kleine Dateien und schreibt NUR bei einer Aenderung. Ein von Hand eingetragenes Token bleibt; der Vermerk
 * ansage_token_herkunft unterscheidet beide. Das Protokoll nennt die Art, nie das Token. Bei "aus" und bei einem ungueltigen Block geschieht nichts.
 */
function mg_ansage_token_pflegen($cfg = null)
{
    if ($cfg === null) { $cfg = mg_config(); }
    $her = isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array();
    list($neu, $her2, $g) = ansage_token_abgleich(mg_tts($cfg), $her, mg_ansage_k());
    if (!$g) { return false; }
    $cfg = mg_config();
    $cfg['tts'] = $neu;
    $cfg['ansage_token_herkunft'] = $her2;
    if (!mg_config_save($cfg)) {
        mg_log_if_changed('ansage_token', 'Sprechtoken liess sich nicht speichern; es gilt fuer diesen Lauf nur im Speicher.');
        return false;
    }
    mg_log('Sprechtoken aus dem Zielplugin gespeichert: ' . implode(', ', $g) . '.');
    return true;
}

/* ---------------- Kabel vergessen (1.1.31) ---------------- */

/** Der Fahrzeugstand gilt fuer die Warnung bis so viele Minuten: ein stehendes Auto wird selten gefragt, es meldet sich beim Abstellen. */
define('MG_KABEL_FRISCH_MIN', 720);

/**
 * Die Warnung "Kabel vergessen": zu Hause, Kabel nicht gesteckt, Akku unter der Schwelle, Stand frisch; abends (ab kabel_uhr) oder wenn
 * haus/abfahrt naht. Rein bis auf die Uhr im Argument. Unbekannt heisst nie warnen.
 *   - Hoechstens einmal je Standzeit und je Kalendertag. Die Standzeit endet mit: nicht mehr zu Hause, Fahrt oder Kabel gesteckt.
 *   - In der Nachtruhe geschieht nichts und nichts wird verbraucht: die Bedingung steht noch an. Abgestellt nach dem Abend, vor dem Ende der
 *     Nachtruhe: Die Warnung kommt am Morgen, wenn die Nachtruhe endet und das Kabel noch fehlt (bis 12 Uhr).
 * Rueckgabe array(faellig, neuer Merker).
 */
function mg_kabel_entscheiden(array $st, array $m, array $cfg, $abfahrt_in, $nacht, $nacht_bis, $jetzt)
{
    $zu = isset($st['ZUHAUSE']) ? (int) $st['ZUHAUSE'] : -1;
    $st_k = isset($st['STECKER']) ? (int) $st['STECKER'] : -1;
    if ($zu === 0 || $st_k === 1 || (isset($st['LAEUFT']) && (int) $st['LAEUFT'] === 1)) {
        $m['seit'] = 0;
        $m['gesagt'] = 0;
        return array(false, $m);
    }
    if ($zu !== 1 || $st_k !== 0) { return array(false, $m); }
    if (empty($m['seit'])) { $m['seit'] = (int) $jetzt; }
    $soc = isset($st['SOC']) ? (float) $st['SOC'] : -1;
    $fz = isset($st['FZALTER']) ? (float) $st['FZALTER'] : -1;
    if ($soc < 0 || $soc >= (float) $cfg['kabel_soc'] || $fz < 0 || $fz > MG_KABEL_FRISCH_MIN) { return array(false, $m); }
    if (!empty($m['gesagt']) || $nacht) { return array(false, $m); }
    $tag = date('Ymd', (int) $jetzt);
    if (isset($m['tag']) && (string) $m['tag'] === $tag) { return array(false, $m); }
    $hm = date('H:i', (int) $jetzt);
    $abends = $hm >= (string) $cfg['kabel_uhr'];
    $morgen = false;
    if (!$abends && $nacht_bis !== '' && $hm < '12:00') {
        $morgen = (int) $m['seit'] < strtotime(date('Y-m-d', (int) $jetzt) . ' ' . $nacht_bis);
    }
    $grenze = (int) $cfg['kabel_abfahrt_min'];
    $abfahrt = $grenze > 0 && $abfahrt_in !== null && (int) $abfahrt_in >= 1 && (int) $abfahrt_in <= $grenze;
    if (!$abends && !$morgen && !$abfahrt) { return array(false, $m); }
    $m['gesagt'] = 1;
    $m['tag'] = $tag;
    return array(true, $m);
}

/**
 * 1.1.50 (Entscheidung des Hausherrn 22.11.2026, Sprachmodul 1.5.0): Nachtruhe und ihr Ende fuer die Kabelwarnung, an Nicht-Schultagen mit dem
 * spaeteren Ende. Die Regeln fuer heute (ansage_regeln_heute_lesen(), hoechstens eine kurze Sitzung am Broker) werden nur am
 * Vormittag gefragt und nur, wenn die Warnung nach den Regeln fuer Schultage kaeme oder mit einem spaeteren Ende bis 12 Uhr
 * kaeme ($warnt(nacht, bis) -> bool); sonst bleiben die Regeln, wie sie sind. $merk haelt die Antwort fuer weitere Fahrzeuge
 * desselben Laufs. Rueckgabe array(nacht, bis); bis '' ohne Nachtruhe.
 */
function mg_kabel_ruhe_heute(array $r, $jetzt, array $k, $warnt, &$merk = null)
{
    $jetzt = (int) $jetzt;
    $nacht = ansage_nachtruhe($r, $jetzt);
    $bis = empty($r['nachtruhe']) ? '' : (string) $r['bis'];
    if ($bis === '' || $nacht || !function_exists('ansage_regeln_heute_lesen') || date('H:i', $jetzt) >= '12:00') { return array($nacht, $bis); }
    if (!is_array($merk)) {
        if (!call_user_func($warnt, false, $bis) && !call_user_func($warnt, false, '12:00')) { return array($nacht, $bis); }
        list($merk) = ansage_regeln_heute_lesen($r, $k + array('jetzt' => function () use ($jetzt) { return $jetzt; }));
    }
    return array(ansage_nachtruhe($merk, $jetzt), (string) $merk['bis']);
}

/** Der Teil des Minutenlaufs: Merker lesen, entscheiden, nur bei einer Aenderung schreiben. Ohne einen Haken faellt der Merker weg. */
function mg_kabel_pruefen(array $st, $nr, array $cfg, $jetzt = null)
{
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $haken = !empty($cfg['notify']['kabel_vergessen']) || (!empty($cfg['ansage_haken']['kabel_vergessen']) && ansage_hoerbar(mg_tts($cfg), mg_ansage_regeln($cfg), mg_ansage_k()))
        || meld_anlass_an(mg_meld_block($cfg), 'kabel_vergessen');     // 1.1.51: statt signal_kabel
    $name = 'kabel' . (int) $nr . '.json';
    $m = mg_merker_lesen($name);
    if (!$haken) {
        if ($m) { mg_merker_schreiben($name, array()); }
        return false;
    }
    $in = null;
    if (!empty($cfg['haus_abfahrt_ein'])) {
        $c = mg_haus_quellen();
        if (mg_haus_frisch($c, 'abfahrt', $jetzt)) {
            $v = trim(mg_haus_wert($c, 'abfahrt', 'haus/abfahrt/in_min'));
            if (preg_match('/^[0-9]{1,6}\z/', $v)) { $in = (int) $v; }
        }
    }
    $r = mg_ansage_regeln($cfg);
    /* 1.1.50: Nachtruhe und ihr Ende mit den Regeln fuer heute (an Nicht-Schultagen spaeter). */
    $warnt = function ($n, $b) use ($st, $m, $cfg, $in, $jetzt) { list($f) = mg_kabel_entscheiden($st, $m, $cfg, $in, $n, $b, $jetzt); return $f; };
    list($nacht, $bis) = mg_kabel_ruhe_heute($r, $jetzt, mg_ansage_k(), $warnt);
    list($faellig, $neu) = mg_kabel_entscheiden($st, $m, $cfg, $in, $nacht, $bis, $jetzt);
    if ($neu !== $m && !mg_merker_schreiben($name, $neu)) { return false; }
    return $faellig;
}

/** 1.1.51 (Entscheidung des Hausherrn 24.11.2026, F1 "Abloesen"): der Block 'meldung' aus dem bisherigen Haken
 *  signal_kabel - nur fuer eine Datei, die noch keinen Block traegt und signal_kabel gesetzt hat: an, gemeldet wird
 *  wie bisher nur "Kabel vergessen". Sonst null (dann gilt die Vorgabe: aus). */
function mg_meld_aus_bestand($datei)
{
    if (!is_array($datei) || array_key_exists('meldung', $datei) || empty($datei['signal_kabel'])) { return null; }
    $h = array();
    foreach (array_keys(mg_meld_anlaesse()) as $a) { $h[$a] = $a === 'kabel_vergessen' ? 1 : 0; }
    return array('ein' => 1, 'haken' => $h, 'sperre_min' => defined('MELD_SPERRE_VORGABE') ? MELD_SPERRE_VORGABE : 60);
}

/* 1.1.51: mg_signal_senden() (Thema <praefix>/befehl/plugin/<ordner>) entfaellt - abgeloest durch das gemeinsame Modul. */

/* ---------------- Vorklimatisierung: Mindest-Akku (1.1.31) ---------------- */

/** Warum diese Abfahrt nicht klimatisiert wird: '' (doch), 'akku', 'kabel'. Unbekannt sperrt nicht. Rein. */
function mg_vorklima_sperre(array $cfg, array $st)
{
    $g = isset($cfg['vorklima_min_soc']) ? (float) $cfg['vorklima_min_soc'] : 0;
    $soc = isset($st['SOC']) ? (float) $st['SOC'] : -1;
    if ($g > 0 && $soc >= 0 && $soc < $g) { return 'akku'; }
    if (!empty($cfg['vorklima_nur_kabel']) && isset($st['STECKER']) && (int) $st['STECKER'] === 0) { return 'kabel'; }
    return '';
}

/* ---------------- Sammelthemen haus/fahrzeug/<name>/... (1.1.31, Regeln/07) ---------------- */

/** <name> nach der gemeinsamen Namensregel (Regeln/07 Nr. 15, Entscheidung des Hausherrn 22.11.2026), wie
 * ew_haus_name() (Ecowitt-Weiche), hausName() (Zigbee2MqttNG) und klima_name() (BLE-Scanner NG): klein, ae/oe/ue/ss,
 * jede Folge anderer Zeichen ausser a-z, 0-9, _ und - wird ein _, _ am Rand faellt weg, hoechstens 40 Zeichen
 * (danach rechts kein _);
 *  reserviert: zaehler, anbieter. Ohne brauchbaren Namen mg<n>. Rein. Bis 1.1.48: mg_haus_fahrzeug_name_alt(). */
function mg_haus_fahrzeug_name($name, $nr)
{
    $s = str_replace(array("\u{00E4}", "\u{00F6}", "\u{00FC}", "\u{00DF}", "\u{00C4}", "\u{00D6}", "\u{00DC}"),
                     array('ae', 'oe', 'ue', 'ss', 'ae', 'oe', 'ue'), (string) $name);
    $s = preg_replace('/[^a-z0-9_-]+/', '_', strtolower($s));
    $s = rtrim(substr(trim((string) $s, '_'), 0, 40), '_');
    if ($s === '' || $s === 'zaehler' || $s === 'anbieter') { return 'mg' . (int) $nr; }
    return $s;
}

/** Der <name> nach der Regel bis 1.1.48 (jedes Zeichen einzeln zu _, am Rand nichts entfernt) - nur fuer mg_hf_altstamm(). Rein. */
function mg_haus_fahrzeug_name_alt($name, $nr)
{
    $s = strtr((string) $name, array('Ä' => 'ae', 'Ö' => 'oe', 'Ü' => 'ue', 'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss'));
    $s = substr((string) preg_replace('/[^a-z0-9_\-]/', '_', strtolower($s)), 0, 40);
    if (trim($s, '_') === '' || $s === 'zaehler' || $s === 'anbieter') { return 'mg' . (int) $nr; }
    return $s;
}

/** 22.11.2026 (gemeinsame Namensregel): der Stamm, unter dem dieses Plugin bis 1.1.48 das Fahrzeug $nr gemeldet haben
 *  kann, wenn der alte Name anders lautet und kein aktueller Stamm ist; sonst ''. Gebraucht nur ohne Merker (er liegt
 *  unter /tmp und faellt beim Neustart weg). Rein bis auf die Konfiguration als Argument. */
function mg_hf_altstamm(array $cfg, $nr, $stamm)
{
    $alt = array();
    foreach (mg_fahrzeuge($cfg) as $k => $fz) {
        $n = mg_haus_fahrzeug_name_alt($fz['name'], $k);
        $alt[$k] = in_array($n, $alt, true) ? substr($n, 0, 36) . '_' . (int) $k : $n;
    }
    if (!isset($alt[$nr])) { return ''; }
    $s = 'haus/fahrzeug/' . $alt[$nr];
    if ($s === $stamm) { return ''; }
    foreach (mg_haus_fahrzeug_namen($cfg) as $n) { if ('haus/fahrzeug/' . $n === $s) { return ''; } }
    return $s;
}

/** Nr => <name>, je Fahrzeug eindeutig (ein doppelter Name bekommt _<n>). */
function mg_haus_fahrzeug_namen(array $cfg)
{
    $aus = array();
    foreach (mg_fahrzeuge($cfg) as $nr => $fz) {
        $n = mg_haus_fahrzeug_name($fz['name'], $nr);
        $aus[$nr] = in_array($n, $aus, true) ? rtrim(substr($n, 0, 36), '_') . '_' . (int) $nr : $n;
    }
    return $aus;
}

/** Die retained Zustaende; ohne Aussage '-' (Entscheidung Nr. 5, nie 0 und nie leer). Fahrzeugstand unbekannt oder aelter als 6 h: alle '-' (1.1.33). Rein. */
function mg_haus_fahrzeug_werte(array $st)
{
    if (!isset($st['FZALTER']) || !is_numeric($st['FZALTER']) || (float) $st['FZALTER'] < 0 || (float) $st['FZALTER'] > MG_HF_ALT_MIN) {
        return array('soc' => '-', 'reichweite_km' => '-', 'kabel' => '-', 'laedt' => '-', 'zuhause' => '-');
    }
    $bool = function ($k) use ($st) { return (isset($st[$k]) && ((int) $st[$k] === 0 || (int) $st[$k] === 1)) ? (string) (int) $st[$k] : '-'; };
    $zahl = function ($k, $st2) { return (isset($st2[$k]) && is_numeric($st2[$k]) && (float) $st2[$k] >= 0) ? (string) round((float) $st2[$k], 1) : '-'; };
    return array('soc' => $zahl('SOC', $st), 'reichweite_km' => $zahl('REICHWEITE', $st), 'kabel' => $bool('STECKER'),
                 'laedt' => $bool('LAEDT'), 'zuhause' => $bool('ZUHAUSE'));
}

/** Eine Befehlsdatei mit mosquitto_pub-Zeilen ausfuehren (Argumente durch mg_shell_arg()). True bei rc 0. */
function mg_haus_fahrzeug_lauf($zeilen)
{
    $p = mg_paths();
    if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
    $tmp = $p['tmp'] . '/haus_fz.' . getmypid() . '.' . mt_rand(1000, 9999) . '.sh';
    if (!mg_write_atomic($tmp, $zeilen, 0600)) { return false; }
    $out = array();
    $rc = 1;
    /* 1.1.33: feste Frist. Ein haengendes mosquitto_pub hielte sonst den Minutenlauf und mit ihm cron.lock fest. */
    $to = array();
    @exec('command -v timeout 2>/dev/null', $to);
    $vor = !empty($to[0]) ? escapeshellarg(trim($to[0])) . ' -k 5 30 ' : '';
    @exec($vor . 'sh ' . escapeshellarg($tmp) . ' 2>&1', $out, $rc);
    if (is_file($tmp)) { @unlink($tmp); }
    if ($rc !== 0) { mg_log_if_changed('haus_fahrzeug', 'haus/fahrzeug nicht gesendet: ' . trim(implode(' ', array_slice($out, 0, 2)))); }
    return $rc === 0;
}

/** Die Zeile fuer ein Thema: retained mit Wert, leer zum Abraeumen, ohne -r fuer den Zaehler. */
function mg_haus_fahrzeug_zeile($thema, $wert, $retain)
{
    return mg_broker_umgebung() . 'mosquitto_pub' . mg_broker_args() . ($retain ? ' -r' : '') . ' -t ' . mg_shell_arg($thema)
         . ($wert === '' ? " -m ''" : ' -m ' . mg_shell_arg($wert)) . " || exit 1\n";
}

/**
 * Im Minutenlauf je Fahrzeug: Zustaende bei einer Aenderung und alle 30 Minuten voll, der Zaehler in jedem Lauf (nie retained). Direkt an den Broker,
 * nicht ueber den UDP-Eingang (Regeln/07, "Technik"). Schweigt der Lauf (kein Einlesen), schweigt der Zaehler: Das ist die Aussage.
 * Haken aus: einmal abraeumen. Name geaendert: den alten Stamm abraeumen.
 */
function mg_haus_fahrzeug_senden($nr, array $st, array $cfg)
{
    if (!mg_has_mosquitto()) { return 0; }
    $f = mg_paths()['tmp'] . '/haus_fahrzeug' . (int) $nr . '.json';
    $m = mg_json_lesen($f);
    if (empty($cfg['haus_fahrzeug_ein'])) {
        if (is_file($f)) {
            list($rc) = mg_haus_fahrzeug_leeren($cfg);
            if ($rc === 0) { @unlink($f); }
        }
        return 0;
    }
    $namen = mg_haus_fahrzeug_namen($cfg);
    if (!isset($namen[$nr])) { return 0; }
    $stamm = 'haus/fahrzeug/' . $namen[$nr];
    $werte = mg_haus_fahrzeug_werte($st);
    $zeilen = '';
    /* 1.1.33: Ein Stamm mit fremdem Zaehler gehoert auch einer anderen Linie: Er bleibt stehen. */
    if (isset($m['stamm']) && is_string($m['stamm']) && $m['stamm'] !== $stamm && strpos($m['stamm'], 'haus/fahrzeug/') === 0 && !isset(mg_hf_fremd_lesen()[$m['stamm']])) {
        foreach (array_keys($werte) as $n) { $zeilen .= mg_haus_fahrzeug_zeile($m['stamm'] . '/' . $n, '', true); }
    }
    /* 22.11.2026 (gemeinsame Namensregel): ohne Merker einmal den Stamm nach der Namensregel bis 1.1.48 leeren. */
    if (!isset($m['stamm'])) {
        $s_alt = mg_hf_altstamm($cfg, $nr, $stamm);
        if ($s_alt !== '' && !isset(mg_hf_fremd_lesen()[$s_alt])) {
            foreach (array_keys($werte) as $n) { $zeilen .= mg_haus_fahrzeug_zeile($s_alt . '/' . $n, '', true); }
        }
    }
    $jetzt = time();
    $voll = !isset($m['zeit'], $m['werte'], $m['stamm']) || $m['stamm'] !== $stamm || $jetzt - (int) $m['zeit'] > 1800;
    foreach ($werte as $n => $w) {
        if ($voll || !isset($m['werte'][$n]) || (string) $m['werte'][$n] !== $w) {
            $zeilen .= mg_haus_fahrzeug_zeile($stamm . '/' . $n, $w, true);
        }
    }
    $zeilen .= mg_haus_fahrzeug_zeile($stamm . '/zaehler', (string) max(0, mg_laufzaehler()), false);
    if (!mg_haus_fahrzeug_lauf($zeilen)) { return 0; }
    mg_log_if_changed('haus_fahrzeug', 'haus/fahrzeug wird gesendet.');
    if ($voll || (isset($m['werte']) && $m['werte'] !== $werte)) {
        mg_write_json($f, array('stamm' => $stamm, 'zeit' => $voll ? $jetzt : (int) $m['zeit'], 'werte' => $werte), 0600);
    }
    return 1;
}

/* ---------------- 1.1.33: Stand und fremder Zaehler (Form Renault NG 2.1.25) ---------------- */

if (!defined('MG_HF_ALT_MIN')) { define('MG_HF_ALT_MIN', 360); }      // Fahrzeugstand aelter als 6 h: ohne Aussage
if (!defined('MG_HF_LAUSCH_S')) { define('MG_HF_LAUSCH_S', 62); }     // laenger als ein Minutentakt jeder Linie

/** Der Merker des Stundenlaufs: Stamm => Zeit der ersten Beobachtung. Liegt im Datenordner, damit ein Neustart die Warnung nicht loescht. */
function mg_hf_fremd_datei()
{
    return mg_paths()['datadir'] . '/haus_fahrzeug_fremd.json';
}

/** Die Staemme mit fremdem Zaehler aus dem Stundenlauf; nur, was die Namensregel zulaesst. */
function mg_hf_fremd_lesen()
{
    $aus = array();
    foreach (mg_json_lesen(mg_hf_fremd_datei()) as $s => $t) {
        if (is_string($s) && preg_match('#^haus/fahrzeug/[a-z0-9_\-]{1,40}$#', $s)) { $aus[$s] = $t; }
    }
    return $aus;
}

/** Alle Staemme dieses Plugins: aus den Fahrzeugnamen und aus den Merkern des Minutenlaufs (ein gerade geaenderter Name steht nur dort). */
function mg_hf_staemme(array $c)
{
    $aus = array();
    foreach (mg_haus_fahrzeug_namen($c) as $n) { $aus['haus/fahrzeug/' . $n] = true; }
    foreach (glob(mg_paths()['tmp'] . '/haus_fahrzeug*.json') ?: array() as $d) {
        $m = mg_json_lesen($d);
        if (isset($m['stamm']) && is_string($m['stamm']) && strpos($m['stamm'], 'haus/fahrzeug/') === 0) { $aus[$m['stamm']] = true; }
    }
    return array_keys($aus);
}

/**
 * Ist dieser Zaehlerwert der eigene? Der Zaehler dieser Linie ist der Laufzaehler (0...999, mg_laufzaehler()): eigen ist, was vom Stand beim Hoerbeginn ($von) bis zum Stand jetzt ($bis)
 * gelaufen sein kann, zwei Laeufe Spielraum davor (ein Lauf, der noch sendet) und einer danach. Rein.
 */
function mg_hf_zaehler_eigen($wert, $von, $bis)
{
    $wert = (int) $wert;
    $von = (int) $von;
    $bis = (int) $bis;
    if ($von < 0 && $bis < 0) { return false; }
    if ($von < 0) { $von = $bis; }
    if ($bis < 0) { $bis = $von; }
    $spanne = (($bis - $von) % 1000 + 1000) % 1000;
    for ($i = -2; $i <= $spanne + 1; $i++) {
        if ((($von + $i) % 1000 + 1000) % 1000 === $wert) { return true; }
    }
    return false;
}

/**
 * Hoert $sek Sekunden auf <stamm>/zaehler. Ein Wert ausserhalb des eigenen Laufzaehlers heisst: Unter diesem Stamm sendet noch eine andere Linie. Eigene kleine MQTT-Sitzung wie mg_mqtt_rueckfrage(),
 * kein Kindprozess, feste Frist. Rueckgabe array(ok, Liste der Staemme). ok ist nur wahr, wenn die Sitzung die ganze Zeit stand: Ein abgebrochenes Hoeren sagt nichts und nimmt keine Warnung zurueck.
 */
function mg_hf_fremde(array $staemme, $sek)
{
    if (!$staemme) { return array(false, array()); }
    $z = mg_broker_zugang();
    $host = trim((string) $z['host']);
    if ($host === '' || $host === 'localhost') { $host = '127.0.0.1'; }
    $port = (int) $z['port'];
    if ($port <= 0 || $port > 65535) { $port = 1883; }
    $ziel = (strpos($host, ':') !== false) ? '[' . $host . ']' : $host;
    $errno = 0;
    $errstr = '';
    $s = @stream_socket_client('tcp://' . $ziel . ':' . $port, $errno, $errstr, 2);
    if (!$s) { return array(false, array()); }
    $zk = function ($t) { return pack('n', strlen($t)) . $t; };
    $lang = function ($n) {
        $o = '';
        do {
            $b = $n % 128;
            $n = intdiv($n, 128);
            if ($n > 0) { $b |= 128; }
            $o .= chr($b);
        } while ($n > 0);
        return $o;
    };
    $flags = 0x02;
    $nutz = $zk('mgfremd' . getmypid() . mt_rand(100, 999));
    if ((string) $z['user'] !== '') {
        $flags |= 0x80;
        if ((string) $z['pass'] !== '') { $flags |= 0x40; }
        $nutz .= $zk((string) $z['user']);
        if ((string) $z['pass'] !== '') { $nutz .= $zk((string) $z['pass']); }
    }
    $kopf = $zk('MQTT') . chr(4) . chr($flags) . pack('n', 120);
    @fwrite($s, chr(0x10) . $lang(strlen($kopf . $nutz)) . $kopf . $nutz);
    stream_set_blocking($s, false);
    $von = mg_laufzaehler();
    $bis = microtime(true) + 3.0;
    $puffer = '';
    $verbunden = false;
    $abbruch = false;
    $fremd = array();
    while (microtime(true) < $bis) {
        $r = array($s);
        $w = null;
        $e = null;
        if (@stream_select($r, $w, $e, 0, 200000) === false) { $abbruch = true; break; }
        $t = @fread($s, 65536);
        if ($t !== false && $t !== '') { $puffer .= $t; }
        elseif (feof($s)) { $abbruch = true; break; }
        while (strlen($puffer) >= 2) {
            $n = 0; $m = 1; $i = 1; $voll = false;
            while ($i < strlen($puffer) && $i <= 4) {
                $b = ord($puffer[$i]);
                $n += ($b & 127) * $m;
                $m *= 128;
                $i++;
                if (!($b & 128)) { $voll = true; break; }
            }
            if (!$voll || strlen($puffer) < $i + $n) { break; }
            $kb = ord($puffer[0]);
            $rumpf = (string) substr($puffer, $i, $n);
            $puffer = (string) substr($puffer, $i + $n);
            $art = $kb >> 4;
            if ($art === 2) {
                if (strlen($rumpf) < 2 || ord($rumpf[1]) !== 0) { fclose($s); return array(false, array()); }
                $verbunden = true;
                $bis = microtime(true) + (float) $sek;
                $sub = pack('n', 1);
                foreach ($staemme as $st) { $sub .= $zk($st . '/zaehler') . chr(0); }
                @fwrite($s, chr(0x82) . $lang(strlen($sub)) . $sub);
            } elseif ($art === 9) {
                for ($k = 2; $k < strlen($rumpf); $k++) {
                    if (ord($rumpf[$k]) >= 0x80) { fclose($s); return array(false, array()); }
                }
            } elseif ($art === 3 && !($kb & 1) && strlen($rumpf) >= 2) {
                $tl = unpack('n', substr($rumpf, 0, 2));
                $thema = (string) substr($rumpf, 2, $tl[1]);
                $wert = (string) substr($rumpf, 2 + $tl[1] + ((($kb >> 1) & 3) > 0 ? 2 : 0));
                $st = (string) substr($thema, 0, -strlen('/zaehler'));
                if (!in_array($st, $staemme, true) || in_array($st, $fremd, true) || !preg_match('/^[0-9]{1,3}$/', $wert)) { continue; }
                if (!mg_hf_zaehler_eigen($wert, $von, mg_laufzaehler())) { $fremd[] = $st; }
            }
        }
    }
    @fwrite($s, chr(0xE0) . chr(0));
    fclose($s);
    return array($verbunden && !$abbruch, $fremd);
}

/** Der Stundenlauf (bin/cron.php --hf-lauschen, abgekoppelt, hoechstens einer, bis 65 s). Das Ergebnis liest der Reiter Test; ein sauberer Lauf nimmt den Vermerk zurueck. Rueckgabe Zahl der fremden Staemme, -1 = keine Aussage. */
function mg_hf_lausch_lauf($sek = MG_HF_LAUSCH_S)
{
    $pf = mg_paths();
    if (!is_dir($pf['tmp'])) { @mkdir($pf['tmp'], 0775, true); }
    $fh = @fopen($pf['tmp'] . '/hf_lauschen.lock', 'ce');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) { return -1; }
    $aus = -1;
    list($ok, $fremd) = mg_hf_fremde(mg_hf_staemme(mg_config()), $sek);
    if ($ok && !mg_upgrade_marke_liegt()) {
        $alt = mg_hf_fremd_lesen();
        $neu = array();
        foreach ($fremd as $st) {
            $neu[$st] = isset($alt[$st]) ? $alt[$st] : time();
            if (!isset($alt[$st])) { mg_log($st . ': hier sendet auch eine andere Linie (fremder Zaehler). Bitte einem Fahrzeug einen anderen Namen geben.'); }
        }
        foreach (array_keys(array_diff_key($alt, $neu)) as $st) { mg_log($st . ': kein fremder Zaehler mehr.'); }
        if ($neu || $alt) { mg_write_json(mg_hf_fremd_datei(), $neu); }
        $aus = count($fremd);
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    return $aus;
}

/** Einmal je Stunde (Minute 7) den Stundenlauf starten, abgekoppelt und ohne geerbte Deskriptoren (cron.lock): Der Minutenlauf wartet nicht. Rueckgabe aus | nicht_jetzt | laeuft | gestartet | kein_start. */
function mg_hf_lauschen_starten(array $c, $skript, $jetzt = null)
{
    if (empty($c['haus_fahrzeug_ein']) || !mg_haus_fahrzeug_namen($c)) { return 'aus'; }
    $jetzt = ($jetzt === null) ? time() : (int) $jetzt;
    if ((int) floor($jetzt / 60) % 60 !== 7) { return 'nicht_jetzt'; }
    $pf = mg_paths();
    if (!is_dir($pf['tmp'])) { @mkdir($pf['tmp'], 0775, true); }
    $fh = @fopen($pf['tmp'] . '/hf_lauschen.lock', 'ce');
    if ($fh === false) { return 'kein_start'; }
    if (!flock($fh, LOCK_EX | LOCK_NB)) {
        fclose($fh);
        return 'laeuft';
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY)) ? PHP_BINARY : 'php';
    $befehl = 'for f in /proc/$$/fd/*; do n=${f##*/}; [ "$n" -gt 2 ] 2>/dev/null && eval "exec $n>&-"; done; '
            . 'exec ' . escapeshellarg($php) . ' ' . escapeshellarg($skript) . ' --hf-lauschen';
    $aus = array();
    $rc = 1;
    @exec('bash -c ' . escapeshellarg($befehl) . ' </dev/null >/dev/null 2>&1 &', $aus, $rc);
    return $rc === 0 ? 'gestartet' : 'kein_start';
}

/**
 * Die retained Sammelthemen abraeumen und nachlesen. Rueckgabe array(rc, Zeilen).
 * $sek 0 (Haken aus, aus dem Minutenlauf): ein Stamm mit fremdem Zaehler laut Stundenlauf bleibt stehen. $sek > 0 (Deinstallation): steht nichts da, wird nicht gewartet; sonst $sek Sekunden auf fremde Zaehler
 * hoeren (1.1.33). Unter so einem Stamm sendet noch eine andere Linie, und ihre Themen bleiben stehen; laesst sich nicht hoeren, gilt der Vermerk des Stundenlaufs.
 */
function mg_haus_fahrzeug_leeren($cfg = null, $sek = 0)
{
    if ($cfg === null) { $cfg = mg_config(); }
    if (!mg_has_mosquitto()) { return array(1, array('<WARNING> mosquitto_pub fehlt - haus/fahrzeug bleibt im Broker.')); }
    $staemme = mg_hf_staemme($cfg);
    if (!$staemme) { return array(0, array('<OK> Kein Fahrzeug eingetragen - unter haus/fahrzeug ist nichts abzuraeumen.')); }
    $felder = array_keys(mg_haus_fahrzeug_werte(array()));
    $vorweg = array();
    if ((int) $sek > 0) {
        $alle = array();
        foreach ($staemme as $s) {
            foreach ($felder as $n) { $alle[] = $s . '/' . $n; }
        }
        $g = mg_mqtt_rueckfrage($alle);
        if ($g['lage'] !== 'ok') { return array(1, array('<WARNING> Der Broker war nicht zu erreichen - unter haus/fahrzeug kann noch etwas stehen.')); }
        $da = array();
        foreach ($staemme as $s) {
            foreach (array_keys($g['behalten']) as $t) {
                if (strpos($t, $s . '/') === 0 && !in_array($s, $da, true)) { $da[] = $s; }
            }
        }
        if (!$da) { return array(0, array('<INFO> Unter haus/fahrzeug steht nichts von diesem Plugin - nachgemessen.')); }
        list($ok, $fremd) = mg_hf_fremde($da, (int) $sek);
        if (!$ok) { $fremd = array_values(array_unique(array_merge($fremd, array_intersect($da, array_keys(mg_hf_fremd_lesen()))))); }
        foreach ($fremd as $s) { $vorweg[] = '<WARNING> Unter ' . $s . '/ sendet noch eine andere Linie (fremder Zaehler) - diese Themen bleiben stehen.'; }
        $staemme = array_values(array_diff($da, $fremd));
    } else {
        $staemme = array_values(array_diff($staemme, array_keys(mg_hf_fremd_lesen())));
    }
    if (!$staemme) { return array(0, $vorweg); }
    $themen = array();
    $zeilen = '';
    foreach ($staemme as $s) {
        foreach ($felder as $n) {
            $themen[] = $s . '/' . $n;
            $zeilen .= mg_haus_fahrzeug_zeile($s . '/' . $n, '', true);
        }
    }
    if (!mg_haus_fahrzeug_lauf($zeilen)) { return array(1, array_merge($vorweg, array('<WARNING> haus/fahrzeug liess sich nicht abraeumen.'))); }
    usleep(300000);
    $g = mg_mqtt_rueckfrage($themen);
    if ($g['lage'] !== 'ok') { return array(1, array_merge($vorweg, array('<WARNING> haus/fahrzeug leer gesendet; das Nachlesen gelang nicht - nicht nachpruefbar.'))); }
    $rest = array_intersect($themen, array_keys($g['behalten']));
    if ($rest) { return array(1, array_merge($vorweg, array('<WARNING> ' . count($rest) . ' Themen unter haus/fahrzeug stehen weiter im Broker.'))); }
    return array(0, array_merge($vorweg, array('<OK> ' . count($themen) . ' Themen unter haus/fahrzeug geleert (vom Broker bestaetigt).')));
}

/**
 * Ein Kind abwarten, ohne dass proc_close() haengen kann: hoechstens $warten Sekunden ungestoert, SIGTERM, hoechstens $frist, SIGKILL, erst dann proc_close().
 * Rueckgabe: der Rueckgabewert, 124 nach Ablauf. Nach proc_get_status() liefert proc_close() unter PHP 7.4 -1 (gemessen 01.11.2026): darum merkt sich der Helfer den Wert selbst.
 */
function mg_proc_abwarten($pr, $warten, $frist = 2.0)
{
    $stufe = 0;
    $bis = microtime(true) + max(0.0, (float) $warten);
    $schlaf = 2000;
    while (true) {
        $s = @proc_get_status($pr);
        if (!is_array($s) || empty($s['running'])) {
            $rc = is_array($s) && isset($s['exitcode']) ? (int) $s['exitcode'] : -1;
            if (is_array($s) && !empty($s['signaled'])) { $rc = 128 + (int) $s['termsig']; }
            @proc_close($pr);
            return $stufe > 0 ? 124 : $rc;
        }
        if (microtime(true) >= $bis) {
            if ($stufe === 1) {
                @proc_terminate($pr, 9);
                @proc_close($pr);
                return 124;
            }
            @proc_terminate($pr, 15);
            $stufe = 1;
            $bis = microtime(true) + (float) $frist;
        }
        usleep($schlaf);
        $schlaf = min(50000, $schlaf * 2);
    }
}

/** Rohre lesen, bis alle zu sind oder die Frist ablaeuft (bis 1.1.31 stream_get_contents ohne Frist). Rueckgabe: je Rohr der Text. */
function mg_rohre_lesen(array $rohre, $frist)
{
    $aus = array();
    foreach ($rohre as $i => $h) { @stream_set_blocking($h, false); $aus[$i] = ''; }
    $offen = $rohre;
    $bis = microtime(true) + (float) $frist;
    while ($offen && microtime(true) < $bis) {
        $r = $offen;
        $w = null;
        $e = null;
        if (@stream_select($r, $w, $e, 0, 200000) === false) { break; }
        foreach ($offen as $i => $h) {
            $t = @fread($h, 65536);
            if ($t !== false && $t !== '' && strlen($aus[$i]) < 1048576) { $aus[$i] .= $t; }
            if (feof($h)) { unset($offen[$i]); }
        }
    }
    return $aus;
}

/* ---------------- Meldungen ---------------- */

function mg_meldungsdatei($nr = 1)
{
    return mg_paths()['tmp'] . '/meldung' . (int) $nr . '.json';
}

function mg_push_active($nr = 1)
{
    $cfg = mg_config();
    if (empty($cfg['notify']['push'])) {
        return 0;
    }
    $m = mg_json_lesen(mg_meldungsdatei($nr));
    if (empty($m['zeit'])) {
        return 0;
    }
    $min = max(1, (int) $cfg['notify']['push_minutes']);
    return (time() - strtotime($m['zeit'])) < $min * 60 ? 1 : 0;
}

function mg_push_text($nr = 1)
{
    $m = mg_json_lesen(mg_meldungsdatei($nr));
    return !empty($m['text']) ? (string) $m['text'] : '';
}

function mg_ptest_ausloesen()
{
    $p = mg_paths();
    @mkdir($p['tmp'], 0775, true);
    return mg_write_atomic($p['tmp'] . '/ptest', (string) time());
}

function mg_ptest_active()
{
    $f = mg_paths()['tmp'] . '/ptest';
    if (!is_file($f)) {
        return 0;
    }
    if (time() - (int) file_get_contents($f) > 300) {
        @unlink($f);
        return 0;
    }
    return 1;
}

/**
 * Ereignisse erkennen (wird vom Cron nach jeder Momentaufnahme aufgerufen).
 *
 * Jeder Zweig prueft ausdruecklich auf "bekannt". Bis 1.0.8 fiel der
 * Ladeziel-Zweig auf 0 zurueck, wenn das Zielthema einmal fehlte - "Ziel
 * unbekannt" und "Ziel nicht erreicht" waren ununterscheidbar, und beim
 * naechsten vollstaendigen Durchgang stieg die Flanke ein zweites Mal.
 * Gemessen ueber fuenf Durchgaenge: Meldung in Durchgang 2 und noch einmal
 * in Durchgang 5.
 */
function mg_check_events($st, $nr = 1)
{
    $cfg = mg_config();
    $p = mg_paths();
    if (!is_dir($p['tmp'])) {
        @mkdir($p['tmp'], 0775, true);
    }
    $vf = $p['tmp'] . '/vorher' . (int) $nr . '.json';
    $vorher = mg_json_lesen($vf);
    $melden = '';
    $n = $cfg['notify'];
    $fz = mg_fahrzeuge($cfg);
    $wagen = isset($fz[(int) $nr]) ? $fz[(int) $nr]['name'] : ('MG ' . (int) $nr);

    /* 1.1.31 (Plan Sprachansagen): bis 1.1.30 eine elseif-Kette - je Durchgang nur EINE Meldung, gleichzeitige Ereignisse gingen
     * verloren (Kabel ab und Ladeziel im selben Lauf: das Kabel fehlte). Jetzt alle, in einem Text. */
    /* Verriegelung, Fenster und Befehlsfehler gegen den letzten bekannten Stand: ueber Neustart und Luecken hinweg. */
    $zuletzt = $alt_zuletzt = mg_merker_lesen('zustand' . (int) $nr . '.json');
    $ereignisse = $vorher || $zuletzt ? mg_ereignisse($st, $zuletzt + $vorher) : array();
    foreach (array('ZU', 'FENSTEROFFEN', 'FEHLER') as $k) {
        if ((int) $st[$k] >= 0) { $zuletzt[$k] = (int) ($st[$k] > 0); }
    }
    if ($zuletzt !== $alt_zuletzt) { mg_merker_schreiben('zustand' . (int) $nr . '.json', $zuletzt); }
    $teile = array();
    foreach (array('soc_voll' => array('soc_voll', mg_t('MELDUNG.GELADEN') . ' ' . round($st['SOC']) . ' %.'),
                   'kabel_ein' => array('stecker', mg_t('MELDUNG.KABEL_EIN')), 'kabel_ab' => array('stecker', mg_t('MELDUNG.KABEL_AB')),
                   'offen' => array('offen', mg_t('MELDUNG.UNVERSCHLOSSEN')), 'fenster' => array('fenster', mg_t('MELDUNG.FENSTER_OFFEN')),
                   'fehler' => array('fehler', mg_t('MELDUNG.BEFEHL_FEHLER'))) as $ereignis => $mz) {
        if (in_array($ereignis, $ereignisse, true) && !empty($n[$mz[0]])) { $teile[] = $mz[1]; }
    }
    /* 1.1.31: Kabel vergessen - ein Zustand, keine Flanke; mg_kabel_pruefen() sagt es hoechstens einmal. */
    $kabel = mg_kabel_pruefen($st, $nr, $cfg);
    if ($kabel) {
        $mg_kt = sprintf(mg_t('MELDUNG.KABEL_VERGESSEN'), (int) round($st['SOC']));
        if (!empty($n['kabel_vergessen'])) { $teile[] = $mg_kt; }
        /* 1.1.51: an SignalBot geht "Kabel vergessen" ueber die Warteliste und das gemeinsame Modul (mg_ansage_pruefen()). */
    }
    if ($teile) { $melden = $wagen . ': ' . implode(' ', $teile); }
    // Nur die Feldwerte merken - der Rest wechselt ohnehin bei jedem Lauf.
    $merk = array();
    foreach (mg_felder() as $name => $info) {
        $merk[$name] = isset($st[$name]) ? $st[$name] : -1;
    }
    mg_write_json($vf, $merk);
    if ($melden !== '') {
        mg_write_json(mg_meldungsdatei($nr), array('zeit' => date('c'), 'text' => $melden));
        mg_log('Meldung: ' . $melden);
    }
    mg_ansage_pruefen($ereignisse, $st, $vorher, $nr, $cfg, $wagen, null, $kabel);    // 1.1.31: legt nur in die Warteliste
    return array($melden, $vorher);
}

/**
 * Alle Flanken eines Durchgangs gegen den vorigen Stand - die eine Quelle fuer Meldung und Ansage. Rein. Jeder Zweig prueft auf
 * "bekannt" (siehe mg_check_events()).
 */
function mg_ereignisse(array $st, array $vorher)
{
    $v = function ($k) use ($vorher) { return isset($vorher[$k]) ? (int) $vorher[$k] : -1; };
    $e = array();
    if ((int) $st['VOLL'] === 1 && $v('VOLL') === 0) { $e[] = 'soc_voll'; }
    if ((int) $st['STECKER'] === 1 && $v('STECKER') === 0) { $e[] = 'kabel_ein'; }
    if ((int) $st['STECKER'] === 0 && $v('STECKER') === 1) { $e[] = 'kabel_ab'; }
    if ((int) $st['ZU'] === 0 && $v('ZU') === 1) { $e[] = 'offen'; }
    if ((int) $st['FENSTEROFFEN'] > 0 && $v('FENSTEROFFEN') === 0) { $e[] = 'fenster'; }
    if ((int) $st['FEHLER'] === 1 && $v('FEHLER') === 0) { $e[] = 'fehler'; }
    if ((int) $st['LAEDT'] === 0 && $v('LAEDT') === 1) { $e[] = 'ladung_ende'; }
    return $e;
}

/* ==================================================================
 * Ladungen mitschreiben
 *
 * Aus drivetrain/charging/lastStart, .../lastEnd, soc_kwh und
 * powerUsageSinceLastCharge laesst sich je Ladevorgang eine Zeile bilden.
 * Wer einen Stromtarif rechnet, braucht kWh je Ladung, nicht Prozentpunkte.
 * ================================================================== */

function mg_ladungen_datei()
{
    return mg_paths()['datadir'] . '/ladungen.json';
}

function mg_ladungen_lesen($grenze = 200)
{
    $d = mg_json_lesen(mg_ladungen_datei());
    $l = isset($d['liste']) && is_array($d['liste']) ? $d['liste'] : array();
    return array_slice(array_reverse($l), 0, max(1, (int) $grenze));
}

/**
 * Eine abgeschlossene Ladung erkennen und fortschreiben.
 * Erkannt wird an der Flanke von LAEDT 1 -> 0.
 */
function mg_ladung_pruefen($st, $vorher, $nr = 1)
{
    $cfg = mg_config();
    if (empty($cfg['ladungen_ein']) || !is_array($vorher)) {
        return false;
    }
    $war = isset($vorher['LAEDT']) ? (int) $vorher['LAEDT'] : -1;
    if ($war !== 1 || (int) $st['LAEDT'] === 1) {
        return false;
    }
    /* Gruppe 39 (1.1.28, 3.1): die Mitschrift abschliessen - Netzenergie,
     * Kosten und Durchschnittspreis der Ladung zu Hause (nie geschaetzt), dazu
     * kwh_akku = SOCKWH Ende - Beginn. Die Mitschrift wird umbenannt. */
    $mg_kost = mg_ladung_abschluss($st, $nr, $cfg);
    $beginn = mg_num('drivetrain/charging/lastStart', -1, $nr);
    $ende = mg_num('drivetrain/charging/lastEnd', -1, $nr);
    $d = mg_json_lesen(mg_ladungen_datei());
    $liste = isset($d['liste']) && is_array($d['liste']) ? $d['liste'] : array();
    $kennung = (int) $nr . '-' . (int) $beginn;
    foreach ($liste as $e) {
        if (isset($e['id']) && $e['id'] === $kennung) {
            return false;   // schon eingetragen
        }
    }
    $eintrag = array(
        'id' => $kennung,
        'fz' => (int) $nr,
        'beginn' => $beginn > 0 ? date('c', (int) $beginn) : '',
        'ende' => $ende > 0 ? date('c', (int) $ende) : date('c'),
        'dauer_min' => ($beginn > 0 && $ende > $beginn) ? (int) round(($ende - $beginn) / 60) : -1,
        'soc_start' => isset($vorher['SOC']) ? (float) $vorher['SOC'] : -1,
        'soc_ende' => isset($st['SOC']) ? (float) $st['SOC'] : -1,
        /* F6 (Gruppe 39): lastChargeEndingPower ist der AKKUINHALT am Ende der
         * Ladung (rvs_charge_status.py:113-120, Home Assistant "Last Charge SoC
         * kWh"), nicht die geladene Menge. Der Schluessel kwh bleibt (Bestand);
         * die Spalte heisst "Akku am Ende (kWh)". */
        'kwh' => mg_num('drivetrain/lastChargeEndingPower', -1, $nr),
        'km' => isset($st['KM']) ? (float) $st['KM'] : -1,
        'verbrauch' => isset($vorher['VERBRLADUNG']) ? (float) $vorher['VERBRLADUNG'] : -1,
        'strecke' => isset($vorher['KMLADUNG']) ? (float) $vorher['KMLADUNG'] : -1,
    ) + $mg_kost;
    $liste[] = $eintrag;
    $liste = array_slice($liste, -max(10, (int) $cfg['ladungen_max']));
    mg_write_json(mg_ladungen_datei(), array('liste' => $liste));
    mg_log('Ladung eingetragen: Fahrzeug ' . (int) $nr . ', '
        . ($eintrag['dauer_min'] >= 0 ? $eintrag['dauer_min'] . ' min' : 'Dauer unbekannt')
        . ', SoC ' . $eintrag['soc_start'] . ' -> ' . $eintrag['soc_ende'] . ' %');
    return true;
}

/* ==================================================================
 * Fremde Themen: Vorklimatisierung und Ladeempfehlung
 *
 * Der Horcher fuehrt seine Themenliste an EINER Stelle. Fuehrte sie zweimal -
 * einmal im Dienst, einmal in der Oberflaeche -, muesste eine Selbstpruefung
 * beide vergleichen; ein Abo, das der Dienst nach einer Aenderung nicht
 * nachgezogen hat, ist sonst unsichtbar.
 * ================================================================== */

function mg_horcher_themen($cfg = null)
{
    if ($cfg === null) {
        $cfg = mg_config();
    }
    /* Die Vorklimatisierung horcht seit 1.1.17 nicht mehr hier: der
     * Abfahrts-Assistent sendet ABFAHRT_IN und OK fluechtig (Zeitbezug), und
     * ein Abo von zwei Sekunden traf sie praktisch nie. Sie liest seinen
     * Stand ueber mg_abfahrt_lesen(). */
    $t = array();
    if (!empty($cfg['ladeempf_ein'])) {
        $th = trim((string) $cfg['ladeempf_thema']);
        if ($th !== '') {
            $t[] = $th;
        }
    }
    sort($t);
    return $t;
}

/** Die fremden Themen einlesen und ablegen. */
function mg_horcher_lesen($sekunden = 2)
{
    $themen = mg_horcher_themen();
    if (!$themen) {
        return array();
    }
    list($werte, , ) = mg_sub($themen, $sekunden);
    $p = mg_paths();
    if (!is_dir($p['datadir'])) {
        @mkdir($p['datadir'], 0775, true);
    }
    mg_write_json($p['datadir'] . '/fremd.json', array(
        'zeit' => date('c'), 'werte' => $werte,
    ));
    return $werte;
}

function mg_horcher_zustand()
{
    $d = mg_json_lesen(mg_paths()['datadir'] . '/fremd.json');
    return array(
        'zeit' => isset($d['zeit']) ? (string) $d['zeit'] : '',
        'werte' => isset($d['werte']) && is_array($d['werte']) ? $d['werte'] : array(),
        'themen' => mg_horcher_themen(),
    );
}

/* ==================================================================
 * Der Abfahrts-Assistent auf DIESEM LoxBerry
 *
 * Die Vorklimatisierung braucht "Minuten bis zur Abfahrt". Bis 1.1.16 kamen
 * sie ueber ein Abo von zwei Sekunden auf <praefix>/ABFAHRT_IN und
 * <praefix>/OK. Der Abfahrts-Assistent sendet beide seit 1.6.13 fluechtig
 * (Zeitbezug, so entschieden); ein Abo, das zwei Sekunden je Minute lauscht,
 * sah sie praktisch nie, und die Vorklimatisierung loeste nicht aus (in WSL
 * gemessen, Pruefung-MGiSmart-1.1.17, Fall Z1).
 *
 * Gelesen wird jetzt, was der Abfahrts-Assistent dafuer anbietet: seinen
 * unangemeldeten Leseendpunkt termin.php ohne Parameter. Er rechnet nicht und
 * schreibt nichts; er gibt den Stand aus, den sein Dienst im Minutentakt
 * fortschreibt, samt ALTER (Sekunden seit der Berechnung) als
 * Ausfallerkennung. Dieselbe Bauart nutzt er selbst fuer das Ferien-Plugin
 * (abfahrt_lokal_url(): 127.0.0.1, Port aus general.json -> Webserver.Port).
 * Seine Zwischendatei stand.json ist innerer Aufbau und wird nicht gelesen.
 * ================================================================== */

/** Der Ordner des Abfahrts-Assistenten - FOLDER aus dessen plugin.cfg, seine
 *  Kennung. Eine Zweitinstallation (abfahrtsassistent01) wird nicht gesucht. */
function mg_abfahrt_ordner()
{
    return 'abfahrtsassistent';
}

/** Liegt der Abfahrts-Assistent auf dieser Anlage? Nur unter der gelesenen
 *  Wurzel (mg_paths()), nie ab der Laufwerkswurzel. */
function mg_abfahrt_da()
{
    $p = mg_paths();
    return $p['lbhome'] !== ''
        && is_file($p['lbhome'] . '/webfrontend/html/plugins/' . mg_abfahrt_ordner() . '/termin.php');
}

/**
 * Eine Adresse holen: Rumpf und die LETZTE Statuszeile.
 *
 * Ueber fopen und stream_get_meta_data(), nicht ueber file_get_contents und
 * die magische Variable $http_response_header: die meldet PHP 8.5 schon beim
 * Uebersetzen als "Deprecated" - auch in einem Zweig, der nie laeuft
 * (Befund C7/U15, 1.1.17 mg_lib.php:2416-2417; unter 8.5 mit angezeigten
 * Fehlern begann damit jede Seite und jede Endpunktantwort mit zwei
 * Hinweiszeilen). wrapper_data traegt dieselben Zeilen, in PHP 7.4 bis 8.5
 * gleich; mit ignore_errors oeffnet fopen auch 4xx und 5xx. Scheitert fopen,
 * gilt http_get_last_response_headers(), wo es sie gibt (ab 8.4). Bauart
 * abfahrt_http_holen(), Abfahrts-Assistent 1.6.17.
 *
 * Rueckgabe array(rumpf|false, statuszeile) - '' wenn keine kam.
 */
function mg_http_holen($url, $sekunden)
{
    $ctx = stream_context_create(array('http' => array(
        'timeout' => (float) $sekunden, 'user_agent' => 'LoxBerry MG iSmart',
        'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 1)));
    $alt = ini_get('default_socket_timeout');
    ini_set('default_socket_timeout', (string) (int) max(1, $sekunden));
    $roh = false;
    $koepfe = null;
    set_error_handler(function () { return true; });
    $fh = fopen($url, 'rb', false, $ctx);
    restore_error_handler();
    if ($fh !== false) {
        $roh = stream_get_contents($fh);
        $meta = stream_get_meta_data($fh);
        fclose($fh);
        if (isset($meta['wrapper_data']) && is_array($meta['wrapper_data'])) {
            $koepfe = $meta['wrapper_data'];
        }
    } elseif (function_exists('http_get_last_response_headers')) {
        $koepfe = http_get_last_response_headers();
    }
    ini_set('default_socket_timeout', (string) $alt);
    $status = '';
    if (is_array($koepfe)) {
        foreach ($koepfe as $kopf) {
            if (preg_match('#^HTTP/\S+\s+\d{3}#', (string) $kopf)) {
                $status = (string) $kopf;
            }
        }
    }
    return array($roh, $status);
}

/** Der Port des LoxBerry-Webservers (general.json, Webserver.Port; sonst 80). */
function mg_webport()
{
    $p = mg_paths();
    if ($p['lbhome'] === '') {
        return 80;
    }
    $g = mg_json_lesen($p['lbhome'] . '/config/system/general.json');
    foreach (array('Webserver', 'WEBSERVER') as $ab) {
        if (isset($g[$ab]['Port']) && is_scalar($g[$ab]['Port'])
            && (int) $g[$ab]['Port'] > 0 && (int) $g[$ab]['Port'] < 65536) {
            return (int) $g[$ab]['Port'];
        }
    }
    return 80;
}

/**
 * Den Stand des Abfahrts-Assistenten lesen.
 *
 * Rueckgabe array('lage' => 'ok'|'veraltet'|'fehlt'|'unbekannt',
 *                 'ok' => 0|1, 'in' => Minuten bis zur Abfahrt,
 *                 'alter' => Sekunden, 'grund' => Text).
 * 'ok' heisst: Antwort gelesen und der Stand hoechstens 300 s alt - der
 * Dienst des Abfahrts-Assistenten rechnet jede Minute; ein aelterer Stand
 * gilt nicht (steht der Dienst, bliebe sonst die letzte Restzeit stehen).
 * Nur mit 'ok' darf die Vorklimatisierung ausloesen.
 */
function mg_abfahrt_lesen()
{
    $aus = array('lage' => 'fehlt', 'ok' => 0, 'in' => 9999, 'alter' => -1, 'grund' => '');
    if (mg_paths()['lbhome'] === '') {
        $aus['lage'] = 'unbekannt';
        $aus['grund'] = 'keine LoxBerry-Wurzel';
        return $aus;
    }
    if (!mg_abfahrt_da()) {
        $aus['grund'] = 'Abfahrts-Assistent nicht installiert';
        return $aus;
    }
    $port = mg_webport();
    $url = 'http://127.0.0.1' . ($port === 80 ? '' : ':' . $port)
         . '/plugins/' . mg_abfahrt_ordner() . '/termin.php';
    list($roh, $status) = mg_http_holen($url, 4);
    if ($roh === false || !preg_match('#^HTTP/\S+\s+200\b#', $status)) {
        $aus['lage'] = 'unbekannt';
        $aus['grund'] = 'termin.php antwortet nicht' . ($status !== '' ? ' (' . $status . ')' : '');
        return $aus;
    }
    $zeile = '';
    foreach (preg_split('/\r?\n/', (string) $roh) as $z) {
        if (strpos($z, 'TERMIN;') === 0) { $zeile = $z; }
    }
    $w = array();
    if (preg_match_all('/;([A-Z_]+)=(-?[0-9]+(?:\.[0-9]+)?)(?=;|$)/', $zeile, $t, PREG_SET_ORDER)) {
        foreach ($t as $m) { $w[$m[1]] = $m[2]; }
    }
    if (!isset($w['OK'], $w['ABFAHRT_IN'], $w['ALTER'])) {
        $aus['lage'] = 'unbekannt';
        $aus['grund'] = 'Antwort ohne OK, ABFAHRT_IN oder ALTER';
        return $aus;
    }
    $aus['ok'] = ((int) $w['OK'] === 1) ? 1 : 0;
    $aus['in'] = (int) $w['ABFAHRT_IN'];
    $aus['alter'] = (int) $w['ALTER'];
    if ($aus['alter'] < 0 || $aus['alter'] > 300) {
        $aus['lage'] = 'veraltet';
        $aus['grund'] = 'Stand ' . $aus['alter'] . ' s alt - laeuft der Dienst des Abfahrts-Assistenten?';
        return $aus;
    }
    $aus['lage'] = 'ok';
    return $aus;
}

/**
 * Die Automatiken auswerten. Rueckgabe: Liste der Meldungen.
 *
 * Beide Automatiken merken sich, was sie zuletzt getan haben - sonst senden
 * sie bei jedem Cron-Lauf denselben Befehl, und jedes Senden weckt das Auto.
 */
function mg_automatik()
{
    $cfg = mg_config();
    $meldungen = array();
    if (empty($cfg['abfahrt_ein']) && empty($cfg['ladeempf_ein']) && empty($cfg['ankunft_ein'])) {
        return $meldungen;
    }
    $werte = mg_horcher_lesen(2);
    $p = mg_paths();
    $merk = mg_json_lesen($p['tmp'] . '/automatik.json');
    $jetzt = time();
    $c = mg_haus_quellen();   // Gruppe 39: Ablage des abgekoppelten Lesers, nie der Broker

    // --- Vorklimatisierung (Gruppe 39, 1.1.28: V2, 2.4, 3.2) ---
    if (!empty($cfg['abfahrt_ein'])) {
        $nr = max(1, (int) $cfg['abfahrt_fahrzeug']);
        $vorlauf = max(1, (int) $cfg['abfahrt_vorlauf']);
        if (!isset($merk['vorklima']) || !is_array($merk['vorklima'])) { $merk['vorklima'] = array(); }
        $m = isset($merk['vorklima'][(string) $nr]) && is_array($merk['vorklima'][(string) $nr])
            ? $merk['vorklima'][(string) $nr] : array();
        /* Die Abfahrt: haus/abfahrt zuerst (frisch), sonst wie bisher
         * termin.php des Abfahrts-Assistenten (E-E3: nur Rueckfall). */
        list($lage, $in, $grund, $quelle) = mg_abfahrt_quelle($cfg, $c, $jetzt);
        mg_log_if_changed('abfahrt', $lage === 'ok'
            ? 'Abfahrt gelesen (' . $quelle . ')' . ($quelle === 'termin' && !empty($cfg['haus_abfahrt_ein']) ? ': ' . $grund : '')
            : 'Vorklimatisierung ausgesetzt: ' . $grund);
        $in = ($lage === 'ok') ? (int) $in : -1;
        $im_fenster = ($in >= 1 && $in <= $vorlauf);
        /* 1.1.36 (MG-1, MG-2): gehoert der Merker zu einer anderen Abfahrt, gilt nichts mehr davon, BEVOR
         * die Warte-Zweige ihn lesen. Bis 1.1.35 sah die Sperre 'versuche' von gestern und griff nicht (Akku 20 %
         * bei Grenze 30: gesendet), und die Warte-Zweige setzten die neue Kennung auf 'erfolg' von gestern: danach
         * galt die Abfahrt als erledigt, gesendet wurde nichts, und VORKLIMA meldete 1. */
        if ($im_fenster) {
            $m = mg_vorklima_merker_neu($m, mg_vorklima_kennung($jetzt, $in));
        }
        /* Anwesenheit: meldet haus/anwesenheit/jemand frisch 0, wartet die
         * Vorklimatisierung (kein Versuch verbraucht). Schweigt die Quelle,
         * gilt das bisherige Verhalten. */
        $m['warten_anwesend'] = 0;
        $m['warten_akku'] = 0;      // 1.1.31
        $m['warten_kabel'] = 0;
        if ($im_fenster && !empty($cfg['vorklima_anwesend_ein']) && mg_haus_frisch($c, 'anwesenheit', $jetzt)
            && trim(mg_haus_wert($c, 'anwesenheit', 'haus/anwesenheit/jemand')) === '0') {
            $m['warten_anwesend'] = 1;
            mg_log_if_changed('vorklima_anwesend', 'Vorklimatisierung wartet: niemand zu Hause (haus/anwesenheit/jemand = 0).');
            $merk['vorklima'][(string) $nr] = $m;
            $aktion = 'nichts';
        } elseif ($im_fenster && empty($m['versuche']) && ($vk_sp = mg_vorklima_sperre($cfg, mg_state($nr))) !== '') {
            /* 1.1.31: Akku unter der Grenze oder Kabel fehlt - nicht senden, kein Fehlversuch, eigener Zustand (VORKLIMA 5 bzw. 6). Ein begonnener Ablauf laeuft weiter. */
            $m['warten_' . $vk_sp] = 1;
            mg_log_if_changed('vorklima_sperre', 'Vorklimatisierung ausgesetzt: ' . ($vk_sp === 'akku' ? 'Akku unter ' . (int) $cfg['vorklima_min_soc'] . ' %' : 'Kabel nicht gesteckt') . ', Fahrzeug ' . $nr . '.');
            $merk['vorklima'][(string) $nr] = $m;
            $aktion = 'nichts';
        } else {
            /* 1.1.30 (Fremdpruefung T2-1): nach einem Senden ohne Bestaetigung fragt jeder Lauf den Fahrzeugstand.
             * Zeigt der FRISCHE Stand (hoechstens MG_SCHON_SO_FRISCH min) das Klima an, ist die Abfahrt erledigt -
             * ohne weiteres Abfragen oder Senden. */
            $bestaetigt = null;
            if (!empty($m['versuche']) && empty($m['erfolg']) && empty($m['aufgegeben'])) {
                $st_vk = mg_state($nr);
                if (isset($st_vk['KLIMA']) && (int) $st_vk['KLIMA'] === 1 && mg_schon_so_erlaubt(mg_fzalter($nr))) {
                    $bestaetigt = true;
                    mg_log('Automatik Vorklimatisierung: Fahrzeug ' . $nr . ' - Klima laut frischem Fahrzeugstand an, erledigt.');
                }
            }
            list($aktion, $m) = mg_vorklima_schritt($m, $in, $jetzt, $vorlauf, $bestaetigt);
        }
        if ($aktion === 'senden' && (int) $m['versuche'] === 1) {
            /* 3.2: einmal je Abfahrt - mild heisst erledigt, ohne Befehl und
             * ohne verbrauchten Versuch. */
            list($aw, $aa, $aq) = mg_vorklima_aussen($nr, $jetzt);
            $wetter = mg_vorklima_wetter($cfg, $aw, $aa);
            if ($wetter === 'mild') {
                $m['versuche'] = 0;
                $m['mild'] = 1;
                $aktion = 'mild';
                mg_log('Automatik Vorklimatisierung: Fahrzeug ' . $nr . ' uebersprungen - aussen ' . $aw
                    . ' Grad (' . $aq . ($aq === 'fahrzeug' ? ', Stand ' . (int) $aa . ' min' : '') . ') liegt zwischen '
                    . $cfg['vorklima_kalt_unter'] . ' und ' . $cfg['vorklima_heiss_ueber'] . ' Grad.');
            }
        }
        if ($aktion === 'senden') {
            /* Das Ergebnis von klimatemp geht ins Protokoll; ein Fehlschlag
             * haelt klima_an nicht auf. */
            list($o1, $m1, $c1) = mg_befehl_annehmen('klimatemp', array('temp' => (string) (int) $cfg['abfahrt_temp']), $nr, 'automatik');
            list($o2, $m2, $c2) = mg_befehl_annehmen('klima_an', null, $nr, 'automatik');
            /* 1.1.30 (Fremdpruefung T2-1): erledigt nur bei ok = 1 (Gateway bestaetigt, Wirkung gesehen oder der
             * Zustand lag bei frischem Stand schon an). Bis 1.1.29 galt auch ABGESETZT (ok = 2, Ergebnis in der
             * Wartezeit unbekannt) als Erfolg - der zweite Versuch (Abfragen, dann Senden) kam so kaum je. Jetzt
             * entscheidet der naechste Lauf am Fahrzeugstand (oben). Nur beim letzten Versuch bleibt ABGESETZT
             * "erledigt": ungewiss ist nicht gescheitert, und eine Fehlmeldung waere hier falsch. Hoechstens zwei
             * "Klima ein" je Abfahrt wie bisher (Senden - Abfragen - Senden). */
            if ((int) $o2 === 1 || ((int) $o2 === 2 && (int) $m['versuche'] >= MG_VORKLIMA_VERSUCHE)) { $m['erfolg'] = 1; }
            $meldungen[] = 'Vorklimatisierung (' . $in . ' min bis Abfahrt, Versuch ' . (int) $m['versuche'] . '): ' . $m2;
            mg_log('Automatik Vorklimatisierung: Fahrzeug ' . $nr . ', ' . $in . ' min bis Abfahrt (' . $quelle
                . '), Versuch ' . (int) $m['versuche'] . ' von ' . MG_VORKLIMA_VERSUCHE . ', Zieltemperatur '
                . (int) $cfg['abfahrt_temp'] . ' Grad -> klimatemp ' . $c1 . ', klima_an ' . $c2 . ' (' . $m2 . ')');
        } elseif ($aktion === 'auffrischen_und_senden') {
            list($o3, $m3, $c3) = mg_befehl_annehmen('auffrischen', null, $nr, 'automatik');
            mg_log('Automatik Vorklimatisierung: Fahrzeug ' . $nr . ', Versuch ' . (int) $m['versuche']
                . ': erst Auffrischen (' . $c3 . '), Klima im naechsten Lauf.');
        } elseif ($aktion === 'aufgeben') {
            $t = sprintf(mg_t_in('MELDUNG.VORKLIMA_GESCHEITERT', mg_lb_sprache()), mg_fahrzeugname($nr, $cfg),
                MG_VORKLIMA_VERSUCHE);
            mg_log('Automatik Vorklimatisierung: ' . $t);
            mg_glocke(array(3, $t));
            mg_meld_legen('vorklima', 'vorklima:' . $nr, $t, $cfg);     // 1.1.51: dazu an SignalBot (Haken vorklima)
        }
        $merk['vorklima'][(string) $nr] = $m;
    }

    // --- Ankunft (Gruppe 39, 2.4): eine Flanke des Lesers genau einmal ausfuehren ---
    if (!empty($cfg['ankunft_ein']) && isset($c['ankunft']) && is_array($c['ankunft'])) {
        if (!isset($merk['ankunft']) || !is_array($merk['ankunft'])) { $merk['ankunft'] = array(); }
        foreach ($c['ankunft'] as $anr => $a) {
            $ak = isset($merk['ankunft'][$anr]) && is_array($merk['ankunft'][$anr]) ? $merk['ankunft'][$anr]
                : array('ausgefuehrt' => isset($a['nr']) ? (int) $a['nr'] : 0, 'letzte' => 0);
            list($was, $ak['ausgefuehrt']) = mg_ankunft_entscheiden(isset($a['nr']) ? (int) $a['nr'] : 0,
                (int) $ak['ausgefuehrt'], (int) $ak['letzte'], $jetzt, mg_fzalter((int) $anr));
            if ($was === 'abfragen') {
                list($o4, $m4, $c4) = mg_befehl_annehmen('auffrischen', null, (int) $anr, 'automatik');
                $ak['letzte'] = $jetzt;
                mg_log('Automatik Ankunft: Fahrzeug ' . (int) $anr . ' (' . (isset($a['thema']) ? $a['thema'] : '') . ' 0->1) - abgefragt: ' . $c4);
            } elseif ($was !== 'nichts') {
                mg_log('Automatik Ankunft: Fahrzeug ' . (int) $anr . ' - keine Abfrage (' . $was . ').');
            }
            $merk['ankunft'][$anr] = $ak;
        }
    }

    // --- Ladeempfehlung ---
    if (!empty($cfg['ladeempf_ein'])) {
        $th = trim((string) $cfg['ladeempf_thema']);
        $nr = max(1, (int) $cfg['ladeempf_fahrzeug']);
        if ($th !== '' && isset($werte[$th])
            && is_numeric(str_replace(',', '.', $werte[$th]))) {
            $wert = (float) str_replace(',', '.', $werte[$th]);
            $grenze = (float) $cfg['ladeempf_grenze'];
            $hoch = !empty($cfg['ladeempf_unter']) ? ($wert < $grenze) : ($wert > $grenze);
            $soll = $hoch ? (string) $cfg['ladeempf_hoch'] : (string) $cfg['ladeempf_runter'];
            $zuletzt = isset($merk['ladeempf']) ? (string) $merk['ladeempf'] : '';
            if ($soll !== '' && $soll !== $zuletzt) {
                list($o, $m) = mg_befehl_annehmen($soll, null, $nr, 'automatik');
                if ($o) {
                    $merk['ladeempf'] = $soll;
                    $meldungen[] = 'Ladeempfehlung: ' . $soll . ' (' . $wert . ') -> ' . $m;
                    mg_log('Automatik Ladeempfehlung: ' . $th . ' = ' . $wert
                        . ' -> ' . $soll . ' -> ' . $m);
                }
            }
        }
    }
    if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
    mg_write_json($p['tmp'] . '/automatik.json', $merk);
    return $meldungen;
}

/* ==================================================================
 * Eigene MQTT-Veroeffentlichung
 *
 * Die Hausregeln nennen MQTT den Regelweg. Ein Abo auf saic/# waere zwar
 * moeglich, aber die Namen der virtuellen Eingaenge traegen dann den
 * iSMART-Benutzernamen. Hier stehen die UMGESETZTEN Werte unter einem
 * kurzen, lesbaren Praefix - erzeugt aus derselben Feldliste wie die
 * Loxone-Zeile, damit die Tabelle im Reiter MQTT nicht davon abweichen kann.
 * ================================================================== */

function mg_mqtt_themen()
{
    $t = array();
    foreach (mg_felder() as $name => $info) {
        if ($info['mqtt'] === '') { continue; }   // ZAEHLER: kein Thema je Fahrzeug (1.1.26)
        $t['<n>/' . $info['mqtt']] = $info['bez'];
    }
    foreach (array(
        'name' => 'MQTT.NAME', 'vin' => 'MQTT.VIN',
        'klima_text' => 'MQTT.KLIMA_TEXT', 'stromgrenze_text' => 'MQTT.GRENZE_TEXT',
        'tueren_namen' => 'MQTT.TUEREN', 'fenster_namen' => 'MQTT.FENSTER',
        'fehlertext' => 'MQTT.FEHLERTEXT', 'meldung' => 'MQTT.MELDUNG',
        'ladeplan' => 'MQTT.LADEPLAN', 'heizplan' => 'MQTT.HEIZPLAN',
        'abbruchgrund' => 'MQTT.ABBRUCH',
        'fahrzeugmeldung' => 'MQTT.FAHRZEUGMELDUNG',
    ) as $k => $b) {
        $t['<n>/' . $k] = $b;
    }
    return $t;
}

function mg_mqtt_werte($nr, $st)
{
    $cfg = mg_config();
    $fz = mg_fahrzeuge($cfg);
    $paare = array();
    foreach (mg_felder() as $name => $info) {
        if ($info['mqtt'] === '') { continue; }   // ZAEHLER: kein Thema je Fahrzeug (1.1.26)
        $v = isset($st[$name]) ? $st[$name] : -1;
        $paare[$info['mqtt']] = $info['analog']
            ? rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.')
            : (string) (int) $v;
    }
    $teile = function ($liste) {
        $aus = array();
        foreach ((array) $liste as $s) { $aus[] = mg_t($s); }
        return implode(', ', $aus);
    };
    $paare['name'] = isset($fz[$nr]) ? $fz[$nr]['name'] : ('MG ' . (int) $nr);
    $paare['vin'] = isset($fz[$nr]) ? $fz[$nr]['vin'] : '';
    $paare['klima_text'] = isset($st['_klimatext']) ? (string) $st['_klimatext'] : '';
    $paare['stromgrenze_text'] = isset($st['_grenze']) ? (string) $st['_grenze'] : '';
    $paare['tueren_namen'] = isset($st['_tueren']) ? $teile($st['_tueren']) : '';
    $paare['fenster_namen'] = isset($st['_fenster']) ? $teile($st['_fenster']) : '';
    $paare['fehlertext'] = isset($st['_fehlertext']) ? mg_kuerzen($st['_fehlertext'], 200) : '';
    $paare['meldung'] = mg_push_text($nr);
    $paare['ladeplan'] = isset($st['_ladeplan']) ? mg_kuerzen($st['_ladeplan'], 200) : '';
    $paare['heizplan'] = isset($st['_heizplan']) ? mg_kuerzen($st['_heizplan'], 200) : '';
    $paare['abbruchgrund'] = isset($st['_abbruchgrund']) ? mg_kuerzen($st['_abbruchgrund'], 200) : '';
    $paare['fahrzeugmeldung'] = isset($st['_fahrzeugmeldung'])
        ? mg_kuerzen($st['_fahrzeugmeldung'], 200) : '';
    return $paare;
}

/**
 * Die Werte eines Fahrzeugs unter dem eigenen Praefix veroeffentlichen.
 *
 * mosquitto_pub kann mit -l zwar viele Nachrichten aus der Standardeingabe
 * senden, aber nur an EIN festes Thema. Deshalb wird die Themenliste in eine
 * Datei geschrieben und in EINER Shell-Schleife abgearbeitet - ein Prozess
 * statt eines Aufrufs je Feld aus PHP heraus.
 */
/**
 * Die Argumente je Thema, fertig angefuehrt - ohne sie auszufuehren.
 *
 * Dafuer gibt es diese Funktion getrennt: die Veroeffentlichung liess sich bis
 * 1.1.2 nirgends pruefen, ohne einen Broker zu haben. Der Fehler steckte aber
 * gar nicht im Broker, sondern in der Zerlegung der Befehlszeile durch die
 * Schale - und das laesst sich ohne jedes Netz messen (mg_mqtt_probe()).
 */
function mg_mqtt_argumente($nr, $st)
{
    $cfg = mg_config();
    $praefix = trim((string) $cfg['mqtt_praefix'], '/ ');
    if ($praefix === '') {
        return array();
    }
    $basis = $praefix . '/' . (int) $nr . '/';
    $retain = mg_mqtt_retain_liste();
    $aus = array();
    foreach (mg_mqtt_werte($nr, $st) as $name => $wert) {
        $w = str_replace(array("\r", "\n"), ' ', (string) $wert);
        /* Entscheidung 5 vom 29.09.2026 (Befund M5): ein zurueckbehaltener
         * Zustand ohne Aussage geht als "-" hinaus - nie leer (eine leere
         * Nutzlast loescht nur, mg_mqtt_behalten() schickt sie deshalb
         * fluechtig) und nie als stehenbleibender Altwert. Bis 1.1.17 blieb
         * klima_text "on" zurueckbehalten stehen, waehrend klima schon -1
         * sagte. Zahlen tragen fuer "nicht bekannt" weiter -1 (FRAGEN_7UHR
         * Nr. 4); betroffen sind also die Textzustaende. Der Strich steht
         * NACH dem Saeubern (Regeln/07). */
        if (trim($w) === '' && isset($retain[$name])) {
            $w = '-';
        }
        $aus[$basis . $name] = $w;
    }
    return $aus;
}

/**
 * Die Themen, die zurueckbehalten (-r) hinausgehen - eine POSITIVLISTE.
 *
 * Bis 1.1.16 stand hier eine Ausnahmeliste mit der Vorgabe "retained": jedes
 * Thema, das nicht ausdruecklich ausgenommen war, ging mit -r hinaus - auch
 * jedes neue (Bestandsliste Klasse E vom 19.09.2026). Jetzt geht nur
 * zurueckbehalten hinaus, was hier steht; alles andere fluechtig.
 *
 * Die Frage je Thema (Regeln/07, Entscheidungen vom 18. und 19.09.2026, dazu
 * "Werte, die allein durch die Uhr falsch werden" vom 24.09.2026): Wer sagt
 * das - das Fahrzeug bzw. eine Einstellung, oder der Dienst ueber sich
 * selbst? Und wird der Wert allein durch den Lauf der Uhr falsch?
 *
 * Zurueckbehalten: Zustaende des Fahrzeugs (Ladestand, Stecker, Tueren,
 * Klima ...), Einstellungen (Ziel, Stromgrenze, Anzeigename, Kennung),
 * Zaehler, die wahr bleiben (Kilometerstand, seit der letzten Ladung), und
 * fertig_um (ein fester Zeitpunkt).
 *
 * Nicht zurueckbehalten - jedes Thema, das hier fehlt, darunter:
 *   ok, themen          Aussagen des Dienstes ueber seinen eigenen Lauf
 *   erreichbar, gateway, fehler       Aussagen des SAIC-Gateways, eines fremden
 *                       Dienstes in der Kette, ueber sich selbst: gateway
 *                       spiegelt dessen Letzten Willen, und stirbt dieser
 *                       Minutenlauf, bliebe der Spiegel stehen (entschieden
 *                       vom Hausherrn am 25.09.2026)
 *   alter, fahrzeugalter, restzeit    Alter und Dauer (seit 1.1.15)
 *   leistung, tempo, innentemperatur, aussentemperatur, ac_leistung,
 *   ac_strom, ac_spannung             Messwerte mit Zeitbezug
 *   km_tag, verbrauch_tag             Tageswerte - um Mitternacht falsch
 *   push_aktiv, push_test             Fenster, die mit der Uhr enden
 *   batterie12v, reifen_vl/vr/hl/hr   Messwerte (seit 1.1.18, Entscheidung 3
 *                       vom 29.09.2026, "ohne Rueckfrage entschieden"); ihre
 *                       Altwerte raeumt mg_mqtt_altlast() einmal ab, der Merker
 *                       entsteht erst aus der Antwort des Brokers
 *   die acht Textthemen, die regelmaessig leer werden (seit 1.1.12)
 *   gateway/anmeldung   (seit 1.1.19, <praefix>/gateway/anmeldung) die Anmeldung
 *                       des Gateways bei MG - eine Aussage des Gateways ueber
 *                       sich selbst (Entscheidung des Hausherrn 30.09.2026);
 *                       geht bei jedem Takt fluechtig hinaus
 * Gemessen am empfangenen Paket in WSL, Pruefung-MGiSmart-1.1.17, Faelle R1-R3.
 */
function mg_mqtt_retain_liste()
{
    static $l = null;
    if ($l === null) {
        $l = array_fill_keys(array(
            'soc', 'energie', 'ziel', 'reichweite', 'laedt', 'stecker',
            'kilometerstand', 'verschlossen', 'kofferraum', 'voll',
            'push', 'laeuft', 'zuhause',
            'entfernung', 'km_seit_ladung', 'tueren_offen', 'fenster_offen',
            'ladeart',
            'kabel_verriegelt', 'stromgrenze', 'kapazitaet', 'verbrauch_seit_ladung',
            'fertig_um', 'batterieheizung', 'klima', 'klima_soll', 'heckscheibe',
            'frontscheibe', 'sitzheizung_l', 'sitzheizung_r', 'stecker_fahrzeug',
            'stecker_saeule', 'name', 'vin', 'klima_text', 'stromgrenze_text',
            // Gruppe 39 (1.1.28, 3.1): "letzte Ladung" - Zustand mit festem Bezug
            'ladung_kosten', 'ladung_kwh', 'ladung_preis',
        ), 1);
    }
    return $l;
}

/** Geht dieser Wert behalten (-r) hinaus? Nie bei einem leeren Wert - eine
 *  leere Nutzlast mit -r LOESCHT das Thema im Broker -, sonst genau dann,
 *  wenn der Name in mg_mqtt_retain_liste() steht. */
function mg_mqtt_behalten($thema, $wert)
{
    if ((string) $wert === '') {
        return false;
    }
    $name = substr((string) $thema, strrpos('/' . $thema, '/'));
    $liste = mg_mqtt_retain_liste();
    return isset($liste[$name]);
}

/** Die Namen, die heute fluechtig hinausgehen - jeder davon kann aus einer
 *  frueheren Fassung noch zurueckbehalten im Broker liegen. */
function mg_mqtt_altlast_liste()
{
    $liste = mg_mqtt_retain_liste();
    $aus = array();
    foreach (array_keys(mg_mqtt_themen()) as $t) {
        $name = substr($t, strlen('<n>/'));
        if (!isset($liste[$name])) {
            $aus[] = $name;
        }
    }
    sort($aus);
    return $aus;
}

/**
 * Den Broker fragen, welche Themen er zurueckbehaelt - in EINER Verbindung,
 * ein SUBSCRIBE mit allen Filtern.
 *
 * Rueckgabe array('lage' => 'ok'|'unbekannt', 'grund' => Text,
 *                 'behalten' => array(thema => wert)).
 * 'ok' heisst: Anmeldung angenommen (CONNACK 0) und JEDER Filter bestaetigt
 * (SUBACK-Rueckgabe unter 0x80); was dann nicht unter 'behalten' steht, liegt
 * nicht zurueckbehalten im Broker. 'unbekannt': er war nicht zu fragen - keine
 * Verbindung, Anmeldung abgewiesen, ein Filter abgelehnt, keine Antwort. Das
 * heisst NIE "nichts belegt": ein Broker, der das Lesen verweigert, schickt
 * nach dem SUBACK nichts (Bauart bw_mqtt_behalten_liste(),
 * Beschattungswaechter 0.9.21; in WSL gemessen, Pruefung-MGiSmart-1.1.17,
 * Faelle R6, R7, V1, V2).
 *
 * Belegt ist ein Thema nur am EMPFANGENEN Paket mit Retain-Merkmal und nicht
 * leerer Nutzlast. Angemeldet wird mit den Zugangsdaten aus dem Reiter MQTT -
 * derselbe Broker, an den mosquitto_pub sendet. Das Kennwort steht nur im
 * CONNECT-Paket, nie in einem Protokoll und nie auf einer Kommandozeile.
 * MQTT 3.1.1 von Hand (CONNECT, SUBSCRIBE mit QoS 0, DISCONNECT), ohne fremde
 * Bibliothek.
 */
function mg_mqtt_rueckfrage(array $filter)
{
    /* 'connack' (seit 1.1.18): -1 = keine Antwort auf die Anmeldung, sonst der
     * Rueckgabecode - die Zeile "Nimmt der Broker die Anmeldung an?" im Reiter
     * Test braucht ihn als Zahl, nicht als Satz. */
    $aus = array('lage' => 'unbekannt', 'grund' => '', 'behalten' => array(), 'connack' => -1);
    $soll = array();
    foreach ($filter as $f) {
        if ((string) $f !== '') { $soll[(string) $f] = true; }
    }
    if (!$soll) {
        $aus['lage'] = 'ok';
        return $aus;
    }
    // Dieselben Zugangsdaten wie mosquitto_sub/_pub (mg_broker_zugang(), 1.1.18).
    $zugang = mg_broker_zugang();
    $host = trim((string) $zugang['host']);
    if ($host === '' || $host === 'localhost') { $host = '127.0.0.1'; }
    $port = (int) $zugang['port'];
    if ($port <= 0 || $port > 65535) { $port = 1883; }
    $benutzer = $zugang['user'];
    $kennwort = $zugang['pass'];
    $ziel = (strpos($host, ':') !== false) ? '[' . $host . ']' : $host;
    $errno = 0;
    $errstr = '';
    $s = @stream_socket_client('tcp://' . $ziel . ':' . $port, $errno, $errstr, 2);
    if (!$s) {
        $aus['grund'] = 'keine Verbindung zu ' . $host . ':' . $port;
        return $aus;
    }
    stream_set_timeout($s, 1);
    $zk = function ($t) { return pack('n', strlen($t)) . $t; };
    $laenge = function ($n) {
        $o = '';
        do {
            $b = $n % 128;
            $n = intdiv($n, 128);
            if ($n > 0) { $b |= 128; }
            $o .= chr($b);
        } while ($n > 0);
        return $o;
    };
    /* Genau $n Bytes lesen oder null - bei Zeitablauf und Verbindungsende. */
    $lies = function ($n) use ($s) {
        $d = '';
        $lies_bis = microtime(true) + 5.0;     // 1.1.32: ein tropfender Broker haelt nicht fest
        while (strlen($d) < $n) {
            if (microtime(true) >= $lies_bis) { return null; }
            $t = @fread($s, $n - strlen($d));
            if ($t === false || $t === '') {
                $meta = stream_get_meta_data($s);
                if (!empty($meta['timed_out']) || !empty($meta['eof']) || feof($s)) { return null; }
                continue;
            }
            $d .= $t;
        }
        return $d;
    };
    /* Ein Paket: array(kopfbyte, rumpf) oder null. */
    $paket = function () use ($lies) {
        $k = $lies(1);
        if ($k === null) { return null; }
        $n = 0;
        $mult = 1;
        for ($i = 0; $i < 4; $i++) {
            $b = $lies(1);
            if ($b === null) { return null; }
            $n += (ord($b) & 127) * $mult;
            $mult *= 128;
            if (!(ord($b) & 128)) { break; }
        }
        $r = ($n > 0) ? $lies($n) : '';
        return ($r === null) ? null : array(ord($k), $r);
    };
    $flags = 0x02;                                  // saubere Sitzung
    $nutz = $zk('mgrueck' . getmypid() . mt_rand(100, 999));
    if ($benutzer !== '') {
        $flags |= 0x80;
        // Ein Kennwort ohne Benutzer laesst MQTT 3.1.1 nicht zu.
        if ($kennwort !== '') { $flags |= 0x40; }
    }
    $kopf = $zk('MQTT') . chr(4) . chr($flags) . pack('n', 10);
    if ($benutzer !== '') {
        $nutz .= $zk($benutzer);
        if ($kennwort !== '') { $nutz .= $zk($kennwort); }
    }
    if (@fwrite($s, chr(0x10) . $laenge(strlen($kopf . $nutz)) . $kopf . $nutz) === false) {
        fclose($s);
        $aus['grund'] = 'Anmeldung nicht zu senden';
        return $aus;
    }
    $ack = $paket();
    if ($ack === null || ($ack[0] >> 4) !== 2 || strlen($ack[1]) < 2) {
        $aus['grund'] = 'keine Antwort auf die Anmeldung';
    } elseif (ord($ack[1][1]) !== 0) {
        $aus['connack'] = ord($ack[1][1]);
        $aus['grund'] = 'Anmeldung abgewiesen, CONNACK ' . ord($ack[1][1]);
    } else {
        $aus['connack'] = 0;
        $sub = pack('n', 1);
        foreach (array_keys($soll) as $t) { $sub .= $zk($t) . chr(0); }
        @fwrite($s, chr(0x82) . $laenge(strlen($sub)) . $sub);
        $bestaetigt = false;
        $abgelehnt = false;
        $behalten = array();
        $ende = microtime(true) + 3.0;
        while (microtime(true) < $ende) {
            $pk = $paket();
            if ($pk === null) { break; }           // Zeitablauf: nichts mehr gekommen
            $art = $pk[0] >> 4;
            if ($art === 9) {
                /* Je Filter ein Rueckgabebyte hinter der Paketkennung;
                   0x80 heisst abgelehnt. */
                $rc = (string) substr($pk[1], 2);
                if (strlen($rc) !== count($soll)) { $abgelehnt = true; }
                for ($i = 0; $i < strlen($rc); $i++) {
                    if (ord($rc[$i]) >= 0x80) { $abgelehnt = true; }
                }
                if ($abgelehnt) { break; }
                $bestaetigt = true;
                // Zurueckbehaltenes kommt unmittelbar nach dem SUBACK.
                $ende = min($ende, microtime(true) + 1.0);
            } elseif ($art === 3 && strlen($pk[1]) >= 2) {
                $tl = unpack('n', substr($pk[1], 0, 2));
                $t = substr($pk[1], 2, $tl[1]);
                $versatz = 2 + $tl[1] + ((($pk[0] >> 1) & 3) > 0 ? 2 : 0);
                $wert = (string) substr($pk[1], $versatz);
                // Am empfangenen Paket: nur mit gesetztem Retain-Merkmal.
                if (($pk[0] & 1) && $wert !== '') { $behalten[$t] = $wert; }
            }
        }
        if ($bestaetigt && !$abgelehnt) {
            $aus['lage'] = 'ok';
            $aus['behalten'] = $behalten;
        } else {
            $aus['grund'] = $abgelehnt ? 'Abonnement abgelehnt, SUBACK 0x80'
                                       : 'keine Bestaetigung des Abonnements';
        }
    }
    @fwrite($s, chr(0xE0) . chr(0));
    fclose($s);
    return $aus;
}

/*
 * Die Altlast: fluechtige Themen, die eine fruehere Fassung zurueckbehalten
 * gesendet hat, liegen weiter im Broker und kaemen nach jedem Neustart von
 * Broker oder MQTT-Gateway als frisch beim Miniserver an. Fort ist ein Wert
 * erst, wenn eine LEERE Nutzlast mit -r auf dasselbe Thema faellt.
 *
 * Abgeraeumt wird nach der ANTWORT DES BROKERS, nie auf den Sendeerfolg
 * (Regeln/07, Nachtrag 19.09.2026; Vorbild VolkswagenID 0.9.24
 * mqtt_altlast_abraeumen(), Funkwacht 1.0.6):
 *   - Merker liegt mit der Kennung dieses Stamms -> nichts zu tun.
 *   - Broker fragen (mg_mqtt_rueckfrage()). Nichts belegt -> Merker, nichts
 *     abraeumen. Einiges belegt -> genau das, leere Nutzlast unmittelbar vor
 *     dem gueltigen Wert; danach NACHLESEN, und erst wenn der Broker nichts
 *     mehr hat, der Merker.
 *   - Nicht zu fragen -> KEIN Merker; alle fluechtigen Themen des Stamms
 *     gehen mit leerer Nutzlast vor dem gueltigen Wert hinaus.
 * Gefragt wird hoechstens alle 30 Minuten je Stamm (retain_altlast_gefragt),
 * damit ein Broker, der das Lesen verweigert, nicht jede Minute 24 leere
 * Nachrichten je Fahrzeug bekommt.
 *
 * Merker retain_altlast_bestaetigt im Datenordner, eine Zeile je Stamm
 * "leer-bestaetigt <praefix>/<fahrzeug>: <Themenliste>": ein anderes Praefix,
 * ein weiteres Fahrzeug oder eine laengere Liste gilt nicht, und die Merker
 * der Vorfassungen (retain_zeitbezug_geraeumt, mqtt_fluechtig_abgeraeumt)
 * haben einen anderen Namen und gelten deshalb ebenfalls nicht - die Merker
 * bis 1.1.16 entstanden auf den Sendeerfolg, der Textmerker galt nur fuer
 * das erste Fahrzeug (gemessen, Pruefung-MGiSmart-1.1.17, Faelle R1, R4, R5,
 * R8). purge_installation raeumt den Datenordner bei jedem Update; dann wird
 * einmal nachgefragt.
 */
function mg_mqtt_altlast_merker()
{
    return mg_paths()['datadir'] . '/retain_altlast_bestaetigt';
}

function mg_mqtt_altlast_gefragt_datei()
{
    return mg_paths()['datadir'] . '/retain_altlast_gefragt';
}

/** Die Zeilen einer kleinen Merkdatei, leere weggelassen. */
function mg_mqtt_merkzeilen($datei)
{
    if (!is_file($datei)) {
        return array();
    }
    $roh = @file_get_contents($datei);
    if ($roh === false) {
        return array();
    }
    return array_values(array_filter(preg_split('/\r?\n/', $roh), 'strlen'));
}

function mg_mqtt_altlast_kennung($stamm)
{
    return 'leer-bestaetigt ' . $stamm . ': ' . implode(' ', mg_mqtt_altlast_liste());
}

/** Traegt der Merker die Kennung dieses Stamms? */
function mg_mqtt_altlast_bestaetigt($stamm)
{
    return in_array(mg_mqtt_altlast_kennung($stamm),
                    mg_mqtt_merkzeilen(mg_mqtt_altlast_merker()), true);
}

/** Den Stamm als bestaetigt eintragen; ein Fehlschlag wird gemeldet. */
function mg_mqtt_altlast_bestaetigen($stamm)
{
    $f = mg_mqtt_altlast_merker();
    $neu = array();
    foreach (mg_mqtt_merkzeilen($f) as $z) {
        if (strpos($z, 'leer-bestaetigt ' . $stamm . ': ') !== 0) { $neu[] = $z; }
    }
    $neu[] = mg_mqtt_altlast_kennung($stamm);
    if (!mg_write_atomic($f, implode("\n", $neu) . "\n", 0644)) {
        mg_log_if_changed('retain_merker', 'Der Merker ' . $f . ' liess sich nicht'
            . ' schreiben; der Broker wird deshalb in 30 Minuten erneut gefragt.');
        return false;
    }
    return true;
}

/** Wann wurde fuer diesen Stamm zuletzt gefragt? 0 = nie oder unlesbar.
 *  Der Inhalt wird als Zahl geprueft, bevor mit ihm gerechnet wird. */
function mg_mqtt_altlast_gefragt($stamm)
{
    foreach (mg_mqtt_merkzeilen(mg_mqtt_altlast_gefragt_datei()) as $z) {
        if (preg_match('/^(\S+) ([0-9]{1,12})$/', $z, $t) && $t[1] === $stamm) {
            return (int) $t[2];
        }
    }
    return 0;
}

function mg_mqtt_altlast_fragen_merken($stamm)
{
    $f = mg_mqtt_altlast_gefragt_datei();
    $neu = array();
    foreach (mg_mqtt_merkzeilen($f) as $z) {
        if (strpos($z, $stamm . ' ') !== 0) { $neu[] = $z; }
    }
    $neu[] = $stamm . ' ' . time();
    return mg_write_atomic($f, implode("\n", $neu) . "\n", 0644);
}

/**
 * Welche Altwerte gehen in diesem Lauf mit leerer Nutzlast vor dem gueltigen
 * Wert hinaus? Rueckgabe array('lage' => 'erledigt'|'wartet'|'belegt'|
 * 'unbekannt', 'themen' => array(<volles Thema>, ...)).
 */
function mg_mqtt_altlast($stamm)
{
    if (mg_mqtt_altlast_bestaetigt($stamm)) {
        return array('lage' => 'erledigt', 'themen' => array());
    }
    $zuletzt = mg_mqtt_altlast_gefragt($stamm);
    $vergangen = time() - $zuletzt;
    if ($zuletzt > 0 && $vergangen >= 0 && $vergangen < 1800) {
        return array('lage' => 'wartet', 'themen' => array());
    }
    mg_mqtt_altlast_fragen_merken($stamm);
    $voll = array();
    foreach (mg_mqtt_altlast_liste() as $n) {
        $voll[] = $stamm . '/' . $n;
    }
    $f = mg_mqtt_rueckfrage($voll);
    if ($f['lage'] === 'ok') {
        $belegt = array_values(array_intersect($voll, array_keys($f['behalten'])));
        if (!$belegt) {
            if (mg_mqtt_altlast_bestaetigen($stamm)) {
                mg_log('MQTT: unter ' . $stamm . '/ steht keiner der frueher zurueckbehaltenen'
                    . ' Werte im Broker (' . count($voll) . ' Themen; vom Broker bestaetigt).');
            }
            return array('lage' => 'erledigt', 'themen' => array());
        }
        mg_log('MQTT: im Broker stehen noch zurueckbehaltene Altwerte unter ' . $stamm
            . '/ (' . implode(', ', array_map('basename', $belegt)) . ') - sie gehen mit leerer'
            . ' Nutzlast unmittelbar vor dem gueltigen Wert hinaus und werden danach nachgelesen.');
        return array('lage' => 'belegt', 'themen' => $belegt);
    }
    mg_log_if_changed('altlast_' . substr(md5($stamm), 0, 8), 'MQTT: der Broker liess sich nicht'
        . ' befragen (' . $f['grund'] . ') - die frueher zurueckbehaltenen Werte unter ' . $stamm
        . '/ gehen deshalb alle 30 Minuten mit leerer Nutzlast unmittelbar vor dem gueltigen'
        . ' Wert hinaus; ein Merker entsteht so nicht. Siehe README, Fassung 1.1.17.');
    return array('lage' => 'unbekannt', 'themen' => $voll);
}

/** Nach dem Abraeumen: steht noch etwas? Erst wenn nicht, der Merker. */
function mg_mqtt_altlast_nachlesen($stamm, array $themen)
{
    // Die leeren Nachrichten kamen ueber eigene Verbindungen (mosquitto_pub);
    // der Broker bekommt einen Augenblick, sie zu uebernehmen.
    usleep(300000);
    $f = mg_mqtt_rueckfrage($themen);
    if ($f['lage'] !== 'ok') {
        mg_log('MQTT: das Nachlesen unter ' . $stamm . '/ gelang nicht (' . $f['grund']
            . ') - kein Merker; in 30 Minuten wird wieder gefragt.');
        return false;
    }
    $rest = array_values(array_intersect($themen, array_keys($f['behalten'])));
    if ($rest) {
        mg_log('MQTT: unter ' . $stamm . '/ stehen nach dem Abraeumen noch zurueckbehaltene Werte ('
            . implode(', ', array_map('basename', $rest)) . ') - der Broker hat die leere'
            . ' Nachricht nicht uebernommen; kein Merker, in 30 Minuten wird wieder gefragt.');
        return false;
    }
    if (mg_mqtt_altlast_bestaetigen($stamm)) {
        mg_log('MQTT: die frueher zurueckbehaltenen Werte unter ' . $stamm . '/ sind abgeraeumt ('
            . count($themen) . ' Themen; vom Broker bestaetigt).');
    }
    return true;
}

/** Eine vollstaendige mosquitto_pub-Zeile fuer ein Thema. */
function mg_mqtt_zeile($thema, $wert)
{
    return mg_broker_umgebung() . 'mosquitto_pub' . mg_broker_args()
         . (mg_mqtt_behalten($thema, $wert) ? ' -r' : '')
         . ' -t ' . mg_shell_arg($thema)
         . ' -m ' . mg_shell_arg($wert);
}

function mg_mqtt_senden($nr, $st)
{
    $cfg = mg_config();
    if (empty($cfg['mqtt_ein']) || !mg_has_mosquitto()) {
        return 0;
    }
    mg_praefix_haus_melden($cfg);   // 1.1.51: Praefix im gemeinsamen Bereich? melden, nicht anhalten
    $paare = mg_mqtt_argumente($nr, $st);
    if (!$paare) {
        return 0;
    }

    /* Nur senden, was sich geaendert hat.
     *
     * Achtundsechzig Themen je Fahrzeug und Minute waeren achtundsechzig
     * Prozesse je Minute - auf einem LoxBerry mit SD-Karte ist das kein
     * Schoenheitsfehler. Im Beharrungszustand aendert sich fast nichts.
     * Alle halbe Stunde geht der ganze Satz hinaus, damit ein neu gestarteter
     * Broker die behaltenen Werte wiederbekommt. */
    $merk = mg_paths()['tmp'] . '/veroeffentlicht' . (int) $nr . '.json';
    $alt = mg_json_lesen($merk);
    $vollstaendig = (!isset($alt['zeit']) || (time() - (int) $alt['zeit']) > 1800
                     || !isset($alt['werte']) || !is_array($alt['werte'])
                     || array_keys($alt['werte']) !== array_keys($paare));
    $zu_senden = array();
    foreach ($paare as $thema => $wert) {
        if ($vollstaendig || !isset($alt['werte'][$thema])
            || (string) $alt['werte'][$thema] !== (string) $wert) {
            $zu_senden[$thema] = $wert;
        }
    }

    /* Die Altlast (mg_mqtt_altlast()). Das steht VOR der Pruefung "nichts
     * geaendert", damit die Abraeumung nicht auf die naechste Aenderung
     * wartet; der gueltige Wert geht in derselben Datei ohne -r hinterher. */
    $stamm = trim((string) $cfg['mqtt_praefix'], '/ ') . '/' . (int) $nr;
    $altlast = mg_mqtt_altlast($stamm);
    $raeumen = array();
    foreach ($altlast['themen'] as $thema) {
        if (array_key_exists($thema, $paare)) {
            $raeumen[] = $thema;
            $zu_senden[$thema] = $paare[$thema];
        }
    }
    if (!$zu_senden) {
        return 0;
    }

    /* DIE ARGUMENTE FUEHRT PHP AN, DIE SCHALE ZERLEGT NICHTS MEHR.
     *
     * Bis 1.1.2 stand hier eine Schleife, die eine Datei mit Tabulatoren
     * zurueckgelesen hat:
     *
     *     'while IFS="\t" read -r t v; do ...'
     *
     * Das ist ein EINFACH angefuehrter PHP-String - an die Schale ging
     * woertlich IFS="\t", und in einer POSIX-Schale sind das die beiden
     * Zeichen Backslash und t, nicht der Tabulator. Gemessen mit dash ueber
     * die echten 68 Themen: 26 bekamen den ganzen Zeileninhalt als
     * Themennamen und eine LEERE Nutzlast - und leer zusammen mit -r loescht
     * ein behaltenes Thema -, die uebrigen 42 brachen am ersten "t" ihres
     * Namens ab. Kein einziges Thema kam richtig an.
     *
     * Jetzt schreibt PHP eine fertige Befehlsdatei: jedes Argument geht durch
     * mg_shell_arg(). Es gibt kein Trennzeichen mehr, das falsch verstanden
     * werden koennte. */
    $p = mg_paths();
    $zeilen = '';
    foreach ($raeumen as $thema) {
        $zeilen .= mg_broker_umgebung() . 'mosquitto_pub' . mg_broker_args()
                 . ' -r -t ' . mg_shell_arg((string) $thema) . " -m '' || exit 1\n";
    }
    foreach ($zu_senden as $thema => $wert) {
        $zeilen .= mg_mqtt_zeile($thema, $wert) . ' || exit 1' . "\n";
    }
    if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
    $tmp = $p['tmp'] . '/publish.' . getmypid() . '.' . mt_rand(1000, 9999) . '.sh';
    if (!mg_write_atomic($tmp, $zeilen, 0600)) {
        return 0;
    }
    $out = array();
    @exec('sh ' . escapeshellarg($tmp) . ' 2>&1', $out, $rc);
    @unlink($tmp);
    if ($rc !== 0) {
        mg_log_if_changed('mqtt', 'Veroeffentlichung fehlgeschlagen: '
            . trim(implode(' ', array_slice($out, 0, 2))));
        return 0;
    }
    mg_write_json($merk, array('zeit' => $vollstaendig ? time() : (int) $alt['zeit'],
        'werte' => $paare), 0600);
    // Der Merker entsteht erst aus der Antwort des Brokers, nie aus dem
    // Senden: war einiges belegt, jetzt nachlesen.
    if ($raeumen && $altlast['lage'] === 'belegt') {
        mg_mqtt_altlast_nachlesen($stamm, $raeumen);
    }
    mg_log_if_changed('mqtt', 'Veroeffentlichung laeuft (' . count($paare)
        . ' Themen je Fahrzeug)');
    return count($zu_senden);
}

/**
 * Kommt am Ende der Schale wieder das an, was hineingegeben wurde?
 *
 * Geprueft wird die WIRKUNG, nicht die Schreibweise: die erzeugten
 * Befehlszeilen laufen wirklich durch "sh" - nur steht statt mosquitto_pub
 * ein "set --", das die Argumente uebernimmt und Thema und Nutzlast
 * zurueckgibt. Weicht auch nur eines ab, ist die Zeile rot.
 *
 * Genau diese Probe haette den Befund von 1.1.2 am ersten Tag gefunden, und
 * sie braucht keinen Broker, kein Netz und kein Fahrzeug.
 *
 * Rueckgabe: array(ok, text)
 */
function mg_mqtt_probe($nr = 1)
{
    $paare = mg_mqtt_argumente($nr, mg_state($nr));
    if (!$paare) {
        return array(2, '');
    }
    /* Die Probendatei liegt unter data/, nicht unter /tmp - anders als die
     * Sendedatei, die jede Minute geschrieben wird und deshalb auf die
     * Ramdisk gehoert. Grund: /tmp ist nicht ueberall dasselbe Verzeichnis.
     * Auf einem LoxBerry schon; auf einem Pruefstand sehen PHP und die Schale
     * unter /tmp unter Umstaenden verschiedene Orte, und dann scheitert die
     * Probe an der Umgebung statt am Pruefling - gemessen am 27.08.2026, sie
     * meldete 1 von 68, und die eine war die Fehlermeldung der Schale.
     * data/ leitet sich aus LBHOMEDIR ab und ist damit ueberall derselbe Ort.
     * Eine Pruefzeile, die nur auf dem Geraet laufen kann, ist keine. */
    $p = mg_paths();
    if (!is_dir($p['datadir'])) { @mkdir($p['datadir'], 0775, true); }
    $datei = $p['datadir'] . '/probe.' . getmypid() . '.' . mt_rand(1000, 9999) . '.sh';
    /* Aus "mosquitto_pub … -r -t <thema> -m <wert>" wird "set -- … -r -t
     * <thema> -m <wert>". Die Argumente sind dann $(n-2) und $n; gedruckt
     * werden sie mit einem Trennzeichen, das in keinem Thema vorkommen kann. */
    $zeilen = '';
    foreach ($paare as $thema => $wert) {
        $zeilen .= 'set -- -t ' . mg_shell_arg($thema) . ' -m ' . mg_shell_arg($wert)
                 . '; printf \'%s\\034%s\\n\' "$2" "$4"' . "\n";
    }
    /* Seit dem Zeichensatz-Befund 01.11.2026: eine Zeile mit Halbgeviertstrich und Umlaut. Sie prueft auch dann, wenn gerade kein Wert des
     * Fahrzeugs einen traegt, und zaehlt nicht mit: Die Zahl hinter dem Schraegstrich bleibt die der Themen. */
    $zeichen = "22:00\xE2\x80\x9306:00, gr\xC3\xBCn";
    $zeilen .= 'set -- -t ' . mg_shell_arg('probe/zeichen') . ' -m ' . mg_shell_arg($zeichen)
             . '; printf \'%s\\034%s\\n\' "$2" "$4"' . "\n";
    if (!mg_write_atomic($datei, $zeilen, 0600)) {
        return array(2, '');
    }
    $out = array();
    @exec('sh ' . escapeshellarg($datei) . ' 2>&1', $out, $rc);
    @unlink($datei);
    $themen = array_keys($paare);
    $zeichen_ok = (array_pop($out) === 'probe/zeichen' . chr(28) . $zeichen);
    if ($rc !== 0 || count($out) !== count($themen)) {
        return array(0, count($out) . '/' . count($themen));
    }
    $richtig = 0;
    foreach ($themen as $i => $thema) {
        $teile = explode(chr(28), $out[$i], 2);
        if ($teile[0] === $thema
            && isset($teile[1]) && $teile[1] === (string) $paare[$thema]) {
            $richtig++;
        }
    }
    return array(($richtig === count($themen) && $zeichen_ok) ? 1 : 0,
        $richtig . '/' . count($themen) . ($zeichen_ok ? '' : ' - ' . mg_t('PRUEF.MQTT_ZEICHEN')));
}


/* ==================================================================
 * Lebenszeichen und Fehlerzweig (seit 1.1.18, Befund M3)
 *
 * Bis 1.1.17 ging bei einem unveraenderten Lauf NICHTS hinaus, und bei einem
 * Lesefehler auch nicht: ok blieb im virtuellen Eingang auf der letzten 1,
 * und ein toter Takt war von einem gesunden nicht zu unterscheiden
 * (Regeln/07, "Lebenszeichen aus vier Themen", "bei Fehlschlag
 * ausschliesslich ok=0").
 *   <praefix>/status/ts       Unix-Sekunden des Laufs
 *   <praefix>/status/zaehler  0...999, laeuft um
 * Beide je Lauf, am Aenderungsfilter vorbei, NIE zurueckbehalten (sie
 * stehen nicht in mg_mqtt_retain_liste()). Das vierte Thema aus Regeln/07,
 * status/<dienst>, gibt es hier nicht: die Linie hat keinen Dauerlaeufer.
 * ================================================================== */

/** Die Lebenszeichen-Themen fuer die Tabelle im Reiter MQTT. */
function mg_mqtt_status_themen()
{
    return array('status/ts' => 'MQTT.STATUS_TS', 'status/zaehler' => 'MQTT.STATUS_ZAEHLER',
                 'status/ok' => 'MQTT.STATUS_OK', 'status/befehle' => 'MQTT.STATUS_BEFEHLE');
}

/**
 * Einige Themen in EINER Schale senden, jedes Argument angefuehrt.
 * Zurueckbehalten wird nach mg_mqtt_behalten() - fuer die Themen dieses
 * Abschnitts also nie. Rueckgabe: true, wenn jeder Aufruf mit 0 endete (der
 * Broker hat die Nachricht angenommen - mehr sagt das nicht).
 */
function mg_mqtt_einzeln(array $paare)
{
    if (!$paare || !mg_has_mosquitto()) {
        return false;
    }
    $zeilen = '';
    foreach ($paare as $thema => $wert) {
        $zeilen .= mg_mqtt_zeile((string) $thema, (string) $wert) . ' || exit 1' . "\n";
    }
    $p = mg_paths();
    if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
    $tmp = $p['tmp'] . '/einzeln.' . getmypid() . '.' . mt_rand(1000, 9999) . '.sh';
    if (!mg_write_atomic($tmp, $zeilen, 0600)) {
        return false;
    }
    $out = array();
    $rc = 0;
    @exec('sh ' . escapeshellarg($tmp) . ' 2>&1', $out, $rc);
    if (is_file($tmp)) { @unlink($tmp); }
    if ($rc !== 0) {
        mg_log_if_changed('mqtt_einzeln', 'Lebenszeichen/ok nicht gesendet: '
            . trim(implode(' ', array_slice($out, 0, 2))));
        return false;
    }
    return true;
}

/* ==================================================================
 * Welle Bild 19 (1.1.26): Namen fuer Vorlagen und Reiter - an EINER Stelle.
 *
 * Bis 1.1.25 setzten mg_vorlage(), mg_vorlage_vo() und der Reiter die Titel
 * je fuer sich zusammen, uebersetzt; die Baustein-Listen des Musterprojekts
 * brauchen dieselben Namen wie die Vorlage. Sprachregel (Regeln/07,
 * 13.10.2026): Titel von Behaeltern und Befehlen fest deutsch, nur die
 * Kommentare uebersetzt - ein Import in eine englische Oberflaeche ergibt
 * dieselben Bausteinnamen wie im Musterprojekt.
 * ================================================================== */

/** Ein Satz fest auf Deutsch (Englisch als Rueckfall), je Schluessel einmal gelesen. */
function mg_t_fest($schluessel)
{
    static $fest = array();
    if (!isset($fest[$schluessel])) {
        $fest[$schluessel] = mg_t_in($schluessel, 'de');
    }
    return $fest[$schluessel];
}

/** Der Name eines Fahrzeugs aus den Einstellungen, sonst "MG <n>". */
function mg_fahrzeugname($nr = 1, $cfg = null)
{
    $fz = mg_fahrzeuge($cfg);
    return isset($fz[(int) $nr]) ? $fz[(int) $nr]['name'] : ('MG ' . (int) $nr);
}

/** Behaeltertitel: '<Name> (Gesamt)' usw. bzw. '<Name> (Steuerbefehle)' fuer $art = 'befehle'. */
function mg_behaelter_titel($nr = 1, $art = 'mg', $cfg = null)
{
    $zn = mg_zeilen();
    $bez = ($art === 'befehle') ? 'VORLAGE.BEFEHLE' : (isset($zn[$art]) ? $zn[$art]['bez'] : $zn['mg']['bez']);
    return mg_fahrzeugname($nr, $cfg) . ' (' . mg_t_fest($bez) . ')';
}

/** Titel eines Eingangsbefehls: MG_<FELD>, ab Fahrzeug 2 MG<n>_<FELD> (Fahrzeug 1 behaelt die Titel aus 1.0.8). */
function mg_eingangsname($feld, $nr = 1)
{
    return (((int) $nr > 1) ? ('MG' . (int) $nr . '_') : 'MG_') . $feld;
}

/** Titel eines Ausgangsbefehls: "MG <deutscher Befehlstext>", ab Fahrzeug 2 "MG<n> ...". */
function mg_befehl_titel($befehl, $nr = 1)
{
    $liste = mg_befehle();
    $bez = isset($liste[$befehl]) ? $liste[$befehl]['bez'] : $befehl;
    return (((int) $nr > 1) ? ('MG' . (int) $nr . ' ') : 'MG ') . mg_t_fest($bez);
}

/**
 * Der Formatplatzhalter des Werts in einem analogen Ausgangsbefehl (E16).
 * Bis 1.1.25 stand dort das blanke <v>; wie Loxone es formatiert, ist nicht
 * gemessen - mit "80.0" haette der Endpunkt jeden Ziel-Ladestand abgewiesen
 * (er nimmt nur 40, 50 ... 100), ebenso Stufe, Ampere und Sekunden. <v.0>
 * traegt keine Nachkommastelle - so schreiben es die Hausvorlagen und das
 * LoxBerry-Plugins Musterprojekt. Die Klima-Zieltemperatur rundet das Plugin
 * ohnehin auf ganze Grad.
 */
function mg_befehl_platzhalter()
{
    return '<v.0>';
}

/* ==================================================================
 * Welle Bild 19 (1.1.26, Entwurf Welle 19 mg E4): der Laufzaehler.
 *
 * Die HTTP-Zeile hatte kein taugliches Lebenszeichen: ALTER steht im
 * Normalbetrieb auf 0 oder 1 (Minutentakt, Minuten gerundet), FZALTER beim
 * Laden und Fahren, THEMEN ist fest. Steht der LoxBerry, behalten alle
 * Eingaenge im Miniserver ihren letzten Wert - eine Analogwertvalidierung
 * erkennt das nur an einem Wert, der sich sonst sicher aendert. Der Zaehler
 * geht bei JEDEM Minutenlauf von bin/cron.php eins weiter (0 bis 999, dann
 * wieder 0), gleich nach der Wurzelpruefung - auch ohne Einrichtung und wenn
 * vom Broker nichts kommt. Der Endpunkt liest ihn nur. Er liegt in tmp (auf
 * der Anlage /tmp, im Arbeitsspeicher): nach einem Neustart steht -1 bis zum
 * ersten Lauf. Bis 1.1.25 gab es denselben Zaehler nur fuer status/zaehler und
 * nur bei eingeschalteter eigener MQTT-Veroeffentlichung; jetzt speist dieser
 * Zaehler auch dieses Thema (das weiter nur mit mqtt_ein hinausgeht).
 * ================================================================== */

/** Die Datei des Laufzaehlers (derselbe Name wie bis 1.1.25 fuer status/zaehler). */
function mg_laufzaehler_datei()
{
    $p = mg_paths();
    return $p['tmp'] . '/lebenszeichen_zaehler';
}

/**
 * 1.1.30 (Fremdpruefung T3-1): liegt die Upgrade-Marke <datadir>.upgrade_laeuft (preupgrade.sh, Unixzeit) frisch?
 * Gilt bis 3600 s; unlesbar oder aus der Zukunft gilt sie nicht (Regeln/06, wie bb_marke_liegt() der
 * Befehlsbruecke) - eine abgebrochene Installation legt den Takt hoechstens eine Stunde still.
 */
function mg_upgrade_marke_liegt($jetzt = null)
{
    $p = mg_paths();
    if ($p['lbhome'] === '') {
        return false;
    }
    $f = $p['datadir'] . '.upgrade_laeuft';
    if (!is_file($f)) {
        return false;
    }
    $jetzt = ($jetzt === null) ? time() : (int) $jetzt;
    $t = trim((string) @file_get_contents($f));
    if (!preg_match('/^[0-9]{1,12}\z/', $t)) {
        return false;
    }
    $t = (int) $t;
    return $t <= $jetzt + 300 && $jetzt - $t < 3600;
}

/** Der Stand des Laufzaehlers, -1 = seit dem Start noch kein Lauf. */
function mg_laufzaehler()
{
    $f = mg_laufzaehler_datei();
    $alt = is_file($f) ? trim((string) @file_get_contents($f)) : '';
    return preg_match('/^[0-9]{1,3}$/', $alt) ? (int) $alt : -1;
}

/** Den Laufzaehler eins weiter setzen (nur bin/cron.php); Rueckgabe der neue Stand. */
function mg_laufzaehler_weiter()
{
    $p = mg_paths();
    $alt = mg_laufzaehler();
    $n = ($alt >= 0) ? (($alt + 1) % 1000) : 0;
    if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
    mg_write_atomic(mg_laufzaehler_datei(), (string) $n);
    return $n;
}

/** Das Lebenszeichen eines Laufs; der Zaehler liegt im Zwischenspeicher. Seit 1.1.26
 *  zaehlt ihn bin/cron.php bei jedem Lauf (mg_laufzaehler_weiter()); hier wird er nur gelesen. */
function mg_mqtt_lebenszeichen($cfg = null, $ok = null)
{
    if ($cfg === null) {
        $cfg = mg_config();
    }
    $praefix = trim((string) $cfg['mqtt_praefix'], '/ ');
    if (empty($cfg['mqtt_ein']) || $praefix === '' || !mg_has_mosquitto()) {
        return false;
    }
    $n = mg_laufzaehler();
    if ($n < 0) {
        $n = mg_laufzaehler_weiter();   // Aufruf ausserhalb des Minutenlaufs
    }
    $paare = array(
        $praefix . '/status/ts' => (string) time(),
        $praefix . '/status/zaehler' => (string) $n,
    );
    /* Gruppe 39 (1.1.28, 2.1): status/ok - 1 = dieser Lauf hat eingelesen,
     * 0 = nicht; fluechtig, unter Gateway V2 Noncached. */
    if ($ok !== null) {
        $paare[$praefix . '/status/ok'] = $ok ? '1' : '0';
    }
    return mg_mqtt_einzeln($paare);
}

/**
 * Der Fehlerzweig des Takts: je Fahrzeug ok=0, fluechtig. Die Zustaende
 * bleiben unberuehrt - sie sind das Letzte, was wirklich gemessen wurde
 * (Regeln/07, "Ueber MQTT geht bei einer Stoerung nur das Signal hinaus").
 * Im Merker der Veroeffentlichung steht ok danach auf 0, damit der naechste
 * gelungene Lauf die 1 wieder sendet - der Aenderungsfilter hielte sie sonst
 * zurueck, und ok bliebe im Miniserver auf 0.
 */
function mg_mqtt_ok_null($cfg = null)
{
    if ($cfg === null) {
        $cfg = mg_config();
    }
    $praefix = trim((string) $cfg['mqtt_praefix'], '/ ');
    if (empty($cfg['mqtt_ein']) || $praefix === '' || !mg_has_mosquitto()) {
        return false;
    }
    $paare = array();
    foreach (mg_fahrzeuge($cfg) as $nr => $fz) {
        $paare[$praefix . '/' . (int) $nr . '/ok'] = '0';
    }
    if (!$paare || !mg_mqtt_einzeln($paare)) {
        return false;
    }
    $p = mg_paths();
    foreach (mg_fahrzeuge($cfg) as $nr => $fz) {
        $merk = $p['tmp'] . '/veroeffentlicht' . (int) $nr . '.json';
        $alt = mg_json_lesen($merk);
        $thema = $praefix . '/' . (int) $nr . '/ok';
        if (isset($alt['werte']) && is_array($alt['werte']) && isset($alt['werte'][$thema])) {
            $alt['werte'][$thema] = '0';
            mg_write_json($merk, $alt, 0600);
        }
    }
    return true;
}

/**
 * Die Abo-Datei des MQTT-Gateways: config/plugins/<ordner>/mqtt_subscriptions.cfg
 * (seit 1.1.18, Befund M8; Bauart eb_abo_datei() aus Einspeisebremse 0.9.28,
 * abfahrt_abo_datei() aus Abfahrts-Assistent 1.6.17).
 *
 * Das Gateway (V1) liest sie selbst und abonniert jede Zeile (Regeln/07, am
 * Geraet belegt 13.09.2026). Das Archiv bringt sie mit dem Vorgabepraefix mg/#
 * mit; das Praefix ist einstellbar, deshalb fuehrt der Reiter MQTT sie beim
 * Speichern nach und der Minutentakt ebenso (ein Update legt die Datei des
 * Archivs zurueck) - geschrieben wird nur, wenn sie abweicht, mit
 * Protokollzeile. Rueckgabe: array(Pfad, traegt das Abo).
 */
function mg_abo_datei($praefix, $schreiben = false)
{
    $p = mg_paths();
    $dir = dirname($p['config']);
    $pfad = $dir . '/mqtt_subscriptions.cfg';
    $soll = trim((string) $praefix, '/ ') . '/#';
    if ($p['lbhome'] === '' || $soll === '/#') {
        return array($pfad, false);
    }
    $roh = is_readable($pfad) ? (string) @file_get_contents($pfad) : '';
    $da = in_array($soll, array_map('trim', preg_split('/\r?\n/', $roh)), true);
    if ($schreiben && $roh !== $soll . "\n" && is_dir($dir)) {
        if (mg_write_atomic($pfad, $soll . "\n", 0644)) {
            mg_log('MQTT: Gateway-Abo nachgefuehrt: ' . $soll . ' (mqtt_subscriptions.cfg)');
            $da = true;
        } else {
            mg_log_if_changed('abo_datei', 'MQTT: ' . $pfad . ' liess sich nicht schreiben - das'
                . ' Gateway (V1) abonniert ' . $soll . ' dann nicht von selbst.');
        }
    }
    return array($pfad, $da);
}

/* ==================================================================
 * Verwaiste Themen aus 1.1.0 bis 1.1.2 aufraeumen
 *
 * Die kaputte Veroeffentlichung jener Fassungen hat unter dem eigenen Praefix
 * Themen angelegt, die es nie geben sollte: solche mit einem Tabulator und dem
 * Wert IM Namen, und solche, deren Name am ersten "t" abbrach. Sie liegen
 * BEHALTEN im Broker und verschwinden von selbst nicht mehr - auch dann nicht,
 * wenn das Plugin jetzt richtig sendet.
 *
 * Geloescht wird nur, was unterhalb des EIGENEN Praefix liegt und in der
 * heutigen Themenliste nicht vorkommt. Fremde Themen werden nicht angefasst,
 * und die Liste wird dem Bediener vorher gezeigt.
 * ================================================================== */

/**
 * Alle Themen unter dem eigenen Praefix, die zurueckbehalten im Broker liegen
 * und heute nicht mehr vorkommen - gefragt ueber mg_mqtt_rueckfrage().
 *
 * Rueckgabe array('lage' => 'ok'|'unbekannt', 'grund' => Text,
 *                 'themen' => array(thema => wert)).
 * Bis 1.1.16 fragte mosquitto_sub; abgewiesene Anmeldung und abgelehnter
 * Filter ergaben eine leere Liste, und die Oberflaeche meldete "0 verwaiste
 * Themen gefunden" bzw. "0 geloescht" (in WSL gemessen,
 * Pruefung-MGiSmart-1.1.17, Faelle V1, V2, V4). Gezaehlt wurde dabei auch,
 * was nur gerade gesendet, nicht zurueckbehalten war.
 */
function mg_mqtt_verwaiste_lage()
{
    $cfg = mg_config();
    $aus = array('lage' => 'ok', 'grund' => '', 'themen' => array());
    $praefix = trim((string) $cfg['mqtt_praefix'], '/ ');
    if ($praefix === '') {
        return $aus;
    }
    $f = mg_mqtt_rueckfrage(array($praefix . '/#'));
    if ($f['lage'] !== 'ok') {
        $aus['lage'] = 'unbekannt';
        $aus['grund'] = $f['grund'];
        return $aus;
    }
    $soll = array();
    foreach (mg_fahrzeuge($cfg) as $nr => $fz) {
        foreach (mg_mqtt_argumente($nr, mg_state($nr)) as $thema => $wert) {
            $soll[$thema] = 1;
        }
    }
    // seit 1.1.19 (A1): gateway/anmeldung ist ein eigenes Thema, nicht verwaist
    $soll[$praefix . '/gateway/anmeldung'] = 1;
    foreach ($f['behalten'] as $thema => $wert) {
        if (!isset($soll[$thema])
            && strncmp((string) $thema, $praefix . '/', strlen($praefix) + 1) === 0) {
            $aus['themen'][$thema] = $wert;
        }
    }
    ksort($aus['themen']);
    return $aus;
}

/**
 * Die uebergebenen Themen im Broker loeschen (leere Nutzlast, behalten).
 * Rueckgabe: array(anzahl, fehlertext) - die Anzahl nach dem Nachlesen.
 */
function mg_mqtt_verwaiste_loeschen($themen)
{
    $cfg = mg_config();
    $praefix = trim((string) $cfg['mqtt_praefix'], '/ ');
    if ($praefix === '') {
        return array(0, '');
    }
    /* Fail closed gegen die Selbstkollision. Gesendet wird unter
     * mqtt_praefix, GEHORCHT wird unter prefix - dem Themenbaum des
     * Gateways. Sind beide gleich, oder liegt der des Gateways
     * unterhalb des eigenen, dann trifft "nur unterhalb des eigenen
     * Praefix" genau die behaltenen Themen des Gateways, und ein Klick
     * auf Aufraeumen loescht sie. Aeltere Konfigurationen koennen so
     * eingestellt sein - deshalb wird hier geprueft und nicht nur beim
     * Speichern. */
    $gw = trim((string) $cfg['prefix'], '/ ');
    if ($gw !== '' && ($gw === $praefix
            || strncmp($gw, $praefix . '/', strlen($praefix) + 1) === 0)) {
        return array(0, 'Eigenes MQTT-Praefix und Gateway-Praefix'
                        . ' kollidieren (' . $praefix . ') -'
                        . ' es wurde nichts geloescht');
    }
    if (!mg_has_mosquitto() || !$themen) {
        return array(0, '');
    }
    $zeilen = '';
    $gesendet = array();
    foreach ((array) $themen as $thema) {
        // Fail closed: nur unterhalb des eigenen Praefix. Ein Thema, das von
        // aussen hereingereicht wurde und woanders liegt, wird uebergangen.
        if (strncmp((string) $thema, $praefix . '/', strlen($praefix) + 1) !== 0) {
            continue;
        }
        $zeilen .= mg_broker_umgebung() . 'mosquitto_pub' . mg_broker_args()
                 . ' -r -t ' . mg_shell_arg((string) $thema) . " -m ''\n";
        $gesendet[] = (string) $thema;
    }
    if (!$gesendet) {
        return array(0, '');
    }
    $p = mg_paths();
    if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
    $datei = $p['tmp'] . '/aufraeumen.' . getmypid() . '.sh';
    if (!mg_write_atomic($datei, $zeilen, 0600)) {
        return array(0, 'Datei nicht schreibbar');
    }
    $out = array();
    @exec('sh ' . escapeshellarg($datei) . ' 2>&1', $out, $rc);
    @unlink($datei);
    if ($rc !== 0) {
        return array(0, trim(implode(' ', array_slice($out, 0, 2))));
    }
    // Gemeldet wird, was der Broker danach nicht mehr hat.
    usleep(300000);
    $f = mg_mqtt_rueckfrage($gesendet);
    $n = count($gesendet);
    $fehler = '';
    if ($f['lage'] === 'ok') {
        $rest = array_intersect($gesendet, array_keys($f['behalten']));
        $n -= count($rest);
        if ($rest) {
            $fehler = count($rest) . ' Themen stehen weiter im Broker: '
                . implode(', ', array_slice($rest, 0, 5));
        }
    }
    mg_log('Verwaiste MQTT-Themen geloescht: ' . $n . ($f['lage'] === 'ok'
        ? ' (vom Broker bestaetigt)' : ' (nicht nachgelesen: ' . $f['grund'] . ')'));
    // Der Merker der Veroeffentlichung wird verworfen, damit der naechste
    // Lauf den ganzen Satz neu sendet.
    foreach (mg_fahrzeuge($cfg) as $nr => $fz) {
        @unlink($p['tmp'] . '/veroeffentlicht' . (int) $nr . '.json');
    }
    return array($n, $fehler);
}

/**
 * Die Deinstallation: jedes zurueckbehaltene Thema dieses Plugins im Broker
 * leeren (bin/cron.php --mqtt-leeren, aufgerufen von uninstall/uninstall).
 *
 * Bis 1.1.16 blieben sie stehen - nach dem Entfernen des Plugins lieferte der
 * Broker bei jedem Neustart des MQTT-Gateways den letzten Ladestand, die
 * letzte Kennung usw. an den Miniserver (in WSL gemessen,
 * Pruefung-MGiSmart-1.1.17, Fall U1). Geleert wird unter
 * <mqtt_praefix>/<nummer>/<name> JEDES Thema, das eine Fassung je gesendet
 * haben kann (heute zurueckbehalten oder frueher) - auch unter einer
 * Fahrzeugnummer, die nicht mehr eingerichtet ist, soweit der Broker sie
 * nennt. Ist er nicht zu fragen: blind fuer die eingerichteten Fahrzeuge,
 * und das wird so gesagt. Die Themen des SAIC-Gateways (<prefix>/...) bleiben
 * unberuehrt; kollidieren beide Praefixe, wird gar nichts geloescht.
 * Rueckgabe array(rc, zeilen) - rc 0 in Ordnung, 1 Warnung.
 *
 * $praefix (seit 1.1.18, Befund M6): ein ANDERES eigenes Praefix als das
 * eingestellte - der Reiter MQTT raeumt damit beim Wechsel des Praefixes und
 * beim Ausschalten die Themen unter dem ALTEN ab. Bis 1.1.17 blieben dort 41
 * zurueckbehaltene Zustaende fuer immer liegen. Dieselbe Logik wie bei der
 * Deinstallation: Broker fragen, nur Themen dieses Plugins, Kollisionsschutz
 * gegen das Gateway-Praefix, nachlesen, Ergebnis melden.
 */
function mg_mqtt_leeren($praefix = null)
{
    $z = array();
    $cfg = mg_config();
    $praefix = trim((string) ($praefix === null ? $cfg['mqtt_praefix'] : $praefix), '/ ');
    if ($praefix === '' || strpbrk($praefix, '#+') !== false) {
        $z[] = '<INFO> Kein eigenes MQTT-Praefix eingestellt - im Broker ist nichts abzuraeumen.';
        return array(0, $z);
    }
    $gw = trim((string) $cfg['prefix'], '/ ');
    if ($gw !== '' && ($gw === $praefix
            || strncmp($gw, $praefix . '/', strlen($praefix) + 1) === 0)) {
        $z[] = '<WARNING> Eigenes MQTT-Praefix und Gateway-Praefix kollidieren (' . $praefix
            . ') - im Broker wurde nichts geloescht, sonst traefe es die Themen des Gateways.';
        return array(1, $z);
    }
    if (!mg_has_mosquitto()) {
        $z[] = '<WARNING> mosquitto_pub fehlt - die zurueckbehaltenen Themen unter ' . $praefix
            . '/ bleiben im Broker.';
        return array(1, $z);
    }
    $namen = array();
    foreach (array_keys(mg_mqtt_themen()) as $t) {
        $namen[substr($t, strlen('<n>/'))] = true;
    }
    $f = mg_mqtt_rueckfrage(array($praefix . '/#'));
    $ziel = array();
    if ($f['lage'] === 'ok') {
        $muster = '#^' . preg_quote($praefix, '#') . '/[0-9]{1,3}/(.+)$#';
        foreach (array_keys($f['behalten']) as $t) {
            if (preg_match($muster, (string) $t, $m) && isset($namen[$m[1]])) {
                $ziel[] = (string) $t;
            } elseif ((string) $t === $praefix . '/gateway/anmeldung') {
                // seit 1.1.19 (A1): der einzige eigene Zustand ausserhalb der Fahrzeuge
                $ziel[] = (string) $t;
            }
        }
        if (!$ziel) {
            $z[] = '<OK> Unter ' . $praefix . '/ liegt nichts dieses Plugins zurueckbehalten im'
                . ' Broker (vom Broker bestaetigt).';
            return array(0, $z);
        }
    } else {
        $n = max(1, mg_fahrzeug_anzahl($cfg));
        for ($i = 1; $i <= $n; $i++) {
            foreach (array_keys($namen) as $nm) {
                $ziel[] = $praefix . '/' . $i . '/' . $nm;
            }
        }
        $ziel[] = $praefix . '/gateway/anmeldung';
        $z[] = '<WARNING> Der Broker liess sich nicht befragen (' . $f['grund'] . ') - geleert'
            . ' werden blind die ' . count($ziel) . ' Themen der Fahrzeuge 1 bis ' . $n
            . ' samt ' . $praefix . '/gateway/anmeldung; ob es wirkte, ist nicht nachpruefbar.';
    }
    $zeilen = '';
    foreach ($ziel as $t) {
        $zeilen .= mg_broker_umgebung() . 'mosquitto_pub' . mg_broker_args()
                 . ' -r -t ' . mg_shell_arg($t) . " -m '' || echo MGFEHL\n";
    }
    $p = mg_paths();
    if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
    $datei = $p['tmp'] . '/leeren.' . getmypid() . '.sh';
    if (!mg_write_atomic($datei, $zeilen, 0600)) {
        $z[] = '<WARNING> Die Befehlsdatei liess sich nicht schreiben (' . $datei . ') - im Broker'
            . ' wurde nichts geleert.';
        return array(1, $z);
    }
    $out = array();
    @exec('sh ' . escapeshellarg($datei) . ' 2>&1', $out, $rc);
    @unlink($datei);
    $fehl = count(array_keys($out, 'MGFEHL', true));
    if ($f['lage'] !== 'ok') {
        $z[] = '<INFO> ' . (count($ziel) - $fehl) . ' leere Nachrichten gesendet, ' . $fehl
            . ' gescheitert.';
        return array(1, $z);
    }
    usleep(300000);
    $g = mg_mqtt_rueckfrage($ziel);
    if ($g['lage'] !== 'ok') {
        $z[] = '<WARNING> ' . count($ziel) . ' Themen leer gesendet; das Nachlesen gelang nicht ('
            . $g['grund'] . ') - nicht nachpruefbar.';
        return array(1, $z);
    }
    $rest = array_values(array_intersect($ziel, array_keys($g['behalten'])));
    if ($rest) {
        $z[] = '<WARNING> ' . count($rest) . ' von ' . count($ziel) . ' Themen stehen weiter im'
            . ' Broker: ' . implode(', ', array_slice($rest, 0, 10));
        return array(1, $z);
    }
    $z[] = '<OK> ' . count($ziel) . ' zurueckbehaltene Themen unter ' . $praefix . '/ geleert'
        . ' (vom Broker bestaetigt).';
    return array(0, $z);
}

/**
 * Die Deinstallation, zweiter Teil (seit 1.1.18, Bauliste G7 Schritt 5): die
 * zurueckbehaltenen Themen des GATEWAYS unter <prefix>/ leeren - aufgerufen
 * von uninstall/uninstall ueber bin/cron.php --gateway-leeren, und NUR, wenn
 * dort zuvor ein Container mit den eigenen Labels entfernt wurde. Einen
 * handbetriebenen Gateway fasst das Skript nicht an, dessen Themen also auch
 * nicht.
 *
 * Welche Themen es sind, weiss nur der Broker - blind wird hier nichts
 * geleert. Nicht geleert wird ausserdem,
 *  - wenn das eigene Praefix mit dem Gateway-Praefix kollidiert (das raeumt
 *    mg_mqtt_leeren() nach seinen Regeln),
 *  - wenn eine zweite Installation dieses Plugins (ein anderer Ordner unter
 *    config/plugins mit einer mg.json) dasselbe Gateway-Praefix nutzt - ihr
 *    Gateway schreibt unter denselben Baum.
 * Rueckgabe array(rc, zeilen) - rc 0 in Ordnung, 1 Warnung.
 */
function mg_gateway_themen_leeren()
{
    $z = array();
    $cfg = mg_config();
    $gw = trim((string) $cfg['prefix'], '/ ');
    if ($gw === '') {
        $gw = 'saic';
    }
    if (strpbrk($gw, '#+') !== false) {
        $z[] = '<WARNING> Das Gateway-Praefix enthaelt # oder + - im Broker wurde nichts geleert.';
        return array(1, $z);
    }
    $eigen = trim((string) $cfg['mqtt_praefix'], '/ ');
    if ($eigen !== '' && ($eigen === $gw || strncmp($eigen, $gw . '/', strlen($gw) + 1) === 0
            || strncmp($gw, $eigen . '/', strlen($eigen) + 1) === 0)) {
        $z[] = '<WARNING> Gateway-Praefix und eigenes Praefix kollidieren (' . $gw . ') - die Themen'
            . ' des Gateways wurden nicht geleert.';
        return array(1, $z);
    }
    $p = mg_paths();
    foreach (glob($p['lbhome'] . '/config/plugins/*/mg.json') ?: array() as $f) {
        if (basename(dirname($f)) === $p['plugin']) {
            continue;
        }
        $d = json_decode((string) @file_get_contents($f), true);
        $ap = (is_array($d) && isset($d['prefix']) && is_string($d['prefix'])) ? trim($d['prefix'], '/ ') : '';
        if ($ap === '') {
            $ap = 'saic';
        }
        if ($ap === $gw) {
            $z[] = '<INFO> Eine weitere Installation (' . basename(dirname($f)) . ') nutzt dasselbe'
                . ' Gateway-Praefix ' . $gw . '/ - dessen Themen bleiben im Broker.';
            return array(0, $z);
        }
    }
    if (!mg_has_mosquitto()) {
        $z[] = '<WARNING> mosquitto_pub fehlt - die zurueckbehaltenen Themen des Gateways unter '
            . $gw . '/ bleiben im Broker.';
        return array(1, $z);
    }
    $f = mg_mqtt_rueckfrage(array($gw . '/#'));
    if ($f['lage'] !== 'ok') {
        $z[] = '<WARNING> Der Broker liess sich nicht befragen (' . $f['grund'] . ') - die Themen des'
            . ' Gateways unter ' . $gw . '/ wurden nicht geleert (blind geht es hier nicht).'
            . ' Von Hand: mosquitto_sub -t \'' . $gw . '/#\' --retained-only';
        return array(1, $z);
    }
    $ziel = array();
    foreach (array_keys($f['behalten']) as $t) {
        if (strncmp((string) $t, $gw . '/', strlen($gw) + 1) === 0) {
            $ziel[] = (string) $t;
        }
    }
    if (!$ziel) {
        $z[] = '<OK> Unter ' . $gw . '/ liegt nichts zurueckbehalten im Broker (vom Broker bestaetigt).';
        return array(0, $z);
    }
    $zeilen = '';
    foreach ($ziel as $t) {
        $zeilen .= mg_broker_umgebung() . 'mosquitto_pub' . mg_broker_args()
                 . ' -r -t ' . mg_shell_arg($t) . " -m '' || echo MGFEHL\n";
    }
    if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
    $datei = $p['tmp'] . '/gwleeren.' . getmypid() . '.sh';
    if (!mg_write_atomic($datei, $zeilen, 0600)) {
        $z[] = '<WARNING> Die Befehlsdatei liess sich nicht schreiben - die Themen des Gateways'
            . ' bleiben im Broker.';
        return array(1, $z);
    }
    $out = array();
    @exec('sh ' . escapeshellarg($datei) . ' 2>&1', $out, $rc);
    @unlink($datei);
    usleep(300000);
    $g = mg_mqtt_rueckfrage($ziel);
    if ($g['lage'] !== 'ok') {
        $z[] = '<WARNING> ' . count($ziel) . ' Themen des Gateways leer gesendet; das Nachlesen gelang'
            . ' nicht (' . $g['grund'] . ') - nicht nachpruefbar.';
        return array(1, $z);
    }
    $rest = array_values(array_intersect($ziel, array_keys($g['behalten'])));
    if ($rest) {
        $z[] = '<WARNING> ' . count($rest) . ' von ' . count($ziel) . ' Themen des Gateways stehen'
            . ' weiter im Broker: ' . implode(', ', array_slice($rest, 0, 10));
        return array(1, $z);
    }
    $z[] = '<OK> ' . count($ziel) . ' zurueckbehaltene Themen des Gateways unter ' . $gw
        . '/ geleert (vom Broker bestaetigt).';
    return array(0, $z);
}

/** Hausstandard: Gateway-Autostart aus general.json. */
function mg_mqtt_gateway_autostart()
{
    $m = mg_mqtt_gateway_info();
    return $m === null ? null : $m['autostart'];
}

/**
 * Zustand und FASSUNG des LoxBerry-MQTT-Gateways.
 *
 * Die Fassung steht als Mqtt.Gatewayversion in general.json (ab Werk 1). Sie
 * entscheidet, was der Anwender eintragen muss:
 *   V1  Das Abo wird von Hand eingetragen - ohne den Eintrag kommt am
 *       Miniserver nichts an. Das ist die haeufigste Fehlerursache ueberhaupt.
 *   V2  Das Gateway erkennt die Themengruppe selbst; in den Subscriptions
 *       werden nur noch die gewuenschten Datenpunkte angehakt.
 * Bis 1.1.0 stand hier pauschal der V1-Satz. Wer V2 fahrt, sucht danach einen
 * Eingabeplatz, den es nicht mehr gibt.
 *
 * Rueckgabe: null, wenn general.json nicht lesbar ist - sonst ein Feld mit
 * autostart (bool) und fassung (int, 0 = unbekannt).
 */
function mg_mqtt_gateway_info()
{
    $p = mg_paths();
    if ($p['lbhome'] === '') {
        return null;
    }
    $d = mg_json_lesen($p['lbhome'] . '/config/system/general.json');
    if (!isset($d['Mqtt']) || !is_array($d['Mqtt'])) {
        return null;
    }
    $auto = isset($d['Mqtt']['Gatewayautostart']) ? $d['Mqtt']['Gatewayautostart'] : null;
    $fassung = isset($d['Mqtt']['Gatewayversion']) ? (int) $d['Mqtt']['Gatewayversion'] : 0;
    return array(
        'autostart' => gesund_autostart($auto),
        'fassung' => $fassung,
    );
}

/* ==================================================================
 * Der Gateway-Container - das Plugin legt ihn selbst an (seit 1.1.18)
 *
 * Entscheidung 7 vom 30.09.2026. Bis 1.1.17 bot der Reiter "Gateway
 * einrichten" nur einen docker-Befehl zum Abtippen, und der trug so nicht:
 * 127.0.0.1 ohne --network host zeigt im Container auf den Container selbst,
 * die Broker-Anmeldung fehlte, SAIC_REST_URI zeigte auf gateway-sm-eu statt
 * auf die Vorgabe des Gateways (gateway-mg-eu). Am Geraet gab es keinen
 * Container.
 *
 * Grundsaetze:
 *   - Nur der EIGENE Container wird angefasst: gefunden ueber das Label
 *     de.loxberry.plugin.folder=<ordner> und gegengeprueft mit docker inspect
 *     auf beide Labels (folder UND name). Nie nach dem Namen allein - ein von
 *     Hand angelegter Container gleichen Namens bleibt unberuehrt.
 *   - Jeder docker-Aufruf argumentweise (proc_open mit Liste, keine Schale)
 *     und mit timeout.
 *   - Kennwoerter nie auf eine Befehlszeile: sie gehen ueber eine
 *     Umgebungsdatei (0600, umask 077), die nach docker run in jedem Fall
 *     geloescht wird. docker inspect zeigt sie trotzdem, und wer in der
 *     Gruppe docker ist, sieht sie - das sagt die Hilfe.
 *   - Kein Takt und kein Haken ruft run, stop oder rm (G6). Anlegen,
 *     Aktualisieren, Neustart und Entfernen laufen im Hintergrund
 *     (bin/gateway_vorgang.php): das Holen des Abbilds dauert Minuten, und ein
 *     haengendes Docker soll die Seite nicht aufhalten (a1, Verbesserungsbau
 *     01.10.2026; bis 1.1.20 liefen Neustart und Entfernen im Handler, bis
 *     etwa 2 min Wartezeit).
 *   - Neu anlegen nur sicher (a1): der alte Container wird angehalten und
 *     umbenannt und erst nach gelungenem docker run entfernt; sonst kommt er
 *     unveraendert zurueck.
 * ================================================================== */

/** Der Name des eigenen Containers. */
function mg_gw_name()
{
    return 'lb-' . mg_paths()['plugin'] . '-saic-gateway';
}

/** Pfad zum docker-Programm, oder ''. */
function mg_docker_bin()
{
    static $pfad = null;
    if ($pfad === null) {
        $out = array();
        @exec('command -v docker 2>/dev/null', $out);
        $k = isset($out[0]) ? trim($out[0]) : '';
        $pfad = ($k !== '' && is_file($k)) ? $k : '';
    }
    return $pfad;
}

/**
 * docker argumentweise ausfuehren, begrenzt durch timeout.
 * Rueckgabe array(rc, stdout, stderr); rc 124 heisst Zeitablauf, 127 docker
 * fehlt. proc_open mit einer Liste gibt es seit PHP 7.4 - keine Schale, also
 * kann kein Argument als Befehl gelesen werden.
 */
function mg_docker(array $args, $sekunden)
{
    $bin = mg_docker_bin();
    if ($bin === '' || !function_exists('proc_open')) {
        return array(127, '', 'docker fehlt');
    }
    $cmd = array('timeout', (string) max(1, (int) $sekunden), $bin);
    foreach ($args as $a) {
        $cmd[] = (string) $a;
    }
    $desk = array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
    $pipes = array();
    $proc = @proc_open($cmd, $desk, $pipes);
    if (!is_resource($proc)) {
        return array(127, '', 'proc_open gescheitert');
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $aus = array(1 => '', 2 => '');
    $offen = array(1 => $pipes[1], 2 => $pipes[2]);
    $runden = 0;
    while ($offen && $runden < 100000) {
        $runden++;
        $lesen = array_values($offen);
        $w = null;
        $e = null;
        if (@stream_select($lesen, $w, $e, 1) === false) {
            break;
        }
        foreach ($offen as $n => $h) {
            $t = fread($h, 65536);
            if ($t !== false && $t !== '' && strlen($aus[$n]) < 1048576) {
                $aus[$n] .= $t;
            }
            if (feof($h)) {
                fclose($h);
                unset($offen[$n]);
            }
        }
    }
    foreach ($offen as $h) {
        fclose($h);
    }
    $rc = mg_proc_abwarten($proc, 2);     // 1.1.32: mit Frist
    return array((int) $rc, $aus[1], $aus[2]);
}

/**
 * Ist Docker erreichbar? Rueckgabe array(lage, satz) mit lage
 * ok | fehlt | kein_zugriff | dienst_aus | haengt | fehler.
 * Bauart dk_zustand() aus Docker NG 1.3.9.
 */
function mg_docker_lage($sekunden = 10)
{
    if (mg_docker_bin() === '') {
        return array('fehlt', mg_t('GW.DOCKER_FEHLT'));
    }
    list($rc, $out, $err) = mg_docker(array('info', '--format', '{{.ServerVersion}}'), $sekunden);
    if ($rc === 0) {
        return array('ok', sprintf(mg_t('GW.DOCKER_OK'), trim($out)));
    }
    if ($rc === 124) {
        return array('haengt', sprintf(mg_t('GW.DOCKER_HAENGT'), (int) $sekunden));
    }
    $t = strtolower($err);
    if (strpos($t, 'permission denied') !== false) {
        return array('kein_zugriff', mg_t('GW.DOCKER_KEIN_ZUGRIFF'));
    }
    if (strpos($t, 'cannot connect') !== false || strpos($t, 'daemon running') !== false) {
        return array('dienst_aus', mg_t('GW.DOCKER_DIENST_AUS'));
    }
    return array('fehler', sprintf(mg_t('GW.DOCKER_FEHLER'), $rc) . ' ' . mg_kuerzen(trim($err), 200));
}

/** docker inspect eines Containers (Kennung oder Name); null, wenn es ihn nicht gibt. */
function mg_gw_inspect($ref, $sekunden = 20)
{
    list($rc, $out, ) = mg_docker(array('inspect', '--type', 'container', (string) $ref), $sekunden);
    if ($rc !== 0) {
        return null;
    }
    $d = json_decode($out, true);
    return (is_array($d) && isset($d[0]) && is_array($d[0])) ? $d[0] : null;
}

/** Traegt dieser Container BEIDE eigenen Labels? */
function mg_gw_ist_eigen($info)
{
    $l = (is_array($info) && isset($info['Config']['Labels']) && is_array($info['Config']['Labels']))
        ? $info['Config']['Labels'] : array();
    return isset($l['de.loxberry.plugin.folder'], $l['de.loxberry.plugin.name'])
        && $l['de.loxberry.plugin.folder'] === mg_paths()['plugin']
        && $l['de.loxberry.plugin.name'] === 'mgismart';
}

/**
 * Die eigenen Container: per Label gesucht, per inspect gegengeprueft.
 * Rueckgabe array(ok, liste) - ok false, wenn docker nicht zu fragen war.
 */
function mg_gw_eigene($sekunden = 20)
{
    list($rc, $out, ) = mg_docker(array('ps', '-a', '-q', '--no-trunc', '--filter',
        'label=de.loxberry.plugin.folder=' . mg_paths()['plugin']), $sekunden);
    if ($rc !== 0) {
        return array(false, array());
    }
    $liste = array();
    foreach (preg_split('/\s+/', trim($out)) as $id) {
        if (!preg_match('/^[0-9a-f]{12,64}\z/', $id)) {
            continue;
        }
        $info = mg_gw_inspect($id, $sekunden);
        if ($info !== null && mg_gw_ist_eigen($info)) {
            $liste[] = $info;
        }
    }
    return array(true, $liste);
}

/**
 * 1.1.39: Zeitangabe aus docker inspect (State.StartedAt) als Unix-Zeit, false wenn unlesbar. Docker schreibt bis zu
 * neun Nachkommastellen ("2026-11-07T21:46:20.707384631Z", Endnullen fallen weg); strtotime() von PHP 7.4 - der
 * Fassung von LoxBerry 3.0 bis 4.0 - liefert bei neun Stellen false, bei acht und weniger nicht; PHP 8.4 rechnet beides
 * (am Geraet und unter 7.4.33/8.4.27 gemessen 10.11.2026, Bauart wie Audioserver NG 0.9.8). Damit waren "seit" und "start"
 * bei fast jedem Start -1: "laeuft seit unbekannt", nie "wartet auf die Anmeldung", und das Startfenster des
 * Protokolls (b1) wurde nie gelesen.
 * Die Bruchteile der Sekunde zaehlen hier nicht.
 */
function mg_docker_zeit($s)
{
    if (!is_string($s) || $s === '' || strpos($s, '0001-01-01') === 0) {
        return false;   // Docker meldet einen nie gestarteten Container als 0001-01-01T00:00:00Z
    }
    $t = strtotime(preg_replace('/(\d{2}:\d{2}:\d{2})\.\d+/', '$1', $s));
    return ($t !== false && $t > 0) ? $t : false;
}

/** Kurzfassung des Zustands aus docker inspect. */
function mg_gw_kurz($info)
{
    $s = isset($info['State']) && is_array($info['State']) ? $info['State'] : array();
    $l = isset($info['Config']['Labels']) && is_array($info['Config']['Labels'])
        ? $info['Config']['Labels'] : array();
    $start = isset($s['StartedAt']) ? mg_docker_zeit((string) $s['StartedAt']) : false;
    return array(
        'id' => isset($info['Id']) ? substr((string) $info['Id'], 0, 12) : '',
        'id_voll' => isset($info['Id']) ? (string) $info['Id'] : '',
        'laeuft' => !empty($s['Running']),
        'status' => isset($s['Status']) ? (string) $s['Status'] : '',
        'neustarts' => isset($info['RestartCount']) ? (int) $info['RestartCount'] : 0,
        'seit' => ($start !== false && $start > 0) ? max(0, time() - $start) : -1,
        // b1 (seit 1.1.23): Startzeit fuer das Startfenster des Protokolls.
        'start' => ($start !== false && $start > 0) ? (int) $start : -1,
        'def' => isset($l['de.loxberry.plugin.def']) ? (string) $l['de.loxberry.plugin.def'] : '',
        'brokerhash' => isset($l['de.loxberry.plugin.brokerhash'])
            ? (string) $l['de.loxberry.plugin.brokerhash'] : '',
        // A4 (seit 1.1.19): Name des Abbilds und die Kennung, mit der er laeuft.
        'bild' => isset($info['Config']['Image']) && is_string($info['Config']['Image'])
            ? $info['Config']['Image'] : '',
        'abbild' => isset($info['Image']) && is_string($info['Image']) ? $info['Image'] : '',
    );
}

/** Der Fingerabdruck des Broker-Zugangs, der im Label des Containers steht (G4). */
function mg_gw_brokerhash($zugang)
{
    return substr(hash('sha256', $zugang['host'] . "\n" . (int) $zugang['port'] . "\n"
        . $zugang['user'] . "\n" . $zugang['pass']), 0, 12);
}

/**
 * Die Umgebungsdatei des Containers bauen (Variablen laut README des
 * Gateways, gelesen 30.09.2026). SAIC_REST_URI und SAIC_REGION werden
 * NICHT gesetzt - es gilt die Vorgabe des Gateways (gateway-mg-eu, eu; G0).
 * Rueckgabe array(ok, inhalt | grund).
 */
function mg_gw_env($cfg, $zugang)
{
    $user = is_string($cfg['saic_user']) ? $cfg['saic_user'] : '';
    $pass = is_string($cfg['saic_pass']) ? $cfg['saic_pass'] : '';
    if (trim($user) === '') {
        return array(false, mg_t('GW.FEHLT_USER'));
    }
    if ($pass === '') {
        return array(false, mg_t('GW.FEHLT_PASS'));
    }
    $prefix = trim((string) $cfg['prefix']) !== '' ? trim((string) $cfg['prefix']) : 'saic';
    $host = ($zugang['host'] === 'localhost') ? '127.0.0.1' : $zugang['host'];
    if (strpos($host, ':') !== false && $host[0] !== '[') {
        $host = '[' . $host . ']';
    }
    $v = array(
        'SAIC_USER' => $user,
        'SAIC_PASSWORD' => $pass,
        // --network host: 127.0.0.1 ist im Container der LoxBerry selbst.
        'MQTT_URI' => 'tcp://' . $host . ':' . (int) $zugang['port'],
        'MQTT_TOPIC' => $prefix,
        'HA_DISCOVERY_ENABLED' => 'False',
    );
    if ($zugang['user'] !== '') {
        $v['MQTT_USER'] = $zugang['user'];
        $v['MQTT_PASSWORD'] = $zugang['pass'];
    }
    $kap = array();
    $k = is_numeric($cfg['capacity']) ? (float) $cfg['capacity'] : 0;
    foreach ($cfg['vins'] as $vin) {
        if ($k > 0 && preg_match('/^[A-Za-z0-9]{6,32}\z/', (string) $vin)) {
            $kap[] = $vin . '=' . rtrim(rtrim(number_format($k, 1, '.', ''), '0'), '.');
        }
    }
    if ($kap) {
        $v['BATTERY_CAPACITY_MAPPING'] = implode(',', $kap);
    }
    $zeilen = '';
    foreach ($v as $name => $wert) {
        // Eine Zeile je Variable: ein Zeilenumbruch im Wert ergaebe eine zweite.
        if (preg_match('/[\r\n\x00]/', (string) $wert)) {
            return array(false, sprintf(mg_t('GW.WERT_ZEILENUMBRUCH'), $name));
        }
        $zeilen .= $name . '=' . $wert . "\n";
    }
    return array(true, $zeilen);
}

/** Geheimnisse in einem Text unkenntlich machen (Protokoll, Fehlerausgabe). */
function mg_gw_maskiert($text, $cfg = null)
{
    if ($cfg === null) {
        $cfg = mg_config();
    }
    $geheim = array($cfg['saic_pass'], $cfg['broker_pass'], $cfg['aktionstoken']);
    $g = mg_general_mqtt();
    if ($g !== null) {
        $geheim[] = $g['pass'];
    }
    foreach ($geheim as $s) {
        if (is_scalar($s) && strlen((string) $s) >= 3) {
            $text = str_replace((string) $s, '********', (string) $text);
        }
    }
    return (string) $text;
}

/** Datei des Hintergrundvorgangs, und der Merker "Container einer frueheren Installation" (G8). */
function mg_gw_vorgang_datei()
{
    return mg_paths()['datadir'] . '/gateway_vorgang.json';
}

/**
 * Die Merkdatei "dieses Plugin hat einen Gateway-Container angelegt"
 * (Nacharbeit 30.09., N1): config/plugins/<ordner>.gateway_angelegt, NEBEN
 * dem Konfigordner wie die Zweitschrift - sie uebersteht den purge eines
 * Upgrades. Inhalt: Kurzkennung und Zeit, Rechte 0600. uninstall liest nur,
 * OB sie da ist: fehlt docker, warnt es dann (rc 1), sonst nur eine INFO.
 * Kein Schluessel in mg.json - Sicherungen bleiben kompatibel.
 */
function mg_gw_merkdatei()
{
    $p = mg_paths();
    return dirname($p['backup']) . '/' . $p['plugin'] . '.gateway_angelegt';
}

function mg_gw_frueher_datei()
{
    return mg_paths()['datadir'] . '.gateway_frueher';
}

function mg_gw_vorgang_schreiben(array $d)
{
    $p = mg_paths();
    if (!is_dir($p['datadir'])) { @mkdir($p['datadir'], 0775, true); }
    return mg_write_json(mg_gw_vorgang_datei(), $d, 0600);
}

/** Laeuft der Prozess $pid wirklich als bin/gateway_vorgang.php? (argumentweise) */
function mg_gw_vorgang_prozess($pid)
{
    $pid = (int) $pid;
    if ($pid <= 0 || !is_readable('/proc/' . $pid . '/cmdline')) {
        return false;
    }
    $a = explode("\0", (string) @file_get_contents('/proc/' . $pid . '/cmdline'));
    return isset($a[1]) && basename($a[1]) === 'gateway_vorgang.php'
        && preg_match('#(^|/)php[0-9.]*$#', (string) $a[0]);
}

/**
 * Der Stand des Hintergrundvorgangs. zustand: keiner | gestartet | laeuft |
 * fertig | fehler | abgebrochen. "abgebrochen": die Datei sagt "laeuft",
 * aber der Prozess ist fort - oder er ist nach 20 s nie angelaufen.
 */
function mg_gw_vorgang()
{
    $d = mg_json_lesen(mg_gw_vorgang_datei());
    if (!isset($d['zustand'])) {
        return array('zustand' => 'keiner');
    }
    $d += array('start' => 0, 'pid' => 0, 'meldung' => '', 'schritt' => '');
    if ($d['zustand'] === 'laeuft' && !mg_gw_vorgang_prozess($d['pid'])) {
        $d['zustand'] = 'abgebrochen';
    }
    if ($d['zustand'] === 'gestartet' && time() - (int) $d['start'] > 20) {
        $d['zustand'] = 'abgebrochen';
    }
    return $d;
}

/** Das Programm des Hintergrundvorgangs. */
function mg_gw_vorgang_programm()
{
    $p = mg_paths();
    if ($p['lbhome'] !== '') {
        return $p['lbhome'] . '/bin/plugins/' . $p['plugin'] . '/gateway_vorgang.php';
    }
    return dirname(dirname(__DIR__)) . '/bin/gateway_vorgang.php';
}

/**
 * Die Auftraege des Hintergrundvorgangs (a1, Verbesserungsbau 01.10.2026):
 * eine Liste fuer Oberflaeche (mg_gw_vorgang_starten) und bin/gateway_vorgang.php.
 */
function mg_gw_auftraege()
{
    return array('anlegen', 'aktualisieren', 'neustart', 'entfernen');
}

/**
 * Der Satz zum Hintergrundvorgang je Auftrag (a1). $art: gestartet | seit |
 * laeuft. Ein unbekannter Auftrag nimmt die Saetze von "anlegen" (so hiess
 * der Vorgang bis 1.1.18, und eine alte Zustandsdatei traegt ihn).
 */
function mg_gw_vorgang_text($art, $vorgang)
{
    $t = array(
        'gestartet' => array('anlegen' => 'GW.VORGANG_GESTARTET', 'aktualisieren' => 'GW.VORGANG_GESTARTET_AKT',
                             'neustart' => 'GW.VORGANG_GESTARTET_NEUSTART',
                             'entfernen' => 'GW.VORGANG_GESTARTET_ENTFERNEN'),
        'seit' => array('anlegen' => 'GW.VORGANG_SEIT', 'aktualisieren' => 'GW.VORGANG_SEIT_AKT',
                        'neustart' => 'GW.VORGANG_SEIT_NEUSTART', 'entfernen' => 'GW.VORGANG_SEIT_ENTFERNEN'),
        'laeuft' => array('anlegen' => 'GW.VORGANG_LAEUFT_SCHON', 'aktualisieren' => 'GW.VORGANG_LAEUFT_AKT',
                          'neustart' => 'GW.VORGANG_LAEUFT_NEUSTART',
                          'entfernen' => 'GW.VORGANG_LAEUFT_ENTFERNEN'),
    );
    $a = isset($t[$art]) ? $art : 'laeuft';
    $v = (is_string($vorgang) && isset($t[$a][$vorgang])) ? $vorgang : 'anlegen';
    return mg_t($t[$a][$v]);
}

/**
 * Das Anlegen im Hintergrund starten. Kein Warten im Seitenaufbau: die Seite
 * zeigt danach "wird angelegt ... seit N s" und laedt sich neu, solange der
 * Vorgang laeuft. Gemeldet wird erst, wenn der Vorgang nachweislich
 * angelaufen ist (seine Prozessnummer steht in der Datei), nicht auf den
 * Rueckgabewert der Schale - die meldet nur, dass sie abgezweigt hat.
 * Rueckgabe array(ok, satz).
 */
function mg_gw_vorgang_starten($auftrag = 'anlegen')
{
    /* A4 (seit 1.1.19): zweiter Auftrag "aktualisieren"; a1 (Verbesserungsbau
     * 01.10.2026): dazu "neustart" und "entfernen" - sonst nichts. Ein
     * laufender Vorgang verhindert jeden zweiten, gleich welcher Art. */
    if (!in_array($auftrag, mg_gw_auftraege(), true)) {
        return array(false, mg_t('GW.VORGANG_START'));
    }
    $v = mg_gw_vorgang();
    if (in_array($v['zustand'], array('gestartet', 'laeuft'), true)) {
        return array(false, mg_gw_vorgang_text('laeuft', isset($v['vorgang']) ? $v['vorgang'] : ''));
    }
    $prog = mg_gw_vorgang_programm();
    if (!is_file($prog) || !function_exists('proc_open')) {
        return array(false, sprintf(mg_t('GW.VORGANG_FEHLT'), $prog));
    }
    if (!mg_gw_vorgang_schreiben(array('vorgang' => $auftrag, 'zustand' => 'gestartet',
            'start' => time(), 'pid' => 0, 'schritt' => '', 'meldung' => ''))) {
        return array(false, mg_t('GW.VORGANG_DATEI'));
    }
    $desk = array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'w'),
                  2 => array('file', '/dev/null', 'w'));
    $pipes = array();
    // setsid loest den Vorgang von Apache; "&" laesst die Schale sofort enden.
    $proc = @proc_open(array('sh', '-c', 'setsid "$0" "$@" </dev/null >/dev/null 2>&1 &',
        'php', $prog, $auftrag), $desk, $pipes);
    if (!is_resource($proc)) {
        return array(false, mg_t('GW.VORGANG_START'));
    }
    proc_close($proc);
    $satz = mg_gw_vorgang_text('gestartet', $auftrag);
    for ($i = 0; $i < 20; $i++) {
        $v = mg_gw_vorgang();
        if ($v['zustand'] !== 'gestartet') {
            return array(true, $satz);
        }
        usleep(100000);
    }
    return array(true, $satz);
}

/**
 * Den Container anlegen - vom Hintergrundvorgang gerufen.
 * Rueckgabe array(ok, satz, kurzkennung).
 */
function mg_gw_anlegen()
{
    $cfg = mg_config();
    list($lage, $satz) = mg_docker_lage();
    if ($lage !== 'ok') {
        return array(false, $satz, '');
    }
    $zugang = mg_broker_zugang($cfg);
    list($ok, $env) = mg_gw_env($cfg, $zugang);
    if (!$ok) {
        return array(false, $env, '');
    }
    $name = mg_gw_name();
    /* a1 (Verbesserungsbau 01.10.2026): angehaltene Reste eines frueheren
     * Neuanlegens ("<name>-alt-<Zeit>", eigene Labels) zuerst abraeumen. */
    mg_gw_reste_abraeumen();
    $da = mg_gw_inspect($name);
    $alt = '';
    $alt_id = '';
    $alt_lief = false;
    if ($da !== null) {
        if (!mg_gw_ist_eigen($da)) {
            // Namenskollision mit einem Container ohne das eigene Label: nichts anlegen.
            return array(false, sprintf(mg_t('GW.NAME_BELEGT'), $name), '');
        }
        /* "Neu anlegen", nur der eigene Container - und SICHER (a1,
         * Verbesserungsbau 01.10.2026). Bis 1.1.20 standen hier "stop" und
         * "rm" VOR "run": scheiterte run (kein Netz, Zeitablauf, Abbild
         * kaputt), war der laufende Gateway fort - auch beim Knopf "Abbild
         * aktualisieren". Jetzt: anhalten, umbenennen, neu anlegen; erst nach
         * gelungenem run den alten entfernen, sonst den neuen entfernen, den
         * alten zurueckbenennen und, wenn er lief, starten (mg_gw_alt_zurueck).
         * Vorbild Docker NG, dk_portainer_neu_anlegen() (01.10.2026). */
        $alt_id = (string) $da['Id'];
        $alt_lief = !empty($da['State']['Running']);
        $alt = $name . '-alt-' . date('YmdHis');
        list($rc_s, , ) = mg_docker(array('stop', '-t', '20', $alt_id), 60);
        if ($rc_s === 0) {
            list($rc_s, , ) = mg_docker(array('rename', $alt_id, $alt), 30);
        }
        if ($rc_s !== 0) {
            if ($alt_lief) {
                mg_docker(array('start', $alt_id), 60);
            }
            return array(false, mg_t('GW.ALT_BLEIBT'), substr($alt_id, 0, 12));
        }
    }
    $p = mg_paths();
    if (!is_dir($p['datadir'])) { @mkdir($p['datadir'], 0775, true); }
    $envdatei = $p['datadir'] . '/gateway.env';
    $alt_umask = umask(077);
    $rc = 1;
    $err = '';
    $fehler = '';
    try {
        if (!mg_write_atomic($envdatei, $env, 0600)) {
            // a1: kein return mehr - ein umbenannter alter Container kommt zurueck.
            $fehler = mg_t('GW.ENV_DATEI');
        } else {
            list($rc, , $err) = mg_docker(array('run', '-d', '--name', $name,
            '--restart', 'unless-stopped', '--network', 'host',
            '--label', 'de.loxberry.plugin.folder=' . $p['plugin'],
            '--label', 'de.loxberry.plugin.name=mgismart',
            '--label', 'de.loxberry.plugin.def=' . MG_GW_DEF,
            '--label', 'de.loxberry.plugin.brokerhash=' . mg_gw_brokerhash($zugang),
            '--env-file', $envdatei, MG_GW_BILD), 900);
        }
    } finally {
        // Die Umgebungsdatei traegt beide Kennwoerter - fort, auch im Fehlerfall.
        umask($alt_umask);
        if (is_file($envdatei)) {
            @unlink($envdatei);
        }
    }
    if ($fehler === '' && $rc === 124) {
        $fehler = mg_t('GW.RUN_ZEITABLAUF');
    } elseif ($fehler === '' && $rc !== 0) {
        $fehler = sprintf(mg_t('GW.RUN_FEHLER'), $rc) . ' '
            . mg_kuerzen(mg_gw_maskiert(trim($err), $cfg), 300);
    }
    $neu = ($fehler === '') ? mg_gw_inspect($name) : null;
    if ($fehler === '' && ($neu === null || !mg_gw_ist_eigen($neu))) {
        $fehler = mg_t('GW.NICHT_DA');
    }
    if ($fehler !== '') {
        if ($alt === '') {
            return array(false, $fehler, '');
        }
        return mg_gw_alt_zurueck($name, $alt, $alt_id, $alt_lief, $fehler);
    }
    $k = mg_gw_kurz($neu);
    $rest = '';
    if ($alt !== '') {
        // a1: erst jetzt, nach gelungenem run, den alten entfernen.
        list($rc_r, , $err_r) = mg_docker(array('rm', '-f', $alt_id), 60);
        if ($rc_r !== 0) {
            mg_log('Gateway neu anlegen: der alte Container ' . $alt . ' liess sich nicht entfernen (rc '
                . $rc_r . '): ' . mg_kuerzen(trim($err_r), 200) . ' - er bleibt angehalten liegen.');
            $rest = ' ' . sprintf(mg_t('GW.ALT_REST'), $alt);
        }
    }
    if (is_file(mg_gw_frueher_datei())) {
        @unlink(mg_gw_frueher_datei());
    }
    return array($k['laeuft'], sprintf(mg_t($k['laeuft'] ? 'GW.ANGELEGT' : 'GW.ANGELEGT_STEHT'),
        $k['id'], $k['status']) . $rest, $k['id']);
}

/**
 * a1 (Verbesserungsbau 01.10.2026): das Neuanlegen ist gescheitert - den
 * bisherigen Container zurueckholen. Ein halb angelegter NEUER Container
 * gleichen Namens geht nur weg, wenn er die eigenen Labels traegt. Dann den
 * alten zurueckbenennen und, wenn er vorher lief, starten.
 * Rueckgabe wie mg_gw_anlegen(): array(false, satz, kurzkennung des alten).
 */
function mg_gw_alt_zurueck($name, $alt, $alt_id, $lief, $fehler)
{
    $halb = mg_gw_inspect($name);
    if ($halb !== null && mg_gw_ist_eigen($halb) && (string) $halb['Id'] !== $alt_id) {
        mg_docker(array('rm', '-f', (string) $halb['Id']), 60);
    }
    list($rc1, , ) = mg_docker(array('rename', $alt_id, $name), 30);
    $rc2 = 0;
    if ($rc1 === 0 && $lief) {
        list($rc2, , ) = mg_docker(array('start', $alt_id), 60);
    }
    $kurz = substr($alt_id, 0, 12);
    if ($rc1 === 0 && $rc2 === 0) {
        mg_log('Gateway neu anlegen gescheitert (' . $fehler . ') - der bisherige Container ' . $kurz
            . ' ist unveraendert zurueck' . ($lief ? ' und laeuft wieder.' : '.'));
        return array(false, $fehler . ' ' . sprintf(mg_t('GW.ALT_ZURUECK'), $kurz), $kurz);
    }
    $wo = ($rc1 === 0) ? $name : $alt;
    mg_log('Gateway neu anlegen gescheitert (' . $fehler . '), und der bisherige Container liess sich nicht '
        . 'zurueckholen (umbenennen rc ' . $rc1 . ', starten rc ' . $rc2 . '). Er liegt als ' . $wo . ' bereit.');
    return array(false, $fehler . ' ' . sprintf(mg_t('GW.ALT_ZURUECK_FEHLER'), $wo), $kurz);
}

/** a1: Ist dieser eigene Container der Rest eines frueheren Neuanlegens? */
function mg_gw_ist_rest($info)
{
    $n = (is_array($info) && isset($info['Name'])) ? ltrim((string) $info['Name'], '/') : '';
    return preg_match('/^' . preg_quote(mg_gw_name(), '/') . '-alt-[0-9]{14}\z/', $n) === 1;
}

/** a1: die eigenen Container ohne die Reste eines frueheren Neuanlegens. */
function mg_gw_ohne_reste(array $liste)
{
    $aus = array();
    foreach ($liste as $info) {
        if (!mg_gw_ist_rest($info)) {
            $aus[] = $info;
        }
    }
    return $aus;
}

/**
 * a1: angehaltene Reste eines frueheren Neuanlegens entfernen (nur eigene
 * Labels, nur angehalten). Laeuft nur im Hintergrundvorgang (mg_gw_anlegen).
 * Rueckgabe: die Zahl der entfernten.
 */
function mg_gw_reste_abraeumen()
{
    list($ok, $liste) = mg_gw_eigene();
    $n = 0;
    if (!$ok) {
        return 0;
    }
    foreach ($liste as $info) {
        if (mg_gw_ist_rest($info) && empty($info['State']['Running'])) {
            list($rc, , ) = mg_docker(array('rm', (string) $info['Id']), 30);
            if ($rc === 0) {
                $n++;
                mg_log('Gateway: den Rest eines frueheren Neuanlegens entfernt: '
                    . ltrim((string) $info['Name'], '/') . '.');
            }
        }
    }
    return $n;
}

/* ==================================================================
 * Das Gateway-Abbild aktualisieren (seit 1.1.19, Bauliste A4)
 *
 * Nur auf Knopfdruck, im Hintergrundvorgang (bin/gateway_vorgang.php
 * aktualisieren), nie im Seitenaufruf und nie von selbst. Angefasst wird nur
 * der EIGENE Container (beide Labels, mg_gw_eigene()); einer ohne das Label
 * des Plugins bleibt unberuehrt (Entscheidung 7/9).
 *   1. docker pull <abbild>, begrenzt durch MG_GW_PULL_SEK.
 *   2. Vorher = die Kennung (Digest), mit der der eigene Container laeuft;
 *      nachher = die Kennung des Abbilds nach dem Holen. Gleich -> "schon
 *      aktuell", nichts neu angelegt.
 *   3. Sonst mg_gw_anlegen(): den eigenen Container anhalten, entfernen und
 *      mit denselben Einstellungen (mg.json, Broker-Zugang) neu anlegen.
 *   4. Scheitert das, nennt die Meldung den Weg zurueck; die Zugangsdaten
 *      stehen unveraendert in mg.json.
 * ================================================================== */

/** Die Kennung eines Abbilds (docker image inspect), oder ''. */
function mg_gw_abbild_id($bild, $sekunden = 30)
{
    list($rc, $out, ) = mg_docker(array('image', 'inspect', '--format', '{{.Id}}', (string) $bild), $sekunden);
    $id = trim((string) $out);
    return ($rc === 0 && preg_match('/^(sha256:)?[0-9a-f]{12,64}\z/', $id)) ? $id : '';
}

/** Eine Kennung kurz fuer Menschen: sha256: und zwoelf Zeichen. */
function mg_gw_digest_kurz($id)
{
    $id = trim((string) $id);
    if (preg_match('/^(sha256:)?([0-9a-f]{12})[0-9a-f]*\z/', $id, $m)) {
        return 'sha256:' . $m[2];
    }
    return mg_kuerzen($id, 24);
}

/**
 * Das Abbild holen und den eigenen Container bei neuem Abbild neu anlegen.
 * Rueckgabe array(ok, satz, kurzkennung, art) - art: aktuell | neu | fehler.
 */
function mg_gw_aktualisieren()
{
    list($lage, $lagesatz) = mg_docker_lage();
    if ($lage !== 'ok') {
        return array(false, $lagesatz, '', 'fehler');
    }
    list($ok, $liste) = mg_gw_eigene();
    if (!$ok) {
        return array(false, mg_t('GW.A_DOCKER_STUMM'), '', 'fehler');
    }
    $liste = mg_gw_ohne_reste($liste);   // a1: Reste eines frueheren Neuanlegens zaehlen nicht
    if (!$liste) {
        return array(false, mg_t('GW.AKT_KEIN_EIGENER'), '', 'fehler');
    }
    if (count($liste) > 1) {
        return array(false, sprintf(mg_t('GW.AKT_MEHRERE'), count($liste)), '', 'fehler');
    }
    $k = mg_gw_kurz($liste[0]);
    $name = isset($liste[0]['Name']) ? ltrim((string) $liste[0]['Name'], '/') : '';
    if ($name !== mg_gw_name()) {
        // mg_gw_anlegen() arbeitet ueber den Namen; ein eigener Container unter
        // anderem Namen bliebe sonst neben dem neuen stehen.
        return array(false, sprintf(mg_t('GW.AKT_ANDERER_NAME'), $name, mg_gw_name()), $k['id'], 'fehler');
    }
    $vorher = $k['abbild'];
    list($rc, , $err) = mg_docker(array('pull', MG_GW_BILD), MG_GW_PULL_SEK);
    if ($rc === 124) {
        return array(false, sprintf(mg_t('GW.AKT_PULL_ZEIT'), (int) MG_GW_PULL_SEK), $k['id'], 'fehler');
    }
    if ($rc !== 0) {
        return array(false, sprintf(mg_t('GW.AKT_PULL_FEHLER'), $rc) . ' '
            . mg_kuerzen(mg_gw_maskiert(trim($err)), 200), $k['id'], 'fehler');
    }
    $nachher = mg_gw_abbild_id(MG_GW_BILD);
    if ($nachher === '') {
        return array(false, mg_t('GW.AKT_KEINE_KENNUNG'), $k['id'], 'fehler');
    }
    if ($vorher !== '' && $vorher === $nachher) {
        return array(true, sprintf(mg_t('GW.AKT_AKTUELL'), mg_gw_digest_kurz($nachher)), $k['id'], 'aktuell');
    }
    list($a_ok, $a_satz, $a_id) = mg_gw_anlegen();
    if (!$a_ok) {
        return array(false, sprintf(mg_t('GW.AKT_NEU_FEHLER'), $a_satz), $a_id, 'fehler');
    }
    return array(true, sprintf(mg_t('GW.AKT_NEU'), mg_gw_digest_kurz($nachher),
        $vorher !== '' ? mg_gw_digest_kurz($vorher) : mg_t('WORT.UNBEKANNT'), $a_satz), $a_id, 'neu');
}

/** Den eigenen Container neu starten. Rueckgabe array(ok, satz). */
function mg_gw_neustart()
{
    list($ok, $liste) = mg_gw_eigene();
    if (!$ok) {
        return array(false, mg_docker_lage()[1]);
    }
    if (!$liste) {
        return array(false, mg_t('GW.KEIN_EIGENER'));
    }
    $saetze = array();
    $alle = true;
    // a1: ein Rest eines frueheren Neuanlegens wird nie gestartet - sonst liefen zwei Gateways.
    $liste = mg_gw_ohne_reste($liste);
    if (!$liste) {
        return array(false, mg_t('GW.KEIN_EIGENER'));
    }
    foreach ($liste as $info) {
        $k = mg_gw_kurz($info);
        list($rc, , $err) = mg_docker(array('restart', '-t', '20', $k['id_voll']), 60);
        $nach = mg_gw_inspect($k['id_voll']);
        $laeuft = $nach !== null && mg_gw_kurz($nach)['laeuft'];
        $alle = $alle && $rc === 0 && $laeuft;
        $saetze[] = sprintf(mg_t($rc === 0 && $laeuft ? 'GW.NEU_GESTARTET' : 'GW.NEUSTART_FEHLER'),
            $k['id'], $rc === 124 ? mg_t('GW.ZEITABLAUF') : mg_kuerzen(trim($err), 120));
    }
    return array($alle, implode(' ', $saetze));
}

/** Den eigenen Container entfernen. Rueckgabe array(ok, satz). */
function mg_gw_entfernen()
{
    list($ok, $liste) = mg_gw_eigene();
    if (!$ok) {
        return array(false, mg_docker_lage()[1]);
    }
    if (!$liste) {
        return array(false, mg_t('GW.KEIN_EIGENER'));
    }
    $saetze = array();
    $alle = true;
    foreach ($liste as $info) {
        $k = mg_gw_kurz($info);
        list($rc1, , ) = mg_docker(array('stop', '-t', '20', $k['id_voll']), 60);
        list($rc2, , ) = mg_docker(array('rm', $k['id_voll']), 30);
        list($rc3, $out, ) = mg_docker(array('ps', '-a', '-q', '--no-trunc', '--filter',
            'id=' . $k['id_voll']), 20);
        $weg = ($rc3 === 0 && trim($out) === '');
        $alle = $alle && $weg;
        $saetze[] = sprintf(mg_t($weg ? 'GW.ENTFERNT' : 'GW.ENTFERNEN_FEHLER'), $k['id'],
            ($rc1 === 124 || $rc2 === 124) ? mg_t('GW.ZEITABLAUF') : '');
    }
    if ($alle && is_file(mg_gw_frueher_datei())) {
        @unlink(mg_gw_frueher_datei());
    }
    // Die Merkdatei (N1) erst nach BESTAETIGTEM Entfernen aller eigenen.
    if ($alle && is_file(mg_gw_merkdatei())) {
        @unlink(mg_gw_merkdatei());
    }
    return array($alle, implode(' ', $saetze));
}

/** Die letzten 50 Zeilen des eigenen Containers, maskiert, ohne Farbcodes. */
function mg_gw_protokoll()
{
    list($ok, $liste) = mg_gw_eigene();
    if (!$ok) {
        return array(false, mg_docker_lage()[1]);
    }
    $liste = mg_gw_ohne_reste($liste);   // a1
    if (!$liste) {
        return array(false, mg_t('GW.KEIN_EIGENER'));
    }
    $k = mg_gw_kurz($liste[0]);
    list($rc, $out, $err) = mg_docker(array('logs', '--tail', '50', $k['id_voll']), 20);
    if ($rc !== 0) {
        return array(false, sprintf(mg_t('GW.LOGS_FEHLER'), $rc));
    }
    // Das Gateway schreibt auf beide Kanaele; Farbcodes stoeren beim Lesen (Regeln/03).
    $text = preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', trim($out . "\n" . $err));
    return array(true, mg_gw_maskiert($text));
}

/* ==================================================================
 * b1 (seit 1.1.23): Anmeldung bei MG aus dem Protokoll des Gateways
 *
 * Am Geraet gemessen (02.10.2026, Container lb-mgismart-saic-gateway,
 * docker logs, 12 425 Zeilen):
 *   [INFO]: Connected to MQTT broker - publisher.mqtt_publisher
 *   [INFO]: Logging in to SAIC API - handlers.relogin     -> Versuch
 *   [INFO]: Logged in as <E-Mail> - handlers.relogin      -> Erfolg
 * Beide stehen gleich nach dem Start des Containers (30.09. 05:29 und
 * 02.10. 18:35 UTC). KEIN Anmeldefehler sind die Fehler beim Statusabruf
 * ("handle_vehicle loop failed during SAIC API call - handlers.vehicle"):
 * 17-mal "return code: 4, message: The remote control instruction failed"
 * (das Fahrzeug schlaeft) und einmal "return code: 500 ... GET
 * /message/list failed unexpectedly". Eine MISSLUNGENE Anmeldung kam nicht
 * vor - ihre Zeile ist UNGEMESSEN (siehe mg_anm_zeile_art()).
 *
 * Gelesen wird mit --timestamps: die Zeit setzt docker (RFC 3339, UTC),
 * nicht das Gateway. Zwei Fenster: die letzten MG_ANM_PROT_ZEILEN Zeilen und
 * die ersten MG_ANM_PROT_STARTFENSTER Sekunden nach dem Start des Containers
 * (ein langes Protokoll schiebt die Anmeldung aus dem hinteren Fenster; das
 * Startfenster wird je Container und Start nur einmal gelesen). Ausgewertet
 * werden nur Zeitpunkte und Anzahlen. Keine Zeile wird gespeichert,
 * angezeigt oder protokolliert - "Logged in as" traegt die E-Mail.
 * ================================================================== */

/** b1: leere Auswertung (Zeitpunkte in Sekunden, -1 = keine solche Zeile). */
function mg_anm_leer()
{
    return array('versuch' => -1.0, 'erfolg' => -1.0, 'fehl' => -1.0,
                 'fz4' => 0, 'fz4_zeit' => -1.0, 'zeilen' => 0);
}

/**
 * b1: eine Protokollzeile (ohne Zeitstempel) einordnen.
 * Rueckgabe versuch | erfolg | fz4 | fehl | '' (sonst).
 */
function mg_anm_zeile_art($z)
{
    $z = (string) $z;
    if (preg_match('/\bLogged in as\b/', $z)) {
        return 'erfolg';
    }
    if (preg_match('/\bLogging in to SAIC API\b/', $z)) {
        return 'versuch';
    }
    // Fehler beim Statusabruf, das Fahrzeug schlaeft: nie ein Anmeldefehler.
    if (preg_match('/return code:\s*4\b/i', $z)) {
        return 'fz4';
    }
    /* UNGEMESSEN (Stand 08.10.2026): wie das Gateway eine misslungene
     * Anmeldung schreibt, ist am Geraet nicht belegt. Angenommen wird nur:
     * die Zeile nennt "login" (auch handlers.relogin) und "fail" oder
     * "error". Die Ampel zeigt das deshalb gelb als "vermutlich gescheitert",
     * nie rot, und der Satz sagt, dass die Form ungemessen ist. Wird die
     * Zeile einmal gemessen, gehoert sie hierher als eigenes Muster. */
    if (stripos($z, 'login') !== false && preg_match('/fail|error/i', $z)) {
        return 'fehl';
    }
    return '';
}

/**
 * b1: Zeitstempel von docker logs --timestamps abtrennen.
 * Rueckgabe array(Sekunden als Zahl mit Bruchteil, Rest der Zeile) oder null.
 */
function mg_anm_zeit($zeile)
{
    if (!preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,9}))?(Z|[+-]\d{2}:\d{2}) (.*)\z/s',
            (string) $zeile, $m)) {
        return null;
    }
    $t = strtotime($m[1] . $m[3]);
    if ($t === false) {
        return null;
    }
    return array($t + ($m[2] !== '' ? (float) ('0.' . $m[2]) : 0.0), $m[4]);
}

/** b1: einen Protokolltext (docker logs --timestamps) auswerten - ohne docker. */
function mg_anm_auswerten($text)
{
    $aus = mg_anm_leer();
    $text = preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', (string) $text);
    foreach (preg_split('/\r?\n/', $text) as $zeile) {
        $zt = mg_anm_zeit($zeile);
        if ($zt === null) {
            continue;
        }
        $aus['zeilen']++;
        $art = mg_anm_zeile_art($zt[1]);
        if ($art === 'fz4') {
            $aus['fz4']++;
            $aus['fz4_zeit'] = max($aus['fz4_zeit'], $zt[0]);
        } elseif ($art !== '') {
            $aus[$art] = max($aus[$art], $zt[0]);
        }
    }
    return $aus;
}

/** b1: zwei Auswertungen vereinen; Anzahlen nur aus dem hinteren Fenster. */
function mg_anm_vereinen(array $a, array $b, $mit_anzahl)
{
    foreach (array('versuch', 'erfolg', 'fehl') as $k) {
        if (isset($b[$k]) && is_numeric($b[$k])) {
            $a[$k] = max((float) $a[$k], (float) $b[$k]);
        }
    }
    if ($mit_anzahl) {
        $a['fz4'] += (int) $b['fz4'];
        $a['fz4_zeit'] = max((float) $a['fz4_zeit'], (float) $b['fz4_zeit']);
        $a['zeilen'] += (int) $b['zeilen'];
    }
    return $a;
}

/**
 * b1: das Protokoll des eigenen Containers lesen ($k aus mg_gw_kurz()).
 * $alt ist die zuletzt gespeicherte Ampel (Zwischenspeicher des
 * Startfensters). Rueckgabe die Auswertung plus 'lage' (ok | fehler) und
 * 'start_merk' (was die Ampel fuer das naechste Mal behaelt, oder null).
 */
function mg_anm_protokoll(array $k, $alt = null)
{
    $aus = mg_anm_leer();
    $aus['lage'] = 'fehler';
    $aus['start_merk'] = null;
    $id = isset($k['id_voll']) ? (string) $k['id_voll'] : '';
    if ($id === '') {
        return $aus;
    }
    $gelesen = 0;
    list($rc, $o, $e) = mg_docker(array('logs', '--timestamps', '--tail', (string) MG_ANM_PROT_ZEILEN, $id), 10);
    if ($rc === 0) {
        $aus = mg_anm_vereinen($aus, mg_anm_auswerten($o . "\n" . $e), true);
        $gelesen++;
    }
    $start = isset($k['start']) ? (int) $k['start'] : -1;
    if ($start > 0) {
        $schluessel = $id . '@' . $start;
        if (is_array($alt) && isset($alt['anm_start']['schluessel'])
                && $alt['anm_start']['schluessel'] === $schluessel) {
            $aus = mg_anm_vereinen($aus, $alt['anm_start'], false);
            $aus['start_merk'] = $alt['anm_start'];
            $gelesen++;
        } else {
            /* --until gibt es erst in neueren docker-Fassungen; scheitert der
             * Aufruf, bleibt es beim hinteren Fenster. */
            list($rc2, $o2, $e2) = mg_docker(array('logs', '--timestamps',
                '--since', gmdate('Y-m-d\TH:i:s\Z', $start - 5),
                '--until', gmdate('Y-m-d\TH:i:s\Z', $start + MG_ANM_PROT_STARTFENSTER), $id), 10);
            if ($rc2 === 0) {
                $s = mg_anm_auswerten($o2 . "\n" . $e2);
                $aus = mg_anm_vereinen($aus, $s, false);
                $gelesen++;
                if (time() > $start + MG_ANM_PROT_STARTFENSTER) {
                    $aus['start_merk'] = array('schluessel' => $schluessel, 'versuch' => $s['versuch'],
                                               'erfolg' => $s['erfolg'], 'fehl' => $s['fehl']);
                }
            }
        }
    }
    $aus['lage'] = $gelesen > 0 ? 'ok' : 'fehler';
    return $aus;
}

/**
 * b1: die Stufe der Ampelzeile aus einer Auswertung. Rueckgabe
 * array(farbe, satz) oder null - dann steht keine Anmeldezeile im gelesenen
 * Protokoll, und die Ampel urteilt wie bis 1.1.22 ueber die Gateway-Themen.
 * Der Satz nennt nur Zeitpunkte, nie E-Mail oder Fahrzeugkennung.
 */
function mg_anm_stufe(array $a, $jetzt)
{
    if (!isset($a['lage']) || $a['lage'] !== 'ok') {
        return null;
    }
    $v = (float) $a['versuch'];
    $e = (float) $a['erfolg'];
    $f = (float) $a['fehl'];
    if ($v < 0 && $e < 0 && $f < 0) {
        return null;
    }
    $zeit = function ($t) {
        return date('d.m.Y H:i:s', (int) floor($t));
    };
    if ($e >= 0 && $e >= $v && $e >= $f) {
        return array('gruen', sprintf(mg_t('GW.A_ANM_PROT_OK'), $zeit($e)));
    }
    $zuletzt = $e >= 0 ? sprintf(mg_t('GW.A_ANM_PROT_ZULETZT'), $zeit($e)) : mg_t('GW.A_ANM_PROT_NIE');
    if ($f >= 0 && $f >= $v) {
        return array('gelb', sprintf(mg_t('GW.A_ANM_PROT_FEHL'), $zeit($f)) . ' ' . $zuletzt);
    }
    $alter = max(0, (int) floor($jetzt - $v));
    if ($alter < MG_ANM_LAEUFT_S) {
        return array('grau', sprintf(mg_t('GW.A_ANM_PROT_GERADE'), $alter));
    }
    return array('gelb', sprintf(mg_t('GW.A_ANM_PROT_LAEUFT'), mg_dauer_text($alter), $zeit($v)) . ' ' . $zuletzt);
}

/** b1: der Hinweis "Fahrzeug nicht erreichbar" (return code 4), oder ''. */
function mg_anm_fz_satz(array $a)
{
    if (!isset($a['lage']) || $a['lage'] !== 'ok' || (int) $a['fz4'] <= 0) {
        return '';
    }
    return sprintf(mg_t('GW.A_FZ_SCHLAEFT'), (int) $a['fz4'], (int) $a['zeilen'],
        date('d.m.Y H:i:s', (int) floor((float) $a['fz4_zeit'])));
}

/** Fahrzeug-Kennungen, die das Gateway meldet, aber noch nicht eingetragen sind. */
function mg_gw_gefundene_vins($cfg = null)
{
    if ($cfg === null) {
        $cfg = mg_config();
    }
    $user = trim((string) $cfg['saic_user']);
    $prefix = trim((string) $cfg['prefix']) !== '' ? trim((string) $cfg['prefix']) : 'saic';
    if ($user === '') {
        return array();
    }
    $muster = '#^' . preg_quote($prefix . '/' . $user . '/vehicles/', '#') . '([A-Za-z0-9]{6,32})/#';
    $gefunden = array();
    foreach (array_keys(mg_raw()['werte']) as $t) {
        if (preg_match($muster, (string) $t, $m) && !in_array($m[1], $cfg['vins'], true)) {
            $gefunden[$m[1]] = true;
        }
    }
    return array_keys($gefunden);
}

/**
 * Die Ampel des Reiters "Gateway einrichten" (G1) und des Reiters Test (G9).
 *
 * $messen = false liefert die zuletzt gemessene Ampel (Zwischenspeicher, mit
 * Messzeit) - kein docker-Aufruf im Seitenaufbau eines anderen Reiters.
 * $messen = true fragt docker (kurze Zeitgrenzen) und liest die
 * Momentaufnahme; $lesen = true liest vorher den Broker neu ("Zustand neu
 * messen"). Farben: gruen, gelb, rot, grau (grau = nicht feststellbar).
 * b1 (seit 1.1.23): die Zeile "Anmeldung bei MG" urteilt zuerst ueber das
 * Protokoll des Gateways (mg_anm_protokoll(), Erfolgszeilen am Geraet
 * gemessen 02.10.2026; die Zeile einer misslungenen Anmeldung ist
 * UNGEMESSEN). Steht dort keine Anmeldezeile, urteilt sie wie bis 1.1.22
 * ueber die Gateway-Themen.
 */
function mg_gw_ampel($messen = false, $lesen = false)
{
    $p = mg_paths();
    $datei = $p['tmp'] . '/gw_ampel.json';
    if (!$messen) {
        $d = mg_json_lesen($datei);
        return isset($d['zeit']) ? $d : null;
    }
    $cfg = mg_config();
    $alt = mg_json_lesen($datei);   // b1: Zwischenspeicher des Startfensters
    if ($lesen) {
        mg_snapshot(3);
    }
    list($lage, $lagesatz) = mg_docker_lage(5);
    $a = array('zeit' => time(), 'docker' => $lage, 'docker_satz' => $lagesatz,
               'container' => array('grau', $lagesatz), 'anmeldung' => array('grau', ''),
               'werte' => array('grau', ''), 'laeuft' => 0, 'eigen' => 0, 'id' => '');
    $k = null;
    if ($lage === 'ok') {
        list($ok, $liste) = mg_gw_eigene(10);
        $liste = mg_gw_ohne_reste($liste);   // a1: ein angehaltener Rest ist nicht "der" Gateway
        if (!$ok) {
            $a['container'] = array('grau', mg_t('GW.A_DOCKER_STUMM'));
        } elseif (!$liste) {
            $fremd = mg_gw_inspect(mg_gw_name(), 10);
            $a['container'] = ($fremd !== null)
                ? array('rot', sprintf(mg_t('GW.NAME_BELEGT'), mg_gw_name()))
                : array('rot', mg_t('GW.A_NICHT_ANGELEGT'));
        } else {
            $k = mg_gw_kurz($liste[0]);
            $a['eigen'] = 1;
            $a['id'] = $k['id'];
            $a['laeuft'] = $k['laeuft'] ? 1 : 0;
            if (!$k['laeuft']) {
                $a['container'] = array('rot', sprintf(mg_t('GW.A_ANGEHALTEN'), $k['status']));
            } elseif ($k['neustarts'] > 5) {
                $a['container'] = array('rot', sprintf(mg_t('GW.A_SCHLEIFE'), $k['neustarts']));
            } else {
                $a['container'] = array('gruen', sprintf(mg_t('GW.A_LAEUFT'),
                    mg_dauer_text($k['seit']), $k['neustarts']));
            }
            /* G4: weicht der Broker-Zugang oder die Beschreibung ab, zeigt die
             * Ampel gelb - geaendert wird nichts selbsttaetig. */
            if ($a['container'][0] !== 'rot' && ($k['def'] !== MG_GW_DEF
                    || $k['brokerhash'] !== mg_gw_brokerhash(mg_broker_zugang($cfg)))) {
                $a['container'] = array('gelb', mg_t('GW.A_VERALTET'));
            }
            // G8: ein Container, den eine fruehere Installation hinterlassen hat.
            $frueher = is_file(mg_gw_frueher_datei())
                ? trim((string) @file_get_contents(mg_gw_frueher_datei())) : '';
            if ($frueher !== '' && strpos($k['id_voll'], $frueher) === 0) {
                $a['container'] = array('gelb', mg_t('GW.A_FRUEHER'));
            }
        }
    }
    /* b1 (seit 1.1.23): das Protokoll des eigenen Containers - nur mit
     * docker und eigenem Container. Gespeichert werden nur Zeitpunkte. */
    $prot = null;
    $a['anm_start'] = null;
    $a['fahrzeug_satz'] = '';
    if ($k !== null) {
        $prot = mg_anm_protokoll($k, $alt);
        $a['anm_start'] = $prot['start_merk'];
        $a['fahrzeug_satz'] = mg_anm_fz_satz($prot);
    }
    // Zeile 2: Anmeldung bei MG - aus dem Protokoll (b1), sonst am Broker abgelesen.
    $roh = mg_raw();
    $prefix = trim((string) $cfg['prefix']) !== '' ? trim((string) $cfg['prefix']) : 'saic';
    $user = trim((string) $cfg['saic_user']);
    $fz = 0;
    if ($user !== '') {
        $muster = '#^' . preg_quote($prefix . '/' . $user . '/vehicles/', '#') . '([^/]+)/#';
        $vins = array();
        foreach (array_keys($roh['werte']) as $t) {
            if (preg_match($muster, (string) $t, $m)) { $vins[$m[1]] = true; }
        }
        $fz = count($vins);
    }
    $lwt = mg_bool_wert(mg_pick_abs($prefix . '/_internal/lwt'), -1);
    /* A1 (seit 1.1.19): eine eigene Stufe "Anmeldung bei MG gescheitert",
     * wenn account/lastLoginError juenger ist als account/lastLogin oder es
     * nur den Fehler gibt - mit Zeitpunkt und Text (mg_gw_anmeldung()). Der
     * Reiter zeigt dazu den Hinweis auf E-Mail und Kennwort. */
    $anm = mg_gw_anmeldung($cfg, $roh);
    $a['mg_anmeldung'] = $anm['stufe'];
    /* A4 (seit 1.1.19): die Fassung, die das Gateway selbst meldet, und
     * Abbild und Digest des laufenden eigenen Containers. */
    $gv = ($user !== '' && isset($roh['werte'][$prefix . '/' . $user . '/account/gatewayVersion']))
        ? $roh['werte'][$prefix . '/' . $user . '/account/gatewayVersion'] : '';
    $a['fassung'] = mg_zeit_da($gv) ? mg_kuerzen(mg_zeit_text($gv), 40) : '';
    $a['bild'] = ($k !== null) ? $k['bild'] : '';
    $a['digest'] = ($k !== null && $k['abbild'] !== '') ? mg_gw_digest_kurz($k['abbild']) : '';
    $pstufe = ($prot !== null) ? mg_anm_stufe($prot, time()) : null;
    $pzeit = ($prot !== null) ? max((float) $prot['versuch'], (float) $prot['erfolg'], (float) $prot['fehl']) : -1.0;
    $a['anm_quelle'] = 'themen';
    if ($user === '') {
        $a['anmeldung'] = array('grau', mg_t('GW.A_KEIN_USER'));
    } elseif ($pstufe !== null && !($anm['stufe'] === 0 && $anm['fehler'] > $pzeit)) {
        /* b1: das Protokoll entscheidet - ausser das Gateway meldet unter
         * account/lastLoginError einen Fehler, der juenger ist als jede
         * Anmeldezeile, oder es ist beim Broker offline (Letzter Wille). */
        $a['anm_quelle'] = 'protokoll';
        $a['anmeldung'] = ($a['laeuft'] && $lwt === 0) ? array('rot', mg_t('GW.A_LWT_OFFLINE')) : $pstufe;
    } elseif ($anm['stufe'] === 0) {
        $a['anmeldung'] = array('rot', $anm['satz']);
    } elseif ($anm['stufe'] === -1) {
        /* Entscheidung des Hausherrn 30.09.2026: unbekannt ist grau, nie
         * gruen - auch wenn Fahrzeugthemen vorliegen (die sind retained und
         * sagen nichts ueber die letzte Anmeldung). */
        $a['anmeldung'] = array('grau', $anm['grund'] === 'fehlt'
            ? mg_t('GW.A_ANM_UNBEKANNT') : $anm['satz']);
    } elseif ($a['laeuft'] && $lwt === 0) {
        $a['anmeldung'] = array('rot', mg_t('GW.A_LWT_OFFLINE'));
    } elseif ($fz > 0) {
        // b1: ohne die E-Mail (sie stand bis 1.1.22 im Satz).
        $a['anmeldung'] = array('gruen', sprintf(mg_t('GW.A_ANGEMELDET'), $fz));
    } elseif (!$a['laeuft']) {
        $a['anmeldung'] = array('grau', mg_t('GW.A_KEIN_CONTAINER'));
    } elseif ($k !== null && $k['seit'] >= 0 && $k['seit'] < 300) {
        $a['anmeldung'] = array('grau', sprintf(mg_t('GW.A_WARTEN'), (int) $k['seit']));
    } else {
        $a['anmeldung'] = array('grau', sprintf(mg_t('GW.A_NICHTS'), $prefix . '/' . $user . '/vehicles/'));
    }
    // Zeile 3: Werte kommen - Alter der Momentaufnahme, Klartext des Einlesens.
    $alter = $roh['zeit'] !== '' ? (int) round((time() - strtotime($roh['zeit'])) / 60) : -1;
    $ll = mg_lesen_lage();
    if ($alter >= 0 && $alter <= MG_OK_ALTER_MIN && (int) $roh['anzahl'] > 0) {
        $a['werte'] = array('gruen', sprintf(mg_t('GW.A_WERTE'), $alter, (int) $roh['anzahl']));
    } elseif ($ll['zeit'] > 0 && !$ll['ok'] && in_array($ll['rc'], array(4, 5, 14), true)) {
        $a['werte'] = array('rot', $ll['text']);
    } elseif ($alter < 0) {
        $a['werte'] = array('rot', mg_t('GW.A_NIE') . ($ll['text'] !== '' ? ' ' . $ll['text'] : ''));
    } else {
        $a['werte'] = array('rot', sprintf(mg_t('GW.A_ALT'), $alter)
            . ($ll['zeit'] > 0 && !$ll['ok'] && $ll['text'] !== '' ? ' ' . $ll['text'] : ''));
    }
    if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
    mg_write_json($datei, $a);
    return $a;
}

/* ==================================================================
 * Geaenderter Broker-Zugang -> LoxBerry-Benachrichtigung (a2,
 * Verbesserungsbau 01.10.2026)
 *
 * Der Gateway-Container traegt den Broker-Zugang, mit dem er angelegt wurde
 * (Umgebung, und als Fingerabdruck im Label de.loxberry.plugin.brokerhash).
 * Aendert sich das Kennwort des LoxBerry-Brokers (oder Benutzer, Adresse,
 * Port, eigene Angaben im Reiter MQTT), meldet sich das Gateway mit dem alten
 * an und liefert nichts mehr. Bis 1.1.20 sagte das nur die gelbe Ampel im
 * Reiter Gateway einrichten. Jetzt legt der Takt EINE Benachrichtigung in den
 * LoxBerry-Benachrichtigungsbereich (roter Punkt am Plugin), ueber
 * bin/mg_notify.php -> notify_ext() (wie AudiConnect, BatterieBMS).
 *
 * Vergleichswert ohne docker: die dritte Zeile der Merkdatei (brokerhash=),
 * vom Hintergrundvorgang aus dem Label geschrieben. Fehlt sie (Merkdatei aus
 * 1.1.18-1.1.20), fragt der Takt docker hoechstens einmal je Stunde nach dem
 * Label und traegt es nach. Kein Takt ruft run, stop oder rm (G6).
 * ================================================================== */

/** a2: die Merkdatei lesen - array(id, zeit, hash) oder null, wenn es sie nicht gibt. */
function mg_gw_merk_lesen()
{
    $f = mg_gw_merkdatei();
    if (!is_file($f)) {
        return null;
    }
    $z = preg_split('/\n/', trim((string) @file_get_contents($f)));
    $hash = '';
    foreach (array_slice($z, 2) as $zeile) {
        if (preg_match('/^brokerhash=([0-9a-f]{12})\z/', trim($zeile), $m)) {
            $hash = $m[1];
        }
    }
    return array('id' => isset($z[0]) ? trim($z[0]) : '', 'zeit' => isset($z[1]) ? trim($z[1]) : '',
                 'hash' => $hash);
}

/**
 * a2: die Merkdatei schreiben (atomar, 0600): Kurzkennung, Zeit und - wenn
 * bekannt - der Fingerabdruck des Broker-Zugangs aus dem Label des Containers.
 */
function mg_gw_merk_schreiben($id, $hash, $zeit = null)
{
    $inhalt = trim((string) $id) . "\n" . ($zeit !== null && trim((string) $zeit) !== '' ? trim((string) $zeit) : date('c')) . "\n";
    if (preg_match('/^[0-9a-f]{12}\z/', (string) $hash)) {
        $inhalt .= 'brokerhash=' . $hash . "\n";
    }
    return mg_write_atomic(mg_gw_merkdatei(), $inhalt, 0600);
}

/** a2: das Zwischenstueck zu notify_ext(). */
function mg_notify_programm()
{
    $p = mg_paths();
    if ($p['lbhome'] !== '') {
        return $p['lbhome'] . '/bin/plugins/' . $p['plugin'] . '/mg_notify.php';
    }
    return dirname(dirname(__DIR__)) . '/bin/mg_notify.php';
}

/**
 * a2: eine Meldung in den LoxBerry-Benachrichtigungsbereich legen, ueber
 * bin/mg_notify.php (laedt loxberry_log.php selbst; keine phplib laedt sie von
 * allein - Memory "notify_ext() nie erreicht"). Argumentweise, ohne Schale,
 * hoechstens 20 s (timeout). Rueckgabe array(abgelegt, Ausgabe gekuerzt).
 */
function mg_benachrichtigen($schwere, $text)
{
    $skript = mg_notify_programm();
    if (!is_file($skript) || !function_exists('proc_open')) {
        return array(false, 'mg_notify.php fehlt');
    }
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '') ? PHP_BINARY : 'php';
    $cmd = array($php, $skript, (string) (int) $schwere, (string) $text, (string) mg_paths()['plugin']);
    $to = array();
    @exec('command -v timeout 2>/dev/null', $to);
    if (isset($to[0]) && trim($to[0]) !== '') {
        $cmd = array_merge(array(trim($to[0]), '-k', '5', '20'), $cmd);     // 1.1.32: -k, sonst bleibt ein Kind, das SIGTERM ueberhoert
    }
    $desk = array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
    $pipes = array();
    $proc = @proc_open($cmd, $desk, $pipes);
    if (!is_resource($proc)) {
        return array(false, 'proc_open gescheitert');
    }
    $mg_ai = mg_rohre_lesen(array($pipes[1], $pipes[2]), 26);     // 1.1.32: mit Frist
    $aus = (string) $mg_ai[0] . ' ' . (string) $mg_ai[1];
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = mg_proc_abwarten($proc, 1);
    return array(strpos($aus, 'ABLEGEN') !== false && in_array($rc, array(0, 124, 137), true), mg_kuerzen(trim(preg_replace('/\s+/', ' ', $aus)), 200));
}

/** Eine Benachrichtigung ($neu: Schwere, Text), die sich ablegen laesst oder wiederkommt: nach einer Minute, dann in doppelten Abstaenden bis 15 Minuten,
 *  hoechstens zwoelf Stunden lang. Ohne $neu in jedem Takt. */
function mg_glocke($neu = null)
{
    $f = mg_paths()['datadir'] . '/glocke_offen.json';
    $alt = meld_merker_lesen($f);
    $offen = (array) json_decode($alt, true);
    if ($neu) { $offen[] = array($neu[0], $neu[1], time(), 0); }
    $noch = array();
    $fehl = false;
    foreach ($offen as $e) {
        list($schwere, $text, $seit, $zuletzt) = $e;
        $jetzt = time();
        if ($fehl || abs($jetzt - $zuletzt) < min(900, max(60, $zuletzt - $seit))) {
            $noch[] = $e;
        } elseif ($jetzt - $seit <= 43200 && !mg_benachrichtigen($schwere, $text)[0]) {
            $fehl = true;
            $noch[] = array($schwere, $text, $seit, $jetzt);
        }
    }
    $text = $noch ? (string) json_encode($noch, JSON_INVALID_UTF8_SUBSTITUTE) : '';
    if ($text !== $alt) { meld_merker_schreiben($f, $text, 0600); }
}

function mg_broker_text()
{
    return sprintf(mg_t_in('GW.BROKER_GEAENDERT_MELDUNG', mg_lb_sprache()), mg_gw_name());
}

/** Der geaenderte Broker-Zugang an SignalBot; $stand wie bei mg_meld_nachholen(). */
function mg_broker_melden($paar, $stand, $cfg)
{
    $s = 'broker_zugang:' . $paar;
    if (!meld_anlass_an(mg_meld_block($cfg), 'broker_zugang')) { $stand = 0; }
    if (mg_meld_nachholen($s, $stand, time()) !== '' || $stand === 2) { mg_meld_legen('broker_zugang', $s, mg_broker_text(), $cfg); }
}

/**
 * a2: Broker-Zugang gegen den Zugang des Containers vergleichen und bei
 * Abweichung in zwei Laeufen in Folge EINMAL benachrichtigen (je Paar alt>neu).
 * Vom Takt gerufen. Ohne lesbaren Zugang in der general.json: unbekannt.
 * Rueckgabe (fuer Protokoll und Pruefstand): kein_container | vorgang |
 * unbekannt | gleich | abwarten | gemeldet | schon_gemeldet | spaeter | fehler.
 */
function mg_broker_wechsel_pruefen($cfg = null)
{
    $name = 'broker_wechsel.json';     // kein Zustand fuer die Sicherung
    $merk = mg_gw_merk_lesen();
    if ($merk === null) {
        mg_merker_schreiben($name, array());
        return 'kein_container';
    }
    $v = mg_gw_vorgang();
    if (in_array($v['zustand'], array('gestartet', 'laeuft'), true)) {
        return 'vorgang';   // gleich wird neu angelegt, aktualisiert oder entfernt
    }
    if ($cfg === null) {
        $cfg = mg_config();
    }
    $st = mg_merker_lesen($name);
    $hash = $merk['hash'];
    if ($hash === '') {
        // Merkdatei aus 1.1.18-1.1.20: das Label hoechstens einmal je Stunde nachlesen.
        if (isset($st['gefragt']) && time() - (int) $st['gefragt'] < 3600 && (int) $st['gefragt'] <= time()) {
            return 'unbekannt';
        }
        $st['gefragt'] = time();
        mg_merker_schreiben($name, $st);
        if (mg_docker_bin() === '') {
            return 'unbekannt';
        }
        list($ok, $liste) = mg_gw_eigene(5);
        $liste = $ok ? mg_gw_ohne_reste($liste) : array();
        if (count($liste) !== 1) {
            return 'unbekannt';
        }
        $k = mg_gw_kurz($liste[0]);
        if (!preg_match('/^[0-9a-f]{12}\z/', $k['brokerhash'])) {
            return 'unbekannt';
        }
        $hash = $k['brokerhash'];
        mg_gw_merk_schreiben($k['id'], $hash, $merk['zeit']);
    }
    $zugang = mg_broker_zugang($cfg);
    $jetzt = mg_gw_brokerhash($zugang);
    if ($jetzt === $hash) {
        if (!empty($st['gemeldet'])) {
            mg_log('Broker-Zugang und Gateway-Container stimmen wieder ueberein - die Benachrichtigung ist erledigt.');
        }
        if (isset($st['gemeldet']) || isset($st['paar']) || isset($st['gesehen'])) {
            if (isset($st['paar'])) { mg_broker_melden($st['paar'], 0, $cfg); }
            unset($st['gemeldet'], $st['versuch'], $st['paar'], $st['gesehen']);
            mg_merker_schreiben($name, $st);
        }
        return 'gleich';
    }
    if ($zugang['quelle'] === 'keine') {
        return 'unbekannt';
    }
    $paar = $hash . '>' . $jetzt;
    if (isset($st['gemeldet']) && $st['gemeldet'] === $paar) {
        mg_broker_melden($paar, 1, $cfg);
        return 'schon_gemeldet';
    }
    if (!isset($st['gesehen']) || $st['gesehen'] !== $paar) {
        $st['gesehen'] = $paar;
        mg_merker_schreiben($name, $st);
        return 'abwarten';
    }
    if (isset($st['paar'], $st['versuch']) && $st['paar'] === $paar && time() - (int) $st['versuch'] < 900
        && (int) $st['versuch'] <= time()) {
        return 'spaeter';
    }
    $alt = isset($st['paar']) ? $st['paar'] : '';     // 1.1.51: an SignalBot einmal je Paar (nicht bei jedem neuen Versuch)
    if ($alt !== '' && $alt !== $paar) { mg_broker_melden($alt, 0, $cfg); }
    mg_broker_melden($paar, $alt === $paar ? 1 : 2, $cfg);
    list($ok, $aus) = mg_benachrichtigen(3, mg_broker_text());
    $st['paar'] = $paar;
    $st['versuch'] = time();
    if ($ok) {
        $st['gemeldet'] = $paar;
    }
    mg_merker_schreiben($name, $st);
    mg_log('Der Broker-Zugang weicht von dem des Gateway-Containers ab (Kennwort, Benutzer, Adresse oder Port '
        . 'geaendert) - ' . ($ok ? 'LoxBerry-Benachrichtigung abgelegt (einmal je Aenderung).'
            : 'die LoxBerry-Benachrichtigung liess sich NICHT ablegen (' . $aus . '). Neuer Versuch in 15 min.'));
    return $ok ? 'gemeldet' : 'fehler';
}

/* ==================================================================
 * Anmeldung des Gateways bei MG (seit 1.1.19, Bauliste A1)
 *
 * Das SAIC-Gateway veroeffentlicht unter <prefix>/<benutzer>/account/ die
 * Themen lastLogin (letzte erfolgreiche Anmeldung bei MG) und lastLoginError
 * (letzter Anmeldefehler). Welche Form die Werte haben, ist am Geraet nicht
 * gemessen. Gedeutet werden deshalb Unix-Sekunden, Unix-Millisekunden, eine
 * ISO-Zeit am Anfang des Wertes (dahinter darf ein Text stehen) und ein
 * JSON-Objekt mit einem Zeitfeld. Was sich nicht deuten laesst, heisst
 * "unbekannt", nie "in Ordnung".
 *
 * Gelesen wird aus der Momentaufnahme (mg_raw(), Abo <prefix>/# in
 * mg_snapshot()) - derselbe Weg wie fuer jedes andere Gateway-Thema, keine
 * neue Verbindung. Die Zeile "Hat das Gateway jedes Fahrzeug zuletzt
 * erreicht?" (PRUEF.ERREICHBAR) bleibt davon getrennt.
 * ================================================================== */

/** Liegt in einem Gateway-Wert ueberhaupt etwas? (leer, None, null zaehlen nicht) */
function mg_zeit_da($v)
{
    if (!is_scalar($v)) {
        return false;
    }
    $v = strtolower(trim((string) $v));
    return !in_array($v, array('', 'none', 'null', 'nil', '-'), true);
}

/** Ein Zeitpunkt ist nur plausibel zwischen 01.01.2000 und morgen; sonst -1. */
function mg_zeit_plausibel($t)
{
    $t = (int) $t;
    return ($t >= 946684800 && $t <= time() + 86400) ? $t : -1;
}

/** Text eines Gateway-Werts: ohne Steuerzeichen, hoechstens 200 Zeichen. */
function mg_zeit_text($t)
{
    $t = preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $t);
    return mg_kuerzen(trim(preg_replace('/\s+/', ' ', (string) $t)), 200);
}

/**
 * Zahl oder ISO-Zeit am Anfang einer Zeichenkette.
 * Rueckgabe array(zeit, rest): zeit Unix-Sekunden oder -1.
 */
function mg_zeit_einfach($v)
{
    $v = trim((string) $v);
    if (preg_match('/^[0-9]{9,13}(\.[0-9]+)?\z/', $v)) {
        $z = (float) $v;
        if ($z > 100000000000) {
            $z = $z / 1000;          // Millisekunden
        }
        return array(mg_zeit_plausibel(floor($z)), '');
    }
    $muster = '/^([0-9]{4}-[0-9]{2}-[0-9]{2})(?:[T ]([0-9]{2}:[0-9]{2}(?::[0-9]{2})?)'
            . '(?:[.,]([0-9]+))?\s?(Z|UTC|[+-][0-9]{2}:?[0-9]{2})?)?(.*)\z/s';
    if (preg_match($muster, $v, $m)) {
        $iso = $m[1] . (isset($m[2]) && $m[2] !== '' ? 'T' . $m[2] : '')
             . (isset($m[3]) && $m[3] !== '' ? '.' . substr($m[3], 0, 6) : '')
             . (isset($m[4]) && $m[4] !== '' ? ($m[4] === 'UTC' ? 'Z' : $m[4]) : '');
        $t = strtotime($iso);
        return array($t === false ? -1 : mg_zeit_plausibel($t),
                     ltrim((string) (isset($m[5]) ? $m[5] : ''), " \t:;,-|"));
    }
    return array(-1, $v);
}

/**
 * Einen Wert des Gateways als Zeitpunkt (und Text) deuten.
 * Rueckgabe array(zeit, text): zeit in Unix-Sekunden oder -1 (fehlt oder
 * nicht lesbar), text die Beschreibung ohne Steuerzeichen.
 */
function mg_zeit_deuten($v)
{
    if (!mg_zeit_da($v)) {
        return array(-1, '');
    }
    $v = trim((string) $v);
    if ($v[0] === '{') {
        $d = json_decode($v, true);
        if (is_array($d)) {
            $zeit = -1;
            $text = '';
            foreach (array('message', 'error', 'reason', 'detail', 'text') as $k) {
                if (isset($d[$k]) && is_scalar($d[$k]) && trim((string) $d[$k]) !== '') {
                    $text = (string) $d[$k];
                    break;
                }
            }
            foreach (array('time', 'timestamp', 'date', 'datetime', 'at') as $k) {
                if (isset($d[$k]) && is_scalar($d[$k]) && mg_zeit_da($d[$k])) {
                    list($zeit, ) = mg_zeit_einfach((string) $d[$k]);
                    break;
                }
            }
            return array($zeit, mg_zeit_text($text));
        }
    }
    list($zeit, $rest) = mg_zeit_einfach($v);
    return array($zeit, mg_zeit_text($rest));
}

/**
 * Hat sich das Gateway bei MG angemeldet? (A1)
 *
 * Rueckgabe array(
 *   'stufe'  => 1 in Ordnung | 0 gescheitert | -1 unbekannt,
 *   'grund'  => ok | juenger | nur_fehler | fehlt | unlesbar | gleich | kein_user,
 *   'login'  => Unix-Sekunden oder -1, 'fehler' => Unix-Sekunden oder -1,
 *   'text'   => Fehlertext des Gateways (maskiert), 'satz' => ganzer Satz).
 * Regeln: lastLogin juenger -> in Ordnung; lastLoginError juenger oder nur
 * der Fehler -> gescheitert; beides fehlt, gleiche Zeit oder ein Zeitpunkt
 * nicht lesbar -> unbekannt.
 */
function mg_gw_anmeldung($cfg = null, $roh = null)
{
    if ($cfg === null) {
        $cfg = mg_config();
    }
    if (!is_array($roh) || !isset($roh['werte']) || !is_array($roh['werte'])) {
        $roh = mg_raw();
    }
    $aus = array('stufe' => -1, 'grund' => '', 'login' => -1, 'fehler' => -1,
                 'text' => '', 'satz' => '');
    $prefix = trim((string) $cfg['prefix']) !== '' ? trim((string) $cfg['prefix']) : 'saic';
    $user = trim((string) $cfg['saic_user']);
    if ($user === '') {
        $aus['grund'] = 'kein_user';
        $aus['satz'] = mg_t('GW.A_KEIN_USER');
        return $aus;
    }
    $basis = $prefix . '/' . $user . '/account/';
    $l_roh = isset($roh['werte'][$basis . 'lastLogin']) ? $roh['werte'][$basis . 'lastLogin'] : null;
    $f_roh = isset($roh['werte'][$basis . 'lastLoginError'])
        ? $roh['werte'][$basis . 'lastLoginError'] : null;
    $l_da = mg_zeit_da($l_roh);
    $f_da = mg_zeit_da($f_roh);
    list($lz, ) = mg_zeit_deuten($l_roh);
    list($fz, $ft) = mg_zeit_deuten($f_roh);
    $aus['login'] = $lz;
    $aus['fehler'] = $fz;
    $aus['text'] = $ft !== '' ? mg_kuerzen(mg_gw_maskiert($ft, $cfg), 200) : '';
    if (!$l_da && !$f_da) {
        $aus['grund'] = 'fehlt';
    } elseif (!$l_da) {
        $aus['stufe'] = 0;
        $aus['grund'] = 'nur_fehler';
    } elseif ($lz < 0 || ($f_da && $fz < 0)) {
        $aus['grund'] = 'unlesbar';
    } elseif ($f_da && $fz > $lz) {
        $aus['stufe'] = 0;
        $aus['grund'] = 'juenger';
    } elseif ($f_da && $fz === $lz) {
        $aus['grund'] = 'gleich';
    } else {
        $aus['stufe'] = 1;
        $aus['grund'] = 'ok';
    }
    if ($aus['stufe'] === 1) {
        $aus['satz'] = sprintf(mg_t('GW.ANM_OK'), date('d.m.Y H:i:s', $lz));
    } elseif ($aus['stufe'] === 0) {
        $aus['satz'] = sprintf(mg_t('GW.ANM_GESCHEITERT'),
            $fz >= 0 ? date('d.m.Y H:i:s', $fz) : mg_t('GW.ANM_ZEIT_UNBEKANNT'),
            $aus['text'] !== '' ? $aus['text'] : mg_t('GW.ANM_OHNE_TEXT'));
    } elseif ($aus['grund'] === 'fehlt') {
        $aus['satz'] = mg_t('GW.ANM_FEHLT');
    } elseif ($aus['grund'] === 'gleich') {
        $aus['satz'] = mg_t('GW.ANM_GLEICH');
    } else {
        $aus['satz'] = mg_t('GW.ANM_UNLESBAR');
    }
    return $aus;
}

/** Das eigene MQTT-Thema der Anmeldung, oder '' ohne eigenes Praefix. */
function mg_mqtt_anmeldung_thema($cfg = null)
{
    if ($cfg === null) {
        $cfg = mg_config();
    }
    $praefix = trim((string) $cfg['mqtt_praefix'], '/ ');
    return ($praefix === '' || strpbrk($praefix, '#+') !== false) ? '' : $praefix . '/gateway/anmeldung';
}

/** 1 in Ordnung, 0 gescheitert, "-" unbekannt - nie leer (Entscheidung 5). */
function mg_mqtt_anmeldung_wert($stufe)
{
    return $stufe === 1 ? '1' : ($stufe === 0 ? '0' : '-');
}

/**
 * Die Sendezeile fuer <mqtt_praefix>/gateway/anmeldung, oder '' ohne Thema.
 *
 * FLUECHTIG (Entscheidung des Hausherrn vom 30.09.2026): die Anmeldung ist
 * eine Aussage des Gateways ueber sich selbst, also eine Dienstaussage, und
 * nach Regeln/07 (19.09.2026) nie retained - wie ok. Die Zeile baut
 * mg_mqtt_zeile(); ob -r gesetzt wird, entscheidet mg_mqtt_behalten() mit der
 * Positivliste, in der "anmeldung" nicht steht. Dieselbe Frage stellt die
 * Themenliste im Reiter MQTT - Anzeige und Senden koennen nicht auseinander
 * laufen.
 */
function mg_mqtt_anmeldung_zeile($cfg = null)
{
    if ($cfg === null) {
        $cfg = mg_config();
    }
    $thema = mg_mqtt_anmeldung_thema($cfg);
    if ($thema === '') {
        return '';
    }
    $a = mg_gw_anmeldung($cfg);
    return mg_mqtt_zeile($thema, mg_mqtt_anmeldung_wert($a['stufe']));
}

/**
 * <mqtt_praefix>/gateway/anmeldung senden - fluechtig, bei JEDEM Takt nach
 * einem gelungenen Einlesen (wie ok), ohne Aenderungsfilter. Ein retained
 * Altstand raeumt die Deinstallation ab (mg_mqtt_leeren()). Rueckgabe: true,
 * wenn mosquitto_pub mit 0 endete.
 */
function mg_mqtt_anmeldung_senden($cfg = null)
{
    if ($cfg === null) {
        $cfg = mg_config();
    }
    if (empty($cfg['mqtt_ein']) || !mg_has_mosquitto()) {
        return false;
    }
    $zeile = mg_mqtt_anmeldung_zeile($cfg);
    if ($zeile === '') {
        return false;
    }
    $out = array();
    $rc = 0;
    @exec($zeile . ' 2>&1', $out, $rc);
    if ($rc !== 0) {
        mg_log_if_changed('mqtt_anmeldung', 'MQTT: ' . mg_mqtt_anmeldung_thema($cfg) . ' nicht gesendet: '
            . trim(implode(' ', array_slice($out, 0, 2))));
        return false;
    }
    return true;
}

/* ==================================================================
 * Der gemeinsame Befund (seit 1.1.19, Bauliste A2)
 *
 * EINE Funktion fuer den Kopf der Oberflaeche, den Reiter Gateway einrichten
 * und den Reiter Test. Der Healthcheck urteilt in mg_gesund_lage().
 * Status nach der Skala des LoxBerry-Healthchecks: 3 Fehler, 4 Warnung,
 * 5 in Ordnung, 6 Hinweis; -1 heisst "entfaellt" (etwa kein Container, den
 * das Plugin eingerichtet hat) und zaehlt nicht mit.
 *
 * Geurteilt wird ueber ZEIT, nie ueber einen einzelnen Abruf (Regeln/04,
 * MarstekVenus): massgeblich ist das Alter der letzten gelungenen
 * Momentaufnahme gegen das Dreifache des Takts (MG_OK_ALTER_MIN,
 * Entscheidung 4). Ein einzelner misslungener Lauf bleibt darunter.
 *
 * Gelesen werden nur die zuletzt gemessenen Staende, geschrieben wird nichts.
 * ================================================================== */
function mg_befund()
{
    $cfg = mg_config();
    $b = array();
    $add = function ($bez, $status, $text) use (&$b) {
        $b[] = array('bez' => (string) $bez, 'status' => (int) $status, 'text' => (string) $text);
    };
    $grenze = MG_OK_ALTER_MIN * 60;
    $jetzt = time();
    $eingerichtet = trim((string) $cfg['saic_user']) !== '' && mg_fahrzeug_anzahl($cfg) > 0;
    $roh = mg_raw();
    $wz = $roh['zeit'] !== '' ? strtotime((string) $roh['zeit']) : false;
    $w_alter = ($wz !== false && $wz > 0) ? max(0, $jetzt - $wz) : -1;
    $ll = mg_lesen_lage();

    // 1. Laeuft der Takt? Cron-Eintrag und das Alter des letzten Einlesens.
    list($cr_ok, $cr_text) = mg_cron_probe();
    if ($cr_ok === 0) {
        $add('BEFUND.TAKT', 3, $cr_text);
    } elseif (!$eingerichtet) {
        $add('BEFUND.TAKT', 6, mg_t('BEFUND.NICHT_EINGERICHTET'));
    } elseif ($ll['zeit'] <= 0) {
        $add('BEFUND.TAKT', 4, mg_t('BEFUND.TAKT_NIE'));
    } elseif ($jetzt - $ll['zeit'] > $grenze) {
        $add('BEFUND.TAKT', 3, sprintf(mg_t('BEFUND.TAKT_ALT'), mg_dauer_text($jetzt - $ll['zeit'])));
    } else {
        $add('BEFUND.TAKT', 5, sprintf(mg_t('BEFUND.TAKT_OK'), mg_dauer_text(max(0, $jetzt - $ll['zeit']))));
    }

    // 2. Nimmt der Broker die Anmeldung an?
    if (!$eingerichtet) {
        $add('BEFUND.BROKER', 6, mg_t('BEFUND.NICHT_EINGERICHTET'));
    } elseif ($w_alter >= 0 && $w_alter <= $grenze) {
        $add('BEFUND.BROKER', 5, sprintf(mg_t('BEFUND.BROKER_OK'), mg_dauer_text($w_alter)));
    } elseif ($ll['zeit'] > 0 && !$ll['ok'] && in_array($ll['rc'], array(4, 5, 14), true)) {
        $add('BEFUND.BROKER', 3, $ll['text']);
    } elseif ($ll['zeit'] > 0 && $ll['rc'] === 27) {
        $add('BEFUND.BROKER', 5, $ll['text']);
    } else {
        $add('BEFUND.BROKER', 6, $ll['zeit'] > 0 && $ll['text'] !== '' ? $ll['text'] : mg_t('RC.NICHT_GEMESSEN'));
    }

    // 3. Laeuft der Gateway-Container - nur, wenn das Plugin ihn eingerichtet hat.
    $amp = mg_gw_ampel(false);
    $angelegt = is_file(mg_gw_merkdatei()) || ($amp !== null && !empty($amp['eigen']));
    if (!$angelegt) {
        $add('BEFUND.CONTAINER', -1, mg_t('BEFUND.CONTAINER_ENTFAELLT'));
    } elseif ($amp === null) {
        $add('BEFUND.CONTAINER', 6, mg_t('GW.A_UNGEMESSEN'));
    } else {
        $farbe = isset($amp['container'][0]) ? $amp['container'][0] : 'grau';
        $add('BEFUND.CONTAINER', $farbe === 'gruen' ? 5 : ($farbe === 'gelb' ? 4 : ($farbe === 'rot' ? 3 : 6)),
            (isset($amp['container'][1]) ? $amp['container'][1] : '') . ' '
            . sprintf(mg_t('GW.A_MESSZEIT'), date('d.m.Y H:i', (int) $amp['zeit'])));
    }

    /* Gruppe 39 (1.1.28, 2.1): Gateway V2 - sind die Datenpunkte angehakt?
     * Unter Gateway V1 oder ohne eigene Veroeffentlichung "entfaellt". */
    if (!empty($cfg['mqtt_ein'])) {
        list($v2_ok, $v2_txt) = mg_v2_haken_lage($cfg);
        $add('BEFUND.V2', $v2_ok === 1 ? 5 : ($v2_ok === 0 ? 4 : -1), $v2_txt);
    }

    // 4. Hat sich das Gateway bei MG angemeldet? (A1)
    $anm = mg_gw_anmeldung($cfg, $roh);
    $add('BEFUND.ANMELDUNG', $anm['stufe'] === 1 ? 5 : ($anm['stufe'] === 0 ? 3 : 6), $anm['satz']);

    // 5. Sind die letzten Werte frisch? (Entscheidung 4: 3x Takt)
    if (!$eingerichtet) {
        $add('BEFUND.WERTE', 6, mg_t('BEFUND.NICHT_EINGERICHTET'));
    } elseif ($w_alter < 0 || (int) $roh['anzahl'] <= 0) {
        $add('BEFUND.WERTE', 3, mg_t('GW.A_NIE'));
    } elseif ($w_alter > $grenze) {
        $add('BEFUND.WERTE', 3, sprintf(mg_t('GW.A_ALT'), (int) round($w_alter / 60)));
    } else {
        $add('BEFUND.WERTE', 5, sprintf(mg_t('GW.A_WERTE'), (int) round($w_alter / 60), (int) $roh['anzahl']));
    }

    /* 6. Ein Befehl, den das FAHRZEUG nicht angenommen hat, ist kein Fehler
     * des Plugins - hoechstens ein Hinweis. Rueckgabecode 4 ("remote control
     * instruction failed") heisst in der Regel: das Fahrzeug schlaeft. */
    foreach (mg_fahrzeuge($cfg) as $nr => $fz) {
        $fe = mg_txt('command/error', '', $nr);
        if ($fe === '') {
            continue;
        }
        if (preg_match('/remote control instruction failed|return code\D{0,3}4\b|\b(rc|code)\s*[=:]?\s*4\b/i', $fe)) {
            $add('BEFUND.FAHRZEUG', 6, sprintf(mg_t('BEFUND.SCHLAEFT'), $fz['name']));
        } else {
            $add('BEFUND.FAHRZEUG', 6, sprintf(mg_t('BEFUND.BEFEHLSFEHLER'), $fz['name'],
                mg_kuerzen(mg_zeit_text(mg_gw_maskiert($fe, $cfg)), 120)));
        }
    }
    return $b;
}

/**
 * Die Zusammenfassung: nie besser als der schlechteste Punkt. Reihenfolge
 * vom schlechtesten zum besten 3, 4, 6, 5; "entfaellt" (-1) zaehlt nicht.
 * Rueckgabe array(status, text).
 */
function mg_befund_gesamt(array $b)
{
    $rang = array(3 => 0, 4 => 1, 6 => 2, 5 => 3);
    $schlecht = 5;
    $teile = array();
    $gezaehlt = 0;
    foreach ($b as $e) {
        if (!isset($rang[$e['status']])) {
            continue;
        }
        $gezaehlt++;
        if ($rang[$e['status']] < $rang[$schlecht]) {
            $schlecht = $e['status'];
        }
        if ($e['status'] !== 5) {
            // "Anmeldung bei MG: Anmeldung bei MG gescheitert" nicht doppelt
            $name = mg_t($e['bez']);
            $teile[] = (strpos($e['text'], $name) === 0) ? $e['text'] : $name . ': ' . $e['text'];
        }
    }
    if ($gezaehlt === 0) {
        return array(6, mg_t('BEFUND.LEER'));
    }
    if (!$teile) {
        return array(5, sprintf(mg_t('BEFUND.ALLES_OK'), $gezaehlt));
    }
    return array($schlecht, implode(' | ', $teile));
}

/* ---------------- Healthcheck (bin/healthcheck, gesund.php) ---------------- */

/** Die Fakten fuer den Healthcheck (gesund.php); schreibt nichts, kein Netz, kein docker. Fristen wie mg_befund(). */
function mg_gesund_lage()
{
    $p = mg_paths();
    $cfg = mg_config();
    $fehlt = array();
    if (trim((string) $cfg['saic_user']) === '') { $fehlt[] = mg_t('MQTTR.SAIC_USER'); }
    if (mg_fahrzeug_anzahl($cfg) === 0) { $fehlt[] = mg_t('MQTTR.VIN'); }
    $b = array(count($fehlt) === 2 ? gesund_b_einrichten(mg_t('GESUND.ZUGANG')) : gesund_b_fehlt($fehlt));
    $alter = -1;
    if (!$fehlt) {
        $grenze = MG_OK_ALTER_MIN * 60;
        $oben = gesund_laufzeit();
        $lange = ($oben < 0 || $oben > 600) && gesund_dateialter($p['config']) > 600;     // nicht eben gestartet oder gespeichert
        $ll = mg_lesen_lage();
        $lauf = gesund_b_alter('LAUF', $ll['zeit'] > 0 ? max(0, time() - $ll['zeit']) : -1, $grenze);
        if ($ll['zeit'] <= 0 && $lange && $lauf[0] === 4) { $lauf[0] = 3; }
        $roh = mg_raw();
        $wz = (int) $roh['anzahl'] > 0 ? strtotime((string) $roh['zeit']) : false;
        $alter = $wz ? max(0, time() - $wz) : -1;
        $werte = gesund_b_alter('WERTE', $alter, $grenze);
        if ($alter < 0 && $lange && $werte[0] === 4) { $werte[0] = 3; }
        if ($werte !== null) { $b[] = $lauf; }
        if ($werte !== null && $lauf === null) {
            $weg = !$ll['ok'] && in_array($ll['rc'], $werte[0] === 6 ? array(4, 5) : array(4, 5, 14), true);     // 14: beim Hochfahren nicht erreichbar
            $b[] = $weg ? array(3, mg_t($ll['rc'] === 14 ? 'GESUND.BROKER_WEG' : 'GESUND.BROKER_ABGEWIESEN')) : null;
            $b[] = $werte;
        }
        $prefix = trim((string) $cfg['prefix']) !== '' ? trim((string) $cfg['prefix']) : 'saic';
        if ($werte === null && mg_bool_wert(mg_pick_abs($prefix . '/_internal/lwt'), -1) === 0) {
            $b[] = array($lange ? 3 : ($oben >= 0 && $oben <= 600 ? 6 : 4), mg_t('GESUND.GATEWAY_OFFLINE'));
        }
        if (mg_gw_anmeldung($cfg, $roh)['stufe'] === 0) { $b[] = array(3, mg_t('GESUND.ANMELDUNG')); }
        foreach (mg_fahrzeuge($cfg) as $nr => $f) {
            if (mg_txt('command/error', '', $nr) !== '') { $b[] = array(6, sprintf(mg_t('GESUND.BEFEHL'), $f['name'])); }
        }
    }
    $mqtt = !empty($cfg['mqtt_ein']);
    return array('bereit' => !$fehlt, 'befunde' => $b, 'gut' => gesund_gut('WERTE', $alter),
        'mqtt' => $mqtt ? 'broker' : '', 'haken' => $mqtt && !$fehlt ? mg_v2_haken($cfg) : null);
}

/** Eine Dauer in Sekunden fuer Menschen (Sekunde, Minute, Stunde, Tag). */
function mg_dauer_text($s)
{
    $s = (int) $s;
    if ($s < 0) {
        return mg_t('WORT.UNBEKANNT');
    }
    if ($s < 120) {
        return sprintf(mg_t('DAUER.S'), $s);
    }
    if ($s < 7200) {
        return sprintf(mg_t('DAUER.M'), (int) round($s / 60));
    }
    if ($s < 172800) {
        return sprintf(mg_t('DAUER.H'), (int) round($s / 3600));
    }
    return sprintf(mg_t('DAUER.T'), (int) round($s / 86400));
}

/* ==================================================================
 * Selbstpruefung - beantwortet OHNE Loxone, ob die Einrichtung traegt
 *
 * ok = 1 Haken, 0 Kreuz, 2 Strich ("nicht feststellbar"). Ein Strich ist
 * ausdruecklich KEIN Haken: was nicht gemessen werden konnte, sagt das.
 * ================================================================== */

/**
 * $live = true (nur wenn der Reiter Test serverseitig der offene ist, Regeln/04):
 * die Zeilen, die das Netz oder docker fragen, messen jetzt - die Anmeldung
 * beim Broker, der eigene Endpunkt, die Ampel. Sonst nennen sie den letzten
 * gemessenen Stand oder einen Strich mit Grund.
 */
function mg_selbsttest($live = false)
{
    $cfg = mg_config();
    $z = array();
    $add = function ($schluessel, $ok, $text) use (&$z) {
        $z[] = array('bez' => $schluessel, 'ok' => (int) $ok, 'text' => (string) $text);
    };

    $add('PRUEF.MOSQUITTO', mg_has_mosquitto() ? 1 : 0,
        mg_has_mosquitto() ? 'mosquitto_sub' : 'mosquitto-clients');
    $add('PRUEF.MBSTRING', function_exists('mb_substr') ? 1 : 2,
        function_exists('mb_substr') ? 'mbstring' : 'substr');

    // 1.1.51: faellt das Themen-Praefix auf einen gemeinsamen Bereich unter haus/ (Regeln/07)?
    $mg_hb = mg_pruef_praefix_haus($cfg);
    $add('HAUSBEREICH.F_TEST', $mg_hb[0] === -1 ? 2 : $mg_hb[0], $mg_hb[1]);
    $anzahl = mg_fahrzeug_anzahl($cfg);
    $add('PRUEF.FAHRZEUGE', $anzahl > 0 ? 1 : 0, (string) $anzahl);
    $add('PRUEF.BENUTZER', trim((string) $cfg['saic_user']) !== '' ? 1 : 0,
        trim((string) $cfg['saic_user']));

    /* Nimmt der Broker die Anmeldung des Plugins an? (seit 1.1.18, Befund
     * U10/C2). Bis 1.1.17 zeigte der Reiter bei abgewiesener Anmeldung und
     * bei fehlendem Container dieselben Kreuze, und die Meldung sagte nur
     * "rc=5". Gemessen wird mit denselben Zugangsdaten wie mosquitto_sub
     * (mg_broker_zugang()); ohne offenen Reiter Test gilt das letzte
     * Einlesen des Takts. */
    $prefix = trim((string) $cfg['prefix']) !== '' ? trim((string) $cfg['prefix']) : 'saic';
    $angenommen = -1;       // -1 unbekannt, 0 abgewiesen, 1 angenommen
    $lwt_live = null;
    if ($live) {
        $rf = mg_mqtt_rueckfrage(array($prefix . '/_internal/lwt'));
        if ($rf['lage'] === 'ok' || $rf['connack'] === 0) {
            $angenommen = 1;
            $zug = mg_broker_zugang($cfg);
            $add('PRUEF.ANMELDUNG', 1, sprintf(mg_t('RC.ANGENOMMEN'), mg_t($zug['quelle'] === 'eigen'
                ? 'RC.QUELLE_EIGEN' : ($zug['quelle'] === 'loxberry' ? 'RC.QUELLE_LOXBERRY_KURZ'
                                                                       : 'RC.QUELLE_KEINE'))));
            if ($rf['lage'] === 'ok') {
                $t = $prefix . '/_internal/lwt';
                $lwt_live = isset($rf['behalten'][$t]) ? mg_bool_wert($rf['behalten'][$t], -1) : -1;
            }
        } elseif ($rf['connack'] > 0) {
            $angenommen = 0;
            $add('PRUEF.ANMELDUNG', 0, mg_sub_klartext($rf['connack'] === 4 ? 4 : 5, '', $cfg));
        } elseif (strpos($rf['grund'], 'keine Verbindung') === 0) {
            $angenommen = 0;
            $add('PRUEF.ANMELDUNG', 0, mg_sub_klartext(14, '', $cfg));
        } else {
            $add('PRUEF.ANMELDUNG', 2, $rf['grund']);
        }
    } else {
        $ll = mg_lesen_lage();
        if ($ll['zeit'] <= 0) {
            $add('PRUEF.ANMELDUNG', 2, mg_t('RC.NICHT_GEMESSEN'));
        } elseif (in_array($ll['rc'], array(4, 5, 14), true) && !$ll['ok']) {
            $angenommen = 0;
            $add('PRUEF.ANMELDUNG', 0, $ll['text'] . ' ' . sprintf(mg_t('RC.STAND'), date('H:i', $ll['zeit'])));
        } elseif ($ll['ok'] || $ll['rc'] === 27) {
            $angenommen = 1;
            $add('PRUEF.ANMELDUNG', 1, sprintf(mg_t('RC.STAND'), date('H:i', $ll['zeit'])));
        } else {
            $add('PRUEF.ANMELDUNG', 2, $ll['text']);
        }
    }

    $roh = mg_raw();
    $add('PRUEF.THEMEN', $roh['anzahl'] > 0 ? 1 : 0, (string) (int) $roh['anzahl']);
    $alter = $roh['zeit'] !== '' ? (int) round((time() - strtotime($roh['zeit'])) / 60) : -1;
    // Dieselbe Grenze wie OK im Endpunkt (Entscheidung 4): bis 1.1.17 5 min.
    $add('PRUEF.MOMENTAUFNAHME', ($alter >= 0 && $alter <= MG_OK_ALTER_MIN) ? 1 : ($alter < 0 ? 0 : 2),
        $alter >= 0 ? ($alter . ' min') : '');

    // Trifft der eingetragene Basispfad wirklich etwas?
    $treffer = 0;
    foreach (mg_fahrzeuge($cfg) as $nr => $f) {
        if (mg_themen_anzahl($nr) > 0) { $treffer++; }
    }
    $add('PRUEF.BASISPFAD', ($anzahl > 0 && $treffer === $anzahl) ? 1 : ($treffer > 0 ? 2 : 0),
        $treffer . '/' . $anzahl);

    $lwt = ($lwt_live !== null) ? $lwt_live : mg_bool_wert(mg_pick_abs($prefix . '/_internal/lwt'), -1);
    /* Kein Letzter Wille, aber der Broker nimmt die Anmeldung an: dann
     * meldet sich schlicht kein Gateway - das ist ein Befund, kein Strich
     * (seit 1.1.18, Befund U10; bis 1.1.17 stand hier in dieser Lage ein
     * Strich, genau wie bei abgewiesener Anmeldung). */
    if ($lwt === -1 && $angenommen === 1) {
        $add('PRUEF.GATEWAY', 0, mg_t('RC.KEIN_GATEWAY'));
    } else {
        $add('PRUEF.GATEWAY', $lwt === 1 ? 1 : ($lwt === 0 ? 0 : 2),
            $lwt === 1 ? 'online' : ($lwt === 0 ? 'offline' : ''));
    }

    $erreicht = 0;
    foreach (mg_fahrzeuge($cfg) as $nr => $f) {
        if (mg_bool('available', -1, $nr) === 1) { $erreicht++; }
    }
    $add('PRUEF.ERREICHBAR', ($anzahl > 0 && $erreicht === $anzahl) ? 1 : ($erreicht > 0 ? 2 : 0),
        $erreicht . '/' . $anzahl);

    $auto = mg_mqtt_gateway_autostart();
    $add('PRUEF.AUTOSTART', $auto === true ? 1 : ($auto === false ? 0 : 2), '');
    $add('PRUEF.MERKWORT', trim((string) $cfg['aktionstoken']) !== '' ? 1 : 0, '');
    /* War die Konfiguration heil, als sie zum ERSTEN Mal gelesen wurde?
     *
     * Ein geheilter Schaden ist kein Nicht-Schaden: die Zweitschrift kann
     * aelter sein als das, was verlorenging, und die Ursache (volles
     * Dateisystem, Stromausfall beim Schreiben) besteht fort. Ohne diese Zeile
     * erfaehrt der Bediener nie, dass etwas war - nur das Protokoll wuesste
     * es. mg_config_lage() haelt deshalb den ZUERST gesehenen Zustand fest;
     * das mg_config() eine Zeile weiter oben wuerde sonst "ok" melden. */
    $mg_lage = mg_config_lage();
    $add('PRUEF.KONFIG',
        ($mg_lage === 'ok' || $mg_lage === '') ? 1 : ($mg_lage === 'leer' ? 2 : 0),
        $mg_lage);

    // Ein Zustand fuer die beiden folgenden Proben - einmal gebildet.
    $probe_st = mg_state(1);

    // Die eigene Vorlage: wohlgeformt?
    if (function_exists('simplexml_load_string')) {
        list(, $inhalt) = mg_vorlage(1, 'mg');
        $add('PRUEF.VORLAGE', (@simplexml_load_string($inhalt) === false) ? 0 : 1, '');
    } else {
        $add('PRUEF.VORLAGE', 2, '');
    }

    /* Trifft jede Befehlserkennung genau eine Stelle?
     *
     * Geprueft wird die WIRKUNG, nicht die Schreibweise: der Suchtext aus
     * mg_check() wird auf die ECHTE Antwortzeile losgelassen. Ein Vergleich
     * der blossen Namen waere zu streng - FZALTER endet zwar auf ALTER, aber
     * ";ALTER=" kommt in ";FZALTER=" nicht vor, und genau dafuer traegt der
     * Suchtext das Semikolon. Eine Pruefzeile, die ohne Fehler rot wird, ist
     * schlimmer als keine. */
    $eindeutig = 1;
    $doppelt = '';
    foreach (mg_zeilen() as $zk => $zi) {
        $zeile = mg_line($zk, 1, $probe_st);
        foreach (array_keys(mg_felder_von($zk)) as $feld) {
            $treffer = substr_count($zeile, ';' . $feld . '=');
            if ($treffer !== 1) {
                $eindeutig = 0;
                $doppelt = $zi['kopf'] . ': ' . $feld . ' = ' . $treffer . 'x';
            }
        }
    }
    $add('PRUEF.EINDEUTIG', $eindeutig, $doppelt);
    /* Kommt am Ende der Schale wieder an, was die Veroeffentlichung
     * hineingegeben hat? Diese Zeile braucht keinen Broker - und genau sie
     * haette den Befund von 1.1.2 am ersten Tag gefunden. */
    if (!empty($cfg['mqtt_ein'])) {
        list($mq_ok, $mq_txt) = mg_mqtt_probe(1);
        $add('PRUEF.MQTT', $mq_ok, $mq_txt);
    }
    $add('PRUEF.REITER', mg_reiter_stimmig(), '');
    list($sa_ok, $sa_txt) = mg_smactive_probe();
    $add('PRUEF.SMACTIVE', $sa_ok, $sa_txt);
    list($fo_ok, $fo_txt) = mg_formularprobe();
    $add('PRUEF.FORMULAR', $fo_ok, $fo_txt);
    /* Geht nur zurueckbehalten hinaus, was in der Positivliste steht? Und
     * steht dort kein Thema, das nach Regeln/07 nie retained sein darf (der
     * Dienst ueber sich selbst, Alter/Dauer, Messwerte mit Zeitbezug,
     * Tageswerte, die Fenster der Meldungen)? Jeder Name der Liste muss
     * ausserdem wirklich gesendet werden - sonst ist sie veraltet. */
    $re_liste = mg_mqtt_retain_liste();
    $re_namen = array();
    foreach (array_keys(mg_mqtt_themen()) as $re_t) {
        $re_namen[substr($re_t, strlen('<n>/'))] = true;
    }
    $re_nie = array('ok', 'themen', 'erreichbar', 'gateway', 'fehler', 'alter', 'fahrzeugalter', 'restzeit', 'leistung', 'tempo',
                    'innentemperatur', 'aussentemperatur', 'ac_leistung', 'ac_strom',
                    'ac_spannung', 'km_tag', 'verbrauch_tag', 'push_aktiv', 'push_test',
                    'batterie12v', 'reifen_vl', 'reifen_vr', 'reifen_hl', 'reifen_hr',
                    'anmeldung',    // seit 1.1.19: gateway/anmeldung, Dienstaussage
                    'vorklima');    // Gruppe 39 (1.1.28): Dienstaussage, fluechtig
    $re_fehler = array();
    if (mg_mqtt_behalten('x/1/mg_unbekannt', '1')) { $re_fehler[] = 'mg_unbekannt'; }
    foreach ($re_nie as $re_n) {
        if (mg_mqtt_behalten('x/1/' . $re_n, '1')) { $re_fehler[] = $re_n; }
    }
    foreach (array_keys($re_liste) as $re_n) {
        if (!isset($re_namen[$re_n])) { $re_fehler[] = $re_n . '?'; }
    }
    $add('PRUEF.RETAIN', ($re_liste && !$re_fehler) ? 1 : 0,
        $re_fehler ? implode(', ', $re_fehler)
                   : (count($re_liste) . '/' . count($re_namen)));

    if (!empty($cfg['abfahrt_ein'])) {
        $ab = mg_abfahrt_lesen();
        $add('PRUEF.ABFAHRT', $ab['lage'] === 'ok' ? 1 : ($ab['lage'] === 'unbekannt' ? 2 : 0),
            $ab['lage'] === 'ok'
                ? ('OK=' . $ab['ok'] . ', ABFAHRT_IN=' . $ab['in'] . ', ' . $ab['alter'] . ' s')
                : $ab['grund']);
    }
    if (!empty($cfg['ladeempf_ein'])) {
        $h = mg_horcher_zustand();
        $gefunden = 0;
        foreach ($h['themen'] as $t) {
            if (isset($h['werte'][$t])) { $gefunden++; }
        }
        $add('PRUEF.HORCHER',
            ($h['themen'] && $gefunden === count($h['themen'])) ? 1 : ($gefunden ? 2 : 0),
            $gefunden . '/' . count($h['themen']));
    }

    /* Gruppe 39 (1.1.28): Gateway V2, Befehlsbruecke, Haus-Quellen,
     * Vorklimatisierung, Ladekosten, Vorlagen, Endpunkt. Gelesen wird nur. */
    if (!empty($cfg['mqtt_ein'])) {
        list($v2_ok, $v2_txt) = mg_v2_haken_lage($cfg);
        $add('PRUEF.V2_HAKEN', $v2_ok, $v2_txt);
    }
    list($bb_ok, $bb_txt) = mg_bruecke_lage();
    $add('PRUEF.BRUECKE', $bb_ok === true ? 1 : ($bb_ok === null ? 2 : 0), $bb_txt);
    foreach (mg_haus_pruefzeilen($cfg) as $hz) {
        $add($hz[0], $hz[1], $hz[2]);
    }
    if (!empty($cfg['abfahrt_ein'])) {
        $vk_merk = mg_json_lesen(mg_paths()['tmp'] . '/automatik.json');
        $vk_nr = (string) max(1, (int) $cfg['abfahrt_fahrzeug']);
        $vk = isset($vk_merk['vorklima'][$vk_nr]) ? $vk_merk['vorklima'][$vk_nr] : array();
        $vk_w = mg_vorklima_wert($vk, time());
        $add('PRUEF.VORKLIMA', $vk_w === -1 ? 0 : 1, sprintf(mg_t('PRUEFTEXT.VORKLIMA'),
            isset($vk['kennung']) ? date('d.m. H:i', (int) $vk['kennung']) : '-',
            isset($vk['versuche']) ? (int) $vk['versuche'] : 0, $vk_w));
        if (empty($cfg['haus_abfahrt_ein'])) {
            $add('PRUEF.TERMIN_ALT', 2, mg_t('PRUEFTEXT.TERMIN_ALT'));
        }
    }
    if (!empty($cfg['haus_strompreis_ein'])) {
        foreach (mg_fahrzeuge($cfg) as $lk_nr => $lk_fz) {
            $lk = mg_json_lesen(mg_ladung_laufend_datei($lk_nr));
            if (!isset($lk['beginn_t'])) { continue; }
            $lk_p = isset($lk['proben']) && is_array($lk['proben']) ? $lk['proben'] : array();
            list($lk_k, , , $lk_ab, $lk_g) = mg_ladung_kosten($lk_p);
            $add('PRUEF.LADEKOSTEN', ($lk_g === 'ok' || !$lk_p) ? 2 : 0, sprintf(mg_t('PRUEFTEXT.LADEKOSTEN'),
                $lk_fz['name'], count($lk_p), (int) round($lk_ab * 100), $lk_g));
        }
    }
    /* 1.1.31: Sprachansagen. Die Ziele, die Regeln, der Haus-Schalter (nur im offenen Reiter); eingerichtete Ziele antworten mit
     * ihrer Selbstpruefung, die nichts spricht. Ein nicht eingerichtetes Ziel ist kein Kreuz. */
    $az_stand = array(1 => 1, 0 => 0, -1 => 2, -2 => 2);
    $az_k = mg_ansage_k();
    foreach (ansage_regel_lage(mg_tts($cfg), mg_ansage_regeln($cfg), $az_k, $live) as $az_i => $az_z) {
        $add('PRUEF.ANSAGE_' . (int) $az_i, $az_stand[$az_z[0]], $az_z[1]);
    }
    list($az_b) = ansage_ziele_bereit(ansage_tafel_einreihen(ansage_token_fuer_lauf(mg_tts($cfg), $cfg['ansage_token_herkunft'], $az_k), mg_ansage_regeln($cfg), $az_k, true), $az_k);
    $hf_fremd = array();     // 1.1.33: aus dem Stundenlauf; Ausgabe laeuft durch mg_e()
    foreach (array_keys(mg_hf_fremd_lesen()) as $hf_s) { $hf_fremd[] = substr($hf_s, strlen('haus/fahrzeug/')); }
    if (empty($cfg['haus_fahrzeug_ein'])) {
        $add('PRUEF.HAUS_FAHRZEUG', 2, mg_t('PRUEFTEXT.HAUS_FAHRZEUG_AUS'));
    } elseif ($hf_fremd) {
        $add('PRUEF.HAUS_FAHRZEUG', 0, sprintf(mg_t('PRUEFTEXT.HAUS_FAHRZEUG_FREMD'), implode(', ', $hf_fremd)));
    } else {
        $add('PRUEF.HAUS_FAHRZEUG', 1, sprintf(mg_t('PRUEFTEXT.HAUS_FAHRZEUG'), implode(', ', mg_haus_fahrzeug_namen($cfg))));
    }
    if ($az_b !== null && mg_tts($cfg)['mode'] !== 'aus') {
        list($az_s, $az_h) = ansage_pruefzeile($az_b, $live, $az_k);
        $add('PRUEF.ANSAGE_MELDET', $az_stand[$az_s], trim(html_entity_decode(strip_tags((string) $az_h), ENT_QUOTES, 'UTF-8')));
    }
    list($vl_ok, $vl_txt) = mg_vorlagen_pruefen();
    $add('PRUEF.VORLAGEN', $vl_ok, $vl_txt);
    $add('PRUEF.ENDPUNKT_EIN', empty($cfg['endpunkt_ein']) ? 2 : 1,
        mg_t(empty($cfg['endpunkt_ein']) ? 'PRUEFTEXT.ENDPUNKT_AUS' : 'PRUEFTEXT.ENDPUNKT_AN'));

    /* Die Pflichtzeilen aus Regeln/04 (seit 1.1.18, Befund U13): der eigene
     * Endpunkt wird wirklich aufgerufen (nur im offenen Reiter Test), und der
     * Cron-Eintrag wird an ALLEN Cron-Orten gesucht. */
    if ($live) {
        list($ep_ok, $ep_text) = mg_endpunkt_probe($cfg);
        $add('PRUEF.ENDPUNKT', $ep_ok, $ep_text);
    } else {
        $add('PRUEF.ENDPUNKT', 2, mg_t('PRUEF.NUR_LIVE'));
    }
    list($cr_ok, $cr_text) = mg_cron_probe();
    $add('PRUEF.CRON', $cr_ok, $cr_text);

    /* Docker und die drei Zeilen der Ampel (G9), je mit ganzem Satz. Gelb
     * ("veraltet", "fruehere Installation") verlangt eine Handlung und steht
     * deshalb als Kreuz; grau ist "nicht feststellbar". Gemessen hat der
     * Aufrufer (index.php misst im offenen Reiter Test oder Gateway einmal);
     * hier wird nur gelesen, damit docker nicht zweimal gefragt wird. */
    $amp = mg_gw_ampel(false);
    if ($amp === null) {
        foreach (array('PRUEF.DOCKER', 'PRUEF.GW_CONTAINER', 'PRUEF.GW_ANMELDUNG', 'PRUEF.GW_WERTE') as $b) {
            $add($b, 2, mg_t('GW.A_UNGEMESSEN'));
        }
    } else {
        $bei = ' ' . sprintf(mg_t('GW.A_MESSZEIT'), date('d.m.Y H:i', (int) $amp['zeit']));
        $add('PRUEF.DOCKER', $amp['docker'] === 'ok' ? 1 : ($amp['docker'] === 'fehlt' ? 2 : 0),
            $amp['docker_satz'] . $bei);
        foreach (array('container' => 'PRUEF.GW_CONTAINER', 'anmeldung' => 'PRUEF.GW_ANMELDUNG',
                       'werte' => 'PRUEF.GW_WERTE') as $zk => $b) {
            $farbe = $amp[$zk][0];
            $add($b, $farbe === 'gruen' ? 1 : ($farbe === 'grau' ? 2 : 0), $amp[$zk][1] . $bei);
        }
    }
    /* A1 (seit 1.1.19): dieselbe Aussage wie die Ampel, aus derselben
     * Funktion - unabhaengig davon, ob die Ampel schon gemessen ist. */
    $anm = mg_gw_anmeldung($cfg);
    $add('PRUEF.MG_ANMELDUNG', $anm['stufe'] === 1 ? 1 : ($anm['stufe'] === 0 ? 0 : 2), $anm['satz']);
    return $z;
}

/**
 * Antwortet der eigene Endpunkt? Ein echter Aufruf auf 127.0.0.1 (Regeln/04):
 * nur er findet getrennte Baeume, in denen mg.php mit HTTP 500 antwortet.
 * Drei Ausgaenge: 1 HTTP 200 mit der erwarteten Kennung, 0 eine andere
 * Antwort (mit Code und Rumpfanfang), 2 gar keine Antwort - ein Webserver,
 * der nur eine Anfrage zugleich bedient, kann sich nicht selbst aufrufen.
 */
function mg_endpunkt_probe($cfg = null)
{
    if ($cfg === null) {
        $cfg = mg_config();
    }
    $token = is_string($cfg['aktionstoken']) ? $cfg['aktionstoken'] : '';
    if ($token === '' || mg_paths()['lbhome'] === '') {
        return array(2, mg_t('PRUEF.ENDPUNKT_KEIN'));
    }
    $port = mg_webport();
    $url = 'http://127.0.0.1' . ($port === 80 ? '' : ':' . $port)
         . mg_endpunkt(false, 'selftest=1&token=' . rawurlencode($token));
    list($roh, $status) = mg_http_holen($url, 3);
    if ($roh === false && $status === '') {
        return array(2, mg_t('PRUEF.ENDPUNKT_STUMM'));
    }
    if (preg_match('#^HTTP/\S+\s+200\b#', $status) && strpos((string) $roh, 'SELFTEST;OK=1;TOKEN=OK') !== false) {
        return array(1, 'HTTP 200, SELFTEST;OK=1;TOKEN=OK');
    }
    return array(0, trim($status) . ' - ' . mg_kuerzen(trim(preg_replace('/\s+/', ' ', (string) $roh)), 80));
}

/**
 * Steht der Cron-Eintrag? Gesucht an ALLEN Cron-Orten (glob ueber
 * system/cron/cron.*), Bauart Raumklima 0.11.8: ein fester Pfad zeigte dort
 * am Geraet einen Strich. Ein Verzeichnis an der Stelle ist ein Befund - es
 * laeuft nie (Regeln/06).
 */
function mg_cron_probe()
{
    $p = mg_paths();
    if ($p['lbhome'] === '') {
        return array(2, mg_t('PRUEF.CRON_KEINE_WURZEL'));
    }
    $dateien = array();
    $verz = array();
    foreach (glob($p['lbhome'] . '/system/cron/cron.*/' . $p['plugin']) ?: array() as $f) {
        if (is_dir($f)) {
            $verz[] = $f;
        } elseif (is_file($f)) {
            $dateien[] = $f;
        }
    }
    if ($verz) {
        return array(0, sprintf(mg_t('PRUEF.CRON_VERZEICHNIS'), implode(', ', $verz)));
    }
    if (!$dateien) {
        return array(0, sprintf(mg_t('PRUEF.CRON_FEHLT'), 'system/cron/cron.*/' . $p['plugin']));
    }
    return array(1, implode(', ', $dateien));
}

/**
 * Reiterleiste, Bereiche und Positivliste der index.php gegeneinander zaehlen.
 *
 * Alle drei Stellen stehen in der index.php ausgeschrieben - das muessen sie,
 * weil hausstandard_pruefen.py sie als Literal sucht und eine erzeugte Leiste
 * als "trifft nicht zu" meldet. Ausgeschrieben koennen sie aber auseinander
 * laufen; genau dafuer gibt es diese Zeile.
 */
/**
 * Die Admin-Oberflaeche finden - auch im INSTALLIERTEN Aufbau.
 *
 * Im entpackten Archiv liegen html/ und htmlauth/ nebeneinander,
 * installiert aber in getrennten Baeumen mit einer plugins-Ebene
 * dazwischen:
 *     <home>/webfrontend/html/plugins/<ordner>/mg_lib.php
 *     <home>/webfrontend/htmlauth/plugins/<ordner>/index.php
 * dirname(__DIR__) traf deshalb NUR im Archiv. Die drei
 * Selbstpruefungen darunter lieferten am Geraet dauerhaft den Strich
 * "nicht feststellbar", waehrend die Pruefkette im Archiv gruene Haken
 * sah - der Fehler war also gerade dort unsichtbar, wo gemessen wurde.
 *
 * Rueckgabe: der Pfad, oder '' wenn die Datei nirgends liegt.
 */
function mg_htmlauth_index()
{
    $p = mg_paths();
    $kandidaten = array(dirname(__DIR__) . '/htmlauth/index.php');
    if (!empty($p['lbhome'])) {
        $wurzel = $p['lbhome'] . '/webfrontend/htmlauth/plugins/';
        $kandidaten[] = $wurzel . basename(__DIR__) . '/index.php';
        $ordner = getenv('LBPPLUGINDIR');
        if ($ordner) {
            $kandidaten[] = $wurzel . $ordner . '/index.php';
        }
        /* Kein fester Ordnername als letzter Kandidat: bis 1.1.14 las die
         * Selbstpruefung sonst die Oberflaeche des FREMDEN gleichnamigen
         * Plugins, sobald die eigene fehlte (gemessen 18.09.2026 in WSL,
         * Pruefung-MGiSmart-1.1.14, Fall P5). "nicht feststellbar" ist dann
         * die richtige Antwort. */
    }
    foreach ($kandidaten as $k) {
        if (is_file($k)) {
            return $k;
        }
    }
    return '';
}

function mg_reiter_stimmig()
{
    $datei = mg_htmlauth_index();
    if ($datei === '') {
        return 2;
    }
    $q = (string) @file_get_contents($datei);
    if (!preg_match('/\$mg_reiter\s*=\s*array\((.*?)\);/s', $q, $t)) {
        return 0;
    }
    preg_match_all("/'tab-([a-z]+)'/", $t[1], $n);
    $liste = $n[1];
    preg_match_all('/data-ziel="tab-([a-z]+)"/', $q, $l);
    $leiste = $l[1];
    preg_match_all('/id="tab-([a-z]+)"/', $q, $b);
    $bereiche = $b[1];
    if (!$liste || !$leiste || !$bereiche) {
        return 0;
    }
    sort($liste);
    sort($leiste);
    sort($bereiche);
    return ($liste === $leiste && $liste === $bereiche) ? 1 : 0;
}

/**
 * Setzt der SERVER das sm-active - an der Leiste UND an den Bereichen?
 *
 * .sm-seite steht auf display:none. Vergibt die Klasse allein das
 * JavaScript, ist die Seite ohne Skript vollstaendig leer - genau das war
 * bis 1.0.2 der Fall. Und hausstandard_pruefen.py kann es nicht sehen: eine
 * zusammengesetzte Klasse meldet es als "nicht pruefbar", und ein
 * "nicht pruefbar" liest sich beim Ueberfliegen wie ein Haken.
 */
function mg_smactive_probe()
{
    $datei = mg_htmlauth_index();
    if ($datei === '') {
        return array(2, '');
    }
    $s = (string) @file_get_contents($datei);
    $anzahl = preg_match_all('/data-ziel="tab-([a-z]+)"/', $s, $y);
    $leiste = preg_match_all('/class="sm-tab<\?=[^>]*sm-active/', $s);
    $bereiche = preg_match_all('/class="sm-seite<\?=[^>]*sm-active/', $s);
    if ($anzahl > 0 && $leiste >= $anzahl && $bereiche >= $anzahl) {
        return array(1, $anzahl . '/' . $anzahl);
    }
    return array(0, $leiste . ' / ' . $bereiche . ' ' . mg_t('WORT.VON') . ' ' . $anzahl);
}

/**
 * Traegt JEDES Formular das Merkmal gegen fremde Absender?
 *
 * Der Wachposten am Eingang nuetzt nichts, wenn ein Formular das Merkmal
 * nicht mitschickt - dann tut es einfach nichts mehr, und der Anwender sucht
 * den Fehler bei sich. Die leere Menge zuerst: "alle 0 von 0 in Ordnung" ist
 * kein Haken.
 */
function mg_formularprobe()
{
    $datei = mg_htmlauth_index();
    if ($datei === '') {
        return array(2, '');
    }
    $s = (string) @file_get_contents($datei);
    $gesamt = 0;
    $ohne = 0;
    if (preg_match_all('/<form\s/', $s, $y, PREG_OFFSET_CAPTURE)) {
        foreach ($y[0] as $f) {
            $gesamt++;
            $ende = strpos($s, '</form>', $f[1]);
            $blk = substr($s, $f[1], ($ende === false ? 400 : $ende - $f[1]));
            if (strpos($blk, 'name="fmt"') === false) { $ohne++; }
        }
    }
    if ($gesamt === 0) {
        return array(0, '0/0');
    }
    return array($ohne > 0 ? 0 : 1, ($gesamt - $ohne) . '/' . $gesamt);
}

/* ==================================================================
 * Sprache (Pflicht: Deutsch und Englisch)
 *
 * Englisch ist die Rueckfallebene, nicht Deutsch: wer eine dritte Sprache
 * eingestellt hat, versteht eher Englisch.
 * ================================================================== */

function mg_sprache()
{
    $sprache = 'de';
    if (class_exists('LBSystem', false) && method_exists('LBSystem', 'lblanguage')) {
        $sprache = LBSystem::lblanguage();
    } elseif (getenv('LBLANG')) {
        $sprache = getenv('LBLANG');
    }
    $sprache = strtolower(substr((string) $sprache, 0, 2));
    return in_array($sprache, array('de', 'en'), true) ? $sprache : 'en';
}

/**
 * Der Ordner der Sprachdateien (a2, Verbesserungsbau 01.10.2026: aus mg_t()
 * herausgezogen, damit mg_t_in() denselben nimmt). Siehe den Kommentar in
 * mg_t(): nie ein Pfad ab der Laufwerkswurzel. '' = keiner.
 */
function mg_sprachordner()
{
    $p = mg_paths();
    if ($p['lbhome'] !== ''
        && is_dir($p['lbhome'] . '/templates/plugins/' . $p['plugin'] . '/lang')) {
        return $p['lbhome'] . '/templates/plugins/' . $p['plugin'] . '/lang';
    }
    if (basename(dirname(__DIR__)) !== 'plugins') {
        return dirname(dirname(__DIR__)) . '/templates/lang';
    }
    return '';
}

/**
 * a2: einen Satz in einer BESTIMMTEN Sprache (de/en), Englisch als
 * Rueckfall. Fuer die LoxBerry-Benachrichtigung aus dem Takt: dort ist
 * LBSystem nicht geladen, und mg_t() spraeche die Rueckfallsprache.
 */
function mg_t_in($schluessel, $sprache)
{
    $pfad = mg_sprachordner();
    $sprache = in_array($sprache, array('de', 'en'), true) ? $sprache : 'en';
    $texte = array();
    foreach (array_unique(array('en', $sprache)) as $s) {
        $t = ($pfad === '') ? false : @parse_ini_file($pfad . '/language_' . $s . '.ini', true, INI_SCANNER_RAW);
        if (is_array($t)) {
            $texte = array_replace_recursive($texte, $t);
        }
    }
    list($a, $k) = array_pad(explode('.', $schluessel, 2), 2, '');
    return (isset($texte[$a][$k]) && is_scalar($texte[$a][$k])) ? trim((string) $texte[$a][$k], '"') : $schluessel;
}

/** a2: die Sprache des LoxBerry (LBLANG, sonst general.json Base.Lang), de oder en. */
function mg_lb_sprache()
{
    $s = (string) getenv('LBLANG');
    $p = mg_paths();
    if ($s === '' && $p['lbhome'] !== '' && is_file($p['lbhome'] . '/config/system/general.json')) {
        $g = json_decode((string) @file_get_contents($p['lbhome'] . '/config/system/general.json'), true);
        if (is_array($g) && isset($g['Base']['Lang']) && is_string($g['Base']['Lang'])) {
            $s = $g['Base']['Lang'];
        }
    }
    $s = strtolower(substr($s, 0, 2));
    return in_array($s, array('de', 'en'), true) ? $s : 'en';
}

function mg_t($schluessel)
{
    static $texte = null;
    if ($texte === null) {
        /* Welche Sprachdateien gelten, entscheiden mg_paths() und der eigene
         * Ablageort - nie ein Pfad ab der Laufwerkswurzel. Bis 1.1.16 wurde
         * ohne Wurzel '' . '/templates/plugins/html/lang' gefragt, also ab /,
         * und zwar VOR den eigenen Dateien (in WSL im eigenen Wurzelbaum
         * gemessen, Pruefung-MGiSmart-1.1.17, Fall P3).
         *   1. Anlage: <Wurzel>/templates/plugins/<ordner>/lang
         *   2. ausgepacktes Archiv (diese Datei liegt nicht unter
         *      .../plugins/<ordner>): dessen eigenes templates/lang */
        $pfad = mg_sprachordner();   // a2: eine Stelle fuer den Ordner
        $texte = $pfad === '' ? false
            : @parse_ini_file($pfad . '/language_' . mg_sprache() . '.ini', true, INI_SCANNER_RAW);
        if (!is_array($texte)) { $texte = array(); }
        $rueck = $pfad === '' ? false
            : @parse_ini_file($pfad . '/language_en.ini', true, INI_SCANNER_RAW);
        if (is_array($rueck)) { $texte = array_replace_recursive($rueck, $texte); }
        foreach ($texte as $ab => $paare) {
            if (!is_array($paare)) { continue; }
            foreach ($paare as $s => $w) {
                $texte[$ab][$s] = trim((string) $w, '"');
            }
        }
    }
    list($a, $s) = array_pad(explode('.', $schluessel, 2), 2, '');
    return isset($texte[$a][$s]) ? $texte[$a][$s] : $schluessel;
}

/* ==================================================================
 * Loxone-Vorlagen
 *
 * Gepruefter PHP-Nachbau des LoxoneTemplateBuilder - Attributreihenfolge,
 * CRLF und der Tabulator vor den Kindelementen entsprechen dem Original.
 * templateType: 1 = UDP-Eingang, 2 = HTTP-Eingang, 3 = Ausgang.
 * ================================================================== */

function mg_vx($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function mg_xml_virtual_in_http($kopf, $cmds)
{
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    $o .= '<VirtualInHttp HintText="" ';
    $o .= 'Title="' . mg_vx($kopf['title']) . '" ';
    $o .= 'Comment="' . mg_vx(isset($kopf['comment']) ? $kopf['comment'] : '') . '" ';
    $o .= 'Address="' . mg_vx(isset($kopf['address']) ? $kopf['address'] : '') . '" ';
    $o .= 'PollingTime="' . mg_vx(isset($kopf['polling']) ? $kopf['polling'] : '300') . '"';
    $o .= '>' . $crlf;
    $o .= "\t" . '<Info templateType="2" minVersion="17010727"/>' . $crlf;
    foreach ($cmds as $c) {
        $o .= "\t" . '<VirtualInHttpCmd ';
        $o .= 'Title="' . mg_vx($c['title']) . '" ';
        $o .= 'Comment="' . mg_vx($c['comment']) . '" ';
        $o .= 'Check="' . mg_vx($c['check']) . '" ';
        $o .= 'Signed="' . ($c['min'] < 0 ? 'true' : 'false') . '" ';
        $o .= 'Analog="' . ($c['analog'] ? 'true' : 'false') . '" ';
        $o .= 'SourceValLow="0" DestValLow="0" SourceValHigh="1" DestValHigh="1" DefVal="0" ';
        $o .= 'MinVal="' . (int) $c['min'] . '" ';
        $o .= 'MaxVal="' . (int) $c['max'] . '" ';
        $o .= 'Unit="' . mg_vx(isset($c['unit']) ? $c['unit'] : '<v>') . '" ';
        $o .= 'HintText=""';
        $o .= '/>' . $crlf;
    }
    $o .= '</VirtualInHttp>' . $crlf;
    return $o;
}

/**
 * Ausgangsvorlage.
 *
 * Ein analoger VirtualOutCmd traegt vier Attribute mehr als ein digitaler:
 * SourceValLow, DestValLow, SourceValHigh, DestValHigh zwischen RepeatRate
 * und HintText. CmdOnMethod="GET" steht auch an einem Ausgang mit
 * Geraetepfad - das ist an einer echten Ausfuhr gemessen.
 */
function mg_xml_virtual_out($kopf, $cmds)
{
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    $o .= '<VirtualOut HintText="" ';
    $o .= 'Title="' . mg_vx($kopf['title']) . '" ';
    $o .= 'Comment="' . mg_vx(isset($kopf['comment']) ? $kopf['comment'] : '') . '" ';
    $o .= 'Address="' . mg_vx(isset($kopf['address']) ? $kopf['address'] : '') . '" ';
    $o .= 'CmdInit="" ';
    $o .= 'CloseAfterSend="false" ';
    $o .= 'CmdSep=""';
    $o .= '>' . $crlf;
    $o .= "\t" . '<Info templateType="3" minVersion="17010727"/>' . $crlf;
    foreach ($cmds as $c) {
        $analog = !empty($c['analog']);
        $o .= "\t" . '<VirtualOutCmd ';
        $o .= 'Title="' . mg_vx($c['title']) . '" ';
        $o .= 'Comment="' . mg_vx(isset($c['comment']) ? $c['comment'] : '') . '" ';
        $o .= 'CmdOnMethod="GET" ';
        $o .= 'CmdOffMethod="GET" ';
        $o .= 'CmdOn="' . mg_vx($c['on']) . '" ';
        $o .= 'CmdOnHTTP="" CmdOnPost="" ';
        $o .= 'CmdOff="' . mg_vx(isset($c['off']) ? $c['off'] : '') . '" ';
        $o .= 'CmdOffHTTP="" CmdOffPost="" ';
        $o .= 'CmdAnswer="" ';
        $o .= 'Analog="' . ($analog ? 'true' : 'false') . '" ';
        $o .= 'Repeat="0" RepeatRate="0" ';
        if ($analog) {
            $o .= 'SourceValLow="0" DestValLow="0" SourceValHigh="1" DestValHigh="1" ';
        }
        $o .= 'HintText=""';
        $o .= '/>' . $crlf;
    }
    $o .= '</VirtualOut>' . $crlf;
    return $o;
}

/** Der Rechnername, unter dem der Miniserver den LoxBerry erreicht. */
function mg_host()
{
    if (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])
        && $_SERVER['HTTP_HOST'] !== '') {
        return preg_replace('/[^A-Za-z0-9\.\-:]/', '', (string) $_SERVER['HTTP_HOST']);
    }
    return gethostname() ?: 'loxberry';
}

/**
 * Die Adresse des Endpunkts - an EINER Stelle gebildet.
 *
 * Bis 1.0.8 setzten die Oberflaeche und mg_vorlage() sie unabhaengig
 * voneinander zusammen, mit verschiedenen Rueckfallebenen fuer den
 * Ordnernamen; die Baustein-Liste zeigte eine dritte, abgeschnittene Form.
 * Zwei Stellen, die dasselbe zusammensetzen, laufen auseinander.
 */
function mg_endpunkt($absolut = true, $parameter = '')
{
    $p = mg_paths();
    $pfad = '/plugins/' . $p['plugin'] . '/mg.php';
    if ($parameter !== '') {
        $pfad .= '?' . ltrim($parameter, '?');
    }
    return $absolut ? ('http://' . mg_host() . $pfad) : $pfad;
}

/** Adresse eines schaltenden Aufrufs, samt Merkwort. */
function mg_aktionsadresse($befehl, $nr = 1, $zusatz = '', $absolut = false)
{
    $cfg = mg_config();
    $q = 'cmd=' . rawurlencode($befehl);
    if ($zusatz !== '') {
        $q .= '&' . $zusatz;
    }
    if ((int) $nr > 1) {
        $q .= '&fahrzeug=' . (int) $nr;
    }
    $q .= '&token=' . rawurlencode((string) $cfg['aktionstoken']);
    return mg_endpunkt($absolut, $q);
}

/** Vorlage fuer den Import in Loxone Config. Rueckgabe: array(name, inhalt) */
function mg_vorlage($nr = 1, $zeile = 'mg')
{
    $zn = mg_zeilen();
    if (!isset($zn[$zeile])) {
        $zeile = 'mg';
    }
    $cfg = mg_config();
    /* Fahrzeug 1 behaelt die Titel aus 1.0.8 (MG_SOC), damit eine bestehende
     * Anlage nach dem erneuten Import nicht zwei Namensfamilien fuehrt
     * (mg_eingangsname()). */
    $q = 'zeile=' . $zeile;
    if ((int) $nr > 1) {
        $q .= '&fahrzeug=' . (int) $nr;
    }
    $cmds = array();
    foreach (mg_felder_von($zeile) as $feld => $info) {
        $einheit = $info['einheit'];
        /* Der Comment wird in Loxone Config zum Kachelnamen (Regeln/07) und
         * soll 40 Zeichen nicht ueberschreiten. Die Feldbeschreibung hat zwei
         * Abnehmer: die Spalte "Bedeutung" braucht den ganzen Satz, die
         * Vorlage einen kurzen Namen. Seit 1.1.18 (Befund U16, 10 von 56
         * Befehlen ueber 40 Zeichen) steht der kurze in [KACHEL]; fehlt einer,
         * gilt der lange. Der TITEL bleibt, sonst legte ein erneuter Import
         * neue Bausteine an. */
        /* Bis 1.1.25 hiess die Variable hier $name - und ueberschrieb den
         * Fahrzeugnamen: der Behaelter trug den Kachelnamen des LETZTEN Felds
         * ("1 = Stecker an Ladesaeule (Gesamt)" statt "MG 1 (Gesamt)").
         * Behoben in 1.1.26 (Welle Bild 19); der Titel kommt jetzt aus
         * mg_behaelter_titel(). */
        $kachel = mg_t('KACHEL.' . $feld);
        $kname = ($kachel !== 'KACHEL.' . $feld) ? $kachel : mg_t($info['bez']);
        $cmds[] = array(
            'title' => mg_eingangsname($feld, $nr),
            'comment' => $kname . ($einheit !== '' ? ' [' . $einheit . ']' : ''),
            'check' => mg_check($feld),
            'unit' => ($einheit !== '' ? '<v.1> ' . $einheit : '<v.1>'),
            'analog' => $info['analog'], 'min' => $info['min'], 'max' => $info['max'],
        );
    }
    $dateiname = 'VI_mgismart_' . $zeile . ((int) $nr > 1 ? '_' . (int) $nr : '') . '.xml';
    return array($dateiname, mg_xml_virtual_in_http(array(
        'title' => mg_behaelter_titel($nr, $zeile, $cfg),   // fest deutsch (1.1.26)
        'address' => mg_endpunkt(true, $q),
        'polling' => (string) $zn[$zeile]['takt'],
        'comment' => mg_t('VORLAGE.KOPF') . ' ' . date('d.m.Y') . '. ' . mg_t('VORLAGE.HINWEIS'),
    ), $cmds));
}

/**
 * Vorlage der Steuerbefehle (VirtualOut).
 *
 * Ein Zustand gehoert an EINEN Ausgang mit Ein- und Ausbefehl, nicht an zwei
 * Ausgaenge - Laden, Scheiben- und Batterieheizung sind so ein Fall. Das
 * Standklima seit 1.1.26 nicht mehr (E9): "Standklima einschalten" ohne
 * Ausbefehl, "Standklima ausschalten" als eigener Ausgang. Befehle mit
 * Zusatzwert werden analog und tragen <v.0> als Platzhalter
 * (mg_befehl_platzhalter()). Titel fest deutsch, Comment uebersetzt (E16).
 */
function mg_vorlage_vo($nr = 1)
{
    $cfg = mg_config();
    $liste = mg_befehle();
    /* Wer als Gegenstueck eines anderen gefuehrt wird, bekommt keinen eigenen
     * Ausgang - er steht dort als Ausbefehl. */
    $gegenstuecke = array();
    foreach ($liste as $k => $b) {
        if (!empty($b['gegen'])) {
            $gegenstuecke[$b['gegen']] = $k;
        }
    }
    $cmds = array();
    foreach ($liste as $k => $b) {
        if (isset($gegenstuecke[$k])) {
            continue;
        }
        if (!empty($b['gefahr']) && empty($cfg['gefahr_ein'])) {
            continue;
        }
        if (!empty($b['plan']) && empty($cfg['plan_ein'])) {
            continue;
        }
        /* Die FREIE Form des Plans braucht zwei Uhrzeiten und einen Modus -
         * das kann ein virtueller Ausgang nicht liefern, weder digital noch
         * analog. In der Vorlage stehen deshalb nur die beiden Schalter, die
         * das eingestellte Fenster ein- und ausschalten. */
        if (isset($b['nutzlast'])
            && in_array($b['nutzlast'], array('ladeplan', 'heizplan'), true)) {
            continue;
        }
        $titel = mg_befehl_titel($k, $nr);   // fest deutsch (1.1.26)
        if (!empty($b['textwert'])) {
            foreach ($b['werte'] as $wert) {
                $cmds[] = array(
                    'title' => $titel . ' - ' . $wert,
                    'comment' => mg_t($b['bez']) . ' - ' . $wert,
                    'on' => mg_aktionsadresse($k, $nr, $b['zusatz'] . '=' . $wert, false),
                    'off' => '', 'analog' => false,
                );
            }
            continue;
        }
        $analog = !empty($b['zusatz']);
        $zusatz = $analog ? ($b['zusatz'] . '=' . mg_befehl_platzhalter()) : '';
        $ein = mg_aktionsadresse($k, $nr, $zusatz, false);
        $aus = '';
        if (!empty($b['gegen']) && isset($liste[$b['gegen']])) {
            $aus = mg_aktionsadresse($b['gegen'], $nr, '', false);
        }
        $cmds[] = array(
            'title' => $titel,
            'comment' => mg_t($b['bez']),   // uebersetzt; bis 1.1.25 das MQTT-Thema
            'on' => $ein, 'off' => $aus, 'analog' => $analog,
        );
    }
    $dateiname = 'VQ_mgismart' . ((int) $nr > 1 ? '_' . (int) $nr : '') . '.xml';
    return array($dateiname, mg_xml_virtual_out(array(
        'title' => mg_behaelter_titel($nr, 'befehle', $cfg),   // fest deutsch (1.1.26)
        'address' => 'http://' . mg_host(),
        'comment' => mg_t('VORLAGE.KOPF') . ' ' . date('d.m.Y') . '. ' . mg_t('VORLAGE.HINWEIS'),
    ), $cmds));
}

/**
 * Der Abo-Hinweis in der Fassung, die zum Gateway passt.
 *
 * MGiSmart verzweigte seit 1.1.0 an EINER Stelle (LOX.ABO_PFLICHT) und
 * behauptete an der zweiten (MQTTR.ABO_HINWEIS) weiter unbedingt den
 * V1-Satz. Unter Gateway V2 standen dadurch beide Texte auf der Seite -
 * gefunden am 25.08.2026 durch gateway_wirkung.py, nicht durch Lesen.
 */
function mg_abo_text()
{
    $g = mg_mqtt_gateway_info();
    $f = ($g === null) ? 0 : (int) $g['fassung'];
    if ($f <= 0) {
        return mg_t('MQTTR.ABO_UNBEKANNT');
    }
    return mg_t($f >= 2 ? 'MQTTR.ABO_V2' : 'MQTTR.ABO_HINWEIS')
         . ' <span class="sm-mono">'
         . sprintf(mg_t('MQTTR.ABO_GEMESSEN'), $f) . '</span>';
}

/* ==================================================================
 * Werte pruefen - EINE Regel je Einstellung (seit 1.1.18)
 *
 * Dieselbe Pruefung fuer die Formulare (Befund U8) und fuer das
 * Zurueckspielen einer Sicherung (Bauart E, Befund C5/U2). Bis 1.1.17
 * wurden Formularwerte still verbogen ("abc" wurde zur Kapazitaet 1, der
 * Port 70000 zu 65535, "saic test" zu "saictest"), und eine Sicherung wurde
 * nur an ihren Schluesseln geprueft, nicht an den Werten: ein Aktionstoken
 * als Liste landete in mg.json, danach nahm der Endpunkt "token=Array" an;
 * eine Liste von Listen unter "vins" legte das Plugin unter PHP 8 still.
 *
 * Arten:
 *   ganz min max     ganze Zahl im Bereich
 *   zahl min max     Dezimalzahl im Bereich (im Formular auch mit Komma)
 *   flag             0 oder 1 (nur Datei; im Formular ist es ein Haken)
 *   muster re grund  Zeichenkette, die auf das Muster passt
 *   frei max         Zeichenkette ohne Steuerzeichen, hoechstens max Byte
 *   koord max        leer oder Dezimalzahl bis +-max
 *   uhrzeit          HH:MM (auch HH:MM:SS, gespeichert als HH:MM)
 *   modus            eine Betriebsart des Ladeplans
 *   befehl           ein Befehlsname, den mg_befehl_aufloesen() ohne Zusatz kennt
 *   vins, namen, notify, token   eigene Pruefung
 *
 * Die Grenzen sind die des Formulars (min/max der Eingabefelder und bis
 * 1.1.17 die Klemmen im Speicher-Handler). ladungen_max hat kein Feld; 10 bis
 * 10000 ist eine eigene Wahl (mg_ladung_pruefen() nimmt mindestens 10).
 * ================================================================== */
function mg_wert_regeln()
{
    $praefix = array('muster', '/^(?=.*[A-Za-z0-9_\-])[A-Za-z0-9_\-\/]{1,64}\z/', 'WERT.PRAEFIX');
    return array(
        'broker_host' => array('muster', '/^[A-Za-z0-9.\-:\[\]]{1,253}\z/', 'WERT.HOST'),
        'broker_port' => array('ganz', 1, 65535),
        'broker_user' => array('frei', 256),
        'broker_pass' => array('frei', 256),
        'prefix' => $praefix,
        'saic_user' => array('frei', 256),
        'saic_pass' => array('frei', 256),
        'vins' => array('vins'),
        'vin' => array('muster', '/^([A-Za-z0-9]{6,32})?\z/', 'WERT.VIN'),
        'capacity' => array('zahl', 1, 200),
        'namen' => array('namen'),
        'commands' => array('flag'),
        'gefahr_ein' => array('flag'),
        'befehl_abstand' => array('ganz', 0, 3600),
        'strom_abstand' => array('ganz', 0, 3600),
        'befehle_stunde' => array('ganz', 1, 500),
        'wirkung_pruefen' => array('flag'),
        'wartezeit' => array('ganz', 2, 20),
        'ort_ein' => array('flag'),
        'heim_breite' => array('koord', 90),
        'heim_laenge' => array('koord', 180),
        'heim_radius' => array('ganz', 20, 20000),
        'notify' => array('notify'),
        'notify.push_minutes' => array('ganz', 1, 60),
        'mqtt_ein' => array('flag'),
        'mqtt_praefix' => $praefix,
        'abfahrt_ein' => array('flag'),
        'abfahrt_praefix' => $praefix,
        'abfahrt_vorlauf' => array('ganz', 1, 180),
        'abfahrt_temp' => array('ganz', 16, 30),
        'abfahrt_fahrzeug' => array('ganz', 1, 9),
        'ladeempf_ein' => array('flag'),
        'ladeempf_thema' => array('muster', '/^[^\s"\'\x00-\x1F\x7F]{0,200}\z/', 'WERT.THEMA'),
        'ladeempf_grenze' => array('zahl', -1000000000, 1000000000),
        'ladeempf_unter' => array('flag'),
        'ladeempf_hoch' => array('befehl'),
        'ladeempf_runter' => array('befehl'),
        'ladeempf_fahrzeug' => array('ganz', 1, 9),
        'plan_ein' => array('flag'),
        'plan_von' => array('uhrzeit'),
        'plan_bis' => array('uhrzeit'),
        'plan_modus' => array('modus'),
        'heizplan_von' => array('uhrzeit'),
        'ladungen_ein' => array('flag'),
        'ladungen_max' => array('ganz', 10, 10000),
        'aktionstoken' => array('token'),
        // Gruppe 39 (1.1.28)
        'befehle_mqtt_ein' => array('flag'),
        'befehle_mqtt_steuern' => array('flag'),
        'endpunkt_ein' => array('flag'),
        'haus_abfahrt_ein' => array('flag'),
        'vorklima_anwesend_ein' => array('flag'),
        'ankunft_ein' => array('flag'),
        'ankunft_quellen' => array('quellen'),
        'haus_strompreis_ein' => array('flag'),
        'vorklima_wetter_ein' => array('flag'),
        'vorklima_kalt_unter' => array('ganz', -30, 45),
        'vorklima_heiss_ueber' => array('ganz', -30, 45),
        // 1.1.31: Sprachansagen
        'tts' => array('tts'),
        'ansage_regeln' => array('ansage_regeln'),
        'ansage_haken' => array('ansage_haken'),
        'meldung' => array('meldung'),     // 1.1.51: Block des gemeinsamen Moduls meldung.php
        'schaubild' => array('schaubild'),
        'ansage_token_herkunft' => array('ansage_herkunft'),
        'kabel_soc' => array('ganz', 1, 100),
        'kabel_uhr' => array('uhrzeit'),
        'kabel_abfahrt_min' => array('ganz', 0, 720),
        'signal_kabel' => array('flag'),
        'signal_praefix' => array('muster', '/^[A-Za-z0-9_\-]{1,40}\z/', 'WERT.PRAEFIX'),
        'vorklima_min_soc' => array('ganz', 0, 100),
        'vorklima_nur_kabel' => array('flag'),
        'haus_fahrzeug_ein' => array('flag'),
    );
}

/** Eine Zahl so schreiben, wie sie in der Meldung stehen soll. */
function mg_wert_zahltext($z)
{
    return rtrim(rtrim(number_format((float) $z, 6, ',', ''), '0'), ',');
}

/**
 * Einen Wert pruefen.
 *
 * $formular = true: der Wert kommt als Text aus einem Formular (schon am Rand
 * beschnitten - das Formular darf trimmen, wenn es den beschnittenen Wert
 * speichert). false: der Wert kommt aus einer Datei; dann muss auch der TYP
 * zu dem der Vorgabe passen, und ein Rand wird nicht beschnitten, sondern
 * abgewiesen (Regeln/05, "geprueft wird der Wert, der gespeichert wird").
 *
 * Rueckgabe array(ok, wert, grund) - wert in der Form, die gespeichert wird;
 * grund ein Satzteil fuer die Meldung.
 */
function mg_wert_pruefen($k, $w, $formular = false)
{
    $regeln = mg_wert_regeln();
    $vorg = mg_vorgaben();
    if (!isset($regeln[$k])) {
        return array(false, null, mg_t('WERT.UNBEKANNT'));
    }
    $r = $regeln[$k];
    $art = $r[0];
    $d = array_key_exists($k, $vorg) ? $vorg[$k] : 0;
    /* Der Typ. Aus einem Formular kommt immer Text; aus einer Datei muss er
     * zur Vorgabe passen: Zahl zu Zahl, Text zu Text, Liste zu Liste. */
    if ($formular) {
        if (!is_string($w)) {
            return array(false, null, mg_t('WERT.TYP_TEXT'));
        }
    } elseif (is_array($d)) {
        if (!is_array($w)) {
            return array(false, null, mg_t('WERT.TYP_LISTE'));
        }
    } elseif (is_int($d) || is_float($d)) {
        if (!is_int($w) && !is_float($w)) {
            return array(false, null, mg_t('WERT.TYP_ZAHL'));
        }
    } elseif (!is_string($w)) {
        return array(false, null, mg_t('WERT.TYP_TEXT'));
    }

    if ($art === 'ganz' || $art === 'zahl') {
        $s = is_string($w) ? $w : (is_int($w) ? (string) $w
            : rtrim(rtrim(sprintf('%.6F', $w), '0'), '.'));
        if ($formular && $art === 'zahl' && substr_count($s, ',') === 1 && strpos($s, '.') === false) {
            $s = str_replace(',', '.', $s);
        }
        $muster = ($art === 'ganz') ? '/^-?[0-9]{1,10}\z/' : '/^-?[0-9]{1,10}(\.[0-9]{1,6})?\z/';
        $grund = sprintf(mg_t($art === 'ganz' ? 'WERT.GANZ' : 'WERT.ZAHL'),
            mg_wert_zahltext($r[1]), mg_wert_zahltext($r[2]));
        if (!preg_match($muster, $s)) {
            return array(false, null, $grund);
        }
        $z = ($art === 'ganz') ? (int) $s : (float) $s;
        if ($z < $r[1] || $z > $r[2]) {
            return array(false, null, $grund);
        }
        return array(true, $z, '');
    }
    if ($art === 'flag') {
        if ((is_int($w) || is_float($w)) && ((float) $w === 0.0 || (float) $w === 1.0)) {
            return array(true, (int) $w, '');
        }
        return array(false, null, mg_t('WERT.FLAG'));
    }
    if ($art === 'muster') {
        if (!is_string($w) || !preg_match($r[1], $w)) {
            return array(false, null, mg_t($r[2]));
        }
        return array(true, $w, '');
    }
    if ($art === 'frei') {
        if (!is_string($w) || strlen($w) > $r[1] || preg_match('/[\x00-\x1F\x7F]/', $w)) {
            return array(false, null, sprintf(mg_t('WERT.TEXT'), $r[1]));
        }
        return array(true, $w, '');
    }
    if ($art === 'koord') {
        $s = is_string($w) ? $w : '';
        if ($formular) {
            $s = str_replace(',', '.', $s);
        }
        if ($s === '') {
            return array(true, '', '');
        }
        if (!preg_match('/^-?[0-9]{1,3}(\.[0-9]{1,8})?\z/', $s) || abs((float) $s) > $r[1]) {
            return array(false, null, sprintf(mg_t('WERT.KOORD'), $r[1]));
        }
        return array(true, $s, '');
    }
    if ($art === 'uhrzeit') {
        $u = is_string($w) ? mg_uhrzeit($w) : '';
        if ($u === '' || (!$formular && trim($w) !== $w)) {
            return array(false, null, mg_t('WERT.UHRZEIT'));
        }
        return array(true, $u, '');
    }
    if ($art === 'modus') {
        if (!is_string($w) || !in_array($w, mg_planmodi(), true)) {
            return array(false, null, sprintf(mg_t('WERT.MODUS'), implode(', ', mg_planmodi())));
        }
        return array(true, $w, '');
    }
    if ($art === 'befehl') {
        $ok = false;
        if (is_string($w) && $w !== '') {
            list($ok, , , , ) = mg_befehl_aufloesen($w, null);
        }
        return $ok ? array(true, $w, '') : array(false, null, mg_t('WERT.BEFEHL'));
    }
    if ($art === 'token') {
        if (!is_string($w) || !preg_match('/^[A-Za-z0-9_.\-]{0,64}\z/', $w)) {
            return array(false, null, mg_t('WERT.TOKEN'));
        }
        return array(true, $w, '');
    }
    if ($art === 'quellen') {   // Gruppe 39: je Fahrzeug '', tag:<name> oder person:<name>
        if (!is_array($w) || count($w) > 20 || ($w && array_keys($w) !== range(0, count($w) - 1))) {
            return array(false, null, mg_t('WERT.QUELLEN'));
        }
        foreach ($w as $v) {
            if (!is_string($v) || ($v !== '' && mg_ankunft_thema($v) === '')) {
                return array(false, null, mg_t('WERT.QUELLEN'));
            }
        }
        return array(true, array_values($w), '');
    }
    if ($art === 'vins') {
        if (!is_array($w) || count($w) > 20 || ($w && array_keys($w) !== range(0, count($w) - 1))) {
            return array(false, null, mg_t('WERT.VINS'));
        }
        foreach ($w as $v) {
            if (!is_string($v) || !preg_match('/^[A-Za-z0-9]{6,32}\z/', $v)) {
                return array(false, null, mg_t('WERT.VINS'));
            }
        }
        return array(true, array_values($w), '');
    }
    if ($art === 'namen') {
        if (!is_array($w) || count($w) > 20) {
            return array(false, null, mg_t('WERT.NAMEN'));
        }
        foreach ($w as $v) {
            if (!is_string($v) || strlen($v) > 256 || preg_match('/[\x00-\x1F\x7F]/', $v)) {
                return array(false, null, mg_t('WERT.NAMEN'));
            }
        }
        return array(true, array_values($w), '');
    }
    if ($art === 'tts') {
        // Eine Sicherung traegt nie ein Sprechtoken (Hausregel Sprachmodul); eine Datei mit einem stammt nicht von hier.
        $g = '';
        if (ansage_sicherung_mangel($w) || ansage_wert_pruefen($w, $g, mg_ansage_modi()) === null) {
            return array(false, null, mg_t('WERT.ANSAGE'));
        }
        return array(true, $w, '');
    }
    if ($art === 'ansage_regeln') {
        $g = '';
        $r = ansage_regeln_wert($w, $g);
        return $r === null ? array(false, null, mg_t('WERT.ANSAGE')) : array(true, $r, '');
    }
    if ($art === 'ansage_herkunft') {
        if (!is_array($w)) { return array(false, null, mg_t('WERT.ANSAGE')); }
        foreach ($w as $nk => $nv) {
            if (!in_array($nk, ansage_token_felder(), true) || $nv !== 'nachbar') { return array(false, null, mg_t('WERT.ANSAGE')); }
        }
        return array(true, $w, '');
    }
    if ($art === 'meldung') {     // 1.1.51: Block 'Meldungen an SignalBot' (meld_block_pruefen(), fail closed)
        $mf = meld_block_pruefen($w, mg_meld_anlaesse());
        if ($mf) {
            $mt = array();
            foreach ($mf as $mx) { $mt[] = meld_beanstandung_text($mx, mg_meld_k()); }
            return array(false, null, implode('; ', $mt));
        }
        return array(true, $w, '');
    }
    if ($art === 'schaubild') {
        return schaubild_block_ok($w) ? array(true, $w, '') : array(false, null, schaubild_t('BLOCK_FORM', array('t' => 'mg_t')));
    }
    if ($art === 'ansage_haken') {
        if (!is_array($w)) { return array(false, null, mg_t('WERT.ANSAGE')); }
        $aus = array();
        foreach ($w as $nk => $nv) {
            if (!array_key_exists($nk, mg_ansage_haken_vorgabe()) || !in_array($nv, array(0, 1, '0', '1'), true)) {
                return array(false, null, mg_t('WERT.ANSAGE'));
            }
            $aus[$nk] = (int) $nv;
        }
        return array(true, $aus, '');
    }
    if ($art === 'notify') {
        if (!is_array($w)) {
            return array(false, null, mg_t('WERT.NOTIFY'));
        }
        $aus = array();
        foreach ($w as $nk => $nv) {
            if (in_array($nk, array('push', 'soc_voll', 'stecker', 'offen', 'fenster', 'fehler', 'kabel_vergessen'), true)) {
                list($ok, $nw, ) = mg_wert_pruefen('commands', $nv, false);
            } elseif ($nk === 'push_minutes') {
                list($ok, $nw, ) = mg_wert_pruefen('notify.push_minutes', $nv, false);
            } else {
                $ok = false;
            }
            if (!$ok) {
                return array(false, null, mg_t('WERT.NOTIFY'));
            }
            $aus[$nk] = $nw;
        }
        return array(true, $aus, '');
    }
    return array(false, null, mg_t('WERT.UNBEKANNT'));
}

/**
 * Schluessel, die eine Sicherung aus einer FRUEHEREN Fassung nicht tragen
 * kann. Fehlt einer davon, behaelt er seinen jetzigen Wert, statt die ganze
 * Datei abzuweisen - sonst waere jede Sicherung aus 1.1.17 mit dem Einbau
 * des iSMART-Kennworts (1.1.18) wertlos geworden. Jeder andere fehlende
 * Schluessel bleibt eine Beanstandung.
 */
function mg_sicherung_neue_schluessel()
{
    /* Gruppe 39 (1.1.28): die Schalter der neuen Fassung. Eine Sicherung aus
     * 1.1.27 kennt sie nicht - sie behalten ihren jetzigen Wert; so setzt das
     * Zurueckspielen endpunkt_ein nicht auf 0 (BMS N12). */
    return array('saic_pass', 'befehle_mqtt_ein', 'befehle_mqtt_steuern', 'endpunkt_ein', 'haus_abfahrt_ein',
                 'vorklima_anwesend_ein', 'ankunft_ein', 'ankunft_quellen', 'haus_strompreis_ein',
                 'vorklima_wetter_ein', 'vorklima_kalt_unter', 'vorklima_heiss_ueber',
                 'tts', 'ansage_regeln', 'ansage_haken', 'ansage_token_herkunft', 'kabel_soc', 'kabel_uhr', 'kabel_abfahrt_min',
                 'signal_kabel', 'signal_praefix', 'vorklima_min_soc', 'vorklima_nur_kabel', 'haus_fahrzeug_ein',     // 1.1.31
                 'meldung',     // 1.1.51
                 'schaubild');
}

/* Eine Sicherungsdatei einlesen - und dabei NICHTS durchgehen lassen.
 *
 * 1.1.43: Die eigene Lesefunktion mg_sicherung_lesen() entfaellt. Lesen und
 * Pruefen macht das gemeinsame Sicherungsmodul (sicherung_lesen() bzw.
 * sicherung_zurueckspielen(), Beschreibung mg_sicherung_beschreibung(); Auftrag
 * des Hausherrn 12.11.2026, Werkzeuge/gemeinsam/sicherung.php). Bis 1.1.42
 * stand hier eine eigene Schleife: ein unbekannter Schluessel - oben wie in den
 * Bloecken notify, tts, ansage_regeln und ansage_haken - wies die ganze Datei
 * ab, und eine Datei ohne Kennzeichen oder mit dem eines anderen Plugins wurde
 * gelesen wie eine eigene (gemessen 12.11.2026 an 1.1.42 mit
 * Werkzeuge/sicherung_pruefstand.py --profil ist, Klasse A).
 *
 * Seither: der Kopf traegt _plugin = 'LoxBerry-Plugin-MGiSmart' und _fassung;
 * eine Datei mit fremdem Kennzeichen wird abgewiesen, eine ohne nur dann
 * gelesen, wenn sie eine aeltere eigene Sicherung ist (mg_sicherung_alt_erkennen(),
 * ab 1.1.18); unbekannte Schluessel oben und in den Bloecken werden verworfen
 * und mit Namen gemeldet; ein leerer Wert ueberschreibt keinen bestehenden.
 * Wie bisher: jeder Wert geht durch mg_wert_pruefen() (Typ und Regel der
 * Vorgabe, Bauart E) und wird in dessen Normalform uebernommen; eine halb
 * gueltige Datei aendert nichts, alle Beanstandungen werden gesammelt; was
 * eine fruehere Fassung nicht kennen konnte (mg_sicherung_neue_schluessel()),
 * behaelt den geltenden Wert; die geltenden Sprechtoken und der Vermerk
 * ansage_token_herkunft bleiben. Die Beanstandungen tragen KEINE Auszeichnung
 * und werden NICHT maskiert: die Oberflaeche gibt sie maskiert aus (Befund U6). */

/**
 * 1.1.43: Die Beschreibung dieser Linie fuer das gemeinsame Sicherungsmodul.
 *
 * Bekannt ist jeder Schluessel von mg_vorgaben(). Die Bloecke und ihre
 * Unterschluessel sind die, die diese Fassung liest und schreibt (gemessen
 * 12.11.2026): notify die Schalter von mg_wert_pruefen('notify') und
 * push_minutes; tts die Schluessel von ansage_vorgaben(), die Liste ziele
 * (art/wo/laut/sprache/ein, ansage_werk_block()) und die Sprechtoken (ein
 * gesichertes Sprechtoken weist mg_wert_pruefen('tts') ab); ansage_regeln die
 * Schluessel von ansage_regeln_vorgaben(); ansage_haken die von
 * mg_ansage_haken_vorgabe(). vins, namen und ankunft_quellen sind Listen von
 * Texten ohne Unterschluessel.
 *
 * Was fehlen darf (wie bis 1.1.42): mg_sicherung_neue_schluessel() behaelt
 * den geltenden Wert; ansage_token_herkunft kommt nie aus einer Datei.
 * Die Texte gehen unmaskiert hinaus ('e'): die Oberflaeche maskiert jede
 * Meldung bei der Ausgabe (mg_e()).
 */
function mg_sicherung_beschreibung()
{
    $p = mg_paths();
    $vorg = mg_vorgaben();
    $wandeln = function ($k) {
        return function ($w) use ($k) {
            list($ok, $x) = mg_wert_pruefen($k, $w, false);
            return $ok ? $x : $w;
        };
    };
    $schluessel = array();
    foreach (array_keys($vorg) as $k) {
        $schluessel[$k] = array('art' => 'wert');
    }
    $schluessel['notify'] = sicherung_block(array('push', 'soc_voll', 'stecker', 'offen', 'fenster', 'fehler',
                                                  'kabel_vergessen', 'push_minutes'));
    $schluessel['tts'] = sicherung_block(array_merge(array_keys(ansage_vorgaben()), ansage_geheim()),
                             array('ziele' => sicherung_liste(array('art', 'wo', 'laut', 'sprache', 'ein'))))
                       + array('sichern' => 'ansage_sicherung_bereinigen');
    $schluessel['ansage_regeln'] = sicherung_block(array_keys(ansage_regeln_vorgaben()));
    $schluessel['ansage_haken'] = sicherung_block(array_keys(mg_ansage_haken_vorgabe()));
    $schluessel['meldung'] = meld_sicherung_knoten(mg_meld_anlaesse(), mg_meld_k());     // 1.1.51
    $schluessel['schaubild'] = schaubild_sicherung_knoten(array('t' => 'mg_t'));
    foreach (array_keys($vorg) as $k) {
        $schluessel[$k]['wandeln'] = $wandeln($k);
    }
    foreach (mg_sicherung_neue_schluessel() as $k) {
        if ($k !== 'ansage_token_herkunft' && isset($schluessel[$k])) {
            $schluessel[$k]['fehlt'] = 'behalten';
        }
    }
    return array(
        'kennzeichen' => 'LoxBerry-Plugin-MGiSmart',
        'hinweis' => mg_t('EINST.SICH_KOPF'),
        /* Die Fassung im Kopf kommt aus der Plugin-Datenbank bzw. plugin.cfg - keine fuenfte Stelle neben den
         * vier, die Werkzeuge/fassung_setzen.py pflegt. */
        'home' => isset($p['lbhome']) ? (string) $p['lbhome'] : '', 'ordner' => (string) $p['plugin'],
        'plugin_cfg' => dirname(dirname(__DIR__)) . '/plugin.cfg',
        'vorgaben' => $vorg,
        'schluessel' => $schluessel,
        'nie_aus_datei' => array('ansage_token_herkunft'),
        /* Die Pruefung "die Datei traegt ein Sprechtoken" (mg_wert_pruefen('tts')) muss den Block der DATEI
         * sehen: Regel 3 des Moduls setzt fuer ein leeres Sprechtoken das geltende ein. Seit Modul 1.2.0 kommt
         * der Block der Datei als 4. Argument; geprueft wird der Block mit den Sprechtoken, wie sie in der Datei
         * stehen (bis zur Umstellung setzte 'vorbehandeln' sie dafuer zurueck). */
        'pruefen' => function ($k, $w, $neu = null, $roh = null) {
            if ($k === 'tts' && is_array($w) && is_array($roh)) {
                foreach (ansage_geheim() as $s) {
                    if (array_key_exists($s, $roh)) { $w[$s] = $roh[$s]; } else { unset($w[$s]); }
                }
            }
            list($ok, , $grund) = mg_wert_pruefen($k, $w, false);
            /* 1.1.51: kein Praefix auf einem gemeinsamen Bereich unter haus/ (Regeln/07) - wie im Formular. */
            if ($ok && $k === 'mqtt_praefix' && is_string($w) && hb_bereich(trim($w, '/ ')) !== '') {
                $ok = false;
                $grund = sprintf(mg_t('HAUSBEREICH.SICH_W'), hb_bereich(trim($w, '/ ')));
            }
            return $ok ? '' : sprintf(mg_t('EINST.SICH_WERT'), $k, $grund);
        },
        'vorbereiten' => function ($neu, $jetzt, $r) {
            /* 1.1.31: die geltenden Sprechtoken bleiben (die Sicherung traegt keine). */
            if (!in_array('tts', $r['fehlt_behalten'], true) && isset($neu['tts']) && is_array($neu['tts'])) {
                $neu['tts'] = ansage_sicherung_tokens_behalten($neu['tts'], isset($jetzt['tts']) ? $jetzt['tts'] : array());
            }
            /* Der Vermerk gehoert zum Token dieser Anlage: er reist nicht mit. */
            $neu['ansage_token_herkunft'] = (isset($jetzt['ansage_token_herkunft']) && is_array($jetzt['ansage_token_herkunft']))
                ? $jetzt['ansage_token_herkunft'] : array();
            return $neu;
        },
        'uebersetzer' => 'mg_sicherung_alt_erkennen',
        't' => 'mg_t',
        'e' => function ($s) { return (string) $s; },
    );
}

/**
 * 1.1.43: Eine Sicherung dieser Linie aus der Zeit vor dem Kennzeichen _plugin
 * (1.1.18 bis 1.1.42) traegt den lesbaren Kopf _hinweis aus EINST.SICH_KOPF,
 * den nur der Sichern-Knopf dieser Linie schreibt - je nach Sprache der
 * Oberflaeche deutsch oder englisch. Gemessen 12.11.2026 an allen 26 Fassungen
 * 1.1.18 bis 1.1.43 (Ordner und Archive): je Sprache genau ein Wortlaut, er
 * beginnt mit "Sicherung des Plugins MG iSmart." bzw. "Backup of the MG iSmart
 * plugin.". Daran wird sie erkannt. 1.1.5 bis 1.1.17 schrieben gar keinen Kopf;
 * eine solche Datei ist nicht sicher von einer fremden zu unterscheiden und
 * wird abgewiesen (Entscheidung des Hausherrn 12.11.2026).
 */
function mg_sicherung_alt_erkennen($d)
{
    if (!is_array($d) || !isset($d['_hinweis']) || !is_string($d['_hinweis'])) {
        return null;
    }
    foreach (array('Sicherung des Plugins MG iSmart.', 'Backup of the MG iSmart plugin.') as $anfang) {
        if (strpos($d['_hinweis'], $anfang) === 0) {
            return $d;
        }
    }
    return null;
}

/**
 * 1.1.43: Die Sicherung als Feld - lesbarer Kopf (_hinweis, _plugin, _fassung,
 * _stand, bei Bedarf _warnung) und alle Schluessel der Vorgaben aus der
 * geltenden Konfiguration, gebaut vom gemeinsamen Sicherungsmodul
 * (sicherung_bauen()). Der Block tts in der geprueften Form von mg_tts() und
 * ohne Sprechtoken; der Vermerk ansage_token_herkunft geht nie mit. X-3 wie
 * bisher: wuerde das eigene Zurueckspielen die Datei abweisen, nennt _warnung
 * die Namen, nie Werte; geliefert wird sie trotzdem.
 */
function mg_sicherung_daten($cfg = null)
{
    if ($cfg === null) {
        $cfg = mg_config();
    }
    $cfg['tts'] = mg_tts($cfg);
    return sicherung_bauen(mg_sicherung_beschreibung(), $cfg);
}

/**
 * X-3 (Verbesserungsbau 01.10.2026): Wuerde die EIGENE Sicherung das eigene
 * Zurueckspielen bestehen? Seit 1.1.43 dieselbe Pruefung wie beim
 * Zurueckspielen ueber das Sicherungsmodul (sicherung_selbstpruefung()) an
 * genau der Datei, die "Einstellungen sichern" liefert. Rueckgabe: die Namen
 * der beanstandeten Schluessel, nie Werte; leer = sie besteht.
 * Anlass: mg_config() prueft beim Lesen keine Grenzen - ein von Hand
 * eingetragener Wert (capacity 500) stand in der Sicherung, und die eigene
 * Datei wurde danach abgewiesen.
 */
function mg_rueckspiel_maengel($cfg = null)
{
    if ($cfg === null) {
        $cfg = mg_config();
    }
    $daten = mg_sicherung_daten($cfg);
    unset($daten['_warnung']);
    return sicherung_selbstpruefung(mg_sicherung_beschreibung(), $daten, $cfg);
}

/**
 * 1.1.43: Nach dem Zurueckspielen nachziehen und sagen, was mit dem Dienst
 * geschah (Regeln/05). Rueckgabe array(Hinweise, Fehler), Texte unmaskiert.
 *
 *  - Zuruecklesen: jede Einstellung der Datei muss so in mg.json stehen
 *    (wie bis 1.1.42; 'vin' fuehrt mg_config_save() aus vins mit).
 *  - Die Abo-Datei des MQTT-Gateways folgt dem zurueckgespielten Praefix
 *    (mg_abo_datei(), wie beim Speichern im Reiter MQTT).
 *  - Der Minutentakt (bin/cron.php) liest die Einstellungen bei jedem Lauf
 *    neu; es gibt keinen Dienst, der neu zu starten waere.
 *  - Der Gateway-Container wird NICHT angefasst (Regeln/04: nichts umbauen
 *    ohne Entscheidung): traegt die Sicherung einen anderen iSMART- oder
 *    Broker-Zugang, ein anderes Praefix, andere Fahrzeuge oder eine andere
 *    Kapazitaet, sagt der Hinweis, dass er bis zum Neuanlegen mit dem
 *    bisherigen Stand laeuft.
 */
function mg_sicherung_nachziehen($neu, $jetzt)
{
    $hinweise = array();
    $fehler = array();
    $datei = mg_json_lesen(mg_paths()['config']);
    $soll = $neu;
    $soll['vin'] = isset($neu['vins'][0]) ? (string) $neu['vins'][0] : '';
    $anders = array();
    foreach ($soll as $k => $v) {
        if (!array_key_exists($k, $datei) || json_encode($datei[$k]) !== json_encode($v)) {
            $anders[] = $k;
        }
    }
    if ($anders) {
        $fehler[] = sprintf(mg_t('EINST.SICH_ABWEICHUNG'), count($anders), implode(', ', $anders));
        mg_log('Sicherung zurueckgespielt, aber nach dem Zuruecklesen abweichend: ' . implode(', ', $anders) . '.');
    }
    if (isset($neu['mqtt_praefix'])) {
        mg_abo_datei((string) $neu['mqtt_praefix'], true);
    }
    $hinweise[] = mg_t('EINST.SICH_DIENST_TAKT');
    $gw = array();
    foreach (array('saic_user', 'saic_pass', 'prefix', 'vins', 'capacity', 'broker_host', 'broker_port',
                   'broker_user', 'broker_pass') as $k) {
        $a = (is_array($jetzt) && array_key_exists($k, $jetzt)) ? $jetzt[$k] : null;
        $n = array_key_exists($k, $neu) ? $neu[$k] : null;
        if (json_encode($a) !== json_encode($n)) {
            $gw[] = $k;
        }
    }
    if ($gw) {
        $hinweise[] = sprintf(mg_t('EINST.SICH_DIENST_GATEWAY'), implode(', ', $gw));
    }
    return array($hinweise, $fehler);
}

/* ==================================================================
 * Einmalmeldung fuer die Umleitung nach jedem POST (seit 1.1.18, Befund U1)
 *
 * Jeder POST-Zweig der Oberflaeche endet mit 303 auf index.php?form=...
 * (Regeln/04). Das Ergebnis reist in data/plugins/<ordner>/einmalmeldung.json,
 * 0600, wird NUR beim GET gelesen, dabei geloescht, und ist nach 120 s
 * verworfen. Bis 1.1.17 wiederholte F5 jede Aktion - auch einen Befehl ans
 * Fahrzeug. Bauart abf_flash_*() aus Abfahrts-Assistent 1.6.17.
 * ================================================================== */
/* ==================================================================
 * Eingaben nach einer Beanstandung (Verbesserungsbau 01.10.2026, X-2;
 * Regeln/04 "Nach einer Beanstandung stehen die eingetippten Werte wieder
 * im Formular")
 *
 * Nur nach einer Beanstandung, nur das eine Formular und nur seine Felder.
 * Kennwoerter reisen nie mit; ihr Feld wird nur markiert. Ein Wert, der kein
 * gueltiges UTF-8 ist oder laenger als 256 Byte, reist nicht mit - das Feld
 * zeigt dann den gespeicherten Stand. Die Tabelle der Fahrzeuge reist als
 * Liste (vin, fzname) mit ihren Zeilen; markiert wird je Zeile (vin.<n>).
 * ================================================================== */

/** Die Felder je Formular. */
function mg_eingabe_felder($form)
{
    $f = array(
        // 1.1.36: Tafel und HomePod dazu: ansage_regeln_formular() beanstandet sie, ohne Eintrag hier ging die Beanstandung samt Eingaben verloren.
        'settings' => array(
            'text' => array('ansage_tafel_namen', 'ansage_homepod_geraet', 'capacity', 'wartezeit', 'befehl_abstand', 'strom_abstand', 'befehle_stunde',
                            'heim_breite', 'heim_laenge', 'heim_radius', 'push_minutes', 'abfahrt_vorlauf',
                            'abfahrt_temp', 'abfahrt_fahrzeug', 'ladeempf_thema', 'ladeempf_grenze',
                            'ladeempf_hoch', 'ladeempf_runter', 'ladeempf_fahrzeug', 'plan_von', 'plan_bis',
                            'plan_modus', 'heizplan_von', 'vorklima_kalt_unter', 'vorklima_heiss_ueber'),
            'haken' => array('commands', 'gefahr_ein', 'wirkung_pruefen', 'ort_ein', 'notify_push', 'n_voll',
                             'n_stecker', 'n_offen', 'n_fenster', 'n_fehler', 'abfahrt_ein', 'ladeempf_ein',
                             'ladeempf_unter', 'plan_ein', 'ladungen_ein', 'haus_abfahrt_ein',
                             'vorklima_anwesend_ein', 'vorklima_wetter_ein', 'ankunft_ein', 'haus_strompreis_ein',
                             'ansage_tafel_ein', 'ansage_homepod_ein'),     // 1.1.36: Stamm 1.4.1 zeigt den Haken wie abgeschickt
            'liste' => array('ankunft_art', 'ankunft_quelle'), 'nie' => array()),   // 1.1.30 (T2-4): auch die Art
        'befehle' => array(
            'text' => array(), 'haken' => array('befehle_mqtt_ein', 'befehle_mqtt_steuern', 'endpunkt_ein'),
            'liste' => array(), 'nie' => array()),
        'mqtt' => array(
            'text' => array('broker_host', 'broker_port', 'broker_user', 'prefix', 'saic_user', 'mqtt_praefix'),
            'haken' => array('broker_eigen', 'broker_pass_loeschen', 'mqtt_ein', 'haus_fahrzeug_ein'),
            'liste' => array('vin', 'fzname'), 'nie' => array('broker_pass')),
        'gateway' => array(
            'text' => array('saic_user'), 'haken' => array('saic_pass_loeschen'),
            'liste' => array(), 'nie' => array('saic_pass')),
    );
    /* 1.1.31: die Felder der Sprachansagen (Stamm). Die Tabelle reist flach als name.N; die Sprechtoken nie. */
    if ($form === 'settings') {
        $f['settings']['text'] = array_merge($f['settings']['text'], array('ansage_ruhe_von', 'ansage_ruhe_bis', 'ansage_ruhe_bis_frei' /* 1.1.50, Stamm 1.5.0 */, 'ansage_sperre_min'),
            array_values(array_diff(ansage_x2_felder(), array('tts_alexa_token_loeschen', 'tts_google_token_loeschen'))), mg_ziele_x2_felder());
        $f['settings']['text'] = array_merge($f['settings']['text'], array('kabel_soc', 'kabel_uhr', 'kabel_abfahrt_min', 'vorklima_min_soc'));     // 1.1.51: ohne signal_praefix
        foreach (array('n_kabel', 'vorklima_nur_kabel') as $mg_hz) { $f['settings']['haken'][] = $mg_hz; }     // 1.1.51: ohne signal_kabel
        $f['settings']['haken'][] = 'ansage_ruhe_ein';
        $f['settings']['haken'][] = 'tts_alexa_token_loeschen';
        $f['settings']['haken'][] = 'tts_google_token_loeschen';
        foreach (array_keys(mg_ansage_haken_vorgabe()) as $a) { $f['settings']['haken'][] = 'ansage_anlass_' . $a; }
        $f['settings']['nie'][] = 'tts_alexa_token';
        $f['settings']['nie'][] = 'tts_google_token';
    }
    return isset($f[$form]) ? $f[$form] : null;
}

function mg_eingabe_taugt($w)
{
    return is_string($w) && strlen($w) <= 256 && preg_match('//u', $w) === 1;
}

/** Die eingetippten Werte eines Formulars aus $_POST, fuer die Einmalmeldung (null = keine). */
function mg_eingaben_sammeln($form, array $beanstandet)
{
    $f = mg_eingabe_felder($form);
    if ($f === null || !$beanstandet) {
        return null;
    }
    $werte = array();
    foreach ($f['text'] as $k) {
        if (isset($_POST[$k]) && mg_eingabe_taugt($_POST[$k])) {
            $werte[$k] = $_POST[$k];
        }
    }
    foreach ($f['haken'] as $k) {
        $werte[$k] = isset($_POST[$k]) ? '1' : '';
    }
    foreach ($f['liste'] as $k) {
        $l = array();
        if (isset($_POST[$k]) && is_array($_POST[$k])) {
            foreach (array_values($_POST[$k]) as $w) {
                if (count($l) >= 50) {
                    break;
                }
                $l[] = mg_eingabe_taugt($w) ? $w : '';
            }
        }
        $werte[$k] = $l;
    }
    if ($form === 'settings') {         // 1.1.31: die Tabelle der Ziele kommt als name[N] und reist flach als name.N
        foreach (mg_ziele_x2_felder() as $k) {
            list($nn, $ni) = explode('.', $k);
            if (isset($_POST[$nn][$ni]) && mg_eingabe_taugt($_POST[$nn][$ni])) { $werte[$k] = $_POST[$nn][$ni]; }
        }
    }
    foreach ($f['nie'] as $k) {
        // Nur markieren, nie mitnehmen - und nur, wenn etwas eingetippt war.
        if (isset($_POST[$k]) && is_string($_POST[$k]) && $_POST[$k] !== '') {
            $beanstandet[] = $k;
        }
    }
    return array('form' => $form, 'werte' => $werte,
                 'beanstandet' => array_values(array_unique(array_map('strval', $beanstandet))));
}

/** Die Eingaben aus der Einmalmeldung annehmen (nur bekannte Felder, nur Text) bzw. lesen. */
function mg_eingaben_setzen($roh = null)
{
    static $ein = array('form' => '', 'werte' => array(), 'beanstandet' => array());
    if ($roh === null) {
        return $ein;
    }
    if (!is_array($roh) || !isset($roh['form']) || !is_string($roh['form'])) {
        return $ein;
    }
    $f = mg_eingabe_felder($roh['form']);
    if ($f === null) {
        return $ein;
    }
    $w = (isset($roh['werte']) && is_array($roh['werte'])) ? $roh['werte'] : array();
    $werte = array();
    foreach (array_merge($f['text'], $f['haken']) as $k) {
        if (isset($w[$k]) && is_string($w[$k])) {
            $werte[$k] = $w[$k];
        }
    }
    foreach ($f['liste'] as $k) {
        if (isset($w[$k]) && is_array($w[$k])) {
            $l = array();
            foreach (array_values($w[$k]) as $x) {
                $l[] = is_string($x) ? $x : '';
            }
            $werte[$k] = array_slice($l, 0, 50);
        }
    }
    $erlaubt = array_merge($f['text'], $f['haken'], $f['liste'], $f['nie']);
    $roh_b = (isset($roh['beanstandet']) && is_array($roh['beanstandet'])) ? $roh['beanstandet'] : array();
    $bean = array();
    foreach ($roh_b as $b) {
        if (is_string($b) && (in_array($b, $erlaubt, true)
                || ($f['liste'] && preg_match('/^(vin|fzname|ankunft_quelle)\.[0-9]{1,2}\z/', $b)))) {
            $bean[] = $b;
        }
    }
    if ($bean) {
        $ein = array('form' => $roh['form'], 'werte' => $werte, 'beanstandet' => $bean);
    }
    return $ein;
}

/** Wert eines Textfelds: die Eingabe nach einer Beanstandung, sonst der gespeicherte. */
function mg_eingabe($form, $feld, $gespeichert)
{
    $e = mg_eingaben_setzen();
    if ($e['form'] === $form && isset($e['werte'][$feld]) && is_string($e['werte'][$feld])) {
        return $e['werte'][$feld];
    }
    return $gespeichert;
}

/** Haken: nach einer Beanstandung der abgeschickte Stand, sonst der gespeicherte. */
function mg_eingabe_an($form, $feld, $gespeichert)
{
    $e = mg_eingaben_setzen();
    if ($e['form'] === $form && isset($e['werte'][$feld]) && is_string($e['werte'][$feld])) {
        return $e['werte'][$feld] === '1';
    }
    return (bool) $gespeichert;
}

/** Liste (Fahrzeugtabelle): nach einer Beanstandung die eingetippten Zeilen, sonst null. */
function mg_eingabe_liste($form, $feld)
{
    $e = mg_eingaben_setzen();
    if ($e['form'] === $form && isset($e['werte'][$feld]) && is_array($e['werte'][$feld])) {
        return $e['werte'][$feld];
    }
    return null;
}

/** Das beanstandete Feld DIESES Formulars wird rot umrandet (Klasse sm-beanstandet);
 *  saic_user steht in zwei Formularen (MQTT, Gateway). */
function mg_markierung($form, $feld)
{
    $e = mg_eingaben_setzen();
    return ($e['form'] === $form && in_array($feld, $e['beanstandet'], true))
        ? ' class="sm-beanstandet" aria-invalid="true"' : '';
}

function mg_flash_datei()
{
    return mg_paths()['datadir'] . '/einmalmeldung.json';
}

function mg_flash_schreiben(array $inhalt)
{
    $p = mg_paths();
    if (!is_dir($p['datadir'])) { @mkdir($p['datadir'], 0775, true); }
    $inhalt['zeit'] = time();
    $js = json_encode($inhalt, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $js !== false && mg_write_atomic(mg_flash_datei(), $js, 0600);
}

function mg_flash_lesen()
{
    $f = mg_flash_datei();
    if (!is_file($f)) {
        return array();
    }
    $d = json_decode((string) @file_get_contents($f), true);
    @unlink($f);
    if (!is_array($d) || !isset($d['zeit']) || time() - (int) $d['zeit'] > 120) {
        return array();
    }
    return $d;
}

/* Der Escape-Helfer gehoert in die Bibliothek, nicht in
 * index.php: sonst steht er dem Endpunkt und jedem weiteren
 * Aufrufer nicht zur Verfuegung (Hausform, REGELN_2). */
function mg_e($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

/* ==================================================================
 * Gruppe 39 (1.1.28) - Bauvorschrift GRUPPE39_BAUVORSCHRIFT.md und
 * Musterprojekt/ENTSCHEIDUNGEN_GRUPPE39_MGISMART.md (E-E1 bis E-E6).
 *
 * Grundsatz: jede neue Entscheidung steht in einer REINEN Funktion (ohne
 * Schale, ohne Dateizugriff) - sie laesst sich unter PHP 7.4, 8.4 und 8.5
 * pruefen. Die Huellen darum lesen, schreiben und rufen Programme.
 * ================================================================== */

/* ---------------- V1: Alter des Fahrzeugstands ---------------- */

/** Minuten seit refresh/lastVehicleState (sonst lastActivity), -1 unbekannt. Eine Stelle fuer mg_state() und mg_send(). */
function mg_fzalter($nr = 1)
{
    $letzte = mg_txt(array('refresh/lastVehicleState', 'refresh/lastActivity'), '', $nr);
    $ts = $letzte !== '' ? strtotime($letzte) : false;
    return $ts ? max(0, (float) round((time() - $ts) / 60)) : -1;
}

/** Darf "Zielzustand liegt schon an" gelten? Genau bei 0 <= FZALTER <= MG_SCHON_SO_FRISCH. Rein. */
function mg_schon_so_erlaubt($fzalter)
{
    if (!is_int($fzalter) && !is_float($fzalter) && !(is_string($fzalter) && is_numeric($fzalter))) {
        return false;
    }
    $f = (float) $fzalter;
    return $f >= 0 && $f <= MG_SCHON_SO_FRISCH;
}

/* ---------------- E-E5/F7: Ergebnis eines Befehls ---------------- */

/** Das Ergebnisthema zu einem Befehlsthema: ohne "/set", dazu "/result" (vehicle_command.py:207-211). Rein. */
function mg_ergebnis_thema($topic)
{
    $t = (string) $topic;
    if (substr($t, -4) === '/set') {
        $t = substr($t, 0, -4);
    }
    return rtrim($t, '/') . '/result';
}

/** "Success" -> array(1, ''), "Failed: <detail>" -> array(0, detail), nichts -> array(-1, ''). Rein. */
function mg_ergebnis_deuten($text)
{
    $t = trim((string) $text);
    if ($t === '') {
        return array(-1, '');
    }
    if (strcasecmp($t, 'Success') === 0) {
        return array(1, '');
    }
    if (stripos($t, 'Failed') === 0) {
        $d = trim(substr($t, 6), " :\t");
        return array(0, $d !== '' ? $d : $t);
    }
    return array(0, mg_kuerzen($t, 120));
}

/** Die Umgebung fuer Kindprozesse mit Broker-Zugang: Optionsdatei (XDG), nie ein Kennwort als Argument. */
function mg_proc_umgebung()
{
    $u = array('XDG_CONFIG_HOME' => mg_broker_optionsdatei(), 'LANG' => 'C',
               'PATH' => ((string) getenv('PATH') !== '') ? (string) getenv('PATH') : '/usr/local/bin:/usr/bin:/bin');
    if ((string) getenv('HOME') !== '') {
        $u['HOME'] = (string) getenv('HOME');
    }
    return $u;
}

/** Vor dem Senden auf das Ergebnisthema horchen (mosquitto_sub -C 1 -W n). Rueckgabe Griff oder null. */
function mg_ergebnis_horchen($thema, $sekunden)
{
    if (!function_exists('proc_open') || !mg_has_mosquitto()) {
        return null;
    }
    $z = mg_broker_zugang();
    $kmd = array('mosquitto_sub', '-h', (string) $z['host'], '-p', (string) (int) $z['port'],
                 '-C', '1', '-W', (string) max(1, (int) $sekunden), '-t', (string) $thema);
    $rohr = array();
    $pr = @proc_open($kmd, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'),
                                 2 => array('file', '/dev/null', 'w')), $rohr, null, mg_proc_umgebung());
    if (!is_resource($pr)) {
        return null;
    }
    stream_set_blocking($rohr[1], false);
    /* Das Abo muss stehen, bevor gesendet wird; mosquitto_sub meldet das nicht
     * nach aussen. 0,3 s reichen am lokalen Broker (am Geraet nachzumessen). */
    usleep(300000);
    return array('p' => $pr, 'aus' => $rohr[1]);
}

/** Auf das Ergebnis warten (hoechstens $sekunden); Rueckgabe der Text oder ''. Beendet den Horcher. */
function mg_ergebnis_warten($h, $sekunden)
{
    if (!is_array($h)) {
        return '';
    }
    $text = '';
    $bis = microtime(true) + max(1, (float) $sekunden);
    while (microtime(true) < $bis) {
        $r = array($h['aus']);
        $w = null;
        $x = null;
        if (@stream_select($r, $w, $x, 0, 200000) > 0) {
            $teil = fread($h['aus'], 4096);
            if ($teil === false || ($teil === '' && feof($h['aus']))) {
                break;
            }
            $text .= $teil;
            if (strpos($text, "\n") !== false) {
                break;
            }
        }
        $s = proc_get_status($h['p']);
        if (!$s['running']) {
            $text .= (string) stream_get_contents($h['aus']);
            break;
        }
    }
    mg_ergebnis_ende($h);
    $z = preg_split('/\r?\n/', $text);
    return trim((string) $z[0]);
}

/**
 * Einen Kindprozess sicher beenden, bevor proc_close() auf ihn wartet: SIGTERM, hoechstens $frist Sekunden warten, dann SIGKILL. Bis 1.1.30 stand nach
 * SIGTERM sofort proc_close(). Am Geraet 01.11.2026 hing mosquitto_sub nach SIGTERM fest (futex_do_wait), php wartete 5 Stunden in proc_close, die Sperre
 * haus_lesen.lock hielt jeden neuen Leser auf, und haus/abfahrt galt als schweigend.
 */
function mg_proc_beenden($pr, $frist = 2.0)
{
    $s = @proc_get_status($pr);
    if (!is_array($s) || !$s['running']) { return; }
    @proc_terminate($pr, 15);
    $bis = microtime(true) + (float) $frist;
    while (microtime(true) < $bis) {
        usleep(50000);
        $s = @proc_get_status($pr);
        if (!is_array($s) || !$s['running']) { return; }
    }
    @proc_terminate($pr, 9);
}

function mg_ergebnis_ende($h)
{
    if (!is_array($h)) {
        return;
    }
    mg_proc_beenden($h['p']);
    @fclose($h['aus']);
    @proc_close($h['p']);
}

/* ---------------- 2.2: eine Funktion fuer alle Befehlswege ---------------- */

/**
 * Einen Befehl annehmen - DIESELBE Funktion fuer HTTP (mg.php ?cmd=), MQTT
 * (Befehlsbruecke), Oberflaeche (Reiter Test) und Automatik. Nur die Quelle
 * mqtt wartet nicht (mg_send($warten = false)). Rueckgabe wie mg_send().
 */
function mg_befehl_annehmen($name, $wert, $nr, $quelle)
{
    $quelle = in_array($quelle, array('http', 'mqtt', 'oberflaeche', 'automatik'), true) ? $quelle : 'http';
    $erg = mg_send((string) $name, $wert, max(1, (int) $nr), $quelle !== 'mqtt');
    if ($quelle === 'mqtt') {
        mg_log_if_changed('bruecke_letzter', 'Befehl ueber MQTT: ' . $name . ' (Fahrzeug ' . (int) $nr . ') -> '
            . $erg[2]);
    }
    return $erg;
}

/** Quittung fuer die Bruecke: ok > 0 (OK, ABGESETZT, UNVERAENDERT, SCHON_SO) = angenommen, sonst der Code. Rein. */
function mg_befehl_quittung($erg)
{
    if (!is_array($erg) || !isset($erg[0])) {
        return array(false, 'UNBEKANNT');
    }
    if ((int) $erg[0] > 0) {
        return array(true, '');
    }
    return array(false, isset($erg[2]) ? (string) $erg[2] : 'FEHLER');
}

/* ---------------- E-E4: Aussentemperatur aus Loxone ---------------- */

function mg_aussentemp_datei()
{
    return mg_paths()['tmp'] . '/aussentemp.json';
}

/** Den Wert aus mg/befehl/aussentemp merken (nur die Bruecke). */
function mg_aussentemp_merken($wert)
{
    if (!is_numeric($wert) || (float) $wert < -40 || (float) $wert > 60) {
        return array(0, mg_t('MELDUNG.WERT_AUSSER_BEREICH'), 'WERT_AUSSER_BEREICH');
    }
    $p = mg_paths();
    if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
    $ok = mg_write_json(mg_aussentemp_datei(), array('wert' => round((float) $wert, 1), 't' => time()));
    return $ok ? array(1, 'gemerkt', 'OK') : array(0, mg_t('FEHLER.SPEICHERN'), 'SPEICHERN');
}

/** Die Aussentemperatur aus Loxone: array(wert, alter_s) oder array(null, -1). */
function mg_aussentemp_lesen($jetzt = null)
{
    $d = mg_json_lesen(mg_aussentemp_datei());
    if (!isset($d['wert'], $d['t']) || !is_numeric($d['wert'])) {
        return array(null, -1);
    }
    $a = ($jetzt === null ? time() : (int) $jetzt) - (int) $d['t'];
    return $a < 0 ? array(null, -1) : array((float) $d['wert'], $a);
}

/* ---------------- 3.2: Vorklimatisierung nur bei Kaelte oder Hitze ---------------- */

/**
 * klimatisieren | mild | ohne_aussage (Rein). Haken aus -> klimatisieren. Der
 * Aussenwert gilt nur bei 0 <= Alter <= MG_VORKLIMA_FRISCH Minuten; -99 oder
 * ein alter Stand -> ohne_aussage, dann wird klimatisiert wie bisher (nie "nicht
 * klimatisiert" ohne Aussage). kalt_unter <= aussen <= heiss_ueber -> mild.
 */
function mg_vorklima_wetter($cfg, $aussen, $fzalter)
{
    if (!is_array($cfg) || empty($cfg['vorklima_wetter_ein'])) {
        return 'klimatisieren';
    }
    if (!is_numeric($aussen) || (float) $aussen <= -99 || !is_numeric($fzalter)
        || (float) $fzalter < 0 || (float) $fzalter > MG_VORKLIMA_FRISCH) {
        return 'ohne_aussage';
    }
    $kalt = isset($cfg['vorklima_kalt_unter']) ? (float) $cfg['vorklima_kalt_unter'] : 5.0;
    $heiss = isset($cfg['vorklima_heiss_ueber']) ? (float) $cfg['vorklima_heiss_ueber'] : 25.0;
    $a = (float) $aussen;
    return ($a >= $kalt && $a <= $heiss) ? 'mild' : 'klimatisieren';
}

/** Welche Aussentemperatur gilt? E-E4: Loxone (<= 30 min), sonst Fahrzeugwert mit FZALTER. array(wert, alter_min, quelle). */
function mg_vorklima_aussen($nr, $jetzt = null)
{
    list($w, $a) = mg_aussentemp_lesen($jetzt);
    if ($w !== null && $a <= MG_AUSSEN_LOXONE_FRISCH) {
        return array($w, 0, 'loxone');
    }
    $st = mg_state($nr);
    return array($st['AUSSEN'], $st['FZALTER'], 'fahrzeug');
}

/* ---------------- V2: Vorklimatisierung mit Wiederholung ---------------- */

/** Kennung einer Abfahrt: Abfahrtszeit auf 5 min gerundet. Rein. */
function mg_vorklima_kennung($jetzt, $in_min)
{
    return (int) (round(((int) $jetzt + (int) $in_min * 60) / 300) * 300);
}

/**
 * Ein Schritt der Vorklimatisierung (Rein; Uhr als Argument). $m ist der
 * Merker des Fahrzeugs {kennung, versuche, letzter, erfolg, aufgefrischt,
 * aufgegeben, mild}. Rueckgabe array(aktion, neuer_merker) mit aktion
 *   nichts | senden | auffrischen_und_senden | aufgeben | erledigt.
 * - Ausloesen nur bei 1 <= in_min <= vorlauf (0 = ueberfaellig und -1 nie).
 * - Eine Kennung, die hoechstens 5 min von der gemerkten abweicht, ist dieselbe
 *   Abfahrt; sonst beginnt ein neuer Merker.
 * - Hoechstens MG_VORKLIMA_VERSUCHE Versuche je Kennung, Abstand mindestens
 *   MG_VORKLIMA_ABSTAND s: 1. Senden, 2. Auffrischen (das Gateway fragt das Auto
 *   ab; gesendet wird in diesem Lauf nicht), 3. Senden; danach aufgeben.
 * - $letztes_ok === true -> erledigt. Seit 1.1.30 heisst das: der frische Fahrzeugstand zeigt das Klima an
 *   (mg_automatik(); bis 1.1.29 stand hier "ok > 0", gerufen wurde aber immer mit null).
 */
/** 1.1.36 (MG-1, MG-2): der Merker dieser Abfahrt. Eine andere Kennung heisst: ganz von vorn (Rein). */
function mg_vorklima_merker_neu(array $m, $k)
{
    if (!isset($m['kennung']) || abs((int) $k - (int) $m['kennung']) > 300) {
        return array('kennung' => (int) $k, 'versuche' => 0, 'letzter' => 0, 'erfolg' => 0,
                     'aufgefrischt' => 0, 'aufgegeben' => 0, 'mild' => 0);
    }
    return $m;
}

function mg_vorklima_schritt(array $m, $in_min, $jetzt, $vorlauf, $letztes_ok)
{
    $jetzt = (int) $jetzt;
    if ($letztes_ok === true && isset($m['kennung'])) {
        $m['erfolg'] = 1;
    }
    if (!is_numeric($in_min)) {
        return array('nichts', $m);
    }
    $in = (int) $in_min;
    if ($in < 1 || $in > max(1, (int) $vorlauf)) {
        return array('nichts', $m);
    }
    $m = mg_vorklima_merker_neu($m, mg_vorklima_kennung($jetzt, $in));
    $m += array('versuche' => 0, 'letzter' => 0, 'erfolg' => 0, 'aufgefrischt' => 0, 'aufgegeben' => 0, 'mild' => 0);
    if (!empty($m['erfolg']) || !empty($m['mild'])) {
        return array('erledigt', $m);
    }
    if (!empty($m['aufgegeben'])) {
        return array('nichts', $m);
    }
    if ((int) $m['versuche'] >= MG_VORKLIMA_VERSUCHE) {
        $m['aufgegeben'] = 1;
        return array('aufgeben', $m);
    }
    if ((int) $m['versuche'] >= 1) {
        if ($jetzt < (int) $m['letzter']) {   // Uhr zurueck: neu zaehlen, nicht senden
            $m['letzter'] = $jetzt;
            return array('nichts', $m);
        }
        if ($jetzt - (int) $m['letzter'] < MG_VORKLIMA_ABSTAND) {
            return array('nichts', $m);
        }
    }
    $m['versuche'] = (int) $m['versuche'] + 1;
    $m['letzter'] = $jetzt;
    if ((int) $m['versuche'] === 2 && empty($m['aufgefrischt'])) {
        $m['aufgefrischt'] = 1;
        return array('auffrischen_und_senden', $m);
    }
    return array('senden', $m);
}

/** VORKLIMA aus einem Merker (Rein): 0 nichts/aus, 1 gesendet, 2 mild, 3 Wiederholung, 4 Anwesenheit, 5 Akku unter der Grenze, 6 Kabel fehlt, -1 gescheitert. */
function mg_vorklima_wert($m, $jetzt)
{
    if (!is_array($m) || !isset($m['kennung'])) {
        return 0;
    }
    if ((int) $m['kennung'] + 1800 < (int) $jetzt) {
        return 0;   // die Abfahrt liegt eine halbe Stunde zurueck
    }
    if (!empty($m['aufgegeben'])) { return -1; }
    if (!empty($m['erfolg'])) { return 1; }
    if (!empty($m['mild'])) { return 2; }
    if (!empty($m['warten_anwesend'])) { return 4; }
    if (!empty($m['warten_akku'])) { return 5; }
    if (!empty($m['warten_kabel'])) { return 6; }
    if (!empty($m['versuche'])) { return 3; }
    return 0;
}

/** Das Feld VORKLIMA eines Fahrzeugs (aus dem Merker der Automatik). */
function mg_vorklima_feld($nr)
{
    $cfg = mg_config();
    if (empty($cfg['abfahrt_ein']) || (int) $cfg['abfahrt_fahrzeug'] !== (int) $nr) {
        return 0;
    }
    $merk = mg_json_lesen(mg_paths()['tmp'] . '/automatik.json');
    $m = isset($merk['vorklima'][(string) (int) $nr]) ? $merk['vorklima'][(string) (int) $nr] : null;
    return mg_vorklima_wert($m, time());
}

/* ---------------- 2.4: Haus-Themen (Nr. 15), abgekoppelter Leser ---------------- */

function mg_haus_quellen_datei()
{
    return mg_paths()['tmp'] . '/haus_quellen.json';
}

/** Der zuletzt gelesene Stand - bei jedem Aufruf frisch aus der Datei. */
function mg_haus_quellen()
{
    $d = mg_json_lesen(mg_haus_quellen_datei());
    return is_array($d) ? $d : array();
}

/** 'tag:<name>' -> haus/tag/<name>/da, 'person:<name>' -> haus/anwesenheit/<name>, sonst ''. Rein. */
function mg_ankunft_thema($quelle)
{
    if (!is_string($quelle) || !preg_match('/^(tag|person):([A-Za-z0-9_\-]{1,40})\z/', $quelle, $t)) {
        return '';
    }
    if ($t[1] === 'person' && in_array($t[2], array('jemand', 'zaehler'), true)) {
        return '';
    }
    return $t[1] === 'tag' ? 'haus/tag/' . $t[2] . '/da' : 'haus/anwesenheit/' . $t[2];
}

/** Welche Themen liest der Leser je Quelle? Nur die eingeschalteten. Rein (bis auf die Konfiguration als Argument). */
function mg_haus_lesethemen(array $cfg)
{
    $aus = array();
    if (!empty($cfg['haus_abfahrt_ein'])) {
        $aus['abfahrt'] = array('haus/abfahrt/in_min', 'haus/abfahrt/zaehler');
    }
    if (!empty($cfg['vorklima_anwesend_ein']) || !empty($cfg['ankunft_ein'])) {
        $l = array('haus/anwesenheit/jemand', 'haus/anwesenheit/zaehler');
        if (!empty($cfg['ankunft_ein']) && isset($cfg['ankunft_quellen']) && is_array($cfg['ankunft_quellen'])) {
            foreach ($cfg['ankunft_quellen'] as $q) {
                $t = mg_ankunft_thema($q);
                if ($t !== '' && !in_array($t, $l, true)) { $l[] = $t; }
            }
        }
        $aus['anwesenheit'] = $l;
    }
    if (!empty($cfg['haus_strompreis_ein'])) {
        $aus['strompreis'] = array('haus/strompreis/aktuell', 'haus/strompreis/vorschau', 'haus/strompreis/ab',
                                   'haus/strompreis/raster', 'haus/strompreis/anbieter', 'haus/strompreis/zaehler');
    }
    return $aus;
}

/**
 * Das Ergebnis einer Lesesitzung einarbeiten (Rein; Abschrift marstek_haus_merken(), Schluessel = volles Thema).
 * Je Quelle: werte, der zuletzt LIVE gesehene Zaehler und 'seit' = Zeitpunkt seiner letzten Aenderung. Ein live
 * gesehener, aber unveraenderter Zaehler verlaengert nichts; ein nur retained gelesener zaehlt nicht.
 */
function mg_haus_merken(array $alt, array $erg, array $lesethemen, $jetzt)
{
    $neu = $alt;
    $erg += array('lage' => '', 'werte' => array(), 'live' => array());
    foreach ($lesethemen as $q => $themen) {
        $e = (isset($alt[$q]) && is_array($alt[$q])) ? $alt[$q] : array();
        $e += array('werte' => array(), 'zaehler' => null, 'seit' => 0, 'beginn' => (int) $jetzt);
        foreach ($themen as $t) {
            $da = array_key_exists($t, $erg['werte']);
            if (substr($t, -8) === '/zaehler') {
                if ($da && !empty($erg['live'][$t]) && (string) $erg['werte'][$t] !== (string) $e['zaehler']) {
                    $e['zaehler'] = (string) $erg['werte'][$t];
                    $e['seit'] = (int) $jetzt;
                }
            } elseif ($da) {
                $e['werte'][$t] = (string) $erg['werte'][$t];
            } elseif ($erg['lage'] === 'ok') {
                $e['werte'][$t] = '';
            }
        }
        $neu[$q] = $e;
    }
    return $neu;
}

/** Frisch: 0 < jetzt - seit <= MG_HAUS_FRIST und seit nicht in der Zukunft. Rein. */
function mg_haus_frisch(array $c, $q, $jetzt)
{
    $seit = isset($c[$q]['seit']) ? (int) $c[$q]['seit'] : 0;
    return $seit > 0 && $seit <= (int) $jetzt && (int) $jetzt - $seit <= MG_HAUS_FRIST;
}

/** Schweigt die Quelle laenger als 10 min? (Bremse wie Marstek E-E3). Rein. */
function mg_haus_lange_still(array $c, $q, $jetzt)
{
    $seit = isset($c[$q]['seit']) ? (int) $c[$q]['seit'] : 0;
    $beginn = isset($c[$q]['beginn']) ? (int) $c[$q]['beginn'] : (int) $jetzt;
    $ab = ($seit > 0 && $seit <= (int) $jetzt) ? $seit : $beginn;
    return (int) $jetzt - $ab > 600;
}

/** Auf welche Zaehler wartet der Leser? Jeden, ausser eine seit 10 min schweigende Quelle (nur in Minute % 10 = 0). Rein. */
function mg_haus_wartethemen(array $themen, array $c, $jetzt)
{
    $warten = array();
    $zehnter = ((int) floor((int) $jetzt / 60)) % 10 === 0;
    foreach (array_keys($themen) as $q) {
        if (isset($c[$q]) && mg_haus_lange_still($c, $q, $jetzt) && !$zehnter) {
            continue;
        }
        $warten[] = 'haus/' . $q . '/zaehler';
    }
    return $warten;
}

/** Zeilen von "mosquitto_sub -F '%r %t %x'" deuten (Rein): array(werte, live) fuer die gesuchten Themen. */
function mg_haus_zeilen_deuten(array $zeilen, array $soll)
{
    $werte = array();
    $live = array();
    foreach ($zeilen as $z) {
        if (!preg_match('/^([01]) (\S+) ([0-9a-fA-F]*)\z/', rtrim((string) $z, "\r\n"), $m)) {
            continue;
        }
        if (!in_array($m[2], $soll, true) || strlen($m[3]) % 2 !== 0) {
            continue;
        }
        $werte[$m[2]] = (string) hex2bin($m[3]);
        if ($m[1] === '0') {
            $live[$m[2]] = true;
        }
    }
    return array($werte, $live);
}

/**
 * Eine Lesesitzung am Broker: mosquitto_sub mit der Optionsdatei des Plugins
 * (XDG_CONFIG_HOME, kein Kennwort als Argument), Ausgabe '%r %t %x' (Retain-Bit,
 * Thema, Nutzlast hex). Gelesen wird, bis jedes Thema aus $warten einmal LIVE
 * (Retain-Bit 0) kam oder $fenster Sekunden um sind; ohne $warten 1,5 s (nur die
 * retained Werte). Rueckgabe array('lage' => ok|kein_broker|abgelehnt, 'werte',
 * 'live'). Der Leser liest nur - er sendet nichts.
 */
function mg_haus_sitzung(array $lesen, array $warten, $fenster)
{
    $aus = array('lage' => 'kein_broker', 'werte' => array(), 'live' => array());
    if (!$lesen || !function_exists('proc_open') || !mg_has_mosquitto()) {
        return $aus;
    }
    $z = mg_broker_zugang();
    $kmd = array('mosquitto_sub', '-h', (string) $z['host'], '-p', (string) (int) $z['port'], '-F', '%r %t %x');
    foreach ($lesen as $t) {
        $kmd[] = '-t';
        $kmd[] = (string) $t;
    }
    $rohr = array();
    $pr = @proc_open($kmd, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'),
                                 2 => array('pipe', 'w')), $rohr, null, mg_proc_umgebung());
    if (!is_resource($pr)) {
        return $aus;
    }
    stream_set_blocking($rohr[1], false);
    stream_set_blocking($rohr[2], false);
    $puffer = '';
    $zeilen = array();
    $bis = microtime(true) + ($warten ? max(1.0, min(66.0, (float) $fenster)) : 1.5);
    $rc = null;
    while (microtime(true) < $bis) {
        $r = array($rohr[1]);
        $w = null;
        $x = null;
        if (@stream_select($r, $w, $x, 0, 200000) > 0) {
            $teil = fread($rohr[1], 65536);
            if ($teil !== false && $teil !== '') {
                $puffer .= $teil;
                while (($p = strpos($puffer, "\n")) !== false) {
                    $zeilen[] = substr($puffer, 0, $p);
                    $puffer = substr($puffer, $p + 1);
                }
            }
        }
        if ($warten) {
            list(, $live) = mg_haus_zeilen_deuten($zeilen, $lesen);
            $offen = false;
            foreach ($warten as $t) {
                if (empty($live[$t])) { $offen = true; break; }
            }
            if (!$offen) { break; }
        }
        $s = proc_get_status($pr);
        if (!$s['running']) {
            $rc = (int) $s['exitcode'];
            $puffer .= (string) stream_get_contents($rohr[1]);
            break;
        }
    }
    if ($puffer !== '') {
        foreach (explode("\n", $puffer) as $zz) {
            if ($zz !== '') { $zeilen[] = $zz; }
        }
    }
    $s = proc_get_status($pr);
    if ($s['running']) {
        mg_proc_beenden($pr);
    }
    @fclose($rohr[1]);
    @fclose($rohr[2]);
    $ende = mg_proc_abwarten($pr, 0.5);     // 1.1.32: mit Frist; der Wert wird nicht benutzt, $rc kommt aus $s (proc_close() gaebe hier unter 7.4 -1)
    if ($rc === null && !$s['running']) {
        $rc = (int) $s['exitcode'];
    }
    list($aus['werte'], $aus['live']) = mg_haus_zeilen_deuten($zeilen, $lesen);
    // Endete mosquitto_sub von selbst mit einem Fehler, war keine Sitzung zustande gekommen.
    if ($rc !== null && $rc !== 0 && $rc !== 27 && !$aus['werte']) {
        $aus['lage'] = in_array($rc, array(4, 5), true) ? 'abgelehnt' : 'kein_broker';
    } else {
        $aus['lage'] = 'ok';
    }
    unset($ende);
    return $aus;
}

/**
 * Ankunftsflanke im Leser (Rein): $alt = {wert, frisch, nr}. Der erste Stand
 * nach einem Start ist nie eine Flanke; eine Flanke 0 -> 1 zaehlt nur, wenn der
 * vorige UND der jetzige Stand frisch sind. Rueckgabe der neue Stand; nr steigt
 * je Flanke um eins (laufende Nummer, der Minutenlauf fuehrt sie einmal aus).
 */
function mg_ankunft_flanke($alt, $wert, $frisch)
{
    $wert = (string) $wert;
    if (!is_array($alt) || !array_key_exists('wert', $alt)) {
        return array('wert' => $wert, 'frisch' => (bool) $frisch, 'nr' => 0);
    }
    $nr = isset($alt['nr']) ? (int) $alt['nr'] : 0;
    if (!empty($alt['frisch']) && $frisch && (string) $alt['wert'] === '0' && $wert === '1') {
        $nr++;
    }
    return array('wert' => $wert, 'frisch' => (bool) $frisch, 'nr' => $nr);
}

/**
 * Was tut der Minutenlauf mit einer Flanke? (Rein) Rueckgabe array(aktion,
 * neue_ausgefuehrt_nr) mit aktion nichts | abfragen | gedrosselt | frisch. Jede
 * Flanke genau einmal; hoechstens eine Abfrage je MG_ANKUNFT_ABSTAND; nur bei
 * einem Fahrzeugstand aelter als MG_ANKUNFT_FZALTER Minuten (unbekannt = alt).
 */
function mg_ankunft_entscheiden($flanke_nr, $ausgefuehrt, $letzte_abfrage, $jetzt, $fzalter)
{
    if ((int) $flanke_nr <= (int) $ausgefuehrt) {
        return array('nichts', (int) $ausgefuehrt);
    }
    $neu = (int) $flanke_nr;
    if ((int) $letzte_abfrage > 0 && (int) $jetzt >= (int) $letzte_abfrage
        && (int) $jetzt - (int) $letzte_abfrage < MG_ANKUNFT_ABSTAND) {
        return array('gedrosselt', $neu);
    }
    if (is_numeric($fzalter) && (float) $fzalter >= 0 && (float) $fzalter <= MG_ANKUNFT_FZALTER) {
        return array('frisch', $neu);
    }
    return array('abfragen', $neu);
}

/** Den Lesestand der Ankunftsquellen einarbeiten (Flanken je Fahrzeug). Rein bis auf die Konfiguration. */
function mg_ankunft_merken(array $c, array $cfg, $jetzt)
{
    if (empty($cfg['ankunft_ein']) || !isset($cfg['ankunft_quellen']) || !is_array($cfg['ankunft_quellen'])) {
        unset($c['ankunft']);
        return $c;
    }
    $frisch = mg_haus_frisch($c, 'anwesenheit', $jetzt);
    $ank = (isset($c['ankunft']) && is_array($c['ankunft'])) ? $c['ankunft'] : array();
    $neu = array();
    foreach ($cfg['ankunft_quellen'] as $i => $q) {
        $t = mg_ankunft_thema($q);
        if ($t === '') { continue; }
        $nr = (string) ((int) $i + 1);
        $w = isset($c['anwesenheit']['werte'][$t]) ? $c['anwesenheit']['werte'][$t] : '';
        $alt = (isset($ank[$nr]) && is_array($ank[$nr]) && isset($ank[$nr]['thema']) && $ank[$nr]['thema'] === $t)
            ? $ank[$nr] : null;
        $neu[$nr] = mg_ankunft_flanke($alt, $w, $frisch) + array('thema' => $t);
    }
    $c['ankunft'] = $neu;
    return $c;
}

/**
 * Der Leser: liest die eingeschalteten Haus-Themen (bis $fenster s), arbeitet
 * sie und die Ankunftsflanken ein und legt <tmp>/haus_quellen.json ab (0600).
 * Er sendet nichts, schreibt nichts unter haus/ und loest keinen Befehl aus.
 * Alle Haken aus: Ablage weg. Rueckgabe das Sitzungsergebnis oder null.
 */
function mg_haus_abnehmer(array $cfg, $jetzt = null, $fenster = MG_HAUS_LESEFENSTER)
{
    $themen = mg_haus_lesethemen($cfg);
    $datei = mg_haus_quellen_datei();
    if (!$themen) {
        if (is_file($datei)) { @unlink($datei); }
        return null;
    }
    if ($jetzt === null) { $jetzt = time(); }
    $c = mg_haus_quellen();
    $lesen = array();
    foreach ($themen as $liste) {
        foreach ($liste as $t) { $lesen[] = $t; }
    }
    $warten = mg_haus_wartethemen($themen, $c, $jetzt);
    $erg = mg_haus_sitzung($lesen, $warten, $fenster);
    $c = mg_haus_merken($c, $erg, $themen, time());
    foreach (array('abfahrt', 'anwesenheit', 'strompreis') as $q) {
        if (!isset($themen[$q])) { unset($c[$q]); }
    }
    $c = mg_ankunft_merken($c, $cfg, time());
    $c['sitzung'] = array('zeit' => time(), 'lage' => $erg['lage'], 'gewartet' => count($warten));
    mg_log_if_changed('haus_abnehmer', $erg['lage'] === 'ok' ? 'Haus-Themen lesen: Sitzung am Broker in Ordnung.'
        : 'Haus-Themen lesen: Sitzung am Broker gescheitert (' . $erg['lage'] . ') - bis zur naechsten gilt das bisherige Verhalten.');
    $p = mg_paths();
    if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
    mg_write_json($datei, $c, 0600);
    return $erg;
}

function mg_haus_leser_sperre()
{
    return mg_paths()['tmp'] . '/haus_lesen.lock';
}

/**
 * Den abgekoppelten Leser starten (bin/cron.php --haus-lesen) - hoechstens
 * einen, der Minutenlauf wartet nie. Die Schale schliesst vor dem exec jede
 * Deskriptor-Nummer ueber 2 (sonst erbte der Leser cron.lock und hielte den
 * naechsten Takt an - Gedaechtnis "Sperre vererbt sich an Kinder").
 * Rueckgabe: aus | laeuft | gestartet | kein_start.
 */
function mg_haus_abnehmer_starten(array $cfg, $skript)
{
    if (!mg_haus_lesethemen($cfg)) {
        $d = mg_haus_quellen_datei();
        if (is_file($d)) { @unlink($d); }
        return 'aus';
    }
    $p = mg_paths();
    if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
    $fh = @fopen(mg_haus_leser_sperre(), 'ce');
    if ($fh === false) { return 'kein_start'; }
    if (!flock($fh, LOCK_EX | LOCK_NB)) {
        fclose($fh);
        return 'laeuft';
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY)) ? PHP_BINARY : 'php';
    $befehl = 'for f in /proc/$$/fd/*; do n=${f##*/}; [ "$n" -gt 2 ] 2>/dev/null && eval "exec $n>&-"; done; '
            . 'exec ' . escapeshellarg($php) . ' ' . escapeshellarg($skript) . ' --haus-lesen';
    $aus = array();
    $rc = 1;
    @exec('bash -c ' . escapeshellarg($befehl) . ' </dev/null >/dev/null 2>&1 &', $aus, $rc);
    return $rc === 0 ? 'gestartet' : 'kein_start';
}

/** Der Leser selbst (cron.php --haus-lesen): eigene Sperre (close-on-exec), sonst still beenden. */
function mg_haus_leser_lauf($fenster = MG_HAUS_LESEFENSTER)
{
    $p = mg_paths();
    if (!is_dir($p['tmp'])) { @mkdir($p['tmp'], 0775, true); }
    $fh = @fopen(mg_haus_leser_sperre(), 'ce');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) {
        return 'laeuft';
    }
    $erg = mg_haus_abnehmer(mg_config(), null, $fenster);
    flock($fh, LOCK_UN);
    fclose($fh);
    return $erg === null ? 'aus' : $erg['lage'];
}

/** Ein Wert einer Quelle aus der Ablage ('' wenn keiner). */
function mg_haus_wert(array $c, $q, $thema)
{
    return isset($c[$q]['werte'][$thema]) ? (string) $c[$q]['werte'][$thema] : '';
}

/**
 * Die Abfahrt fuer die Vorklimatisierung: array(lage ok|..., in_min, grund, quelle haus|termin).
 * Haus-Thema zuerst (frisch); schweigt es, gilt wie bisher termin.php (E-E3: Rueckfall, er bleibt
 * bis auf Weiteres). Ein frisches -1 oder '-' heisst: keine Abfahrt bekannt.
 */
function mg_abfahrt_quelle(array $cfg, $c = null, $jetzt = null)
{
    if ($jetzt === null) { $jetzt = time(); }
    if (!empty($cfg['haus_abfahrt_ein'])) {
        if ($c === null) { $c = mg_haus_quellen(); }
        if (mg_haus_frisch($c, 'abfahrt', $jetzt)) {
            $v = trim(mg_haus_wert($c, 'abfahrt', 'haus/abfahrt/in_min'));
            if (preg_match('/^-?[0-9]{1,6}\z/', $v) && (int) $v >= 0) {
                return array('ok', (int) $v, 'haus/abfahrt', 'haus');
            }
            return array('ok', -1, 'haus/abfahrt: keine Abfahrt bekannt', 'haus');
        }
        $grund_haus = 'haus/abfahrt schweigt';
    }
    $ab = mg_abfahrt_lesen();
    if ($ab['lage'] !== 'ok') {
        return array($ab['lage'], -1, (isset($grund_haus) ? $grund_haus . '; ' : '') . $ab['grund'], 'termin');
    }
    return array('ok', (int) $ab['ok'] === 1 ? (int) $ab['in'] : -1,
        (isset($grund_haus) ? $grund_haus . ' - ' : '') . 'termin.php', 'termin');
}

/* ---------------- 3.1: Ladekosten je Ladung ---------------- */

/**
 * Endpreis in ct/kWh zum Zeitpunkt $t (Rein): vorschau[floor((t - ab)/raster)]
 * (Form wie marstek_haus_preisliste(): Zahlen mit ';', Raster 900 oder 3600, ab im
 * Raster). Liegt t ausserhalb, gilt aktuell - aber nur bei frischer Quelle. Sonst null.
 */
function mg_preis_zum_zeitpunkt($vorschau, $ab, $raster, $aktuell, $frisch, $t)
{
    $v = is_string($vorschau) ? trim($vorschau) : '';
    if ($v !== '' && strlen($v) <= 4096 && preg_match('/^-?\d{1,4}(\.\d{1,3})?(;-?\d{1,4}(\.\d{1,3})?)*\z/', $v)
        && is_numeric($ab) && is_numeric($raster)) {
        $ab = (int) $ab;
        $r = (int) $raster;
        if (in_array($r, array(900, 3600), true) && $ab > 0 && $ab % $r === 0 && (int) $t >= $ab) {
            $l = explode(';', $v);
            $i = (int) floor(((int) $t - $ab) / $r);
            if ($i < count($l)) {
                return (float) $l[$i];
            }
        }
    }
    if ($frisch && is_numeric($aktuell)) {
        return (float) $aktuell;
    }
    return null;
}

/**
 * Kosten einer Ladung aus den Proben {t, w, preis} (Rein). Eine Probe steht fuer
 * die Zeit seit der vorigen (die erste fuer MG_LADUNG_TAKT s); ein Abstand ueber
 * MG_LADUNG_LUECKE s ist eine Luecke (keine Energie), Leistung null ebenso.
 * Gleiche t werden verworfen. Unter MG_LADUNG_ABDECKUNG Energie mit Preis oder
 * ohne Energie: Kosten und Preis -1 - nie geschaetzt.
 * Rueckgabe array(kwh_netz, kosten_eur, preis_ct, abdeckung, grund).
 */
function mg_ladung_kosten(array $proben)
{
    $p = array();
    foreach ($proben as $x) {
        if (is_array($x) && isset($x['t']) && is_numeric($x['t']) && !isset($p[(int) $x['t']])) {
            $p[(int) $x['t']] = $x;
        }
    }
    ksort($p);
    $kwh = 0.0;
    $mit_preis = 0.0;
    $cent = 0.0;
    $vorher = null;
    foreach ($p as $t => $x) {
        $dt = ($vorher === null) ? MG_LADUNG_TAKT : $t - $vorher;
        $vorher = $t;
        if ($dt <= 0 || $dt > MG_LADUNG_LUECKE) {
            continue;
        }
        if (!isset($x['w']) || !is_numeric($x['w']) || (float) $x['w'] <= 0) {
            continue;
        }
        $e = (float) $x['w'] * $dt / 3600000.0;
        $kwh += $e;
        if (isset($x['preis']) && is_numeric($x['preis'])) {
            $mit_preis += $e;
            $cent += (float) $x['preis'] * $e;
        }
    }
    if ($kwh <= 0) {
        return array(-1, -1, -1, 0, 'leistung_fehlt');
    }
    $abd = $mit_preis / $kwh;
    if ($abd < MG_LADUNG_ABDECKUNG) {
        return array(round($kwh, 3), -1, -1, round($abd, 3), 'preis_fehlt');
    }
    /* Der Preis gilt fuer die Energie mit Preis; die Kosten fuer die ganze
     * Energie entstehen daraus nicht - bei voller Abdeckung sind sie gleich,
     * darunter (90-99 %) stehen die Kosten der belegten Energie. */
    return array(round($kwh, 3), round($cent / 100, 2), round($cent / $mit_preis, 1), round($abd, 3), 'ok');
}

function mg_ladung_laufend_datei($nr)
{
    return mg_paths()['datadir'] . '/ladung_laufend' . (int) $nr . '.json';
}

/** Je Minutenlauf mit LAEDT = 1: die Mitschrift fortschreiben (Datenordner, atomar). */
function mg_ladung_mitschreiben(array $st, $nr, $cfg = null, $c = null)
{
    if ($cfg === null) { $cfg = mg_config(); }
    if (empty($cfg['ladungen_ein']) || (int) $st['LAEDT'] !== 1) {
        return false;
    }
    $f = mg_ladung_laufend_datei($nr);
    $d = mg_json_lesen($f);
    $jetzt = time();
    if (!isset($d['beginn_t'])) {
        $d = array('beginn_t' => $jetzt, 'sockwh_beginn' => (float) $st['SOCKWH'],
                   'zuhause' => (int) $st['ZUHAUSE'], 'preis_ein' => empty($cfg['haus_strompreis_ein']) ? 0 : 1,
                   'proben' => array());
    }
    if (!empty($d['preis_ein']) && (int) $d['zuhause'] === 1) {
        if ($c === null) { $c = mg_haus_quellen(); }
        $l = isset($d['proben']) && is_array($d['proben']) ? $d['proben'] : array();
        $letzte = $l ? end($l) : null;
        if (!is_array($letzte) || (int) $letzte['t'] !== $jetzt) {
            $l[] = array('t' => $jetzt, 'w' => ((float) $st['ACLEISTUNG'] > 0 ? (float) $st['ACLEISTUNG'] : null),
                         'preis' => mg_preis_zum_zeitpunkt(mg_haus_wert($c, 'strompreis', 'haus/strompreis/vorschau'),
                             mg_haus_wert($c, 'strompreis', 'haus/strompreis/ab'),
                             mg_haus_wert($c, 'strompreis', 'haus/strompreis/raster'),
                             mg_haus_wert($c, 'strompreis', 'haus/strompreis/aktuell'),
                             mg_haus_frisch($c, 'strompreis', $jetzt), $jetzt));
        }
        $d['proben'] = array_slice($l, -2000);
    }
    $p = mg_paths();
    if (!is_dir($p['datadir'])) { @mkdir($p['datadir'], 0775, true); }
    return mg_write_json($f, $d);
}

/** Beim Ladeende: die Felder der Kostenrechnung und kwh_akku; die Mitschrift wird nach ..._letzte.json umbenannt. */
function mg_ladung_abschluss(array $st, $nr, $cfg = null)
{
    if ($cfg === null) { $cfg = mg_config(); }
    $f = mg_ladung_laufend_datei($nr);
    $d = mg_json_lesen($f);
    $aus = array('kwh_akku' => -1, 'kwh_netz' => -1, 'kosten_eur' => -1, 'preis_ct' => -1, 'abdeckung' => 0,
                 'kosten_grund' => 'aus');
    if (isset($d['sockwh_beginn']) && (float) $d['sockwh_beginn'] >= 0 && (float) $st['SOCKWH'] >= 0) {
        $aus['kwh_akku'] = round((float) $st['SOCKWH'] - (float) $d['sockwh_beginn'], 1);
    }
    if (!isset($d['beginn_t']) || empty($d['preis_ein'])) {
        $aus['kosten_grund'] = 'aus';
    } elseif ((int) $d['zuhause'] !== 1) {
        $aus['kosten_grund'] = 'unterwegs';
    } else {
        list($k, $e, $pc, $ab, $g) = mg_ladung_kosten(isset($d['proben']) && is_array($d['proben']) ? $d['proben'] : array());
        $aus = array('kwh_akku' => $aus['kwh_akku'], 'kwh_netz' => $k, 'kosten_eur' => $e, 'preis_ct' => $pc,
                     'abdeckung' => $ab, 'kosten_grund' => $g);
    }
    if (is_file($f)) {
        @rename($f, mg_paths()['datadir'] . '/ladung_laufend' . (int) $nr . '_letzte.json');
    }
    return $aus;
}

/** Die letzte eingetragene Ladung eines Fahrzeugs: kosten_eur, kwh_netz, preis_ct (je -1 ohne Aussage). */
function mg_ladung_letzte($nr)
{
    $aus = array('kosten_eur' => -1, 'kwh_netz' => -1, 'preis_ct' => -1);
    $d = mg_json_lesen(mg_ladungen_datei());
    $l = isset($d['liste']) && is_array($d['liste']) ? $d['liste'] : array();
    for ($i = count($l) - 1; $i >= 0; $i--) {
        if (is_array($l[$i]) && isset($l[$i]['fz']) && (int) $l[$i]['fz'] === (int) $nr) {
            foreach (array_keys($aus) as $k) {
                if (isset($l[$i][$k]) && is_numeric($l[$i][$k])) { $aus[$k] = (float) $l[$i][$k]; }
            }
            break;
        }
    }
    return $aus;
}

/* ---------------- 2.2: Befehlsbruecke 1.0.2 ---------------- */

/** Die Bruecke als Bibliothek laden (BB_NUR_LADEN). Rueckgabe true, wenn bb_waechter() danach da ist. */
function mg_bruecke_laden()
{
    if (function_exists('bb_waechter')) { return true; }
    $p = mg_paths();
    $kand = array();
    if ($p['lbhome'] !== '') {
        $kand[] = $p['lbhome'] . '/bin/plugins/' . $p['plugin'] . '/befehlsbruecke.php';
    }
    $kand[] = dirname(dirname(__DIR__)) . '/bin/befehlsbruecke.php';
    foreach ($kand as $k) {
        if (is_file($k)) {
            if (!defined('BB_NUR_LADEN')) { define('BB_NUR_LADEN', true); }
            require_once $k;
            return function_exists('bb_waechter');
        }
    }
    return false;
}

/** Die Befehlsliste der Bruecke (bb_liste()). array(Liste oder null, Fehlertext). */
function mg_bruecke_liste()
{
    if (!mg_bruecke_laden()) { return array(null, mg_t('BEFEHL.T_NICHT_DA')); }
    list($z, $fehler) = bb_zuordnung_laden();
    if ($z === null) { return array(null, $fehler); }
    $GLOBALS['bb_zuordnung'] = $z;
    list($fehl) = bb_zuordnung_pruefen($z);
    if ($fehl) { return array(null, $fehl[0]); }
    return array(bb_liste($z, bb_einstellungen($z)), '');
}

/** Nach dem Speichern im Reiter MQTT: start (Haken an) bzw. stop. array(rc|null, start|stop|'', Ausgabe). */
function mg_bruecke_schalten($cfg = null)
{
    if (!is_array($cfg)) { $cfg = mg_config(); }
    if (!mg_bruecke_laden()) { return array(1, '', mg_t('BEFEHL.T_NICHT_DA')); }
    $p = bb_pfade();
    if (!$p) { return array(1, '', 'keine LoxBerry-Installation erkannt'); }
    if (!empty($cfg['befehle_mqtt_ein'])) {
        list($rc, $aus) = bb_sh($p, 'start');
        return array($rc, 'start', $aus);
    }
    if (!bb_dienste()) { return array(null, '', ''); }
    list($rc, $aus) = bb_sh($p, 'stop');
    return array($rc, 'stop', $aus);
}

/** Lage der Bruecke (Reiter Test, Reiter MQTT): array(true|false|null, Text); null = aus (Haken). */
function mg_bruecke_lage()
{
    if (!mg_bruecke_laden()) { return array(false, mg_t('BEFEHL.T_NICHT_DA')); }
    list($soll, $grund) = bb_soll_ermitteln();
    if ($soll === 1) { return array(null, mg_t('BEFEHL.T_AUS')); }
    if ($soll !== 0) { return array(false, sprintf(mg_t('BEFEHL.T_DEFEKT'), $grund)); }
    $zu = bb_zustand_lesen();
    $pids = bb_dienste();
    $alter = (is_array($zu) && isset($zu['ts'])) ? time() - (int) $zu['ts'] : null;
    if ($pids && $alter !== null && $alter <= BB_WACHE_GRENZE && !empty($zu['abo'])) {
        $zl = (isset($zu['zaehler']) && is_array($zu['zaehler'])) ? $zu['zaehler'] : array();
        $txt = sprintf(mg_t('BEFEHL.T_LAEUFT'), count($pids),
            isset($zl['angenommen']) ? (int) $zl['angenommen'] : 0, isset($zl['abgelehnt']) ? (int) $zl['abgelehnt'] : 0);
        $lz = isset($zu['letzter']) && is_array($zu['letzter']) ? $zu['letzter'] : null;
        if ($lz !== null && isset($lz['name'])) {
            $txt .= ' ' . sprintf(mg_t('BEFEHL.T_LETZTER'), (string) $lz['name'],
                isset($lz['ergebnis']) ? (string) $lz['ergebnis'] : '-',
                isset($lz['zeit']) ? max(0, time() - (int) $lz['zeit']) : 0);
        } else {
            $txt .= ' ' . mg_t('BEFEHL.T_KEINER');
        }
        return array(true, $txt);
    }
    $wie = !$pids ? 'kein Dienst' : ($alter === null ? 'kein Zustand' : ($alter > BB_WACHE_GRENZE
        ? 'Zustand ' . $alter . ' s alt' : 'ohne Abo'));
    return array(false, sprintf(mg_t('BEFEHL.T_STEHT'), $wie));
}

/** befehlsbruecke.php --pruefen: array(rc, Zeilen). */
function mg_bruecke_pruefen()
{
    if (!mg_bruecke_laden()) { return array(1, array(mg_t('BEFEHL.T_NICHT_DA'))); }
    $p = bb_pfade();
    $skript = $p ? $p['bin'] . '/befehlsbruecke.php' : dirname(dirname(__DIR__)) . '/bin/befehlsbruecke.php';
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '') ? PHP_BINARY : 'php';
    $aus = array();
    $rc = 1;
    @exec(escapeshellarg($php) . ' ' . escapeshellarg($skript) . ' --pruefen 2>&1', $aus, $rc);
    return array((int) $rc, $aus);
}

/** Der Rechnername fuer UDP-Adressen: nie die Rueckschleife (Regeln/07). */
function mg_rechnername()
{
    $h = mg_host();
    if (substr_count($h, ':') === 1) { $h = substr($h, 0, strpos($h, ':')); }
    if (in_array(strtolower($h), array('', '127.0.0.1', 'localhost', '::1', '[::1]'), true)) {
        $g = gethostname();
        $h = ($g !== false && $g !== '') ? $g : 'loxberry';
    }
    return $h;
}

/** Die Vorlage "MG MQTT-Befehle" aus bb_vorlage() (CRLF, /dev/udp/<rechner>/<Udpinport>). array(Name, Inhalt|''). */
function mg_vorlage_befehle()
{
    list($l) = mg_bruecke_liste();
    if ($l === null) { return array('VQ_mgismart_mqtt.xml', ''); }
    $bp = bb_pfade();
    $port = $bp ? bb_broker($bp)['udpin'] : 11884;
    return array('VQ_mgismart_mqtt.xml', bb_vorlage($l, mg_rechnername(), $port));
}

/* ---------------- 2.1: MQTT-Gateway V2 ---------------- */

/** Der Name, den das MQTT-Gateway vergibt: '/', '%' und Leerzeichen werden '_' (Regeln/07 :69). Rein. */
function mg_gateway_name($thema)
{
    return str_replace(array('/', '%', ' '), '_', (string) $thema);
}

/**
 * Namenstabelle und V2-Hakenliste - EINE Quelle fuer Reiter, Selbsttest und
 * Messskript. Je Fahrzeug alle Zahlen- und 0/1-Themen aus mg_felder() (keine
 * Textthemen, nie vin), dazu status/zaehler, status/ok, status/befehle und
 * gateway/anmeldung. Noncached: <n>/ok und die drei Dienstthemen.
 * Rueckgabe Liste von array(thema, name, noncached, bez).
 */
function mg_v2_haken($cfg = null)
{
    if ($cfg === null) { $cfg = mg_config(); }
    $pf = trim((string) $cfg['mqtt_praefix'], '/ ');
    if ($pf === '') { $pf = 'mg'; }
    $aus = array();
    $n = max(1, mg_fahrzeug_anzahl($cfg));
    for ($nr = 1; $nr <= $n; $nr++) {
        foreach (mg_felder() as $info) {
            if ($info['mqtt'] === '') { continue; }
            $t = $pf . '/' . $nr . '/' . $info['mqtt'];
            $aus[] = array('thema' => $t, 'name' => mg_gateway_name($t), 'noncached' => $info['mqtt'] === 'ok',
                           'bez' => $info['bez']);
        }
    }
    foreach (array('status/zaehler' => 'MQTT.STATUS_ZAEHLER', 'status/ok' => 'MQTT.STATUS_OK',
                   'status/befehle' => 'MQTT.STATUS_BEFEHLE', 'gateway/anmeldung' => 'MQTT.ANMELDUNG') as $s => $b) {
        $t = $pf . '/' . $s;
        $aus[] = array('thema' => $t, 'name' => mg_gateway_name($t), 'noncached' => true, 'bez' => $b);
    }
    return $aus;
}

/** Die angehakten Themen des MQTT-Gateways V2 (gesund.php): Thema => Noncached, null = nicht lesbar. */
function mg_v2_abos($daten)
{
    return gesund_abos($daten);
}

/** Soll gegen Ist (gesund.php): array(1|0, fehlt, noncached_fehlt, noncached_zu_viel, angehakt, soll). */
function mg_v2_haken_abgleich(array $soll, array $abo)
{
    return gesund_haken_abgleich($soll, $abo);
}

/** Selbsttestzeile "Gateway V2: alle Datenpunkte angehakt?": array(1|0|2, Text). Liest nur. */
function mg_v2_haken_lage($cfg = null)
{
    if ($cfg === null) { $cfg = mg_config(); }
    $gw = mg_mqtt_gateway_info();
    if ($gw === null || (int) $gw['fassung'] === 0) {
        return array(2, mg_t('PRUEFTEXT.V2_UNKLAR'));
    }
    if ((int) $gw['fassung'] < 2) {
        return array(2, mg_t('PRUEFTEXT.V2_V1'));
    }
    $abo = mg_v2_abos(mg_json_lesen(mg_paths()['lbhome'] . '/config/system/subscriptions.json'));
    if ($abo === null) {
        return array(2, mg_t('PRUEFTEXT.V2_UNKLAR'));
    }
    list($ok, $fehlt, $nc_fehlt, $nc_zuviel, $da, $soll) = mg_v2_haken_abgleich(mg_v2_haken($cfg), $abo);
    $txt = sprintf(mg_t('PRUEFTEXT.V2_ZAHL'), $da, $soll);
    if ($fehlt) { $txt .= ' ' . sprintf(mg_t('PRUEFTEXT.V2_FEHLT'), implode(', ', array_slice($fehlt, 0, 12))
        . (count($fehlt) > 12 ? ' …' : '')); }
    if ($nc_fehlt) { $txt .= ' ' . gesund_t('HAKEN_NC', gesund_aufzaehlung($nc_fehlt)); }
    if ($nc_zuviel) { $txt .= ' ' . gesund_t('HAKEN_NC_ZUVIEL', gesund_aufzaehlung($nc_zuviel)); }
    return array($ok, $txt);
}

/* ---------------- Reiter Test: Zeilen der neuen Teile ---------------- */

/** Je eingeschaltete Haus-Quelle eine Zeile: array(bez, ok, text). */
function mg_haus_pruefzeilen($cfg = null)
{
    if ($cfg === null) { $cfg = mg_config(); }
    $c = mg_haus_quellen();
    $jetzt = time();
    $gilt = array('abfahrt' => 'HAUS.RUECK_ABFAHRT', 'anwesenheit' => 'HAUS.RUECK_ANWESENHEIT',
                  'strompreis' => 'HAUS.RUECK_STROMPREIS');
    $z = array();
    foreach (array_keys(mg_haus_lesethemen($cfg)) as $q) {
        $seit = isset($c[$q]['seit']) ? (int) $c[$q]['seit'] : 0;
        if (mg_haus_frisch($c, $q, $jetzt)) {
            $z[] = array('HAUS.Q_' . strtoupper($q), 1, sprintf(mg_t('HAUS.FRISCH'), $jetzt - $seit));
        } else {
            $z[] = array('HAUS.Q_' . strtoupper($q), 0, sprintf(mg_t('HAUS.SCHWEIGT'),
                $seit > 0 ? mg_dauer_text($jetzt - $seit) : mg_t('HAUS.NIE'), mg_t($gilt[$q])));
        }
    }
    return $z;
}

/** Vorlagen: alle CRLF und wohlgeformt (VI_mgismart_*, VQ_mgismart, Bruecke). array(1|0|2, Text). */
function mg_vorlagen_pruefen()
{
    $teile = array();
    foreach (array_keys(mg_zeilen()) as $zk) {
        $teile[] = mg_vorlage(1, $zk);
    }
    $teile[] = mg_vorlage_vo(1);
    $b = mg_vorlage_befehle();
    if ($b[1] !== '') { $teile[] = $b; }
    $schlecht = array();
    foreach ($teile as $t) {
        $ohne = str_replace("\r\n", '', $t[1]);
        $xml_ok = !function_exists('simplexml_load_string') || @simplexml_load_string($t[1]) !== false;
        if (strpos($ohne, "\n") !== false || strpos($t[1], "\r\n") === false || !$xml_ok) {
            $schlecht[] = $t[0];
        }
    }
    return $schlecht ? array(0, implode(', ', $schlecht)) : array(1, count($teile) . ' ' . mg_t('PRUEF.VORLAGEN_CRLF'));
}

/**
 * 1.1.51 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): Zeile im Reiter Test -
 * faellt das gespeicherte Themen-Praefix auf einen gemeinsamen Bereich unter haus/? Speichern und Zurueckspielen
 * weisen ein solches Praefix ab; ein schon gespeichertes bleibt in Betrieb und ist hier rot, grau bei ausgeschaltetem MQTT.
 * Liste und Pruefung aus dem gemeinsamen Modul haus_bereiche.php. Rueckgabe array(stand, html).
 */
function mg_pruef_praefix_haus($cfg)
{
    $p = (trim((string) $cfg['mqtt_praefix'], '/ ') !== '' ? trim((string) $cfg['mqtt_praefix'], '/ ') : 'mg');
    $b = hb_bereich($p);
    if ($b !== '') {
        if (!(!empty($cfg['mqtt_ein']))) {
            return array(-1, sprintf(mg_t('HAUSBEREICH.A_AUS'), strval($p), strval($b)));
        }
        return array(0, sprintf(mg_t('HAUSBEREICH.A_NEIN'), strval($p), strval($b)));
    }
    return array(1, sprintf(mg_t('HAUSBEREICH.A_JA'), strval($p)));
}

/**
 * 1.1.51: einmal je Aenderung eine Protokollzeile, solange das Praefix auf einen gemeinsamen Bereich faellt; der
 * Versand bleibt, wie er ist. Gemerkt in praefix_haus_gemeldet.txt im Datenordner. Rueckgabe der Bereich oder ''.
 */
function mg_praefix_haus_melden($cfg, $merk = null)
{
    $p = (trim((string) $cfg['mqtt_praefix'], '/ ') !== '' ? trim((string) $cfg['mqtt_praefix'], '/ ') : 'mg');
    if ($merk === null) {
        $merk = mg_paths()['datadir'] . '/praefix_haus_gemeldet.txt';
    }
    $b = hb_melden_faellig($p, $merk);
    if ($b !== '') {
        mg_log(hb_logtext($p, $b));
    }
    return $b;
}

if (!function_exists('mg_meld_block')) {

/* ---------------- Statusmeldungen an SignalBot (1.1.51, gemeinsames Modul meldung.php) ----------------
 *
 * Auftrag des Hausherrn 23.11.2026, Entscheidungen 23./24.11.2026: dieselben Anlaesse wie die Ansage, eigener Haken je
 * Anlass, ab Werk aus; Sperre, Bremse und Versand im Modul. Die Erkennung laeuft auch ohne Ausgabeart, wenn eine Meldung
 * eingeschaltet ist (mg_meld_aktiv()), und legt einen Anlass hin, wenn Ansage ODER Meldung ihn will;
 * 'weg' am Eintrag sagt den Modulen, fuer wen er ist.
 */

/** Die meldbaren Anlaesse: Name => Beschriftung (dieselben wie die Ansage). */
function mg_meld_anlaesse()
{
    return mg_ansage_anlaesse() + array('broker_zugang' => mg_t('MELDUNG.L_MELD_BROKER'), 'vorklima' => mg_t('MELDUNG.L_MELD_VORKLIMA'));
}

/** Die ab-Werk-Haken der Ansage dieser Linie: so stehen auch die Haken der Meldung, solange der Block nie gespeichert ist. */
function mg_meld_haken_vorgabe()
{
    return mg_ansage_haken_vorgabe() + array('broker_zugang' => 1, 'vorklima' => 1);
}

/** Ist der Haken dieses Anlasses fuer die ANSAGE gesetzt? */
function mg_ansage_anlass_sprache($a, $cfg = null)
{
    if ($cfg === null) { $cfg = mg_config(); }
    return is_array($cfg) && isset($cfg['ansage_haken']) && is_array($cfg['ansage_haken']) && !empty($cfg['ansage_haken'][$a]) && array_key_exists($a, mg_ansage_anlaesse());
}

/** Der wirksame Block 'meldung' fuer den Betrieb (ungueltig gespeichert gilt als aus und wird im Formular genannt). */
function mg_meld_block($cfg = null)
{
    if ($cfg === null) { $cfg = mg_config(); }
    list($b) = meld_block(is_array($cfg) && array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, mg_meld_anlaesse(), mg_meld_haken_vorgabe());
    return $b;
}

/** Die Beanstandungen eines gespeicherten Blocks (leer = gueltig). */
function mg_meld_bean($cfg = null)
{
    if ($cfg === null) { $cfg = mg_config(); }
    list(, $f) = meld_block(is_array($cfg) && array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, mg_meld_anlaesse(), mg_meld_haken_vorgabe());
    return $f;
}

/** Ist irgendein Anlass zur Meldung eingeschaltet? Dann laeuft die Erkennung auch ohne Ausgabeart. */
function mg_meld_aktiv($cfg = null)
{
    return meld_irgendein_an(mg_meld_block($cfg));
}

/** Der Kontext des Moduls: Datenordner (data/plugins/<ordner>, daraus der Absender) und Texte - wie bei der Ansage. */
function mg_meld_k()
{
    return mg_ansage_k();
}

/** Fiel eine Stoerung in die Sperre und haelt sie an: die Wege, auf denen sie jetzt noch einmal zu legen ist (meld_nachholen()). */
function mg_meld_nachholen($s, $stand, $jetzt)
{
    if (!function_exists('meld_nachholen')) { return ''; }
    $d = mg_paths()['datadir'];
    return meld_nachholen($s, $stand, $jetzt, $d, function () use ($d, $s) {
        $c = mg_config();
        $a = (string) strtok($s, '|:');
        return array('block' => mg_meld_block($c), 'm' => mg_meld_block($c)['sperre_min'], 'a' => mg_ansage_regeln($c)['sperre_min'], 'ordner' => $d,
            'ansage' => mg_ansage_anlass_sprache($a, $c) && ansage_hoerbar(mg_tts($c), mg_ansage_regeln($c), mg_ansage_k()));
    });
}

/** Die Eintraege an SignalBot melden. Protokoll: eine Zeile, wenn gesendet oder gescheitert (nie der Text). */
function mg_meld_senden(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = mg_config(); }
    $b = mg_meld_block($cfg);
    if (empty($b['ein']) || !$l) { return null; }
    $a = meld_regel_senden($l, $b, mg_meld_k());
    if ($a['regel'] === '' || in_array($a['regel'], array('BREMSE', 'STAND', 'ORDNER'), true)) {
        mg_log(meld_regel_kurz($a));
    }
    return $a;
}

/** Der Knopf "Testmeldung senden": array(angenommen, Satz). Geht an Haken, Sperre und Bremse vorbei. */
function mg_meld_test()
{
    $r = meld_testmeldung(mg_meld_k());
    mg_log('Testmeldung an SignalBot: ' . ($r[0] ? 'angenommen' : 'nicht angenommen'));
    return $r;
}

/** Der Block im Einstellungsformular (unter den Ansage-Regeln, im selben Formular), mit Lage und Knopf. */
function mg_meld_form_html($cfg = null)
{
    if ($cfg === null) { $cfg = mg_config(); }
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $k = mg_meld_k();
    $o = array();
    /* 1.1.51: unsichtbarer Doppel des Speicherknopfs VOR dem Knopf Testmeldung - die Eingabetaste in einem Textfeld
     * loest den ersten Absendeknopf des Formulars aus; sie soll speichern wie bisher, nicht die Testmeldung senden. */
    $o[] = '<button data-role="none" type="submit" tabindex="-1" aria-hidden="true" style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden"></button>';
    $o[] = '<h3>' . $e(meld_t('TITEL', $k)) . '</h3>';
    $o[] = meld_formular_html(mg_meld_block($cfg), mg_meld_anlaesse(), array(), $k);
    list(, $lage) = meld_pruefzeile(mg_meld_block($cfg), mg_meld_bean($cfg), $k);
    $o[] = '<div class="sm-hilfe">' . $e(meld_t('F_TEST', $k) . ' ' . $lage) . '</div>';
    $o[] = '<div class="sm-knopfreihe"><button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="meld_test" value="1">'
         . $e(meld_t('K_TEST', $k)) . '</button></div>';
    return implode("\n", $o) . "\n";
}
}
