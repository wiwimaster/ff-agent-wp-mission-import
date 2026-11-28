<?php

require_once __DIR__ . '/MpfeuerTestCase.php';

/** Befehl wp ffami mpfeuer reklassifizieren (Probe, Sicherung, schreiben). */
class CliTest extends MpfeuerTestCase {

    private string $backup = '';

    protected function tearDown(): void {
        if ($this->backup !== '' && file_exists($this->backup)) { unlink($this->backup); }
        parent::tearDown();
    }

    /** Alter Warteschlangen-Eintrag (vor der Neuordnung) mit zugeordnetem Einsatz. */
    private function legacy_entry(): array {
        $units = [
            ['label' => 'Florian Musterdorf Land 3/2', 'org' => 'FW', 'type' => '', 'fire' => true, 'known' => true],
            ['label' => 'Florian Beispielstadt 40/1', 'org' => 'FW', 'type' => '', 'fire' => true, 'known' => true],
            ['label' => 'RTW (BRK)', 'org' => 'BRK', 'type' => 'RTW', 'fire' => false, 'known' => true, 'source' => ''],
            ['label' => 'Weitere Einheit', 'org' => '', 'type' => '', 'fire' => false, 'known' => false, 'source' => '1.2.4 XY WW Musterdorf 91/1 ()'],
            ['label' => 'Weitere Einheit', 'org' => '', 'type' => '', 'fire' => false, 'known' => false, 'source' => 'Erika Mustermann'],
        ];
        $record = ffami_mpfeuer_record::from_array(['id' => '00000000-0000-4000-8000-0000000000cc', 'start_ts' => self::EXPORT_TS, 'units' => $units]);
        [$qid] = ffami_mpfeuer_queue::store($record);
        $mission = $this->create_mission(self::EXPORT_TS);
        ffami_mpfeuer_queue::set_status($qid, ffami_mpfeuer_queue::STATUS_MATCHED, $mission);
        update_post_meta($mission, 'ffami_mpf_queue_id', $qid);
        update_post_meta($mission, 'ffami_mpf_units', ['Florian Musterdorf Land 3/2', 'Florian Beispielstadt 40/1', 'RTW (BRK)', '2× Weitere Einheit']);
        update_post_meta($mission, 'ffami_mpf_unknown', ['vehicles' => [], 'units' => ['1.2.4 XY WW Musterdorf 91/1 ()', 'Erika Mustermann']]);
        return [$qid, $mission];
    }

    public function test_probe_zaehlt_und_schreibt_nichts(): void {
        [$qid, $mission] = $this->legacy_entry();
        $before = get_post($qid)->post_content;
        $s = ffami_mpfeuer_cli::run(false);
        $this->assertSame(1, $s['eintraege']);
        $this->assertSame(1, $s['geaendert']);
        $this->assertSame(2, $s['weitere_vorher']);
        $this->assertSame(0, $s['weitere_nachher']);
        $this->assertSame(2, $s['florian_vorher']);
        $this->assertSame(0, $s['florian_nachher']);
        $this->assertSame(['Kreisbrandinspektion …' => 1, 'Fahrzeug (Feuerwehr …)' => 1, 'Rettungsdienst (BRK)' => 1, 'Wasserrettung (Wasserwacht)' => 1], $s['etiketten']);
        $this->assertSame($before, get_post($qid)->post_content);
        $this->assertContains('2× Weitere Einheit', get_post_meta($mission, 'ffami_mpf_units', true));
    }

    public function test_schreiben_mit_sicherung(): void {
        [$qid, $mission] = $this->legacy_entry();
        $this->backup = sys_get_temp_dir() . '/ffami-cli-test-' . getmypid() . '.json';
        ffami_mpfeuer_cli::run(true, $this->backup);
        $this->assertSame(
            ['Kreisbrandinspektion Musterdorf', 'Fahrzeug (Feuerwehr Beispielstadt)', 'Rettungsdienst (BRK)', 'Wasserrettung (Wasserwacht)'],
            get_post_meta($mission, 'ffami_mpf_units', true)
        );
        $this->assertSame([], get_post_meta($mission, 'ffami_mpf_unknown', true)['units']);
        $saved = json_decode((string) file_get_contents($this->backup), true);
        $this->assertSame($mission, $saved[0]['mission_id']);
        $this->assertContains('2× Weitere Einheit', $saved[0]['ffami_mpf_units']);
        // Warteschlange: Rohbezeichnung bleibt intern, Name verworfen
        $json = get_post($qid)->post_content;
        $this->assertSame('Florian Musterdorf Land 3/2', json_decode($json, true)['units'][0]['source']);
        $this->assertStringNotContainsString('Mustermann', $json);
        // Zweiter Lauf ändert nichts mehr
        $this->assertSame(0, ffami_mpfeuer_cli::run(false)['zu_schreiben']);
    }

    public function test_sicherung_mit_inhalt_rechte_600_und_zuruecksetzen(): void {
        [$qid, $mission] = $this->legacy_entry();
        $before = get_post($qid)->post_content;
        $this->backup = sys_get_temp_dir() . '/ffami-cli-test-' . getmypid() . '.json';
        ffami_mpfeuer_cli::run(true, $this->backup);
        $this->assertSame('600', substr(sprintf('%o', fileperms($this->backup)), -3));
        $this->assertSame($before, json_decode((string) file_get_contents($this->backup), true)[0]['post_content']);
        $this->assertNotSame($before, get_post($qid)->post_content);
        $this->assertSame(1, ffami_mpfeuer_cli::restore($this->backup));
        $this->assertSame($before, get_post($qid)->post_content);
        $this->assertContains('2× Weitere Einheit', get_post_meta($mission, 'ffami_mpf_units', true));
        // Vorhandene Sicherung wird nicht überschrieben
        $this->expectException(RuntimeException::class);
        ffami_mpfeuer_cli::run(true, $this->backup);
    }

    public function test_andere_zuordnung_wird_uebersprungen(): void {
        [$qid, $mission] = $this->legacy_entry();
        update_post_meta($mission, 'ffami_mpf_queue_id', $qid + 100);
        $s = ffami_mpfeuer_cli::run(false);
        $this->assertSame(1, $s['uebersprungen']);
        $this->assertSame(0, $s['zu_schreiben']);
    }

    public function test_fehler_beim_schreiben_bricht_ab(): void {
        [$qid] = $this->legacy_entry();
        $this->backup = sys_get_temp_dir() . '/ffami-cli-test-' . getmypid() . '.json';
        $GLOBALS['wp_stub']['insert_fail'] = true;
        try {
            ffami_mpfeuer_cli::run(true, $this->backup);
            $this->fail('Fehler erwartet');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Eintrag ' . $qid . '; vorher 0 von 1 geschrieben', $e->getMessage());
        }
    }

    public function test_schreiben_ohne_sicherung_wird_abgewiesen(): void {
        $this->legacy_entry();
        $this->expectException(RuntimeException::class);
        ffami_mpfeuer_cli::run(true, '');
    }
}
