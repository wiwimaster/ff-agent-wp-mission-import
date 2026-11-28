<?php

require_once __DIR__ . '/MpfeuerTestCase.php';

/** Parser und Datenregeln (§2 der Spec). */
class RecordTest extends MpfeuerTestCase {

    private function record(array $changes = []): ffami_mpfeuer_record {
        return ffami_mpfeuer_record::from_export($this->export($changes), ['Steinebach 11/1' => 'MZF']);
    }

    public function test_erlaubte_felder_werden_uebernommen(): void {
        $r = $this->record();
        $this->assertSame('00000000-0000-4000-8000-000000000001', $r->id);
        $this->assertSame('INF SONSTIGES', $r->stichwort);
        $this->assertSame('#INF#Anforderung Rettungshunde', $r->einsatzart);
        $this->assertSame('Sonstiges', $r->kategorie);
        $this->assertSame(4, $r->person_count);
        $this->assertSame('Musterweg 1', $r->address['strasse']);
        $this->assertSame('Anforderung Rettungshunde', ffami_mpfeuer_record::clean_einsatzart($r->einsatzart));
    }

    public function test_verbotene_felder_fehlen_im_gespeicherten_datensatz(): void {
        $stored = json_encode($this->record()->to_array(), JSON_UNESCAPED_UNICODE);
        foreach (['Vorname', 'Nachname', 'Leitstelle', 'A 9.9 999999', 'SCHLEIFE', 'Freitext', 'Alarmgeber',
                  'Leitstellen_Nr', 'Tagebuch', 'Einsatzleiter', 'Aufgabe', 'MML_', 'Zeit_AUS', 'Zeit_EIN'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $stored, $forbidden . ' darf nicht gespeichert werden');
        }
        // Ausrückzeiten der Fahrzeuge (01:29:28) dürfen in keiner Form auftauchen
        $this->assertStringNotContainsString('01:29', $stored);
        $this->assertSame(['id', 'start_ts', 'end_ts', 'stichwort', 'einsatzart', 'kategorie', 'address', 'vehicles', 'units', 'person_count'], array_keys($this->record()->to_array()));
    }

    public function test_personal_nur_als_anzahl_auch_mit_rollen(): void {
        $data = $this->export();
        $data['Einsatz']['Personal'][0]['Aufgabe'] = 'Gruppenführer';
        $data['Einsatz']['Allgemein']['Einsatzleiter'] = 'Vorname1 Nachname1';
        $r = ffami_mpfeuer_record::from_export($data);
        $stored = json_encode($r->to_array(), JSON_UNESCAPED_UNICODE);
        $this->assertSame(4, $r->person_count);
        $this->assertStringNotContainsString('Gruppenführer', $stored);
        $this->assertStringNotContainsString('Nachname1', $stored);
    }

    public function test_zeitzonenumrechnung_sommerzeit(): void {
        $r = $this->record();
        $this->assertSame(self::EXPORT_TS, $r->start_ts);
        $this->assertSame('2026-09-25 23:21:14', gmdate('Y-m-d H:i:s', $r->start_ts));
        $this->assertSame('2026-09-26 01:53:51', gmdate('Y-m-d H:i:s', $r->end_ts));
        $this->assertSame(153, $r->duration_minutes());
    }

    public function test_zeitzonenumrechnung_winterzeit_und_ungueltig(): void {
        $this->assertSame('2026-01-15 11:00:00', gmdate('Y-m-d H:i:s', ffami_mpfeuer_record::parse_time('2026-01-15T12:00:00')));
        $this->assertNull(ffami_mpfeuer_record::parse_time('gestern'));
        $this->assertNull(ffami_mpfeuer_record::parse_time(null));
    }

    public function test_fahrzeuge_ueber_zuordnungstabelle_und_besatzung_intern(): void {
        $data = $this->export();
        $data['Einsatz']['Fahrzeuge'][1]['Besatzung'] = 6;
        $r = ffami_mpfeuer_record::from_export($data, ['Steinebach 11/1' => 'MZF']);
        $this->assertSame(['Drohne', 'MZF'], $r->vehicle_names());
        $this->assertSame(6, $r->vehicles[1]['crew']);
        $this->assertTrue($r->vehicles[1]['known']);
        $this->assertFalse($r->vehicles[0]['known']);
        $this->assertSame(['Drohne'], $r->unknown_entries()['vehicles']);
    }

