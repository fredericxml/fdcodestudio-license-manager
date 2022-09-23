<?php

class FLM_Core {
  /**
   * Constructor
   */
  public function __construct() {
    add_action( 'slm_license_key_expired', [ $this, 'license_key_expired_handler' ] );
    add_action( 'slm_add_edit_interface_before_update_record', [ $this, 'update_record_handler' ] );
    add_action( 'slm_before_registered_domain_delete', [ $this, 'remove_client_registered_domain' ] );
    add_filter( 'slm_generate_license_key', [ $this, 'alter_license_key' ] );
  }

  /**
   * Handle license key expiration that is triggered by cron job.
   * This method will call update_client_license_data() to update
   * the data on client's database.
   *
   * @param  string $license_id
   * @return void
   */
  public function license_key_expired_handler( $license_id ) {
    global $wpdb;
    $table_license = SLM_TBL_LICENSE_KEYS;

    $license_data = $wpdb->get_row(
      $wpdb->prepare( "SELECT * FROM $table_license WHERE id = %s", $license_id ),
      ARRAY_A
    );

    self::update_client_license_data( $license_data );
  }

  /**
   * Handle license key record update that is triggered when
   * any existing record was updated.
   * This method will call update_client_license_data() to update
   * the data on client's database.
   *
   * @param  array $data
   * @return void
   */
  public function update_record_handler( $data ) {
    global $wpdb;
    $table_domain = SLM_TBL_LIC_DOMAIN;
    $license_id   = $data['row_id'];
    $license_key  = $data['key'];
    $license_data = $data['fields'];

    // Ensure license key integrity on lic_reg_domain table since license key changes is not updated by default.
    $wpdb->update( $table_domain, [ 'lic_key' => $license_key ], [ 'lic_key_id' => $license_id ] );

    self::update_client_license_data( $license_data );
  }

  /**
   * Make an API request to all registered domain to update the data
   * on their database. This process is needed because we want to ensure
   * the data on license server matches the data on client's database.
   *
   * @param  array $license_data
   * @return void
   */
  private static function update_client_license_data( $license_data ) {
    global $wpdb;
    $table_domain = SLM_TBL_LIC_DOMAIN;

    // Retrieve registered domains.
    $domains = $wpdb->get_results(
      $wpdb->prepare( "SELECT registered_domain FROM $table_domain WHERE lic_key = %s", $license_data['license_key'] )
    );

    // Get only the domain values.
    $registered_domains = [];
    foreach ( $domains as $domain ) {
      $registered_domains[] = $domain->registered_domain;
    }

    $do_query = true;
    foreach ( $registered_domains as $domain ) {
      $api_params = wp_parse_args( $license_data, [
        'registered_domains' => $registered_domains,
        'secret_key'         => FLM_LICENSE_SECRET_KEY
      ]);
      
      // Send query to the license server.
      $query = esc_url_raw( add_query_arg( $api_params, $domain . '/?rest_route=/flm/v1/update-license' ) );
      $response = wp_remote_post( $query, [ 'timeout' => 20, 'sslverify' => false ] );

      if ( is_wp_error( $response ) ) {
        // $do_query = false;
        $message  = $response->get_error_message();
        echo "<b>Error</b> &nbsp; | &nbsp; $domain &nbsp; | &nbsp; $message <br>";
      }
      else {
        $response_body = json_decode( wp_remote_retrieve_body( $response ) );
        $status = wp_remote_retrieve_response_message( $response );

        echo "<b>$status</b> &nbsp; | &nbsp; $domain &nbsp; | &nbsp; $response_body->message <br>";
      }
    }
    echo '<br>';

    add_filter( 'slm_do_query_update_license_data', ( $do_query ? '__return_true' : '__return_false' ) );
  }
  
  /**
   * This method is called when any registered domain was deleted.
   * It will make an API request to the deleted domain to update the
   * data on its database. This method is needed because we want to
   * ensure that the registered domains on license server matches the
   * situation on client-side.
   *
   * @param  string $domain_id
   * @return void
   */
  public function remove_client_registered_domain( $domain_id ) {
    global $wpdb;
    $table_domain = SLM_TBL_LIC_DOMAIN;

    $license = $wpdb->get_row(
      $wpdb->prepare( "SELECT * FROM $table_domain WHERE id = %s", $domain_id )
    );

    $api_params = array(
      'license_key'    => $license->lic_key,
      'current_domain' => $license->registered_domain,
      'secret_key'     => FLM_LICENSE_SECRET_KEY
    );
    
    $query = esc_url_raw( add_query_arg( $api_params, $license->registered_domain . '/?rest_route=/flm/v1/remove-domain' ) );
    $response = wp_remote_post( $query, [ 'timeout' => 20, 'sslverify' => false ] );

    if ( is_wp_error( $response ) ) {
      $result = array(
        'status'  => 'error',
        'message' => $response->get_error_message()
      );
    }
    else {
      $response_body = json_decode( wp_remote_retrieve_body( $response ) );

      // The real success goes here!
      if ( $response_body->status === 'success' || $response['response']['code'] === 200 ) {
        $result = array(
          'status'  => 'success',
          'message' => $response_body->message
        );
        add_filter( 'slm_do_query_delete_registered_domain', '__return_true' );
      }
      else {
        $result = array(
          'status'   => 'error',
          'message'  => $response_body->message,
          'response' => $response['response']
        );
      }
    }
    
    add_filter( 'slm_registered_domain_delete_response', function () use ( $license, $result ) {
      $result['domain'] = $license->registered_domain;
      return $result;
    });
  }

  /**
   * Alter the original license key that was generated with uniqid().
   * The new license key will implement the following rules:
   * - 24-character in length (20 characters + 4 dash signs)
   * - All characters are in upper case
   * - No confusing characters
   * - Dash sign between every 4 characters
   *
   * @param  string $old Original license key
   * @return string
   */
  public function alter_license_key( $old ) {
    $length = 20;
    $old    = strtoupper( $old );

    // Remove confusing characters.
    $confusing_characters = ['0', 'O', '1', 'I', '2', 'Z', '5', 'S', '6', 'G', '8', 'B'];
    $old     = str_replace( $confusing_characters, '', $old );
    $charset = str_replace( $confusing_characters, '', '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ' );

    // Generate characters until it's 20-character long.
    $characters_needed = $length - strlen( $old );
    $old .= substr(
      str_shuffle( $charset ),
      rand( 0, strlen( $charset ) - $characters_needed ),
      $characters_needed
    );

    $new = '';
    for ( $i = 0; $i < $length; $i++ ) {
      if ( $i % 4 === 0  &&  $i > 0 ) {
        $new .= '-';
      }
      $new .= $old[$i];
    }

    return $new;
  }
}

new FLM_Core();