<?php
/**
 * Exact native custom_css lifecycle, independent of global-style CSS.
 *
 * @package WP_AI_Bridge
 */

namespace WP_AI_Bridge\Abilities;

use WP_AI_Bridge\Support\Administration_Access;
use WP_AI_Bridge\Support\Admission_Lock;
use WP_AI_Bridge\Support\Bounded_Payload;
use WP_AI_Bridge\Support\Hook_Dispatch_Recovery;
use WP_AI_Bridge\Support\Mutation_Log;
use WP_AI_Bridge\Support\Permissions;
use WP_AI_Bridge\Support\Settings;
use WP_Error;

/** Uses the WordPress-owned theme custom CSS post, never an injected stylesheet. */
final class Additional_CSS_Abilities {
	/** @var Permissions */
	private $permissions;
	/** @var Administration_Access */
	private $access;
	/** @var Mutation_Log */
	private $log;

	/** @param Permissions $permissions Existing grants. @param Mutation_Log $log Existing log. */
	public function __construct( Permissions $permissions, Mutation_Log $log ) {
		$this->permissions = $permissions;
		$this->access      = new Administration_Access( $permissions );
		$this->log         = $log;
	}

	/** @return array<int,object> Actual registered Ability objects. */
	public function register() {
		$registered   = array();
		$registered[] = wp_register_ability(
			'wp-ai-bridge/additional-css-read',
			array(
				'label'               => __( 'Read Native Additional CSS', 'wp-ai-bridge' ),
				'description'         => __( 'Read native Additional CSS for an installed theme (active stylesheet by default), not Site Editor Global Styles CSS. Use stored, effective or preprocessed. Continue byte windows with offset=next_offset and expected_sha256=content_sha256; retain state_hash for updates.', 'wp-ai-bridge' ),
				'category'            => Registrar::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'stylesheet'      => array( 'type' => 'string' ),
						'field'           => array(
							'type' => 'string',
							'enum' => array( 'stored', 'effective', 'preprocessed' ),
						),
						'offset'          => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'expected_sha256' => array(
							'type'    => 'string',
							'pattern' => '^[0-9a-f]{64}$',
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => array( $this, 'can_read' ),
				'execute_callback'    => array( $this, 'read' ),
				'meta'                => $this->meta( true ),
			)
		);
		$registered[] = wp_register_ability(
			'wp-ai-bridge/additional-css-update',
			array(
				'label'               => __( 'Update Native Additional CSS', 'wp-ai-bridge' ),
				'description'         => __( 'Replace the complete native Additional CSS or reset it; does not change Global Styles. Read additional-css-read first for stylesheet and state_hash as expected_state_hash. Replace requires css and existing preprocessed source explicitly; reset omits both. Check the returned match flags.', 'wp-ai-bridge' ),
				'category'            => Registrar::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'stylesheet'          => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'action'              => array(
							'type' => 'string',
							'enum' => array( 'replace', 'reset' ),
						),
						'css'                 => array( 'type' => 'string' ),
						'preprocessed'        => array( 'type' => 'string' ),
						'expected_state_hash' => array(
							'type'    => 'string',
							'pattern' => '^[0-9a-f]{64}$',
						),
					),
					'required'             => array( 'stylesheet', 'action', 'expected_state_hash' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => array( $this, 'can_update' ),
				'execute_callback'    => array( $this, 'update' ),
				'meta'                => $this->meta( false ),
			)
		);
		return array_values( array_filter( $registered, 'is_object' ) );
	}

	/** @return bool */
	public function can_read() {
		return $this->permissions->allowed( Settings::GROUP_SITE_READ, 'edit_theme_options' ) && current_user_can( 'edit_css' );
	}

	/** @return bool */
	public function can_update() {
		return $this->permissions->allowed( Settings::GROUP_SITE_CONFIG, 'edit_theme_options' ) && current_user_can( 'edit_css' );
	}

	/** @param string $stylesheet Exact theme identity. @param bool $fresh Refresh exact native identity after admission. @return array|WP_Error */
	private function snapshot( $stylesheet, $fresh = false ) {
		$theme = wp_get_theme( $stylesheet );
		if ( ! $theme->exists() || $theme->get_stylesheet() !== $stylesheet ) {
			return new WP_Error( 'additional_css_theme_not_found', __( 'The exact installed stylesheet was not found.', 'wp-ai-bridge' ) );
		}
		if ( $fresh ) {
			// A request may have warmed Core's custom_css lookup before waiting
			// for admission (including its cached absent-record sentinel).
			$query = new \WP_Query(
				array(
					'post_type'              => 'custom_css',
					'post_status'            => get_post_stati(),
					'name'                   => sanitize_title( $stylesheet ),
					'posts_per_page'         => 1,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'cache_results'          => false,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
					'lazy_load_term_meta'    => false,
				)
			);
			$id    = (int) ( $query->posts[0] ?? 0 );
			if ( $id ) {
				wp_cache_delete( $id, 'posts' );
			}
			if ( get_stylesheet() === $stylesheet ) {
				// The exact theme mod may be individually cached or autoloaded.
				wp_cache_delete( 'theme_mods_' . $stylesheet, 'options' );
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'notoptions', 'options' );
			}
		}
		$post = wp_get_custom_css_post( $stylesheet );
		if ( $fresh && ( $post ? (int) $post->ID : 0 ) !== $id ) {
			return new WP_Error( 'additional_css_stale', __( 'The CSS state changed or lacks a required continuation identity; inspect it again.', 'wp-ai-bridge' ) );
		}
		// Core caches the active CSS post ID and resolves other themes by
		// sanitized slug. Never overwrite another theme on a stale cache or
		// sanitization collision.
		if ( $post && ( 'custom_css' !== $post->post_type || $stylesheet !== $post->post_title || sanitize_title( $stylesheet ) !== $post->post_name ) ) {
			return new WP_Error( 'additional_css_identity_conflict', __( 'WordPress returned a CSS record with a conflicting theme identity.', 'wp-ai-bridge' ) );
		}
		$stored                       = $post ? (string) $post->post_content : '';
		$preprocessed                 = $post ? (string) $post->post_content_filtered : '';
		$effective                    = wp_get_custom_css( $stylesheet );
		$identity                     = array(
			'stylesheet'          => $stylesheet,
			'active_stylesheet'   => get_stylesheet(),
			'parent_stylesheet'   => $theme->get_template(),
			'block_theme'         => $theme->is_block_theme(),
			'post_id'             => $post ? (int) $post->ID : 0,
			'modified_gmt'        => $post ? (string) $post->post_modified_gmt : '',
			'stored_sha256'       => hash( 'sha256', $stored ),
			'preprocessed_sha256' => hash( 'sha256', $preprocessed ),
		);
		$identity['state_hash']       = hash( 'sha256', wp_json_encode( $identity ) );
		$identity['effective_sha256'] = hash( 'sha256', $effective );
		return array(
			'identity'     => $identity,
			'stored'       => $stored,
			'preprocessed' => $preprocessed,
			'effective'    => $effective,
		);
	}