    private static function label(string $raw): string {
        $u = ffami_mpfeuer_record::classify_unit($raw);
        return in_array($u['kind'], ['unbekannt', 'verworfen'], true) ? $u['kind'] : $u['label'];
    }

    private static function labels_of(array $bezeichnungen): array {
        $data = ['Einsatz' => ['_id' => '00000000-0000-4000-8000-0000000000aa', 'Allgemein' => [],
            'Sonstige_EK' => array_map(fn($b) => ['Bezeichnung' => $b], $bezeichnungen)]];
        return ffami_mpfeuer_record::from_export($data)->unit_labels();
    }

    public function test_feuerwehr_funkrufnamen(): void {
        $this->assertSame('Feuerwehr Musterdorf', self::label('Florian Musterdorf'));
        $this->assertSame('Feuerwehr Musterdorf', self::label('Florian Musterdorf ()'));
        $this->assertSame('Fahrzeug (Feuerwehr Musterdorf)', self::label('Florian Musterdorf 40/1'));
        $this->assertSame('Fahrzeug (Feuerwehr Musterdorf)', self::label('Florian Musterdorf 40/1 (Rettungssatz, hydraulisch)'));
        $this->assertSame('Fahrzeug (Feuerwehr Musterdorf)', self::label('Florian Musterdorf A-VSA'));
        $this->assertSame('Fahrzeug (Feuerwehr Musterdorf)', self::label('Florian Musterdorf Anhänger, Verkehrssicherungs-'));
        $this->assertSame('Fahrzeug (Feuerwehr Musterdorf)', self::label('Florian Musterdorf UAV+Wärmebildkamera'));
        $this->assertSame('Feuerwehr Ober-Musterdorf', self::label('Florian Ober-Musterdorf'));
        $this->assertSame('Fahrzeug (Feuerwehr Weil am Mustersee)', self::label('Florian Weil am Mustersee 11/1'));
        $this->assertSame('unbekannt', self::label('Florian XYZ'));
    }

    public function test_kreisbrandinspektion(): void {
        $this->assertSame('Kreisbrandinspektion Beispielstadt', self::label('Florian Beispielstadt Land 3/2'));
        $this->assertSame('Kreisbrandinspektion Beispielstadt', self::label('Florian Beispielstadt Land Presseteam'));
        $this->assertSame('Kreisbrandinspektion Beispielstadt', self::label('Florian Beispielstadt Land Presse-Infoalarm'));
        $this->assertSame('Kreisbrandinspektion Beispielstadt', self::label('1.2.4 XY FL Beispielstadt-Land 2 ()'));
        $this->assertSame('Kreisbrandinspektion Beispielstadt', self::label('Florian Beispielstadt Land 2 ()Kreis-/Stadtbrandrat (KBR, SBR) ()'));
    }

    public function test_rettungshunde_der_feuerwehr_und_freitexte(): void {
        $this->assertSame('Rettungshundestaffel (Feuerwehr Musterdorf)', self::label('Florian Musterdorf Rettungshunde'));
        $this->assertSame('Rettungshundestaffel (Feuerwehr Musterdorf)', self::label('Florian Musterdorf Rettungshunde Mantrailer'));
        $this->assertSame('Rettungshundestaffel (Malteser)', self::label('SEG Rettungshunde Beispielstadt MHD'));
        $this->assertSame('Rettungshundestaffel (Johanniter)', self::label('SEG Rettungshunde Beispielstadt JUH'));
        $this->assertSame('Rettungshundestaffel (DLRG)', self::label('SEG Rettungshunde Beispielstadt DLRG'));
        $this->assertSame('Rettungshundestaffel', self::label('Rettungshunde - Beispielstadt'));
        $this->assertSame('Rettungshundestaffel (ASB)', self::label('Sama Beispielstadt 51/59/1'));
        $this->assertSame('Drohne (Fachberater des Landkreises)', self::label('Fachberater Drohne Beispielstadt'));
        $this->assertSame('Drohne (Wasserwacht)', self::label('Wasserwacht Musterdorf UAV+Wärmebildkamera'));
    }

