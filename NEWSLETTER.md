# Newsletter in FoodCoopShop (Phase 1)

Stand: 2026-11-27. Nur lokal, nichts in Produktion, nichts gepusht.
Ziel: rapidmail (~250 Abonnent:innen) ablösen. Phase 1 = Datenmodell, öffentliche Anmeldung mit Double-Opt-in, Abmeldung, Kundenabgleich, Mailweg-Schalter, Versand-Kern mit Drosselung. Phase 2 (Admin-UI, Editor, Vorlagen, rapidmail-Import) baut darauf auf.

## Wo es läuft

| Was | Wo |
|---|---|
| Git-Worktree | `/home/dev/fcs-newsletter` (WSL), Branch `feature/newsletter` (von `feature/startseite-shop`), nur lokale Commits |
| Testinstanz | **http://127.0.0.1:8096** (Container `fcs8095-web`). Port 8095 ist auf dem Windows-Host durch eine portproxy-Regel (192.168.178.155:8095 → 8094) belegt, deshalb 8096. |
| Code-Kopie | `/home/dev/fcs-8095` (Worktree + Laufzeitdateien aus `/home/dev/fcs-8094`) |
| Datenbank | Container `fcs8095-db` (MariaDB, 127.0.0.1:3324, DB `fcs_8095`, Kopie von `fcs_8094`) |
| Mailpit „eigener SMTP“ | `fcs8095-mailpit`, Web-UI **http://127.0.0.1:8026** |
| Mailpit „Relay“ | `fcs8095-mailpit-relay`, Web-UI **http://127.0.0.1:8027** |
| Test-DB für PHPUnit | Container `fcs8095-testdb` (MySQL 8), Testkopie `/home/dev/fcs-newsletter-test` |
| Netz | `fcs8095net` |

In `/home/dev/fcs-8095/config/custom_config.php` zeigen **beide** Transporte nur auf Mailpit:
`EmailTransport.default` → `fcs8095-mailpit:1025`, `EmailTransport.relay` → `fcs8095-mailpit-relay:1025`. Es geht nichts nach außen.

Queue-Worker in 8095 (läuft nach Container-Neustart nicht von selbst):
```sh
wsl -e sh -c 'docker exec -d -u www-data fcs8095-web sh /var/www/html/tmp/queue-loop.sh'
```

Skripte (Windows-Ordner `scripts/`):
- `sync-8095.sh`: Worktree → `/home/dev/fcs-8095`, Caches leeren, CSS/JS-Bündel neu bauen.
  `wsl -e bash -c 'tr -d "\r" < /mnt/c/claude/fcs-homepage/scripts/sync-8095.sh | bash'`
- `run-newsletter-tests.sh`: PHPUnit mit eigener Test-DB.
  `wsl -e bash -c 'tr -d "\r" < /mnt/c/claude/fcs-homepage/scripts/run-newsletter-tests.sh | bash -s -- --filter Newsletter'`

## Was gebaut ist

| Punkt | Status | Prüfung |
|---|---|---|
| Migrationen: 4 Tabellen + 6 Einstellungen + Übernahme `newsletter_enabled=1` | ✅ | in 8095 gelaufen, Test-DB über tests/bootstrap |
| Anmeldeformular auf der Startseite (Teaser) und unter `/newsletter` | ✅ | HTTP, Browser bei 390 px (Mobile-UA) und Desktop |
| Double-Opt-in-Mail, Bestätigungsseite, Link 7 Tage gültig | ✅ | PHPUnit, manuell: Formular → Mailpit → Link → active |
| Keine Auskunft, ob Adresse existiert (gleiche Danke-Seite, gleiche Abmeldeseite) | ✅ | PHPUnit |
| Honeypot, Rate-Limit (10 Anmeldungen/Stunde/IP), Einwilligung Pflicht | ✅ | PHPUnit |
| Erneute Bestätigungsmail bei pending höchstens 1×/Stunde | ✅ | PHPUnit |
| Abmeldung per Link (ein Klick) und One-Click-POST (RFC 8058) | ✅ | PHPUnit, curl gegen 8096 |
| Kundenabgleich (verknüpfen, Haken, Abmeldung, E-Mail-Änderung, Löschen) | ✅ | PHPUnit |
| Mailweg-Schalter own_smtp / relay für ALLE Queue-Mails | ✅ | PHPUnit, manuell: Testmail landet je nach Schalter in Mailpit 8026 bzw. 8027 |
| Versand über Queue in Portionen, Drosselung, Wiederaufnahme, kein Doppelversand | ✅ | PHPUnit, manuell: 50 Empfänger:innen in 3 Portionen à 20 |
| List-Unsubscribe + List-Unsubscribe-Post Header | ✅ | Mailpit-Header geprüft |
| Testmail an eine Adresse | ✅ | Mailpit |
| Seed-Befehl `newsletter_seed` | ✅ | PHPUnit, manuell (60 Einträge) |
| Öffnungs-Tracking | bewusst nicht gebaut | – |

