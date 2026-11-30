# ff-agent-wp-mission-import

Importiert Einsatzdaten von FF Agent nach WordPress.

- **Widget-Import (Basis):** Holt das öffentliche FF-Agent-Website-Widget-JSON per Action Scheduler und legt je
  Einsatz einen Beitrag vom Typ `mission` an (Titel, Berichtstext, Bilder, Dauer, Ort, Personalanzahl, Fahrzeuge).
  Ohne Widget-Beitrag wird nichts veröffentlicht.
- **MP-Feuer-Export (Ergänzung):** Nimmt den MP-Feuer-Export aus FF-Agent an und reichert die Widget-Einsätze um
  strukturierte Felder an. Wo beide Quellen etwas liefern, gewinnt der präzisere oder umfangreichere Wert.

Externer Bericht: Liefert das Widget zu einem Einsatz `externalInfoUrl` und `externalInfoLabel`, speichert der Import
die Adresse in `ffami_mission_external_url` und den Anzeigetext in `ffami_mission_external_label`. Übernommen werden
nur Adressen, die mit `http://` oder `https://` beginnen; der Anzeigetext wird als reiner Text ohne HTML gespeichert.
Fehlt die Adresse, ist sie leer oder ungültig, werden beide Metas gelöscht. Da der Änderungs-Hash aus dem gesamten
Widget-JSON entsteht, wird ein neuer oder geänderter Verweis beim nächsten Import übernommen.

Späte Änderungen: Alle 10 Minuten werden die Details der neuesten 5 Einsätze geholt, stündlich die Details aller
Einsätze mit Alarm in den letzten 30 Tagen und einmal am Tag die der übrigen Einsätze des laufenden Jahres (in
Teilstücken über rund 20 Stunden verteilt). So kommen Text, Bilder oder ein externer Link, die in FF Agent erst
Tage oder Wochen später ergänzt werden, auch dann auf die Website, wenn sich der Eintrag in der Jahresliste nicht
ändert. Gespeichert wird nur, was sich laut Hash geändert hat.

Voraussetzungen: PHP ≥ 8.1, Plugin „Action Scheduler“ (oder WooCommerce).

Wartung: Die beiden Knöpfe „Alle Einsätze neu importieren“ und „Alle Einsatzdaten löschen (ohne Neu-Import)“ stehen
im Abschnitt „Wartung“ am Ende der Admin-Seite. Sie löschen alle Einsätze samt Bildern und werden nur ausgeführt, wenn
im Feld daneben `LÖSCHEN` steht (Groß-/Kleinschreibung egal, `LOESCHEN` ebenfalls). Das prüft der Server, nicht nur
die Rückfrage im Browser. Fehlt das Wort, wird nichts gelöscht.

## MP-Feuer-Export

FF-Agent schickt einen Einsatz per Hand („Export an MP-Feuer“) als
`POST /mpfeuer/rest/<sechsstellige Kennung aus Buchstaben und Ziffern>/Einsatz` mit JSON-Body und HTTP Basic Auth. Das Plugin

1. prüft Zugangsdaten und `Content-Type: application/json` und antwortet `200 {}`
   (`401` mit `WWW-Authenticate: Basic realm="mpfeuer"` ohne bzw. mit falschen Zugangsdaten, `400` bei ungültigem
   JSON, `415` bei falschem Content-Type, `429` nach zehn Fehlversuchen je Absender-IP in zehn Minuten),
2. wendet sofort die Datenregeln an und verwirft alles andere (siehe unten),
3. legt den bereinigten Datensatz in einer internen Warteschlange ab (Post-Typ `ffami_mpfeuer`, nicht öffentlich,
   ohne REST, ohne Suche). Ein erneuter Export desselben Einsatzes legt keinen zweiten Eintrag an, sondern
   aktualisiert den bestehenden samt zugeordnetem Beitrag: erkannt über die Export-`_id`, ersatzweise über die
   sekundengenaue Alarmzeit (`Zeit_Von`), falls MP-Feuer den Einsatz mit neuer `_id` schickt; dann gilt die neue `_id`,