    public function test_praefixe_und_kennzahlen(): void {
        $this->assertSame('Rettungsdienst (BRK)', self::label('Rotkreuz Musterdorf 71/1'));
        $this->assertSame('Rettungsdienst (Malteser)', self::label('Johannes Musterdorf 76/2'));
        $this->assertSame('Wasserrettung (DLRG)', self::label('Pelikan Musterdorf 91/1'));
        $this->assertSame('Wasserrettung (Wasserwacht)', self::label('Wasserwacht Musterdorf 99/1'));
        $this->assertSame('THW', self::label('Heros Beispielstadt 42/71 Bagger'));
        $this->assertSame('Rettungshubschrauber', self::label('Christoph 99'));
        $this->assertSame('Polizei', self::label('Polizei Musterdorf'));
        $this->assertSame('Bergwacht', self::label('Edelweiß Musterdorf'));
        $this->assertSame('Katastrophenschutz', self::label('Kater Beispielstadt 13/1'));
        $this->assertSame('Krisenintervention', self::label('KIT Beispielstadt'));
        $this->assertSame('Straßenmeisterei', self::label('Straßenmeisterei Musterdorf'));
    }

    public function test_altes_leitstellenformat(): void {
        $this->assertSame('Fahrzeug (Feuerwehr Musterdorf)', self::label('1.2.4 XY FL Musterdorf 40/1 ()'));
        $this->assertSame('Fahrzeug (Feuerwehr Musterdorf)', self::label('l.2.4 XYFL Musterdorf A-VSA ()'));
        $this->assertSame('Feuerwehr Ober-Musterdorf', self::label('1.2.1 XYZ FF Ober-Musterdorf ()'));
        $this->assertSame('Feuerwehr Flugplatz Musterdorf', self::label('1.2.4 XY WF Flugplatz Musterdorf ()'));
        $this->assertSame('Wasserrettung (Wasserwacht)', self::label('1.2.4. XY WW Musterdorf 91/1 (Tauchgerät)'));
        $this->assertSame('Wasserrettung (DLRG)', self::label('1.2.4 XY PL Beispielstadt Land 7/1 ()'));
        $this->assertSame('Rettungsdienst (BRK)', self::label('1.2.3 XY RK Musterdorf 71/1 ()'));
        $this->assertSame('THW', self::label('1.2.4 XY HER Beispielstadt 86/94 ()'));
        $this->assertSame('Wasserrettung', self::label('1.2.4 XY EL Wasserrettung Beispielstadt ()'));
        $this->assertSame('Katastrophenschutz', self::label('1.2.4 XY FüGK Beispielstadt ()'));
        $this->assertSame('Rettungshubschrauber', self::label('1.4.1 X-Y Christoph 99 (RTH-ADAC) ()'));
        $this->assertSame('Bergwacht', self::label('1.1 XY Edelweis/CH mit Wärmebildkamera ()'));
        $this->assertSame('Straßenmeisterei', self::label('1.2.4 XY Straßenmeisterei Musterdorf ()'));
        $this->assertSame('verworfen', self::label('1.2 ILS Schichtführer ()'));
        $this->assertSame('verworfen', self::label('1.2 ILS Lagedienst Sammelruf ()'));
    }

    public function test_rollen_fuelltext_und_namen_werden_verworfen(): void {
        foreach (['Tetra RD_XY', 'Fehlt: zuständige Dienststelle ()', '--- einsatzmittel ---', '(ALARMSCHREIBEN ENDE)',
                  'Das Alarmschreiben darf nur intern verwendet werden.', 'den Status 5 (Sprechwunsch) verwenden.',
                  'kein First Responder mit Zeitvorteil', 'Diensthabender Lkr XY', 'Einsatzleiter Wasserrettung Musterdorf',
                  'Kommandant Musterdorf', 'Leitstelle Beispielstadt Schichtführer', 'Erika Mustermann', 'XY 1'] as $raw) {
            $this->assertSame('verworfen', self::label($raw), $raw);
        }
        // Mit Kennzahl oder Organisationswort bleibt Unbekanntes für die Prüfliste, aber nicht öffentlich
        $this->assertSame('unbekannt', self::label('XYZ 40-1'));
        $this->assertSame('unbekannt', self::label('FF XY'));
        $labels = self::labels_of(['XYZ 40-1', 'Erika Mustermann', 'Tetra RD_XY', 'Florian Musterdorf']);
        $this->assertSame(['Feuerwehr Musterdorf'], $labels);
        $data = ['Einsatz' => ['_id' => '00000000-0000-4000-8000-0000000000ab', 'Allgemein' => [],
            'Sonstige_EK' => [['Bezeichnung' => 'XYZ 40-1'], ['Bezeichnung' => 'Erika Mustermann']]]];
        $r = ffami_mpfeuer_record::from_export($data);
        $this->assertSame(['XYZ 40-1'], $r->unknown_entries()['units']);
        $this->assertStringNotContainsString('Mustermann', json_encode($r->to_array(), JSON_UNESCAPED_UNICODE));
    }