Screenshots: `screenshots/newsletter/newsletter-seite-desktop.png`, `newsletter-seite-handy-390.jpg`, `startseite-teaser-handy-390.jpg`, `kampagnen-mail-handy-390.jpg`.
(Die Dateien `editor-*.png` im selben Ordner stammen von einem anderen Agenten.)

## Datenmodell

`fcs_newsletter_subscribers` – eigene Liste, getrennt von `fcs_customer`
- `email` (unique, **immer getrimmt und kleingeschrieben** gespeichert → jede Adresse nur einmal), `first_name`, `last_name`
- `status`: `pending` | `active` | `unsubscribed` | `bounced`
- `id_customer` (nullable, einzige Verbindung zum Kundenkonto)
- `token` (64 Hex, zufällig, unique) für Bestätigung **und** Abmeldung; neu bei erneuter Anmeldung nach Abmeldung
- `source`: `startseite` | `kundenkonto` | `import` | `admin`
- `consent_at`, `consent_ip`, `consent_text` (Einwilligungstext zum Zeitpunkt der Anmeldung + Formular), `confirmation_sent_at`, `confirmed_at`, `unsubscribed_at`, `created`, `modified`

`fcs_newsletter_campaigns`
- `subject`, `preheader`, `blocks` (JSON, siehe unten), `html_cache` (gerendertes HTML mit Platzhaltern), `status`: `draft` | `sending` | `sent`
- `sender_name`, `sender_email` (optional, überschreiben die Einstellung), `count_total`, `count_sent`, `count_failed`, `started_at`, `sent_at`

`fcs_newsletter_campaign_recipients`
- `campaign_id`, `subscriber_id` (**unique zusammen**), `email` (Momentaufnahme), `status`: `queued` | `sending` | `sent` | `failed` | `skipped`, `error`, `sent_at`

`fcs_newsletter_templates` (für Phase 2)
- `name`, `type`: `block` (Baustein) | `template` (Vorlage), `blocks` (JSON, gleiches Format)

Einstellungen (`fcs_configuration`, im Admin unter Einstellungen sichtbar):

| Name | Standard | Bedeutung |
|---|---|---|
| `FCS_MAIL_TRANSPORT` | `own_smtp` | Mailweg für **alle** Mails: `own_smtp` = EmailTransport `default`, `relay` = EmailTransport `relay` |
| `FCS_MAIL_MAX_PER_MINUTE` | 60 | Obergrenze aller Mails/Minute (0 = unbegrenzt) |
| `FCS_NEWSLETTER_SENDS_PER_MINUTE` | 20 | Newsletter-Mails/Minute |
| `FCS_NEWSLETTER_SENDER_NAME` | leer | eigener Absendername (leer = App-Name) |
| `FCS_NEWSLETTER_SENDER_EMAIL` | leer | eigene Absenderadresse, z. B. Subdomain (leer = Standard-Absender) |
| `FCS_NEWSLETTER_CONSENT_TEXT` | Text | Einwilligungstext im Formular, wird pro Anmeldung gespeichert |

Ein-/Ausschalter des ganzen Moduls ist das bestehende `FCS_NEWSLETTER_ENABLED` (aus = `/newsletter` liefert 404, kein Teaser, keine Bestätigungsmails aus dem Kundenkonto). In 8095 ist es an.

## Regeln (Abgleich mit Kundenkonten)