	/** @param array $input Exact read. @return array|WP_Error */
	public function read( $input ) {
		if ( ! $this->can_read() ) {
			return $this->denied();
		}
		$origin = $this->access->context();
		try {
			$state = Hook_Dispatch_Recovery::run(
				function () use ( $input ) {
					return $this->snapshot( $input['stylesheet'] ?? get_stylesheet() );
				}
			);
		} catch ( \Throwable $error ) {
			return new WP_Error( 'additional_css_unavailable', __( 'The native CSS record could not be inspected.', 'wp-ai-bridge' ) );
		}
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		if ( ! $this->access->same_context( $origin ) || ! $this->can_read() ) {
			return $this->denied();
		}
		$field  = $input['field'] ?? 'stored';
		$offset = $input['offset'] ?? 0;
		$bytes  = $state[ $field ];
		$hash   = hash( 'sha256', $bytes );
		if ( ( $offset > 0 && ! isset( $input['expected_sha256'] ) ) || ( isset( $input['expected_sha256'] ) && $hash !== $input['expected_sha256'] ) ) {
			return new WP_Error( 'additional_css_stale', __( 'The CSS state changed or lacks a required continuation identity; inspect it again.', 'wp-ai-bridge' ) );
		}
		$base = array_merge(
			$state['identity'],
			array(
				'field'          => $field,
				'content_sha256' => $hash,
			)
		);
		for ( $size = Bounded_Payload::window_limit(); $size >= 4; $size = intdiv( $size, 2 ) ) {
			$window = Bounded_Payload::text_window( $bytes, $offset, $size );
			if ( is_wp_error( $window ) ) {
				return $window;
			}
			$result = array_merge( $base, $window );
			if ( Bounded_Payload::fits( $result ) ) {
				return $result;
			}
		}
		return new WP_Error( 'additional_css_response_too_large', __( 'The CSS response cannot fit the configured response budget.', 'wp-ai-bridge' ) );
	}

