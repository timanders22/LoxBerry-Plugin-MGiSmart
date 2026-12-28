# LoxBerry-Plugin: MG iSmart

Version 1.1.56

Bringt die Daten eines oder mehrerer **MG-Elektrofahrzeuge** (iSMART / SAIC)
nach Loxone — Ladestand, Reichweite, Ladeleistung, Türen, Fenster, Reifendruck,
Klima, Standort — und schickt Befehle zurück: Laden stoppen, Ziel-Ladestand,
Ladestrombegrenzung, Standklima, „Auto finden".

Kompatibel mit LoxBerry 3.x und **LoxBerry 4** (reines PHP, PHP 7.4 und 8.x).

## Neu in 1.1.56

- **Berichtigt – „steht seit 10 Minuten unverschlossen“ nach einem Neustart:** Wurde das offene Auto schon gemeldet, kommt nach einem Neustart des LoxBerry keine zweite Meldung mehr, solange es offen bleibt. War der LoxBerry länger als zehn Minuten aus, zählt diese Zeit nicht zu den zehn Minuten. Nach einer Fahrt beginnen die zehn Minuten immer neu: Bleibt das Auto am Ziel offen, kommt die Meldung dort erneut, auch wenn es schon vor der Fahrt unverschlossen gemeldet wurde.
- **Berichtigt – „Kabel vergessen“ nach einem Neustart:** Die Warnung kommt auch über einen Neustart des LoxBerry hinweg höchstens einmal je Standzeit und Kalendertag. Bisher kam sie danach am selben Abend ein zweites Mal.
- **Berichtigt – „Broker-Zugang geändert“:** Kann das Plugin die `general.json` in einem Augenblick nicht lesen, meldet es keinen geänderten Broker-Zugang mehr. Gemeldet wird erst, wenn der geänderte Zugang in zwei Minutenläufen hintereinander gilt.
- **Voller oder schreibgeschützter Speicher:** Auch wenn sich im Datenordner des Plugins nichts speichern lässt, kommt jede dieser drei Meldungen nur einmal. Ein Hinweis darauf steht im Protokoll.
- **Berichtigt – Fenster offen und Befehlsfehler:** Beginnt das eine oder das andere, während der LoxBerry aus ist, oder fehlt der Wert kurz davor in einer Antwort, kommt die Meldung danach trotzdem, und zwar einmal. Bisher blieb sie aus.
- **Berichtigt – Meldung aus- und wieder eingeschaltet:** „Kabel vergessen“ und „steht seit 10 Minuten unverschlossen“ beginnen mit dem Einschalten neu. Bisher konnte die erste Meldung danach ausbleiben, weil eine Warnung von früher noch als gemeldet galt oder das Auto schon während der Pause offen stand.
- **Ansagen und SignalBot:** Tritt dieselbe Störung bald nach ihrem Ende wieder ein und hält an, kommt die zweite Meldung, sobald die eingestellte Sperre („Dieselbe Meldung frühestens wieder nach“) vorbei ist; bisher blieb sie aus. Wird eine Meldung eingeschaltet, während die Störung schon besteht, kommt sie nach der üblichen Wartezeit einmal; bisher blieb sie aus. Ist der MQTT-Broker gerade nicht erreichbar, geht die Meldung an SignalBot hinaus, sobald er wieder da ist; bisher ging sie verloren.
- **Fahrzeug mit neuer Nummer:** Rückt ein Fahrzeug auf eine andere Nummer, weil darüber eines ausgetragen oder eingefügt wurde, geht mit, was für dieses Fahrzeug schon gemeldet ist: Die Meldung kommt nicht noch einmal, und eine noch wartende geht nicht verloren. Was an einem neu eingetragenen Fahrzeug schon ansteht, wird einmal gemeldet.
- **Benachrichtigung im LoxBerry geht nicht verloren:** Lässt sich die Meldung über eine gescheiterte Vorklimatisierung gerade nicht im Benachrichtigungszentrum ablegen, versucht das Plugin es bis zu zwölf Stunden lang erneut. Bisher entfiel sie.
- **Healthcheck bei voller oder gesperrter Speicherkarte:** Lassen sich Daten- oder Konfigurationsordner des Plugins nicht beschreiben, nennt der Healthcheck das jetzt als Warnung.
- **LoxBerry-Benachrichtigung geht nicht mehr verloren:** Nimmt der Webserver des LoxBerry sie gerade nicht an, etwa kurz nach einem Stromausfall, versucht es das Plugin später erneut.

## Neu in 1.1.55

- **Healthcheck in allen Plugins gleich:** Der Healthcheck läuft jetzt über ein gemeinsames Modul. Die Meldungen gibt es in Deutsch und Englisch, ein Fehler nennt den Namen des Plugins, und bricht die Selbstprüfung ab, steht das da statt eines Fragezeichens. Fehlende Haken im MQTT-Gateway V2 sind nur noch ein Hinweis, keine Warnung mehr.
- **Healthcheck erkennt mehr:** Beschädigte Einstellungen sind ein Fehler, ebenso ein Gateway, das sich beim MQTT-Broker abgemeldet hat. Fehlt nur der iSMART-Benutzername oder nur das Fahrzeug, ist das eine Warnung. Der Healthcheck liest nur noch gespeicherte Stände und fragt weder Docker noch den Broker.
- In den ersten zehn Minuten nach einem Neustart des LoxBerry ist ein Gateway, das sich noch nicht wieder am MQTT-Broker angemeldet hat, nur ein Hinweis.
- Fehlt in der `general.json` die Angabe, ob das MQTT-Gateway von selbst startet (LoxBerry 3.0), gilt es jetzt wie bei LoxBerry selbst als eingeschaltet. Bisher meldete das Plugin dort zu Unrecht, das Gateway sei aus.
- Wird eine abgebrochene Aktualisierung wiederholt, etwa nach einem Stromausfall, kommen Einstellungen und Daten auf den Stand davor zurück.
- Springt die Uhr des LoxBerry während einer Aktualisierung zurück, ruht der Hintergrundlauf trotzdem bis zu ihrem Ende. Bisher konnte er mitten in der Aktualisierung anlaufen.

## Neu in 1.1.54

- Die Übersicht der Zugangsdaten zum Gateway zeigt statt der Kennwörter nur noch „(verborgen)“.
- **Berichtigt – Entfernen eines anderen Plugins:** LoxBerry ruft beim Entfernen eines Plugins auch die Entfernungsskripte der Plugins auf, deren Name gleich beginnt. Dieses Plugin prüft jetzt, ob es selbst gemeint ist, und tut sonst nichts.
- **Neu – Reiter Schaubild:** Er zeigt jedes Fahrzeug von oben mit Türen, Fenstern und Ladekabel, den Ladestand mit Ladegrenze und Reichweite, die Ladevorgänge der letzten sieben Tage als Zeitleiste und den Zustand des Gateways. Ist der Ladeplan freigegeben, kommt das Ladefenster von heute und morgen dazu; Beginn und Ende lassen sich dort einstellen. Einen Verlauf des Ladestands speichert das Plugin nicht. Schalten aus dem Schaubild ist ab Werk aus, die Haken für Steuerbefehle, eingreifende Befehle und den Ladeplan gelten weiter; der Probelauf zeigt, was gesendet würde. Darunter stehen die letzten 20 Befehle mit Quelle und Ergebnis.
- Beschriftungen sind mit ihrem Eingabefeld verbunden: Ein Klick auf den Text setzt den Cursor in das Feld, und ein Vorleseprogramm nennt es.
- Kommt ein Eingabewert als Liste statt als Text, antwortet das Plugin mit „400“ und einer Erklärung statt mit einer PHP-Meldung.
- Reiter *Test*: Ist ein Eintrag der Sprachausgabe ungültig, nennt die Prüfzeile ihn samt Grund. Bisher stand dort nur, dass die Ansage aus ist.

## Neu in 1.1.53

