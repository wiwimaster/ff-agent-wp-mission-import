<?php

/**
 * Bootstrap des MP-Feuer-Moduls (Endpunkt, Warteschlange, Zuordnung).
 */
class ffami_mpfeuer_module {

    public function __construct() {
        new ffami_mpfeuer_queue();
        new ffami_mpfeuer_endpoint();
        new ffami_mpfeuer_matcher();
        if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
            WP_CLI::add_command('ffami mpfeuer', 'ffami_mpfeuer_cli');
        }
    }
}
