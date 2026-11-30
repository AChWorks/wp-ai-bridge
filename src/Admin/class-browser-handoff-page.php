<?php
/**
 * Owner-approved native WordPress browser file handoff page.
 *
 * @package WP_AI_Bridge
 */

namespace WP_AI_Bridge\Admin;

use WP_AI_Bridge\Support\Browser_Handoff;
use WP_AI_Bridge\Support\Permissions;
use WP_AI_Bridge\Support\Private_Transfer_Session;
use WP_AI_Bridge\Support\Transfer_Settings;
use WP_Error;

/**
 * GET renders only; POST requires a live native login, an exact grant and
 * the session-bound WordPress nonce. No scripts, public file paths or
 * credentials are passed to the browser.
 */
final class Browser_Handoff_Page {
	/** @var Browser_Handoff */
	private $handoff;
	/** @var Permissions */
	private $permissions;

	/** @param Permissions $permissions Existing Bridge grants. */
	public function __construct( Permissions $permissions ) {
		$this->permissions = $permissions;
		$this->handoff     = new Browser_Handoff( $permissions );
	}

	/** @return void */
	public function handle() {
		$this->headers();
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? (string) $_SERVER['REQUEST_METHOD'] : '';
		// The selector is not a bearer credential; validate exact lowercase
		// opaque identity and do not normalize it into another link.
		$id = isset( $_GET['handoff'] ) && is_string( $_GET['handoff'] ) ? wp_unslash( $_GET['handoff'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only selector, validated by strict regex before use.
		if ( ! is_ssl() || ! in_array( $method, array( 'GET', 'POST' ), true ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $id ) ) {
			$this->unavailable();
		}
		if ( ! is_user_logged_in() ) {
			if ( 'GET' === $method ) {
				wp_safe_redirect( wp_login_url( Browser_Handoff::url( $id ) ) );
				exit;
			}
			$this->unavailable();
		}
		// WordPress cookie-session proof; an OAuth token in a URL or another
		// user authenticated through a different channel is not redemption.
		if ( (int) wp_validate_auth_cookie( '', 'logged_in' ) !== get_current_user_id() || '' === wp_get_session_token() ) {
			$this->unavailable();
		}
		$record = $this->handoff->browser_ready( $id );
		if ( ! $record ) {
			$this->unavailable();
		}
		if ( 'GET' === $method ) {
			$this->form( $record );
			exit;
		}
		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'wpai_handoff_' . $id ) ) {
			$this->unavailable();
		}
		if ( 'upload' === $record['direction'] ) {
			$this->upload( $id, $record );
		} else {
			$this->download( $id, $record );
		}
		exit;
	}

	/** @param string $id Exact grant. @param array $record Current grant. @return void */
	private function upload( $id, $record ) {
		$policy = ( new Transfer_Settings() )->bytes();
		$file   = isset( $_FILES['wpai_file'] ) && is_array( $_FILES['wpai_file'] ) ? $_FILES['wpai_file'] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PHP upload fields are individually checked below; bytes stay opaque.
		$path   = $file['tmp_name'] ?? '';
		if ( UPLOAD_ERR_OK !== ( $file['error'] ?? null ) || ! is_string( $path ) || ! is_uploaded_file( $path ) || ! is_string( $file['name'] ?? null ) ) {
			$this->form( $record, __( 'Select a file within the current WordPress upload limit. No file was staged.', 'wp-ai-bridge' ), 400 );
			return;
		}
		$bytes = filesize( $path );
		if ( ! is_int( $bytes ) || $bytes < 0 || $bytes > min( $policy['file'], wp_max_upload_size() ) ||
			( isset( $record['expected_bytes'] ) && $bytes !== $record['expected_bytes'] ) ) {
			$this->form( $record, __( 'The selected file size does not match the authorized upload or exceeds the current host limit.', 'wp-ai-bridge' ), 400 );
			return;
		}
		$sha = hash_file( 'sha256', $path );
		if ( ! is_string( $sha ) || ( isset( $record['expected_sha256'] ) && ! hash_equals( $record['expected_sha256'], $sha ) ) ) {
			$this->form( $record, __( 'The selected file could not be verified against the expected integrity.', 'wp-ai-bridge' ), 400 );
			return;
		}
		$claim = $this->handoff->claim( $id, $file['name'], $policy['ttl'] );
		if ( is_wp_error( $claim ) ) {
			$this->unavailable();
		}
		$store  = Private_Transfer_Session::for_browser_handoff( $this->permissions, $this->handoff, $id );
		$result = $store->stage_browser_upload( $path, $bytes, $sha, $policy );
		$name   = Browser_Handoff::filename( $file['name'], 'upload.bin' );
		if ( is_wp_error( $result ) || ! $this->handoff->finish_upload( $id, $result, $name ) ) {
			( new \WP_AI_Bridge\Support\Mutation_Log() )->record( 'wp-ai-bridge/file-handoff-create', 'browser_upload', 0, false, is_wp_error( $result ) ? $result->get_error_code() : 'handoff_outcome_unknown' );
			$this->message( __( 'Upload outcome requires inspection', 'wp-ai-bridge' ), __( 'The link has been claimed. Return to the AI client and inspect the existing handoff status before creating another link.', 'wp-ai-bridge' ), 409 );
			return;
		}
		( new \WP_AI_Bridge\Support\Mutation_Log() )->record( 'wp-ai-bridge/file-handoff-create', 'browser_upload' );
		$this->message( __( 'Upload verified', 'wp-ai-bridge' ), __( 'The file is staged privately. Return to the AI client to continue. Nothing has been published, imported or executed.', 'wp-ai-bridge' ) );
	}

