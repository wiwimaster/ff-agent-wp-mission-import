<?php

/**
 * Bereinigter MP-Feuer-Datensatz.
 *
 * Wendet beim Einlesen die Datenregeln an (Whitelist): Alarmgeber, Leitstellen-Nr,
 * Fahrzeug-/Ausrückzeiten, Tagebuch, Einsatzleiter, Personennamen, Rollen und
 * Freitexte werden verworfen und landen nirgends. Übrig bleiben nur die Felder,
 * die gespeichert werden dürfen (Adresse und Besatzung davon nur intern).
 */
class ffami_mpfeuer_record {

    /** Zeitzone der Exportzeiten (Ortszeit ohne Zonenangabe, verifiziert 2026-10-31). */
    public const EXPORT_TIMEZONE = 'Europe/Berlin';

    /** Standard-Zuordnung Funkrufname-Präfix → Organisation (bayerische Funkrufnamen). */
    public const DEFAULT_ORGS = [
        'Florian'   => 'FW',
        'Rotkreuz'  => 'BRK',
        'Akkon'     => 'JUH',
        'Johannes'  => 'MHD',
        'Sama'      => 'ASB',
        'Heros'     => 'THW',
        'Christoph'   => 'RTH',
        'Polizei'     => 'Polizei',
        'Pelikan'     => 'DLRG',
        'Wasserwacht' => 'WW',
        'Edelweiß'    => 'Bergwacht',
        'Edelweis'    => 'Bergwacht',
        'Kater'       => 'KAT',
    ];

    /** Standard-Zuordnung Kennzahl → Fahrzeugtyp (oder direkt eine Teamart). */
    public const DEFAULT_TYPES = [
        '10' => 'ELW',
        '40' => 'LF',
        '59' => 'Rettungshunde-Fahrzeug',
        '71' => 'RTW',
        '72' => 'KTW',
        '76' => 'NEF',
        '79' => 'Rettungsdienst',
        '91' => 'Boot',
        '98' => 'Boot',
        '99' => 'Boot',
    ];

    /** Teamarten in Anzeigereihenfolge (Schnittstelle ffami_mpf_units). */
    public const TEAMARTEN = [
        'Rettungsdienst', 'Rettungshubschrauber', 'Rettungshundestaffel', 'Wasserrettung', 'Bergwacht', 'Drohne',
        'THW', 'Polizei', 'Katastrophenschutz', 'Krisenintervention', 'Straßenmeisterei',
    ];

    /** Organisation (Kürzel oder Name, klein) → [Anzeigeform, Grundteamart, Teamart fest]. */
    private const ORG_INFO = [
        'brk'        => ['BRK', 'Rettungsdienst', false],
        'mhd'        => ['Malteser', 'Rettungsdienst', false],
        'malteser'   => ['Malteser', 'Rettungsdienst', false],
        'juh'        => ['Johanniter', 'Rettungsdienst', false],
        'johanniter' => ['Johanniter', 'Rettungsdienst', false],
        'asb'        => ['ASB', 'Rettungsdienst', false],
        'dlrg'       => ['DLRG', 'Wasserrettung', false],
        'ww'         => ['Wasserwacht', 'Wasserrettung', false],
        'wasserwacht' => ['Wasserwacht', 'Wasserrettung', false],
        'thw'        => ['THW', 'THW', true],
        'rth'        => ['', 'Rettungshubschrauber', true],
        'polizei'    => ['', 'Polizei', true],
        'bergwacht'  => ['', 'Bergwacht', true],
        'kat'        => ['', 'Katastrophenschutz', true],
        'kit'        => ['', 'Krisenintervention', true],
    ];

    /** Kürzel des alten Leitstellenformats (bis 2022) und feste Wörter am Anfang → Organisation. */
    private const LEGACY_CODES = [
        'fl' => 'FW', 'ff' => 'FW', 'wf' => 'WF', 'ww' => 'WW', 'pl' => 'DLRG', 'rk' => 'BRK', 'her' => 'THW',
        'thw' => 'THW', 'kat' => 'KAT', 'fügk' => 'KAT', 'ug' => 'KAT', 'öel' => 'KAT', 'kontingent' => 'KAT',
        'christoph' => 'RTH', 'edelweiß' => 'Bergwacht', 'edelweis' => 'Bergwacht', 'kit' => 'KIT',
        'straßenmeisterei' => 'Straßenmeisterei',
    ];

