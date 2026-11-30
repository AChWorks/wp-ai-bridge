<?php
/**
 * Native object-cache discovery and explicit invalidation.
 *
 * @package WP_AI_Bridge
 */

namespace WP_AI_Bridge\Abilities;

use WP_AI_Bridge\Support\Administration_Access;
use WP_AI_Bridge\Support\Hook_Dispatch_Recovery;
use WP_AI_Bridge\Support\Mutation_Log;
use WP_AI_Bridge\Support\Permissions;
use WP_AI_Bridge\Support\Settings;
use WP_Error;

/** Core capability detection, not a second cache/provider registry. */
final class Cache_Abilities {
	/** @var Administration_Access */
	private $access;
	/** @var Mutation_Log */
	private $log;

	/** @param Permissions $permissions Existing Bridge grants. @param Mutation_Log $log Existing audit log. */
	public function __construct( Permissions $permissions, Mutation_Log $log ) {
		$this->access = new Administration_Access( $permissions );
		$this->log    = $log;
	}

	/** @return array<int,object> Native Ability objects. */
	public function register() {
		$registered   = array();
		$registered[] = wp_register_ability(
			'wp-ai-bridge/cache-read',
			array(
				'label'               => __( 'Discover Cache Capabilities', 'wp-ai-bridge' ),
				'description'         => __( 'Discover the active WordPress object-cache backend and supported key, group, runtime and full invalidation. Page, generated assets, host and CDN caches require their own provider operations; discover those with abilities-read. Transients use native-configuration.', 'wp-ai-bridge' ),
				'category'            => Registrar::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => array( $this, 'can_read' ),
				'execute_callback'    => array( $this, 'read' ),
				'meta'                => $this->meta( true, false ),
			)
		);
		$registered[] = wp_register_ability(
			'wp-ai-bridge/cache-invalidate',
			array(
				'label'               => __( 'Invalidate Scoped Object Cache', 'wp-ai-bridge' ),
				'description'         => __( 'Invalidate only the requested object-cache scope; discover support with cache-read first. key needs key and optionally group; group needs group only; runtime clears the current request cache only, with neither field. Never falls back to a full purge.', 'wp-ai-bridge' ),
				'category'            => Registrar::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'scope' => array(
							'type' => 'string',
							'enum' => array( 'key', 'group', 'runtime' ),
						),
						'key'   => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'group' => array( 'type' => 'string' ),
					),
					'required'             => array( 'scope' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => array( $this, 'can_invalidate' ),
				'execute_callback'    => array( $this, 'invalidate' ),
				'meta'                => $this->meta( false, false ),
			)
		);
		$registered[] = wp_register_ability(
			'wp-ai-bridge/cache-flush-all',
			array(
				'label'               => __( 'Flush Entire Object Cache', 'wp-ai-bridge' ),
				'description'         => __( 'Flush the entire native object-cache backend only with explicit confirm_full_scope=true. Persistent backends may share scope across sites. Not page, host or CDN cache; prefer cache-invalidate for a known smaller scope.', 'wp-ai-bridge' ),
				'category'            => Registrar::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'confirm_full_scope' => array( 'type' => 'boolean' ),
					),
					'required'             => array( 'confirm_full_scope' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => array( $this, 'can_flush_all' ),
				'execute_callback'    => array( $this, 'flush_all' ),
				'meta'                => $this->meta( false, true ),
			)
		);
		return array_values( array_filter( $registered, 'is_object' ) );
	}

	/** @return bool */
	public function can_read() {
		return $this->access->allowed( Settings::GROUP_SITE_READ );
	}

	/** @param array $input Requested scope. @return bool */
	public function can_invalidate( $input ) {
		// Global-group membership and external-provider sharing are not
		// discoverable through Core's public cache contract. On multisite a
		// persistent key/group mutation can reach the network.
		return is_array( $input ) && $this->access->allowed(
			Settings::GROUP_SITE_CONFIG,
			'runtime' !== ( $input['scope'] ?? '' ) && wp_using_ext_object_cache()
		);
	}

	/** @return bool */
	public function can_flush_all() {
		return $this->access->allowed( Settings::GROUP_SITE_CONFIG, (bool) wp_using_ext_object_cache(), array( array( Settings::GROUP_USERS_DESTRUCTIVE, 'manage_options' ) ) );
	}

