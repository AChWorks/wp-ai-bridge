<?php
/**
 * Browser redemption grants for the existing private transfer store.
 *
 * @package WP_AI_Bridge
 */

namespace WP_AI_Bridge\Support;

use WP_AI_Bridge\Auth\Approved_OAuth_Clients;
use WP_AI_Bridge\Auth\OAuth_Server;
use WP_AI_Bridge\Auth\OAuth_Store;
use WP_Error;

/**
 * Site-local, expiring non-autoloaded grant metadata. No file bytes, bearer
 * credentials or server paths are stored here. All transitions serialize
 * through the existing native admission coordinator.
 */
final class Browser_Handoff {
	const OPTION = 'wpai_browser_handoffs';
	const ACTION = 'wpai_file_handoff';

	/** @var Permissions */
	private $permissions;

	/** @param Permissions $permissions Existing Bridge grants. */
	public function __construct( Permissions $permissions ) {
		$this->permissions = $permissions;
	}

	/** @return bool */
	public function can_mcp() {
		return get_current_user_id() > 0 && '' !== OAuth_Server::authenticated_mcp_client_id() && is_array( OAuth_Server::authenticated_access_reference() );
	}

	/** @param array $input Validated request. @return array|WP_Error */
	public function issue( $input ) {
		if ( ! $this->can_mcp() || ! ( new OAuth_Server() )->is_https_ready() ) {
			return $this->denied();
		}
		$reference = OAuth_Server::authenticated_access_reference();
		$claims    = ( new OAuth_Store() )->read_access_reference( $reference );
		if ( ! is_array( $claims ) ) {
			return $this->denied();
		}
		$client    = OAuth_Server::authenticated_mcp_client_id();
		$direction = $input['direction'] ?? '';
		$policy    = ( new Transfer_Settings() )->bytes();
		$record    = array(
			'id'               => bin2hex( random_bytes( 32 ) ),
			'blog'             => (int) get_current_blog_id(),
			'network'          => (int) get_current_network_id(),
			'user'             => (int) get_current_user_id(),
			'client'           => $client,
			'access_reference' => $reference,
			'direction'        => $direction,
			'purpose'          => '',
			'transfer_id'      => '',
			'filename'         => '',
			'state'            => 'ready',
		);
		$until     = min( (int) ( $claims['expires_at'] ?? 0 ), time() + $policy['ttl'] );
		if ( 'upload' === $direction ) {
			if ( isset( $input['transfer_id'] ) || isset( $input['filename'] ) ||
				! in_array( $input['purpose'] ?? '', array( 'media', 'text', 'wxr', 'source_plugin', 'source_theme' ), true ) ) {
				return $this->invalid();
			}
			$record['purpose'] = $input['purpose'];
			if ( array_key_exists( 'expected_bytes', $input ) ) {
				if ( ! is_int( $input['expected_bytes'] ) || $input['expected_bytes'] < 0 || $input['expected_bytes'] > min( $policy['file'], wp_max_upload_size() ) ) {
					return $this->invalid();
				}
				$record['expected_bytes'] = $input['expected_bytes'];
			}
			if ( isset( $input['expected_sha256'] ) ) {
				if ( ! $this->valid_id( $input['expected_sha256'] ) ) {
					return $this->invalid();
				}
				$record['expected_sha256'] = $input['expected_sha256'];
			}
		} elseif ( 'download' === $direction ) {
			if ( isset( $input['purpose'] ) || isset( $input['expected_bytes'] ) || isset( $input['expected_sha256'] ) || ! $this->valid_id( $input['transfer_id'] ?? '' ) ) {
				return $this->invalid();
			}
			$lease = ( new Private_Transfer_Session( $this->permissions ) )->status( $input['transfer_id'] );
			if ( is_wp_error( $lease ) ) {
				return $lease;
			}
			if ( 'verified' !== $lease['state'] || ! $lease['complete'] || ! empty( $lease['payload_released'] ) ||
				! self::download_purpose( $lease['purpose'] ) ) {
				return $this->invalid();
			}
			$record['purpose']         = $lease['purpose'];
			$record['transfer_id']     = $lease['id'];
			$record['expected_bytes']  = $lease['total'];
			$record['expected_sha256'] = $lease['sha256'];
			$record['filename']        = self::filename( $input['filename'] ?? '', 'download.bin' );
			$until                     = min( $until, $lease['expires'] );
		} else {
			return $this->invalid();
		}
		$available = $until - time();
		$seconds   = $input['ttl_seconds'] ?? min( OAuth_Server::CONSENT_TTL, $available );
		if ( ! is_int( $seconds ) || $seconds < 1 || $seconds > $available ) {
			return new WP_Error( 'handoff_expiry_invalid', __( 'The requested link lifetime exceeds the remaining access or transfer lifetime.', 'wp-ai-bridge' ), array( 'available_seconds' => max( 0, $available ) ) );
		}
		$record['expires_at'] = min( $until, time() + $seconds );
		if ( ! $this->current( $record ) ) {
			return $this->denied();
		}
		return $this->mutate(
			function ( &$records ) use ( $record, $policy ) {
				$active = 0;
				foreach ( $records as $id => $entry ) {
					if ( (int) ( $entry['retain_until'] ?? $entry['expires_at'] ?? 0 ) <= time() ) {
						unset( $records[ $id ] );
					} elseif ( in_array( $entry['state'], array( 'ready', 'claimed' ), true ) && empty( $entry['revoked'] ) && $entry['expires_at'] > time() ) {
						++$active;
					}
				}
				// Retained outcome receipts are not concurrent interactions.
				if ( $active >= $policy['sessions'] ) {
					return new WP_Error( 'handoff_capacity', __( 'The configured temporary handoff session capacity is reached. Cancel unneeded links or wait for expiry.', 'wp-ai-bridge' ) );
				}
				if ( isset( $records[ $record['id'] ] ) || ! $this->current( $record ) ) {
					return $this->denied();
				}
				$records[ $record['id'] ] = $record;
				return $this->present( $record, true );
			}
		);
	}