    public function test_regel_4_und_zusammenfassen(): void {
        // ELW und unbekannte Kennzahl gehen zur Teamart, mit der die Organisation schon da ist
        $this->assertSame(
            ['3× Rettungshundestaffel (Malteser)', '3× Rettungshundestaffel (DLRG)', '2× Fahrzeug (Feuerwehr Musterdorf)'],
            self::labels_of(['Johannes Beispielstadt 51/59/1', 'Johannes Beispielstadt 11/10/1', 'Johannes Musterdorf 51/11/1',
                'SEG Rettungshunde Beispielstadt DLRG', 'Pelikan Beispielstadt Land 9/1', 'Pelikan Beispielstadt Land 9/2',
                'Florian Musterdorf 40/1', 'Florian Musterdorf UAV+Wärmebildkamera'])
        );
        // Sonst gilt die Grundteamart der Organisation
        $this->assertSame(
            ['Rettungsdienst (Malteser)', 'Wasserrettung (DLRG)', 'THW'],
            self::labels_of(['Johannes Musterdorf 11/10/1', 'Pelikan Musterdorf 9/1', 'Heros Musterdorf 1/2'])
        );
    }

    public function test_gleiche_feuerwehr_bezeichnung_zaehlt_einmal(): void {
        $this->assertSame(
            ['Fahrzeug (Feuerwehr Musterdorf)', 'Feuerwehr Beispielstadt', '2× Rettungshundestaffel (Malteser)'],
            self::labels_of(['1.2.4 XY FL Musterdorf 42/1 (Löschwasser)', '1.2.4 XY FL Musterdorf 42/1 (Pressluftatmer)',
                '1.2.4 XY FL Musterdorf 42/1 ()', 'Florian Beispielstadt', 'FF Beispielstadt',
                'Johannes Musterdorf 51/59/1', 'Johannes Musterdorf 51/59/2'])
        );
        $this->assertSame(['Fahrzeug (Feuerwehr Beispielstadt)'],
            self::labels_of(['Florian Beispielstadt A-VSA', 'Florian Beispielstadt Anhänger, Verkehrssicherungs- ()']));
        $this->assertSame(['2× Fahrzeug (Feuerwehr Beispielstadt)'],
            self::labels_of(['Florian Beispielstadt 40/1', 'Florian Beispielstadt 40/2']));
    }

    public function test_teamart_woerter_nach_dem_ort_und_zahl_ohne_schraegstrich(): void {
        $this->assertSame('Wasserrettung (Feuerwehr Musterdorf)', self::label('Florian Musterdorf Taucher'));
        $this->assertSame('Wasserrettung (Wasserwacht)', self::label('FF Musterdorf Wasserwacht'));
        $this->assertSame('Rettungsdienst (Feuerwehr Musterdorf)', self::label('Florian Musterdorf Notarzt'));
        $this->assertSame('Polizei', self::label('Florian Musterdorf Polizei'));
        $this->assertSame('THW', self::label('Florian Musterdorf THW'));
        $this->assertSame('Bergwacht', self::label('Florian Musterdorf Bergwacht'));
        $this->assertSame('Feuerwehr Musterdorf', self::label('1.2.4 XY FL Musterdorf 1 ()'));
        $this->assertSame('Kreisbrandinspektion Musterdorf', self::label('Florian Musterdorf Land 1'));
        $this->assertSame('unbekannt', self::label('FF XYZ'));
    }