- Erst Newsletter, dann Kundenkonto: Legt jemand mit derselben Adresse (ohne Groß/Klein, getrimmt) ein Konto an oder ändert seine Adresse darauf, wird der Eintrag verknüpft. Ist er `active`, wird `newsletter_enabled = 1` gesetzt – ohne neue Bestätigungsmail.
- Kunde hakt „Newsletter“ an und es gibt keinen aktiven Eintrag: `pending` + Double-Opt-in-Mail. Die Registrierung selbst bestätigt die Adresse nicht.
- Kunde hakt ab: Eintrag `unsubscribed`.
- Abmeldung per Link: `newsletter_enabled = 0` beim verknüpften Kunden.
- Bestätigung: `newsletter_enabled = 1`, Verknüpfung per Adresse, falls noch keine.
- E-Mail-Änderung im Kundenkonto: Adresse beim verknüpften Eintrag wird mitgeändert (steht die neue Adresse schon in der Liste, wird jener Eintrag verknüpft).
- Kunde gelöscht: Eintrag bleibt, `id_customer = NULL`.
- Neue Anmeldung einer aktiven Adresse: keine zweite Zeile, keine Mail, gleiche Danke-Seite.
- Abgelaufene `pending` (Link älter als 7 Tage) löscht `bin/cake newsletter purge_pending`; dabei wird `newsletter_enabled` des verknüpften Kunden auf 0 gesetzt.

Umgesetzt als globaler Listener `src/Event/NewsletterCustomerListener.php` (Model.afterSave/afterDelete der `CustomersTable`, registriert in `Application::registerGlobalListeners()`). Fehler im Abgleich werden geloggt, das Speichern des Kundenkontos scheitert nie daran. Änderungen per `updateAll` an `fcs_customer` lösen den Listener nicht aus.

## Mailweg und Drosselung

- Zentral in `src/Services/MailTransportService.php`. `AppEmailTask` (alle Mails von `AppMailer::addToQueue()`: Bestellungen, Erinnerungen, Passwort, Double-Opt-in, Testmails) setzt den Transport aus `FCS_MAIL_TRANSPORT`, sofern der Job keinen eigenen nennt, und wartet bei Erreichen von `FCS_MAIL_MAX_PER_MINUTE` (gleitendes 60-s-Fenster, gezählt: erledigte AppEmail-Jobs + verschickte Newsletter-Mails).
- Die Einstellungen werden im Worker **frisch aus der DB** gelesen, ein Umschalten wirkt sofort.
- Ist `relay` gewählt, aber kein EmailTransport `relay` konfiguriert, wird `default` genommen (Log-Warnung).
- Nicht betroffen: direkte Mails mit Profil `debug` (Fehler-Log-Mails, DB-Backup), die laufen wie bisher.
- Konfiguration Produktion (in `config/credentials.php`), Beispiel:
  ```php
  'EmailTransport' => [
      'default' => ['className' => 'Smtp', 'host' => 'mail.eigener-server.at', 'port' => 587, 'tls' => true, 'username' => '…', 'password' => '…'],
      'relay'   => ['className' => 'Smtp', 'host' => 'smtp.relay-anbieter.example', 'port' => 587, 'tls' => true, 'username' => '…', 'password' => '…'],
  ],
  ```
  Für eine eigene Newsletter-Absenderadresse (Subdomain) muss deren SPF/DKIM beim gewählten Relay eingerichtet sein.

Newsletter-Versand:
1. `start()` rendert die Kampagne, trägt alle `active` per `INSERT IGNORE` in `recipients` ein (unique campaign+subscriber) und legt **einen** Queue-Job `NewsletterBatch` an.
2. Der Job verschickt höchstens `FCS_NEWSLETTER_SENDS_PER_MINUTE` minus bereits in den letzten 60 s verschickte (zusätzlich begrenzt durch `FCS_MAIL_MAX_PER_MINUTE`), direkt über den gewählten Transport, und legt den nächsten Job mit `notBefore +60 s` an (nur wenn keiner wartet).
3. Vor jeder Mail wird der Empfänger atomar von `queued` auf `sending` gesetzt (`UPDATE … WHERE status = 'queued'`). Nur wer das schafft, verschickt. Damit auch bei Wiederaufnahme, erneutem Anstoßen und parallelen Workern höchstens eine Mail pro Adresse und Kampagne.
4. Danach `sent` bzw. `failed` (mit Fehlertext). Inzwischen abgemeldete Adressen werden `skipped`.
5. Ist nichts mehr `queued`/`sending`, wird die Kampagne `sent`.
- Abbruch (Worker tot): `bin/cake newsletter resume <id>` stößt wieder an. Empfänger, die in `sending` hängen geblieben sind, bleiben unangetastet (sie könnten schon zugestellt sein). Nur mit `--retry-stuck <minuten>` werden sie neu eingereiht (Risiko einer Doppelzustellung, bewusst manuell).
- In Produktion startet Cron alle 5 Minuten einen Worker (Laufzeit 6 Minuten), die Portionen laufen also ohne Zutun durch. ~250 Adressen bei 20/min ≈ 13 Minuten.

