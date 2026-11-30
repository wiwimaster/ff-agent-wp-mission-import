<?php


/**
 * Importiert und hängt Einsatzbilder an den Mission-Post (Thumbnail + Galerie).
 *
 * Gleicht außerdem ab: Bilder, die das Plugin früher geladen hat (Meta `_external_image_url`)
 * und die es in FF Agent nicht mehr gibt, verschwinden als Beitragsbild und aus der Galerie.
 * Der Anhang wird endgültig gelöscht, wenn ihn kein anderer Beitrag nutzt, weder als
 * Beitragsbild noch im Inhalt (siehe is_used_elsewhere). Vom Einsatz selbst wird er in jedem
 * Fall gelöst. Von Hand gesetzte Bilder ohne `_external_image_url` bleiben unberührt.
 */
class ffami_image_import {

    private const EXTERNAL_META = '_external_image_url';

    private ffami_mission $mission;

    private $current_upload_time;

    /** @var int[] Plugin-Anhänge, die der Einsatz vor dem Speichern genutzt hat. */
    private array $previous_ids;

    /**
     * @param ffami_mission $mission      Gespeicherter Einsatz (post_id gesetzt).
     * @param int[]         $previous_ids Ergebnis von previous_images() vor dem Speichern.
     */
    public function __construct(ffami_mission $mission, array $previous_ids = []) {
        $this->mission = $mission;
        $this->previous_ids = array_map('intval', $previous_ids);

        if ($this->mission->has_images) {
            $this->process_mission_images();
        }
        $this->remove_stale_images();
    }


    /**
     * Plugin-Anhänge, die ein Einsatz gerade nutzt: Beitragsbild, Galerie im Inhalt und
     * Anhänge, die das Plugin unter diesem Einsatz geladen hat. Muss vor dem Speichern
     * gelesen werden, weil das Speichern den Inhalt samt Galerie neu schreibt.
     *
     * @return int[]
     */
    public static function previous_images(int $post_id): array {
        if ($post_id <= 0) { return []; }
        $ids = self::gallery_ids((string) get_post_field('post_content', $post_id));
        $thumb = (int) get_post_thumbnail_id($post_id);
        if ($thumb) { $ids[] = $thumb; }
        $children = get_posts([
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'post_parent'    => $post_id,
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_query'     => [['key' => self::EXTERNAL_META, 'compare' => 'EXISTS']],
        ]);
        foreach ($children as $child) { $ids[] = (int) $child; }
        $out = [];
        foreach (array_unique($ids) as $id) {
            if ((string) get_post_meta($id, self::EXTERNAL_META, true) !== '') { $out[] = (int) $id; }
        }
        return $out;
    }

    /** IDs aller [gallery ids="…"]-Shortcodes eines Inhalts. */
    public static function gallery_ids(string $content): array {
        $ids = [];
        if (preg_match_all('/\[gallery[^\]]*\bids\s*=\s*["\']?([\d,\s]+)/i', $content, $m)) {
            foreach ($m[1] as $list) {
                foreach (explode(',', $list) as $id) {
                    $id = (int) trim($id);
                    if ($id > 0) { $ids[] = $id; }
                }
            }
        }
        return array_values(array_unique($ids));
    }

    /** Externe Adresse so, wie sie in `_external_image_url` gespeichert wird. */
    private static function external_key(string $url): string {
        return $url === '' ? '' : esc_url_raw($url . '?a=.jpg');
    }



    /** Bilder verarbeiten und anhängen. */
    private function process_mission_images() {

        if (!function_exists('media_sideload_image')) {
            require_once(ABSPATH . 'wp-admin/includes/image.php');
            require_once(ABSPATH . 'wp-admin/includes/file.php');
            require_once(ABSPATH . 'wp-admin/includes/media.php');
        }

        //collect the images
        $image_urls = $this->mission->image_urls;

        // Process the first image as the thumbnail
        $thumbnail_urls = array_shift($image_urls);
        $thumbnail_id = $this->import_image_from_url($thumbnail_urls, $this->mission->post_id);


        if (!is_wp_error($thumbnail_id)) {
            set_post_thumbnail($this->mission->post_id, $thumbnail_id);
        } else {
            error_log('Error attaching thumbnail: ' . $thumbnail_id->get_error_message());
        }

        // Process remaining images as gallery attachments
        if (!empty($image_urls)) {
            $gallery_ids = [];
            foreach ($image_urls as $image_url) {
                $attachment_id = $this->import_image_from_url($image_url, $this->mission->post_id);
                if (!is_wp_error($attachment_id)) {
                    $gallery_ids[] = $attachment_id;
                }
            }

            if (!empty($gallery_ids)) {
                // Append a gallery shortcode at the end of the post content
                $gallery_shortcode = '[gallery ids="' . implode(',', $gallery_ids) . '"]';
                wp_update_post([
                    'ID'           => $this->mission->post_id,
                    'post_content' => $this->mission->content . "\n\n" . $gallery_shortcode,
                ]);
            }
        }
    }


