<?php
/**
 * Compact inspection of the native registered pattern inventory.
 *
 * @package WP_AI_Bridge
 */

namespace WP_AI_Bridge\Abilities;

use WP_AI_Bridge\Support\Bounded_Payload;
use WP_AI_Bridge\Support\Hook_Dispatch_Recovery;
use WP_AI_Bridge\Support\Permissions;
use WP_AI_Bridge\Support\Settings;
use WP_Error;

/** Registry content is read in place. Site-owned wp_block records remain native content. */
final class Pattern_Abilities {
	/** @var Permissions */
	private $permissions;

	/** @param Permissions $permissions Existing Bridge grants. */
	public function __construct( Permissions $permissions ) {
		$this->permissions = $permissions;
	}

	/** @return array<int,object> Actual registered Ability objects. */
	public function register() {
		$registered   = array();
		$registered[] = wp_register_ability(
			'wp-ai-bridge/registered-patterns-read',
			array(
				'label'               => __( 'Read Registered Block Patterns', 'wp-ai-bridge' ),
				'description'         => __( 'List/search registered WordPress block patterns or categories, then get exact insertion markup by name. Not site-owned wp_block records or remote catalogs. Continue lists with next_after as after_name; continue byte windows with offset=next_offset and expected_sha256=content_sha256.', 'wp-ai-bridge' ),
				'category'            => Registrar::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'action'          => array(
							'type' => 'string',
							'enum' => array( 'list', 'get', 'categories' ),
						),
						'name'            => array( 'type' => 'string' ),
						'search'          => array( 'type' => 'string' ),
						'category'        => array( 'type' => 'string' ),
						'after_name'      => array( 'type' => 'string' ),
						'limit'           => array(
							'type'    => 'integer',
							'minimum' => 1,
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
					'required'             => array( 'action' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => array( $this, 'can_read' ),
				'execute_callback'    => array( $this, 'read' ),
				'meta'                => array(
					'mcp'         => array(
						'public' => true,
						'type'   => 'tool',
					),
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
		$base         = array(
			'id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
		$registered[] = wp_register_ability(
			'wp-ai-bridge/managed-pattern-sync-read',
			array(
				'label'               => __( 'Read Managed Pattern Sync State', 'wp-ai-bridge' ),
				'description'         => __( 'Read sync state and state_hash of a site-owned wp_block by post ID, not a registered pattern name. Unsynced patterns are normally inserted as copies; changing sync state does not rewrite existing references.', 'wp-ai-bridge' ),
				'category'            => Registrar::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => $base,
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => array( $this, 'can_read_managed' ),
				'execute_callback'    => array( $this, 'read_managed' ),
				'meta'                => array(
					'mcp'         => array(
						'public' => true,
						'type'   => 'tool',
					),
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
		$registered[] = wp_register_ability(
			'wp-ai-bridge/managed-pattern-sync-write',
			array(
				'label'               => __( 'Change Managed Pattern Sync State', 'wp-ai-bridge' ),
				'description'         => __( 'Change native sync state of a site-owned wp_block. Read managed-pattern-sync-read first; use its state_hash as expected_state_hash. Existing references stay unchanged; use block operations for insertion or detachment.', 'wp-ai-bridge' ),
				'category'            => Registrar::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => $base + array(
						'sync'                => array(
							'type' => 'string',
							'enum' => array( 'synced', 'unsynced', 'partial' ),
						),
						'expected_state_hash' => array(
							'type'    => 'string',
							'pattern' => '^[a-f0-9]{64}$',
						),
					),
					'required'             => array( 'id', 'sync', 'expected_state_hash' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => array( $this, 'can_write_managed' ),
				'execute_callback'    => array( $this, 'write_managed' ),
				'meta'                => array(
					'mcp'         => array(
						'public' => true,
						'type'   => 'tool',
					),
					'annotations' => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			)
		);
		return array_values( array_filter( $registered, 'is_object' ) );
	}

	/** @param array $input Exact managed record. @return bool */
	public function can_read_managed( $input ) {
		$id = (int) ( $input['id'] ?? 0 );
		return $id > 0 && 'wp_block' === get_post_type( $id ) &&
			$this->permissions->allowed( Settings::GROUP_SITE_READ, 'read' ) &&
			current_user_can( 'edit_post', $id );
	}

	/** @param array $input Exact managed record. @return bool */
	public function can_write_managed( $input ) {
		$id = (int) ( $input['id'] ?? 0 );
		return $id > 0 && 'wp_block' === get_post_type( $id ) &&
			( new Content_Abilities( $this->permissions, new \WP_AI_Bridge\Support\Mutation_Log() ) )->can_upsert(
				array(
					'action' => 'update',
					'id'     => $id,
				)
			) &&
			current_user_can( 'edit_post_meta', $id, 'wp_pattern_sync_status' );
	}

	/** @param int $id Exact managed record. @return array|WP_Error */
	private function managed_snapshot( $id ) {
		$post       = get_post( $id );
		$registered = get_registered_meta_keys( 'post', 'wp_block' );
		if ( ! $post || 'wp_block' !== $post->post_type || ! isset( $registered['wp_pattern_sync_status'] ) ) {
			return $this->managed_error( 'managed_pattern_unavailable' );
		}
		$raw = get_post_meta( $id, 'wp_pattern_sync_status', true );
		if ( ! in_array( $raw, array( '', 'unsynced', 'partial' ), true ) ) {
			return $this->managed_error( 'managed_pattern_unavailable' );
		}
		$result               = array(
			'id'                            => $id,
			'sync'                          => '' === $raw ? 'synced' : $raw,
			'status'                        => $post->post_status,
			'modified_gmt'                  => $post->post_modified_gmt,
			'content_sha256'                => hash( 'sha256', $post->post_content ),
			'existing_references_rewritten' => false,
		);
		$result['state_hash'] = hash( 'sha256', wp_json_encode( $result ) );
		return $result;
	}

	/** @param array $input Exact managed record. @return array|WP_Error */
	public function read_managed( $input ) {
		return $this->can_read_managed( $input ) ? $this->managed_snapshot( (int) $input['id'] ) : $this->managed_error( 'managed_pattern_denied' );
	}

	/** @param array $input Native sync mutation. @return array|WP_Error */
	public function write_managed( $input ) {
		$access = new \WP_AI_Bridge\Support\Administration_Access( $this->permissions );
		$origin = $access->context();
		$lock   = \WP_AI_Bridge\Support\Admission_Lock::acquire( 'design' );
		if ( ! $lock ) {
			return $this->managed_error( 'managed_pattern_busy' );
		}
		$id        = (int) $input['id'];
		$attempted = false;
		try {
			$before = $this->managed_snapshot( $id );
			if ( ! $this->can_write_managed( $input ) || ! $access->same_context( $origin ) ) {
				return $this->managed_error( 'managed_pattern_denied' );
			}
			if ( is_wp_error( $before ) || $before['state_hash'] !== $input['expected_state_hash'] ) {
				return $this->managed_error( 'managed_pattern_conflict' );
			}
			if ( $before['sync'] === $input['sync'] ) {
				return $before + array( 'outcome' => 'unchanged' );
			}
			if ( ! $lock->is_owned() || ! in_array( $input['sync'], array( 'synced', 'unsynced', 'partial' ), true ) ) {
				return $this->managed_error( 'managed_pattern_conflict' );
			}
			$request = new \WP_REST_Request( 'POST', '/wp/v2/blocks/' . $id );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( array( 'meta' => array( 'wp_pattern_sync_status' => 'synced' === $input['sync'] ? null : $input['sync'] ) ) ) );
			$request->set_param( '_fields', 'id,wp_pattern_sync_status' );
			$attempted = true;
			$response  = Hook_Dispatch_Recovery::run(
				static function () use ( $request ) {
					return rest_do_request( $request );
				}
			);
			if ( $response->is_error() ) {
				return $response->as_error();
			}
			if ( ! $lock->is_owned() || ! $access->same_context( $origin ) || ! $this->can_write_managed( $input ) ) {
				return $this->managed_error( 'managed_pattern_unknown' );
			}
			$after = $this->managed_snapshot( $id );
			if ( is_wp_error( $after ) ) {
				return $this->managed_error( 'managed_pattern_unknown' );
			}
			$matches = $input['sync'] === $after['sync'] && $before['content_sha256'] === $after['content_sha256'];
			( new \WP_AI_Bridge\Support\Mutation_Log() )->record( 'wp-ai-bridge/managed-pattern-sync-write', 'wp_block', $id, $matches, $matches ? '' : 'managed_pattern_readback_differs' );
			return $after + array(
				'outcome'      => $matches ? 'native_readback' : 'native_readback_differs',
				'precondition' => 'observed_not_atomic_against_external_writers',
			);
		} catch ( \Throwable $error ) {
			return $this->managed_error( $attempted ? 'managed_pattern_unknown' : 'managed_pattern_unavailable' );
		} finally {
			$lock->release();
		}
	}

	/** @param string $code Fixed native outcome. @return WP_Error */
	private function managed_error( $code ) {
		return new WP_Error( $code, __( 'The exact managed pattern operation could not be verified or authorized. Inspect its current native state before repeating.', 'wp-ai-bridge' ) );
	}

	/** @return bool */
	public function can_read() {
		if ( ! $this->permissions->allowed( Settings::GROUP_SITE_READ, 'read' ) ) {
			return false;
		}
		// Match Core's block-pattern REST controller permission; do not make
		// theme/plugin editor-only registered content public to subscribers.
		if ( ! class_exists( '\WP_REST_Block_Patterns_Controller' ) ) {
			return false;
		}
		$controller = new \WP_REST_Block_Patterns_Controller();
		return true === $controller->get_items_permissions_check( new \WP_REST_Request( 'GET', '/wp/v2/block-patterns/patterns' ) );
	}

	/** @param array $input Validated request. @return array|WP_Error */
	public function read( $input ) {
		if ( ! $this->can_read() ) {
			return new WP_Error( 'registered_patterns_denied', __( 'Site Read and native pattern editor permission are required.', 'wp-ai-bridge' ) );
		}
		$site = get_current_blog_id();
		$user = get_current_user_id();
		try {
			$result = Hook_Dispatch_Recovery::run(
				function () use ( $input ) {
					return $this->read_native( $input );
				}
			);
		} catch ( \Throwable $error ) {
			return new WP_Error( 'registered_patterns_unavailable', __( 'The native pattern registry could not be read.', 'wp-ai-bridge' ) );
		}
		if ( get_current_blog_id() !== $site || get_current_user_id() !== $user || ! $this->can_read() ) {
			return new WP_Error( 'registered_patterns_denied', __( 'Site Read and native pattern editor permission are required.', 'wp-ai-bridge' ) );
		}
		return $result;
	}

	/** @param array $input Native inventory request. @return array|WP_Error */
	private function read_native( $input ) {
		$action   = $input['action'] ?? '';
		$registry = \WP_Block_Patterns_Registry::get_instance();
		if ( 'get' === $action ) {
			$name = $input['name'] ?? '';
			if ( ! is_string( $name ) || '' === $name || ! $registry->is_registered( $name ) ) {
				return new WP_Error( 'registered_pattern_not_found', __( 'The exact registered pattern was not found.', 'wp-ai-bridge' ) );
			}
			$pattern = $registry->get_registered( $name );
			return $this->detail( $pattern, $input );
		}
		if ( 'categories' === $action ) {
			$items = \WP_Block_Pattern_Categories_Registry::get_instance()->get_all_registered();
			// Only documented public category properties, not plugin-private data.
			$items = array_map(
				static function ( $item ) {
					return array_intersect_key( $item, array_flip( array( 'name', 'label', 'description' ) ) );
				},
				$items
			);
			return $this->page( $items, $input, 'categories' );
		}
		if ( 'list' !== $action ) {
			return new WP_Error( 'registered_patterns_invalid', __( 'The pattern inventory request is invalid.', 'wp-ai-bridge' ) );
		}
		$search   = $input['search'] ?? '';
		$category = $input['category'] ?? '';
		$items    = array();
		foreach ( $registry->get_all_registered() as $pattern ) {
			$item = $this->summary( $pattern );
			if ( '' !== $category && ! in_array( $category, $item['categories'] ?? array(), true ) ) {
				continue;
			}
			if ( '' !== $search && false === stripos( wp_json_encode( $item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), $search ) ) {
				continue;
			}
			$items[] = $item;
		}
		return $this->page( $items, $input, 'registered' );
	}

	/** @param array $pattern Native pattern. @return array */
	private function summary( $pattern ) {
		$fields = array( 'name', 'title', 'description', 'categories', 'keywords', 'blockTypes', 'postTypes', 'templateTypes', 'inserter', 'viewportWidth' );
		return array_intersect_key( $pattern, array_flip( $fields ) );
	}

	/** @param array $items Compact native records. @param array $input Page request. @param string $kind Fixed inventory kind. @return array|WP_Error */
	private function page( $items, $input, $kind ) {
		usort(
			$items,
			static function ( $left, $right ) {
				return strcmp( $left['name'], $right['name'] );
			}
		);
		$after = $input['after_name'] ?? '';
		$limit = $input['limit'] ?? 20;
		$page  = array(
			'kind'       => $kind,
			'total'      => count( $items ),
			'items'      => array(),
			'next_after' => $after,
			'complete'   => true,
		);
		foreach ( $items as $item ) {
			if ( strcmp( $item['name'], $after ) <= 0 ) {
				continue;
			}
			$next               = $page;
			$next['items'][]    = $item;
			$next['next_after'] = $item['name'];
			$next['complete']   = false;
			if ( count( $page['items'] ) >= $limit || ! Bounded_Payload::fits( $next ) ) {
				if ( ! $page['items'] ) {
					return $this->too_large();
				}
				$page['complete'] = false;
				return $page;
			}
			$page = $next;
		}
		$page['complete'] = true;
		return $page;
	}

	/** @param array $pattern Native registered record. @param array $input Exact window request. @return array|WP_Error */
	private function detail( $pattern, $input ) {
		if ( ! isset( $pattern['content'] ) || ! is_string( $pattern['content'] ) ) {
			return new WP_Error( 'registered_patterns_unavailable', __( 'The native pattern registry could not be read.', 'wp-ai-bridge' ) );
		}
		$content = $pattern['content'];
		$hash    = hash( 'sha256', $content );
		$offset  = $input['offset'] ?? 0;
		if ( ( $offset > 0 && ! isset( $input['expected_sha256'] ) ) || ( isset( $input['expected_sha256'] ) && $hash !== $input['expected_sha256'] ) ) {
			return new WP_Error( 'registered_pattern_changed', __( 'The pattern content identity changed or was not supplied; restart the exact read.', 'wp-ai-bridge' ) );
		}
		$result = array(
			'kind'           => 'registered',
			'pattern'        => $this->summary( $pattern ),
			'content_sha256' => $hash,
			'insertion'      => 'native_markup_copy',
		);
		$size   = Bounded_Payload::window_limit();
		while ( $size > 0 ) {
			$window = Bounded_Payload::text_window( $content, $offset, $size );
			if ( is_wp_error( $window ) ) {
				return $window;
			}
			$next = array_merge( $result, $window );
			if ( Bounded_Payload::fits( $next ) ) {
				return $next;
			}
			$size = intdiv( $size, 2 );
		}
		return $this->too_large();
	}

	/** @return WP_Error */
	private function too_large() {
		return new WP_Error( 'registered_pattern_response_too_large', __( 'The selected native pattern metadata exceeds the configured response budget.', 'wp-ai-bridge' ) );
	}
}
