<?php
/**
 * Exact native option rows for browser handoff grants and receipts.
 *
 * @package WP_AI_Bridge
 */

namespace WP_AI_Bridge\Support;

use WP_Error;

/**
 * One non-autoloaded row per handoff, with no second index or aggregate
 * serialized collection. The opaque ID binds the native option primary key
 * to a 192-bit random nonce. The unique option_name index orders active
 * grants by link expiry and retained receipts by their recovery deadline.
 * Renaming the same row atomically changes admission membership and expiry.
 *
 * No lifetime count quota: the existing transfer retention policy and native
 * database capacity govern storage. Fixed record and sweep sizes bound work,
 * not the number of legitimate sequential transfers.
 */
final class Browser_Handoff_Store {
	const PREFIX = 'wpai_handoff_';

	// Internal format envelope: the only variable strings are the existing
	// 256-byte client ID, 255-byte filename, fixed hashes/selector/state and
	// scalar identities. Even worst-case JSON escaping fits in 4 KiB.
	const RECORD_BYTES = 4096;
	const SWEEP_ROWS   = 16;

	/** @param int $value Nonnegative native integer. @return string */
	private static function hex( $value ) {
		return sprintf( '%016x', $value );
	}

	/** @param string $value Fixed-width hexadecimal integer. @return int|false */
	private static function integer( $value ) {
		$number = hexdec( $value );
		return is_int( $number ) && self::hex( $number ) === $value ? $number : false;
	}

	/** @param array $record Exact internal record. @return bool */
	private static function active( $record ) {
		return in_array( $record['state'] ?? '', array( 'ready', 'claimed' ), true ) && empty( $record['revoked'] );
	}

	/** @param array $record Internal record. @param string $nonce Random suffix. @param bool $active Active namespace. @return string|false */
	private static function name( $record, $nonce, $active ) {
		$expires = $record['expires_at'] ?? null;
		$retain  = $record['retain_until'] ?? $expires;
		if ( ! is_int( $expires ) || $expires < 1 || ! is_int( $retain ) || $retain < $expires ) {
			return false;
		}
		return self::PREFIX . ( $active ? 'a_' . self::hex( $expires ) : 'r_' . self::hex( $retain ) ) . '_' . self::hex( $retain ) . '_' . $nonce;
	}

