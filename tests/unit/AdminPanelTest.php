<?php

use PHPUnit\Framework\TestCase;

/** Bestätigungswort für die Wartungsaktionen (alle Einsätze löschen). */
class AdminPanelTest extends TestCase {

    public function test_leer_ist_nicht_bestaetigt(): void {
        $this->assertFalse(ffami_admin_panel::bestaetigt(''));
        $this->assertFalse(ffami_admin_panel::bestaetigt('   '));
        $this->assertFalse(ffami_admin_panel::bestaetigt(null));
        $this->assertFalse(ffami_admin_panel::bestaetigt(['LÖSCHEN']));
    }

    public function test_falsches_wort_ist_nicht_bestaetigt(): void {
        $this->assertFalse(ffami_admin_panel::bestaetigt('ja'));
        $this->assertFalse(ffami_admin_panel::bestaetigt('LOSCHEN'));
        $this->assertFalse(ffami_admin_panel::bestaetigt('LÖSCHEN!'));
        $this->assertFalse(ffami_admin_panel::bestaetigt('LÖ SCHEN'));
    }

    public function test_klein_geschrieben_ist_bestaetigt(): void {
        $this->assertTrue(ffami_admin_panel::bestaetigt('löschen'));
        $this->assertTrue(ffami_admin_panel::bestaetigt('Löschen'));
    }

    public function test_leerzeichen_aussen_werden_ignoriert(): void {
        $this->assertTrue(ffami_admin_panel::bestaetigt(' LÖSCHEN '));
    }

    public function test_umschreibung_oe_ist_bestaetigt(): void {
        $this->assertTrue(ffami_admin_panel::bestaetigt('LOESCHEN'));
        $this->assertTrue(ffami_admin_panel::bestaetigt('loeschen'));
    }

    public function test_zerlegter_umlaut_ist_bestaetigt(): void {
        // „ö“ als „o“ + kombinierendes Trema (z. B. aus macOS-Eingaben)
        $this->assertTrue(ffami_admin_panel::bestaetigt("LO\u{0308}SCHEN"));
    }
}