	/** @param string $id Opaque grant identifier. @return array|WP_Error */
	public function status( $id ) {
		$record = $this->find( $id );
		if ( ! $this->mcp_owner( $record ) ) {
			return $this->denied();
		}
		// A worker can stop after durable lease verification but before the
		// handoff receipt. The exact pre-bound ID recovers that observed effect.
		if ( 'claimed' === $record['state'] && 'upload' === $record['direction'] && '' !== $record['transfer_id'] ) {
			$receipt = ( new Private_Transfer_Session( $this->permissions ) )->status( $record['transfer_id'], true );
			if ( is_array( $receipt ) && 'verified' === $receipt['state'] && $receipt['complete'] ) {
				$this->finish_upload( $id, $receipt, $record['filename'] );
				$record = $this->find( $id );
				if ( ! $this->mcp_owner( $record ) ) {
					return $this->denied();
				}
			}
		}
		return $this->present( $record, true );
	}

	/** @param string $id Opaque grant identifier. @return array|WP_Error */
	public function cancel( $id ) {
		return $this->mutate(
			function ( &$records ) use ( $id ) {
				$record = $this->valid_id( $id ) ? ( $records[ $id ] ?? false ) : false;
				if ( ! $this->mcp_owner( $record ) ) {
						return $this->denied();
				}
				// Revocation is independent of historical or in-flight effects.
				$record['revoked'] = true;
				if ( 'ready' === $record['state'] ) {
					$record['state'] = 'cancelled';
				}
				$records[ $id ] = $record;
				return $this->present( $record, false );
			}
		);
	}

	/** @param string $id Opaque grant identifier. @return array|false Same logged-in principal and current source authorization. */
	public function browser_ready( $id ) {
		$record = $this->find( $id );
		return $record && 'ready' === $record['state'] && $this->current( $record ) ? $record : false;
	}

