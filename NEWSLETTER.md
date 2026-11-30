# Newsletter in FoodCoopShop (LieblingsSpeis)

Stand: 2026-11-30, Branch `lieblingsspeis`. Dieses Dokument beschreibt das gesamte Newsletter-Modul: Anmeldung, Abonnent:innen und Sperrliste, Kampagnen mit Editor und Vorlagen, Spam-Check, Versand (Mailweg, Drosselung, Termin), Befehle, Berechtigungen und die rechtlichen Punkte.

Ziel war, rapidmail abzulösen. Das Modul ist ein Teil des Forks und ist nicht Teil des Originalprojekts.

## Inhalt

* [Ein- und Ausschalten](#ein--und-ausschalten)
* [Anmeldung und Abmeldung (öffentlich)](#anmeldung-und-abmeldung-öffentlich)
* [Abonnent:innen und Sperrliste](#abonnentinnen-und-sperrliste)
* [Abgleich mit Kundenkonten](#abgleich-mit-kundenkonten)
* [Kampagnen](#kampagnen)
* [Editor, Bausteine, Vorlagen, Platzhalter, Bilder](#editor-bausteine-vorlagen-platzhalter-bilder)
* [Größenprüfung](#größenprüfung)
* [Spam-Check](#spam-check)
* [Testmail](#testmail)
* [Webansicht und Abmeldelink](#webansicht-und-abmeldelink)
* [Mailweg und Drosselung](#mailweg-und-drosselung)
* [Scaleway einrichten](#scaleway-einrichten)
* [Versand, Termin und Fortschritt](#versand-termin-und-fortschritt)
* [Cron-Befehle](#cron-befehle)
* [Berechtigungen](#berechtigungen)
* [Rechtliches](#rechtliches)
* [Offene Punkte](#offene-punkte)

## Ein- und Ausschalten

Das ganze Modul schaltet die Einstellung `FCS_NEWSLETTER_ENABLED` (Einstellungen) ein oder aus. Ist sie aus, liefert `/newsletter` eine 404-Seite, es gibt keinen Teaser auf der Startseite und keine Bestätigungsmails aus dem Kundenkonto. Der Menüpunkt „Newsletter“ im Admin-Bereich erscheint nur, wenn sie an ist.

## Anmeldung und Abmeldung (öffentlich)

| URL | Zweck |
|---|---|
| `/newsletter` | Anmeldeseite (GET) und Anmeldung (POST). Der Anmeldeblock auf der Startseite sendet an dieselbe Stelle. |
| `/newsletter/danke` | Gleiche Rückmeldung für neue, offene und bereits aktive Adressen. Es wird nicht verraten, ob eine Adresse schon existiert. |
| `/newsletter/bestaetigen/{token}` | Double-Opt-in. GET zeigt nur eine Seite mit Knopf und ändert nichts (Link-Scanner lösen so nichts aus). POST bestätigt. Mögliche Ergebnisse: bestätigt, abgelaufen, ungültig. |
| `/newsletter/abmelden/{token}` | GET zeigt nur das Formular. POST mit CSRF-Token meldet ab. |
| `/newsletter/online/{kampagne}/{token}` | Webansicht einer versendeten Kampagne (siehe unten). |

Ablauf der Anmeldung:

1. Formular mit Name, E-Mail und Einwilligung (Pflicht). Der Einwilligungstext wird zusammen mit Zeitpunkt und IP gespeichert.
2. Der Eintrag ist `pending`, eine Bestätigungsmail mit Link geht raus. Der Link ist 7 Tage gültig.
3. Nach Klick auf „Bestätigen“ ist der Eintrag `active`.

Schutz gegen Missbrauch: Honeypot-Feld, höchstens 10 Anmeldungen pro Stunde und IP, und eine erneute Bestätigungsmail bei `pending` höchstens einmal pro Stunde.

Abmeldung: Jede Newsletter-Mail enthält einen Abmeldelink im Footer. Mail-Programme, die den Header `List-Unsubscribe-Post` auswerten, melden ohne Seitenaufruf ab (RFC 8058, One-Click). Das Ergebnis ist der Text „Du bist abgemeldet.“

## Abonnent:innen und Sperrliste

Die Liste ist eine eigene Tabelle und getrennt von den Kundenkonten.

Status:

| Status | Bedeutung |
|---|---|
| `pending` | Anmeldung noch nicht bestätigt |
| `active` | Empfängt den Newsletter |
| `unsubscribed` | Abgemeldet (durch den Link, durch Admin oder durch das Kundenkonto) |
| `bounced` | Permanente Zustellfehler, siehe Sperrliste |

Quelle (Spalte `source`): Startseite, Kundenkonto, Import, Admin.

Admin-Seite `/admin/newsletter-subscribers`: Suche, Filter nach Status und Quelle, Einwilligung mit Datum und IP, manuelles Abmelden und CSV-Export (Semikolon, UTF-8 mit BOM; Zellen mit Formeln werden entschärft).

**Sperrliste.** Adressen, bei denen der Versanddienst eine Zustellung dauerhaft verhindert, landen auf der Sperrliste und werden nicht mehr angeschrieben. Gründe:

| Grund | Auslöser |
|---|---|
| Bounce (permanent) | Der Versanddienst meldet einen dauerhaften Zustellfehler, z. B. unbekanntes Postfach |
| Complaint | Empfänger:in hat die Mail als Spam gemeldet |
| Transient-Serie | 3 vorübergehende Bounces innerhalb von 7 Tagen |

In der Abonnent:innen-Liste zeigt die Spalte „Gesperrt (SES)“ den Grund. Mit „Entsperren“ wird eine einzelne Adresse wieder freigegeben. Das ist nur sinnvoll, wenn der Fehler behoben ist (z. B. die Adresse wurde korrigiert). Die Sperrliste wird beim Versand geprüft; gesperrte Adressen werden übersprungen.

Die Meldungen kommen über den Rückkanal des Versanddienstes: bei Scaleway über den Webhook `/tem/events`, bei Amazon SES über `/ses/events` (siehe [Scaleway einrichten](#scaleway-einrichten)).

## Abgleich mit Kundenkonten

Newsletter-Einträge und Kundenkonten werden per E-Mail-Adresse zusammengeführt (ohne Groß-/Kleinschreibung, getrimmt):

* Wer ein Konto mit einer Adresse anlegt, die schon aktiv im Newsletter steht, wird verknüpft und bekommt keine zweite Bestätigung.
* Wer im Konto „Newsletter“ anhakt und keinen aktiven Eintrag hat, bekommt eine Double-Opt-in-Mail.
* Wer im Konto abhakt, wird `unsubscribed`. Die Abmeldung per Link setzt die Einstellung im Konto ebenfalls zurück.
* Ändert jemand seine E-Mail-Adresse im Konto, wird der verknüpfte Eintrag mitgeändert.
* Wird ein Konto gelöscht, bleibt der Newsletter-Eintrag ohne Verknüpfung erhalten.

Der Abgleich läuft als Listener beim Speichern des Kundenkontos. Fehler werden protokolliert und blockieren das Speichern des Kontos nicht.

Für bestehende Kunden mit Newsletter-Häkchen gibt es `bin/cake newsletter sync_customers` (idempotent).

## Kampagnen

Eine Kampagne ist ein Entwurf mit Betreff, Vorschautext (Preheader), Absender (optional) und Inhalt. Status: `draft`, `sending`, `sent`.

Im Admin-Bereich unter „Newsletter“ → „Kampagnen“:

* Liste mit Status, Empfänger:innen, verschickt und Fehlern.
* Neu anlegen (leer oder aus einer Vorlage), kopieren, Entwurf löschen.
* Entwürfe sind bearbeitbar. Versandte Kampagnen sind schreibgeschützt (der Server antwortet dann mit 409).
* Versand planen oder sofort senden (siehe [Versand, Termin und Fortschritt](#versand-termin-und-fortschritt)).
* Nach dem Versand: Fortschritt (aktualisiert sich alle 5 Sekunden) und Vorschau in Desktop- und Handy-Ansicht.

Absender: Standard ist die Einstellung „Absendername“ bzw. „Absenderadresse“ (`FCS_NEWSLETTER_SENDER_NAME`, `FCS_NEWSLETTER_SENDER_EMAIL`). Leer heißt: Standard-Absender der Installation. Ein Absender am Entwurf überschreibt die Einstellung.

## Editor, Bausteine, Vorlagen, Platzhalter, Bilder

Der Editor ist ein Baukasten aus Bausteinen (Überschrift, Text, Bild, Knopf, Trenner, Abstand, Produkte aus dem Shop, Blog-Beitrag, Hinweis u. a.). Bedienung:

* Blöcke per Drag & Drop sortieren, Rückgängig, automatisches Speichern.
* Textbausteine mit Formatierung (Fett, Links, **Aufzählung und nummerierte Liste** über die Schaltflächen der Leiste).
* Vorschau für Desktop und Handy.
* Prüfpanel: zeigt den Spam-Check und die Größenprüfung; ein Klick auf einen Fund springt zum Block.

**Bausteine und Vorlagen** (`/admin/newsletter-templates`): Ein gespeicherter Baustein kann in andere Kampagnen eingefügt werden. Eine Vorlage ist ein ganzer Entwurf, aus dem neue Kampagnen entstehen. Umbenennen und Löschen sind möglich.

**Platzhalter.** In Betreff und Text können Platzhalter stehen. Die Redaktion schreibt sie so:

| Platzhalter | Ergebnis |
|---|---|
| `{{vorname}}` | Vorname der Empfängerin / des Empfängers |
| `{{nachname}}` | Nachname |
| `{{email}}` | E-Mail-Adresse |
| `{{vorname\|liebe Mitglieder}}` | Vorname, wenn leer der Ersatztext (`\|` trennt) |
| `{{webansicht_url}}` | Link „Diese Mail im Browser ansehen“ |
| `{{abmeldelink}}` | Abmeldelink (der Footer mit Abmeldung ist ohnehin immer dabei) |

Im Editor werden die Platzhalter als Text eingetragen; die Vorschau zeigt Beispielwerte.

**Bilder.** Hochladen im Editor. Große Bilder werden auf 1200 px Breite verkleinert und unter `webroot/files/images/newsletter/` gespeichert. Der Bildnachweis-Text wird nicht vom Newsletter, sondern von den Startseiten-Blöcken verwendet.

**Impressum.** Der Pflicht-Fußbereich jeder Mail enthält einen Link auf `/impressum` und die Adresse der Foodcoop aus der Konfiguration. Die Seite `/impressum` muss als Infoseite unter dieser Adresse existieren.

## Größenprüfung

Jede Kampagne wird vor dem Versand auf die Größe der fertigen Mail geprüft (HTML plus Bilder, Textteil, Zuschlag für Header):

| Stufe | Standard | Wirkung |
|---|---|---|
| Warnung | ab 200 KB | Ampel rot im Prüfpanel, Versand möglich |
| Stopp | ab 500 KB | Versand wird verweigert |

Einstellungen: `FCS_NEWSLETTER_SIZE_WARNING_KB` und `FCS_NEWSLETTER_SIZE_STOP_KB`. Die Stopp-Grenze darf nicht unter der Warnung liegen. Die Liste der größten Bilder hilft beim Verkleinern.

Hintergrund: Gmail kürzt Mails ab etwa 102 KB HTML („Nachricht gekürzt“). Die Warnung im Spam-Check (siehe unten) greift dafür früher.

## Spam-Check

Der Spam-Check prüft Betreff, Vorschautext, Inhalt, Bilder, Links, Absender und Mailheader und vergibt eine Punktzahl von 100 mit Ampel. Die Regeln stehen in `config/newsletter_spamcheck.php`, die Texte der Meldungen in `config/newsletter_spamcheck_messages.php`.

Eigene Anpassungen gehören in `config/newsletter_spamcheck.custom.php`. Diese Datei gibt nur die abweichenden Schlüssel zurück und wird über die Standardwerte gelegt, damit Updates nicht überschrieben werden.

Stufen:

| Stufe | Farbe | Bedeutung |
|---|---|---|
| Fehler | rot | Deutlicher Mangel. Vor Testmail und Versand muss die Redaktion bestätigen, dass sie die Fehler gelesen hat („Ich habe die Fehler gelesen“). |
| Warnung | gelb | Sollte behoben werden. |
| Hinweis | blau | Verbesserungsvorschlag. |
| Info | grau | Nur zur Information, zählt nicht in die Punkte. |

Wichtige Prüfungen (Auswahl, Stand der Regeln):

* **Betreff:** fehlt, Länge (Richtwert 30 bis 60 Zeichen), GROSSSCHREIBUNG, mehrere Satzzeichen, Werbewörter, Emojis, Platzhalter ohne Ersatz.
* **Vorschautext:** fehlt, Länge, gleich wie der Betreff, versteckter Text.
* **Inhalt:** leer, nur Bild ohne Text, Verhältnis Text zu Bild (mindestens 60 % Text, sonst Warnung, wenn wenig Text), Werbewörter, Platzhaltertext („Lorem ipsum“, „TODO“), Schriftgröße, versteckter Text, niedriger Kontrast, Skripte und Formulare im HTML.
* **Bilder:** Alt-Text fehlt (auch bei verlinkten Bildern), Dateigröße (Warnung ab 200 KB, Fehler ab 1 MB), Gesamtgewicht, Breite über 600 px, Daten-URIs.
* **HTML-Größe:** Warnung ab 90 KB, Fehler ab 102 KB.
* **Links:** Anzahl (Warnung ab 25/50), Link-Verkürzer, IP-Adressen als Ziel, Linktext passt nicht zum Ziel, unverschlüsselt (http), leere Links, nicht ersetzte Platzhalter, nicht erreichbare Links (Prüfung über das Netz), Sperrlisten.
* **Abmeldung und Impressum:** Abmeldelink fehlt (Fehler), Impressum fehlt, `List-Unsubscribe` fehlt oder nicht per https.
* **Absender und DNS:** SPF, DKIM und DMARC der Absenderdomain (wenn DNS-Abfragen möglich sind), Freemail-Absender, „noreply“-Adressen.
* **Textteil:** fehlt oder ist sehr kurz.

Der Spam-Check ist eine Hilfe, kein Urteil. Die Punkte sind Faustregeln. Wer die Meldung versteht, kann sie bewusst übergehen.

Die Prüfung läuft beim Öffnen der Vorschau, über „Erneut prüfen“ und vor Testmail und Versand. Netzfehler blockieren nie.

## Testmail

Im Editor „Testmail“ an eine Adresse. Die Testmail geht über dieselbe Warteschlange und denselben Mailweg wie der Versand, mit dem Betreff-Präfix „[Test] “. Sie enthält keinen Abmeldelink mit Token, weil sie zu keiner Abonnent:in gehört.

Auf der Seite „Einstellungen“ gibt es einen Testmail-Button. Die Mail zeigt den aktiven Mailweg. Ist ein Mailweg gewählt, der nicht vollständig eingerichtet ist (z. B. Scaleway ohne Zugangsdaten), wird der Standard-Mailweg genommen und die Seite warnt.

## Webansicht und Abmeldelink

* **Webansicht** (`/newsletter/online/{kampagne}/{token}`): Jede Mail enthält „Diese Mail im Browser ansehen“. Ausgeliefert wird nur eine versendete Kampagne. Das Token ist an Kampagne und Security-Salt gebunden, fremde Kampagnen lassen sich nicht über zählende IDs abrufen.
* **Abmeldelink** (`/newsletter/abmelden/{token}`): Im Footer jeder Kampagne. Das Token gilt für die Abonnent:in und bleibt bei einer Neuanmeldung nicht erhalten, sondern wird neu erzeugt.

## Mailweg und Drosselung

Die Einstellung `FCS_MAIL_TRANSPORT` bestimmt den Mailweg für **alle** Mails, die über die Warteschlange gehen (Bestellungen, Erinnerungen, Passwort, Anmeldung, Testmails und Newsletter):

| Wert | Mailweg |
|---|---|
| `tem` (empfohlen) | Scaleway Transactional Email über die SMTP-Schnittstelle (aus den `FCS_TEM_*`-Einstellungen gebaut) |
| `own_smtp` (Standard der Einstellung) | eigener SMTP-Server (EmailTransport `default`) |
| `relay` | externer Relay-Dienst (EmailTransport `relay`) |
| `ses` | Amazon SES über die SMTP-Schnittstelle (aus den `FCS_SES_*`-Einstellungen gebaut) |

Der Wert `tem` steht nur zur Verfügung, wenn die Umsetzung aus dem Branch `feature/scaleway-tem` eingebaut ist (siehe [Offene Punkte](#offene-punkte)).

Ist `tem`, `relay` oder `ses` gewählt, aber nicht vollständig konfiguriert, wird `default` genommen und ein Log-Eintrag geschrieben. Die Einstellung wird bei jedem Versandschritt frisch aus der Datenbank gelesen; ein Umschalten wirkt sofort.

Zugangsdaten für `default` und `relay` stehen in `config/credentials.php` (Beispiel):

```php
'EmailTransport' => [
    'default' => ['className' => 'Smtp', 'host' => 'mail.eigener-server.example', 'port' => 587, 'tls' => true, 'username' => '…', 'password' => '…'],
    'relay'   => ['className' => 'Smtp', 'host' => 'smtp.relay-anbieter.example', 'port' => 587, 'tls' => true, 'username' => '…', 'password' => '…'],
],
```

Für eine eigene Absenderadresse (Subdomain) müssen SPF und DKIM beim gewählten Dienst eingerichtet sein.

Drosselung:

* `FCS_MAIL_MAX_PER_MINUTE` (Standard 60): Obergrenze aller Mails pro Minute, gleitendes 60-Sekunden-Fenster. 0 = unbegrenzt. Die Warteschlange wartet, wenn die Grenze erreicht ist.
* `FCS_NEWSLETTER_SENDS_PER_MINUTE` (Standard 20): Newsletter-Mails pro Minute. Der Newsletter wird damit in Portionen verschickt; bei 250 Adressen dauert das rund 13 Minuten.

Jede Newsletter-Mail ist mehrteilig (HTML und Text) und hat die Header `List-Unsubscribe`, `List-Unsubscribe-Post: List-Unsubscribe=One-Click` und `Precedence: bulk`.

## Scaleway einrichten

Der empfohlene Mailweg ist Scaleway Transactional Email (Scaleway, Frankreich). Er wird gewählt, wenn `FCS_MAIL_TRANSPORT = tem` ist. Die Zugangsdaten stehen in den Einstellungen unter „Scaleway TEM“:

| Einstellung | Wert |
|---|---|
| `FCS_TEM_SMTP_HOST` | leer = `smtp.tem.scaleway.com` |
| `FCS_TEM_SMTP_PORT` | 587 (STARTTLS, Standard), 2587 (STARTTLS), 465 oder 2465 (implizites TLS) |
| `FCS_TEM_SMTP_USERNAME` | Projekt-ID aus der Scaleway-Konsole |
| `FCS_TEM_SMTP_PASSWORD` | API-Secret-Key mit Berechtigung für Transactional Email. Wird verschlüsselt gespeichert. |

Schritte (einmalig, in der Scaleway-Konsole und im Shop):

1. Projekt anlegen und **Transactional Email** aktivieren.
2. **Absenderdomain** (oder Subdomain) hinzufügen und die angezeigten DNS-Einträge für SPF und DKIM setzen. Warten, bis die Domain verifiziert ist. [PRÜFEN: Schritte und Einträge laut aktueller Scaleway-Dokumentation]
3. **DMARC** eintragen, zunächst mit `p=none`, damit Fehler sichtbar werden, bevor die Richtlinie verschärft wird.
4. **API-Schlüssel** mit Berechtigung für Transactional Email anlegen (Secret Key).
5. Im Shop: Mailweg auf `tem` stellen, Projekt-ID und Secret Key eintragen und eine Testmail senden.
6. **Webhook** in Scaleway für die Ereignisse `email_dropped` (dauerhafter Fehler), `email_deferred` (vorübergehender Fehler) und `email_spam` (Beschwerde) auf `https://<shop>/tem/events` (POST) einrichten. Die Signaturprüfung ist noch nicht bestätigt, siehe [Offene Punkte](#offene-punkte).

Die Meldungen (Bounces, Beschwerden) werden in die Sperrliste übernommen; die Auswertung entspricht der des SES-Rückkanals.

### Amazon SES (weiterhin wählbar)

Amazon SES ist als Option `ses` weiterhin im Mailweg-Schalter verfügbar. Die Einstellungen heißen `FCS_SES_REGION`, `FCS_SES_SMTP_HOST`, `FCS_SES_SMTP_PORT`, `FCS_SES_TLS`, `FCS_SES_SMTP_USERNAME` und `FCS_SES_SMTP_PASSWORD`. Der Rückkanal kommt über SNS an `https://<shop>/ses/events`. Die Einrichtung in der AWS-Konsole (Identität, DKIM, MAIL-FROM-Domain, DMARC, Konfigurationssatz mit SNS-Thema, HTTPS-Abonnement, Sandbox) ist nur nötig, wenn Amazon SES tatsächlich genutzt wird. Sie ist in diesem Dokument nicht mehr beschrieben. [PRÜFEN: Ob SES als Option bleibt; sonst Abschnitt streichen.]

Die Meldungen aus SES landen in der Tabelle `ses_events` und führen zur Sperrliste. Siehe [Offene Punkte](#offene-punkte) zum Konfigurationssatz.

## Versand, Termin und Fortschritt

Ablauf eines Versands:

1. Beim Start wird die Kampagne gerendert und alle `active` Abonnent:innen werden als Empfänger:innen eingetragen (jede Adresse nur einmal pro Kampagne). Die Kampagne ist danach gesperrt.
2. Es wird ein Versand-Job in die Warteschlange gelegt. Er verschickt je Minute höchstens `FCS_NEWSLETTER_SENDS_PER_MINUTE` Mails und plant den nächsten Schritt eine Minute später ein.
3. Jeder Empfänger wird atomar von `queued` auf `sending` gesetzt, bevor die Mail rausgeht. So wird keine Adresse doppelt beliefert, auch bei mehreren Workern.
4. Danach `sent` bzw. `failed` (mit Fehlertext). Inzwischen abgemeldete oder gesperrte Adressen werden `skipped`.
5. Sind keine Empfänger mehr offen, ist die Kampagne `sent`.

Termin: Ein Entwurf kann einen Versandtermin in Ortszeit bekommen (Feld „Versand planen“). Der Termin muss in der Zukunft liegen, leer heißt: Planung aufheben. „Sofort senden“ fragt vorher nach und startet den Versand direkt. Fällige geplante Kampagnen startet `bin/cake newsletter send_due` (Cron, alle 5 Minuten).

Fortschritt: Status, Gesamt, wartend, verschickt, fehlgeschlagen und übersprungen. Die Anzeige aktualisiert sich alle 5 Sekunden.

Abbruch: Stoppt der Worker, stößt `bin/cake newsletter resume <id>` den Versand wieder an. Empfänger, die im Status `sending` hängen geblieben sind, bleiben unangetastet, weil sie schon zugestellt sein könnten. Nur mit `--retry-stuck <minuten>` werden sie erneut eingereiht; das kann zu einer Doppelzustellung führen und ist bewusst manuell.

## Cron-Befehle

| Befehl | Häufigkeit | Zweck |
|---|---|---|
| `bin/cake queue run` | wie im Original (Worker per Cron, Laufzeit 6 Minuten) | Warteschlange: alle Mails, auch der Newsletter |
| `bin/cake newsletter send_due` | alle 5 Minuten | geplante Kampagnen starten |
| `bin/cake newsletter purge_pending` | täglich | abgelaufene, unbestätigte Anmeldungen löschen |

Weitere Befehle (für Betrieb und Fehlersuche):

```sh
bin/cake newsletter status                 # Übersicht Liste, Mailweg, Kampagnen
bin/cake newsletter status <id>            # Fortschritt einer Kampagne (JSON)
bin/cake newsletter sync_customers         # Kund:innen mit Newsletter-Häkchen übernehmen
bin/cake newsletter create_test_campaign   # Entwurf mit Beispielbausteinen
bin/cake newsletter render <id> --out datei.html
bin/cake newsletter send_test <id> <email> # Testmail über die Warteschlange
bin/cake newsletter start <id>             # Versand anstoßen
bin/cake newsletter resume <id> [--retry-stuck 30]
bin/cake newsletter process <id>           # eine Portion sofort, ohne Warteschlange
bin/cake newsletter import_library         # Standard-Bausteine und -Vorlage aus config/newsletter_library.json
bin/cake newsletter import_archive --dir <ordner> [--dry-run]   # versendete Newsletter aus .eml-Dateien übernehmen
bin/cake newsletter_seed [anzahl]          # Testdaten (nur Test-Installationen)
bin/cake newsletter_seed --reset           # Testdaten entfernen
```

`newsletter_seed` läuft nur, wenn Debug an ist oder alle konfigurierten Mailwege auf einen Testserver zeigen. Die Testdaten nutzen nur Beispieldomains und sind mit `[SEED]` markiert.

## Berechtigungen

| Bereich | Wer |
|---|---|
| Newsletter-Verwaltung (Kampagnen, Vorlagen, Bausteine, Abonnent:innen, Sperrliste, Spam-Check, Versand) | Superadmin und Admin |
| Anmeldung, Bestätigung, Abmeldung | alle, öffentlich (Token) |
| Einstellungen des Mailwegs und Newsletters | Superadmin (wie alle Einstellungen) |
| Webansicht | öffentlich, nur versendete Kampagnen |

## Rechtliches

* **Einwilligung:** Anmeldung nur mit aktivem Häkchen (Double-Opt-in). Gespeichert werden Einwilligungstext, Zeitpunkt und IP. Der Text ist in den Einstellungen änderbar (`FCS_NEWSLETTER_CONSENT_TEXT`).
* **Datenschutzerklärung:** Der Link zur Datenschutzerklärung wird im Anmeldeformular automatisch ergänzt. Sie muss Versand, Speicherung der Einwilligung und die Sperrliste beschreiben.
* **Abmeldung:** Jede Mail hat einen Abmeldelink und den One-Click-Header.
* **Impressum:** Jede Mail hat einen Link auf `/impressum`.
* **Tracking:** Klick- und Öffnungs-Tracking ist für den Newsletter-Versand abgeschaltet (Entscheidung des Auftraggebers). Die Datenschutzerklärung (Abschnitt 3.6.3) sagt, dass bei Newsletter-Mails Öffnungen und Klicks nicht erfasst werden. Der Newsletter-Code setzt keine Öffnungs-Pixel.

## Offene Punkte

Für den Auftraggeber zu entscheiden oder zu klären:

* **SES-Konfigurationssatz (nur falls SES genutzt wird):** Im Code wird kein Konfigurationssatz an die Mails gehängt (kein Header `X-SES-CONFIGURATION-SET`). Bounces und Complaints kommen nur, wenn der Konfigurationssatz für die Absenderidentität als Standard hinterlegt ist oder ein Header ergänzt wird. Bitte in der SES-Konsole prüfen.
* **Sperrliste:** Wie lange gesperrte Adressen gespeichert werden und ob die Sperre bei Löschung des Kontos bleibt, ist zu entscheiden.
* **Impressum:** Die Seite `/impressum` muss als Infoseite bestehen.
* **Cron:** Die drei Cron-Befehle müssen im Betrieb eingerichtet sein (siehe oben).
* **Editor-Prüfpanel am Handy:** Die Ansicht als fixierte Leiste ist noch nicht gebaut.
* **Entprellte Prüfung:** Der Spam-Check läuft beim Öffnen, bei „Erneut prüfen“ und vor Versand, nicht nach jeder Änderung.
* **Öffnungs- und Klick-Tracking:** abgeschaltet, nicht gebaut (siehe oben).
* **Texte im Code:** Die Texte der öffentlichen Seiten sind deutsch im Code, nicht über die .po-Dateien. Einstellungs-Labels sind in de_DE und en_US übersetzt.
* **Schema-Lock:** `config/Migrations/schema-dump-default.lock` ist nicht aktualisiert; beim Upstream-PR mit `bin/cake migrations dump` neu erzeugen.