	/** @param string $id Exact grant. @param array $record Current grant. @return void */
	private function download( $id, $record ) {
		$claim = $this->handoff->claim( $id );
		if ( is_wp_error( $claim ) ) {
			$this->unavailable();
		}
		$store      = Private_Transfer_Session::for_browser_handoff( $this->permissions, $this->handoff, $id );
		$dispatched = false;
		$result     = $store->with_browser_download(
			$record['transfer_id'],
			function ( $stream, $receipt ) use ( $record, &$dispatched ) {
				// Do not append HTML or buffered plugin output to an opaque
				// file. The native payload stays a byte stream, not Base64.
				while ( ob_get_level() > 0 ) {
					if ( ! ob_end_clean() ) {
						return new WP_Error( 'handoff_output_unavailable', 'The binary output buffer could not be cleared.' );
					}
				}
				if ( headers_sent() ) {
					return new WP_Error( 'handoff_output_unavailable', 'Binary output headers were already sent.' );
				}
				@ini_set( 'zlib.output_compression', '0' ); // phpcs:ignore WordPress.PHP.IniSet.Risky,WordPress.PHP.NoSilencedErrors.Discouraged -- This response only, never host configuration.
				if ( ! in_array( strtolower( (string) ini_get( 'zlib.output_compression' ) ), array( '', '0', 'off' ), true ) ) {
					return new WP_Error( 'handoff_output_unavailable', 'The binary response compression could not be disabled.' );
				}
				$name  = Browser_Handoff::filename( $record['filename'], 'download.bin' );
				$ascii = preg_replace( '/[^A-Za-z0-9._-]/', '_', $name );
				$this->headers();
				header( 'Content-Type: application/octet-stream' );
				header( 'Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode( $name ) );
				header( 'Content-Length: ' . $receipt['total'] );
				header( 'Content-Digest: sha-256=:' . base64_encode( hex2bin( $receipt['sha256'] ) ) . ':' );
				$out = fopen( 'php://output', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Native HTTP response stream.
				if ( ! is_resource( $out ) ) {
					return new WP_Error( 'handoff_output_unavailable', 'The binary response stream could not be opened.' );
				}
				$dispatched = true;
				try {
					$sent = stream_copy_to_stream( $stream, $out );
					fflush( $out );
					flush();
					return $sent === $receipt['total'] && ! connection_aborted();
				} finally {
					fclose( $out );
				}
			}
		);
		if ( true === $result ) {
			$finished = $this->handoff->finish_download( $id );
			( new \WP_AI_Bridge\Support\Mutation_Log() )->record( 'wp-ai-bridge/file-handoff-create', 'browser_download', 0, $finished, $finished ? '' : 'handoff_outcome_unknown' );
		} elseif ( ! $dispatched && ! headers_sent() ) {
			header_remove( 'Content-Disposition' );
			header_remove( 'Content-Length' );
			header_remove( 'Content-Digest' );
			( new \WP_AI_Bridge\Support\Mutation_Log() )->record( 'wp-ai-bridge/file-handoff-create', 'browser_download', 0, false, is_wp_error( $result ) ? $result->get_error_code() : 'handoff_outcome_unknown' );
			$this->message( __( 'Download outcome requires inspection', 'wp-ai-bridge' ), __( 'The link has been claimed. Return to the AI client and inspect the existing handoff status before creating another link.', 'wp-ai-bridge' ), 409 );
		}
	}

	/** @return void */
	private function headers() {
		nocache_headers();
		header( 'Cache-Control: no-store, private, max-age=0' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'" );
		header( 'X-Frame-Options: DENY' );
		header( 'X-Robots-Tag: noindex, nofollow' );
	}

	/** @return void */
	private function unavailable() {
		$this->message( __( 'File link unavailable', 'wp-ai-bridge' ), __( 'This link is invalid, expired, used or no longer authorized. Open a current link while signed in to the correct WordPress account.', 'wp-ai-bridge' ), 403 );
		exit;
	}

	/** @param array $record Current grant. @param string $error Optional validation message. @param int $status HTTP status. @return void */
	private function form( $record, $error = '', $status = 200 ) {
		$upload = 'upload' === $record['direction'];
		$title  = $upload ? __( 'Upload file', 'wp-ai-bridge' ) : __( 'Download file', 'wp-ai-bridge' );
		$labels = array(
			'media'         => __( 'Private transfer / Media', 'wp-ai-bridge' ),
			'text'          => __( 'Private transfer / Content', 'wp-ai-bridge' ),
			'wxr'           => __( 'Private transfer / WordPress import', 'wp-ai-bridge' ),
			'source_plugin' => __( 'Private transfer / Plugin source', 'wp-ai-bridge' ),
			'source_theme'  => __( 'Private transfer / Theme source', 'wp-ai-bridge' ),
		);
		$this->start( $title, $status );
		if ( '' !== $error ) {
			echo '<p class="error" role="alert">' . esc_html( $error ) . '</p>';
		}
		if ( $upload ) {
			echo '<p>' . esc_html( $labels[ $record['purpose'] ] ?? $record['purpose'] ) . '</p><p>' . esc_html__( 'Your file will be received privately. It will not be published or executed.', 'wp-ai-bridge' ) . '</p>';
			$limit = min( wp_max_upload_size(), ( new Transfer_Settings() )->bytes()['file'] );
			echo '<p class="muted">' . esc_html( sprintf( /* translators: %s: maximum upload size. */ __( 'Current maximum file size: %s', 'wp-ai-bridge' ), size_format( $limit ) ) ) . '</p>';
		} else {
			echo '<p class="file">' . esc_html( $record['filename'] ) . '</p><p class="muted">' . esc_html( size_format( $record['expected_bytes'] ) ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( Browser_Handoff::url( $record['id'] ) ) . '" enctype="multipart/form-data">';
		wp_nonce_field( 'wpai_handoff_' . $record['id'], '_wpnonce', false );
		if ( $upload ) {
			echo '<label for="wpai-file">' . esc_html__( 'Choose a file', 'wp-ai-bridge' ) . '</label><input id="wpai-file" name="wpai_file" type="file" required>';
		}
		echo '<button type="submit">' . esc_html( $title ) . '</button></form>';
		echo '<p class="muted">' . esc_html( sprintf( /* translators: %s: local time. */ __( 'Link expires: %s', 'wp-ai-bridge' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $record['expires_at'] ) ) ) . '</p>';
		$this->end();
	}

	/** @param string $title Heading. @param string $body Message. @param int $status HTTP status. @return void */
	private function message( $title, $body, $status = 200 ) {
		$this->start( $title, $status );
		echo '<p>' . esc_html( $body ) . '</p>';
		$this->end();
	}

	/** @param string $title Heading. @param int $status HTTP status. @return void */
	private function start( $title, $status ) {
		status_header( $status );
		header( 'Content-Type: text/html; charset=UTF-8' );
		echo '<!doctype html><html ';
		language_attributes();
		echo '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html( $title ) . ' — WP AI Bridge</title>';
		echo '<style>body{margin:0;padding:24px;background:#f0f0f1;color:#1d2327;font:16px/1.6 system-ui,sans-serif}main{box-sizing:border-box;max-width:480px;margin:6vh auto;background:white;border:1px solid #dcdcde;border-radius:8px;padding:24px}h1{font-size:22px;line-height:1.35;margin:0 0 16px}.brand,.muted{color:#646970;font-size:13px}.brand{margin:0 0 12px}.file{overflow-wrap:anywhere;font-weight:600}.error{color:#b32d2e;border-inline-start:3px solid #b32d2e;padding-inline-start:12px}label{display:block;font-weight:600}input{display:block;box-sizing:border-box;width:100%;margin:12px 0;padding:12px;border:1px dashed #8c8f94;border-radius:4px}button{width:100%;padding:11px 16px;border:1px solid #2271b1;border-radius:4px;color:#fff;background:#2271b1;font:inherit;cursor:pointer}button:focus-visible,input:focus-visible{outline:2px solid #2271b1;outline-offset:3px}</style></head><body><main><p class="brand">WP AI Bridge</p><h1>' . esc_html( $title ) . '</h1>';
	}

	/** @return void */
	private function end() {
		echo '</main></body></html>';
	}
}
