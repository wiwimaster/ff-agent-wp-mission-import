<?php

/**
 * WP-CLI-Befehle des MP-Feuer-Moduls (nur registriert, wenn WP_CLI läuft).
 */
class ffami_mpfeuer_cli {

    /**
     * Ordnet die fremden Einheiten aller zugeordneten Warteschlangen-Einträge neu ein.
     *
     * Ohne --schreiben wird nichts geändert, nur gezählt. Ausgegeben werden nur Zählungen und
     * Etiketten ohne Ort, keine Adressen und keine Personendaten.
     *
     * ## OPTIONS
     *
     * [--schreiben]
     * : Metas ffami_mpf_units und ffami_mpf_unknown sowie das Warteschlangen-JSON neu schreiben.
     *
     * [--sicherung=<datei>]
     * : JSON-Datei für die alten Werte je Einsatz. Pflicht bei --schreiben; darf noch nicht existieren.
     * Die Sicherung enthält interne Daten (alter Warteschlangen-Inhalt mit Adressen): nach Prüfung löschen,
     * nie ins Repo. Sie wird mit Rechten 600 angelegt.
     *
     * [--zuruecksetzen=<datei>]
     * : Metas und Warteschlangen-Inhalt aus einer Sicherung zurückschreiben.
     *
     * ## EXAMPLES
     *
     *     wp ffami mpfeuer reklassifizieren
     *     wp ffami mpfeuer reklassifizieren --schreiben --sicherung=/tmp/mpf-units-vorher.json
     *     wp ffami mpfeuer reklassifizieren --zuruecksetzen=/tmp/mpf-units-vorher.json
     *
     * @when after_wp_load
     */
    public function reklassifizieren($args, $assoc_args): void {
        $restore = (string) ($assoc_args['zuruecksetzen'] ?? '');
        if ($restore !== '') {
            try {
                $n = self::restore($restore);
            } catch (RuntimeException $e) {
                WP_CLI::error($e->getMessage());
                return;
            }
            WP_CLI::success('Zurückgesetzt: ' . $n . ' Einträge aus ' . $restore);
            return;
        }
        $write = !empty($assoc_args['schreiben']);
        $backup = (string) ($assoc_args['sicherung'] ?? '');
        if ($write && $backup === '') { WP_CLI::error('--schreiben braucht --sicherung=<datei>.'); }
        try {
            $s = self::run($write, $backup);
        } catch (RuntimeException $e) {
            WP_CLI::error($e->getMessage());
            return;
        }
        WP_CLI::log($write ? 'Modus: schreiben' : 'Modus: Probe (nichts geschrieben)');
        WP_CLI::log('Zugeordnete Einträge: ' . $s['eintraege']);
        WP_CLI::log('Einsätze mit geänderten Etiketten: ' . $s['geaendert']);
        WP_CLI::log('Einträge neu zu schreiben (Metas oder Warteschlange): ' . $s['zu_schreiben']);
        WP_CLI::log('Übersprungen, andere Zuordnung: ' . $s['uebersprungen']);
        WP_CLI::log('„Weitere Einheit“ vorher/nachher: ' . $s['weitere_vorher'] . ' / ' . $s['weitere_nachher']);
        WP_CLI::log('Etiketten mit „Florian“ vorher/nachher: ' . $s['florian_vorher'] . ' / ' . $s['florian_nachher']);
        WP_CLI::log('Unbekannte Einheiten (Prüfliste) nachher: ' . $s['unbekannt_nachher']);
        WP_CLI::log('Häufigkeit der neuen Etiketten (Orte als …):');
        foreach ($s['etiketten'] as $label => $n) { WP_CLI::log(sprintf('%6d  %s', $n, $label)); }
        if ($write) { WP_CLI::success('Geschrieben, alte Werte in ' . $backup); }
    }