    public function test_telefonnummern_und_namen_werden_verworfen(): void {
        foreach (['Max Mustermann 0171-2345678', 'Leitstelle 08141/22770', 'Anrufer Feuerwehrmann Huber', 'Herr Muster 12345/1'] as $raw) {
            $this->assertSame('verworfen', self::label($raw), $raw);
        }
        $this->assertSame('unbekannt', self::label('XYZ 46-1'));
    }

    public function test_quelle_bleibt_intern_und_neuberechnung(): void {
        $u = ffami_mpfeuer_record::classify_unit('Rotkreuz Musterdorf 71/1');
        $this->assertSame('Rotkreuz Musterdorf 71/1', $u['source']);
        // Alter Bestand ohne Rohbezeichnung: aus Organisation und Typ
        $legacy = fn($org, $type) => ffami_mpfeuer_record::reclassify_unit(['label' => $type . ' (' . $org . ')', 'org' => $org, 'type' => $type, 'fire' => false, 'known' => true, 'source' => ''])['label'];
        $this->assertSame('Rettungsdienst (BRK)', $legacy('BRK', 'RTW'));
        $this->assertSame('Rettungshundestaffel (Johanniter)', $legacy('JUH', 'Rettungshunde-Fahrzeug'));
        $this->assertSame('Rettungshundestaffel (Malteser)', $legacy('MHD', 'Rettungshundestaffel'));
        $this->assertSame('Drohne (THW)', $legacy('THW', 'Drohne'));
        $this->assertSame('Rettungsdienst (Malteser)', $legacy('MHD', 'ELW'));
        // Alter Datensatz: Feuerwehr mit Rohnamen als Etikett, Unbekanntes mit source
        $r = ffami_mpfeuer_record::from_array(['id' => 'x', 'units' => [
            ['label' => 'Florian Musterdorf Land 3/2', 'org' => 'FW', 'type' => '', 'fire' => true, 'known' => true],
            ['label' => 'ELW (MHD)', 'org' => 'MHD', 'type' => 'ELW', 'fire' => false, 'known' => true, 'source' => ''],
            ['label' => 'Rettungshundestaffel (MHD)', 'org' => 'MHD', 'type' => 'Rettungshundestaffel', 'fire' => false, 'known' => true, 'source' => ''],
            ['label' => 'Weitere Einheit', 'org' => '', 'type' => '', 'fire' => false, 'known' => false, 'source' => 'Pelikan Musterdorf 9/1'],
            ['label' => 'Weitere Einheit', 'org' => '', 'type' => '', 'fire' => false, 'known' => false, 'source' => 'Tetra RD_XY'],
        ]]);
        $r->reclassify();
        $this->assertSame(['Kreisbrandinspektion Musterdorf', '2× Rettungshundestaffel (Malteser)', 'Wasserrettung (DLRG)'], $r->unit_labels());
        $this->assertSame([], $r->unknown_entries()['units']);
        $this->assertSame('Florian Musterdorf Land 3/2', $r->units[0]['source']);
    }

    public function test_beispielexport_ohne_standort_und_ohne_weitere_einheit(): void {
        $labels = $this->record()->unit_labels();
        $joined = implode(' | ', $labels);
        foreach (['Dachau', 'Fürstenfeldbruck', 'Landsberg', 'Starnberg', 'Tetra', 'SEG', 'Weitere Einheit', 'Florian', 'Pelikan'] as $word) {
            $this->assertStringNotContainsString($word, $joined);
        }
        $this->assertContains('6× Rettungshundestaffel (Johanniter)', $labels);
        $this->assertCount(1, preg_grep('/^2× Fahrzeug \(Feuerwehr /u', $labels));
        $this->assertContains('Rettungshundestaffel', $labels);
        $this->assertDoesNotMatchRegularExpression('/\d\/\d/', $joined);
    }

    public function test_ungueltige_exporte_werden_abgewiesen(): void {
        $this->expectException(InvalidArgumentException::class);
        ffami_mpfeuer_record::from_export(['_version' => '2016.4', 'Einsatz' => ['_id' => 'keine-uuid']]);
    }

    public function test_roundtrip_ueber_array(): void {
        $r = $this->record();
        $this->assertEquals($r, ffami_mpfeuer_record::from_array(json_decode(json_encode($r->to_array()), true)));
    }
}
