<?php
/*
 Plugin Name:   FCoS License Manager
 Plugin URI:    https://github.com/fredericxml/winterglow-license-manager
 Description:   Extends Software License Manager with license synchronization, registered domain management, and custom license key generation.
 Version:       1.1.0
 Author:        FD Code Studio
 Author URI:    https://fdcodestudio.my.id
*/

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

define( 'FLM_PLUGIN_PATH', plugin_dir_path( __FILE__ ) );
define( 'FLM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once FLM_PLUGIN_PATH . 'class-flm-core.php';

// Wait until the licensing engine and its extension contract are loaded.
add_action( 'plugins_loaded', [ 'FLM_Core', 'boot' ], 20 );