    /**
     * Neu einordnen und zählen; mit $write zuerst die Sicherung, dann Metas und Warteschlange schreiben.
     *
     * @throws RuntimeException wenn die Sicherung fehlt, schon existiert oder nicht geschrieben werden kann
     */
    public static function run(bool $write, string $backup_file = ''): array {
        if ($write && ($backup_file === '' || file_exists($backup_file))) {
            throw new RuntimeException('Sicherungsdatei fehlt oder existiert schon: ' . $backup_file);
        }
        $orgs = ffami_mpfeuer_settings::orgs();
        $types = ffami_mpfeuer_settings::types();
        $s = ['eintraege' => 0, 'geaendert' => 0, 'zu_schreiben' => 0, 'weitere_vorher' => 0, 'weitere_nachher' => 0,
              'florian_vorher' => 0, 'florian_nachher' => 0, 'unbekannt_nachher' => 0, 'uebersprungen' => 0, 'etiketten' => []];
        $changes = [];
        $ids = array_map('intval', get_posts([
            'post_type'      => ffami_mpfeuer_queue::POST_TYPE,
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'meta_query'     => [['key' => 'ffami_matched_post', 'compare' => 'EXISTS']],
        ]));
        foreach ($ids as $qid) {
            $mission = (int) get_post_meta($qid, 'ffami_matched_post', true);
            $record = $mission > 0 ? ffami_mpfeuer_queue::get_record($qid) : null;
            if (!$record) { continue; }
            $s['eintraege']++;
            // Nur der Eintrag, auf den der Einsatz selbst zeigt, darf dessen Metas schreiben
            if ((int) get_post_meta($mission, 'ffami_mpf_queue_id', true) !== $qid) {
                $s['uebersprungen']++;
                continue;
            }
            $old_content = (string) get_post($qid)->post_content;
            $old_units = get_post_meta($mission, 'ffami_mpf_units', true);
            $old_unknown = get_post_meta($mission, 'ffami_mpf_unknown', true);
            $old_json = ffami_mpfeuer_queue::encode($record);

            $record->reclassify($orgs, $types);
            $new_units = $record->unit_labels();
            $new_unknown = [
                'vehicles' => is_array($old_unknown) ? (array) ($old_unknown['vehicles'] ?? []) : $record->unknown_entries()['vehicles'],
                'units'    => $record->unknown_entries()['units'],
            ];

            $s['weitere_vorher'] += self::count_matching((array) $old_units, '/^Weitere Einheit$/u');
            $s['weitere_nachher'] += self::count_matching($new_units, '/^Weitere Einheit$/u');
            $s['florian_vorher'] += self::count_matching((array) $old_units, '/Florian/u');
            $s['florian_nachher'] += self::count_matching($new_units, '/Florian/u');
            $s['unbekannt_nachher'] += count($new_unknown['units']);
            foreach ($new_units as $l) {
                [$n, $label] = self::split_count($l);
                $label = self::without_place($label);
                $s['etiketten'][$label] = ($s['etiketten'][$label] ?? 0) + $n;
            }

            $meta_changed = $new_units !== array_values((array) $old_units) || $new_unknown != $old_unknown;
            if ($meta_changed) { $s['geaendert']++; }
            if ($meta_changed || ffami_mpfeuer_queue::encode($record) !== $old_json) {
                $changes[] = ['queue_id' => $qid, 'mission_id' => $mission, 'record' => $record, 'old_content' => $old_content,
                              'units' => $new_units, 'unknown' => $new_unknown, 'old_units' => $old_units, 'old_unknown' => $old_unknown];
            }
        }
        arsort($s['etiketten']);
        $s['zu_schreiben'] = count($changes);
        if (!$write) { return $s; }

        $backup = [];
        foreach ($changes as $c) {
            $backup[] = ['mission_id' => $c['mission_id'], 'queue_id' => $c['queue_id'],
                         'ffami_mpf_units' => $c['old_units'], 'ffami_mpf_unknown' => $c['old_unknown'],
                         'post_content' => $c['old_content']];
        }
        self::write_backup($backup_file, $backup);
        $done = 0;
        foreach ($changes as $c) {
            $where = ' (Einsatz ' . $c['mission_id'] . ', Eintrag ' . $c['queue_id'] . '; vorher ' . $done . ' von ' . count($changes) . ' geschrieben)';
            self::set_meta($c['mission_id'], 'ffami_mpf_units', $c['units'], $where);
            self::set_meta($c['mission_id'], 'ffami_mpf_unknown', $c['unknown'], $where);
            if (!ffami_mpfeuer_queue::update_record($c['queue_id'], $c['record'])) {
                throw new RuntimeException('Warteschlange nicht geschrieben' . $where);
            }
            $done++;
        }
        return $s;
    }