    /**
     * Plugin-Anhänge, deren Adresse FF Agent nicht mehr liefert: als Beitragsbild lösen und,
     * wenn sie sonst niemand nutzt, endgültig löschen. Die Galerie ist zu diesem Zeitpunkt
     * schon aus den aktuellen Bildern neu gebaut (Speichern schreibt den Inhalt neu).
     * Entscheidend ist die Adresse, nicht der Erfolg des Downloads: Ein Bild, das es in
     * FF Agent noch gibt, aber gerade nicht geladen werden konnte, bleibt stehen.
     */
    private function remove_stale_images(): void {
        if (!$this->previous_ids) { return; }
        $post_id = (int) $this->mission->post_id;
        $current = [];
        foreach ((array) $this->mission->image_urls as $image) {
            $key = self::external_key((string) ($image['url'] ?? ''));
            if ($key !== '') { $current[$key] = true; }
        }
        foreach ($this->previous_ids as $attachment_id) {
            $key = (string) get_post_meta($attachment_id, self::EXTERNAL_META, true);
            if ($key === '' || isset($current[$key])) { continue; }
            if ((int) get_post_thumbnail_id($post_id) === $attachment_id) {
                delete_post_thumbnail($post_id);
            }
            if ($this->is_used_elsewhere($attachment_id, $post_id)) {
                continue;
            }
            wp_delete_attachment($attachment_id, true);
            if (class_exists('ffami_debug_logger')) {
                ffami_debug_logger::log('Bild entfernt (nicht mehr in FF Agent)', ['post_id' => $post_id, 'attachment_id' => $attachment_id]);
            }
        }
    }

    /** Beitragstypen, deren Inhalt oder Beitragsbild einen Anhang nutzen kann. */
    private const IGNORED_TYPES = ['revision', 'attachment', 'nav_menu_item'];

    /**
     * Nutzt ein anderer Beitrag den Anhang? Gezählt wird jeder Beitragstyp außer Revision,
     * Anhang und Menüeintrag, in jedem Status (auch Entwurf, privat, Papierkorb):
     * als Beitragsbild oder im Inhalt (Klasse wp-image-ID, "id" in einem Bild-, Galerie- oder
     * Cover-Block, "ids" eines Galerie-Blocks, [gallery ids=…] oder die Datei-Adresse).
     */
    private function is_used_elsewhere(int $attachment_id, int $post_id): bool {
        $types = array_values(array_diff(get_post_types([], 'names'), self::IGNORED_TYPES));
        $stati = array_values(array_unique(array_merge(array_keys(get_post_stati()), ['trash', 'draft', 'pending', 'private', 'future', 'publish'])));
        $thumbs = get_posts([
            'post_type'      => $types ?: 'any',
            'post_status'    => $stati, // 'any' schließt den Papierkorb aus
            'posts_per_page' => 2,
            'fields'         => 'ids',
            'meta_query'     => [['key' => '_thumbnail_id', 'value' => $attachment_id, 'compare' => '=']],
        ]);
        foreach ($thumbs as $id) {
            if ((int) $id !== $post_id) { return true; }
        }
        return $this->is_used_in_content($attachment_id, $post_id);
    }