4. ordnet ihn über die Alarmzeit dem Widget-Einsatz zu (Meta `ffami_alarm_ts`, die der Widget-Import bei jedem Lauf
   aus `alarmDate` setzt; Standard-Toleranz ±10 Minuten, einstellbar). Kommt der
   Export vor dem Widget-Einsatz an, bleibt er `offen` und wird nach dem nächsten Widget-Import zugeordnet
   (Action `ffami_mission_saved`), ohne Frist, auch wenn der Einsatz erst Jahre später veröffentlicht wird.
   Ein Export allein erscheint nie öffentlich. Mehrere Einsätze im Zeitfenster werden über die Fahrzeugnamen plausibilisiert;
   bleibt es mehrdeutig, entscheidest du im Backend.

Die Zuordnung schreibt `ffami_mpf_*`-Metas an den `mission`-Beitrag. Der Widget-Import überschreibt sie nicht;
`ffami_mission::from_post` nimmt sie mit Vorrang (Beginn/Ende und Dauer, Stichwort, Einsatzart, Kategorie,
Fahrzeuge und Personalanzahl, wenn umfangreicher, weitere Kräfte).

### Einrichtung

1. Zugangsdaten festlegen – bevorzugt in `wp-config.php` (bzw. über die `.env` des Website-Stacks), nie im Repo:

   ```php
   define('FFAMI_MPFEUER_USER', '…');
   define('FFAMI_MPFEUER_PASS', '…');
   ```

   Alternativ im Backend (*FF Agent Mission Import → MP-Feuer-Export*); dort wird nur ein Passwort-Hash gespeichert.
   Ohne Zugangsdaten weist der Endpunkt alle Exporte ab.
2. Optional die sechsstellige Kennung aus dem Pfad eintragen (dann werden andere Kennungen mit `404` abgewiesen),
   die Toleranz anpassen und die **Fahrzeug-Zuordnung** pflegen (`FMS_ID = eigener Name`, je Zeile, z. B.
   `Steinebach 11/1 = MZF`). Unbekannte Fahrzeuge und Einheiten erscheinen in der Prüfliste.
3. In FF-Agent unter *Admin → Externe Dienste → MP-Feuer API* eintragen:

   | Feld | Wert |
   |---|---|
   | URL (ohne Pfad) | `https://mpfeuer.ffw-steinebach-auing.de` (FF-Agent hängt `/mpfeuer/rest/…` an) |
   | Benutzername / Passwort | wie in Schritt 1 |
   | Abteilung | `001` |

Erreichbar ist der Endpunkt unter `/wp-json/ffami/v1/mpfeuer/rest/<Kennung>/Einsatz` und – über eine
Rewrite-Regel – direkt unter `/mpfeuer/rest/<Kennung>/Einsatz`. Die Subdomain `mpfeuer.` muss dafür per Reverse
Proxy (Caddy) auf den Website-Container zeigen. Läuft PHP hinter einem Proxy oder FastCGI, muss der
`Authorization`-Header durchgereicht werden.