    /** Alte Werte aus einer Sicherung zurückschreiben; liefert die Zahl der Einträge. */
    public static function restore(string $file): int {
        $data = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($data)) { throw new RuntimeException('Sicherung nicht lesbar: ' . $file); }
        $done = 0;
        foreach ($data as $e) {
            $mission = (int) ($e['mission_id'] ?? 0);
            $qid = (int) ($e['queue_id'] ?? 0);
            $post = $qid > 0 ? get_post($qid) : null;
            if ($mission <= 0 || !$post || $post->post_type !== ffami_mpfeuer_queue::POST_TYPE || !isset($e['post_content'])) {
                throw new RuntimeException('Ungültiger Eintrag in der Sicherung nach ' . $done . ' zurückgesetzten');
            }
            $where = ' (Einsatz ' . $mission . ', Eintrag ' . $qid . '; vorher ' . $done . ' zurückgesetzt)';
            foreach (['ffami_mpf_units', 'ffami_mpf_unknown'] as $key) {
                $old = $e[$key] ?? '';
                if ($old === '' || $old === null) { delete_post_meta($mission, $key); }
                else { self::set_meta($mission, $key, $old, $where); }
            }
            $id = wp_update_post(['ID' => $qid, 'post_content' => wp_slash((string) $e['post_content'])], true);
            if (is_wp_error($id) || (int) $id !== $qid) { throw new RuntimeException('Warteschlange nicht zurückgesetzt' . $where); }
            $done++;
        }
        return $done;
    }

    /** Meta nur schreiben, wenn sie sich ändert; false von update_post_meta ist dann ein echter Fehler. */
    private static function set_meta(int $post_id, string $key, $value, string $where): void {
        if (get_post_meta($post_id, $key, true) === $value) { return; }
        if (update_post_meta($post_id, $key, $value) === false) {
            throw new RuntimeException('Meta ' . $key . ' nicht geschrieben' . $where);
        }
    }

    /** Sicherung mit Rechten 600 anlegen, bevor Inhalt hineinkommt. */
    private static function write_backup(string $file, array $backup): void {
        $json = wp_json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $fh = is_string($json) ? @fopen($file, 'x') : false;
        if (!$fh) { throw new RuntimeException('Sicherung konnte nicht angelegt werden: ' . $file); }
        @chmod($file, 0600);
        $ok = fwrite($fh, $json) === strlen($json);
        fclose($fh);
        if (!$ok) { throw new RuntimeException('Sicherung konnte nicht geschrieben werden: ' . $file); }
    }

    /** "3× Etikett" → [3, "Etikett"]. */
    private static function split_count(string $label): array {
        return preg_match('/^(\d+)× (.+)$/u', $label, $m) ? [(int) $m[1], $m[2]] : [1, $label];
    }

    private static function count_matching(array $labels, string $re): int {
        $n = 0;
        foreach ($labels as $l) {
            [$k, $label] = self::split_count((string) $l);
            if (preg_match($re, $label)) { $n += $k; }
        }
        return $n;
    }

    /** Ort aus Feuerwehr-Etiketten entfernen ("Fahrzeug (Feuerwehr X)" → "Fahrzeug (Feuerwehr …)"). */
    private static function without_place(string $label): string {
        $label = (string) preg_replace('/^Kreisbrandinspektion .+$/u', 'Kreisbrandinspektion …', $label);
        return (string) preg_replace('/Feuerwehr [^)]+/u', 'Feuerwehr …', $label);
    }
}
