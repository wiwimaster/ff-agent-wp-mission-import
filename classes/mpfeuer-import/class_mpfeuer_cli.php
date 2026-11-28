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
     *
     * ## EXAMPLES
     *
     *     wp ffami mpfeuer reklassifizieren
     *     wp ffami mpfeuer reklassifizieren --schreiben --sicherung=/tmp/mpf-units-vorher.json
     *
     * @when after_wp_load
     */
    public function reklassifizieren($args, $assoc_args): void {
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
              'florian_vorher' => 0, 'florian_nachher' => 0, 'unbekannt_nachher' => 0, 'etiketten' => []];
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
                $changes[] = ['queue_id' => $qid, 'mission_id' => $mission, 'record' => $record,
                              'units' => $new_units, 'unknown' => $new_unknown, 'old_units' => $old_units, 'old_unknown' => $old_unknown];
            }
        }
        arsort($s['etiketten']);
        $s['zu_schreiben'] = count($changes);
        if (!$write) { return $s; }

        $backup = [];
        foreach ($changes as $c) {
            $backup[] = ['mission_id' => $c['mission_id'], 'queue_id' => $c['queue_id'],
                         'ffami_mpf_units' => $c['old_units'], 'ffami_mpf_unknown' => $c['old_unknown']];
        }
        $json = wp_json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (!is_string($json) || @file_put_contents($backup_file, $json) === false) {
            throw new RuntimeException('Sicherung konnte nicht geschrieben werden: ' . $backup_file);
        }
        foreach ($changes as $c) {
            update_post_meta($c['mission_id'], 'ffami_mpf_units', $c['units']);
            update_post_meta($c['mission_id'], 'ffami_mpf_unknown', $c['unknown']);
            ffami_mpfeuer_queue::update_record($c['queue_id'], $c['record']);
        }
        return $s;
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
