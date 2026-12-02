<?php

// Modified for Winter Glow by FD Code Studio; security and integration revision: 2026-12-01.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

//Defines
global $wpdb;
define( 'SLM_TBL_LICENSE_KEYS', $wpdb->prefix . 'lic_key_tbl' );
define( 'SLM_TBL_LIC_DOMAIN', $wpdb->prefix . 'lic_reg_domain_tbl' );
define( 'SLM_MANAGEMENT_PERMISSION', apply_filters( 'slm_management_permission_role', 'manage_options' ) );
define( 'SLM_MAIN_MENU_SLUG', 'slm-main' );
define( 'SLM_MENU_ICON', 'dashicons-lock' );

//Includes
require_once __DIR__ . '/includes/slm-debug-logger.php';
require_once __DIR__ . '/includes/slm-error-codes.php';
require_once __DIR__ . '/includes/slm-utility.php';
require_once __DIR__ . '/includes/slm-init-time-tasks.php';
require_once __DIR__ . '/includes/slm-api-utility.php';
require_once __DIR__ . '/includes/slm-api-listener.php';
require_once __DIR__ . '/includes/slm-third-party-integration.php';
//Include admin side only files
if ( is_admin() ) {
	include_once __DIR__ . '/menu/slm-admin-init.php';
}

//Action hooks
add_action( 'init', 'slm_init_handler' );
add_action( 'plugins_loaded', 'slm_plugins_loaded_handler' );

//Initialize debug logger
global $slm_debug_logger;
$slm_debug_logger = new SLM_Debug_Logger();

//Do init time tasks
function slm_init_handler() {
	$init_task    = new SLM_Init_Time_Tasks();
	$api_listener = new SLM_API_Listener();
}

//Do plugins loaded time tasks
function slm_plugins_loaded_handler() {
	//Runs when plugins_loaded action gets fired
	if ( is_admin() ) {
		//Check if db update needed
		if ( get_option( 'wp_lic_mgr_db_version' ) != WP_LICENSE_MANAGER_DB_VERSION ) {
			require_once dirname( __FILE__ ) . '/slm_installer.php';
		}
	}

}

// Handle registered domain removal from the administration interface.
add_action( 'wp_ajax_slm_delete_domain', 'slm_del_reg_dom' );
function slm_del_reg_dom() {
	$out = array( 'status' => 'fail' );

	if ( ! current_user_can( SLM_MANAGEMENT_PERMISSION ) ) {
		wp_send_json( $out );
	}

	global $wpdb;

	$lic_id    = isset( $_POST['lic_id'] ) && is_string( $_POST['lic_id'] ) ? filter_var( wp_unslash( $_POST['lic_id'] ), FILTER_VALIDATE_INT ) : false;
	$domain_id = isset( $_POST['domain_id'] ) && is_string( $_POST['domain_id'] ) ? filter_var( wp_unslash( $_POST['domain_id'] ), FILTER_VALIDATE_INT ) : false;

	if ( ! $lic_id || $lic_id < 1 || ! $domain_id || $domain_id < 1 ) {
		wp_send_json( $out );
	}

	$reg_table = SLM_TBL_LIC_DOMAIN;

	if ( ! check_ajax_referer( sprintf( 'slm_delete_domain_lic_%s_id_%s', $lic_id, $domain_id ), false, false ) ) {
		wp_send_json( $out );
	};

	// Confirm the registration belongs to this license before notifying the client.
	$registration = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM $reg_table WHERE id = %d AND lic_key_id = %d", $domain_id, $lic_id ) );
	if ( ! $registration || $wpdb->last_error ) {
		wp_send_json( $out );
	}

	do_action( 'slm_before_registered_domain_delete', $domain_id );
	$allowed = apply_filters( 'slm_do_query_delete_registered_domain', true );
	if ( $allowed ) {
		$deleted = $wpdb->delete( $reg_table, array( 'id' => $domain_id, 'lic_key_id' => $lic_id ), array( '%d', '%d' ) );
		if ( 1 === $deleted ) {
			$out['status'] = 'success';
			do_action( 'slm_after_registered_domain_delete', $lic_id );
		}
	}

	// Response filters may add context but cannot turn a failed write into success.
	$status = $out['status'];
	$out = apply_filters( 'slm_registered_domain_delete_response', $out );
	$out['status'] = $status;

	wp_send_json( $out );
}