**Absender-IP hinter Proxies:** Sperre und Ereignis-Log zählen je Absender. Kommt die Anfrage von einem vertrauten
Proxy, gilt der letzte nicht vertraute Eintrag in `X-Forwarded-For` (von rechts gelesen), sonst `REMOTE_ADDR`.
`CF-Connecting-IP` zählt nur, wenn die ganze Kette vertraut ist. Vertraut sind standardmäßig private Bereiche und
Docker-Netze (`127.0.0.0/8`, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`, `169.254.0.0/16`, `::1`, `fc00::/7`,
`fe80::/10`); abweichend per Konstante, etwa mit den Cloudflare-Bereichen, wenn Cloudflare davorsitzt:

```php
define('FFAMI_TRUSTED_PROXIES', '172.18.0.0/16, 173.245.48.0/20, …'); // CIDR, Komma/Leerzeichen oder Array
```

Setzt `wp-config.php` oder Apache (`mod_remoteip`) `REMOTE_ADDR` schon vorher um, sieht das Plugin nur das Ergebnis.
Ein ungeprüftes `REMOTE_ADDR = CF-Connecting-IP` auf einem Namen ohne Cloudflare lässt Absender ihre Adresse frei
wählen. Den Header dann nur übernehmen, wenn die Anfrage aus einem Cloudflare-Bereich kommt.

Im Backend gibt es außerdem die Übersicht der Warteschlange (offen/zugeordnet, manuell zuordnen, verwerfen,
„Zuordnung nachholen“), die letzten Eingänge (nur Zeit, Absender-IP, Export-ID, Ergebnis) und die Prüfliste.

### Datenregeln

| Feld im Export | Gespeichert | Öffentlich |
|---|---|---|
| `Zeit_Von`, `Zeit_Bis` (Ortszeit Europe/Berlin → Unix-Timestamp) | ja | Beginn, Ende, Dauer |
| `Alarmstichwort`, `Einsatz_Art`, `Kategorie` | ja | ja |
| `Einsatzort` (Straße, PLZ, Ort, Ortsteil, Objekt) | ja, intern | nur Ortsteil (vorbereitet) |
| `Fahrzeuge` (`FMS_ID`, `Bezeichnung`) | ja, auf eigene Namen abgebildet | ja |
| `Fahrzeuge[].Besatzung` | ja, intern | nein |
| `Sonstige_EK` | ja, Rohbezeichnung nur intern | Etiketten: Feuerwehr und Kreisbrandinspektion mit Ort, alle anderen nur Teamart und Organisation, z. B. „Rettungsdienst (BRK)“ |
| `Personal` | nur Anzahl | Anzahl |
| `Alarmgeber`, `Leitstellen_Nr`, Fahrzeug-Zeiten (`Zeit_AUS/EIN/ADE/VDE/STOPP`), `Tagebuch`, `Einsatzleiter`, Personennamen, Rollen, MML-Felder, Freitexte, `Statistik`, Brandfelder | **nein** | nein |

### Fremde Einheiten (`Sonstige_EK`)

Das Plugin erkennt zwei Formate:

- **Funkrufnamen und Freitexte:** `<Präfix> <Standort> <Kennzahl>/<Nr>` oder z. B. `SEG Rettungshunde <Ort> MHD`,
  `Fachberater Drohne <Ort>`, `Florian <Ort> UAV+Wärmebildkamera`. Präfixe: `Florian` Feuerwehr, `Rotkreuz` BRK,
  `Akkon` Johanniter, `Johannes` Malteser, `Sama` ASB, `Heros` THW, `Christoph` Rettungshubschrauber, `Polizei`,
  `Pelikan` DLRG, `Wasserwacht`, `Edelweiß` Bergwacht, `Kater` Katastrophenschutz.
- **Altes Leitstellenformat (bis 2022):** `<Bereich> <Kreis> <Kürzel> <Rest> (Gerät)`, z. B. `1.2.4 XY FL <Ort> 40/1 ()`.
  Kürzel: `FL` Fahrzeug einer Feuerwehr, `FF` Feuerwehr, `WF` Werkfeuerwehr (Rest ist der Ort), `WW` Wasserwacht,
  `PL` DLRG, `RK` BRK, `HER`/`THW` THW, `KAT`/`FüGK`/`UG`/`ÖEL` Katastrophenschutz, `Christoph`, `Edelweiß`,
  `Straßenmeisterei`.

Daraus entstehen die Etiketten in `ffami_mpf_units` (gleiche zusammengefasst als `2× …`):

| Etikett | Wann |
|---|---|
| `Feuerwehr <Ort>` | Feuerwehr ohne Fahrzeugangabe (`Florian <Ort>`, `FF <Ort>`) |
| `Fahrzeug (Feuerwehr <Ort>)` | mit Kennzahl, Anhänger (`A-…`), UAV oder anderem Zusatz |
| `Kreisbrandinspektion <Kreis>` | `Florian <Kreis> Land …`, `… <Kreis>-Land …`, Presseteam |
| `<Teamart> (<Organisation>)` | z. B. `Rettungshundestaffel (Malteser)`, `Rettungshundestaffel (Feuerwehr <Ort>)`, `Wasserrettung (DLRG)` |
| `<Teamart>` | ohne Organisation, z. B. `Rettungshubschrauber`, `Polizei` |

Teamarten: Rettungsdienst, Rettungshubschrauber, Rettungshundestaffel, Wasserrettung, Bergwacht, Drohne, THW, Polizei,
Katastrophenschutz, Krisenintervention, Straßenmeisterei. Kennzahlen (bei `Einheit/Typ/Nr` zählt die mittlere Zahl):
`71`/`72`/`76`/`79` Rettungsdienst, `59` Rettungshundestaffel, `91`/`98`/`99` Wasserrettung. Ein Fahrzeug ohne eigene
Teamart (ELW, unbekannte Kennzahl) zählt zur Teamart, mit der seine Organisation schon im Einsatz ist, sonst zur
Grundteamart (BRK, Malteser, Johanniter, ASB: Rettungsdienst; DLRG, Wasserwacht: Wasserrettung). Präfixe und Kennzahlen
sind im Backend pflegbar und ergänzen die Standardwerte.

Leitstellen-Rollen und Fülltext (Schichtführer, Lagedienst, Einsatzleiter, Tetra, „Fehlt:“, Alarmschreiben …) werden
verworfen. Sonstiges Unbekanntes erscheint nicht öffentlich; mit kurzer Kennzahl (`46-1`) oder einem Präfix bzw.
Kürzel steht es in der Prüfliste, sonst (etwa Personennamen) wird es verworfen, ebenso alles mit Ziffernfolgen ab vier
Stellen oder führender 0 (Telefonnummern). Die Rohbezeichnung jeder Einheit bleibt intern in der
Warteschlange (`source`), damit sich der Bestand nach einer Regeländerung neu berechnen lässt:

```sh
wp ffami mpfeuer reklassifizieren                       # Probe: nur Zählungen, schreibt nichts
wp ffami mpfeuer reklassifizieren --schreiben --sicherung=/pfad/vorher.json
wp ffami mpfeuer reklassifizieren --zuruecksetzen=/pfad/vorher.json  # Sicherung zurückschreiben
```

Die Probe zeigt geänderte Einsätze, „Weitere Einheit“ und „Florian“ vorher/nachher und die Häufigkeit der neuen
Etiketten (Orte ausgeblendet). `--schreiben` sichert zuerst die alten Werte von `ffami_mpf_units` und
`ffami_mpf_unknown` und den alten Warteschlangen-Inhalt je Einsatz in die Datei (darf noch nicht existieren,
Rechte 600) und schreibt dann Metas und Warteschlange neu. **Die Sicherung enthält interne Daten (Adressen): nach
Prüfung löschen, nie ins Repo.** Geschrieben wird nur, wenn `ffami_mpf_queue_id` des Einsatzes auf den Eintrag zeigt;
sonst wird er übersprungen und gezählt. Bei einem Schreibfehler bricht der Befehl ab und nennt, bis wohin geschrieben
wurde. Ältere Einträge ohne Rohbezeichnung werden aus Organisation und Typ berechnet.

Innerhalb eines Einsatzes zählen Feuerwehr-Einträge, die sich nur in der Geräteliste oder in der Schreibweise
(`Anhänger, Verkehrssicherungs-` = `A-VSA`) unterscheiden, nur einmal. Teamart-Wörter nach dem Ort einer Feuerwehr
(Rettungshunde, Taucher, Wasserwacht, Notarzt, Polizei, THW, Bergwacht) ergeben die Teamart statt eines Fahrzeugs;
eine Zahl ohne Schrägstrich nach dem Ort gilt nicht als Kennzahl.

### Datenschutz

- Was nicht gespeichert werden darf, wird **beim Empfang** verworfen, nicht erst bei der Anzeige. Der Rohexport wird
  weder gespeichert noch geloggt; protokolliert werden nur Zeit, Absender-IP, Export-`_id` und Ergebnis.
- Adresse und Besatzungsstärke liegen nur als interne Metas (`ffami_mpf_address`, `ffami_mpf_crew`, als geschützte
  Metas ausgeblendet) am Beitrag und werden von keiner öffentlichen Ausgabe geliefert. Der Post-Typ `mission` hat
  keine REST-Ausgabe.
- Unzugeordnete Exporte werden nicht automatisch verworfen; sie bleiben intern liegen, bis sie zugeordnet oder im
  Backend von Hand verworfen werden.

## Entwicklung

```bash
composer install
composer test
```

Die Tests laufen ohne WordPress gegen schlanke Stubs (`tests/bootstrap.php`). Testdaten stammen ausschließlich aus
einem pseudonymisierten Beispielexport (`tests/fixtures/mpfeuer-einsatz.json`).