    /** Organisationswörter, die auch ohne Präfix irgendwo im Text erkannt werden. */
    private const ORG_TOKENS = ['BRK', 'JUH', 'MHD', 'ASB', 'THW', 'DLRG', 'RTH', 'Wasserwacht', 'Malteser', 'Johanniter'];

    /** Teamart-Wörter, die vor der Kennzahl gelten (Regex, klein). */
    private const STRONG_KEYWORDS = [
        'Rettungshundestaffel' => '/rettungshunde/u',
        'Drohne'               => '/drohne|(^|[^\p{L}])uav/u',
    ];

    /** Teamart-Wörter, die nur gelten, wenn sonst nichts passt (Regex, klein). */
    private const WEAK_KEYWORDS = [
        'Wasserrettung'        => '/taucher|wasserrettung|rouv|(^|[^\p{L}])boot/u',
        'Krisenintervention'   => '/krisenintervention|notfallseelsorge|(^|[^\p{L}])(kit|nfs)([^\p{L}]|$)/u',
        'Katastrophenschutz'   => '/katastroph|kontingent|fügk|(^|[^\p{L}])(öel|ug|kat)([^\p{L}]|$)/u',
        'Straßenmeisterei'     => '/straßenmeisterei/u',
        'Rettungsdienst'       => '/notarzt|rettungsdienst|(^|[^\p{L}])(nef|rtw|ktw|naw)([^\p{L}]|$)/u',
        'Rettungshubschrauber' => '/christoph|(^|[^\p{L}])(rth|ith)([^\p{L}]|$)/u',
        'Polizei'              => '/polizei/u',
        'Bergwacht'            => '/edelwei|bergwacht/u',
        'THW'                  => '/heros|(^|[^\p{L}])thw([^\p{L}]|$)/u',
    ];

    /** Fahrzeugtyp (klein) → Teamart. */
    private const TYPE_TEAMART = [
        'rtw' => 'Rettungsdienst', 'ktw' => 'Rettungsdienst', 'nef' => 'Rettungsdienst', 'naw' => 'Rettungsdienst',
        'itw' => 'Rettungsdienst', 'rettungshunde-fahrzeug' => 'Rettungshundestaffel', 'boot' => 'Wasserrettung',
    ];

    /** Leitstellen-Rollen und Fülltext: werden ganz verworfen (Regex, klein). */
    private const DISCARD = '/schichtführer|lagedienst|diensthabende|einsatzleiter|kommandant|(^|[^\p{L}])tetra([^\p{L}]|$)|^fehlt:|---|alarmschreiben|status 5|kein first responder|keine feuerwehr|disponieren/u';

    /** Teamart-Wörter nach dem Ort einer Feuerwehr → [Teamart, Organisation]; FW = "Feuerwehr <Ort>". */
    private const FIRE_TEAM_WORDS = [
        '/rettungshunde/u'                     => ['Rettungshundestaffel', 'FW'],
        '/wasserwacht/u'                       => ['Wasserrettung', 'Wasserwacht'],
        '/taucher/u'                           => ['Wasserrettung', 'FW'],
        '/rettungsdienst|notarzt/u'            => ['Rettungsdienst', 'FW'],
        '/polizei/u'                           => ['Polizei', ''],
        '/(^|[^\p{L}])thw([^\p{L}]|$)/u'     => ['THW', ''],
        '/bergwacht/u'                         => ['Bergwacht', ''],
    ];

    /** Wörter in Ortsnamen, nach denen der Name weitergeht. */
    private const PLACE_PREFIXES = ['bad', 'sankt', 'st.', 'markt'];