    /**
     * Eine Abfrage mit LIKE als Vorauswahl, danach genaue Prüfung je Treffer
     * (LIKE "wp-image-12" träfe auch "wp-image-123").
     */
    private function is_used_in_content(int $attachment_id, int $post_id): bool {
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb)) { return true; } // ohne Datenbankzugriff lieber behalten

        $exact = [
            '/\bwp-image-' . $attachment_id . '\b/',
            '/<!--\s*wp:(?:image|gallery|cover)\s+\{[^}]*"id"\s*:\s*' . $attachment_id . '\b/',
            '/<!--\s*wp:gallery\s+\{[^}]*"ids"\s*:\s*\[[^\]]*\b' . $attachment_id . '\b/',
        ];
        $likes = [
            '%' . $wpdb->esc_like('wp-image-' . $attachment_id) . '%',
            '%' . $wpdb->esc_like('"id":' . $attachment_id) . '%',
            '%' . $wpdb->esc_like('"ids":[') . '%' . $attachment_id . '%',
            '%' . $wpdb->esc_like('[gallery') . '%' . $attachment_id . '%',
        ];
        $file = (string) get_post_meta($attachment_id, '_wp_attached_file', true);
        if ($file !== '' && preg_match('/^(.+?)(?:-scaled)?\.([a-z0-9]+)$/i', basename($file), $m)) {
            // Original, -scaled und Größen wie -300x200 haben denselben Anfang
            $likes[] = '%/' . $wpdb->esc_like($m[1]) . '%';
            $exact[] = '/\/' . preg_quote($m[1], '/') . '(?:-scaled)?(?:-\d+x\d+)?\.' . preg_quote($m[2], '/') . '\b/i';
        }

        $ignored = implode(',', array_fill(0, count(self::IGNORED_TYPES), '%s'));
        $where = implode(' OR ', array_fill(0, count($likes), 'post_content LIKE %s'));
        $sql = $wpdb->prepare(
            "SELECT ID, post_content FROM {$wpdb->posts} WHERE ID != %d AND post_type NOT IN ($ignored) AND ($where)",
            array_merge([$post_id], self::IGNORED_TYPES, $likes)
        );
        foreach ((array) $wpdb->get_results($sql) as $row) {
            $content = (string) ($row->post_content ?? '');
            if (in_array($attachment_id, self::gallery_ids($content), true)) { return true; }
            foreach ($exact as $re) {
                if (preg_match($re, $content)) { return true; }
            }
        }
        return false;
    }



    /** Einzelnes Bild sideloaden oder vorhandenes Attachment wiederverwenden. */
    private function import_image_from_url($thumbnail_urls, $post_id) {
        $thumbnail_url = $thumbnail_urls['url'] ?? '';

        if (empty($thumbnail_url) || empty($post_id)) {
            return new WP_Error('missing_parameter', 'URL oder Post-ID fehlt.');
        }

        // Wordpress braucht ein .jpg am Ende der URL, um das Bild zu erkennen
        $thumbnail_url = $thumbnail_url . "?a=.jpg";

        // 1) Gibt es schon ein Attachment mit genau dieser externen URL?
        $existing = get_posts(array(
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_query'     => array(
                array(
                    'key'     => '_external_image_url',
                    'value'   => $thumbnail_url,
                    'compare' => '=',
                ),
            ),
        ));

        // Wenn ja, direkt die ID zurückliefern
        if (! empty($existing)) {
            return (int) $existing[0];

        } else {
            // 2) Datum verarbeiten (nutze Mission-Datetime oder jetzt)
            $timestamp   = $this->mission->datetime ? strtotime($this->mission->datetime) : current_time('timestamp');
            $use_folders = (bool) get_option('uploads_use_yearmonth_folders', 1);
            if ($use_folders && $timestamp) {
                $this->current_upload_time = $timestamp; // aktiviert filter_upload_dir_by_date
                add_filter('upload_dir', array($this, 'filter_upload_dir_by_date'));
            }

            // 4) Bild sideloaden
            if (! function_exists('media_sideload_image')) {
                require_once ABSPATH . 'wp-admin/includes/image.php';
                require_once ABSPATH . 'wp-admin/includes/file.php';
                require_once ABSPATH . 'wp-admin/includes/media.php';
            }
            $attach_id = media_sideload_image($thumbnail_url, $post_id, null, 'id');

            // Filter wieder entfernen
            if (isset($this->current_upload_time)) {
                remove_filter('upload_dir', array($this, 'filter_upload_dir_by_date'));
                unset($this->current_upload_time);
            }

            if (is_wp_error($attach_id)) {
                return $attach_id;
            }

            // 5) Externe URL als Meta sichern
            update_post_meta($attach_id, '_external_image_url', esc_url_raw($thumbnail_url));

            // 6) Post-Datum des Attachments setzen
            // Attachment-Datum anpassen
            if ($timestamp) {
                $post_date     = date('Y-m-d H:i:s', $timestamp);
                $post_date_gmt = get_gmt_from_date($post_date);
                wp_update_post(array(
                    'ID'            => $attach_id,
                    'post_date'     => $post_date,
                    'post_date_gmt' => $post_date_gmt,
                ));
            }

            return $attach_id;
        }
    }


    /** upload_dir Filter zur Erzwingung des Zeitstempel-Unterordners. */
    public function filter_upload_dir_by_date($dirs) {
        $t = $this->current_upload_time;
        $sub  = '/' . date('Y/m', $t);
        $dirs['subdir']  = $sub;
        $dirs['path']    = $dirs['basedir'] . $sub;
        $dirs['url']     = $dirs['baseurl'] . $sub;
        return $dirs;
    }
}
