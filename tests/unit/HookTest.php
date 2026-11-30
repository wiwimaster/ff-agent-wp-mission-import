<?php

require_once __DIR__ . '/MpfeuerTestCase.php';

/** ffami_mpfeuer_received meldet jede Zuordnung genau einmal, gleich auf welchem Weg. */
class HookTest extends MpfeuerTestCase {

    private ffami_mpfeuer_endpoint $endpoint;

    /** @var array<int, array{0:int,1:mixed,2:string}> */
    private array $fired = [];

    protected function setUp(): void {
        parent::setUp();
        $this->endpoint = new ffami_mpfeuer_endpoint();
        new ffami_mpfeuer_matcher();
        $this->configure();
        $this->fired = [];
        add_action('ffami_mpfeuer_received', function ($queue_id, $record, $result) {
            $this->fired[] = [$queue_id, $record, $result];
        }, 10, 3);
    }

    private function receive(array $changes = []): int {
        $this->endpoint->handle($this->request(json_encode($this->export($changes), JSON_UNESCAPED_UNICODE)));
        return ffami_mpfeuer_queue::find_by_export_id('00000000-0000-4000-8000-000000000001');
    }

    private function matched(): array {
        return array_values(array_filter($this->fired, fn($f) => $f[2] === 'zugeordnet'));
    }

    public function test_spaete_zuordnung_nach_widget_import_feuert_einmal(): void {
        $queue_id = $this->receive();
        $this->assertSame([[$queue_id, 'offen']], array_map(fn($f) => [$f[0], $f[2]], $this->fired)); // Eingang wie bisher

        $mission = $this->create_mission(self::EXPORT_TS + 30, ['MZF']);
        do_action('ffami_mission_saved', $mission, null, true);
        $matched = $this->matched();
        $this->assertCount(1, $matched);
        $this->assertSame($queue_id, $matched[0][0]);
        $this->assertInstanceOf(ffami_mpfeuer_record::class, $matched[0][1]);
        $this->assertSame('00000000-0000-4000-8000-000000000001', $matched[0][1]->id);
        $this->assertSame(['Drohne', 'MZF'], $matched[0][1]->vehicle_names()); // umgeschlüsselt wie im Endpunkt

        // weitere Widget-Importe desselben Einsatzes melden nichts mehr
        do_action('ffami_mission_saved', $mission, null, false);
        do_action('ffami_mission_saved', $mission, null, true);
        $this->assertCount(1, $this->matched());
    }

    public function test_spaete_zuordnung_ueber_echten_widget_import(): void {
        $queue_id = $this->receive();
        $url = '/hpWidget/TEST/mission/00000000-0000-4000-8000-0000000003aa';
        $GLOBALS['wp_stub']['remote'][FFAMI_DATA_ROOT . $url] = ['code' => 200, 'body' => json_encode([
            'title' => 'RD Personensuche', 'type' => 'OTHER', 'detail' => '<p>Text</p>', 'alarmDate' => (self::EXPORT_TS + 46) * 1000,
            'duration' => '2 h', 'location' => 'Musterort', 'personCount' => 3, 'vehicles' => [['title' => 'MZF']], 'images' => [],
        ])];
        new ffami_single_mission_import('m3aa', $url);
        $this->assertCount(1, $this->matched());
        $this->assertSame($queue_id, $this->matched()[0][0]);
    }

    public function test_zuordnung_beim_eingang_feuert_einmal(): void {
        $this->create_mission(self::EXPORT_TS);
        $queue_id = $this->receive();
        $this->assertSame([[$queue_id, 'zugeordnet']], array_map(fn($f) => [$f[0], $f[2]], $this->fired));
    }

    public function test_aktualisierter_export_meldet_wie_bisher_einmal(): void {
        $this->create_mission(self::EXPORT_TS);
        $this->receive();
        $this->receive(['Einsatz' => ['Allgemein' => ['Alarmstichwort' => 'THL 1']]]);
        $this->assertCount(2, $this->fired);
        $this->assertCount(2, $this->matched());
    }

    public function test_zuordnung_von_hand_feuert_einmal(): void {
        $a = $this->create_mission(self::EXPORT_TS - 60, ['HLF']);
        $b = $this->create_mission(self::EXPORT_TS + 60, ['TSF']);
        $queue_id = $this->receive(); // mehrdeutig
        $this->assertSame([], $this->matched());

        ffami_mpfeuer_matcher::assign_manually($queue_id, $b);
        $this->assertCount(1, $this->matched());
        $this->assertSame($queue_id, $this->matched()[0][0]);

        $this->assertFalse(ffami_mpfeuer_matcher::assign_manually($queue_id, 99999));
        $this->assertCount(1, $this->matched());
    }

    public function test_nachholen_meldet_nur_neue_zuordnungen(): void {
        $matched_mission = $this->create_mission(self::EXPORT_TS);
        $this->receive();                         // zugeordnet beim Eingang
        $this->assertCount(1, $this->matched());

        // zweiter Export ohne Einsatz, offen
        $this->endpoint->handle($this->request(json_encode($this->export([
            'Einsatz' => ['_id' => '00000000-0000-4000-8000-000000000002', 'Allgemein' => ['Zeit_Von' => '2026-09-26T03:21:14']],
        ]), JSON_UNESCAPED_UNICODE)));
        $second = ffami_mpfeuer_queue::find_by_export_id('00000000-0000-4000-8000-000000000002');
        $this->assertSame(ffami_mpfeuer_queue::STATUS_OPEN, ffami_mpfeuer_queue::get_status($second));

        // Einsatz erscheint, ohne dass ffami_mission_saved feuert; Nachholen im Backend
        $this->create_mission((int) get_post_meta($second, 'ffami_alarm_ts', true));
        $this->fired = [];
        ffami_mpfeuer_matcher::retry();
        $this->assertSame([[$second, 'zugeordnet']], array_map(fn($f) => [$f[0], $f[2]], $this->fired));
        $this->assertNotSame('', get_post_meta($matched_mission, 'ffami_mpf_id', true));
    }

    public function test_nachholen_meldet_umhaengen_nach_geloeschtem_einsatz(): void {
        $first = $this->create_mission(self::EXPORT_TS);
        $queue_id = $this->receive();
        unset($GLOBALS['wp_stub']['posts'][$first]);        // Einsatz gelöscht
        $second = $this->create_mission(self::EXPORT_TS + 20);
        $this->fired = [];
        ffami_mpfeuer_matcher::retry();
        $this->assertSame([[$queue_id, 'zugeordnet']], array_map(fn($f) => [$f[0], $f[2]], $this->fired));
        $this->assertSame((string) $second, get_post_meta($queue_id, 'ffami_matched_post', true));
    }
}