Jede Mail: multipart (HTML + Text), Abmeldelink im Footer, Header `List-Unsubscribe: <…/newsletter/abmelden/TOKEN>`, `List-Unsubscribe-Post: List-Unsubscribe=One-Click`, `Precedence: bulk`. Testmails haben keinen One-Click-Header (kein Token).

## Öffentliche Adressen

| URL | Zweck |
|---|---|
| `/newsletter` | Anmeldeseite (GET), Anmeldung (POST, auch vom Startseiten-Teaser) |
| `/newsletter/danke` | gleiche Rückmeldung für neue, offene und aktive Adressen |
| `/newsletter/bestaetigen/{token}` | GET: nur Seite mit Knopf (ändert nichts, Link-Scanner lösen nichts aus); POST: bestätigt (Seiten: bestätigt / abgelaufen / ungültig) |
| `/newsletter/abmelden/{token}` | GET: nur Formular mit Knopf (ändert nichts); POST mit Formular (CSRF-Token): abgemeldet; POST mit `List-Unsubscribe=One-Click` (RFC 8058, ohne CSRF, `Application::middleware`): Text `Du bist abgemeldet.` |

## Befehle

```sh
# in 8095 (WSL):
C="docker exec -u www-data -w /var/www/html fcs8095-web php bin/cake.php"
$C newsletter status                 # Übersicht Liste, Mailweg, Kampagnen
$C newsletter status <id>            # Fortschritt einer Kampagne (JSON)
$C newsletter sync_customers         # Kund:innen mit newsletter_enabled=1 übernehmen (idempotent)
$C newsletter purge_pending          # abgelaufene unbestätigte Anmeldungen löschen
$C newsletter create_test_campaign [--subject "…"]
$C newsletter render <id> [--out datei.html]
$C newsletter send_test <id> <email> # Testmail über die Queue
$C newsletter start <id>             # Versand anstoßen
$C newsletter resume <id> [--retry-stuck 30]
$C newsletter process <id>           # eine Portion sofort, ohne Queue (Test)
$C newsletter_seed [anzahl]          # Testdaten, Standard 300
$C newsletter_seed --reset           # Testdaten entfernen
```

Für Produktion: `purge_pending` täglich per Cron (oder in die FCS-Cronjobs aufnehmen, offen).

### `newsletter_seed`

- Erzeugt zufällige Abonnent:innen: ca. 80 % active, 10 % pending (rund ein Drittel davon mit abgelaufenem Link), 7 % unsubscribed, 3 % bounced; Quellen gemischt; Einwilligungen über die letzten 3 Jahre; Vor- und Nachnamen mit Umlauten; Adressen in gemischter Groß-/Kleinschreibung, **nur** unter `example.test`, `example.org`, `example.com`; IPs aus 192.0.2.0/24.
- Etwa 20 aktive Einträge werden mit bestehenden Kunden verknüpft (nur `id_customer`; die Seed-Adresse bleibt eine example-Adresse, `newsletter_enabled` der Kunden wird nicht verändert).
- Absichtliche Dubletten (gleiche Adresse großgeschrieben, mit Leerzeichen, anders kapitalisiert) werden zurückgewiesen (`duplicates_rejected`) bzw. über `importSubscriber()` als bestehend erkannt (`duplicates_merged`).
- Läuft nur, wenn `debug` an ist oder **alle** konfigurierten EmailTransporte auf Mailpit/Debug/localhost zeigen; sonst Abbruch.
- Markierung: `consent_text` beginnt mit `[SEED]`. `--reset` löscht genau diese Einträge (und ihre Empfänger-Zeilen).
- Achtung: Speichert man ein verknüpftes Kundenkonto, schreibt der Abgleich die echte Kundenadresse in den Seed-Eintrag (so gewollt). Der Versand geht in 8095 trotzdem nur an Mailpit.

## Struktur für Phase 2 (Admin-UI, Editor, Vorlagen, rapidmail-Import)

