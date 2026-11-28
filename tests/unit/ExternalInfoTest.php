<?php

require_once __DIR__ . '/MpfeuerTestCase.php';

/** Optionaler externer Verweis aus dem Widget (externalInfoUrl/externalInfoLabel). */
class ExternalInfoTest extends MpfeuerTestCase {

    private const URL = '/hpWidget/TEST/mission/00000000-0000-4000-8000-0000000000bb';

    private function fixture(string $name, array $changes = []): array {
        $data = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/' . $name), true);
        foreach ($changes as $k => $v) {
            if ($v === null) { unset($data[$k]); } else { $data[$k] = $v; }
        }
        return $data;
    }

    private function import(array $data): int {
        $GLOBALS['wp_stub']['remote'][FFAMI_DATA_ROOT . self::URL] = ['code' => 200, 'body' => json_encode($data)];
        new ffami_single_mission_import('2026-09-21_16-13-20', self::URL);
        return (int) array_key_last($GLOBALS['wp_stub']['posts']);
    }

    private function metas(int $id): array {
        return [
            'url'   => get_post_meta($id, 'ffami_mission_external_url', true),
            'label' => get_post_meta($id, 'ffami_mission_external_label', true),
            'has_url'   => array_key_exists('ffami_mission_external_url', $GLOBALS['wp_stub']['meta'][$id] ?? []),
            'has_label' => array_key_exists('ffami_mission_external_label', $GLOBALS['wp_stub']['meta'][$id] ?? []),
        ];
    }

    public function test_import_mit_externem_verweis_speichert_beide_metas(): void {
        $id = $this->import($this->fixture('widget-einsatz-extern.json'));
        $meta = $this->metas($id);
        $this->assertSame('https://example.org/news/beispielbericht', $meta['url']);
        $this->assertSame('Bericht bei Beispielradio', $meta['label']); // getrimmt, ohne HTML

        $m = ffami_mission::from_post($id);
        $this->assertSame('https://example.org/news/beispielbericht', $m->external_url);
        $this->assertSame('Bericht bei Beispielradio', $m->external_label);
    }

    public function test_import_ohne_felder_legt_keine_metas_an(): void {
        $id = $this->import($this->fixture('widget-einsatz.json'));
        $meta = $this->metas($id);
        $this->assertFalse($meta['has_url']);
        $this->assertFalse($meta['has_label']);
    }

    public function test_neuer_verweis_gilt_als_aenderung(): void {
        $fired = [];
        add_action('ffami_mission_saved', function ($id, $m, $changed) use (&$fired) { $fired[] = $changed; }, 10, 3);
        $id = $this->import($this->fixture('widget-einsatz.json'));

        $extern = $this->fixture('widget-einsatz.json', [
            'externalInfoUrl'   => 'https://example.org/news/beispielbericht',
            'externalInfoLabel' => 'Beispielradio',
        ]);
        $this->assertSame($id, $this->import($extern));
        $this->assertSame('https://example.org/news/beispielbericht', $this->metas($id)['url']);

        $extern['externalInfoUrl'] = 'https://example.org/news/korrektur';
        $this->import($extern);
        $this->assertSame('https://example.org/news/korrektur', $this->metas($id)['url']);
        $this->assertSame([true, true, true], $fired);
    }

    public function test_entfallener_oder_ungueltiger_verweis_loescht_beide_metas(): void {
        $base = $this->fixture('widget-einsatz.json');
        $id = $this->import($base + ['externalInfoUrl' => 'https://example.org/a', 'externalInfoLabel' => 'Beispiel']);
        $this->assertTrue($this->metas($id)['has_url']);

        $this->import($base); // Feld fehlt
        $meta = $this->metas($id);
        $this->assertFalse($meta['has_url']);
        $this->assertFalse($meta['has_label']);

        foreach (['', '   ', 'javascript:alert(1)', 'ftp://example.org/datei', 'example.org/ohne-schema'] as $i => $bad) {
            $this->import($base + ['externalInfoUrl' => 'https://example.org/b' . $i, 'externalInfoLabel' => 'Beispiel']);
            $this->assertTrue($this->metas($id)['has_url'], $bad);
            $this->import($base + ['externalInfoUrl' => $bad, 'externalInfoLabel' => 'Beispiel']);
            $meta = $this->metas($id);
            $this->assertFalse($meta['has_url'], $bad);
            $this->assertFalse($meta['has_label'], $bad);
        }
    }

    public function test_leeres_label_bei_gueltiger_url(): void {
        $m = new ffami_mission();
        $m->import_mission_data($this->fixture('widget-einsatz.json', ['externalInfoUrl' => ' http://example.org/x ', 'externalInfoLabel' => '   ']));
        $this->assertSame('http://example.org/x', $m->external_url);
        $this->assertSame('', $m->external_label);

        $m->post_id = wp_insert_post(['post_type' => 'mission']);
        update_post_meta($m->post_id, 'ffami_mission_external_label', 'alt');
        $m->store_external_info();
        $this->assertSame('http://example.org/x', get_post_meta($m->post_id, 'ffami_mission_external_url', true));
        $this->assertFalse(array_key_exists('ffami_mission_external_label', $GLOBALS['wp_stub']['meta'][$m->post_id]));
    }
}