	/** @param array $record Server-owned bounded fields. @return string|false */
	private static function encode( $record ) {
		unset( $record['id'] );
		$raw = wp_json_encode( $record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return is_string( $raw ) && '' !== $raw && strlen( $raw ) <= self::RECORD_BYTES ? $raw : false;
	}

	/** @param string $name Exact native option key. @return array|false */
	private static function parts( $name ) {
		if ( ! is_string( $name ) || 1 !== preg_match( '/^wpai_handoff_([ar])_([0-9a-f]{16})_([0-9a-f]{16})_([0-9a-f]{48})$/D', $name, $matches ) ) {
			return false;
		}
		$deadline = self::integer( $matches[2] );
		$retain   = self::integer( $matches[3] );
		if ( false === $deadline || false === $retain || $deadline < 1 || $retain < $deadline || ( 'r' === $matches[1] && $retain !== $deadline ) ) {
			return false;
		}
		return array(
			'active' => 'a' === $matches[1],
			'retain' => $retain,
			'nonce'  => $matches[4],
		);
	}

	/** @param string $id Exact opaque identity. @return array|false|WP_Error */
	public static function read( $id ) {
		if ( ! is_string( $id ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $id ) ) {
			return false;
		}
		$row_id = self::integer( substr( $id, 0, 16 ) );
		if ( false === $row_id || $row_id < 1 ) {
			return false;
		}
		global $wpdb;
		// Bound the returned value in SQL, including corrupt native rows.
		// The primary key and random suffix never select unrelated receipts.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT option_name, CASE WHEN OCTET_LENGTH(option_value) <= %d THEN option_value ELSE NULL END AS option_value FROM {$wpdb->options} WHERE option_id = %d AND option_name LIKE %s",
				self::RECORD_BYTES,
				$row_id,
				$wpdb->esc_like( self::PREFIX ) . '%' . $wpdb->esc_like( '_' . substr( $id, 16 ) )
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			return self::unavailable();
		}
		if ( ! is_array( $row ) ) {
			return false;
		}
		$parts  = self::parts( $row['option_name'] );
		$raw    = $row['option_value'];
		$record = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! $parts || ! is_array( $record ) || substr( $id, 16 ) !== $parts['nonce'] ||
			self::name( $record, $parts['nonce'], $parts['active'] ) !== $row['option_name'] ||
			( $parts['active'] && ! self::active( $record ) ) ||
			( ! $parts['active'] && self::active( $record ) && $record['expires_at'] > time() ) ) {
			return self::unavailable();
		}
		$record['id'] = $id;
		return array(
			'row_id' => $row_id,
			'name'   => $row['option_name'],
			'raw'    => $raw,
			'record' => $record,
		);
	}

	/** @return int|WP_Error Count only currently active indexed rows. */
	public static function active_count() {
		global $wpdb;
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name >= %s AND option_name < %s",
				self::PREFIX . 'a_' . self::hex( time() + 1 ),
				self::PREFIX . 'a_8000000000000000'
			)
		);
		return '' === $wpdb->last_error && is_numeric( $count ) ? (int) $count : self::unavailable();
	}

	/** @param array $record Server-owned new grant. @param callable $ready Current admission and origin. @return array|WP_Error */
	public static function insert( $record, $ready ) {
		$nonce = bin2hex( random_bytes( 24 ) );
		$name  = self::name( $record, $nonce, true );
		$raw   = self::encode( $record );
		if ( ! $name || ! $raw || ! $ready() ) {
			return self::unavailable();
		}
		global $wpdb;
		// Unique option_name, never an upsert or an overwrite.
		$inserted = $wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => $name,
				'option_value' => $raw,
				'autoload'     => 'off',
			),
			array( '%s', '%s', '%s' )
		);
		$row_id   = (int) $wpdb->insert_id;
		self::invalidate( $name );
		if ( 1 !== $inserted || $row_id < 1 || ! $ready() ) {
			return self::unavailable();
		}
		$id       = self::hex( $row_id ) . $nonce;
		$observed = self::read( $id );
		return is_array( $observed ) && $observed['raw'] === $raw && $observed['name'] === $name && $ready() ? $observed['record'] : self::unavailable();
	}

	/** @param array $row Previously read exact native row. @param array $record Next state. @param callable $ready Current admission and origin. @return bool */
	public static function replace( $row, $record, $ready ) {
		$raw  = self::encode( $record );
		$name = self::name( $record, substr( $record['id'], 16 ), self::active( $record ) && $record['expires_at'] > time() );
		if ( ! $raw || ! $name || $row['record']['id'] !== $record['id'] || ! $ready() ) {
			return false;
		}
		if ( $row['raw'] === $raw && $row['name'] === $name ) {
			return self::read( $record['id'] ) === $row && $ready();
		}
		global $wpdb;
		// Compare the exact old value and key while updating the SAME row.
		// Membership in the active index changes atomically with the effect.
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_name = %s, option_value = %s WHERE option_id = %d AND option_name = %s AND BINARY option_value = %s",
				$name,
				$raw,
				$row['row_id'],
				$row['name'],
				$row['raw']
			)
		);
		self::invalidate( $row['name'], $name );
		$observed = self::read( $record['id'] );
		return 1 === $changed && is_array( $observed ) && $observed['raw'] === $raw && $observed['name'] === $name && $ready();
	}

	/**
	 * At most two indexed expiry pages per new issuance. An expired active
	 * claim is moved to the recovery-deadline index if still recoverable.
	 * No historical values, scans, cursor or additional index rows.
	 *
	 * @param callable $ready Current admission and origin.
	 * @return bool
	 */
	public static function reap( $ready ) {
		global $wpdb;
		$now = time();
		foreach ( array( 'a_', 'r_' ) as $lane ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT option_id, option_name FROM {$wpdb->options} WHERE option_name >= %s AND option_name < %s ORDER BY option_name LIMIT %d",
					self::PREFIX . $lane . '0000000000000000',
					self::PREFIX . $lane . self::hex( $now + 1 ),
					self::SWEEP_ROWS
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) || '' !== $wpdb->last_error || ! $ready() ) {
				return false;
			}
			foreach ( $rows as $row ) {
				$name  = $row['option_name'];
				$parts = self::parts( $name );
				if ( ! $parts || ! $ready() ) {
					return false;
				}
				$where = array(
					'option_id'   => (int) $row['option_id'],
					'option_name' => $name,
				);
				if ( $parts['retain'] > $now ) {
					// Only an expired active grant can have later retention.
					$next    = self::PREFIX . 'r_' . self::hex( $parts['retain'] ) . '_' . self::hex( $parts['retain'] ) . '_' . $parts['nonce'];
					$changed = $wpdb->update( $wpdb->options, array( 'option_name' => $next ), $where, array( '%s' ), array( '%d', '%s' ) );
					self::invalidate( $name, $next );
				} else {
					$changed = $wpdb->delete( $wpdb->options, $where, array( '%d', '%s' ) );
					self::invalidate( $name );
				}
				if ( 1 !== $changed || ! $ready() ) {
					return false;
				}
			}
		}
		return true;
	}

	/** @param string $name Old key. @param string $next Optional new key. @return void */
	private static function invalidate( $name, $next = '' ) {
		wp_cache_delete( $name, 'options' );
		if ( '' !== $next && $next !== $name ) {
			wp_cache_delete( $next, 'options' );
		}
		wp_cache_delete( 'notoptions', 'options' );
	}

	/** @return WP_Error */
	private static function unavailable() {
		return new WP_Error( 'handoff_storage_unavailable', __( 'The exact handoff metadata could not be stored or verified in WordPress. Inspect an existing handoff before repeating.', 'wp-ai-bridge' ) );
	}
}
