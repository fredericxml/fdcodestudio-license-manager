<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

class FLM_Core {
  private $update_allowed = false;
  private $delete_allowed = false;
  private $delete_response = [];

  /**
   * Initialize the extension only after the compatible licensing engine is loaded.
   * An administrator notice explains a missing or incompatible dependency.
   *
   * @return void
   */
  public static function boot() {
    if ( ! defined( 'SLM_TBL_LICENSE_KEYS' ) || ! defined( 'SLM_TBL_LIC_DOMAIN' ) ||
         ! defined( 'SLM_FLM_HOOK_API_VERSION' ) || SLM_FLM_HOOK_API_VERSION !== 1 ) {
      add_action( 'admin_notices', function () {
        if ( current_user_can( 'manage_options' ) ) {
          self::notice( 'FCoS License Manager requires Software License Manager with FCoS hook API version 1.', false );
        }
      });
      return;
    }

    new self();
  }

  /**
   * Register the WordPress action and filter callbacks for license lifecycle events,
   * record updates, domain removal, and license key generation.
   */
  public function __construct() {
    add_action( 'slm_license_key_expired', [ $this, 'license_key_expired_handler' ] );
    add_action( 'slm_add_edit_interface_before_update_record', [ $this, 'update_record_handler' ] );
    add_filter( 'slm_do_query_update_license_data', [ $this, 'allow_update' ] );
    add_action( 'slm_add_edit_interface_after_update_record', [ $this, 'sync_updated_record' ] );
    add_action( 'slm_before_registered_domain_delete', [ $this, 'remove_client_registered_domain' ] );
    add_filter( 'slm_do_query_delete_registered_domain', [ $this, 'allow_delete' ] );
    add_filter( 'slm_registered_domain_delete_response', [ $this, 'domain_delete_response' ] );
    add_action( 'slm_after_registered_domain_delete', [ $this, 'sync_remaining_domains' ] );
    add_filter( 'slm_generate_license_key', [ $this, 'alter_license_key' ] );

    if ( ! self::configured() ) {
      add_action( 'admin_notices', function () {
        if ( current_user_can( 'manage_options' ) ) {
          self::notice( 'Configure FLM_LICENSE_SECRET_KEY and FLM_TRUSTED_CLIENTS in wp-config.php to enable client synchronization.', false );
        }
      });
    }
  }

  /**
   * Check whether the shared secret and trusted HTTPS client map are configured.
   *
   * @return bool
   */
  private static function configured() {
    return defined( 'FLM_LICENSE_SECRET_KEY' ) && is_string( FLM_LICENSE_SECRET_KEY ) &&
      strlen( FLM_LICENSE_SECRET_KEY ) >= 32 && defined( 'FLM_TRUSTED_CLIENTS' ) && is_array( FLM_TRUSTED_CLIENTS );
  }

  /**
   * Display an escaped operation message in the WordPress administration interface.
   *
   * @param string $message Message to display.
   * @param bool $success Whether the operation succeeded.
   * @return void
   */
  private static function notice( $message, $success ) {
    echo '<div class="notice ' . ( $success ? 'notice-success' : 'notice-error' ) . '"><p>' . esc_html( $message ) . '</p></div>';
  }

  /**
   * Report fixed, non-sensitive operation messages. Background failures are logged;
   * interactive operations use admin notices. Never expose credentials or response bodies.
   *
   * @param string $message Non-sensitive operation message.
   * @param bool $success Whether the operation succeeded.
   * @param bool $interactive Whether the operation is running in an interactive context.
   * @return void
   */
  private static function report( $message, $success, $interactive ) {
    if ( $interactive ) {
      self::notice( $message, $success );
    } elseif ( ! $success ) {
      error_log( 'FCoS License Manager: ' . $message );
    }
  }

