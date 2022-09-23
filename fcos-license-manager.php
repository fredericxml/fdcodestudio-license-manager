<?php
/*
 Plugin Name:   FCoS License Manager
 Plugin URI:    https://github.com/fdcodestudio/fdcodestudio-license-manager
 Description:   The tool to answer the need of FD Code Studio theme licensing. This plugin extends the functionality of "Software License Manager" plugin by utilizing WordPress hooks.
 Version:       1.0.0
 Author:        FD Code Studio
 Author URI:    https://fdcodestudio.my.id
*/

define( 'FLM_PLUGIN_PATH', plugin_dir_path( __FILE__ ) );
define( 'FLM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'FLM_LICENSE_SECRET_KEY', '77217A25432A462D4A404E635266556A' );

require_once FLM_PLUGIN_PATH . 'class-flm-core.php';