Dateien:
- Services: `src/Services/Newsletter/`
  - `NewsletterSubscriberService` – Anmeldung, Bestätigung, Abmeldung, Abgleich, Import, Bereinigung
  - `NewsletterCampaignService` – Kampagnen anlegen, rendern, Vorschau, Testmail, Versand
  - `NewsletterRenderService` – Bausteine → HTML, Platzhalter, Textteil
  - `NewsletterSender` – Absenderlogik
  - `src/Services/MailTransportService.php` – Mailweg und Drosselung (allgemein)
- Modelle: `src/Model/Table/Newsletter*Table.php`, `src/Model/Entity/Newsletter*.php` (Status-Konstanten in den Entities)
- Queue: `src/Queue/Task/NewsletterBatchTask.php`
- Öffentlich: `src/Controller/NewsletterController.php`, `templates/Newsletter/*`, Element `templates/element/Newsletter/signupForm.php`, CSS `webroot/css/newsletter.css` (in `asset_compress.ini` → frontend.css)
- Mail-Templates: `templates/email/html/newsletter_confirmation.php` (Layout default), `templates/email/html/newsletter_campaign.php` + Layout `templates/layout/email/html/newsletter.php`
- Befehle: `src/Command/NewsletterCommand.php`, `src/Command/NewsletterSeedCommand.php`
- Tests: `tests/TestCase/src/Controller/NewsletterControllerTest.php`, `tests/TestCase/src/Services/NewsletterServicesTest.php`, Fixtures `tests/Fixture/Newsletter*Fixture.php`

Admin-Controller (Phase 2) bitte FCS-typisch unter `plugins/Admin/src/Controller/NewsletterController.php` (bzw. `NewsletterCampaignsController`, `NewsletterSubscribersController`) mit Policy in `plugins/Admin/src/Policy/`, Templates in `plugins/Admin/templates/Newsletter…/`, Menüpunkt im Admin-Menü. Keine Versandlogik im Controller, nur die Service-Methoden unten.

### Service-Schnittstelle (verbindlich)

```php
use App\Services\Newsletter\NewsletterCampaignService;
use App\Services\Newsletter\NewsletterSubscriberService;
use App\Services\Newsletter\NewsletterRenderService;

$campaigns = new NewsletterCampaignService();
$campaign = $campaigns->create(['subject' => '…', 'preheader' => '…', 'blocks' => [/* Liste */], 'sender_name' => null, 'sender_email' => null]);
$campaign = $campaigns->get($id);
$html     = $campaigns->render($campaign);          // speichert html_cache, Platzhalter bleiben drin
$html     = $campaigns->preview($campaign);         // personalisierte Vorschau (nichts gespeichert) – für Editor/iframe
$campaigns->sendTest($campaign, 'adresse@…');       // Testmail über die Queue, Betreff mit "[Test] "
$count    = $campaigns->start($campaign);           // nur draft/sending; sent => RuntimeException
$open     = $campaigns->resume($campaign, ?int $retryStuckAfterMinutes = null);
$progress = $campaigns->getProgress($campaign);     // ['status','total','queued','sending','sent','failed','skipped']
// Bearbeiten von Entwürfen: direkt NewsletterCampaignsTable patchEntity/save (nur status=draft erlauben!)

$subscribers = new NewsletterSubscriberService();
$subscribers->subscribe($email, $firstName, NewsletterSubscriber::SOURCE_ADMIN, $ip, $consentText); // Double-Opt-in
$subscribers->importSubscriber(['email' => …, 'first_name' => …, 'last_name' => …, 'consent_at' => DateTime, 'consent_text' => …, 'consent_ip' => …, 'source' => 'import']);
     // 'created' | 'exists' | 'invalid' – aktiv ohne Mail, für rapidmail-CSV (nur Kontakte mit Einwilligung importieren!)
$subscribers->unsubscribe($subscriberEntity);
$subscribers->confirm($token);                      // 'confirmed' | 'already_active' | 'expired' | 'invalid'
$subscribers->purgeExpiredPending();
$subscribers->importCustomersWithNewsletterEnabled();
NewsletterSubscriberService::getUnsubscribeUrl($s); NewsletterSubscriberService::getConfirmUrl($s);
```

### Bausteine (JSON in `blocks`, Kampagnen und Vorlagen)

