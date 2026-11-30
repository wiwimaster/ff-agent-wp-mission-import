<?php

require_once __DIR__ . '/MpfeuerTestCase.php';

/** Bilder, die es in FF Agent nicht mehr gibt, verschwinden auch auf der Website. */
class ImageTest extends MpfeuerTestCase {

    private const URL = '/hpWidget/TEST/mission/00000000-0000-4000-8000-0000000002aa';
    private const URL_B = '/hpWidget/TEST/mission/00000000-0000-4000-8000-0000000002bb';

    private function img(string $name): array {
        return ['url' => 'https://example.invalid/bilder/' . $name];
    }

    private function key(string $name): string {
        return 'https://example.invalid/bilder/' . $name . '?a=.jpg';
    }

    private function import(array $images, string $url = self::URL, string $detail = '<p>Bericht</p>'): int {
        $data = [
            'title' => 'THL Ölspur', 'type' => 'THL', 'detail' => $detail,
            'alarmDate' => self::EXPORT_TS * 1000, 'duration' => '45 min', 'location' => 'Musterort',
            'personCount' => 5, 'vehicles' => [['title' => 'HLF']], 'images' => $images,
        ];
        $GLOBALS['wp_stub']['remote'][FFAMI_DATA_ROOT . $url] = ['code' => 200, 'body' => json_encode($data)];
        new ffami_single_mission_import('id' . substr($url, -2), $url);
        $ids = get_posts(['post_type' => 'mission', 'posts_per_page' => -1, 'meta_query' => [['key' => 'ffami_mission_url', 'value' => $url]], 'fields' => 'ids']);
        return (int) $ids[0];
    }

    private function attachment(string $name): int {
        $ids = get_posts(['post_type' => 'attachment', 'posts_per_page' => 1, 'fields' => 'ids', 'meta_query' => [['key' => '_external_image_url', 'value' => $this->key($name)]]]);
        return (int) ($ids[0] ?? 0);
    }

    public function test_bilder_werden_als_beitragsbild_und_galerie_angelegt(): void {
        $id = $this->import([$this->img('a'), $this->img('b'), $this->img('c')]);
        $a = $this->attachment('a'); $b = $this->attachment('b'); $c = $this->attachment('c');
        $this->assertSame($a, get_post_thumbnail_id($id));
        $this->assertSame([$b, $c], ffami_image_import::gallery_ids(get_post($id)->post_content));
    }

    public function test_entferntes_beitragsbild_wird_geloest_und_anhang_geloescht(): void {
        $id = $this->import([$this->img('a'), $this->img('b'), $this->img('c')]);
        $a = $this->attachment('a'); $b = $this->attachment('b'); $c = $this->attachment('c');

        $this->import([$this->img('b'), $this->img('c')]);
        $this->assertSame($b, get_post_thumbnail_id($id));                   // neues erstes Bild
        $this->assertSame([$c], ffami_image_import::gallery_ids(get_post($id)->post_content));
        $this->assertNull(get_post($a));
        $this->assertSame([$a], $GLOBALS['wp_stub']['deleted']);
        $this->assertNotNull(get_post($b));
    }

    public function test_alle_bilder_entfernt(): void {
        $id = $this->import([$this->img('a'), $this->img('b')]);
        $a = $this->attachment('a'); $b = $this->attachment('b');

        $this->import([]);
        $this->assertSame(0, get_post_thumbnail_id($id));
        $this->assertSame('<p>Bericht</p>', get_post($id)->post_content);    // keine Galerie mehr
        $this->assertNull(get_post($a));
        $this->assertNull(get_post($b));
    }