	/** @return array|WP_Error */
	public function read() {
		if ( ! $this->can_read() ) {
			return $this->denied();
		}
		global $wp_object_cache;
		return array(
			'object_cache'       => array(
				'persistent'     => (bool) wp_using_ext_object_cache(),
				'implementation' => is_object( $wp_object_cache ) ? get_class( $wp_object_cache ) : '',
				'key_delete'     => function_exists( 'wp_cache_delete' ),
				'group_flush'    => $this->supports( 'flush_group' ),
				'runtime_flush'  => $this->supports( 'flush_runtime' ),
				'full_flush'     => function_exists( 'wp_cache_flush' ),
				'scope'          => wp_using_ext_object_cache() ? 'provider_defined_shared_backend' : 'current_request',
			),
			'transients'         => 'wp-ai-bridge/native-configuration',
			'page_cache'         => 'provider_contract_required',
			'generated_assets'   => 'provider_contract_required',
			'host_cache'         => 'provider_contract_required',
			'cdn_cache'          => 'provider_contract_required',
			'provider_discovery' => 'wp-ai-bridge/abilities-read',
		);
	}

	/** @param array $input Scoped request. @return array|WP_Error */
	public function invalidate( $input ) {
		if ( ! $this->can_invalidate( $input ) ) {
			return $this->denied();
		}
		$scope = $input['scope'] ?? '';
		$group = $input['group'] ?? '';
		$key   = $input['key'] ?? '';
		if ( 'key' === $scope && is_string( $key ) && '' !== $key && is_string( $group ) ) {
			return $this->dispatch(
				'scoped',
				$scope,
				function () use ( $key, $group ) {
					return wp_cache_delete( $key, $group );
				}
			);
		}
		if ( 'group' === $scope && is_string( $group ) && '' !== $group && ! array_key_exists( 'key', $input ) && $this->supports( 'flush_group' ) ) {
			return $this->dispatch(
				'scoped',
				$scope,
				function () use ( $group ) {
					return wp_cache_flush_group( $group );
				}
			);
		}
		if ( 'runtime' === $scope && ! array_key_exists( 'key', $input ) && ! array_key_exists( 'group', $input ) && $this->supports( 'flush_runtime' ) ) {
			return $this->dispatch( 'scoped', $scope, 'wp_cache_flush_runtime' );
		}
		return new WP_Error( 'cache_scope_unavailable', __( 'The exact requested cache scope is unsupported or invalid; no fallback purge was dispatched.', 'wp-ai-bridge' ) );
	}

	/** @param array $input Explicit full-effect acknowledgement. @return array|WP_Error */
	public function flush_all( $input ) {
		if ( ! $this->can_flush_all() ) {
			return $this->denied();
		}
		if ( true !== ( $input['confirm_full_scope'] ?? false ) ) {
			return new WP_Error( 'cache_full_scope_unconfirmed', __( 'Confirm the entire provider object-cache scope before flushing it.', 'wp-ai-bridge' ) );
		}
		return $this->dispatch( 'full', 'all', 'wp_cache_flush' );
	}

	/** @param string $kind Fixed Ability class. @param string $scope Fixed scope. @param callable $operation Native operation. @return array|WP_Error */
	private function dispatch( $kind, $scope, $operation ) {
		$origin     = $this->access->context();
		$persistent = wp_using_ext_object_cache();
		$name       = 'full' === $kind ? 'wp-ai-bridge/cache-flush-all' : 'wp-ai-bridge/cache-invalidate';
		try {
			$success = Hook_Dispatch_Recovery::run( $operation );
		} catch ( \Throwable $error ) {
			$this->log->record( $name, 'object_cache', 0, false, 'cache_outcome_unknown' );
			return new WP_Error( 'cache_outcome_unknown', __( 'The provider threw during invalidation; its effect is unknown. Inspect the cache before repeating.', 'wp-ai-bridge' ) );
		}
		if ( ! $this->access->same_context( $origin ) ) {
			return new WP_Error( 'cache_outcome_unknown', __( 'The WordPress context changed during invalidation; its effect is unknown.', 'wp-ai-bridge' ) );
		}
		$confirmed = true === $success;
		$this->log->record( $name, 'object_cache', 0, $confirmed, $confirmed ? '' : 'cache_not_confirmed' );
		return array(
			'scope'            => $scope,
			'effective_scope'  => 'runtime' === $scope || ! $persistent ? 'current_request' : 'provider_defined_shared_backend',
			'provider_success' => $confirmed,
			'outcome'          => $confirmed ? 'provider_reported_success' : 'not_confirmed',
		);
	}

	/** @param string $feature Native feature name. @return bool */
	private function supports( $feature ) {
		return function_exists( 'wp_cache_supports' ) && wp_cache_supports( $feature );
	}

	/** @return WP_Error */
	private function denied() {
		return new WP_Error( 'cache_permission_denied', __( 'Current Bridge grants and native cache administration authority are required.', 'wp-ai-bridge' ) );
	}

	/** @param bool $is_read Read annotation. @param bool $destructive Full scope annotation. @return array */
	private function meta( $is_read, $destructive ) {
		return array(
			'mcp'         => array(
				'public' => true,
				'type'   => 'tool',
			),
			'annotations' => array(
				'readonly'    => $is_read,
				'destructive' => $destructive,
				'idempotent'  => $is_read,
			),
		);
	}
}
