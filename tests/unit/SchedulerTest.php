<?php

require_once __DIR__ . '/MpfeuerTestCase.php';

/** Scheduler mit fester Uhrzeit. */
class ffami_test_scheduler extends ffami_scheduler {
    public int $fixed_now = 0;
    protected function now(): int { return $this->fixed_now; }
}

/** Stundenlauf (letzte 30 Tage) und Tageslauf (laufendes Jahr) für späte Änderungen in FF Agent. */
class SchedulerTest extends MpfeuerTestCase {

    /** 2026-11-30 12:00 UTC */
    private const NOW = 1796040000;

    private ffami_test_scheduler $scheduler;

    protected function setUp(): void {
        parent::setUp();
        update_option('ffami_uid', 'TEST');
        $this->scheduler = new ffami_test_scheduler();
        $this->scheduler->fixed_now = self::NOW;
    }

    private function url(string $n): string {
        return '/hpWidget/TEST/mission/00000000-0000-4000-8000-0000000001' . $n;
    }

    private function stub_widget(string $n, int $alarm_ts, array $changes = []): void {
        $data = array_merge([
            'title'       => 'THL Ölspur',
            'type'        => 'THL',
            'detail'      => '<p>Erster Text</p>',
            'alarmDate'   => $alarm_ts * 1000,
            'duration'    => '45 min',
            'location'    => 'Musterort',
            'personCount' => 5,
            'vehicles'    => [['title' => 'HLF']],
            'images'      => [],
        ], $changes);
        $GLOBALS['wp_stub']['remote'][FFAMI_DATA_ROOT . $this->url($n)] = ['code' => 200, 'body' => json_encode($data)];
    }

    /** Einsatz anlegen, wie ihn der normale Import gespeichert hätte. */
    private function import(string $n, int $alarm_ts): int {
        $this->stub_widget($n, $alarm_ts);
        new ffami_single_mission_import('m' . $n, $this->url($n));
        return (int) array_key_last($GLOBALS['wp_stub']['posts']);
    }

    private function queued(string $hook): array {
        return array_values(array_filter($GLOBALS['wp_stub']['as'], fn($a) => $a['hook'] === $hook));
    }

    public function test_einsatz_von_vor_20_tagen_mit_geaendertem_detail_wird_im_stundenlauf_gespeichert(): void {
        $alarm = self::NOW - 20 * DAY_IN_SECONDS;
        $id = $this->import('01', $alarm);
        $fired = [];
        add_action('ffami_mission_saved', function ($post_id, $m, $changed) use (&$fired) { $fired[] = [$post_id, $changed]; }, 10, 3);

        $this->stub_widget('01', $alarm, ['detail' => '<p>Nachgetragener Bericht</p>', 'externalInfoUrl' => 'https://example.invalid/bericht']);
        $this->assertSame(1, $this->scheduler->poll_window_missions());
        wp_stub_run_actions();

        $this->assertSame([[$id, true]], $fired);
        $this->assertSame('<p>Nachgetragener Bericht</p>', get_post($id)->post_content);
        $this->assertSame('https://example.invalid/bericht', get_post_meta($id, 'ffami_mission_external_url', true));
        $this->assertSame([], get_option('ffami_pending_missions'));

        // nächster Stundenlauf ohne Änderung: abgerufen, aber nicht gespeichert
        get_post($id)->post_content = 'unberührt';
        $this->scheduler->poll_window_missions();
        wp_stub_run_actions();
        $this->assertSame([[$id, true], [$id, false]], $fired);
        $this->assertSame('unberührt', get_post($id)->post_content);
    }

    public function test_stundenlauf_nimmt_nur_die_letzten_30_tage(): void {
        $this->import('01', self::NOW - 2 * 3600);
        $this->import('02', self::NOW - 29 * DAY_IN_SECONDS);
        $this->import('03', self::NOW - 31 * DAY_IN_SECONDS);
        $this->scheduler->poll_window_missions();
        $ids = array_map(fn($a) => $a['args']['mission_id'], $this->queued('ffami_import_single_mission'));
        sort($ids);
        $this->assertSame(['m01', 'm02'], $ids);
    }