    public function test_von_hand_gesetztes_bild_bleibt(): void {
        $id = $this->import([$this->img('a')]);
        $a = $this->attachment('a');
        $own = wp_insert_post(['post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => $id]);
        set_post_thumbnail($id, $own);

        $this->import([]);
        $this->assertSame($own, get_post_thumbnail_id($id));
        $this->assertNotNull(get_post($own));
        $this->assertNull(get_post($a));
    }

    public function test_anhang_bleibt_wenn_ein_anderer_einsatz_ihn_nutzt(): void {
        $id = $this->import([$this->img('a'), $this->img('x')]);
        $other = $this->import([$this->img('b'), $this->img('x')], self::URL_B); // gleiches Bild x in der Galerie
        $x = $this->attachment('x');
        $this->assertSame([$x], ffami_image_import::gallery_ids(get_post($other)->post_content));

        $this->import([$this->img('a')]);
        $this->assertNotNull(get_post($x));
        $this->assertStringNotContainsString('[gallery', get_post($id)->post_content);
        $this->assertSame([$x], ffami_image_import::gallery_ids(get_post($other)->post_content));
    }

    public function test_anhang_bleibt_wenn_ein_anderer_beitrag_ihn_als_beitragsbild_nutzt(): void {
        $id = $this->import([$this->img('a')]);
        $a = $this->attachment('a');
        $post = wp_insert_post(['post_type' => 'post']);
        set_post_thumbnail($post, $a);

        $this->import([]);
        $this->assertSame(0, get_post_thumbnail_id($id));
        $this->assertNotNull(get_post($a));
    }

    public function test_fehlgeschlagener_download_eines_neuen_bildes_stoert_den_abgleich_nicht(): void {
        $id = $this->import([$this->img('a'), $this->img('b')]);
        $a = $this->attachment('a');

        // b fällt weg, das neue Bild c scheitert beim Download, a bleibt Beitragsbild
        $GLOBALS['wp_stub']['sideload_fail'][] = $this->key('c');
        $this->import([$this->img('a'), $this->img('c')]);
        $this->assertSame($a, get_post_thumbnail_id($id));
        $this->assertNotNull(get_post($a));
        $this->assertSame(0, $this->attachment('b'));
    }

    public function test_unveraenderter_einsatz_beruehrt_keine_bilder(): void {
        $id = $this->import([$this->img('a')]);
        $a = $this->attachment('a');
        $this->import([$this->img('a')]);
        $this->assertSame($a, get_post_thumbnail_id($id));
        $this->assertSame([], $GLOBALS['wp_stub']['deleted']);
    }

    /** Bild a am Einsatz, fremder Beitrag mit $content, dann a in FF Agent entfernt. */
    private function remove_with_foreign_content(string $content, string $type = 'post', string $status = 'publish'): array {
        $id = $this->import([$this->img('a'), $this->img('b')]);
        $a = $this->attachment('a');
        $foreign = wp_insert_post(['post_type' => $type, 'post_status' => $status, 'post_content' => str_replace('{ID}', (string) $a, $content)]);
        $this->import([$this->img('b')]);
        return [$id, $a, $foreign];
    }

    public function test_anhang_bleibt_bei_klasse_wp_image_im_inhalt_und_wird_vom_einsatz_geloest(): void {
        [$id, $a] = $this->remove_with_foreign_content('<p><img class="alignnone size-large wp-image-{ID}" src="x.jpg"></p>');
        $this->assertNotNull(get_post($a));
        $this->assertSame($this->attachment('b'), get_post_thumbnail_id($id)); // vom Einsatz gelöst
        $this->assertNotContains($a, ffami_image_import::gallery_ids(get_post($id)->post_content));
    }

    public function test_anhang_bleibt_bei_bildblock_in_entwurf_einer_seite(): void {
        [, $a] = $this->remove_with_foreign_content('<!-- wp:image {"id":{ID},"sizeSlug":"large"} --><figure></figure><!-- /wp:image -->', 'page', 'draft');
        $this->assertNotNull(get_post($a));
    }

    public function test_anhang_bleibt_bei_galerie_block_mit_ids(): void {
        [, $a] = $this->remove_with_foreign_content('<!-- wp:gallery {"ids":[7,{ID}],"linkTo":"none"} --><!-- /wp:gallery -->');
        $this->assertNotNull(get_post($a));
    }

    public function test_anhang_bleibt_bei_gallery_shortcode_in_beitrag_im_papierkorb(): void {
        [, $a] = $this->remove_with_foreign_content('[gallery ids="5,{ID}"]', 'post', 'trash');
        $this->assertNotNull(get_post($a));
    }

    public function test_anhang_bleibt_bei_datei_adresse_einer_bildgroesse(): void {
        [, $a] = $this->remove_with_foreign_content('<img src="https://example.invalid/wp-content/uploads/2026/09/ffagent-a-300x200.jpg">');
        $this->assertNotNull(get_post($a));
    }

    public function test_anhang_bleibt_als_beitragsbild_eines_beitrags_im_papierkorb(): void {
        $id = $this->import([$this->img('a')]);
        $a = $this->attachment('a');
        $trashed = wp_insert_post(['post_type' => 'post', 'post_status' => 'trash']);
        set_post_thumbnail($trashed, $a);
        $this->import([]);
        $this->assertSame(0, get_post_thumbnail_id($id));
        $this->assertNotNull(get_post($a));
    }

    public function test_aehnliche_ids_und_dateinamen_schuetzen_nicht(): void {
        [, $a] = $this->remove_with_foreign_content('<img class="wp-image-{ID}9" src="/2026/09/ffagent-ab.jpg"> <!-- wp:image {"id":{ID}0} --> [gallery ids="{ID}1"]');
        $this->assertNull(get_post($a));
    }
}
