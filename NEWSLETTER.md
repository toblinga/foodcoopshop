# Newsletter in FoodCoopShop (LieblingsSpeis)

Stand: 2026-12-07, Branch `lieblingsspeis`. Dieses Dokument beschreibt das gesamte Newsletter-Modul: Anmeldung, Abonnent:innen und Sperrliste, Kampagnen mit Editor und Vorlagen, Spam-Check, Versand (Mailweg, Drosselung, Termin), Befehle, Berechtigungen und die rechtlichen Punkte.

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
* [Amazon SES einrichten](#amazon-ses-einrichten)
* [Mail-Protokoll](#mail-protokoll)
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
| `/newsletter/abmelden` | Abmelden ohne persönlichen Link: Adresse eingeben, der Abmeldelink kommt per E-Mail (nur bei aktiver Anmeldung, höchstens einmal in 10 Minuten je Adresse und still höchstens 3 Links je IP und Stunde). Die Antwort ist immer gleich, ausgetragen wird erst über den Link. |
| `/newsletter/abmelden/{token}` | GET zeigt nur das Formular. POST mit CSRF-Token meldet ab. |
| `/newsletter/online/{kampagne}/{token}` | Webansicht einer versendeten Kampagne (siehe unten). |

Ablauf der Anmeldung:

1. Formular mit Name, E-Mail und Einwilligung (Pflicht). Der Einwilligungstext wird zusammen mit Zeitpunkt und IP gespeichert.
2. Der Eintrag ist `pending`, eine Bestätigungsmail mit Link geht raus. Der Link ist 7 Tage gültig.
3. Nach Klick auf „Bestätigen“ ist der Eintrag `active`.

Schutz gegen Missbrauch (Bots tragen fremde Adressen ein, „Subscription Bombing“), für Besucher:innen unsichtbar und ohne externen Dienst, siehe `NewsletterSignupGuard`, `NewsletterIpFilter` und `NewsletterCaptchaService`. Einstellbar unter Newsletter > Anmeldeschutz (nur Admin und Superadmin). Reihenfolge der Prüfungen:

- Zuerst IP-Sperrliste und Länderfilter: Adressen aus einem gesperrten IPv4/IPv6-Bereich (CIDR) und, solange der Länderfilter an ist (Standard), Adressen außerhalb der erlaubten Länder (Standard AT, DE, CH) => still verworfen (`ip_blocked`, `country_not_allowed`). Adressen ohne Eintrag in den Länderdaten gelten als „außerhalb“. Die Ausnahmeliste (erlaubte Bereiche) geht Sperrliste und Länderfilter vor. Sind keine Länderdaten geladen, prüft die Anmeldung nur die Sperrliste und schreibt einmal am Tag eine Warnung ins Fehlerprotokoll.
- Länderdaten: Delegationsdatei des RIPE NCC (frei, ohne Konto), Land der Registrierung des Adressbereichs. Laden mit `bin/cake newsletter update_country_ranges` (oder Knopf auf der Admin-Seite), danach monatlich über den FCS-Cronjob „NewsletterCountryRanges“ (am 3., ab 04:40).
- In der Abonnent:innen-Liste gibt es je Eintrag mit IP den Knopf „IP-Adressbereich sperren“ (Vorschlag IPv4 /24, IPv6 /48).
- ALTCHA (https://altcha.org, MIT-Lizenz): Beim Absenden löst der Browser kurz eine Rechenaufgabe (Proof-of-Work, selbst ausgeliefert unter `webroot/js/vendor/altcha`, keine Cookies, kein Drittanbieter). Fehlende oder falsche Lösung => still verworfen (`captcha_failed`); jede Lösung gilt nur einmal. Auch auf „Abmeldelink anfordern“. Ohne JavaScript ist keine Anmeldung über das Formular möglich.
- Honeypot-Feld (per CSS versteckt): ausgefüllt => still verworfen, Antwort wie bei echter Anmeldung.
- Signierter Zeitstempel (HMAC mit dem Security-Salt) im Formular: fehlt, manipuliert oder schneller als 3 Sekunden abgeschickt => still verworfen. Länger als 2 Stunden offen => Hinweis „Bitte schicke es noch einmal ab“, die Eingaben bleiben stehen.
- Bestätigungsmails über die Website: höchstens 1 pro IP und Stunde und 20 in 24 Stunden insgesamt; darüber hinaus still verworfen. Beim Erreichen des Tageslimits steht einmal am Tag eine Warnung im Fehlerprotokoll. Anmeldungen aus dem Kundenkonto zählen nicht mit.
- Eine unbestätigte (`pending`) Adresse bekommt über das Formular frühestens nach 24 Stunden wieder eine Bestätigungsmail.
- Ein bereits aktiver Eintrag bekommt bei erneuter Anmeldung keine Mail, die Antwort ist trotzdem dieselbe.
- Unzustellbare Adressen (Status „unzustellbar“ oder auf der SES-Sperrliste wegen Bounce/Beschwerde) bekommen nie wieder eine Bestätigungsmail, auch nicht über das Kundenkonto (`undeliverable` im Protokoll, ohne Adresse). Freigeben: „Entsperren“ in der Abonnent:innen-Liste. Abgemeldete können sich jederzeit neu anmelden.
- Bewusst ohne sichtbare Meldung „zu viele Anmeldungen“: Abgewiesene sehen dieselbe Danke-Seite, Bots merken nichts von der Bremse.
- Verworfene Versuche stehen knapp im `debug.log` („Newsletter-Anmeldung verworfen: <Grund> (Formular: …)“), ohne Adresse und IP, und lösen keine Fehler-Mail aus.

Die Grenzwerte stehen in `config/app_config.php` unter `app.newsletterSignupProtection` und lassen sich in `config/custom_config.php` überschreiben; Werte, die auf der Admin-Seite „Anmeldeschutz“ gespeichert sind, gehen vor (Mails je IP/Stunde, Mails je Tag, Mindest- und Höchstzeit, Länderfilter, Länder, ALTCHA an/aus und Schwierigkeit), z. B. `'app' => ['newsletterSignupProtection' => ['maxConfirmationMailsPerDay' => 50]]` (Schlüssel: `minSeconds`, `maxSeconds`, `maxConfirmationMailsPerIpPerHour`, `maxConfirmationMailsPerDay`, `resendPendingAfterHours`, `maxUnsubscribeLinkMailsPerIpPerHour`).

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

Die Meldungen kommen über den Rückkanal des Versanddienstes: über SNS an `/ses/events` (siehe [Amazon SES einrichten](#amazon-ses-einrichten)).

**Rückmeldungen und Aufbewahrung.** Die Admin-Seite „Rückmeldungen“ (`/admin/newsletter-ses-events`) listet Bounces und Beschwerden (Meldungen ohne Mailtyp, also ohne SES-Tag `mail_type`, als „nicht markiert“) der letzten `FCS_SES_FEEDBACK_RETENTION_DAYS` Tage (Einstellung „SES-Rückmeldungen: Aufbewahrung in Tagen“, Standard 30, mindestens 7) und nennt den Zeitraum oben auf der Seite. Ältere Meldungen löscht der Cronjob „Mail-Protokoll aufräumen“. Die Sperre selbst steht in der Sperrliste und im Status der Abonnent:in und bleibt davon unberührt. Meldungen zu Adressen, die noch gesperrt oder „unzustellbar“ sind, bleiben trotzdem gespeichert, bis die Adresse entsperrt ist: „Entsperren“ setzt den Status nur dann auf aktiv zurück, wenn es eine SES-Meldung zur Adresse gibt.

Zustellmeldungen (Delivery, DeliveryDelay) und Ablehnungen (Reject) werden ebenfalls gespeichert, aber nur im [Mail-Protokoll](#mail-protokoll) angezeigt. Sie wirken nicht auf die Sperrliste.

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

**Vorschautext automatisch.** Bleibt das Feld „Vorschautext“ leer, setzt der Server beim Rendern einen Vorschautext aus dem sichtbaren Text der Mail ein (`NewsletterPreheaderService`): die ersten rund 90 bis 110 Zeichen, an der Wortgrenze bzw. am Satzende gekürzt. Übersprungen werden Platzhalter wie `{{vorname}}`, Anrede-Zeilen („Hallo …“, „Liebe …“; bei „Liebe Mitglieder, heute …“ nur die Anrede) und Zeilen mit „Im Browser ansehen“ bzw. „Abmelden“. Eine Überschrift ohne Satzzeichen wird mit „–“ an den folgenden Text gehängt. Der Text kommt als verstecktes Element (`data-preheader`) direkt nach `<body>`. Vorschau, Testmail, Versand, Webansicht und HTML-Download verwenden denselben Text, der Textteil der Mail enthält ihn nicht. Ein eingetragener Vorschautext hat immer Vorrang. Der Editor zeigt den automatischen Text als Platzhalter und als Zeile „Automatisch: …“ unter dem Feld; er wird nach jedem Speichern aktualisiert.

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
* Vorschau für Desktop und Handy. „HTML herunterladen“ in der Vorschau speichert zuerst den aktuellen Stand und holt dann die Datei vom Server (`/admin/newsletter-campaigns/download/{id}`, `newsletter-<id>-<betreff>.html`, mit Platzhaltern wie `{{unsubscribe_url}}`, so wie die Mail gespeichert und verschickt wird). Bei versendeten Kampagnen steht der Knopf oben auf der Statusseite.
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
* **Vorschautext:** fehlt, Länge, gleich wie der Betreff, versteckter Text. Ist das Feld leer, meldet die Prüfung statt „fehlt“ nur einen Hinweis ohne Punktabzug (`PREHEADER_AUTO`, „Vorschautext wird automatisch aus dem Text erzeugt: …“) und prüft den erzeugten Text.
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

Im Editor „Testmail“ an eine Adresse. Die Testmail geht über dieselbe Warteschlange und denselben Mailweg wie der Versand, mit dem Betreff-Präfix „[Test] “. Sie enthält keinen Abmeldelink mit Token, weil sie zu keiner Abonnent:in gehört. Der Link „Abmelden“ führt auf `/newsletter/abmelden`.

Auf der Seite „Einstellungen“ gibt es einen Testmail-Button. Die Mail zeigt den aktiven Mailweg. Ist ein Mailweg gewählt, der nicht vollständig eingerichtet ist (z. B. SES ohne Zugangsdaten), wird der Standard-Mailweg genommen und die Seite warnt.

## Webansicht und Abmeldelink

* **Webansicht** (`/newsletter/online/{kampagne}/{token}`): Jede Mail enthält „Diese Mail im Browser ansehen“. Ausgeliefert wird nur eine versendete Kampagne. Das Token ist an Kampagne und Security-Salt gebunden, fremde Kampagnen lassen sich nicht über zählende IDs abrufen.
* **Abmeldelink** (`/newsletter/abmelden/{token}`): Im Footer jeder Kampagne. Das Token gilt für die Abonnent:in und bleibt bei einer Neuanmeldung nicht erhalten, sondern wird neu erzeugt. In der Webansicht steht kein Token, weil ihr Link weitergegeben werden kann: „Abmelden“ führt dort auf `/newsletter/abmelden`.

## Mailweg und Drosselung

Die Einstellung `FCS_MAIL_TRANSPORT` bestimmt den Mailweg für **alle** Mails, die über die Warteschlange gehen (Bestellungen, Erinnerungen, Passwort, Anmeldung, Testmails und Newsletter):

| Wert | Mailweg |
|---|---|
| `own_smtp` (Standard der Einstellung) | eigener SMTP-Server (EmailTransport `default`) |
| `relay` | externer Relay-Dienst (EmailTransport `relay`) |
| `ses` (empfohlen) | Amazon SES über die SMTP-Schnittstelle (aus den `FCS_SES_*`-Einstellungen gebaut), Region eu-north-1 |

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

## Amazon SES einrichten

Der empfohlene Mailweg ist Amazon SES in der Region **eu-north-1 (Stockholm)**. Er wird gewählt, wenn `FCS_MAIL_TRANSPORT = ses` ist. Die Einstellungen stehen unter „Amazon SES“:

| Einstellung | Wert |
|---|---|
| `FCS_SES_REGION` | `eu-north-1` (muss zur SES-Region passen) |
| `FCS_SES_SMTP_HOST` | leer = `email-smtp.<Region>.amazonaws.com` |
| `FCS_SES_SMTP_PORT`, `FCS_SES_TLS` | Port 587 mit STARTTLS (Standard) |
| `FCS_SES_SMTP_USERNAME`, `FCS_SES_SMTP_PASSWORD` | SMTP-Zugangsdaten aus der SES-Konsole. Das Passwort wird verschlüsselt gespeichert. |

Schritte (einmalig, in der AWS-Konsole und im Shop):

1. Region **eu-north-1** wählen und die Domain `lieblingsspeis.at` als Identität anlegen.
2. Die DKIM-Einträge (drei CNAME-Records) und die MAIL-FROM-Domain `mail.lieblingsspeis.at` bei DNS eintragen. Warten, bis die Identität verifiziert ist.
3. **DMARC** eintragen, zunächst mit `p=none`, z. B. `v=DMARC1; p=none; rua=mailto:post@lieblingsspeis.at`.
4. Einen **Konfigurationssatz** mit SNS-Thema anlegen und als Standard für die Identität setzen. Das HTTPS-Abonnement zeigt auf `https://<shop>/ses/events`. Ereignistypen der Event destination: *Hard bounces* und *Complaints* (Sperrliste) sowie *Deliveries*, *Rejects* und *Delivery delays* (Anzeige im Mail-Protokoll). *Opens* und *Clicks* bleiben aus (kein Tracking). Prüfen: Testmail senden und im Mail-Protokoll nachsehen, ob bei der Mail „Zugestellt“ erscheint; Bounce und Beschwerde lassen sich mit `bounce@simulator.amazonses.com` und `complaint@simulator.amazonses.com` testen.
5. Im Shop: Mailweg auf `ses` stellen, Zugangsdaten eintragen und eine Testmail senden.
6. Solange SES in der Sandbox ist, gehen nur Mails an verifizierte Adressen. Für den Betrieb den Produktionszugang beantragen.
7. **Auftragsverarbeitung:** Die AWS-DPA ist bei DSGVO-Kunden automatisch Vertragsbestandteil. Eintrag im Verarbeitungsverzeichnis nicht vergessen. [PRÜFEN: Absicherung mit Datenschutzstelle abstimmen]

Die Meldungen (Bounces, Beschwerden) kommen über SNS an `/ses/events`, werden in der Tabelle `ses_events` gespeichert und führen zur Sperrliste. Siehe [Offene Punkte](#offene-punkte) zum Konfigurationssatz.

## Mail-Protokoll

Superadmins sehen unter **Homepage-Verwaltung → Mail-Protokoll** (`/admin/mail-logs`) jede Mail, die der Shop verschickt hat: Bestellungen, Erinnerungen, Passwort-Mails, Newsletter (je Empfänger:in), Testmails, Backup- und Fehler-Mails.

* **Liste:** Datum, Empfänger:in (mit Mitgliedsname, falls zugeordnet), Betreff, Mailtyp und Status (in der Queue, versendet, fehlgeschlagen, mit Anzahl Versuche). Dazu Markierungen der SES-Rückmeldungen (Zugestellt, Verzögert, Bounce, Abgelehnt, Beschwerde). Suche nach Adresse oder Name, Filter nach Status und Mailtyp, 50 Einträge je Seite.
* **Detail:** Absender, Empfänger, Cc/Bcc, Betreff, Anhänge (nur Name und Größe), Mailweg, Message-ID, ID beim Mailweg (SES-Message-ID aus der SMTP-Antwort), SMTP-Antwort und Fehlermeldung. Darunter „Rückmeldungen von SES“ mit Zeitpunkt, Art, Adresse und Diagnose. Der Inhalt erscheint als HTML in einem abgeschotteten Rahmen (keine Skripte, Bilder nur vom eigenen Shop, also keine Tracking-Pixel) oder als Textfassung.
* **Maskierung:** Passwörter, Einmal-Codes und die Links zum Passwort-Reset, zur Aktivierung der E-Mail-Adresse und zur Newsletter-Bestätigung bzw. -Abmeldung werden schon beim Speichern durch `[***]` ersetzt. So sieht niemand im Protokoll gültige Zugangsdaten anderer Personen.
* **Zuordnung der SES-Rückmeldungen:** über die SES-Message-ID (`250 Ok <id>` beim Versand, `mail.messageId` in der Meldung). Das klappt nur bei Mails über den Mailweg `ses` und nur, wenn die Event destination die Ereignistypen aus [Amazon SES einrichten](#amazon-ses-einrichten) sendet.
* **Fristen:** Einträge bleiben `FCS_MAIL_LOG_RETENTION_HOURS` Stunden (Einstellung „Mail-Protokoll: Aufbewahrung in Stunden“, Standard 72, höchstens 2160, 0 = Protokoll aus). Dieselbe Frist gilt für Zustell- und Verzögerungsmeldungen; ist das Protokoll aus, werden sie gar nicht gespeichert. Bounces, Beschwerden und Ablehnungen folgen `FCS_SES_FEEDBACK_RETENTION_DAYS` (siehe [Abonnent:innen und Sperrliste](#abonnentinnen-und-sperrliste)). Gelöscht wird vom FCS-Cronjob „Mail-Protokoll aufräumen“ (täglich ab 03:40; kein eigener Server-Cron nötig) und zusätzlich beim Versand und beim Öffnen der Seiten.
* Das Protokoll verhindert nie den Versand: Fehler beim Protokollieren werden nur ins Log geschrieben. Die tägliche Datenbank-Sicherung enthält die Protokoll-Tabelle ohne Inhalt.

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
| `bin/cake newsletter purge_pending` | läuft im Cronjob „Löschfristen (Datenschutz)“ mit, sobald „Löschfristen aktiv?“ eingeschaltet ist (Standard: aus); von Hand aufgerufen löscht der Befehl immer | unbestätigte Anmeldungen nach `FCS_NEWSLETTER_PENDING_RETENTION_DAYS` (30 Tage) löschen |
| FCS-Cronjob „NewsletterCountryRanges“ (`bin/cake newsletter update_country_ranges`) | monatlich am 3. ab 04:40, über das FCS-Cronjob-System | Länderdaten für den Anmeldeschutz aus der RIPE-Delegationsdatei neu laden |
| FCS-Cronjob „Mail-Protokoll aufräumen“ (`bin/cake cleanup_mail_logs`) | täglich ab 03:40, über das FCS-Cronjob-System | abgelaufene Einträge im Mail-Protokoll und abgelaufene SES-Meldungen löschen |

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
