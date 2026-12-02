<?php

// Modified for Winter Glow by FD Code Studio; security and integration revision: 2026-12-01.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Logs debug data to a debug file in a configured private directory. Example usage below:
 *
 * global $slm_debug_logger;
 * $slm_debug_logger->log_debug("Some debug message");
 *
 * OR
 *
 * SLM_Debug_Logger::log_debug_st("Some debug message");
 */

class SLM_Debug_Logger {

	protected static $instance;
	protected $log_folder_path;
	protected $default_log_file = 'log.txt';
	protected $overwrite        = false;
	var $default_log_file_cron  = 'log-cron-job.txt';
	var $debug_enabled          = false;
	var $debug_status           = array( 'SUCCESS', 'STATUS', 'NOTICE', 'WARNING', 'FAILURE', 'CRITICAL' );
	var $section_break_marker   = "\n----------------------------------------------------------\n\n";
	var $log_reset_marker       = "-------- Log File Reset --------\n";

	function __construct() {
		self::$instance        = $this;
		$this->log_folder_path = $this->private_log_directory();
		//Check config and if debug is enabled then set the enabled flag to true
		$options = get_option( 'slm_plugin_options' );
		if ( $this->log_folder_path && ! empty( $options['enable_debug'] ) ) {//Debugging is enabled
			$this->debug_enabled = true;
		}
		if ( $this->log_folder_path && is_array( $options ) ) {
			$this->init_default_log_file();
		}
	}

	/**
	 * Require an existing private directory outside the WordPress and document roots.
	 * If no safe directory is configured, leave file logging disabled.
	 *
	 * @return string|false
	 */
	private function private_log_directory() {
		if ( ! defined( 'SLM_DEBUG_LOG_DIR' ) || ! is_string( SLM_DEBUG_LOG_DIR ) ) {
			return false;
		}
		$directory = realpath( SLM_DEBUG_LOG_DIR );
		if ( ! $directory || ! is_dir( $directory ) || ! is_writable( $directory ) ) {
			return false;
		}
		// Require an owner-only directory on POSIX so a newly created log is not exposed.
		if ( DIRECTORY_SEPARATOR === '/' && ( false === fileperms( $directory ) || ( fileperms( $directory ) & 0077 ) !== 0 ) ) {
			return false;
		}
		$roots = array( realpath( ABSPATH ) );
		if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) ) {
			$roots[] = realpath( $_SERVER['DOCUMENT_ROOT'] );
		}
		foreach ( $roots as $root ) {
			if ( $root && ( $directory === $root || strpos( $directory, rtrim( $root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) === 0 ) ) {
				return false;
			}
		}
		return $directory;
	}

	/** Resolve a log filename without allowing traversal or symlink targets. */
	private function log_path( $file_name ) {
		if ( ! $this->log_folder_path || ! is_string( $file_name ) || ! preg_match( '/^[a-zA-Z0-9-]+\.txt$/D', $file_name ) ) {
			return false;
		}
		$path = $this->log_folder_path . DIRECTORY_SEPARATOR . $file_name;
		return is_link( $path ) ? false : $path;
	}

	public static function get_instance() {
		return empty( self::$instance ) ? new self() : self::$instance;
	}

	function init_default_log_file() {
		$options = get_option( 'slm_plugin_options' );
		if ( empty( $options['default_log_file'] ) ) {
			$this->default_log_file      = bin2hex( random_bytes( 16 ) ) . '-log.txt';
			$options['default_log_file'] = $this->default_log_file;
			update_option( 'slm_plugin_options', $options );
			$this->reset_log_file();
		} else {
			$this->default_log_file = $options['default_log_file'];
		}
	}


	function get_debug_timestamp() {
		return '[' . date( 'm/d/Y g:i A' ) . '] - ';
	}

	function get_debug_status( $level ) {
		$size = count( $this->debug_status );
		if ( $level < 0 || $level >= $size ) {
			return 'UNKNOWN';
		} else {
			return $this->debug_status[ $level ];
		}
	}

	function view_log( $file_name = '' ) {
		if ( empty( $file_name ) ) {
			$file_name = $this->default_log_file;
		}
		$log_file = $this->log_path( $file_name );
		if ( ! $log_file || ! is_file( $log_file ) ) {
			echo 'Log file is empty';
			exit();
		}
		$logfile = fopen( $log_file, 'rb' );
		if ( ! $logfile ) {
			wp_die( 'Can\'t open log file.' );
		}
		nocache_headers();
		header( 'Content-Type: text/plain; charset=UTF-8' );
		header( 'X-Content-Type-Options: nosniff' );
		fpassthru( $logfile );
		exit();
	}

	function get_section_break( $section_break ) {
		if ( $section_break ) {
			return $this->section_break_marker;
		}
		return '';
	}

	function reset_log_file( $file_name = '' ) {
		if ( empty( $file_name ) ) {
			$file_name = $this->default_log_file;
		}
		$content = $this->get_debug_timestamp() . $this->log_reset_marker;

		$this->overwrite = true;
		$result = $this->append_to_file( $content, $file_name );
		$this->overwrite = false;
		return $result;
	}

	function append_to_file( $content, $file_name ) {
		if ( empty( $file_name ) ) {
			$file_name = $this->default_log_file;
		}
		$debug_log_file = $this->log_path( $file_name );
		if ( ! $debug_log_file || ( file_exists( $debug_log_file ) && ! is_file( $debug_log_file ) ) ) {
			return false;
		}
		$flags = LOCK_EX | ( $this->overwrite ? 0 : FILE_APPEND );
		$result = @file_put_contents( $debug_log_file, $content, $flags );
		if ( false !== $result ) {
			@chmod( $debug_log_file, 0600 );
		}
		return false !== $result;
	}

	function log_debug( $message, $level = 0, $section_break = false, $file_name = '' ) {
		if ( ! $this->debug_enabled ) {
			return;
		}
		$content  = $this->get_debug_timestamp();//Timestamp
		$content .= $this->get_debug_status( $level );//Debug status
		$content .= ' : ';
		$content .= $message . "\n";
		$content .= $this->get_section_break( $section_break );
		$this->append_to_file( $content, $file_name );
	}

	function log_debug_cron( $message, $level = 0, $section_break = false ) {
		if ( ! $this->debug_enabled ) {
			return;
		}
		$content  = $this->get_debug_timestamp();//Timestamp
		$content .= $this->get_debug_status( $level );//Debug status
		$content .= ' : ';
		$content .= $message . "\n";
		$content .= $this->get_section_break( $section_break );
		//$file_name = $this->default_log_file_cron;
		$this->append_to_file( $content, $this->default_log_file_cron );
	}

	static function log_debug_st( $message, $level = 0, $section_break = false, $file_name = '' ) {
		self::get_instance()->log_debug( $message, $level, $section_break, $file_name );
	}

}