	/** @param string $id Opaque grant identifier. @param string $filename Native upload filename. @param int|null $lease_ttl Exact upload policy snapshot. @return array|WP_Error Atomic one-use transition. */
	public function claim( $id, $filename = '', $lease_ttl = null ) {
		return $this->mutate(
			function ( &$records ) use ( $id, $filename, $lease_ttl ) {
				$record = $this->valid_id( $id ) ? ( $records[ $id ] ?? false ) : false;
				if ( ! $record || 'ready' !== $record['state'] || ! $this->current( $record ) ) {
						return $this->denied();
				}
				// Commit the server-generated lease identity before any allocation.
				// A failed/uncertain claim never enters the byte store.
				$record['state']        = 'claimed';
				// Allocation may start any time before link expiry. Retain the
				// identity through that entire possible lease lifetime.
				$ttl                    = $lease_ttl ?? ( new Transfer_Settings() )->bytes()['ttl'];
				$record['retain_until'] = $record['expires_at'] + min( $ttl, PHP_INT_MAX - $record['expires_at'] );
				if ( 'upload' === $record['direction'] ) {
					$record['transfer_id'] = bin2hex( random_bytes( 32 ) );
					$record['filename']    = self::filename( $filename, 'upload.bin' );
				}
				$records[ $id ] = $record;
				return $record;
			}
		);
	}

	/** @param string $id Exact grant. @return array|false */
	public function authorized_claim( $id ) {
		$record = $this->find( $id );
		return $record && 'claimed' === $record['state'] && empty( $record['revoked'] ) && $this->current( $record ) ? $record : false;
	}

	/** @param string $id Exact grant. @param string $transfer_id Preallocated identity. @param string $code Confirmed pre-effect rejection. @return void */
	public function reject_upload_allocation( $id, $transfer_id, $code ) {
		// These begin() errors occur before any new browser lease allocation.
		// Storage/commit uncertainty must not be reclassified as no effect.
		if ( ! in_array( $code, array( 'transfer_invalid', 'transfer_denied', 'transfer_capacity', 'transfer_disk_unknown', 'transfer_disk_insufficient' ), true ) ) {
			return;
		}
		$this->mutate(
			function ( &$records ) use ( $id, $transfer_id, $code ) {
				$record = $this->valid_id( $id ) ? ( $records[ $id ] ?? false ) : false;
				if ( ! $this->principal_matches( $record ) || 'upload' !== $record['direction'] || 'claimed' !== $record['state'] || $record['transfer_id'] !== $transfer_id ) {
					return $this->denied();
				}
				$record['state']            = 'upload_not_allocated';
				$record['allocation_error'] = $code;
				$records[ $id ]             = $record;
				return true;
			}
		);
	}

	/** @param string $id Exact grant. @param array $receipt Actual verified lease receipt. @param string $filename Safe display name. @return bool */
	public function finish_upload( $id, $receipt, $filename ) {
		$result = $this->mutate(
			function ( &$records ) use ( $id, $receipt, $filename ) {
				$record = $this->valid_id( $id ) ? ( $records[ $id ] ?? false ) : false;
				if ( ! $this->principal_matches( $record ) || 'upload' !== $record['direction'] ||
				$record['transfer_id'] !== $receipt['id'] || $record['purpose'] !== $receipt['purpose'] || 'verified' !== $receipt['state'] || ! $receipt['complete'] ||
				( isset( $record['expected_bytes'] ) && $record['expected_bytes'] !== $receipt['total'] ) ||
				( isset( $record['expected_sha256'] ) && $record['expected_sha256'] !== $receipt['sha256'] ) ) {
						return $this->denied();
				}
				if ( 'verified' === $record['state'] ) {
					return true;
				}
				if ( 'claimed' !== $record['state'] ) {
					return $this->denied();
				}
				$record['state']           = 'verified';
				$record['retain_until']    = max( $record['retain_until'] ?? $record['expires_at'], $receipt['expires'] );
				$record['filename']        = self::filename( $filename, 'upload.bin' );
				$record['expected_bytes']  = $receipt['total'];
				$record['expected_sha256'] = $receipt['sha256'];
				$records[ $id ]            = $record;
				return true;
			}
		);
		return true === $result;
	}