    public function test_sperre_verhindert_doppeltes_einreihen(): void {
        $this->import('01', self::NOW - DAY_IN_SECONDS);
        $this->assertSame(1, $this->scheduler->poll_window_missions());
        $this->assertSame(0, $this->scheduler->poll_window_missions()); // noch nicht abgearbeitet
        $this->assertCount(1, $this->queued('ffami_import_single_mission'));
    }

    public function test_ohne_uid_kein_lauf(): void {
        $this->import('01', self::NOW - DAY_IN_SECONDS);
        delete_option('ffami_uid');
        $this->assertSame(0, $this->scheduler->poll_window_missions());
        $this->assertSame(0, $this->scheduler->poll_year_missions());
    }

    public function test_tageslauf_prueft_laufendes_jahr_ohne_die_letzten_30_tage(): void {
        $this->import('01', self::NOW - 5 * DAY_IN_SECONDS);   // Stundenlauf
        $older = $this->import('02', self::NOW - 40 * DAY_IN_SECONDS);
        $spring = $this->import('03', strtotime('2026-03-01 10:00 UTC'));
        $this->import('04', strtotime('2025-12-30 10:00 UTC')); // Vorjahr

        $this->assertSame(1, $this->scheduler->poll_year_missions());
        $chunks = $this->queued('ffami_poll_year_chunk');
        $this->assertCount(1, $chunks);
        $post_ids = $chunks[0]['args']['post_ids'];
        sort($post_ids);
        $this->assertSame([$older, $spring], $post_ids);
        $this->assertGreaterThan(self::NOW, $chunks[0]['time']);
        $this->assertCount(0, $this->queued('ffami_import_single_mission')); // noch kein Abruf

        // Teilstück läuft: Einzelimporte werden eingereiht, geänderter Einsatz wird gespeichert
        $fired = [];
        add_action('ffami_mission_saved', function ($post_id, $m, $changed) use (&$fired) { $fired[$post_id] = $changed; }, 10, 3);
        $this->stub_widget('03', strtotime('2026-03-01 10:00 UTC'), ['images' => [], 'detail' => '<p>Neu</p>']);
        wp_stub_run_actions('ffami_poll_year_chunk');
        $ids = array_map(fn($a) => $a['args']['mission_id'], $this->queued('ffami_import_single_mission'));
        sort($ids);
        $this->assertSame(['m02', 'm03'], $ids);
        wp_stub_run_actions();
        ksort($fired);
        $this->assertSame([$older => false, $spring => true], $fired);
    }

    public function test_tageslauf_verteilt_die_abrufe(): void {
        for ($i = 0; $i < 12; $i++) {
            $this->import(sprintf('%02d', $i + 10), self::NOW - (40 + $i) * DAY_IN_SECONDS);
        }
        $this->assertSame(3, $this->scheduler->poll_year_missions()); // 12 Einsätze, je 5
        $times = array_map(fn($a) => $a['time'], $this->queued('ffami_poll_year_chunk'));
        $this->assertCount(3, array_unique($times));
        $this->assertLessThanOrEqual(self::NOW + 72000 + 60, max($times));
        $this->assertGreaterThanOrEqual(3600, $times[1] - $times[0]);

        // zweiter Tageslauf am selben Tag plant dieselben Teilstücke nicht doppelt
        $this->scheduler->poll_year_missions();
        $this->assertCount(3, $this->queued('ffami_poll_year_chunk'));
    }

    public function test_tageslauf_im_januar_tut_nichts(): void {
        $this->scheduler->fixed_now = strtotime('2027-01-20 12:00 UTC');
        $this->import('01', strtotime('2027-01-02 10:00 UTC'));
        $this->assertSame(0, $this->scheduler->poll_year_missions());
    }

    public function test_verwaiste_sperre_wird_geloest(): void {
        $this->import('01', self::NOW - DAY_IN_SECONDS);
        update_option('ffami_pending_missions', ['m01']);   // Import brach ab, finally lief nicht
        $this->assertSame(1, $this->scheduler->poll_window_missions());
        $this->assertSame(['m01'], get_option('ffami_pending_missions'));
        $this->assertCount(1, $this->queued('ffami_import_single_mission'));
    }
}