- Gemeinsames Sprachmodul 1.5.1 (Beitrag von Liver64, AWM-Abfuhr PR #4): Ist das Plugin Sonos4Lox auf demselben LoxBerry installiert und sind dort Zonen eingerichtet, wird die Sonos-Zone (Sprachausgabe und weitere Ausgabeziele) aus einer Liste gewählt statt von Hand eingetippt. Ohne Sonos4Lox bleibt das Eingabefeld. Ein gespeicherter Zonenname, den Sonos4Lox nicht mehr kennt, bleibt erhalten und wählbar.
- In der Oberfläche fehlte an einzelnen Stellen das Leerzeichen zwischen zwei Angaben, weil PHP den Zeilenumbruch hinter `?>` verschluckt (etwa „Zustandaus“ statt „Zustand aus“); berichtigt.

## Neu in 1.1.51

- **Themen-Präfix auf einem gemeinsamen Bereich (Entscheidung des Hausherrn 23.11.2026 „Nur gemeinsame Bereiche“):** Ein MQTT-Präfix, das einer der gemeinsamen Bereiche unter `haus/` ist oder darin beginnt (`haus/<bereich>` bzw. `haus/<bereich>/…` für abfahrt, abfuhr, alarm, ansage, anwesenheit, energie, fahrzeug, kalender, klima, pv, raumklima, sonne, speicher, strompreis, szene, tag, tuer, usv, wetter), weisen Speichern im Reiter *MQTT* und das Zurückspielen einer Sicherung jetzt mit Namen ab: Dort liefern die Plugins einander Zustände ohne eigenes Präfix. `haus` allein und andere Präfixe unter `haus/` (etwa `haus/fenster`) bleiben erlaubt; Groß und Klein zählen wie bei MQTT. Ist ein solches Präfix schon gespeichert, ändert sich am Betrieb nichts – das Plugin sendet weiter darunter, nennt es einmal im Protokoll, und der Reiter *Test* zeigt die Zeile „Liegt das Themen-Präfix außerhalb der gemeinsamen Bereiche unter haus/?“ rot. Liste und Texte kommen aus dem gemeinsamen Modul `haus_bereiche.php`.
- **Statusmeldungen an SignalBot über das gemeinsame Modul (Entscheidungen des Hausherrn 23./24.11.2026):** Im Reiter *Einstellungen* steht unter den Ansage-Regeln der Block *Meldungen an SignalBot*: dieselben sieben Anlässe wie die Ansage und dazu die zwei Ereignisse, die bisher nur als LoxBerry-Benachrichtigung kamen (*Broker-Zugang geändert*, *Vorklimatisierung gescheitert*), je mit eigenem Haken, ab Werk aus. Die Nachricht geht unter `haus/meldung/mgismart` an SignalBot (ab 0.9.44, dort „Meldungen unter haus/meldung annehmen“). Dieselbe Meldung höchstens einmal in 60 Minuten (einstellbar), insgesamt höchstens 10 je Stunde. Der bisherige Haken *Kabel vergessen auch über SignalBot melden* und das Feld *MQTT-Präfix von SignalBot* entfallen: War der Haken gesetzt, ist der Block nach dem Update an, mit dem einen Anlass *Kabel vergessen*. Ältere Sicherungen bleiben lesbar.
- Gemeinsames Sicherungsmodul auf 1.3.0 nachgezogen (Einheitlichkeit, wie in der Welle Lade-Beanstandungen); am Verhalten von „Einstellungen sichern“ und „Einstellungen zurückspielen“ ändert sich nichts.

## Neu in 1.1.50

- Gemeinsames Sprachmodul 1.5.0 (Entscheidung des Hausherrn 22.11.2026): Die Nachtruhe der Ansagen kann an Nicht-Schultagen (Samstag, Sonntag, Feiertage, Ferien) später enden. Neues Feld „Nachtruhe an Nicht-Schultagen bis“ bei „Wann gesprochen wird“, ab Werk leer: Dann gilt die Zeit, die im Plugin Ferien und Feiertage eingestellt ist (MQTT-Thema `haus/ansage/nachtruhe_frei_bis`); ohne sie endet die Nachtruhe wie an Schultagen. Ob heute ein Schultag ist, sagt `haus/kalender/heute/frei` (nur bei `haus/kalender/datum` = heute); ohne diese Aussage zählen nur Samstag und Sonntag. Dringende Ansagen übergehen die Nachtruhe wie bisher. Ohne Vorgabe und ohne eigene Zeit ändert sich nichts.
- Reiter Test: neue Zeile zum Ende der Nachtruhe an Nicht-Schultagen (Quelle der Zeit, Art des heutigen Tages).
- Die Warnung „Kabel vergessen“ am Morgen kommt an Nicht-Schultagen erst nach dem späteren Ende der Nachtruhe und wird bis dahin nicht verbraucht. Die Regeln für heute fragt das Plugin nur am Vormittag und nur, wenn es sonst warnen würde.
- Nach einer Beanstandung zeigt das Formular auch das neue Feld mit dem eingegebenen Wert wieder an.

## Neu in 1.1.49

- **Geändert – Fahrzeugname unter `haus/fahrzeug/` nach der gemeinsamen Namensregel (Entscheidung des Hausherrn 22.11.2026):** Der Name entsteht jetzt wie in allen Plugins: klein, Umlaute ausgeschrieben, jede Folge anderer Zeichen außer a–z, 0–9, `_` und `-` wird ein einziges `_`, ein `_` am Anfang und am Ende fällt weg, höchstens 40 Zeichen. Bisher wurde jedes Zeichen einzeln ersetzt. **Ein Fahrzeugname mit mehreren Leer- oder Sonderzeichen hintereinander oder mit solchen Zeichen am Anfang oder Ende ändert sich deshalb** (Beispiel: „Mein Auto (2)“ war `mein_auto__2_`, ist jetzt `mein_auto_2`); ein `-` bleibt wie bisher stehen. Nach dem Update leert das Plugin einmal die zurückbehaltenen Themen unter dem alten Namen (nicht, wenn dort der Zähler einer anderen Linie läuft). Wer den Namen in einem anderen Plugin (Abfahrts-Assistent, Marstek Venus, Dashboard) oder in Loxone eingetragen hat, trägt den neuen ein. Gemessen auf dem Arbeitsrechner; am Gerät nicht gemessen.
- Haben Sie unter „Bei Ankunft sofort abfragen“ eine Person oder einen Tag des BLE-Scanner NG gewählt, dessen Name sich mit dem BLE-Scanner NG 1.3.46 ändert (siehe dort), wählen Sie ihn neu.

## Neu in 1.1.48

- Die Kopfzeile zeigt jetzt die installierte Fassung in derselben Form wie alle Plugins (bisher über eine eigene Fassungsfunktion).

## Neu in 1.1.47

- **Geändert – Befehlsbrücke 1.0.3:** Während einer Aktualisierung legen Wächter und Start der Befehlsbrücke nichts mehr an. Bis 1.0.2 entstanden in der Lücke `befehle/`, die Optionsdateien und die Sperrdatei, bevor die Marke den Start abwies. Gemessen in einer Nachstellung auf dem Arbeitsrechner (WSL); am Gerät nicht gemessen.
- **Gemeinsames Sprachmodul 1.4.4:** Das Modul bringt einen gemeinsamen Weg mit, die Einstellungen der Sprachausgabe in der Konfiguration zu prüfen: unbekannte Einträge verwerfen, jeden ungültigen Eintrag einzeln nennen und alles mit denselben Sätzen melden. Dieses Plugin ruft diesen Weg nicht auf; an seinem Verhalten ändert sich dadurch nichts. Gemessen auf dem Arbeitsrechner: Abschrift byte-gleich mit der Stammfassung 1.4.4, Abschnitt [ANSAGE] der Sprachdateien um die drei Sätze dieses Wegs ergänzt und gleich der Textdatei 1.4.4 (317 Schlüssel), Syntax unter PHP 7.4 und 8.4; am Gerät nicht gemessen.

## Neu in 1.1.46

- **Einstellungen sichern und zurückspielen mit dem gemeinsamen Sicherungsmodul 1.2.11 statt 1.2.9:** Neu in 1.2.10 ist, dass ein leerer Wert auch in einem Teil der Sicherung, der nur aus einem einzelnen Wert besteht (etwa einem Zugangsschlüssel in einer eigenen Datei), einen gesetzten Wert nicht mehr überschreibt; er bleibt stehen und wird in der Meldung genannt. Dieses Plugin führt keinen solchen Teil; an seinem Verhalten ändert sich dadurch nichts. Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4 (3 Vorfassungen zurückgespielt). Am Gerät nicht gemessen.
- **Sicherungsmodul 1.2.11:** Wandelt ein Plugin beim Zurückspielen eine Sicherung aus einer Textdatei um, sagt die Meldung das jetzt mit einem gemeinsamen Satz, und Mängel darin werden in allen Plugins mit denselben Bezeichnungen genannt. Dieses Plugin wandelt keine Textdateien um; an seinem Verhalten ändert sich dadurch nichts. Gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4. Am Gerät nicht gemessen.

## Neu in 1.1.45

- **Verhalten geändert – Einstellungen sichern und zurückspielen mit dem gemeinsamen Sicherungsmodul 1.2.9 statt 1.2.2:**
  - Eine Sicherungsdatei, die ein Editor mit einer unsichtbaren Markierung am Anfang (UTF-8-BOM) gespeichert hat, wird jetzt gelesen wie ohne sie. Bis 1.1.44 wurde sie als nicht lesbare Sicherung abgewiesen.
  - Einträge der geltenden Einstellungen, die diese Fassung nicht kennt (etwa aus einer Bearbeitung von Hand), fallen beim Zurückspielen weiter weg, werden jetzt aber mit ihrem Namen genannt, nie mit ihrem Wert. Bis 1.1.44 fielen sie still weg.
  - Jede unbekannte Einstellung wird in der Meldung genau einmal genannt.
  - Die übrigen Neuerungen der Modulfassungen bis 1.2.9 betreffen Fähigkeiten, die dieses Plugin nicht nutzt; an ihm ändert sich dadurch nichts.
- **Knopf „Dokumentation“:** `plugin.cfg` nennt jetzt `WEBSITE=` mit diesem Repository; LoxBerry übernimmt die Adresse bei der Installation und zeigt sie in der Plugin-Verwaltung als Knopf.
- Sicherungen der früheren Fassungen werden weiter angenommen wie bisher; gemessen mit dem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, der über einen Webserver die echten Knöpfe drückt und 3 Vorfassungen zurückspielt. Am Gerät nicht gemessen.

## Neu in 1.1.44

- **Der Datenordner übersteht ein Update:** Bei jedem Update löscht LoxBerry den Datenordner des Plugins (`data/plugins/mgismart/`). Bis 1.1.43 brachte das Plugin davon nur die Ladevorgänge und die Mitschrift einer laufenden Ladung hinüber; verloren gingen unter anderem die Sperrzeiten und Merker der Ansage-Regeln (`ansage_regeln.json`) und die zuletzt gesprochenen Ansagen (`*_letzte.json`). Jetzt sichert `preupgrade.sh` über den gemeinsamen Baustein `upgrade_daten.sh` den ganzen Datenordner mit Unterordnern, Rechten und Zeitstempeln neben den Ordner (`data/plugins/mgismart.upgrade_daten/`, Ordner 0700) – ohne Sperr- und PID-Dateien und Sockets – und zählt die Kopie Datei für Datei gegen. `postinstall.sh` spielt als Erstes jede Datei zurück, die nach dem Update fehlt – vor allem anderen, was die Installation tut. Was die neue Fassung schon angelegt hat, wird nicht überschrieben; was davon nicht aus dem Archiv stammt, nennt das Installationsprotokoll mit Namen. Danach wird die Sicherung entfernt.
- **Verhalten geändert – lieber kein Update als ein leerer Datenordner:** Lässt sich der Datenordner nicht vollständig sichern (zu wenig Platz, fehlende Rechte, eine unlesbare Datei), meldet `preupgrade.sh` das mit `<FAIL>` und bricht die Aktualisierung ab; die bisherige Fassung bleibt mit ihrem Datenordner installiert.
- Eine Sicherung, die älter als eine Stunde ist, stammt nicht aus diesem Update; sie wird nicht eingespielt, bleibt liegen, und das Protokoll sagt es. Die Deinstallation räumt eine liegengebliebene Sicherung mit ab.
- Das Installationsprotokoll sagt bei der Mitschrift einer laufenden Ladung jetzt, dass sie zurück ist, statt von einer „neuen Mitschrift“ zu sprechen.
- Der Baustein `upgrade_daten.sh` (Fassung 1.0.0) ist gemeinsam; die übrigen Plugins dieser Reihe bekommen ihn byte-gleich mit ihrer nächsten Fassung. Gemessen mit einem nachgestellten Update-Lauf auf dem Arbeitsrechner (WSL, so aufgerufen wie vom LoxBerry-Installer) und am Gerät (LoxBerry 4.0, PHP 7.4, Aktualisierung von 1.1.43 am 14.11.2026): 9 Dateien gesichert, 7 zurückgespielt, 2 schon gleich, mit unveränderter Prüfsumme und ursprünglichem Zeitstempel.

## Neu in 1.1.43

- **Verhalten geändert – Einstellungen sichern und zurückspielen nach der gemeinsamen Vorlage:** Die Knöpfe im Reiter *Einstellungen* arbeiten jetzt mit demselben Sicherungsmodul wie die übrigen Plugins dieser Reihe. Für den Anwender ändert sich:
  - Die Sicherungsdatei trägt im Kopf das Kennzeichen des Plugins (`_plugin` = `LoxBerry-Plugin-MGiSmart`) und die Fassung (`_fassung`). Eine Datei eines anderen Plugins und eine Datei ohne Kennzeichen werden als Ganzes abgewiesen; es ändert sich dann nichts. Sicherungen dieses Plugins von 1.1.18 bis 1.1.42 tragen noch kein Kennzeichen; sie werden an ihrem Kopf `_hinweis` erkannt, deutsch wie englisch, und weiter angenommen, und die Meldung sagt das. Sicherungen von 1.1.5 bis 1.1.17 hatten gar keinen Kopf; sie lassen sich von einer fremden Datei nicht sicher unterscheiden und werden seit dieser Fassung abgewiesen (bis 1.1.42 wurden sie angenommen).
  - Eine Einstellung, die diese Fassung nicht kennt, wird nicht übernommen und mit ihrem Namen gemeldet, nie mit ihrem Wert – oben in der Datei und in den Blöcken (Benachrichtigungen, Sprachansagen, Ansageregeln, Ansageanlässe). Die übrigen Einstellungen werden zurückgespielt. Bis 1.1.42 wies ein unbekannter Name die ganze Datei ab.
  - Ein leerer Wert in der Sicherung überschreibt keinen bestehenden; der bisherige Wert bleibt, und die Meldung nennt den Namen. Bisher galt das nur für das Aktionstoken.
  - Nach dem Zurückspielen sagt die Meldung, was mit dem Dienst geschieht: Der Minutentakt liest die Einstellungen beim nächsten Lauf. Ändert die Sicherung iSMART- oder Broker-Zugang, Präfix, Fahrzeuge oder Kapazität, sagt sie außerdem, dass der Gateway-Container bis zum Neuanlegen im Reiter *Gateway einrichten* mit dem bisherigen Stand arbeitet. Angefasst wird er nicht. Die Abo-Datei des MQTT-Gateways folgt dem zurückgespielten Präfix.
- Unverändert: Eine Datei mit einem unzulässigen Wert ändert gar nichts, und alle Beanstandungen werden genannt. Aktionstoken, Broker- und iSMART-Zugang gehören in die Datei, die Sprechtoken nicht; die geltenden bleiben. Nach dem Zurückspielen zieht die Zweitschrift mit, die Datei wird zurückgelesen, und eine Abweichung wird gemeldet.
- **Verhalten geändert – Zurückspielen nur mit Haken:** Zwischen dem Feld für die Sicherungsdatei und dem Knopf „Einstellungen zurückspielen“ steht ein Haken „Ja, die geltenden Einstellungen durch die Sicherung ersetzen“, ab Werk aus. Ohne ihn wird die Datei nicht gelesen und nichts geändert, und die Meldung sagt es. Haken, Text und die Prüfung der hochgeladenen Datei (über das Formular gekommen, höchstens 256 KB) kommen aus dem gemeinsamen Sicherungsmodul 1.1.0 und sind in allen Plugins dieser Reihe gleich.
- **Gemeinsames Sicherungsmodul 1.2.0:** Das Modul kann jetzt, was einzelne Plugins dieser Reihe bisher selbst darum herum gebaut haben (Entscheidung „Einheitlichkeit“). Die Prüfung „die Datei trägt ein Sprechtoken“ liest den Block der Datei jetzt über das Modul statt über eine eigene Umgehung; am Verhalten ändert sich nichts.
- **Gemeinsames Sicherungsmodul 1.2.1:** Ein Vermerk, der nie aus einer Sicherungsdatei kommt (etwa, dass ein Sprechtoken aus einem Nachbar-Plugin übernommen wurde), behält beim Zurückspielen seinen geltenden Wert. An diesem Plugin ändert sich dadurch nichts; es setzte den Vermerk schon bisher selbst wieder ein.
- **Gemeinsames Sicherungsmodul 1.2.2:** Fehlt eine Einstellung in der Sicherung und setzt das Plugin ihren Wert nach einer eigenen Übergangsregel (etwa aus einer verwandten Einstellung derselben Sicherung), bleibt dieser Wert beim Zurückspielen, und die Meldung nennt ihn als nach einer Übergangsregel abgeleitet – nicht als Werkseinstellung und nicht als bisherigen Wert. An diesem Plugin ändert sich dadurch nichts.
- Gemessen mit einem Prüfstand auf dem Arbeitsrechner unter PHP 7.4 und 8.4, der über einen Webserver die echten Knöpfe drückt, mit den Sicherungen aller 38 Vorfassungen von 1.1.5 bis 1.1.42; am Gerät nicht gemessen.

## Neu in 1.1.42

- **Hilfe auf Deutsch mit Umlauten:** Die deutsche Hilfe stand bis 1.1.41 fast ganz in Umschrift („fuer“, „hoechstens“, „Aussentemperatur“); jetzt mit Umlauten und ß, ebenso zwei Texte der Oberfläche („Ladesäule“, „überschreibt“). Themen-, Datei- und Optionsnamen (`mg/befehl/aussentemp`, `befehlsbruecke.php --pruefen`, `<Praefix>`) bleiben, wie sie sind.
- **Webordner:** `/plugins/mgismart/` antwortet mit HTTP 403 statt mit einer Verzeichnisliste. Der Endpunkt `mg.php` ist davon nicht berührt.
- Sonst ändert sich nichts; insbesondere bleiben MQTT-Themen, Schlüssel und Namen in Loxone gleich. Gemessen unter PHP 7.4, 8.4 und 8.5; nicht am Gerät.

## Neu in 1.1.41

- **Konfiguration wird nach einem Update vervollständigt:** Fehlen in `mg.json` Einstellungen, die eine neuere Fassung mitbringt, trägt das Plugin sie jetzt einmal mit ihrer Vorgabe in die Datei ein, und zwar im Minutentakt (`bin/cron.php`), bevor die Konfiguration gelesen wird. Das Protokoll `mg.log` nennt in einer Zeile die Namen der ergänzten Einstellungen, nie ihre Werte. Bisher ergänzten Takt und Oberfläche fehlende Einstellungen nur beim Lesen; in die Datei kamen sie erst beim nächsten Speichern im Formular. Das Verhalten des Plugins ändert sich dadurch nicht, denn es arbeitete schon bisher mit denselben Vorgaben.
- Geschrieben werden die Werte so, wie sie in der Datei stehen, plus die fehlenden Vorgaben; Einstellungen, die das Plugin nicht kennt, bleiben stehen. Geschrieben wird nur, wenn etwas fehlt, mit denselben Rechten (0600) und mit der Zweitschrift wie beim Speichern. Eine fehlende Datei, eine beschädigte Datei oder eine Datei ohne Aktionstoken wird nicht angefasst – das bleibt Sache der Selbstheilung. Während eines Updates (Upgrade-Marke liegt) wird nichts geschrieben.
- Gemessen an einem nachgebauten LoxBerry-Baum unter PHP 7.4 und 8.4 (Prüfstand mit acht Fällen, darunter der Aufruf über `bin/cron.php`). Am Gerät ist das noch nicht gemessen.
- `endpunkt_ein` trägt das Vervollständigen nicht ein: den Übergang einer bestehenden Anlage setzt weiter allein die Aktualisierung, und ein hier festgeschriebenes „aus“ könnte eine spätere Aktualisierung nicht mehr berichtigen.
- Leere Objekte (`{}`) in der Datei bleiben beim Vervollständigen erhalten, auch verschachtelte und solche unter unbekannten Schlüsseln; sie werden dabei nicht mehr zu leeren Listen (`[]`). Das Speichern im Formular bleibt, wie es war.

## Neu in 1.1.40

- Gemeinsames Sprachmodul 1.4.3: Als LoxBerry-Wurzel aus `LBHOMEDIR` gilt für die Sprachausgabe nur noch ein Ordner mit `config/plugins`, `data/plugins` und `config/system/general.json`; bis 1.4.2 genügte `config/system`, und ein Prüfstand oder Rest mit diesem Ordner wurde wie ein LoxBerry gelesen. Auf einem LoxBerry ändert sich nichts.

## Neu in 1.1.39

- **Fehler behoben: Startzeit des Gateway-Containers.** Das Plugin liest sie aus `docker inspect`. Docker schreibt sie meist mit neun Nachkommastellen (`2026-11-07T21:46:20.707384631Z`), und PHP 7.4 – die Fassung von LoxBerry 3.0 bis 4.0 – kann das nicht lesen (PHP 8.4 schon). Am Gerät gemessen am 10.11.2026. Die Folgen: In den Reitern „Gateway einrichten“ und „Test“ stand „läuft seit unbekannt“; die Ampelzeile zur Anmeldung bei MG sagte in den ersten Minuten nach einem Start nicht „der Container läuft erst … s“; und die Anmeldezeilen aus der Startphase des Gateways wurden nie eigens gelesen – die Ampel sah nur die letzten 2000 Protokollzeilen. Fahrzeugdaten und Befehle waren nicht betroffen.

## Neu in 1.1.38

- Gemeinsames Sprachmodul 1.4.2: Wird eine Ansage bewusst nicht gesprochen (gerade eben schon gesagt, gesperrt oder Ruhezeit), steht das im Protokoll jetzt so – und nicht mehr als Fehler.

## Neu in 1.1.37

- Haus-Position: Unter dem Feld „Breitengrad des Hauses“ steht ein Link zu einer Karte (mapatlas.eu). Dort die Adresse eingeben und die Zahlen unter „Dezimalgrad“ kopieren. Beide Zahlen dürfen auch zusammen ins Feld „Breitengrad des Hauses“ kopiert werden („50.123, 8.456“, getrennt durch Komma, Semikolon, Schrägstrich oder Leerzeichen, Dezimalpunkt); das Plugin teilt sie beim Speichern auf, wenn das Feld Längengrad leer ist oder schon die zweite Zahl trägt. Eine einzelne Zahl mit Komma („51,3“) wird nicht aufgeteilt.

## Neu in 1.1.36

- **Update:** Scheitert die Sicherung oder die Marke, bricht das Update ab und die bisherige Fassung bleibt.
- **Formular:** Tafel- und HomePod-Felder gehören jetzt zu den Feldern, die eine Beanstandung im Formular mitführt und markiert. Ein beanstandeter Tafel- oder HomePod-Name bleibt zur Korrektur im Feld stehen.
- **Vorklimatisierung:** Akku-Grenze und „nur mit Kabel“ greifen jetzt auch nach einer gelungenen Vorklimatisierung am Vortag; wer beim Fensterbeginn nicht zu Hause ist, bekommt sie danach trotzdem, und `VORKLIMA=1` meldet nur noch, was wirklich gesendet wurde.

## Neu in 1.1.35

- Vor einem Download wird jeder offene Ausgabepuffer geleert: PHP-Warnungen oder Reste landen nicht mehr in der heruntergeladenen Datei.

## Neu in 1.1.34

* **Ansagen auch auf den offenen Dashboard-Tafeln, ab Werk an.** Mit Dashboard ab 0.9.40 und einer offenen Tafel kommt jede Ansage dieses Plugins auch dort an: Gong, Sprache und der Text groß. Ohne Dashboard oder ohne offene Tafel wird das Ziel ohne Fehler übergangen. Ausschalten: Reiter *Einstellungen*, Haken „Auch auf offenen Dashboard-Tafeln ansagen“; ein gespeichertes Aus bleibt. Es gelten dieselben Regeln wie für die Lautsprecher.
* **Berichtigt:** Die Bausteinliste im Reiter *Einbindung* folgt wieder dem Musterprojekt: Die Zeilen #36 bis #43 stehen richtig, und #34/#35 fehlen nicht mehr.
* **Bild im Reiter *Einbindung* neu:** Es zeigt jetzt den Schalter „Ansagen aus“ und die übrigen Bausteine ab #34. Die Anordnung der Bausteine ist noch vorläufig und kann vom Musterprojekt zum Herunterladen abweichen.
* **Gemeinsame Sprachausgabe 1.4.0.** Einstellungen und ein gespeichertes Aus bleiben, wie sie sind; am Gerät ist nichts einzurichten.

## Neu in 1.1.33

Diese Fassung baut auf 1.1.32 auf, die als Probe am Gerät lief, aber nie veröffentlicht wurde; **sie bringt also auch alles aus 1.1.32 mit** (Abschnitt darunter).

* **Alter Stand gilt nicht mehr:** Ist der letzte Stand des Fahrzeugs älter als 6 Stunden oder unbekannt, stehen unter `haus/fahrzeug/<name>/` alle Werte auf `-`. Der `zaehler` läuft weiter: Er sagt, dass das Plugin läuft, nicht, dass die Werte stimmen. Die übrigen MQTT-Themen und die Kabel-Warnung (bis 12 Stunden) bleiben, wie sie sind.
* **Fremder Zähler:** Einmal je Stunde hört das Plugin eine Minute lang auf die eigenen `…/zaehler`. Kommt dort ein Wert, der nicht der eigene sein kann, sendet noch eine andere Linie unter demselben Namen. Der Reiter *Test* warnt, das Protokoll nennt es einmal.
* **Fremdes bleibt stehen:** Deinstallation, Haken aus und ein geänderter Name räumen einen solchen Namen nicht ab. Die Deinstallation hört dafür selbst bis 62 Sekunden, aber nur, wenn überhaupt etwas dasteht; ihre Frist für diesen Schritt steigt von 90 auf 120 Sekunden. Der Minutenlauf hält sich an das Ergebnis des Stundenlaufs: Ändert sich der Name vor dem ersten Stundenlauf, wird noch abgeräumt.
* **Frist:** Ein hängendes `mosquitto_pub` der Sammelthemen wird nach 30 Sekunden beendet.

Geprüft mit echtem SDK im Minutenlauf, Fahrzeug- und Broker-Attrappe; an einem Fahrzeug und am Gerät nicht gemessen.

## Neu in 1.1.32

Pflegefassung: Ein Hilfsprogramm, das nicht mehr reagiert, wird beim Melden und beim Docker-Aufruf nach einer festen Frist hart beendet. Bisher konnte der Aufrufer daran stehen bleiben.
Der Leser der Haus-Themen hat jetzt auch beim Lesen eines Pakets eine feste Frist. Werte, Themen und Ansagen bleiben, wie sie sind.


## Neu in 1.1.31: Das Plugin spricht – ab Werk an

**Ab dieser Fassung sagt das Plugin Ereignisse über Ihre Lautsprecher an, auch nach einem Update, ohne dass Sie etwas
einschalten.** Das gilt, sobald auf diesem LoxBerry ein Lautsprecher dafür bereitsteht (Punkt „Wohin“).

**Ausschalten:** Reiter *Einstellungen*, Abschnitt *Sprachansagen*, Ausgabeart **„aus“** wählen und speichern. Das bleibt aus,
auch nach jedem weiteren Update. Einzelne Ereignisse schalten Sie darunter mit ihrem Haken ab.

### Sprachansagen

**Was angesagt wird**, jedes mit eigenem Haken, getrennt von den Benachrichtigungen:

* das Auto steht seit 10 Minuten unverschlossen (nicht während der Fahrt, einmal je Mal),
* das Ladeziel ist erreicht,
* die Ladung ist beendet,
* die Ladung wurde abgebrochen (sie endete mehr als einen Prozentpunkt unter dem Ladeziel),
* ein Fenster steht offen,
* ein Befehl ans Auto ist fehlgeschlagen,
* das Auto steht zu Hause ohne Kabel und der Akku ist niedrig (siehe „Kabel vergessen“).

Kabel ein oder ab wird nicht angesagt; das bleibt eine Benachrichtigung.

**Wohin.** Ab Werk an drei Ziele zugleich: Loxone Music Server, Google-Lautsprecher über *Chromecast4lox* und Amazon Echo über
*Alexa-NG*. Ein Ziel, das nicht bereitsteht, wird übergangen; das ist kein Fehler und steht nicht im Protokoll. Der Reiter
*Test* nennt, welches Ziel spricht und was den anderen fehlt.

* **Music Server:** Tragen Sie dessen Adresse ein. Ohne Adresse wird er übergangen.
* **Chromecast4lox:** Dort muss die *Sprachausgabe für andere Plugins* eingeschaltet sein, mit Sprechtoken und Standardgerät.
* **Alexa-NG:** Es muss angemeldet sein und ein Standardgerät haben.
* **Das Sprechtoken** müssen Sie nicht abschreiben. Ist das Feld leer, übernimmt das Plugin es aus dem anderen Plugin auf diesem LoxBerry und
  speichert es in seiner Konfiguration (Dateirechte 0600). Ändert es sich dort, zieht das Plugin es nach. Ein von Hand eingetragenes Token bleibt, wie
  es ist. Ist bei Chromecast4lox die Sprachausgabe für andere Plugins aus, wird nichts übernommen und das Übernommene nicht benutzt. In „Einstellungen
  sichern“ steht ein Sprechtoken nie; beim Zurückspielen bleibt das geltende. Es steht in keinem Protokoll.

Bis zu sechs Ziele sind möglich, je mit eigener Lautstärke. Gesprochen wird in einem eigenen Vorgang; der Minutenlauf wartet nicht
auf Lautsprecher.

**Wann nicht:**

* **Nachtruhe**, ab Werk 22 bis 7 Uhr: Die Ansage entfällt, wird nicht nachgeholt und steht im Protokoll. Keine Ansage dieses
  Plugins gilt als dringend.
* **Dieselbe Ansage** höchstens einmal in 30 Minuten, je Ereignis und Fahrzeug (einstellbar, 5 bis 240 Minuten).
* **Schalter „Ansagen aus“ in Loxone:** Solange das MQTT-Thema `haus/ansage/ruhe` retained auf `1` steht, schweigen alle Plugins des
  Hauses, die ihn kennen, auch mit Dringendem. Fehlt der Wert oder der Broker, wird gesprochen. Die Bausteine stehen im Reiter
  *Einbindung in Loxone*, Seite *MGiSmart*, Zeilen 34 bis 41. Der Schalter gehört nur einmal ins Projekt.
* **Anwesenheit** spielt keine Rolle.

Die **Testansage** im Reiter *Test* spricht immer, auch nachts und mit gesetztem Schalter.

Berichtigt: Trafen in einem Minutenlauf mehrere Ereignisse zusammen, ging bis 1.1.30 nur eines als Meldung hinaus. Jetzt stehen alle
in der Meldung. Der Leser der Haus-Themen beendet einen hängenden `mosquitto_sub` nach höchstens 2 Sekunden hart, statt stundenlang zu warten. `?selftest=0` und `?selftest=` gelten nicht mehr als Selbsttest. Ist `cron.err` nicht schreibbar, läuft der Minutenlauf weiter (bis 1.1.30 startete er nicht, ohne Spur);
lässt sich die Sperrdatei nicht öffnen, steht das einmal je Stunde im Protokoll.

Berichtigt: Unter PHP 7.4 ohne UTF-8 (`LANG=C`, so startet Apache) strich `escapeshellarg()` Umlaute und den Halbgeviertstrich aus dem, was an `mosquitto_pub` ging. Der Reiter *Test* zeigte deshalb bei „Kommt bei der Veröffentlichung an, was hineingegeben wurde?“ rot, sobald ein Wert solche Zeichen trug (der Ladeplan: `22:00–06:00`). Die Veröffentlichung selbst läuft im Minutenlauf und blieb unter `LANG=C.UTF-8` richtig; verstümmelt wurden Themen mit einem Umlaut in der iSMART-Anmeldung, wenn ein Befehl über `mg.php` oder eine Befehlsbrücke ohne UTF-8 ging, und jeder Text auf einem LoxBerry, dessen Cron keine UTF-8-Locale hat. Thema und Wert gehen jetzt Byte für Byte durch `mg_shell_arg()`; die Prüfzeile prüft zusätzlich immer einen Wert mit „–“ und „ü“.

### Kabel vergessen

Steht das Auto zu Hause, steckt das Kabel nicht und liegt der Akku unter 30 % (einstellbar), meldet sich das Plugin ab 20:00 Uhr (einstellbar)
oder wenn laut `haus/abfahrt` eine Abfahrt naht (ab Werk binnen 60 Minuten, wirkt nur mit dem Haken „Minuten bis zur Abfahrt aus dem Haus-Thema“).
Wege, jeder mit eigenem Haken im Reiter *Einstellungen*: Ansage und Benachrichtigung ab Werk an, SignalBot ab Werk aus.

* **Höchstens einmal** je Standzeit und je Kalendertag. Die Standzeit endet, wenn das Auto wegfährt oder das Kabel steckt.
* **Nur mit frischem Stand:** Der Fahrzeugstand darf höchstens 12 Stunden alt sein. Ist etwas unbekannt (Heimzone nicht eingetragen, Kabel, Akku), bleibt es still.
* **In der Nachtruhe** meldet sich das Plugin auf keinem der Wege und verbraucht dabei nichts. Wurde das Auto spät abgestellt, kommt die Warnung am Morgen, wenn die
  Nachtruhe endet und das Kabel noch fehlt.

### Vorklimatisierung: Mindest-Akku

Liegt der Akku unter 20 % (einstellbar, 0 = keine Grenze), unterbleibt die Vorklimatisierung dieser Abfahrt. Das Feld `VORKLIMA` zeigt **5**, kein Versuch wird verbraucht.
Mit dem Haken „nur mit gestecktem Kabel“ (ab Werk aus) zeigt es **6**, wenn das Kabel nicht steckt. Ist der Akkustand oder das Kabel unbekannt, klimatisiert das Plugin wie bisher.
Ein schon begonnener Ablauf wird nicht abgebrochen.

### Sammelthemen `haus/fahrzeug/<name>/…`

Ab Werk an (Reiter *MQTT*, abschaltbar): `soc`, `reichweite_km`, `kabel`, `laedt`, `zuhause` retained, ohne Aussage `-`; dazu `zaehler` (0…999 je Minutenlauf, nie retained). So lesen
andere Plugins und Loxone ein Fahrzeug, gleich welcher Marke. `<name>` ist der Fahrzeugname nach der Namensregel. Es geht kein Standort hinaus, nur 0/1 für „zu Hause“.
Ausschalten und Deinstallation räumen die Themen mit Rücklesen ab.

## Neu in 1.1.30

Ein zweiter Programmierer hat das Plugin durchgesehen. Jede seiner Aussagen ist am Code nachgemessen; die
zutreffenden sind behoben:

* **Die Vorklimatisierung prüft jetzt nach.** Bisher galt „Befehl abgesetzt, Ergebnis unbekannt“ schon als
  Erfolg – der vorgesehene zweite Versuch kam deshalb fast nie. Jetzt ist eine Abfahrt erst erledigt, wenn das
  Gateway den Befehl bestätigt oder der frische Fahrzeugstand (höchstens 10 Minuten alt) das Klima an zeigt.
  Sonst fragt das Plugin nach zwei Minuten einmal ab und schaltet nur dann noch ein zweites Mal ein. Es bleibt
  bei höchstens zwei „Klima ein“ je Abfahrt.
* **Während eines Updates ruht der Minutenlauf.** Solange die Update-Marke liegt (höchstens eine Stunde), zählt
  er nur den Zähler weiter und sendet das Lebenszeichen `mg/status/ts` und `mg/status/zaehler`. Er heilt keine
  Konfiguration, startet keinen Leser der Haus-Themen und schickt nichts ans Auto. Damit geht die Mitschrift
  einer laufenden Ladung (Ladekosten) bei einem Update nicht mehr verloren.
* **Reiter Einstellungen, Ankunft:** Nach einer Beanstandung stehen Art und Quelle wieder so da, wie sie
  eingetippt waren, und rot umrandet ist nur die fehlerhafte Zeile – bisher waren es alle.
* **Neues Kennwort und „löschen“ zugleich** (Broker-Kennwort im Reiter MQTT, iSMART-Kennwort im Reiter Gateway)
  wird abgewiesen statt still gelöscht. Bitte nur eines von beiden.
* **`mg.php?refresh=1`** antwortet bei gescheitertem Einlesen mit HTTP 503 (wie `?cmd` mit 409/503). Die
  gewöhnliche Statuszeile bleibt bei HTTP 200 mit `OK=0`.
* **Update:** Der HTTP-Endpunkt bleibt nur bei einer *eingerichteten* Anlage offen; eine nie eingerichtete wird
  wie eine Neuinstallation behandelt (Endpunkt aus, Haken im Reiter MQTT). Fehlt die Zweitschrift neben dem
  Konfigordner, legt das Update sie an. Die Mitschrift laufender Ladungen wird auch für Fahrzeug 10 und mehr
  gesichert.
* **Deinstallation:** Sie wartet einen laufenden Minutenlauf ab (höchstens 30 s) und beendet auch den Leser der
  Haus-Themen. Eigene Abrufe erkennt sie an Benutzer und Zugangsordner des Plugins, nicht mehr am Thema.
* **Protokoll:** Zeilen der Befehlsbrücke trugen „Befehlsbruecke:“ doppelt, jetzt einmal.
* Kleinigkeiten: `bin/befehle_zuordnung.php` lädt die Bibliothek wie `bin/cron.php` nur aus der eigenen Lage;
  `bin/mg_notify.php` erkennt die LoxBerry-Wurzel wie die Bibliothek (mit `general.json`); die Hilfe zur
  Vorklimatisierung nennt kein überholtes „entfällt mit 1.1.29“ mehr.

Geprüft und **nicht** geändert, weil es so richtig ist: der Kachelname der Befehlsbrücke ist absichtlich ein
Sprachschlüssel (`BEFEHL.K_…`, so in allen Linien); `mg/status/…` liegt nie behalten im Broker und gilt deshalb
nie als verwaist; die Zwischenstände der Automatik (`vorher*.json`, `automatik.json`) liegen unter `/tmp` und
überstehen ein Update ohnehin.

## Neu in 1.1.29

Bilder der Einbindung erneuert: Alle vier Seitenbilder zeigen jetzt die Musterprojekt-Seiten der Hausform von 1.1.28 (MQTT-Gateway V2 und Befehlsbrücke); in 1.1.28 standen noch die Bilder der HTTP-Vorlagen. Die Seite „MGiSmart Fahrzeug“ ist dazu neu angeordnet. Sonst keine Änderung gegen 1.1.28.

## Neu in 1.1.28

Erste Fassung dieser Linie auf dem **MQTT-Gateway V2** und der gemeinsamen **Befehlsbrücke 1.0.2**.

* **Wer die HTTP-Vorlagen nutzt, ändert nichts.** Beim Update bleibt der Endpunkt `mg.php` offen (`endpunkt_ein` = 1),
  Adressen und Merkwort bleiben gültig. Eine Neuinstallation hat ihn bis auf `?selftest` gesperrt (Reiter MQTT).
* **Wer auf Gateway V2 umsteigt**, hakt die Datenpunkte aus der Tabelle im Reiter „Einbindung in Loxone“ an
  (Namen wie `mg_1_soc`; Noncached für `mg_1_ok`, `mg_status_zaehler`, `mg_status_ok`, `mg_status_befehle`,
  `mg_gateway_anmeldung`) und importiert die **Vorlage Befehle über MQTT** (Ausgang „MG MQTT-Befehle“,
  `/dev/udp/<loxberry>/11884`). Der Reiter Test zählt nach, ob alle Haken stehen. Neu ist `mg/status/ok`.
* **Befehle über MQTT** (`mg/befehl/<name>`, Fahrzeug 2–9 `mg/befehl/<n>/<name>`, Quittung unter `…/quittung`):
  Haken „Befehle über MQTT annehmen“, ab Werk aus. Eingreifende Befehle – Auto finden, Ver- und **Entriegeln**,
  **Kofferraum öffnen** – nur mit dem zweiten Haken „Eingreifende Befehle über MQTT annehmen“ **und**
  „Eingreifende Befehle erlauben“. **Der UDP-Eingang 11884 ist im Heimnetz ohne Anmeldung erreichbar**; Schutz
  sind allein diese Haken. Dazu `mg/befehl/aussentemp` (Außentemperatur aus Loxone, gilt 30 min).
* **Haus-Themen** (je eigener Haken, ab Werk aus): `haus/abfahrt` für die Vorklimatisierung (statt `termin.php`, das
  nur noch Rückfall ist und mit 1.1.29 entfällt), `haus/anwesenheit` (Vorklimatisierung nur, wenn jemand zu Hause
  ist; bei Ankunft einmal abfragen, höchstens alle 30 min), `haus/strompreis` (Ladekosten). Ein abgekoppelter Leser
  wartet bis zu 65 s; schweigt eine Quelle 120 s, gilt das bisherige Verhalten.
* **Ladekosten je Ladung** zu Hause: Netzenergie, Ø Preis, Kosten (Endpreis ohne Grundpreis, nie geschätzt), auch als
  `mg/<n>/ladung_kosten|ladung_kwh|ladung_preis` und HTTP-Felder `LKOSTEN`, `LKWH`, `LPREIS` (hinten in der Zeile laden).
* **Vorklimatisierung**: höchstens drei Versuche je Abfahrt (Senden, vor dem zweiten Senden einmal Abfragen, Senden),
  danach eine LoxBerry-Benachrichtigung; wahlweise nur bei Kälte oder Hitze. Neues Feld `VORKLIMA` / `mg/<n>/vorklima`.
* **Behoben:** „Zielzustand liegt schon an“ gilt nur noch bei einem Fahrzeugstand bis 10 min (sonst wird gesendet);
  mehrzeilige Ladepläne und Fehlermeldungen des Gateways werden ganz gelesen und lesbar gezeigt; das Ergebnis eines
  Befehls kommt aus `…/result` des Gateways; der Reiter Test lädt neu; nur ein Minutenlauf zugleich (`cron.lock`);
  ein unbekannter Schalter von `cron.php` endet mit Rückgabe 2; `bin/healthcheck title` antwortet als JSON;
  `php-mbstring` in `dpkg/apt`.
* **Die kWh-Spalte im Reiter Ladungen heißt jetzt „Akku am Ende“** – sie war immer der Akkuinhalt am Ladeende.
* Die freie **Ladeempfehlung** bleibt ab Werk aus; regelt die Wallbox schon nach Überschuss, bitte aus lassen.

## Neu in 1.1.27

Textnachzug zum Musterprojekt, Reiter **Einbindung in Loxone**, Seite „MGiSmart Laden“: Spotpreis aWATTar liefert die
Werte jetzt über MQTT. Nr. 26 ist deshalb ein Virtueller Eingang `spot_awattar_rank` (bisher Virtueller HTTP-Eingang-Befehl
`SPOT_RANK` aus der Vorlage „Spotpreis aWATTar“): Virtuellen Eingang mit dem Namen aus der Namenstabelle im Reiter ‚Einbindung in Loxone‘ des Plugins Spotpreis aWATTar (ab 1.2.38) anlegen.
Kasten, Hinweise und Bild der Seite sind nachgezogen. Das Plugin selbst und seine Vorlagen sind unverändert.

## Neu in 1.1.26

Einbindung in Loxone in Vollausstattung: vier Seiten aus dem LoxBerry-Plugins Musterprojekt mit vier Bildern
und je einer Schritt-für-Schritt-Anleitung („So übernehmen Sie diese Seite“). Sie ersetzen die eine
Baustein-Liste mit 17 Zeilen.

* **Seite „MGiSmart“** (33 Zeilen): Störung aus „keine frischen Daten“ (MG_OK) ODER „Lebenszeichen fehlt“
  (Analogwertvalidierung am neuen Laufzähler ZAEHLER, Tmc 900 s) mit 600 s Bestätigung und „Meldung Auto gestört
  (MG)“; Ladestand niedrig oder Reichweite gering, nur ohne Ladekabel; Ladung beendet; zwei Status.
* **Seite „MGiSmart Laden“** (36 Zeilen): Ziel-Ladestand, Ladestrom, Batterieheizung, Laden nach Empfehlung aus
  dem Spotpreis-Plugin (Rang ≤ 4, nur zu Hause, ab Werk aus) oder von Hand, zwei Status.
* **Seite „MGiSmart Klima und Befehle“** (35 Zeilen): Zieltemperatur-Regler, Klima jetzt, Vorklimatisieren Mo–Fr
  06:40–07:00 per Schaltuhr nur bei Anwesenheit, Klima aus, nur vorn, nur lüften, Scheiben- und Sitzheizung,
  Jetzt abrufen; zwei Status.
* **Seite „MGiSmart Fahrzeug“** (36 Zeilen): Fahrzeug offen (nur abgestellt mit gültigen Daten), Reifendruck
  niedrig, drei Status.
* **Berichtigt – wer nach der bisherigen Liste gebaut hat, bitte ansehen:** Schwellwertschalter an MG_LAEDT und
  MG_STECKER waren überflüssig (Impuls je Abfrage); „Ladestand niedrig“ direkt am SOC zählte -1 als niedrig;
  „Fahrzeugdaten veraltet“ an FZALTER meldete ein schlafendes Auto und nie einen stehenden LoxBerry; das UND
  „Sparladen möglich“ hatte drei Eingänge, „Laden stoppen“ eine Quelle ohne Baustein.
* **Neues Feld ZAEHLER** (hinten in allen vier Zeilen, Suchtext `\i;ZAEHLER=\i\v`): Laufzähler 0 bis 999, eins
  weiter je Minutenlauf des Plugins, -1 = seit dem Start noch kein Lauf – das Lebenszeichen der HTTP-Zeile
  (bei 300 s Abfrage je Abruf +5). Kein bestehender Suchtext ändert sich. Wer ZAEHLER nutzen will, legt den
  Befehl von Hand an (ein Neuimport legt alle Eingänge doppelt an). Derselbe Zähler speist jetzt `status/zaehler`,
  das damit auch ohne eigene Veröffentlichung weiterzählt (hinaus geht es weiter nur mit ihr); kein neues Thema.
* **Behoben – Eingangsvorlage:** der Behälter hieß „1 = Stecker an Ladesäule (Gesamt)“ statt „MG 1 (Gesamt)“
  (der Fahrzeugname wurde in der Feldschleife überschrieben). Ein schon importierter Behälter lässt sich in
  Loxone Config einfach umbenennen.
* **Befehlsvorlage (nur bei neuem Import):** „Standklima einschalten“ hat keinen Aus-Befehl mehr –
  „Standklima ausschalten“ ist ein eigener Ausgang (sonst schaltete das Loslassen einer Taste oder das Ende einer
  Schaltuhr das Klima sofort wieder ab). Analoge Befehle senden `<v.0>` statt `<v>`. Wer die alte Vorlage
  importiert hat, ändert die Befehle von Hand oder importiert neu; der Endpunkt ist unverändert.
* **Titel fest deutsch:** Behälter („<Name> (Gesamt)“, „<Name> (Steuerbefehle)“) und Befehle („MG …“) heißen
  auch in der englischen Oberfläche deutsch wie im Musterprojekt; die Kommentare sind übersetzt (Befehle:
  Befehlstext statt MQTT-Thema). Nur Neuimporte sind betroffen.
* Reiter Einbindung: Schritt 1 nennt den Weg des Musterprojekts (HTTP-Zeile „Gesamt“), Schritt 5 `<v.0>` und
  den eigenen Klima-Aus-Befehl, Schritt 6 die Ausfallerkennung am Laufzähler, Spaltenkopf „Name“.
* Dienst und Endpunkt sonst unverändert. Gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät und nicht an
  einem Fahrzeug angesehen.

## Neu in 1.1.25

Baustein-Liste in der Schreibweise des Leitungswerkzeugs.

* **Baustein-Liste (Reiter Einbindung in Loxone, Schritt 7):** Die Spalte „Eingänge verbinden mit“
  nennt die Quellen in fester Form: `Ausgang von #8` statt „Ausgang von 8“, `I1 = #13, I2 = #17`
  statt „Ausgang von 13 und 17“, am UND #8 `I1 = #3, I2 = #7, I3 = die günstige Stunde bzw. der
  PV-Überschuss`, am Statusbaustein `I1 = MG_SOC, I2 = MG_REICHWEITE` statt „I1 → …“.
  Gleiche Bausteine, gleiche Verbindungen.
* Nur Oberfläche; gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

## Neu in 1.1.24

Kopf wie alle Hausplugins: Statusübersicht über den Reitern, Zusammenfassung oben im ersten Reiter.

* **Statusübersicht über den Reitern** als Tabelle: Takt, Gateway-Container, Alter der Werte und Zahl der
  Fahrzeuge – aus demselben Befund wie Reiter *Gateway einrichten*, Reiter *Test* und Healthcheck, ohne
  neue Messung beim Seitenaufbau.
* **Zusammenfassung** des Plugins in einem grünen Kasten oben im Reiter Einstellungen.
* Nur Oberfläche; gerendert unter PHP 7.4, 8.4 und 8.5, nicht am Gerät angesehen.

**In Loxone:** nichts zu tun.

## Neu in 1.1.23

Die Ampel „Anmeldung bei MG“ liest jetzt das Protokoll des Gateways (Verbesserungsliste MGiSmart-b1). Die
Zeilen einer gelungenen Anmeldung sind am 02.10.2026 an einem LoxBerry gemessen. Der neue Weg ist an einer
Docker-Attrappe unter PHP 8.3 (WSL) gemessen, die Auswertung der Zeilen unter PHP 7.4 und 8.5; nicht am Gerät.

* **Anmeldung bei MG aus dem Protokoll.** Das Plugin liest das Protokoll des eigenen Gateway-Containers
  (`docker logs`, die letzten 2000 Zeilen und die ersten 15 Minuten nach dem Start). Entscheidend ist die jüngste
  der Zeilen `Logging in to SAIC API` und `Logged in as`:
  - grün mit Datum und Uhrzeit der letzten Anmeldung, wenn auf den Versuch die Erfolgszeile folgt;
  - gelb „Anmeldung läuft“, wenn nach 2 Minuten noch keine Erfolgszeile folgt, vorher grau;
  - steht keine der beiden Zeilen im Protokoll, urteilt die Ampel wie bisher über die Themen `account/lastLogin`
    und `account/lastLoginError`; meldet das Gateway dort nichts, bleibt sie grau.
* **Ein schlafendes Auto ist kein Anmeldefehler.** Meldet das Gateway beim Statusabruf `return code: 4` („The
  remote control instruction failed“), steht unter der Ampel ein eigener Hinweis „Fahrzeug nicht erreichbar
  (schläft?)“ mit Anzahl und Zeitpunkt. Die Zeile „Anmeldung bei MG“ bleibt davon unberührt.
* **Misslungene Anmeldung: ungemessen.** Wie das Gateway eine misslungene Anmeldung schreibt, ist am Gerät noch
  nicht belegt. Eine Zeile mit `login` und `fail` oder `error` zeigt die Ampel deshalb nur gelb als „vermutlich
  gescheitert“, nicht rot. Rot bleibt es wie seit 1.1.19, wenn das Gateway unter `account/lastLoginError` einen
  jüngeren Fehler meldet.
* **Keine E-Mail in der Ampel.** Die Zeile „Logged in as“ trägt die iSMART-E-Mail. Das Plugin wertet nur
  Zeitpunkte aus; es speichert und zeigt keine Protokollzeile. Auch der grüne Satz „Themen … liegen vor“ nennt die
  E-Mail nicht mehr.
* Unverändert bleiben das MQTT-Thema `gateway/anmeldung`, der Healthcheck und im Reiter *Test* die Zeile aus den
  Gateway-Themen; die Ampelzeile im Reiter *Test* folgt der Ampel.

**In Loxone:** nichts zu tun.

## Neu in 1.1.19

**Ein falsches MG-Kennwort ist jetzt zu sehen.** Das Gateway meldet den
Zeitpunkt der letzten Anmeldung bei MG und den letzten Anmeldefehler. Ist der
Fehler jünger, zeigt die Ampel im Reiter *Gateway einrichten* rot „Anmeldung
bei MG gescheitert“ mit Zeitpunkt und Text und springt auf Knopfdruck zum
Formular für E-Mail und Kennwort. Bisher erschien ein falsches Kennwort nur als
„es kommt nichts an“. Meldet das Gateway nichts dazu, ist die Zeile grau.
Dieselbe Aussage steht im Reiter *Test* und geht als `gateway/anmeldung`
(1, 0 oder `-`) über MQTT hinaus — flüchtig, weil es eine Aussage des Gateways
über sich selbst ist.

**LoxBerry-Healthcheck.** `bin/healthcheck` meldet Takt, Broker, Container,
Anmeldung bei MG und die Frische der Werte — aus derselben Prüfung wie die
Ampel. Geurteilt wird über das Alter der Werte, nicht über einen einzelnen
Abruf; ein schlafendes Auto ist kein Fehler des Plugins.

**Gateway-Abbild aktualisieren.** Ein Knopf holt das Abbild des Gateways neu.
Ist es dasselbe, heißt es „schon aktuell“; sonst wird der eigene Container mit
denselben Einstellungen neu angelegt. Der Vorgang läuft im Hintergrund; die
Ampel zeigt Fassung und Abbild des laufenden Gateways. Container ohne das Label
des Plugins werden nie angefasst.

Gemessen an Attrappen für Broker und docker; an einem echten Gateway ist die
Form der Anmeldethemen noch nicht nachgesehen.

## Neu in 1.1.18

Durchgang vom 29./30.09.2026 mit vier Prüfern (Code, Oberfläche, Installer,
MQTT). Anlass war ein LoxBerry, auf dem nichts ankam: „keine Werte empfangen
(rc=5)“. Zwei Ursachen, beide nachgestellt: Das Plugin las die Broker-Daten
des LoxBerry nie, und es gab keinen Gateway-Container. Befunde mit Datei:Zeile:
`Pruefung-Durchgang-2026-09-29/MGiSmart_BEFUNDE_UND_VERBESSERUNGEN.md`.

**Gateway per Knopf.** Der Reiter *Gateway einrichten* legt den
SAIC-MQTT-Gateway-Container selbst an. Einzutragen sind nur die iSMART-E-Mail
und das Kennwort, dann *Gateway anlegen und starten*.

* **Anlegen:** Das Plugin legt den Container mit `--network host` an und
  setzt die Broker-Daten des LoxBerry ein. Der Container trägt die Labels
  `de.loxberry.plugin.folder`/`de.loxberry.plugin.name` und heißt
  `lb-<ordner>-saic-gateway`. Beim ersten Mal lädt Docker das Programm aus
  dem Internet; das läuft im Hintergrund.
* **Ampel:** Sie zeigt „Container läuft“, „Anmeldung bei MG“ und „Werte
  kommen“, dazu Knöpfe für Neustart, Protokoll und Entfernen (mit Häkchen).
* **Eigener Container:** Das Plugin fasst nur den eigenen, gekennzeichneten
  Container an, nie einen von Hand betriebenen, auch nicht bei gleichem Namen.
* **Deinstallation:** Sie entfernt den eigenen Container und räumt danach
  seine Themen ab.
* **Kennwort:** Das Kennwort geht über eine Umgebungsdatei (0600) an Docker,
  die gleich danach gelöscht wird, und steht nie auf einer Befehlszeile.
  **Docker bewahrt es trotzdem in der Container-Beschreibung auf**
  (`docker inspect`); wer zur Gruppe `docker` gehört, kann es lesen.
* **Adresse:** `SAIC_REST_URI` setzt das Plugin nicht mehr; es gilt die
  Vorgabe des Gateways. Der alte Befehl zum Abtippen nannte `gateway-sm-eu`
  statt `gateway-mg-eu`.
* **Grenze:** Nur mit einer Attrappe von Docker gemessen. Der erste echte
  Lauf an einem LoxBerry steht aus.

**Broker.** Ohne eigene Angaben nimmt das Plugin Adresse, Benutzer und Kennwort
des LoxBerry-Brokers (`general.json`). Eigene Angaben gelten, sobald ein
Benutzer eingetragen ist oder der Broker auf einem anderen Rechner liegt. Die
Oberfläche zeigt, welche Angaben gelten.

**Klare Sätze statt „rc=…“.** Abgewiesene Anmeldung, nicht erreichbarer Broker
und „angemeldet, aber es kommt nichts – läuft der Gateway-Container?“ sind
jetzt unterscheidbar, im Reiter Test und beim Einlesen. Vorher las das Plugin
die Fehlerzeile von `mosquitto_sub` als Thema.

**Endpunkt und MQTT**

* `OK=0`, wenn die Momentaufnahme älter als 3 Minuten ist oder der Letzte
  Wille des Gateways „offline“ sagt. Vorher stand `OK=1` bei beliebig alten
  Werten.
* Lebenszeichen `status/ts` und `status/zaehler` (flüchtig). Bei einem
  Lesefehler geht `ok 0` hinaus.
* Retained Texte ohne Aussage gehen als `-` hinaus, nicht als Altwert.
* `batterie12v` und `reifen_*` sind Messwerte und gehen flüchtig hinaus; die
  alten retained Werte räumt das Plugin einmal ab.
* Beim Präfixwechsel räumt es die Themen des alten Präfixes ab. Vorher räumte
  es das neue ab.
* Die Abodatei `mqtt_subscriptions.cfg` führt das Plugin selbst.

**Sicherung und Oberfläche**

* Beim Zurückspielen wird jeder Wert geprüft. Bis 1.1.17 legte eine Sicherung
  mit `vins: [["x"]]` unter PHP 8.x Oberfläche und Endpunkt dauerhaft lahm,
  und `token=Array` wurde angenommen.
* Jedes Absenden endet mit einer Umleitung. F5 wiederholt nichts mehr, auch
  keinen Fahrzeugbefehl.
* Falsche Eingaben werden abgewiesen und benannt, statt still verbogen zu
  werden.

**Installation**

* Eine Neuinstallation spielt die Zweitschrift einer früheren Installation
  nicht mehr ein, sondern legt sie nach `.alt` (`preinstall.sh`).
* `cron.err` zeigt, wenn der Minutentakt nicht arbeiten kann.

## Was 1.1.22 behebt

Gleicher Zustand wird nicht wiederholt (Verbesserungsliste MGiSmart-k1, X-7).
Gemessen am ganzen
Endpunkt unter PHP 8.3 (WSL, `mosquitto_pub`-Attrappe); unter PHP 7.4 und 8.5 (Windows) nur die Kennzeichen und der
Merker-Vergleich. Nicht am Gerät, nicht an einem Fahrzeug.

* **Gleicher Zustand wird nicht wiederholt.** Folgende Befehle gehen mit demselben Zustand innerhalb von 60 s nicht
  erneut ans Fahrzeug:
  - Laden starten und Laden stoppen
  - Klima an, aus, vorn und Gebläse
  - Heck- und Frontscheibenheizung an und aus
  - Batterieheizung an und aus

  Die Antwort ist dann `CMD;OK=1;CODE=UNVERAENDERT;…;UNVERAENDERT=1` mit HTTP 200. Bisher kam 409 „Gedrosselt“, und
  Loxone sah einen Fehler, obwohl nichts zu tun war. So verhalten sich seit 1.1.21 schon die Sollwerte.
* Verglichen wird mit dem zuletzt gesendeten Zustand für dasselbe Fahrzeug. Nach „Laden stoppen“ ist „Laden starten“
  ein anderer Zustand; kommt er innerhalb des Mindestabstands, bleibt es bei 409 „Gedrosselt“.
* Zwei gleichzeitige gleiche Befehle laufen nacheinander, und nur einer geht hinaus.
* Lässt sich die Merkdatei nicht öffnen, gehen diese Befehle weiter wie bisher (Drosselung je Befehl). HTTP 503
  (`BREMSE_MERKER`) bekommen wie in 1.1.21 nur Sollwerte.
* Finden, Ver- und Entriegeln, Kofferraum, Auffrischen und Pläne bleiben wie bisher.

**In Loxone:** Wer bei Laden, Klima oder Heizungen auf 409 reagiert hat, sieht für denselben Zustand jetzt
`UNVERAENDERT=1` mit `OK=1`.

## Was 1.1.21 behebt

Gleicher Sollwert wird nicht wiederholt (Nachzug B: X-7, Entscheidung 19).
Gemessen an Attrappen: der ganze Endpunkt unter PHP 8.3 (WSL), die Merker-Funktionen unter PHP 7.4 und 8.5; nicht am Gerät, nicht an einem Fahrzeug.

* **Gleicher Sollwert wird nicht wiederholt.** Kommt derselbe Wert für dasselbe Fahrzeug innerhalb von 60 s noch einmal, geht er nicht erneut ans Fahrzeug. Das gilt für Ziel-Ladestand (`ziel`, auch `ziel_80` …), Ladestromgrenze (`strom`), Klima-Zieltemperatur (`klimatemp`), Sitzheizung links und rechts, Abfragemodus und die beiden Abfragetakte (`abfrage_modus`, `abfrage_ruhe`, `abfrage_aktiv`). Die Antwort ist dann HTTP 200 mit `OK=1;CODE=UNVERAENDERT;…;UNVERAENDERT=1`. Bisher kam 409 „Gedrosselt“, und Loxone sah einen Fehler, obwohl nichts zu tun war.
* **Was als gesendet zählt:** Verglichen wird mit dem zuletzt erfolgreich gesendeten Wert, auch aus dem Reiter Test und der Vorklimatisierung. `16` und `16A` gelten als gleich, `22` und `22.2` °C auch. Ein Senden, das am Broker scheitert, wird nicht gemerkt. Zwei gleichzeitige gleiche Befehle laufen nacheinander, und nur einer geht hinaus.
* **Drosselung unverändert:** Mindestabstand und Obergrenze je Stunde gelten weiter. Ein anderer Wert innerhalb des Mindestabstands bekommt weiter 409. Laden starten/stoppen, Klima an/aus, Heizungen, Finden, Ver- und Entriegeln, Kofferraum und Pläne verhalten sich wie bisher.
* Lässt sich die Merkdatei nicht öffnen, werden Sollwert-Befehle mit HTTP 503 (`BREMSE_MERKER`) abgewiesen, und das Protokoll nennt den Grund. Die übrigen Befehle gehen weiter.

**In Loxone:** Wer auf 409 bei Sollwerten reagiert hat, sieht für denselben Wert jetzt `UNVERAENDERT=1`.

## Was 1.1.20 behebt

Verbesserungen aus dem Durchgang (Verbesserungsliste
`Pruefung-Durchgang-2026-09-29/VERBESSERUNGEN_OFFEN.md`, Entscheidungen 16, 19 und 20). Gemessen an
einer Docker-Attrappe unter PHP 7.4, 8.3 und 8.5; nicht am Gerät.

* **Neustart und Entfernen des Gateways laufen im Hintergrund** – die Seite
  antwortet sofort statt nach mehreren Sekunden; ein zweiter Druck wird abgewiesen.
* **Neuanlegen und Aktualisieren behalten den alten Container, bis der neue
  läuft.** Scheitert das Anlegen, läuft der alte wieder; bis 1.1.19 war er dann fort.
* **Benachrichtigung bei geändertem Broker-Zugang:** Ändert sich der Zugang des
  LoxBerry-Brokers, nachdem das Gateway angelegt wurde, legt das Plugin eine
  LoxBerry-Benachrichtigung ab (einmal je Änderung).
* **Bei einer Beanstandung wird nichts gespeichert** – auch nicht die übrigen
  Felder oder das Löschen des Kennworts. Was bisher still zurechtgerückt wurde
  (VIN mit Leerzeichen, Name mit Anführungszeichen, unbekannter Modus, leeres
  Zeitfeld) wird beanstandet. Die eingetippten Werte kommen markiert zurück,
  Kennwörter nie.
* „Einstellungen sichern“ warnt bei Werten, die das Zurückspielen nicht bestünden
  (`_warnung`, nur Namen).

## Was 1.1.2 behebt

**Der Knopf „Einstellungen sichern" lieferte keine Datei.** Die beiden
Sicherungs-Handler standen hinter `LBWeb::lbheader()`; der Seitenkopf war damit
schon geschrieben, und `header('Content-Type: application/json')` kam zu spät.
Gemessen am 26.08.2026 mit PHP 8.4 und **gültigem Formularmerkmal** — also so,
wie ein Bediener den Knopf drückt:

```
WARNUNG|Cannot modify header information - headers already sent|index.php:395
WARNUNG|dasselbe|index.php:396
Antwortkoerper: <!-- lbheader: MG iSmart --> { "broker_host": "127.0.0.1", ... }
```

Statt einer Datei kam eine Seite mit angehängtem JSON. Zwei Dinge haben den
Fehler lange verdeckt: am PHP-CLI ist `header()` wirkungslos und
`headers_sent()` immer falsch, weshalb die drei Hauswerkzeuge für die Sicherung
grün meldeten — und ein Prüflauf **ohne** Merkmal wird vom Wachposten
abgewiesen, bevor der Handler überhaupt anläuft.

Die Reihenfolge in `index.php` ist deshalb jetzt Bauvorschrift: Bibliothek,
Konfiguration, Wachposten, Reiterwahl, **alle Handler samt Downloads**, dann
erst `lbheader()`, dann HTML. Verschoben wurde der Block wörtlich; an seinem
Inhalt ist nichts geändert.

Gefunden beim Durchsehen des Saugroboter-Plugins, das denselben Block samt
Fehler übernommen hatte.

## Was 1.1.3 behebt

**Die eigene MQTT-Veröffentlichung hat nie ein brauchbares Thema gesendet —
seit 1.1.0.**

Die Werte wurden in eine Datei mit Tabulatoren geschrieben und von einer
Schleife zurückgelesen:

```php
'while IFS="\t" read -r t v; do '
```

Das ist ein **einfach angeführter** PHP-String. An die Schale ging damit
wörtlich `IFS="\t"`, und in einer POSIX-Schale sind das die beiden Zeichen
Backslash und `t` — nicht der Tabulator. Das Trennzeichen war also der
Buchstabe `t`.

Gemessen mit `dash`, dem `/bin/sh` des LoxBerry, über die echten 68 Themen je
Fahrzeug:

| | |
|---|---|
| Themen mit einem `t` im Namen | brechen am ersten `t` ab — `mg/1/stecker` wird zu `mg/1/s` |
| Themen ohne `t` | bekommen den ganzen Zeileninhalt als Namen und eine **leere** Nutzlast |
| richtig angekommen | **0 von 68** |

Leer zusammen mit `-r` **löscht** ein behaltenes Thema im Broker. Die Fassungen
1.1.0 bis 1.1.2 haben unter dem eigenen Präfix also Müll hinterlassen, der dort
liegen bleibt.

*Betroffen ist nur, wer die eigene Veröffentlichung eingeschaltet hat — der
Haken steht ab Werk aus. Der HTTP-Weg nach Loxone war nie betroffen.*

**Was 1.1.3 dagegen tut:**

* **PHP führt die Argumente selbst an.** Statt einer Schleife, die eine Datei
  zerlegt, schreibt das Plugin eine fertige Befehlsdatei, in der jedes Argument
  durch `escapeshellarg()` (seit 1.1.31 `mg_shell_arg()`) gegangen ist. Es gibt kein Trennzeichen mehr, das
  falsch verstanden werden könnte.
* **Eine Prüfzeile, die das misst — ohne Broker.** Der Reiter *Test* lässt die
  erzeugten Befehlszeilen wirklich durch `sh` laufen, mit einem `set --` statt
  `mosquitto_pub`, und vergleicht, was am anderen Ende ankommt. Geeicht: der
  alte Weg ergibt **0 von 68**, der neue **68 von 68**.
* **Ein Aufräumknopf** im Reiter *MQTT*. Er sucht unter dem eigenen Präfix alle
  Themen, die es heute nicht mehr gibt, zeigt sie an — und löscht sie erst auf
  einen zweiten Knopfdruck. Fremde Themen bleiben unberührt.
* **Nur noch Änderungen werden gesendet.** 68 Themen je Fahrzeug und Minute
  wären 68 Prozesse je Minute; auf einem LoxBerry mit SD-Karte ist das kein
  Schönheitsfehler. Alle halbe Stunde geht der vollständige Satz hinaus, damit
  ein neu gestarteter Broker die behaltenen Werte wiederbekommt.

**Wer 1.1.0 bis 1.1.2 mit eingeschalteter Veröffentlichung betrieben hat**,
drückt nach dem Update einmal im Reiter *MQTT* auf *Verwaiste Themen suchen*
und danach auf *Verwaiste Themen löschen*.

## Was 1.1.0 bringt

### Vier Werte, die bisher still falsch waren

**1. Die Restladezeit war um den Faktor 60 zu groß.**
Das Gateway veröffentlicht `drivetrain/remainingChargingTime` mit
`transform=lambda x: x * 60` — der Rohwert des Autos ist in Minuten,
veröffentlicht wird in **Sekunden**. Das Plugin reichte ihn unverändert als
`RESTZEIT` mit der Einheit „min" nach Loxone weiter. Neunzig Minuten
Restladezeit erschienen dort als `5400 min`, also dreieinhalb Tage — und
zugleich über dem eigenen `MaxVal` von 3000. Kein Wert fehlte, nichts stand
auf `–`.

**2. `ALTER` maß den Broker, nicht das Auto.**
Die Werte des Gateways liegen **retained** auf dem Broker: Sie bleiben dort
stehen, auch wenn der Container tot ist oder das Auto seit einer Woche nicht
geantwortet hat. Da der Cron jede Minute neu einliest, stand `ALTER` praktisch
immer auf 0 — und der Schwellwertschalter „Daten veraltet", den die eigene
Anleitung vorschlug, konnte nie anschlagen.
*Jetzt* gibt es drei Felder, die die Frage wirklich beantworten:
`ERREICHBAR` (aus `available`), `GATEWAY` (aus dem letzten Willen des
Containers) und `FZALTER` (Minuten seit der letzten echten Statusabfrage).
`OK` steht außerdem nur noch auf 1, wenn das Gateway das Fahrzeug auch
erreicht hat.

**3. Der Energieinhalt wurde gerechnet, obwohl das Auto ihn liefert.**
Gesucht wurde `drivetrain/socKwh`; das Gateway veröffentlicht
`drivetrain/soc_kwh`, mit Unterstrich. Der Kandidat traf also nie. Dasselbe
galt für die Kapazität: `drivetrain/totalBatteryCapacity` gibt es, das Plugin
rechnete mit dem Handeintrag. Neun weitere Kandidatennamen
(`battery/soc`, `drivetrain/targetSoc`, `chargingState`, `chargingConnected`,
`chargingPower`, `chargingTimeRemaining`, `odometer`, `batteryVoltage`,
`rangeElectric`) kommen im Gateway überhaupt nicht vor — sie täuschten
Robustheit vor und sind entfernt.

**4. Die Loxone-Vorlage konnte „nicht bekannt" nicht transportieren.**
Zehn Felder senden `-1`, wenn ein Wert fehlt, aber die Vorlage setzte
`MinVal="0"` und damit `Signed="false"`. Loxone zeigte dann **0** — bei `ZU`
heißt 0 „unverschlossen", also das Gegenteil von „unbekannt". Bei
`INNEN`/`AUSSEN` lag der Fehlwert `-99` unterhalb der eigenen Untergrenze.
Und die Oberfläche riet gleichzeitig, „auf größer 0 zu prüfen" — mit der
mitgelieferten Vorlage war genau das nicht möglich.

### Fünf Dinge, die nicht taten, was sie sollten

**5. Der Knopf „Test-Pushnachricht" lieferte seit 1.0.3 immer HTTP 403.**
Er verlinkte `mg.php?ptest=1` ohne Merkwort, während der Endpunkt es seit
jener Fassung verlangt. Neunzehn Befehlsadressen daneben trugen es.

**6. Die Oberfläche starb, wenn `LBHOMEDIR` nicht gesetzt war.**
`index.php` rief in Zeile 14 `lb_wurzel_ermitteln()` auf — 149 Zeilen vor der
Definition und bevor die Bibliothek geladen war. Der ausdrücklich vorgesehene
Rückfall endete mit `Fatal error`, unter PHP 7.4 wie unter 8.4.

**7. `preupgrade.sh` und `postupgrade.sh` sicherten `mgismart.json`** — gelesen
wird `mg.json`. Beide waren für ihren Zweck wirkungslos, das Protokoll ging
bei jedem Upgrade verloren, und `postupgrade` legte danach genau die verwaiste
Datei mit Passwort und Merkwort wieder an, die `postinstall` aufräumen sollte.
Der Aufräumblock dort war beim Upgrade ohnehin unerreichbar: Der Installer
löscht das Konfigverzeichnis eine Zeile vorher.

**8. Eine unvollständige Momentaufnahme galt als gültig.** Ein einziges
empfangenes Thema genügte, um die alte vollständig zu ersetzen; die Zeile
meldete danach `OK=1` mit fast lauter Platzhaltern. Bricht die Themenzahl
jetzt um mehr als die Hälfte ein, bleibt der alte Stand stehen.

**9. „Auto geladen" konnte sich ohne Anlass wiederholen.** Fehlte
`drivetrain/socTarget` für einen einzigen Durchgang, fiel das Ziel auf 0 und
damit `voll` auf 0 — „unbekannt" und „nicht erreicht" waren ununterscheidbar.
Beim nächsten vollständigen Durchgang stieg die Flanke ein zweites Mal.

### Was dazugekommen ist

* **Erreichbarkeit** — `ERREICHBAR`, `GATEWAY`, `FZALTER`, `FEHLER`.
* **Standort als Heimzone** — `ZUHAUSE` und `ENTFERNUNG` aus Breite, Länge und
  Radius. Die *Rohkoordinaten* gehen bewusst nicht in die Loxone-Zeile.
* **Fahrt** — `LAEUFT` (Zündung), `TEMPO`, `KMTAG`, `KMLADUNG`.
* **Öffnungen** — `TUEROFFEN` und `FENSTEROFFEN` zählen Türen, Motorhaube,
  Fenster und Schiebedach; die Namen der offenen Teile gehen über MQTT.
* **Reifendruck** — vier Felder in bar.
* **Ladetechnik** — `ACLEISTUNG` (die Wechselstromseite, die eine
  PV-Überschussregelung wirklich braucht), `ACSTROM`, `ACSPANNUNG`,
  `LADEART`, `KABELVERR`, `STROMGRENZE`, `KAPAZITAET`, `VERBRTAG`,
  `VERBRLADUNG`, `FERTIGUM`, `BATTHEIZ`.
* **Klima vollständig** — `KLIMASOLL`, `HECKSCHEIBE`, `FRONTSCHEIBE`,
  `SITZHL`, `SITZHR`, dazu die passenden Befehle.
* **Mehrere Fahrzeuge** je Konto, über `&fahrzeug=<n>`.
* **Vier Zeilen statt einer** — `mg`, `laden`, `ort`, `technik`, jede mit
  eigenem Abfragetakt. Die Zeile `mg` enthält weiterhin alles.
* **Parametrierbare Befehle** — `?cmd=ziel&prozent=80` statt fünf fester
  Einträge; die alten Namen (`ziel_80`, `strom_16`, …) bleiben gültig.
* **Zweiter Haken** für eingreifende Befehle (Licht, Hupe, Ver- und
  Entriegeln), ab Werk aus.
* **Drosselung** — Mindestabstand je Befehl, Obergrenze je Stunde, und kein
  Senden, wenn der Zielzustand schon anliegt. Ein Sollwert (Ziel-Ladestand,
  Ladestrom, Klimatemperatur, Sitzheizung, Abfragemodus und -takte) mit
  demselben Wert wie vor weniger als 60 s geht nicht erneut hinaus; die
  Antwort ist dann `CMD;OK=1;CODE=UNVERAENDERT;…;UNVERAENDERT=1` (HTTP 200).
  Seit 1.1.22 gilt das auch für denselben Zustand (Laden starten/stoppen,
  Klima an/aus/vorn/Gebläse, Heck- und Frontscheibenheizung, Batterieheizung).
* **Wirkung statt Rückgabewert** — nach dem Senden liest das Plugin das
  Zustandsthema noch einmal und unterscheidet „gewirkt" von „abgesetzt,
  Ergebnis unbekannt".
* **Eigene MQTT-Veröffentlichung** unter einem kurzen Präfix (`mg/1/soc` …) —
  MQTT ist der Regelweg.
* **Vorklimatisierung** über den Abfahrts-Assistenten und **Ladeempfehlung**
  aus einem fremden MQTT-Thema (Photovoltaik, Spotpreis).
* **Ladevorgänge** werden mitgeschrieben — Dauer, kWh, SoC, kWh/100 km.
* **Ladeplan und Batterieheizplan** — hinter einem eigenen, ab Werk
  ausgeschalteten Haken. Siehe den eigenen Abschnitt unten.
* **Vorlage der Steuerbefehle** (VirtualOut) neben der Eingangsvorlage.
* **Selbstprüfung** im Reiter Test: siebzehn Zeilen mit Haken, Kreuz oder
  Strich. Ein Strich heißt „nicht feststellbar" und ist ausdrücklich kein Haken.
* **`?selftest=1&token=…`** — das Merkwort prüfen, ohne etwas zu schalten.
* **Merkmal gegen fremde Absender** in jedem Formular, und ein Knopf für ein
  neues Merkwort.
* **`?debug=1` verlangt jetzt das Merkwort.** Dort stehen iSMART-Benutzername,
  Fahrzeug-Kennung und die Standortthemen; „lesende Abrufe verraten nichts"
  stimmte dafür nicht.

## Ladungen

Eine Ladung wird an der Flanke von *lädt* nach *lädt nicht* erkannt und in `data/plugins/<ordner>/ladungen.json`
geschrieben (Reiter Ladungen, `mg.php?ladungen=1`).

| Spalte | Herkunft |
|---|---|
| Akku am Ende (kWh) | `drivetrain/lastChargeEndingPower` – der **Akkuinhalt am Ende** der Ladung, nicht die geladene Menge (Schlüssel `kwh`, Bestand) |
| In den Akku (kWh) | Akkuinhalt Ende minus Beginn (`kwh_akku`, −1 wenn einer fehlt) |
| Netz (kWh), Ø Preis, Kosten (€) | nur zu Hause mit „Strompreis vom Spotpreis-Plugin für die Ladekosten“: je Minute Leistung und Endpreis aus `haus/strompreis`; Endpreis ohne Grundpreis; unter 90 % Preisabdeckung −1 (`kosten_grund`) |

Ältere Einträge ohne die neuen Felder zeigen einen Strich.

## Wie es funktioniert

MG/SAIC bietet keine offene Schnittstelle an; die App spricht über ein
verschlüsseltes, tokenbasiertes Protokoll mit den Servern. Das quelloffene
[SAIC MQTT Gateway](https://github.com/SAIC-iSmart-API/saic-python-mqtt-gateway)
bildet dieses Protokoll nach und veröffentlicht die Fahrzeugdaten per MQTT.

```
Fahrzeug ─ iSMART-Server ─ SAIC-MQTT-Gateway (Docker) ─ MQTT-Broker ─ dieses Plugin ─ Loxone
```

Den Gateway-Container legt der Reiter **Gateway einrichten** per Knopf an
(seit 1.1.18); die Ampel dort zeigt, ob er läuft, angemeldet ist und liefert.

## Endpunkte

Lesend, ohne Merkwort:

| Aufruf | Zweck |
|---|---|
| `/plugins/mgismart/mg.php` | Loxone-Zeile `MG;OK=..;SOC=..;…` |
| `/plugins/mgismart/mg.php?zeile=laden` | kürzere Zeile, eigener Abfragetakt |
| `/plugins/mgismart/mg.php?zeile=ort` | Ort und Fahrt |
| `/plugins/mgismart/mg.php?zeile=technik` | Diagnose |
| `/plugins/mgismart/mg.php?fahrzeug=2` | das zweite eingerichtete Fahrzeug |
| `/plugins/mgismart/mg.php?json=1` | Zustand als JSON |

Mit Merkwort — sie tun etwas, oder sie geben mehr preis als eine Statuszeile:

| Aufruf | Zweck |
|---|---|
| `/plugins/mgismart/mg.php?cmd=ziel&prozent=80&token=T` | Befehl ans Fahrzeug |
| `/plugins/mgismart/mg.php?cmd=ziel_80&token=T` | derselbe Befehl, alter Name |
| `/plugins/mgismart/mg.php?cmd=ladeplan&von=22:00&bis=06:00&modus=until_configured_soc&token=T` | Ladefenster setzen (nicht erprobt) |
| `/plugins/mgismart/mg.php?cmd=ladeplan_ein&token=T` | eingestelltes Ladefenster einschalten |
| `/plugins/mgismart/mg.php?refresh=1&token=T` | Werte sofort neu einlesen |
| `/plugins/mgismart/mg.php?ptest=1&token=T` | Test-Pushnachricht auslösen |
| `/plugins/mgismart/mg.php?debug=1&token=T` | alle empfangenen MQTT-Themen |
| `/plugins/mgismart/mg.php?ladungen=1&token=T` | die Ladevorgänge als JSON |
| `/plugins/mgismart/mg.php?selftest=1&token=T` | nur das Merkwort prüfen |

Das Merkwort steht im Reiter *Einbindung in Loxone*; die dort angezeigten
Adressen enthalten es bereits.

**Fertig verbunden im Musterprojekt.** Die Bausteine der vier Baustein-Listen im Reiter
*Einbindung in Loxone* stehen fertig verbunden auf den Seiten „MGiSmart“, „MGiSmart Laden“,
„MGiSmart Klima und Befehle“ und „MGiSmart Fahrzeug“ im
[LoxBerry-Plugins Musterprojekt](https://github.com/timanders22/LoxBerry-Plugins-Musterprojekt),
einer gemeinsamen Projektdatei mit allen Plugin-Seiten und Vorlagen. Das Musterprojekt nutzt die
HTTP-Zeile „Gesamt“ (Behälter „MG 1 (Gesamt)“, Abfrage 300 s) und die Befehlsvorlage
„MG 1 (Steuerbefehle)“; analoge Befehle tragen `<v.0>`.

## Ladeplan und Batterieheizplan — belegt, aber nicht erprobt

Diese Gruppe steht hinter einem **eigenen Haken**, und der ist ab Werk aus.
Der Grund ist eine Unterscheidung, die es wert ist, benannt zu werden.

**Die Gestalt der Nachricht ist belegt.** Sie stammt nicht aus einer
Vermutung, sondern aus dem Quelltext des Gateways:

```
drivetrain/chargingSchedule/set
    {"startTime":"HH:MM","endTime":"HH:MM","mode":"UNTIL_CONFIGURED_SOC"}
drivetrain/batteryHeatingSchedule/set
    {"startTime":"HH:MM","mode":"ON"}
```

`src/handlers/command/drivetrain/drivetrain_charging_schedule.py` liest die
Zeiten mit `time.fromisoformat()` — also `HH:MM` oder `HH:MM:SS` — und den
Modus als `ScheduledChargingMode[payload["mode"].upper()]`. Die drei
zulässigen Werte stehen in `saic_ismart_client_ng`:

| Wert | Bedeutung |
|---|---|
| `DISABLED` | Ladeplan aus |
| `UNTIL_CONFIGURED_SOC` | bis zum Ziel-Ladestand |
| `UNTIL_CONFIGURED_TIME` | bis zur eingestellten Zeit |

`UNTIL_CONFIGURED_SOC` übergeht das Gateway von sich aus, wenn das Fahrzeug
keinen Ziel-Ladestand beherrscht — es schreibt dann eine Warnung in sein
Protokoll und tut nichts.

**Was nicht belegt ist: ob das Fahrzeug den Plan annimmt.** Das kann keine
Quelle beantworten, nur ein Auto. Deshalb der eigene Haken, deshalb die
Kennzeichnung *(nicht am Fahrzeug erprobt)* in der Befehlstabelle — und
deshalb tragen diese Befehle **keine Wirkungsprüfung**: Das Zustandsthema
trägt JSON, ein Textvergleich zwischen Gesendetem und Veröffentlichtem würde
zufällig mal passen und mal nicht. Sie melden `OK=2` — *abgesetzt, Ergebnis
unbekannt*. Ein Erfolg, den niemand geprüft hat, wird hier nicht behauptet.

Sechs Befehle erscheinen, sobald der Haken gesetzt ist:

| Befehl | Nutzlast |
|---|---|
| `ladeplan_ein` / `ladeplan_aus` | aus dem in den Einstellungen hinterlegten Fenster |
| `heizplan_ein` / `heizplan_aus` | aus der hinterlegten Startzeit |
| `ladeplan` | `&von=HH:MM&bis=HH:MM&modus=…` unmittelbar in der Adresse |
| `heizplan` | `&von=HH:MM&modus=on|off` |

Nur die vier festen Formen stehen in der Ausgangsvorlage — zwei Uhrzeiten und
einen Modus kann ein virtueller Ausgang nicht liefern, weder digital noch
analog. Eine unbrauchbare Uhrzeit wird **abgewiesen**, nicht gerundet:
`25:99`, `22:0` und `6:00` ergeben `WERT_UNZULAESSIG`, ein fehlendes `bis`
ergibt `WERT_FEHLT`.

## Es gibt ein zweites Plugin für dasselbe Auto

[mschlenstedt/LoxBerry-Plugin-MGiSMART](https://github.com/mschlenstedt/LoxBerry-Plugin-MGiSMART)
verfolgt einen anderen Ansatz: Es **installiert und betreibt das Gateway
selbst** — mit venv, Wächter, Aktualisierung und Healthcheck — und überlässt
die Anbindung an den Miniserver dann dem MQTT-Gateway. Dieses Plugin hier
setzt umgekehrt einen bereits laufenden Gateway-Container voraus und legt den
Schwerpunkt auf die Loxone-Seite: fertige Zeilen, Vorlagen, Bausteinliste,
Befehle, Automatiken.

Zwei Dinge sind praktisch wichtig:

* **Beide beanspruchen den Ordnernamen `mgismart`.** Die Autorenangaben
  unterscheiden sich, LoxBerry hält sie also für verschiedene Plugins und
  hängt beim zweiten `01` an den Ordner. Dieses Plugin fällt deshalb nur dann
  auf den Namen `mgismart` zurück, wenn dort auch wirklich seine eigene
  `mg.json` liegt.
* **Das MQTT-Gateway kennt zwei Fassungen.** V1 verlangt das Abo von Hand —
  ohne den Eintrag kommt am Miniserver nichts an. **V2 erkennt die
  Themengruppe selbst**; dort werden nur noch die Datenpunkte angehakt. Der
  Reiter *Einbindung in Loxone* liest `Mqtt.Gatewayversion` aus der
  `general.json` und zeigt den passenden Satz, statt pauschal einen von
  beiden zu behaupten.

## Wichtige Hinweise

- **12-Volt-Batterie:** Das Abfragen weckt die Fahrzeugelektronik. Das
  Ruheintervall des Gateways (Standard: einmal täglich) sollte man nicht
  verkürzen. Für frische Werte gezielt `?cmd=auffrischen` verwenden — und die
  Intervalle lassen sich seit 1.1.0 über `?cmd=abfrage_ruhe&sekunden=…`
  gezielt setzen.
- **Nur eine Sitzung:** Meldet sich die iSMART-App an, pausiert das Gateway
  rund 15 Minuten.
- **„Laden starten" ist unzuverlässig**, „Laden stoppen" funktioniert gut. Wer
  über die Wallbox schaltet, ist auf der sicheren Seite; die
  Ladestrombegrenzung des Autos wirkt dagegen zuverlässig — deshalb regelt die
  Ladeempfehlung über sie.
- Die Schnittstelle ist **inoffiziell** und kann sich jederzeit ändern.

## Voraussetzungen

- LoxBerry-Plugin **Docker NG** für den Gateway-Container (`github.com/timanders22/LoxBerry-Plugin-Docker-NG`); das ältere **Docker** von Michael Miklis tut es ebenso
- Paket **mosquitto-clients** (wird bei der Installation mitinstalliert)
- iSMART-Konto mit registriertem Fahrzeug

## Datenschutz

Seit 1.1.18 kennt das Plugin das **iSMART-Passwort**: Es steht in `mg.json`
(0600), in der Zweitschrift und in der Sicherungsdatei, damit „Gateway neu
anlegen“ ohne erneutes Eintippen geht. Docker bewahrt es zusätzlich in der
Container-Beschreibung auf (`docker inspect`).

Zugangsdaten liegen an **vier** Stellen, und wer das Gerät weitergibt, sollte
alle vier kennen:

| Datei | Inhalt | Rechte |
|---|---|---|
| `config/plugins/mgismart/mg.json` | Broker-Passwort, Merkwort, iSMART-Passwort | 0600 |
| `config/plugins/mgismart.backup.json` | dieselbe Datei, überlebt das Upgrade | 0600 |
| `data/plugins/mgismart/mosquitto/mosquitto_sub` | Broker-Benutzer und -Passwort im Klartext | 0600 im Ordner 0700 |
| `data/plugins/mgismart/mosquitto/mosquitto_pub` | dasselbe | 0600 im Ordner 0700 |

Die Deinstallation entfernt alle vier sowie `/tmp/mgismart`; die
Plugin-Ordner räumt LoxBerry selbst weg. Während eines Updates liegen die
beiden `mosquitto`-Dateien seit 1.1.44 zusätzlich kurz in der Sicherung des
Datenordners (`data/plugins/mgismart.upgrade_daten/`, Ordner 0700);
`postinstall.sh` entfernt sie nach dem Zurückspielen, und die Deinstallation räumt eine
liegengebliebene Sicherung mit ab. Passwort **und** Merkwort werden im
Protokoll maskiert. Im Plugin sind keine persönlichen Daten enthalten.

Der **Standort** wird nur als Abstand zum eingetragenen Hausstandort in die
Loxone-Zeile gegeben. Die Rohkoordinaten stehen ausschließlich im Reiter Test
und in `?debug=1`, und das verlangt das Merkwort.

## Fassung 1.1.6 — der Stat-Zwischenspeicher
Die Protokollkappung (512 000 Byte) stand in
`webfrontend/html/mg_lib.php:439`. PHP merkt sich aber die Antworten von
`stat()`: innerhalb **eines** Prozesses sieht `filesize()` die erste Größe
und danach nie wieder eine neue — `file_put_contents(…, FILE_APPEND)` macht
den Eintrag nicht ungültig. Die Kappung fällt dann still aus.

Gemessen am 29.08.2026, 20 000 Zeilen im selben Prozess:

| | ohne `clearstatcache` | mit |
|---|---|---|
| PHP 7.4.33 | 1 220 000 Byte, **nicht gekappt** | 220 332 Byte, gekappt |
| PHP 8.4.24 | 220 332 Byte, gekappt | 220 332 Byte, gekappt |

Die beiden PHP-Fassungen verhalten sich also verschieden — und LoxBerry 3.x
fährt 7.4. Wer nur unter 8.4 misst, sieht den Fehler nie. Folgen hatte das
hier nicht: die Aufrufer sind kurzlebig, und ein **frischer** Prozess kappt
richtig. Eine Funktion darf aber nicht davon abhängen, wer sie wie oft ruft.

Abhilfe: `clearstatcache(true, …)` **vor** dem Tor; der zweite Parameter
beschränkt das Leeren auf diese eine Datei. Dasselbe Muster tragen Robonect,
Saugroboter, SignalBot, Octopus, Sprachsteuerung und WärmepumpeCloud schon
länger — es ist am 29.08.2026 im ganzen Bestand nachgezogen worden.

## Fassung 1.1.13 — die Selbstheilung entscheidet nach Inhalt

Bis 1.1.12 fragte die Selbstheilung nach der **Form** der Datei: „ist `mg.json`
leer oder `{}`?" (`webfrontend/html/mg_lib.php:308`). Eine beim Schreiben
**abgeschnittene** Datei ist aber weder leer noch `{}` — für `json_decode`
trotzdem unbrauchbar. Das Plugin sah dann die blanken Vorgabewerte, hielt das
Merkwort für „noch nicht vergeben", würfelte ein **neues** und schrieb es samt
Zweitschrift (`:370`). Danach beantwortet der Endpunkt jede Loxone-Adresse mit
dem alten Merkwort mit **HTTP 403**, und es gibt keinen Weg zurück.

Gemessen am 18.09.2026 in WSL/Ubuntu (PHP 8.3.6) und unter Windows-PHP 7.4.33,
je 43 bzw. 40 Prüfzeilen in 14 Fällen; vorher 17 bzw. 16 davon rot, nachher
keine. Die Lage entsteht real durch Stromausfall oder ein volles Dateisystem
beim Schreiben, durch Handbearbeitung und in der Lücke eines Upgrades.

Was sich geändert hat:

* **„Inhalt" heißt: lesbares JSON-Objekt *und* vorhandenes Merkwort**
  (`mg_inhalt_oder_null()`, `mg_config_hat_inhalt()`). Fehlende, leere, `{}`-
  und abgeschnittene Konfiguration sind damit derselbe Fall.
* **Geheilt wird nur aus einer Zweitschrift, die selbst Inhalt trägt.** Ein
  Stand ohne Inhalt ersetzt keinen anderen — in keiner der beiden Richtungen.
* **Der verdrängte Stand bleibt liegen**, als `mg.json.kaputt` mit den Rechten
  `0600`; dasselbe gilt für eine verdrängte Zweitschrift.
* **Ein neues Merkwort entsteht nur, wenn nebenan keine Zweitschrift mit
  Merkwort liegt** (`mg_token_aus_zweitschrift()`). Das ist der Weg, den eine
  Wache am Schreibvorgang allein nicht schließt: ein frisch gewürfeltes
  Merkwort ist ein gültiger Wert und käme durch jede solche Wache. Sind beide
  Dateien abgeschnitten, wird das alte Merkwort aus der Zweitschrift
  **wörtlich** geborgen — die Adressen im Miniserver bleiben gültig.
* **Der unangemeldete Endpunkt** (`mg.php`) schreibt weiterhin nichts, auch
  kein `.kaputt`; er liest bei beschädigter Konfiguration jetzt aber die
  Zweitschrift unmittelbar und kann das Merkwort deshalb wieder prüfen. Vorher
  antwortete er in dieser Lage mit `ERR=KEIN_TOKEN_EINGERICHTET`.
* **`postinstall.sh` und `postupgrade.sh`** entscheiden ebenfalls nach Inhalt.
  `[ -s "$datei" ]` heißt nur „nicht leer" und ließ eine abgeschnittene Datei
  als brauchbare Konfiguration durchgehen; die weggelegte Sicherung wurde dann
  nicht zurückgeholt.
* **Neue Zeile im Reiter „Test":** „War die Konfiguration heil, als sie zum
  ersten Mal gelesen wurde?" Sie hält den **zuerst** gesehenen Zustand fest —
  sonst meldete sie „in Ordnung", weil der erste Aufruf der Lesefunktion den
  Schaden schon behoben hat. Ein geheilter Schaden ist kein Nicht-Schaden: die
  Zweitschrift kann älter sein als das Verlorene, und die Ursache besteht fort.

An der Anbindung ans MQTT-Gateway ist nichts geändert worden.

## Fassung 1.1.14 — Wurzel gelesen, Meldungen nach Wirkung

Gemessen am 18.09.2026 in WSL/Ubuntu (PHP 8.3.6, bash 5.2) mit 28 Fällen:
vorher 27 rote Prüfzeilen, nachher keine; die geänderten PHP-Pfade zusätzlich
unter PHP 7.4.33 und 8.4.24. Nicht am Gerät gemessen.

* **Die Oberfläche lädt nie mehr die Bibliothek eines fremden Plugins.** Bis
  1.1.13 stand in `webfrontend/htmlauth/index.php` der feste Ordnername als
  Rückfall. LoxBerry installiert dieses Plugin als `mgismart01`, wenn das
  gleichnamige Plugin eines anderen Autors schon als `mgismart` liegt; fehlte
  dann die eigene Bibliothek, lud die Oberfläche die fremde und arbeitete auf
  deren Konfiguration. Die Wurzel kommt jetzt aus `$LBHOMEDIR`, der
  Ordnername aus dem eigenen Ablageort. Ein ausgepacktes Archiv lädt weiterhin
  seine eigene Bibliothek, auch wenn es neben einer Installation liegt.
* **Die Wurzelsuche verlangt `config/system/general.json`.** Ohne `$LBHOMEDIR`
  hielt die Bibliothek jedes Verzeichnis mit `config/plugins` und
  `webfrontend` für die LoxBerry-Wurzel und legte dort Konfiguration und
  Zweitschrift an. Dasselbe gilt für den Rückfall in `uninstall/uninstall`:
  ohne brauchbare Wurzel wird dort jetzt nichts gelöscht.
* **In der Upgrade-Lücke bleibt der eigene Ordnername.** Fehlte
  `config/plugins/<ordner>/`, weil der Installer ihn gerade gelöscht hatte,
  nahm eine Zweitinstallation den festen Namen, würfelte beim ersten Öffnen
  ein neues Merkwort und legte es samt Zweitschrift unter diesem Namen ab.
* **Die Hakenskripte melden, was sie nachgesehen haben.** Bei voller Karte
  meldete `postinstall.sh` „wiederhergestellt", während `mg.json` danach
  0 Byte groß war. Kopiert wird jetzt über eine Nebendatei, die erst nach dem
  byteweisen Vergleich umbenannt wird; scheitert es, steht eine Warnung da.
  Ebenso meldete `postupgrade.sh` die alte, über HTTP erreichbare `cron.php`
  als „entfernt", auch wenn `rm` scheiterte.
* **Die Ladevorgänge gehen im Upgrade nicht mehr verloren.** Endete eine
  Ladung in der Minute, in der der Minutentakt schon läuft, aber
  `postupgrade.sh` noch nicht, blieben nur diese eine und alle gesicherten
  fielen weg. Beide Stände werden jetzt über die Kennung zusammengeführt; eine
  unlesbare Sicherung wird nicht übernommen, sondern liegt als
  `ladungen.json.kaputt` daneben.
* **Die Deinstallation räumt auch `<ordner>.backup.json.kaputt` weg** — dort
  können Broker-Passwort und Merkwort stehen — und sagt nur noch „fort", wenn
  nichts mehr liegt.
* Ein schon liegendes `mg.json.kaputt` wird über eine Nebendatei ersetzt, nicht
  mehr mit `copy()`; bei voller Karte blieb sonst ein halber Stand.

An der Anbindung ans MQTT-Gateway und an den MQTT-Themen ist nichts geändert
worden.

## Fassung 1.1.15 — Alter, Restzeit und `ok` gehen flüchtig hinaus

Betrifft nur, wer die eigene MQTT-Veröffentlichung eingeschaltet hat. Die
Themennamen bleiben, wie sie sind; geändert ist nur das Retain-Merkmal.

Bis 1.1.14 ging jedes nicht leere Thema mit `mosquitto_pub -r` hinaus,
ausgenommen die acht Textthemen, die regelmäßig leer werden. Damit lagen auch
`<präfix>/<n>/alter`, `fahrzeugalter`, `restzeit` und `ok` zurückbehalten im
Broker. Ein zurückbehaltenes Alter ist falsch, sobald es zurückbehalten ist:
nach einem Neustart des MQTT-Gateways bekäme Loxone „3 Minuten alt" für Daten,
die Stunden alt sind — und `ok=1` von einem Plugin, das längst nicht mehr
läuft.

* **`alter`, `fahrzeugalter`, `restzeit` und `ok` gehen jetzt ohne Retain
  hinaus.** `restzeit` (Restladezeit in Minuten) gehört dazu, weil sie wie ein
  Alter mit der Zeit veraltet. `fertig_um` bleibt zurückbehalten: es ist ein
  fester Zeitpunkt, kein Alter. Alle übrigen Zustände (`soc`, `laedt`,
  `stecker` …) bleiben zurückbehalten, die acht Textthemen flüchtig.
* **Die alten Werte werden einmal abgeräumt.** Eine Umstellung auf flüchtig
  löscht im Broker nichts. Deshalb schickt das Plugin beim ersten Senden je
  Fahrzeug eine leere Nachricht mit Retain auf diese vier Themen — der gültige
  Wert folgt unmittelbar, ohne Retain — und merkt sich das im Datenordner
  (`retain_zeitbezug_geraeumt`, eine Zeile `<präfix>/<n>` je Fahrzeug). Wer
  das Präfix umstellt oder ein Fahrzeug hinzufügt, bekommt die Abräumung dort
  noch einmal. Der Installer leert den Datenordner bei jedem Update; seit
  1.1.44 trägt das Plugin ihn hinüber, und der Merker bleibt erhalten (bis
  1.1.43 geschah die Abräumung nach einem Update erneut einmal, ohne Schaden).
* **Der Preis:** nach einem Neustart des MQTT-Gateways oder des Brokers
  stehen diese vier Werte erst wieder an, wenn das Plugin sie sendet — bei
  einer Änderung sofort, sonst mit dem vollständigen Satz, der alle halbe
  Stunde hinausgeht (gelesen in `mg_mqtt_senden()`, nicht gemessen).

Gemessen am 18.09.2026 in WSL/Ubuntu (PHP 8.3.6) an einem eigenen Broker, der
das Retain-Bit jedes empfangenen Pakets mitschreibt, mit 8 Fällen: vorher 40
rote Prüfzeilen, nachher keine; die neuen Funktionen zusätzlich unter PHP
7.4.33 und 8.4.24. In der Messumgebung ist `mosquitto-clients` nicht
installiert; an seiner Stelle stand eine Attrappe, die das Retain-Bit genau bei
`-r` setzt. **Nicht am Gerät gemessen**, und nicht gemessen ist auch, ob das
MQTT-Gateway der Anlage die leere Nachricht als leeren Wert an den Miniserver
weiterreicht, bevor der gültige Wert folgt.

## Fassung 1.1.16 — Schlusswort nach dem Update

Nach einem Update fordert die Installation nicht mehr dazu auf, Broker-Zugang,
iSMART-Benutzername und Fahrzeug-Kennung einzutragen, wenn die Einstellungen
übernommen sind. Steht nach dem Zurückholen der iSMART-Benutzername oder
mindestens eine Fahrzeug-Kennung in `mg.json`, meldet die Installation
„Einstellungen übernommen". Fehlt die Sicherung neben dem Ordner, holt erst
`postupgrade.sh` die Einstellungen zurück und meldet dort, ob es gelang;
scheitert es, erscheint die Anleitung als Warnung. In WSL nachgestellt
(`Pruefung-MGiSmart-1.1.16/`), nicht am Gerät.

## Fassung 1.1.17 — Retain nach Positivliste, Abräumen nach Rückfrage, Wurzel und Archiv

Die Themennamen bleiben, wie sie sind. Geändert sind das Retain-Merkmal
einiger Themen, das Abräumen alter Werte, die Deinstallation und die Frage,
wo das Plugin seine Dateien sucht.

* **Zurückbehalten geht nur noch, was in einer Positivliste steht**
  (`mg_mqtt_retain_liste()`). Bis 1.1.16 ging jedes Thema mit `-r` hinaus,
  das nicht ausdrücklich ausgenommen war — auch jedes neue. Jetzt sind es 41
  von 68: Zustände des Fahrzeugs, Einstellungen, Zähler, die wahr bleiben,
  und `fertig_um`. **Neu flüchtig:** `erreichbar`, `gateway`, `fehler`
  (Aussagen des SAIC-Gateways, eines fremden Dienstes in der Kette, über
  sich selbst — `gateway` spiegelt dessen Letzten Willen, und stünde nach
  einem Ausfall dieses Plugins weiter da), `leistung`, `tempo`,
  `innentemperatur`, `aussentemperatur`, `ac_leistung`, `ac_strom`,
  `ac_spannung` (Messwerte mit Zeitbezug), `km_tag`, `verbrauch_tag`
  (Tageswerte, um Mitternacht falsch), `themen` (die Zählung des Plugins
  selbst), `push_aktiv`, `push_test` (Fenster, die mit der Uhr enden). `soc`
  bleibt zurückbehalten. Die Tabelle im Reiter MQTT nennt je Thema, ob es
  zurückbehalten hinausgeht; eine Zeile im Reiter Test prüft die Liste.
* **Alte Werte werden nach Rückfrage beim Broker abgeräumt.** Das Plugin
  meldet sich mit den Zugangsdaten aus dem Reiter MQTT selbst beim Broker an
  und fragt, welche der 27 flüchtigen Themen je Fahrzeug dort noch
  zurückbehalten stehen. Genau diese bekommen eine leere Nachricht mit
  Retain, unmittelbar gefolgt vom gültigen Wert ohne Retain; danach liest es
  nach, und erst wenn der Broker nichts mehr hat, schreibt es den Merker
  `retain_altlast_bestaetigt` in den Datenordner (je Fahrzeug eine Zeile
  `leer-bestaetigt <präfix>/<n>: <Themenliste>`). Das gilt für jedes
  Fahrzeug und nach jedem Präfixwechsel; die Merker der Vorfassungen zählen
  nicht. Bis 1.1.16 entstand der Merker auf den bloßen Sendeerfolg, und die
  Textthemen wurden nur beim ersten Fahrzeug abgeräumt.
* **Ist der Broker nicht zu befragen** (Anmeldung abgewiesen, Abonnement
  abgelehnt, keine Antwort), entsteht kein Merker. Dann gehen alle 27
  flüchtigen Themen des Fahrzeugs alle 30 Minuten mit leerer Nachricht vor
  dem gültigen Wert hinaus, und das Protokoll sagt es einmal. Gefragt wird
  höchstens alle 30 Minuten (`retain_altlast_gefragt`).
* **Der Preis:** nach einem Neustart des Brokers oder des MQTT-Gateways
  fehlen die flüchtigen Werte, bis sie sich ändern oder der vollständige Satz
  hinausgeht (spätestens nach 30 Minuten).
* **Die Deinstallation leert die zurückbehaltenen Themen des Plugins**
  (`bin/cron.php --mqtt-leeren`): alles unter `<präfix>/<n>/`, auch unter
  der Nummer eines entfernten Fahrzeugs, soweit der Broker es nennt, und
  liest danach nach. Ist der Broker nicht zu befragen, leert sie blind die
  Themen der eingerichteten Fahrzeuge und sagt, dass das nicht nachprüfbar
  ist. Die Themen des SAIC-Gateways bleiben; kollidieren beide Präfixe, wird
  nichts gelöscht. Themen unter einem früher eingestellten eigenen Präfix
  bleiben stehen.
* **Die Deinstallation beendet nur noch Abrufe dieses Plugins:** Name
  `mosquitto_sub`, Themenbaum des Gateways, Dienstbenutzer und die eigene
  Optionsdatei (`XDG_CONFIG_HOME`). Vor jedem Signal wird neu geprüft; bis
  1.1.16 ging nach der Wartezeit ein `kill -9` ungeprüft an die Nummer.
* **„Verwaiste Themen suchen/löschen"** meldet einen Broker, der sich nicht
  befragen lässt, statt „0 verwaiste Themen gefunden". Gezählt wird nur, was
  zurückbehalten im Broker liegt, und „gelöscht" heißt: nachgelesen.
* **Hakenskripte:** Die LoxBerry-Wurzel wird an `config/system/general.json`
  erkannt — erst das fünfte Argument, dann `LBHOMEDIR`, dann vom eigenen
  Ablageort aufwärts. Ohne Wurzel warnen die Skripte und tun nichts; bis
  1.1.16 griff `preupgrade.sh` dann ab der Laufwerkswurzel zu, und ein fremder
  Baum ohne `general.json` wurde Wurzel. Die Ablage für das Update liegt
  jetzt unter einem **absoluten** Pfad: im Arbeitsordner des Installers
  (sechstes Argument), ersatzweise neben dem Skript, jeweils `/<Kennung>` aus
  dem ersten Argument. Der Installer ruft alle Haken aus seinem Arbeitsordner
  (`plugininstall.pl` Z. 853, 1311, 1337, LoxBerry 4.0.0.15); bis 1.1.16 hing
  der Ablageort trotzdem am Arbeitsverzeichnis, und ein erstes Argument mit
  `../` führte hinaus. `preupgrade.sh` meldet jetzt, was es beiseitegelegt
  hat und was nicht.
* **Ein ausgepacktes Archiv wirkt nicht mehr auf die Anlage.** Die Pfade der
  Anlage gelten nur, wenn die Bibliothek dort installiert liegt oder
  `LBHOMEDIR` **und** `LBPPLUGINDIR` gesetzt sind; sonst arbeitet sie unter
  dem Temp-Ordner (`mgismart-archiv`), und `bin/cron.php` verweigert den
  Lauf. Bis 1.1.16 nahm ein Archiv unterhalb der LoxBerry-Wurzel — oder mit
  `LBHOMEDIR` allein, wie es am LoxBerry immer gesetzt ist — Konfiguration,
  Daten, Protokoll und Zwischenspeicher der Anlage. Der Zwischenspeicher
  heißt jetzt je Ordner `/tmp/<ordner>`; eine Zweitinstallation teilt ihn
  nicht mehr mit der ersten.
* **Keine Pfade ab der Laufwerkswurzel:** `bin/cron.php` und die Oberfläche
  laden aus einem Archiv nur die eigene Bibliothek, die Sprachdateien kommen
  aus der Anlage oder aus dem Archiv selbst.
* **Die Vorklimatisierung liest den Abfahrts-Assistenten jetzt über dessen
  Leseendpunkt.** Bis 1.1.16 lauschte sie zwei Sekunden je Minute auf
  `<präfix>/ABFAHRT_IN` und `<präfix>/OK`; der Abfahrts-Assistent sendet
  beide seit 1.6.13 ohne Retain, und so löste sie praktisch nie aus. Jetzt
  fragt das Plugin jede Minute `termin.php` des Abfahrts-Assistenten auf
  demselben LoxBerry (`127.0.0.1`, Port aus `general.json`, ohne Anmeldung,
  rein lesend) und nimmt `OK`, `ABFAHRT_IN` und `ALTER`. Ausgelöst wird nur
  bei einem Stand, der höchstens fünf Minuten alt ist. Fehlt der
  Abfahrts-Assistent (Ordner `abfahrtsassistent`), ist er veraltet oder
  antwortet er nicht, bleibt die Vorklimatisierung aus; der Reiter
  Einstellungen sagt, wenn er nicht installiert ist, das Protokoll nennt den
  Grund, und der Reiter Test hat eine eigene Zeile. Das Feld „Themen-Präfix
  des Abfahrts-Assistenten" entfällt; der gespeicherte Wert bleibt in der
  Konfiguration, damit ältere Sicherungsdateien gültig bleiben.

Gemessen in WSL/Ubuntu (PHP 8.3.6) mit 57 Fällen
(`Pruefung-MGiSmart-1.1.17/`): an einem eigenen Broker, der das Retain-Bit
jedes empfangenen Pakets mitschreibt und wahlweise die Anmeldung abweist,
Abonnements ablehnt oder Löschungen verwirft; die Pfade ab `/` in einem
eigenen Wurzelbaum; die Vorklimatisierung gegen den echten `termin.php` des
veröffentlichten Abfahrts-Assistenten 1.6.14. Vorher 39 bzw. 12 rote Fälle,
nachher keiner. `mosquitto-clients`
ist in der Messumgebung nicht installiert; an seiner Stelle standen
Attrappen. **Nicht am Gerät gemessen** und nicht an einem echten Broker.

## Lizenz

MIT — siehe [LICENSE](LICENSE).