	/** @param array $input Exact observed-state native mutation. @return array|WP_Error */
	public function update( $input ) {
		if ( ! $this->can_update() ) {
			return $this->denied();
		}
		$origin     = $this->access->context();
		$stylesheet = $input['stylesheet'] ?? '';
		$action     = $input['action'] ?? '';
		$replace    = 'replace' === $action;
		if ( ( ! $replace && 'reset' !== $action ) ||
			( $replace && ! isset( $input['css'] ) ) ||
			( ! $replace && ( isset( $input['css'] ) || isset( $input['preprocessed'] ) ) ) ) {
			return new WP_Error( 'additional_css_invalid', __( 'Supply exact CSS for replacement, or request reset without replacement content.', 'wp-ai-bridge' ) );
		}
		$css = $replace ? $input['css'] : '';
		// wp_update_custom_css_post() is a persistence API, not the
		// Customizer validator. Preserve the native Customizer server-side
		// markup rejection for this direct typed API without bootstrapping
		// an unrelated preview session. Provider preprocessing remains Core's
		// update_custom_css_data filter.
		if ( preg_match( '#</?\w+#', $css ) || 1 !== preg_match( '//u', $css ) ) {
			return new WP_Error( 'illegal_markup', __( 'Markup or invalid UTF-8 is not allowed in CSS.', 'wp-ai-bridge' ) );
		}
		$lock = Admission_Lock::acquire( 'design' );
		if ( ! $lock ) {
			return new WP_Error( 'site_design_busy', __( 'Native design mutation is busy or its admission lock is unavailable; no write was attempted.', 'wp-ai-bridge' ) );
		}
		try {
			return Hook_Dispatch_Recovery::run(
				function () use ( $input, $origin, $stylesheet, $css, $replace, $lock ) {
					if ( ! $lock->is_owned() || ! $this->access->same_context( $origin ) || ! $this->can_update() ) {
						return $this->denied();
					}
					$before = $this->snapshot( $stylesheet, true );
					if ( is_wp_error( $before ) ) {
						return $before;
					}
					if ( ( $input['expected_state_hash'] ?? '' ) !== $before['identity']['state_hash'] ) {
						return new WP_Error( 'additional_css_stale', __( 'The CSS state changed or lacks a required continuation identity; inspect it again.', 'wp-ai-bridge' ) );
					}
					// Do not silently erase a provider's authored source when
					// replacing only its rendered CSS.
					if ( $replace && '' !== $before['preprocessed'] && ! array_key_exists( 'preprocessed', $input ) ) {
						return new WP_Error( 'additional_css_preprocessed_required', __( 'The stored CSS has a preprocessed source. Supply the intended source explicitly or use its owning provider workflow.', 'wp-ai-bridge' ) );
					}
					$preprocessed = $replace ? ( $input['preprocessed'] ?? '' ) : '';
					if ( ! $lock->is_owned() || ! $this->access->same_context( $origin ) || ! $this->can_update() ) {
						return $this->denied();
					}
					$result = wp_update_custom_css_post(
						$css,
						array(
							'stylesheet'   => $stylesheet,
							'preprocessed' => $preprocessed,
						)
					);
					if ( is_wp_error( $result ) ) {
						$this->log->record( 'wp-ai-bridge/additional-css-update', 'custom_css', 0, false, $result->get_error_code() );
						return $result;
					}
					$after = $this->snapshot( $stylesheet, true );
					if ( ! $lock->is_owned() || ! $this->access->same_context( $origin ) || ! $this->can_update() || is_wp_error( $after ) || (int) $result->ID !== $after['identity']['post_id'] ) {
						return $this->unknown();
					}
					$stored_matches       = $after['stored'] === $css;
					$preprocessed_matches = $after['preprocessed'] === $preprocessed;
					$confirmed            = $stored_matches && $preprocessed_matches;
					$this->log->record( 'wp-ai-bridge/additional-css-update', 'custom_css', $result->ID, $confirmed, $confirmed ? '' : 'site_design_readback_differs' );
					return array_merge(
						$after['identity'],
						array(
							'stored_matches_requested' => $stored_matches,
							'preprocessed_matches_requested' => $preprocessed_matches,
							'outcome'                  => $confirmed ? 'native_readback' : 'native_readback_differs',
							'precondition'             => 'observed_not_atomic_against_external_writers',
						)
					);
				}
			);
		} catch ( \Throwable $error ) {
			return $this->unknown();
		} finally {
			$lock->release();
		}
	}

	/** @return WP_Error */
	private function denied() {
		return new WP_Error( 'additional_css_denied', __( 'Current Bridge theme access and native edit CSS permission are required.', 'wp-ai-bridge' ) );
	}

	/** @return WP_Error */
	private function unknown() {
		return new WP_Error( 'additional_css_outcome_unknown', __( 'Native CSS mutation may have occurred. Inspect the exact record before repeating it.', 'wp-ai-bridge' ) );
	}

	/** @param bool $is_read Read annotation. @return array */
	private function meta( $is_read ) {
		return array(
			'mcp'         => array(
				'public' => true,
				'type'   => 'tool',
			),
			'annotations' => array(
				'readonly'    => $is_read,
				'destructive' => false,
				'idempotent'  => $is_read,
			),
		);
	}
}