```json
[
  {"type": "heading", "text": "Hallo {{first_name}}!", "level": 1},
  {"type": "text", "html": "<p>Text mit <strong>Fett</strong> und <a href=\"https://…\">Link</a></p>"},
  {"type": "image", "src": "/files/…/bild.jpg", "alt": "…", "href": "https://…"},
  {"type": "button", "label": "Zum Shop", "href": "/shop"},
  {"type": "divider"},
  {"type": "spacer", "height": 24}
]
```
- Erlaubte Tags im Text: `NewsletterRenderService::ALLOWED_TAGS`; `on*`-Attribute und `javascript:` werden entfernt.
- Relative URLs (`/shop`) werden zu absoluten (`App.fullBaseUrl`).
- Platzhalter: `{{first_name}}`, `{{email}}`, `{{unsubscribe_url}}` (Footer mit Abmeldelink ist immer im Layout).
- Neue Bausteintypen: in `NewsletterRenderService::BLOCK_TYPES`/`prepareBlocks()` und `templates/email/html/newsletter_campaign.php` ergänzen.


## Editor und Admin-Oberfläche (Phase 2)

Prototyp, Technikwahl, Datenformat und Bedienung: `newsletter-editor/README.md`. Kurzfassung: eigener Bausteineditor (Vanilla-JS) mit Jodit (schon in FCS) für Inline-Text, 14 Bausteine, Drag & Drop, Rückgängig, Autospeichern, Vorschau Desktop/Handy, Prüfpanel.

**Rendern:** Der Browser rendert (`nl-render.js`) und schickt `blocks` (Editor-Dokument, `"format":"fcs-newsletter-blocks"`) **und** `html` an den Server. Der Server prüft das HTML (Pflicht `{{unsubscribe_url}}`, Skripte/Event-Handler/`javascript:` raus, Größe) und speichert es in `html_cache`. `NewsletterRenderService::render()` gibt bei Editor-Kampagnen `html_cache` zurück; der Phase-1-Renderer bleibt für das flache Format. Alte flache Kampagnen werden beim Öffnen ins Editor-Format übernommen.

**Platzhalter:** Die Redaktion tippt `{{vorname}}`, `{{nachname}}`, `{{email}}`, auch mit Ersatztext `{{vorname|liebe Mitglieder}}`. In `html_cache` stehen `{{first_name}}`, `{{last_name}}`, `{{email}}`, `{{unsubscribe_url}}`. `personalize()` versteht jetzt zusätzlich `{{last_name}}` und `{{first_name|Ersatz}}` / `{{last_name|Ersatz}}`.

### Dateien

- `src/Services/Newsletter/NewsletterEditorService.php`: Startdokument, Laden/Speichern aus dem Editor, HTML-Bereinigung, Vorlagen/Bausteine, Bild-Upload (nach `webroot/files/images/newsletter/`, auf 1200 px verkleinert)
- `src/Services/Newsletter/NewsletterRenderService.php`: `render()` (html_cache bei Editor-Format), `personalize()` (Ersatztext, Nachname)
- Admin-Controller (Policies: nur Superadmin/Admin): `NewsletterCampaignsController`, `NewsletterTemplatesController`, `NewsletterSubscribersController` in `plugins/Admin/src/Controller/`, Policies in `plugins/Admin/src/Policy/`
- Templates: `plugins/Admin/templates/NewsletterCampaigns/{index,edit}.php`, `NewsletterSubscribers/index.php`, `NewsletterTemplates/index.php`, Element `element/Newsletter/adminTabs.php`; Menüpunkt „Newsletter“ in `element/menu.php` (nur wenn `FCS_NEWSLETTER_ENABLED`)
- JS/CSS: `plugins/Admin/webroot/js/newsletter/{nl-render,nl-blocks,nl-editor,fcs-adapters}.js`, `plugins/Admin/webroot/css/newsletter-editor.css` (nur auf der Editorseite geladen; Quelle ist `newsletter-editor/`, Kopie per `newsletter-editor/fcs-integration/deploy.sh`)
- Test: `tests/TestCase/src/Services/NewsletterEditorServiceTest.php` (ohne DB)

### Adressen (Admin)

