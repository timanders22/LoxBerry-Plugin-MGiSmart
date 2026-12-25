<?php
/** Schaubild der Linie: was gezeigt und bedient wird. Zeichnen, Pruefen und Senden macht schaubild.php. */
if (!function_exists('mg_config')) {
    $mg_sb = basename(dirname(__DIR__)) === 'plugins' ? dirname(__DIR__, 3) . '/html/plugins/' . basename(__DIR__) : dirname(__DIR__) . '/html';
    require_once $mg_sb . '/mg_lib.php';
}
if (PHP_SAPI !== 'cli' && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) { http_response_code(403); exit; }

if (!function_exists('mg_schaubild')) {

/** Eine gespeicherte Zahl oder null. */
function mg_schaubild_zahl(array $f, $k)
{
    return isset($f[$k]) && is_numeric($f[$k]) && is_finite((float) $f[$k]) ? $f[$k] + 0 : null;
}

/** 1, 0 oder null (keine Angabe). */
function mg_schaubild_ja(array $f, $k)
{
    $w = mg_schaubild_zahl($f, $k);
    return $w === null || ($w != 0 && $w != 1) ? null : (int) $w;
}

function mg_schaubild_mit($wert, $einheit, $stellen = 0)
{
    return schaubild_mit($wert, array('einheit' => $einheit, 'stellen' => $stellen), array('t' => 'mg_t'));
}

function mg_schaubild_uhr($ts)
{
    return date(date('Ymd', $ts) === date('Ymd') ? 'H:i' : 'd.m. H:i', $ts);
}
function mg_schaubild_stand()
{
    $z = strtotime((string) mg_raw()['zeit']);
    return $z ? $z : null;
}

function mg_schaubild_takt(array $c) { return 60; }

/** Die Fahrzeuge in einheitlicher Form, Schluessel = Nummer. */
function mg_schaubild_fahrzeuge(array $c)
{
    $aus = array();
    foreach (mg_fahrzeuge($c) as $nr => $f) {
        if ($nr > 9 || mg_themen_anzahl($nr) === 0) { continue; }
        $s = mg_state($nr);
        $z = function ($k, $ab = 0) use ($s) { $w = mg_schaubild_zahl($s, $k); return $w === null || $w < $ab ? null : $w; };
        $b = function ($thema) use ($nr) { $w = mg_bool($thema, -1, $nr); return $w === -1 ? null : $w; };
        $t = array('vl' => $b('doors/driver'), 'vr' => $b('doors/passenger'), 'hl' => $b('doors/rearLeft'), 'hr' => $b('doors/rearRight'), 'haube' => $b('doors/bonnet'), 'klappe' => $b('doors/boot'));
        $w = array('vl' => $b('windows/driver'), 'vr' => $b('windows/passenger'), 'hl' => $b('windows/rearLeft'), 'hr' => $b('windows/rearRight'));
        $mehr = array();
        if ($z('INNEN', -98) !== null) { $mehr[] = array(mg_t('BILD.W_INNEN'), mg_schaubild_mit($s['INNEN'], '°C', 1)); }
        if ($z('FZALTER') !== null) { $mehr[] = array(mg_t('BILD.W_GEMELDET'), mg_schaubild_uhr(time() - 60 * (int) $s['FZALTER'])); }
        $aus[$nr] = array(
            'name' => $f['name'], 'modell' => '', 'ok' => $z('SOC') !== null, 'erreichbar' => (int) $s['GATEWAY'] === 0 ? 0 : mg_schaubild_ja($s, 'ERREICHBAR'),
            'soc' => $z('SOC'), 'tank' => null, 'grenze' => $z('ZIEL', 1), 'reichweite' => $z('REICHWEITE'), 'reichweite_gesamt' => null,
            'laedt' => mg_schaubild_ja($s, 'LAEDT'), 'leistung' => $z('ACLEISTUNG', 1) === null ? null : $s['ACLEISTUNG'] / 1000,
            'fertig' => $z('FERTIGUM', 1) === null ? null : (int) $s['FERTIGUM'] + MG_LOXONE_EPOCHE,
            'klima' => mg_schaubild_ja($s, 'KLIMA'), 'zieltemp' => $z('KLIMASOLL', 1), 'aussen' => $z('AUSSEN', -98), 'km' => $z('KM'),
            'fahrzeug' => mg_schaubild_oben($t, $w, mg_schaubild_ja($s, 'ZU'), mg_schaubild_ja($s, 'STECKER'), mg_schaubild_ja($s, 'LAEDT')),
            'weitere' => $b('windows/sunRoof') === 1 ? mg_t('BILD.DACH') : '', 'mehr' => $mehr, 'plan' => mg_schaubild_plan($nr));
    }
    return $aus;
}

/** Der Ladeplan, den das Fahrzeug meldet: array(von, bis, an), oder null. */
function mg_schaubild_plan($nr)
{
    $d = json_decode(mg_txt('drivetrain/chargingSchedule', '', $nr), true);
    if (!is_array($d) || !isset($d['startTime'], $d['endTime'], $d['mode']) || !is_string($d['mode'])) { return null; }
    $von = is_string($d['startTime']) ? mg_uhrzeit($d['startTime']) : '';
    $bis = is_string($d['endTime']) ? mg_uhrzeit($d['endTime']) : '';
    return $von === '' || $bis === '' ? null : array($von, $bis, strcasecmp($d['mode'], 'disabled') === 0 ? 0 : 1);
}

function mg_schaubild_hinweis(array $c) { return ''; }

function mg_schaubild_weitere(array $alle, array $c)
{
    return array_merge($alle ? array(mg_schaubild_ladungen($alle, $c)) : array(), mg_schaubild_planbild($alle, $c), mg_schaubild_gateway($c));
}

/** Die Ladevorgaenge der letzten sieben Tage; den Ladestand dazwischen speichert die Linie nicht. */
function mg_schaubild_ladungen(array $alle, array $c)
{
    $von = strtotime('today -6 days');
    $spuren = array();
    $liste = mg_ladungen_lesen(400);
    foreach ($alle as $nr => $x) {
        $s = array();
        $kwh = 0;
        foreach ($liste as $l) {
            $a = is_array($l) && isset($l['fz'], $l['beginn'], $l['ende']) && (int) $l['fz'] === $nr ? strtotime((string) $l['beginn']) : false;
            $e = $a ? strtotime((string) $l['ende']) : false;
            if (!$e || $e < $a || $e < $von) { continue; }
            $t = array();
            $z = function ($k) use ($l) { $w = mg_schaubild_zahl($l, $k); return $w === null || $w < 0 ? null : $w; };
            if ($z('soc_start') !== null && $z('soc_ende') !== null) { $t[] = sprintf(mg_t('BILD.VON_BIS'), round($l['soc_start']), round($l['soc_ende'])); }
            if ($z('kwh_netz') !== null) { $t[] = mg_schaubild_mit($l['kwh_netz'], 'kWh', 1); $kwh += $l['kwh_netz']; }
            if ($z('kosten_eur') !== null) { $t[] = mg_schaubild_mit($l['kosten_eur'], '€', 2); }
            $s[] = array('von' => $a, 'bis' => $e, 'art' => $nr - 1, 'text' => implode(', ', $t));
        }
        if ($s) { $spuren[] = array('name' => $x['name'], 'unter' => $kwh > 0 ? mg_schaubild_mit($kwh, 'kWh', 1) : '', 'strecken' => array_reverse($s)); }
    }
    return array('art' => 'zeitleiste', 'id' => 'ladungen', 'titel' => mg_t('BILD.T_LADUNGEN'), 'von' => $von, 'bis' => strtotime('tomorrow'), 'jetzt' => time(),
                 'spuren' => $spuren, 'legende' => array(), 'leer' => mg_t(empty($c['ladungen_ein']) ? 'BILD.L_LADUNGEN_AUS' : 'BILD.L_LADUNGEN'));
}

/** Das Ladefenster von heute und morgen: das eingestellte und das, welches ein Fahrzeug meldet. */
function mg_schaubild_planbild(array $alle, array $c)
{
    $ab = strtotime('today');
    $ende = strtotime('tomorrow 12:00');
    $spur = function ($name, $von, $bis, $art) use ($ab, $ende) {
        $s = array();
        foreach (array('yesterday', 'today', 'tomorrow') as $tag) {
            $a = strtotime($tag . ' ' . $von);
            $e = strtotime($tag . ' ' . $bis);
            if ($e <= $a) { $e = strtotime(date('Y-m-d', $a) . ' +1 day ' . $bis); }
            if ($e > $ab && $a < $ende) { $s[] = array('von' => max($a, $ab), 'bis' => min($e, $ende), 'art' => $art, 'text' => $von . '–' . $bis); }
        }
        return array('name' => $name, 'unter' => $von . '–' . $bis, 'strecken' => $s);
    };
    $spuren = array();
    if (!empty($c['plan_ein'])) { $spuren[] = $spur(mg_t('BILD.PLAN_SOLL'), $c['plan_von'], $c['plan_bis'], 0); }
    foreach ($alle as $nr => $x) {
        if ($x['plan'] !== null && $x['plan'][2] === 1) { $spuren[] = $spur($x['name'], $x['plan'][0], $x['plan'][1], $nr); }
    }
    return $spuren ? array(array('art' => 'zeitleiste', 'id' => 'ladeplan', 'titel' => mg_t('BILD.T_LADEPLAN'), 'text' => empty($c['plan_ein']) ? '' : mg_t('BILD.X_LADEPLAN'),
                                 'von' => $ab, 'bis' => $ende, 'jetzt' => time(), 'spuren' => $spuren, 'legende' => array(), 'leer' => '')) : array();
}

function mg_schaubild_gateway(array $c)
{
    if (trim((string) $c['saic_user']) === '') { return array(); }
    $roh = mg_raw();
    $da = mg_bool_wert(mg_pick_abs((trim((string) $c['prefix']) !== '' ? trim((string) $c['prefix']) : 'saic') . '/_internal/lwt'), -1);
    $an = mg_gw_anmeldung($c, $roh);
    $am = mg_gw_ampel(false);
    $w = array();
    if ($an['stufe'] === 1) { $w[] = array(mg_t('BILD.G_ANMELDUNG'), mg_schaubild_uhr($an['login'])); }
    if ($an['stufe'] === 0) { $w[] = array(mg_t('BILD.G_ANMELDUNG'), mg_t('BILD.G_GESCHEITERT') . ($an['fehler'] > 0 ? ' (' . mg_schaubild_uhr($an['fehler']) . ')' : '')); }
    if (isset($am['container'][1]) && is_string($am['container'][1])) { $w[] = array(sprintf(mg_t('BILD.G_CONTAINER'), mg_schaubild_uhr((int) $am['zeit'])), $am['container'][1]); }
    $w[] = array(mg_t('BILD.G_THEMEN'), mg_schaubild_mit((int) $roh['anzahl'], ''));
    return array(array('art' => 'karten', 'id' => 'gateway', 'titel' => mg_t('BILD.T_GATEWAY'), 'karten' => array(array('name' => 'SAIC-Gateway',
        'text' => $an['stufe'] === 0 ? mg_t('BILD.G_GESCHEITERT') : mg_t($da === 1 ? 'BILD.G_DA' : ($da === 0 ? 'BILD.G_WEG' : 'BILD.G_OHNE')),
        'lage' => $an['stufe'] === 0 || $da === 0 ? 'fehler' : ($da === 1 ? 'an' : 'weg'), 'werte' => $w)), 'leer' => ''));
}

function mg_schaubild_regler($nr, array $x, array $c)
{
    $r = array();
    $still = array('rueckmeldung' => false);
    $wirkt = array('rueckmeldung' => !empty($c['wirkung_pruefen']));
    $r[] = mg_schaubild_ein_regler($nr, 'ziel', mg_t('BILD.GRENZE'), 'ziel&prozent={w}', $c, $wirkt + array('wert' => $x['grenze'], 'anfang' => 80, 'einheit' => '%', 'schritt' => 10));
    if ($x['laedt'] !== null) { $r[] = mg_schaubild_ein_regler($nr, 'laden', mg_t('BILD.R_LADEN'), $x['laedt'] === 1 ? 'laden_stopp' : 'laden_start', $c, $wirkt + array('wert' => $x['laedt'])); }
    $r[] = mg_schaubild_ein_regler($nr, 'klima_an', mg_t('BILD.R_KLIMA_EIN'), 'klima_an', $c, $still);
    $r[] = mg_schaubild_ein_regler($nr, 'klima_aus', mg_t('BILD.R_KLIMA_AUS'), 'klima_aus', $c, $still);
    $r[] = mg_schaubild_ein_regler($nr, 'klimatemp', mg_t('BILD.R_ACTEMP'), 'klimatemp&temp={w}', $c, $wirkt + array('wert' => $x['zieltemp'], 'anfang' => 21, 'einheit' => '°C'));
    if (!empty($c['plan_ein'])) { $r[] = mg_schaubild_ein_regler($nr, 'ladeplan', mg_t('BILD.R_LADEPLAN'), $x['plan'] !== null && $x['plan'][2] === 1 ? 'ladeplan_aus' : 'ladeplan_ein', $c, $still + array('wert' => $x['plan'] === null ? null : $x['plan'][2])); }
    $r[] = mg_schaubild_ein_regler($nr, 'verriegeln', mg_t('BILD.R_ZU'), 'verriegeln', $c, $still + array('gefahr' => true, 'frage' => sprintf(mg_t('BILD.F_ZU'), $x['name'])));
    $r[] = mg_schaubild_ein_regler($nr, 'entriegeln', mg_t('BILD.R_AUF'), 'entriegeln', $c, $still + array('gefahr' => true, 'frage' => sprintf(mg_t('BILD.F_AUF'), $x['name'])));
    return $r;
}

/** Beginn und Ende des Ladefensters, im Abstand von 30 Minuten; ein anderer gespeicherter Wert bleibt waehlbar. */
function mg_schaubild_einstellungen(array $c)
{
    if (empty($c['plan_ein'])) { return array(); }
    $zeiten = array();
    for ($i = 0; $i < 48; $i++) { $u = sprintf('%02d:%02d', $i / 2, $i % 2 * 30); $zeiten[$u] = $u; }
    $r = array();
    foreach (array('plan_von' => 'BILD.R_PLANVON', 'plan_bis' => 'BILD.R_PLANBIS') as $k => $n) {
        $w = $zeiten + array((string) $c[$k] => (string) $c[$k]);
        ksort($w);
        $r[] = array('id' => $k, 'name' => mg_t($n), 'einstellung' => true, 'art' => 'auswahl', 'werte' => $w, 'wert' => (string) $c[$k], 'hilfe' => mg_t('BILD.H_PLAN'));
    }
    return $r;
}

function mg_schaubild_einstellen($id, $wert)
{
    if (!in_array($id, array('plan_von', 'plan_bis'), true)) { return mg_t('BILD.F_WERT'); }
    list($ok, $w, $grund) = mg_wert_pruefen($id, (string) $wert, false);
    if (!$ok) { return $grund; }
    $c = mg_config();
    if ($w === $c[$id === 'plan_von' ? 'plan_bis' : 'plan_von']) { return mg_t('BILD.F_PLAN'); }
    $c[$id] = $w;
    return mg_config_save($c) ? true : mg_t('BILD.F_SPEICHERN');
}

/** Was den Befehl jetzt aufhielte, in der Reihenfolge von mg_send(). */
function mg_schaubild_sperre($befehl, $wert)
{
    $c = mg_schaubild_cfg();
    $b = preg_replace('#^.*/#', '', $befehl);
    $g = array();
    if (empty($c['commands'])) { $g[] = mg_t('MELDUNG.GESPERRT'); }
    if (in_array($b, array('verriegeln', 'entriegeln'), true) && empty($c['gefahr_ein'])) { $g[] = mg_t('MELDUNG.EINGREIFEND_GESPERRT'); }
    if ($b === 'ladeplan' && empty($c['plan_ein'])) { $g[] = mg_t('MELDUNG.PLAN_GESPERRT'); }
    if (!mg_has_mosquitto()) { $g[] = mg_t('MELDUNG.KEIN_MOSQUITTO'); }
    if (mg_base_topic(1, $c) === '') { $g[] = mg_t('MELDUNG.NICHT_EINGERICHTET'); }
    $namen = array('laden' => array('laden_stopp', 'laden_start'), 'ladeplan' => array('ladeplan_aus', 'ladeplan_ein'));
    list($darf, $rest) = mg_drossel_pruefen(isset($namen[$b]) ? $namen[$b][(string) $wert === '1' ? 1 : 0] : $b, $b === $befehl ? 1 : 0, $c);
    if (!$darf) { $g[] = mg_t($rest >= 0 ? 'MELDUNG.GEDROSSELT' : 'MELDUNG.STUNDENGRENZE') . ($rest >= 0 ? ' (' . $rest . ' s)' : ''); }
    return implode(' ', $g);
}

/** Das Feld 'fahrzeug' der Karte, oder null, wenn das Fahrzeug nichts davon meldet. */
function mg_schaubild_oben(array $t, array $f, $verriegelt, $kabel, $laedt)
{
    $o = array('tueren' => array($t['vl'], $t['vr'], $t['hl'], $t['hr']), 'fenster' => array($f['vl'], $f['vr'], $f['hl'], $f['hr']),
               'haube' => $t['haube'], 'klappe' => $t['klappe'], 'stecker' => $laedt === 1 ? 2 : $kabel, 'verriegelt' => $verriegelt);
    $da = array_filter(array_merge($o['tueren'], $o['fenster'], array($o['haube'], $o['klappe'], $o['stecker'], $o['verriegelt'])), function ($x) { return $x !== null; });
    return $da ? $o : null;
}

function mg_schaubild_offen(array $x)
{
    $o = $x['fahrzeug'];
    return $x['weitere'] !== '' || ($o !== null && in_array(1, array_merge($o['tueren'], $o['fenster'], array($o['haube'], $o['klappe'])), true));
}

function mg_schaubild_karte(array $x, array $regler)
{
    $w = array();
    if ($x['laedt'] === 1 && $x['leistung'] !== null) { $w[] = array(mg_t('BILD.W_LEISTUNG'), mg_schaubild_mit($x['leistung'], 'kW', 1)); }
    if ($x['laedt'] === 1 && $x['fertig'] !== null && $x['fertig'] > time()) { $w[] = array(mg_t('BILD.W_FERTIG'), mg_schaubild_uhr($x['fertig'])); }
    if ($x['klima'] !== null) { $w[] = array(mg_t('BILD.W_KLIMA'), mg_t($x['klima'] === 1 ? 'SCHAUBILD.AN' : 'SCHAUBILD.AUS')); }
    if ($x['zieltemp'] !== null) { $w[] = array(mg_t('BILD.W_ZIELTEMP'), mg_schaubild_mit($x['zieltemp'], '°C', 1)); }
    if ($x['aussen'] !== null) { $w[] = array(mg_t('BILD.W_AUSSEN'), mg_schaubild_mit($x['aussen'], '°C', 1)); }
    if ($x['km'] !== null) { $w[] = array(mg_t('BILD.W_KM'), mg_schaubild_mit($x['km'], 'km')); }
    if (!empty($x['sammel']['T'])) { $w[] = array(mg_t('BILD.W_TUEREN'), mg_t('BILD.EINE_TUER')); }
    if (!empty($x['sammel']['F'])) { $w[] = array(mg_t('BILD.W_FENSTER'), mg_t('BILD.EIN_FENSTER')); }
    if ($x['weitere'] !== '') { $w[] = array(mg_t('BILD.W_WEITERE'), $x['weitere']); }
    foreach ($x['mehr'] as $m) { $w[] = $m; }
    $lage = !$x['ok'] ? 'fehler' : ($x['erreichbar'] === 0 ? 'weg' : (mg_schaubild_offen($x) ? 'warn' : ($x['laedt'] === 1 ? 'an' : 'aus')));
    $text = !$x['ok'] ? mg_t('BILD.Z_AUSFALL') : ($x['erreichbar'] === 0 ? mg_t('BILD.Z_WEG') : ($x['modell'] === $x['name'] ? '' : $x['modell']));
    $k = array('name' => $x['name'], 'text' => $text, 'lage' => $lage, 'werte' => $w, 'regler' => $regler);
    if ($x['fahrzeug'] !== null) { $k['fahrzeug'] = $x['fahrzeug']; }
    return $k;
}

function mg_schaubild_ringe(array $x)
{
    $aus = array();
    if ($x['soc'] !== null) {
        $aus[] = array('name' => $x['name'], 'wert' => $x['soc'], 'einheit' => '%',
            'unter' => $x['reichweite'] === null ? '' : sprintf(mg_t('BILD.REICHWEITE'), mg_schaubild_mit($x['reichweite'], 'km')),
            'art' => $x['soc'] < 10 ? 'schlecht' : ($x['soc'] < 20 ? 'warn' : 'gut'),
            'marken' => $x['grenze'] === null ? array() : array(array('name' => mg_t('BILD.GRENZE'), 'wert' => $x['grenze'])));
    }
    if ($x['tank'] !== null) {
        $aus[] = array('name' => sprintf(mg_t('BILD.TANK'), $x['name']), 'wert' => $x['tank'], 'einheit' => '%',
            'unter' => $x['reichweite_gesamt'] === null ? '' : sprintf(mg_t('BILD.REICHWEITE'), mg_schaubild_mit($x['reichweite_gesamt'], 'km')),
            'art' => $x['tank'] < 10 ? 'warn' : 'gut');
    }
    return $aus;
}

function mg_schaubild()
{
    $c = mg_schaubild_cfg();
    $L = array('karten' => array(), 'ringe' => array(), 'regler' => array());
    $alle = mg_schaubild_fahrzeuge($c);
    foreach ($alle as $nr => $x) {
        $r = mg_schaubild_regler($nr, $x, $c);
        $ids = array_column($r, 'id');
        $L['karten'][] = mg_schaubild_karte($x, $ids);
        $L['ringe'] = array_merge($L['ringe'], mg_schaubild_ringe($x));
        $L['regler'] = array_merge($L['regler'], $r);
    }
    $teile = array(
        array('art' => 'karten', 'id' => 'fahrzeuge', 'titel' => mg_t('BILD.T_KARTEN'), 'text' => $alle ? mg_t('BILD.X_KARTEN') : '', 'karten' => $L['karten'], 'leer' => mg_t('BILD.L_KARTEN')),
        array('art' => 'ring', 'id' => 'ladestand', 'titel' => mg_t('BILD.T_RING'), 'ringe' => $L['ringe'], 'leer' => mg_t('BILD.L_RING')),
    );
    if ($alle) {
        $L['regler'][] = array('id' => 'auffrischen', 'name' => mg_t('BILD.R_ABRUF'), 'befehl' => 'auffrischen', 'rueckmeldung' => false, 'http' => mg_schaubild_adresse('auffrischen', 0, $c));
    }
    $L['regler'] = array_merge($L['regler'], mg_schaubild_einstellungen($c));
    return array('stand' => mg_schaubild_stand(), 'alt_ab' => 3 * max(180, mg_schaubild_takt($c)), 'hinweis' => mg_schaubild_hinweis($c),
                 'teile' => array_merge($teile, mg_schaubild_weitere($alle, $c)), 'regler' => $L['regler']);
}

/** Der offene Aufruf desselben Befehls; '' ohne Aktionstoken oder bei abgeschaltetem Endpunkt. */
function mg_schaubild_adresse($aktion, $nr, array $c)
{
    if ($aktion === '' || empty($c['endpunkt_ein']) || (string) $c['aktionstoken'] === '') { return ''; }
    list($b, $z) = explode('&', $aktion . '&', 2);
    return mg_aktionsadresse($b, max(1, $nr), rtrim($z, '&'), true);
}

/** Ein Regler je Fahrzeug: Fahrzeug 1 unter <name>, die weiteren unter {nr}/<name>. */
function mg_schaubild_ein_regler($nr, $befehl, $name, $aktion, array $c, array $mehr = array())
{
    return $mehr + array('id' => 'f' . $nr . '_' . $befehl, 'name' => $name, 'befehl' => ($nr === 1 ? '' : '{nr}/') . $befehl,
                         'teile' => $nr === 1 ? array() : array('nr' => $nr), 'http' => mg_schaubild_adresse($aktion, $nr, $c));
}

/** Die Konfiguration, ohne dabei etwas zu heilen oder zu schreiben. */
function mg_schaubild_cfg()
{
    $alt = mg_nur_lesen();
    mg_nur_lesen(true);
    $c = mg_config();
    mg_nur_lesen($alt);
    return $c;
}

function mg_schaubild_lesend()
{
    $alt = mg_nur_lesen();
    mg_nur_lesen(true);
    $f = &mg_fest();
    $f = array();
    try {
        return mg_schaubild();
    } finally {
        $f = null;
        mg_nur_lesen($alt);
    }
}

function mg_schaubild_speichern($block)
{
    $c = mg_config();
    $c['schaubild'] = $block;
    return mg_config_save($c) ? true : mg_t('BILD.F_SPEICHERN');
}

/** Die Befehlstabelle der Bruecke, mit der Oberflaeche als Quelle: sie wartet auf die Antwort des Gateways. */
function mg_schaubild_befehle()
{
    foreach (array(mg_paths()['lbhome'] . '/bin/plugins/' . mg_paths()['plugin'] . '/befehle_zuordnung.php', dirname(__DIR__, 2) . '/bin/befehle_zuordnung.php') as $f) {
        if (!is_file($f)) { continue; }
        $z = require $f;
        foreach ($mg_def as $n => $d) {
            $wie = end($d);
            foreach (array($n, '{nr}/' . $n) as $k) {
                if (!isset($z['befehle'][$k])) { continue; }
                $z['befehle'][$k]['tun'] = function ($w, $t) use ($wie) {
                    list($befehl, $wert) = $wie((string) $w);
                    list($ok, $text) = mg_befehl_annehmen($befehl, $wert, isset($t['nr']) ? (int) $t['nr'] : 1, 'oberflaeche');
                    return array((int) $ok > 0, (int) $ok > 0 ? '' : (string) $text);
                };
            }
        }
        $e = $z['einstellungen'];
        $z['einstellungen'] = function () use ($e) {
            $alt = mg_nur_lesen();
            $a = $e();
            mg_nur_lesen($alt);
            return $a;
        };
        return $z;
    }
    return array();
}

function mg_schaubild_linie()
{
    return array('t' => 'mg_t', 'titel' => 'MG iSmart', 'bild' => 'mg_schaubild_lesend', 'cfg' => 'mg_schaubild_cfg',
                 'speichern' => 'mg_schaubild_speichern', 'einstellen' => 'mg_schaubild_einstellen', 'befehle' => 'mg_schaubild_befehle', 'sperre' => 'mg_schaubild_sperre');
}
}
return mg_schaubild_linie();