	/** @param string $id Exact grant. @return bool Server dispatched bytes, not browser receipt. */
	public function finish_download( $id ) {
		$result = $this->mutate(
			function ( &$records ) use ( $id ) {
				$record = $this->valid_id( $id ) ? ( $records[ $id ] ?? false ) : false;
				if ( ! $this->principal_matches( $record ) || 'download' !== $record['direction'] || 'claimed' !== $record['state'] ) {
						return $this->denied();
				}
				$record['state'] = 'download_dispatched';
				$records[ $id ]  = $record;
				return true;
			}
		);
		return true === $result;
	}

	/** @param mixed $record Stored grant. @return bool */
	private function principal_matches( $record ) {
		return is_array( $record ) && (int) get_current_blog_id() === ( $record['blog'] ?? 0 ) &&
			(int) get_current_network_id() === ( $record['network'] ?? 0 ) && get_current_user_id() > 0 &&
			(int) get_current_user_id() === ( $record['user'] ?? 0 );
	}

	/** @param mixed $record Stored grant. @return bool */
	private function mcp_owner( $record ) {
		return $this->can_mcp() && $this->principal_matches( $record ) && OAuth_Server::authenticated_mcp_client_id() === ( $record['client'] ?? '' );
	}

	/** @param array $record Server-owned grant. @return bool */
	private function current( $record ) {
		if ( ! $this->principal_matches( $record ) || (int) ( $record['expires_at'] ?? 0 ) <= time() ) {
			return false;
		}
		$claims = ( new OAuth_Store() )->read_access_reference( $record['access_reference'] ?? false );
		$oauth  = new OAuth_Server();
		$client = $record['client'] ?? '';
		return is_array( $claims ) && '' !== $client && ( $claims['client_id'] ?? '' ) === $client &&
			(int) ( $claims['user_id'] ?? 0 ) === $record['user'] && $oauth->mcp_endpoint_url() === ( $claims['resource'] ?? '' ) &&
			$oauth->is_https_ready() && in_array( OAuth_Server::SCOPE_MCP, preg_split( '/\s+/', (string) ( $claims['scope'] ?? '' ) ), true ) &&
			( new Approved_OAuth_Clients() )->artifact_is_current( $client, (int) ( $claims['client_revision'] ?? 0 ) ) &&
			Private_Transfer_Session::generic_purpose_allowed( $this->permissions, $record['purpose'], $client );
	}

	/** @param string $purpose Exact generic transfer purpose. @return bool */
	private static function download_purpose( $purpose ) {
		return in_array( $purpose, array( 'media', 'text', 'wxr', 'source_plugin', 'source_theme', 'media_read', 'wxr_read', 'source_plugin_read', 'source_theme_read' ), true );
	}

	/** @param string $name Supplied filename. @param string $fallback Fixed safe basename. @return string */
	public static function filename( $name, $fallback ) {
		$name = sanitize_file_name( wp_basename( str_replace( '\\', '/', (string) $name ) ) );
		return '' !== $name && '.' !== $name && '..' !== $name && strlen( $name ) <= 255 && 1 === preg_match( '//u', $name ) && ! preg_match( '/[\x00-\x1f\x7f]/', $name ) ? $name : $fallback;
	}