| URL | Zweck |
|---|---|
| `/admin/newsletter-campaigns` | Kampagnenliste (Entwurf / wird gesendet / gesendet, Empfänger, verschickt, Fehler), kopieren, Entwurf löschen |
| `/admin/newsletter-campaigns/add[?template=ID]` | neuer Entwurf (leer oder aus Vorlage), weiter zum Editor |
| `/admin/newsletter-campaigns/edit/ID` | Entwurf: Editor. Sonst: Versandstand (Fortschritt, aktualisiert alle 5 s) und Vorschau Desktop/Handy |
| `POST …/save/ID` (JSON) | `{blocks, html, subject, preheader, sender_name, sender_email}`, nur Entwürfe (sonst 409) |
| `…/preview/ID` | personalisierte Vorschau (Beispielwerte) |
| `POST …/send-test/ID` (JSON `{email}`) | Testmail über `sendTest()` |
| `…/recipient-count/ID`, `POST …/start/ID`, `…/progress/ID` | Versand über `start()` / `getProgress()` |
| `…/products?q=…`, `…/posts?q=…`, `…/media`, `POST …/upload` | Daten für die Bausteine (Preis brutto, Variante bzw. Grundpreis je kg) |
| `/admin/newsletter-templates` (+ `items?type=`, `POST save`, `POST rename/ID`, `POST delete/ID`) | Vorlagen und gespeicherte Bausteine |
| `/admin/newsletter-subscribers` (`?q=&status=&source=`, `POST unsubscribe/ID`, `export`) | Abonnent:innen: Suche, Filter, Einwilligung mit Datum/IP, manuell abmelden, CSV (Semikolon, UTF-8 mit BOM, Formel-Schutz) |

Der Editor ruft für die Prüfung den Spam-Check-Endpoint (`POST /admin/newsletter/campaigns/{id}/check`, Formulardaten mit dem ungespeicherten Stand) auf; vor Testmail und Versand mit `checkLinks=1`. Bei Fehlern kommt ein Dialog, beim Versand an alle zusätzlich der Haken „Ich habe die Fehler gelesen“. Netzfehler blockieren nie. Im Prototyp prüft eine Attrappe mit derselben Kurzform (`ok`, `messages`).

### Geprüft (8096, Mailpit)

- Ablauf mit Playwright (Chrome) als Test-Superadmin: Kampagne anlegen → Betreff/Absender → Bild + Text mit Bild-Upload → 3 Produkte aus dem Shop → Blog-Beitrag → Knopf, Hinweis → Baustein speichern und wieder einfügen → Vorlage speichern → Autospeichern → Server-Vorschau aus `html_cache` → Prüfpanel mit echtem Endpoint, Klick springt zum Block → Testmail (kommt je nach `FCS_MAIL_TRANSPORT` in Mailpit 8026 oder 8027 an, in 8096 steht der Schalter auf `relay`) → Versand mit Bestätigungsdialog (49 Empfänger:innen) → Fortschritt → 49/49 verschickt, Mails in Mailpit mit persönlicher Anrede, Abmeldelink und `List-Unsubscribe`.
- Abonnentenliste: Suche, Filter, manuell abmelden, CSV-Export. Admin-Seiten bei 390 px mit Handy-UA ohne horizontales Scrollen.
- PHPUnit `NewsletterServicesTest` + `NewsletterControllerTest` nach der Änderung an `NewsletterRenderService` grün (24 Tests). phpstan auf die neuen PHP-Dateien ohne Befund.
- Screenshots: `screenshots/newsletter/editor-*.png` (Prototyp) und `editor-fcs-*.png` (FCS).
- Test-Login für 8096 (nur lokal, nicht im Repo): `scripts/newsletter-editor-testlogin.local.txt`.

### Offen (Editor)

- Prüfpanel am Handy als unten fixierte Leiste mit Bottom-Sheet (Vorgabe Spam-Check Punkt 5): bisher steht das Panel in der Vorschau unter der Mail; Dialoge sind am Handy volle Breite mit Knöpfen untereinander.
- Entprellte Prüfung nach jeder Änderung (Vorgabe Punkt 3) ist nicht gebaut; geprüft wird beim Öffnen der Vorschau, per „Erneut prüfen“ und vor Testmail/Versand.
- In 8096 meldet der Check „Link auf eine IP-Adresse“ als Fehler, weil `App.fullBaseUrl` dort `http://127.0.0.1:8096` ist. In Produktion entfällt das.
- Rezept-Teaser nutzt bis zum Rezept-Modell die Blogbeiträge.
- Echte Mail-Clients (Outlook, Gmail, Apple Mail) sind nicht getestet, nur Chrome und Mailpit.

## Offene Punkte