    /** Verbinder in Ortsnamen ("Weil am See"). */
    private const PLACE_CONNECTORS = ['am', 'an', 'im', 'in', 'ob', 'bei', 'a.', 'i.', 'a.d.', 'vor', 'unter', 'auf'];

    public string $id = '';

    public ?int $start_ts = null;

    public ?int $end_ts = null;

    public string $stichwort = '';

    public string $einsatzart = '';

    public string $kategorie = '';

    /** Intern: Straße, PLZ, Ort, Ortsteil, Objekt. Wird nie öffentlich ausgegeben. */
    public array $address = [];

    /** Liste [fms_id, name, crew, known] – crew nur intern. */
    public array $vehicles = [];

    /**
     * Liste [label, kind, org, teamart, base, ort, type, fire, known, source]. label ist die öffentliche
     * Darstellung, source die Rohbezeichnung (nur intern, für spätere Neuberechnung).
     */
    public array $units = [];

    public int $person_count = 0;

    /**
     * Liest einen MP-Feuer-Export (dekodiertes JSON) ein.
     *
     * @param array $data          Body des Exports (mit Schlüssel 'Einsatz')
     * @param array $vehicle_map   FMS_ID → eigener Anzeigename
     * @param array $orgs          Funkrufname-Präfix → Organisation
     * @param array $types         Kennzahl → Fahrzeugtyp
     * @throws InvalidArgumentException wenn Struktur oder _id fehlen
     */
    public static function from_export(array $data, array $vehicle_map = [], array $orgs = self::DEFAULT_ORGS, array $types = self::DEFAULT_TYPES): self {
        $e = $data['Einsatz'] ?? null;
        if (!is_array($e)) {
            throw new InvalidArgumentException('Einsatz fehlt');
        }
        $id = self::text($e['_id'] ?? '');
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id)) {
            throw new InvalidArgumentException('_id fehlt oder ungültig');
        }
        $a = is_array($e['Allgemein'] ?? null) ? $e['Allgemein'] : [];

        $r = new self();
        $r->id = strtolower($id);
        $r->start_ts = self::parse_time($a['Zeit_Von'] ?? null);
        $r->end_ts = self::parse_time($a['Zeit_Bis'] ?? null);
        $r->stichwort = self::text($a['Alarmstichwort'] ?? '');
        $r->einsatzart = self::text($a['Einsatz_Art'] ?? '');
        $r->kategorie = self::text($a['Kategorie'] ?? '');

        $o = is_array($a['Einsatzort'] ?? null) ? $a['Einsatzort'] : [];
        $r->address = [
            'strasse'  => self::text($o['Strasse'] ?? ''),
            'plz'      => self::text($o['PLZ'] ?? ''),
            'ort'      => self::text($o['Ort'] ?? ''),
            'ortsteil' => self::text($o['Ortsteil'] ?? ''),
            'objekt'   => self::text($o['Objekt_Name'] ?? ''),
        ];

        foreach ((array)($e['Fahrzeuge'] ?? []) as $v) {
            if (!is_array($v)) { continue; }
            $fms = self::text($v['FMS_ID'] ?? '');
            $label = self::text($v['Bezeichnung'] ?? '');
            if ($fms === '' && $label === '') { continue; }
            $known = $fms !== '' && isset($vehicle_map[$fms]) && trim((string)$vehicle_map[$fms]) !== '';
            $r->vehicles[] = [
                'fms_id' => $fms,
                'name'   => $known ? trim((string)$vehicle_map[$fms]) : ($label !== '' ? $label : $fms),
                'crew'   => isset($v['Besatzung']) && is_numeric($v['Besatzung']) ? (int)$v['Besatzung'] : null,
                'known'  => $known,
            ];
        }

        foreach ((array)($e['Sonstige_EK'] ?? []) as $u) {
            if (!is_array($u)) { continue; }
            $label = self::text($u['Bezeichnung'] ?? '');
            if ($label === '') { continue; }
            $unit = self::classify_unit($label, $orgs, $types);
            if ($unit['kind'] !== 'verworfen') { $r->units[] = $unit; }
        }
        $r->units = self::dedupe($r->units);
        $r->units = $r->resolved_units();

        // Personal: nur die Anzahl, keine Namen, Rollen oder Zeiten
        $r->person_count = count(array_filter((array)($e['Personal'] ?? []), 'is_array'));

        return $r;
    }

    /**
     * Ordnet eine fremde Einheit ein (Funkrufname, Freitext oder altes Leitstellenformat bis 2022).
     *
     * kind: feuerwehr, fahrzeug, kbi (Kreisbrandinspektion), team (Teamart mit Organisation),
     * unbekannt (nur Prüfliste) oder verworfen (Leitstellen-Rolle, Fülltext, Namen). Bei team ohne
     * eigene Teamart (ELW, unbekannte Kennzahl) bleibt teamart leer; resolved_units() setzt sie (Regel 4).
     */
    public static function classify_unit(string $label, array $orgs = self::DEFAULT_ORGS, array $types = self::DEFAULT_TYPES): array {
        $raw = self::text($label);
        $lower = mb_strtolower($raw);
        if ($raw === '' || preg_match(self::DISCARD, $lower)) { return self::unit('verworfen', $raw); }

        // Alles ab "()" ist angehängter Fülltext; Gerätelisten in Klammern fallen weg
        $clean = (string) preg_replace('/\(\).*$/us', '', $raw);
        do { $clean = (string) preg_replace('/\([^()]*\)/u', ' ', $clean, -1, $n); } while ($n > 0);
        $clean = trim((string) preg_replace('/\s+/u', ' ', str_replace(['(', ')'], ' ', $clean)));
        $tokens = $clean === '' ? [] : explode(' ', $clean);

        // Altes Format: "<Bereich> <Kreis> <Kürzel> <Rest>", z. B. "1.2.4 XY FL Musterdorf 40/1"
        if ($tokens && preg_match('/^[0-9lI]\.[0-9.]*$/u', $tokens[0])) {
            array_shift($tokens);
            if (count($tokens) >= 2 && self::prefix_org($tokens[0], $orgs) === '') {
                if (preg_match('/^\p{Lu}{2,4}(FL|FF|WF|WW|PL|RK)$/u', $tokens[0], $m)) {
                    $tokens[0] = $m[1];
                } elseif (preg_match('/^\p{Lu}{1,4}(-\p{Lu}{1,3})?$/u', $tokens[0])) {
                    array_shift($tokens);
                }
            }
        }
        if (!$tokens) { return self::unit('verworfen', $raw); }

        $org_code = self::prefix_org($tokens[0], $orgs);
        if ($org_code === 'FW') { return self::fire_unit(array_slice($tokens, 1), $raw); }
        if ($org_code === 'WF') { return self::works_fire_unit(array_slice($tokens, 1), $raw); }
        $text = mb_strtolower($org_code !== '' ? implode(' ', array_slice($tokens, 1)) : $clean);
        if ($org_code === '') {
            foreach (self::ORG_TOKENS as $token) {
                if (preg_match('/(^|[^\p{L}])' . preg_quote($token, '/') . '([^\p{L}]|$)/iu', $clean)) { $org_code = $token; break; }
            }
        }
        [$org, $base, $fixed] = $org_code !== '' ? self::org_info($org_code) : ['', '', false];

        $teamart = '';
        $type = '';
        foreach (self::STRONG_KEYWORDS as $t => $re) { if (preg_match($re, $text)) { $teamart = $t; break; } }
        if ($teamart === '' && $fixed) { $teamart = $base; }
        if ($teamart === '' && preg_match('/(\d+)\s*\/\s*(\d+)(?:\s*\/\s*(\d+))?/u', $clean, $m)) {
            // Kennzahl: "71/1" → 71, "51/59/1" → 59 (Einheit/Typ/Nr)
            $code = isset($m[3]) && $m[3] !== '' ? $m[2] : $m[1];
            $type = isset($types[$code]) ? (string) $types[$code] : '';
            $teamart = self::teamart_for_type($type);
        }
        if ($teamart === '') {
            foreach (self::WEAK_KEYWORDS as $t => $re) { if (preg_match($re, $text)) { $teamart = $t; break; } }
        }
        if ($teamart === 'Drohne' && $org === '' && preg_match('/fachberater|landkreis/u', $text)) {
            $org = 'Fachberater des Landkreises';
        }

        if ($teamart !== '' || ($org !== '' && $base !== '')) {
            $u = self::unit('team', $raw);
            $u['org'] = $org;
            $u['teamart'] = $teamart;
            $u['base'] = $base;
            $u['type'] = $type;
            $u['label'] = self::team_label($teamart !== '' ? $teamart : $base, $org);
            return $u;
        }
        $org_word = $org !== '';
        foreach (array_merge(array_keys($orgs), array_keys(self::LEGACY_CODES), self::ORG_TOKENS) as $w) {
            if ($org_word) { break; }
            $org_word = (bool) preg_match('/(^|[^\p{L}])' . preg_quote(mb_strtolower((string) $w), '/') . '([^\p{L}]|$)/u', $lower);
        }
        return self::unknown($raw, $org_word);
    }

    /**
     * Unbekanntes nur behalten (Prüfliste), wenn eine kurze Kennzahl ("40/1", "46-1") oder ein Organisationswort
     * vorkommt. Ziffernfolgen ab vier Stellen oder mit führender 0 (Telefonnummern) führen immer zum Verwerfen.
     */
    private static function unknown(string $raw, bool $org_word): array {
        if (preg_match('/\d{4,}|(^|\D)0\d/u', $raw)) { return self::unit('verworfen', $raw); }
        $code = (bool) preg_match('/(^|[^\p{L}\d])\d{1,3}\s*[\/-]\s*\d{1,2}(?!\d)/u', $raw);
        return self::unit($org_word || $code ? 'unbekannt' : 'verworfen', $raw);
    }

    /**
     * Gleiche Feuerwehr-Einträge eines Datensatzes nur einmal zählen: Bezeichnungen, die sich nur in der
     * Geräteliste in Klammern oder einer Schreibweise ("Anhänger, Verkehrssicherungs-" = "A-VSA") unterscheiden.
     */
    private static function dedupe(array $units): array {
        $seen = [];
        $out = [];
        foreach ($units as $u) {
            $key = (string) ($u['key'] ?? '');
            if (!empty($u['fire']) && $key !== '') {
                if (isset($seen[$key])) { continue; }
                $seen[$key] = true;
            }
            $out[] = $u;
        }
        return $out;
    }

    /**
     * Ordnet eine gespeicherte Einheit neu ein: aus der Rohbezeichnung (source), bei alten
     * Feuerwehr-Einträgen aus dem Etikett, sonst aus Organisation und Typ (alte Einträge ohne source).
     */
    public static function reclassify_unit(array $u, array $orgs = self::DEFAULT_ORGS, array $types = self::DEFAULT_TYPES): array {
        $source = (string) ($u['source'] ?? '');
        if ($source !== '') { return self::classify_unit($source, $orgs, $types); }
        if (!empty($u['fire']) && !isset($u['kind'])) { return self::classify_unit((string) ($u['label'] ?? ''), $orgs, $types); }
        $org_code = (string) ($u['org'] ?? '');
        $type = (string) ($u['type'] ?? '');
        if (isset($u['kind']) && in_array($u['kind'], ['feuerwehr', 'fahrzeug', 'kbi'], true)) { return $u; }
        [$org, $base, $fixed] = $org_code !== '' ? self::org_info($org_code) : ['', '', false];
        $teamart = (string) ($u['teamart'] ?? '');
        if ($teamart === '') {
            $lower = mb_strtolower($type);
            foreach (self::STRONG_KEYWORDS as $t => $re) { if (preg_match($re, $lower)) { $teamart = $t; break; } }
        }
        if ($teamart === '') { $teamart = self::teamart_for_type($type); }
        if ($teamart === '' && $fixed) { $teamart = $base; }
        if ($teamart === '' && ($org === '' || $base === '')) { return self::unit('verworfen', ''); }
        $n = self::unit('team', '');
        $n['org'] = $org;
        $n['teamart'] = $teamart;
        $n['base'] = $base;
        $n['type'] = $type;
        $n['label'] = self::team_label($teamart !== '' ? $teamart : $base, $org);
        return $n;
    }

    /** Feuerwehr: "<Ort> [Land|Rettungshunde|Kennzahl|Zusatz]". */
    private static function fire_unit(array $t, string $raw): array {
        if (!$t) { return self::unknown($raw, true); }
        $ort = [array_shift($t)];
        while ($t) {
            if (in_array(mb_strtolower(end($ort)), self::PLACE_PREFIXES, true)) {
                $ort[] = array_shift($t);
            } elseif (count($t) >= 2 && in_array(mb_strtolower($t[0]), self::PLACE_CONNECTORS, true)) {
                $ort[] = array_shift($t);
                $ort[] = array_shift($t);
            } else {
                break;
            }
        }
        $ort = implode(' ', $ort);
        if ($t && mb_strtolower($t[0]) === 'land') { return self::place_unit('kbi', $ort, $raw, array_slice($t, 1)); }
        if (preg_match('/^(.+)-land$/iu', $ort, $m)) { return self::place_unit('kbi', $m[1], $raw, $t); }
        // Ohne erkennbaren Ortsnamen (Ziffern, Kürzel wie "XYZ") nur in die Prüfliste
        if (!preg_match('/\p{Ll}/u', $ort) && !preg_match('/^\p{Lu}{4,}$/u', $ort)) { return self::unknown($raw, true); }
        $rest = mb_strtolower(implode(' ', $t));
        foreach (self::FIRE_TEAM_WORDS as $re => [$teamart, $org]) {
            if (!preg_match($re, $rest)) { continue; }
            $u = self::unit('team', $raw);
            $u['org'] = $org === 'FW' ? 'Feuerwehr ' . $ort : $org;
            $u['teamart'] = $teamart;
            $u['label'] = self::team_label($teamart, $u['org']);
            return $u;
        }
        // Eine Zahl ohne Schrägstrich ("<Ort> 1") ist keine Kennzahl
        $t = array_values(array_filter($t, fn($w) => !preg_match('/^\d+$/u', $w)));
        return self::place_unit($t ? 'fahrzeug' : 'feuerwehr', $ort, $raw, $t);
    }

    /** Werkfeuerwehr im alten Format: der Rest ist der Ort, eine Kennzahl macht daraus ein Fahrzeug. */
    private static function works_fire_unit(array $t, string $raw): array {
        $words = array_values(array_filter($t, fn($w) => !preg_match('/\d/u', $w)));
        if (!$words) { return self::unknown($raw, true); }
        $codes = array_values(array_diff($t, $words));
        return self::place_unit($codes ? 'fahrzeug' : 'feuerwehr', implode(' ', $words), $raw, $codes);
    }

    /** $rest: Zusatz nach dem Ort (Kennzahl, Anhänger …), bildet mit Art und Ort den Schlüssel für dedupe(). */
    private static function place_unit(string $kind, string $ort, string $raw, array $rest = []): array {
        $u = self::unit($kind, $raw);
        $norm = mb_strtolower(trim(implode(' ', $rest), " ,-"));
        $norm = (string) preg_replace('/^anhänger,?\s*verkehrssicherungs-?$/u', 'a-vsa', $norm);
        $u['key'] = $kind . '|' . mb_strtolower($ort) . '|' . ($kind === 'feuerwehr' ? '' : $norm);
        $u['ort'] = $ort;
        $u['org'] = $kind === 'kbi' ? '' : 'Feuerwehr ' . $ort;
        $u['label'] = $kind === 'kbi' ? 'Kreisbrandinspektion ' . $ort : ($kind === 'fahrzeug' ? 'Fahrzeug (Feuerwehr ' . $ort . ')' : 'Feuerwehr ' . $ort);
        return $u;
    }

    private static function unit(string $kind, string $source): array {
        return [
            'label' => '', 'kind' => $kind, 'org' => '', 'teamart' => '', 'base' => '', 'ort' => '', 'type' => '',
            'fire' => in_array($kind, ['feuerwehr', 'fahrzeug', 'kbi'], true), 'known' => !in_array($kind, ['unbekannt', 'verworfen'], true),
            'source' => $source, 'key' => '',
        ];
    }

    private static function team_label(string $teamart, string $org): string {
        return $org !== '' && $org !== $teamart ? $teamart . ' (' . $org . ')' : $teamart;
    }

    /** Organisationskürzel zum ersten Wort (Einstellung orgs, dann feste Kürzel); leer, wenn keins passt. */
    private static function prefix_org(string $word, array $orgs): string {
        $word = mb_strtolower(explode('/', $word)[0]);
        foreach ($orgs as $prefix => $short) {
            if (mb_strtolower((string) $prefix) === $word) { return (string) $short; }
        }
        return self::LEGACY_CODES[$word] ?? '';
    }

    /** Kürzel oder Name → [Anzeigeform, Grundteamart, Teamart fest]; eine Teamart als Wert gilt fest. */
    private static function org_info(string $code): array {
        $key = mb_strtolower($code);
        if (isset(self::ORG_INFO[$key])) { return self::ORG_INFO[$key]; }
        foreach (self::TEAMARTEN as $t) { if (mb_strtolower($t) === $key) { return ['', $t, true]; } }
        return [$code, '', false];
    }

    private static function teamart_for_type(string $type): string {
        $key = mb_strtolower(trim($type));
        if ($key === '') { return ''; }
        foreach (self::TEAMARTEN as $t) { if (mb_strtolower($t) === $key) { return $t; } }
        if (isset(self::TYPE_TEAMART[$key])) { return self::TYPE_TEAMART[$key]; }
        return strpos($key, 'rettungshunde') !== false ? 'Rettungshundestaffel' : '';
    }

    /**
     * Einheiten mit fertigen Etiketten. Regel 4: Fahrzeuge ohne eigene Teamart zählen zur Teamart, mit der
     * dieselbe Organisation schon im Einsatz ist (die häufigste), sonst zur Grundteamart der Organisation.
     */
    public function resolved_units(): array {
        $seen = [];
        foreach ($this->units as $u) {
            if (($u['kind'] ?? '') === 'team' && ($u['teamart'] ?? '') !== '' && ($u['org'] ?? '') !== '') {
                $seen[$u['org']][$u['teamart']] = ($seen[$u['org']][$u['teamart']] ?? 0) + 1;
            }
        }
        $out = [];
        foreach ($this->units as $u) {
            if (($u['kind'] ?? '') === 'team' && ($u['teamart'] ?? '') === '') {
                $teamart = (string) $u['base'];
                $best = 0;
                foreach ($seen[$u['org']] ?? [] as $t => $n) { if ($n > $best) { $best = $n; $teamart = $t; } }
                $u['label'] = self::team_label($teamart, (string) $u['org']);
            }
            $out[] = $u;
        }
        return $out;
    }

    /** Alle Einheiten aus den gespeicherten Angaben neu einordnen (Befehl reklassifizieren). */
    public function reclassify(array $orgs = self::DEFAULT_ORGS, array $types = self::DEFAULT_TYPES): void {
        $units = [];
        foreach ($this->units as $u) {
            $n = self::reclassify_unit((array) $u, $orgs, $types);
            if ($n['kind'] !== 'verworfen') { $units[] = $n; }
        }
        $this->units = self::dedupe($units);
        $this->units = $this->resolved_units();
    }

    /** "JJJJ-MM-TTTHH:MM:SS" (Ortszeit Europe/Berlin) → Unix-Timestamp. */
    public static function parse_time($value): ?int {
        if (!is_string($value) || $value === '') { return null; }
        $tz = new DateTimeZone(self::EXPORT_TIMEZONE);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $value, $tz);
        if (!$dt) {
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $tz);
        }
        return $dt ? $dt->getTimestamp() : null;
    }

    /** Fahrzeugnamen mit der aktuellen Zuordnungstabelle neu setzen (nach Pflege im Backend). */
    public function remap_vehicles(array $vehicle_map): void {
        foreach ($this->vehicles as &$v) {
            $fms = (string) $v['fms_id'];
            if ($fms !== '' && isset($vehicle_map[$fms]) && trim((string) $vehicle_map[$fms]) !== '') {
                $v['name'] = trim((string) $vehicle_map[$fms]);
                $v['known'] = true;
            }
        }
        unset($v);
    }

    /** Öffentliche Fahrzeugnamen (eigene Bezeichnungen). */
    public function vehicle_names(): array {
        $names = array_values(array_unique(array_map(fn($v) => (string)$v['name'], $this->vehicles)));
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);
        return $names;
    }

    /**
     * Öffentliche Etiketten der weiteren Kräfte, gleiche zusammengefasst ("2× Fahrzeug (Feuerwehr X)").
     * Unbekanntes fehlt hier; es steht nur in der Prüfliste.
     */
    public function unit_labels(): array {
        $counts = [];
        foreach ($this->resolved_units() as $u) {
            if (empty($u['known']) || (string) $u['label'] === '') { continue; }
            $l = (string)$u['label'];
            $counts[$l] = ($counts[$l] ?? 0) + 1;
        }
        $out = [];
        foreach ($counts as $l => $n) { $out[] = $n > 1 ? $n . '× ' . $l : $l; }
        return $out;
    }

    /** Unbekannte Fahrzeuge und Einheiten für die Prüfliste im Backend. */
    public function unknown_entries(): array {
        $out = ['vehicles' => [], 'units' => []];
        foreach ($this->vehicles as $v) { if (!$v['known'] && $v['fms_id'] !== '') { $out['vehicles'][] = $v['fms_id']; } }
        foreach ($this->units as $u) { if (!$u['known'] && empty($u['fire'])) { $out['units'][] = (string)($u['source'] ?? $u['label']); } }
        return $out;
    }

    /** Dauer in Minuten aus Beginn/Ende (0 wenn unbekannt). */
    public function duration_minutes(): int {
        if ($this->start_ts === null || $this->end_ts === null || $this->end_ts <= $this->start_ts) { return 0; }
        return (int) round(($this->end_ts - $this->start_ts) / 60);
    }

    /** Für die Ablage in der Warteschlange. */
    public function to_array(): array {
        return [
            'id'           => $this->id,
            'start_ts'     => $this->start_ts,
            'end_ts'       => $this->end_ts,
            'stichwort'    => $this->stichwort,
            'einsatzart'   => $this->einsatzart,
            'kategorie'    => $this->kategorie,
            'address'      => $this->address,
            'vehicles'     => $this->vehicles,
            'units'        => $this->units,
            'person_count' => $this->person_count,
        ];
    }

    public static function from_array(array $a): self {
        $r = new self();
        $r->id = (string)($a['id'] ?? '');
        $r->start_ts = isset($a['start_ts']) ? (int)$a['start_ts'] : null;
        $r->end_ts = isset($a['end_ts']) ? (int)$a['end_ts'] : null;
        $r->stichwort = (string)($a['stichwort'] ?? '');
        $r->einsatzart = (string)($a['einsatzart'] ?? '');
        $r->kategorie = (string)($a['kategorie'] ?? '');
        $r->address = (array)($a['address'] ?? []);
        $r->vehicles = (array)($a['vehicles'] ?? []);
        $r->units = (array)($a['units'] ?? []);
        $r->person_count = (int)($a['person_count'] ?? 0);
        return $r;
    }

    /** Einsatzart ohne Leitstellen-Präfix ("#INF#Anforderung …" → "Anforderung …"). */
    public static function clean_einsatzart(string $value): string {
        return trim((string)preg_replace('/^#[^#]*#/', '', $value));
    }

    private static function text($value): string {
        if (!is_scalar($value)) { return ''; }
        return trim(preg_replace('/\s+/u', ' ', (string)$value) ?? '');
    }
}