  /**
   * Read a license record using its stable database identifier.
   *
   * @param int|string $license_id License record ID.
   * @return array|null
   */
  private static function get_license( $license_id ) {
    global $wpdb;
    $table = SLM_TBL_LICENSE_KEYS;
    $record = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $license_id ), ARRAY_A );
    return $wpdb->last_error ? null : $record;
  }

  /**
   * Read the distinct registered domains associated with a license ID.
   * Use the stable ID rather than the license key, which may change during an edit.
   *
   * @param int|string $license_id License record ID.
   * @return string[]|WP_Error
   */
  private static function get_domains( $license_id ) {
    global $wpdb;
    $table = SLM_TBL_LIC_DOMAIN;
    $domains = $wpdb->get_col( $wpdb->prepare( "SELECT registered_domain FROM $table WHERE lic_key_id = %d ORDER BY id", $license_id ) );
    if ( $wpdb->last_error || ! is_array( $domains ) ) {
      return new WP_Error( 'flm_database', 'Could not read registered domains.' );
    }
    foreach ( $domains as $domain ) {
      if ( ! is_string( $domain ) || trim( $domain ) === '' ) {
        return new WP_Error( 'flm_domain', 'Invalid registered domain.' );
      }
    }
    return array_values( array_unique( $domains ) );
  }

  /**
   * Validate the fields required by the client synchronization contract, including
   * license status, calendar date, and email address.
   *
   * @param mixed $data Candidate license record.
   * @return bool
   */
  private static function valid_license( $data ) {
    if ( ! is_array( $data ) ) {
      return false;
    }
    foreach ( [ 'license_key', 'lic_status', 'date_expiry', 'email' ] as $field ) {
      if ( ! isset( $data[$field] ) || ! is_string( $data[$field] ) ) {
        return false;
      }
    }
    $date = preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $data['date_expiry'] ) ? DateTime::createFromFormat( '!Y-m-d', $data['date_expiry'] ) : false;
    return $data['license_key'] !== '' && strlen( $data['license_key'] ) <= 255 &&
      in_array( $data['lic_status'], [ 'pending', 'active', 'blocked', 'expired' ], true ) &&
      $date && $date->format( 'Y-m-d' ) === $data['date_expiry'] &&
      ( $data['email'] === '' || is_email( $data['email'] ) );
  }

  /**
   * Resolve a registered domain to its explicitly configured HTTPS client site.
   * Reject arbitrary database destinations and URLs that do not match the client identity.
   *
   * @param string $domain Registered domain identifier.
   * @param string $route Client REST route suffix.
   * @return string|WP_Error
   */
  private static function client_url( $domain, $route ) {
    if ( ! self::configured() || ! isset( FLM_TRUSTED_CLIENTS[$domain] ) || ! is_string( FLM_TRUSTED_CLIENTS[$domain] ) ) {
      return new WP_Error( 'flm_untrusted', 'Client is not configured as a trusted HTTPS site.' );
    }
    $base = rtrim( FLM_TRUSTED_CLIENTS[$domain], '/' );
    $parts = wp_parse_url( $base );
    if ( ! is_array( $parts ) || ( $parts['scheme'] ?? '' ) !== 'https' || empty( $parts['host'] ) ||
         isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ||
         ( isset( $parts['port'] ) && $parts['port'] !== 443 ) ) {
      return new WP_Error( 'flm_invalid_url', 'Invalid trusted client URL.' );
    }
    // Match the historical Winter Glow domain identifier, including subdirectory installs.
    $identity = trim( str_replace( [ 'http://', 'https://', 'www.' ], '', $base ), '/' );
    if ( $identity !== $domain || ! wp_http_validate_url( $base ) ) {
      return new WP_Error( 'flm_invalid_url', 'Trusted client URL does not match the registered domain.' );
    }
    return add_query_arg( 'rest_route', '/flm/v1/' . $route, $base . '/' );
  }

  /**
   * Send the required client fields as JSON over verified HTTPS.
   * Disable redirects to avoid forwarding the shared secret to another destination,
   * and validate both the HTTP status and the application response.
   *
   * @param string $domain Registered domain identifier.
   * @param string $route Client REST route suffix.
   * @param array $payload Operation-specific request fields.
   * @return true|WP_Error
   */
  private static function request( $domain, $route, $payload ) {
    $url = self::client_url( $domain, $route );
    if ( is_wp_error( $url ) ) {
      return $url;
    }
    $payload['secret_key'] = FLM_LICENSE_SECRET_KEY;
    $body = wp_json_encode( $payload );
    if ( false === $body ) {
      return new WP_Error( 'flm_encoding', 'Could not encode client request.' );
    }
    $response = wp_safe_remote_post( $url, [
      'timeout' => 20,
      'sslverify' => true,
      'redirection' => 0,
      'limit_response_size' => 16384,
      'headers' => [ 'Content-Type' => 'application/json', 'Accept' => 'application/json' ],
      'body' => $body
    ] );
    if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
      return new WP_Error( 'flm_transport', 'Client request failed.' );
    }
    $data = json_decode( wp_remote_retrieve_body( $response ), true );
    if ( ! is_array( $data ) || ! isset( $data['message'] ) || ! is_string( $data['message'] ) ||
         ( isset( $data['status'] ) && $data['status'] !== 'success' ) || isset( $data['code'] ) ||
         ( $route === 'remove-domain' && ( $data['status'] ?? '' ) !== 'success' ) ) {
      return new WP_Error( 'flm_response', 'Client did not confirm the operation.' );
    }
    return true;
  }

  /**
   * Synchronize the committed license record and current domain list to every registered client.
   * This keeps client-side license data aligned with server state. Report partial failures
   * without claiming that all clients received the update.
   *
   * @param int|string $license_id License record ID.
   * @param bool $interactive Whether to display administration notices.
   * @return bool
   */
  private static function synchronize( $license_id, $interactive = false ) {
    $license = self::get_license( $license_id );
    $domains = self::get_domains( $license_id );
    if ( ! self::valid_license( $license ) || is_wp_error( $domains ) ) {
      self::report( 'Could not synchronize license data. Verify the server record.', false, $interactive );
      return false;
    }
    $payload = [
      'license_key' => $license['license_key'],
      'lic_status' => $license['lic_status'],
      'date_expiry' => $license['date_expiry'],
      'email' => $license['email'],
      'registered_domains' => $domains
    ];
    $failed = 0;
    foreach ( $domains as $domain ) {
      if ( is_wp_error( self::request( $domain, 'update-license', $payload ) ) ) {
        $failed++;
      }
    }
    if ( $failed ) {
      self::report( sprintf( 'Server record saved; synchronization failed for %d of %d clients. Check client configuration and save the license again.', $failed, count( $domains ) ), false, $interactive );
      return false;
    }
    if ( $domains ) {
      self::report( sprintf( 'License synchronized with %d clients.', count( $domains ) ), true, $interactive );
    }
    return true;
  }

  /**
   * Handle license expiration triggered by the licensing engine cron job.
   * Synchronize the committed expiration state with registered clients.
   *
   * @param int|string $license_id Expired license record ID.
   * @return void
   */
  public function license_key_expired_handler( $license_id ) {
    self::synchronize( $license_id );
  }

  /**
   * Validate a proposed license record update before the engine writes it.
   * Do not modify registration records or contact clients at this stage;
   * synchronization runs only after the engine confirms the database update.
   *
   * @param array $data Proposed record update and license ID.
   * @return void
   */
  public function update_record_handler( $data ) {
    $this->update_allowed = false;
    if ( ! is_array( $data ) || empty( $data['row_id'] ) || ! self::valid_license( $data['fields'] ?? null ) ||
         ! self::get_license( $data['row_id'] ) ) {
      self::notice( 'Invalid license record. Changes were not saved.', false );
      return;
    }
    $this->update_allowed = true;
  }

  /**
   * Combine the engine decision with the extension validation result.
   *
   * @param bool $allowed Existing filter decision.
   * @return bool
   */
  public function allow_update( $allowed ) {
    return $allowed && $this->update_allowed;
  }

  /**
   * Synchronize clients after the engine has successfully saved the license record.
   * The engine is responsible for maintaining the corresponding registration keys.
   *
   * @param array $data Completed record update and license ID.
   * @return void
   */
  public function sync_updated_record( $data ) {
    if ( ! empty( $data['row_id'] ) ) {
      self::synchronize( $data['row_id'], true );
    }
  }

  /**
   * Request removal of a registered domain from the client installation.
   * The engine may delete its own registration only after the client confirms removal.
   * Keep the response available for the subsequent engine filters.
   *
   * @param int|string $domain_id Registered domain record ID.
   * @return void
   */
  public function remove_client_registered_domain( $domain_id ) {
    global $wpdb;
    $this->delete_allowed = false;
    $this->delete_response = [ 'status' => 'error', 'message' => 'Client removal failed.' ];
    $table = SLM_TBL_LIC_DOMAIN;
    $registration = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $domain_id ) );
    if ( $wpdb->last_error || ! $registration || empty( $registration->lic_key ) || empty( $registration->registered_domain ) ) {
      return;
    }
    $result = self::request( $registration->registered_domain, 'remove-domain', [
      'license_key' => $registration->lic_key,
      'current_domain' => $registration->registered_domain
    ] );
    if ( is_wp_error( $result ) ) {
      $this->delete_response['domain'] = $registration->registered_domain;
      return;
    }
    $this->delete_allowed = true;
    $this->delete_response = [ 'status' => 'success', 'message' => 'Client confirmed removal.', 'domain' => $registration->registered_domain ];
  }

  /**
   * Combine the engine deletion decision with the client confirmation result.
   *
   * @param bool $allowed Existing filter decision.
   * @return bool
   */
  public function allow_delete( $allowed ) {
    return $allowed && $this->delete_allowed;
  }

  /**
   * Return the client removal result without masking an engine database failure.
   *
   * @param array $response Current engine deletion response.
   * @return array
   */
  public function domain_delete_response( $response ) {
    // Do not overwrite a database failure with remote success.
    if ( ( $response['status'] ?? '' ) !== 'success' ) {
      if ( ! $this->delete_allowed && $this->delete_response ) {
        $response['message'] = $this->delete_response['message'];
      }
      return $response;
    }
    return array_merge( $response, $this->delete_response );
  }

  /**
   * Refresh remaining clients after a registration is successfully deleted.
   *
   * @param int|string $license_id License record ID.
   * @return void
   */
  public function sync_remaining_domains( $license_id ) {
    self::synchronize( $license_id );
  }

  /**
   * Generate a cryptographically random, human-readable license key.
   * The format preserves the original rules:
   * - 24 characters in total (20 characters and four hyphens).
   * - Uppercase letters and digits, excluding ambiguous characters.
   * - Five groups of four characters separated by hyphens.
   *
   * @param string $old Original key supplied by the engine filter; replaced with a new random key.
   * @return string
   */
  public function alter_license_key( $old ) {
    $charset = '3479ACDEFHJKLMNPQRTUVWXY';
    $key = '';
    for ( $i = 0; $i < 20; $i++ ) {
      $key .= $charset[random_int( 0, strlen( $charset ) - 1 )];
    }
    return implode( '-', str_split( $key, 4 ) );
  }
}