- SMTP-Relay-Anbieter wählen; Zugangsdaten als EmailTransport `relay` in `credentials.php`; SPF/DKIM/DMARC für die Absenderdomain bzw. Newsletter-Subdomain.
- Bounces: Status `bounced` existiert, wird aber noch nicht automatisch gesetzt (Webhook/Bounce-Postfach des Relays, Phase 3).
- rapidmail-CSV-Import (Phase 2) über `importSubscriber()`; Einwilligungsdatum aus der CSV übernehmen.
- Cronjob für `purge_pending` einrichten.
- Bestätigung per Knopf (POST) seit der Härtung: Link-Scanner mancher Mail-Provider öffnen nur per GET und lösen so nichts aus. Token bleibt gleich, Ablauf 7 Tage.
- Texte der öffentlichen Seiten sind deutsch im Code (nicht über die .po-Dateien), Einstellungs-Labels sind in de_DE/en_US.
- `config/Migrations/schema-dump-default.lock` wurde nicht aktualisiert (Schreibrechte im Container); beim Upstream-PR mit `bin/cake migrations dump` neu erzeugen.
- In der 8094/8095-Datenkopie passte die Tabelle `queued_jobs` nicht zur Queue-Plugin-Version (Spalte `failed` statt `attempts`); in 8095 von Hand umbenannt. **In Produktion prüfen**, sonst läuft der Queue-Worker nicht.
- Stale Einträge in `queue_processes` aus der Kopie blockierten Worker („3/3 running“); in 8095 gelöscht.
- Im Worktree liegen nicht committete Dateien eines anderen Agenten (Spam-Check: `config/newsletter_spamcheck*.php`, `src/Services/Newsletter/SpamCheck/`, `plugins/Admin/...NewsletterSpamCheck*`, Änderung an `plugins/Admin/config/routes.php`). Sie sind nicht Teil meiner Commits; `sync-8095.sh` kopiert sie aber mit nach 8095.

## Tests

- PHP-Lint aller neuen/geänderten Dateien: ok.
- phpstan (Konfiguration des Projekts) auf alle neuen/geänderten Newsletter-Dateien: 0 Fehler.
- PHPUnit `NewsletterControllerTest` (12 Tests) und `NewsletterServicesTest` (12 Tests): grün.
- PHPUnit Gesamtlauf (890 Tests, eigene Test-DB) gegen Basis-Commit `bcf8baf9a` (806 Tests) verglichen: dieselben vorbestehenden Fehler (fehlendes `webroot/js/elfinder` in der Testumgebung → Admin-Seiten, `CustomersFrontendControllerTest::testRegistrationUserActive`, Stock-/Lists-/Payments-Tests u. a.). Zusätzliche Fehler im ersten Gesamtlauf (Carts, Customers, OrderDetailsEditPrice) kamen von einem parallel laufenden zweiten Testcontainer auf derselben Test-DB; im sauberen Einzellauf derselben Klassen identisch zur Basis (101 Tests, 1 vorbestehender Fehler). Neu fehlschlagend nur `NewsletterSpamCheckServiceTest` (2 Tests) – das sind nicht committete Dateien eines anderen Agenten im Worktree.
- Achtung beim Testen: Test-DB `foodcoopshop-test` in `fcs8095-testdb` nie von zwei Läufen gleichzeitig benutzen (Fixtures kollidieren mit „Duplicate entry“). Ausgabe nicht mit `| head` abschneiden, sonst läuft der Container weiter.
- Manuell in 8096: Anmeldung Startseite (390 px) → Mail in Mailpit → Link → active → Testkampagne an 50 Adressen (20/min, 3 Portionen) → Header geprüft → One-Click-POST → unsubscribed; Mailweg-Schalter relay → Mail in Mailpit 8027.

## Zurücksetzen

```powershell
# Testinstanz und Test-DB komplett entfernen
wsl -e sh -c 'docker rm -f fcs8095-web fcs8095-db fcs8095-mailpit fcs8095-mailpit-relay fcs8095-testdb; docker network rm fcs8095net; rm -rf /home/dev/fcs-8095 /home/dev/fcs-newsletter-test'
# Worktree und Branch entfernen (Achtung: lokale Commits gehen verloren)
wsl -e sh -c 'cd /home/dev/fcs-startseite && git worktree remove --force /home/dev/fcs-newsletter && git branch -D feature/newsletter'
```
Nur die Newsletter-Daten in 8095 zurücksetzen: `bin/cake migrations rollback -t 20261126120000` (rollt die drei Newsletter-Migrationen zurück: Tabellen und Einstellungen weg) bzw. `newsletter_seed --reset` für Testdaten.
