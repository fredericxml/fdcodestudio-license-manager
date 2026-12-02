<?php

// Modified for Winter Glow by FD Code Studio; security and integration revision: 2026-12-01.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function wp_lic_mgr_admin_fnc_menu() {
	if ( ! current_user_can( SLM_MANAGEMENT_PERMISSION ) ) {
		wp_die( esc_html__( 'Permission denied.', 'slm' ) );
	}

	echo '<div class="wrap">';
	echo '<h2>License Manager Admin Functions</h2>';
	echo '<div id="poststuff"><div id="post-body">';

	$slm_options = get_option( 'slm_plugin_options' );

	$post_url = '';

	if ( isset( $_POST['send_deactivation_request'] ) ) {
		check_admin_referer( 'slm_send_deact_req' );
		$post_url = isset( $_POST['lic_mgr_deactivation_req_url'] ) && is_string( $_POST['lic_mgr_deactivation_req_url'] ) ? trim( wp_unslash( $_POST['lic_mgr_deactivation_req_url'] ) ) : '';
		$secret = $slm_options['lic_verification_secret'] ?? '';
		$trusted_urls = defined( 'SLM_TRUSTED_DEACTIVATION_URLS' ) && is_array( SLM_TRUSTED_DEACTIVATION_URLS ) ? SLM_TRUSTED_DEACTIVATION_URLS : array();
		$parts = wp_parse_url( $post_url );
		// The original tool uses a legacy GET request. Only approved HTTPS URLs
		// may receive the verification secret, and redirects must never forward it.
		if ( ! in_array( $post_url, $trusted_urls, true ) || ! is_array( $parts ) ||
			( $parts['scheme'] ?? '' ) !== 'https' || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ||
			! wp_http_validate_url( $post_url ) || ! is_string( $secret ) || $secret === '' ) {
			wp_die( esc_html__( 'Configure an approved HTTPS deactivation URL and verification secret first.', 'slm' ) );
		}
		$response = wp_safe_remote_get( add_query_arg( 'secret_key', $secret, $post_url ), array( 'timeout' => 20, 'sslverify' => true, 'redirection' => 0, 'limit_response_size' => 16384 ) );
		if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
			echo '<div class="notice notice-error"><p>Deactivation request failed.</p></div>';
		} else {
			$license_data = json_decode( wp_remote_retrieve_body( $response ) );
			if ( json_last_error() !== JSON_ERROR_NONE || ! is_object( $license_data ) ) {
				echo '<div class="notice notice-error"><p>Invalid deactivation response.</p></div>';
			} else {
				echo '<div class="notice notice-info"><p>Deactivation response received.</p></div>';
				echo '<pre>' . esc_html( wp_json_encode( $license_data, JSON_PRETTY_PRINT ) ) . '</pre>';
			}
		}
	}
	?>
	<br />
	<div class="postbox">
		<h3 class="hndle"><label for="title">Send Deactivation Message for a License</label></h3>
		<div class="inside">
			<br /><strong>Enter the URL where the license deactivation message will be sent to</strong>
			<br /><br />
			<form method="post" action="">
				<?php wp_nonce_field( 'slm_send_deact_req' ); ?>
				<input name="lic_mgr_deactivation_req_url" type="text" size="100" value="<?php echo esc_attr( $post_url ); ?>"/>
				<div class="submit">
					<input type="submit" name="send_deactivation_request" value="Send Request" class="button" />
				</div>
			</form>
		</div></div>
	<?php
	echo '</div></div>';
	echo '</div>';
}