	/** @param array $record Stored grant. @param bool $include_link Include only freshly issued link. @return array */
	private function present( $record, $include_link ) {
		$state = $record['state'];
		if ( 'claimed' === $state ) {
			$state = 'claimed_outcome_pending_or_unknown';
		} elseif ( 'ready' === $state ) {
			if ( $record['expires_at'] <= time() ) {
				$state = 'expired';
			} elseif ( ! $this->current( $record ) ) {
				$state = 'authorization_revoked';
			}
		}
		$result = array(
			'handoff_id'                   => $record['id'],
			'direction'                    => $record['direction'],
			'purpose'                      => $record['purpose'],
			'state'                        => $state,
			'expires_at'                   => $record['expires_at'],
			'link_revoked'                 => ! empty( $record['revoked'] ),
			'source_authorization_current' => $this->current( $record ),
			'transfer_id'                  => $record['transfer_id'],
			'filename'                     => $record['filename'],
		);
		if ( isset( $record['allocation_error'] ) ) {
			$result['allocation_error'] = $record['allocation_error'];
		}
		if ( isset( $record['expected_bytes'] ) ) {
			$result['total_bytes'] = $record['expected_bytes'];
		}
		if ( isset( $record['expected_sha256'] ) ) {
			$result['sha256'] = $record['expected_sha256'];
		}
		if ( 'upload' === $record['direction'] ) {
			$result['max_browser_upload_bytes'] = min( wp_max_upload_size(), ( new Transfer_Settings() )->bytes()['file'] );
		}
		if ( $include_link && 'ready' === $state ) {
			$result['url'] = self::url( $record['id'] );
		}
		return $result;
	}

	/** @param string $id Opaque non-bearer identifier. @return string */
	public static function url( $id ) {
		return add_query_arg(
			array(
				'action'  => self::ACTION,
				'handoff' => $id,
			),
			admin_url( 'admin-post.php', 'https' )
		);
	}

	/** @param string $id Identifier. @return bool */
	private function valid_id( $id ) {
		return is_string( $id ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $id );
	}

	/** @param string $id Exact identifier. @return array|false */
	private function find( $id ) {
		if ( ! $this->valid_id( $id ) ) {
			return false;
		}
		$records = $this->records();
		$entry   = is_array( $records ) ? ( $records[ $id ] ?? false ) : false;
		return is_array( $entry ) && ( $entry['id'] ?? '' ) === $id ? $entry : false;
	}

	/** @return array|WP_Error Fresh site-local bounded grant metadata. */
	private function records() {
		global $wpdb;
		// Read the authoritative site-local option under the same DB context;
		// a stale external cache must never revive a claimed grant.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Security-critical one-use state.
		if ( '' !== $wpdb->last_error ) {
			return $this->unknown();
		}
		$records = null === $raw ? array() : maybe_unserialize( $raw );
		return is_array( $records ) ? $records : $this->unknown();
	}

	/** @param callable $transition Exact state change. @return mixed|WP_Error */
	private function mutate( $transition ) {
		$origin = ( new Administration_Access( $this->permissions ) )->context();
		$lock   = Admission_Lock::acquire( 'handoff' );
		if ( ! $lock ) {
			return new WP_Error( 'handoff_busy', __( 'Temporary file handoff state is busy; no new action was started.', 'wp-ai-bridge' ) );
		}
		try {
			$access  = new Administration_Access( $this->permissions );
			$records = $this->records();
			if ( is_wp_error( $records ) || ! $access->same_context( $origin ) ) {
				return $this->unknown();
			}
			$before = $records;
			$result = $transition( $records );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( ! $lock->is_owned() || ! $access->same_context( $origin ) ) {
				return $this->unknown();
			}
			if ( $before !== $records ) {
				wp_cache_delete( self::OPTION, 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				Hook_Dispatch_Recovery::run(
					static function () use ( $records ) {
						update_option( self::OPTION, $records, false );
					}
				);
			}
			return $lock->is_owned() && $access->same_context( $origin ) && $records === $this->records() ? $result : $this->unknown();
		} catch ( \Throwable $error ) {
			return $this->unknown();
		} finally {
			$lock->release();
		}
	}

	/** @return WP_Error */
	private function denied() {
		return new WP_Error( 'handoff_denied', __( 'The exact current WordPress user, site, approved client and transfer authority are required for this link.', 'wp-ai-bridge' ) );
	}
	/** @return WP_Error */
	private function invalid() {
		return new WP_Error( 'handoff_invalid', __( 'The selected private file handoff purpose or identity is invalid.', 'wp-ai-bridge' ) );
	}
	/** @return WP_Error */
	private function unknown() {
		return new WP_Error( 'handoff_outcome_unknown', __( 'The handoff state could not be verified. Inspect the existing handoff before repeating.', 'wp-ai-bridge' ) );
	}
}
