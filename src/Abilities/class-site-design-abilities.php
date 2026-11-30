<?php
/**
 * Native Site Editor inspection, without another template or style store.
 *
 * @package WP_AI_Bridge
 */

namespace WP_AI_Bridge\Abilities;

use WP_AI_Bridge\Support\Administration_Access;
use WP_AI_Bridge\Support\Admission_Lock;
use WP_AI_Bridge\Support\Mutation_Log;
use WP_AI_Bridge\Support\Bounded_Payload;
use WP_AI_Bridge\Support\Hook_Dispatch_Recovery;
use WP_AI_Bridge\Support\Permissions;
use WP_AI_Bridge\Support\Settings;
use WP_Error;

/** Native template identities and theme.json origin inspection. */
final class Site_Design_Abilities {
	/** @var Permissions */
	private $permissions;
	/** @var Administration_Access */
	private $access;
	/** @var Mutation_Log */
	private $log;

	/** @param Permissions $permissions Existing Bridge grants. */
	public function __construct( Permissions $permissions, Mutation_Log $log ) {
		$this->permissions = $permissions;
		$this->log         = $log;
		$this->access      = new Administration_Access( $permissions );
	}

	/** @return array<int,object> Actual registered abilities. */
	public function register() {
		$window     = array(
			'offset'          => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'expected_sha256' => array(
				'type'    => 'string',
				'pattern' => '^[0-9a-f]{64}$',
			),
		);
		$page       = array(
			'after_id' => array( 'type' => 'string' ),
			'limit'    => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
		$registered = array();

		$registered[] = wp_register_ability(
			'wp-ai-bridge/design-templates-read',
			array(
				'label'               => __( 'Read Site Editor Templates', 'wp-ai-bridge' ),
				'description'         => __( 'List Site Editor block templates or template parts (such as shared headers/footers), or get exact markup by theme//slug ID. Select native, stored or fallback; retain state_hash for changes. Continue lists with next_after as after_id, byte windows with offset=next_offset and expected_sha256=content_sha256.', 'wp-ai-bridge' ),
				'category'            => Registrar::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array_merge(
						array(
							'kind'   => array(
								'type' => 'string',
								'enum' => array( 'template', 'template_part' ),
							),
							'action' => array(
								'type' => 'string',
								'enum' => array( 'list', 'get' ),
							),
							'id'     => array( 'type' => 'string' ),
							'view'   => array(
								'type' => 'string',
								'enum' => array( 'native', 'stored', 'fallback' ),
							),
						),
						$page,
						$window
					),
					'required'             => array( 'kind', 'action' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => array( $this, 'can_read' ),
				'execute_callback'    => array( $this, 'templates_read' ),
				'meta'                => $this->meta(),
			)
		);

		$registered[]      = wp_register_ability(
			'wp-ai-bridge/global-styles-read',
			array(
				'label'               => __( 'Read Native Global Styles', 'wp-ai-bridge' ),
				'description'         => __( 'Read active-theme Global Styles: theme defaults, effective merged styles, stored user overrides or variations. Use view=stored for state_hash and complete JSON before edits; no user record is created. List variations before reading variation_id. Continue byte windows with offset=next_offset and expected_sha256=content_sha256.', 'wp-ai-bridge' ),
				'category'            => Registrar::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array_merge(
						array(
							'view'         => array(
								'type' => 'string',
								'enum' => array( 'theme', 'effective', 'stored', 'variations', 'variation' ),
							),
							'stylesheet'   => array( 'type' => 'string' ),
							'variation_id' => array( 'type' => 'string' ),
						),
						$page,
						$window
					),
					'required'             => array( 'view' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => array( $this, 'can_read' ),
				'execute_callback'    => array( $this, 'styles_read' ),
				'meta'                => $this->meta(),
			)
		);
		$template_identity = array(
			'kind'                => array(
				'type' => 'string',
				'enum' => array( 'template', 'template_part' ),
			),
			'id'                  => array(
				'type'      => 'string',
				'minLength' => 1,
			),
			'expected_state_hash' => array(
				'type'    => 'string',
				'pattern' => '^[0-9a-f]{64}$',
			),
		);

		$registered[] = wp_register_ability(
			'wp-ai-bridge/design-templates-upsert',
			array(
				'label'               => __( 'Create or Update Native Templates', 'wp-ai-bridge' ),
				'description'         => __( 'Create or customize a Site Editor template or template part; shared changes affect all pages using it. Create uses a new active-theme theme//slug ID and content, without expected_state_hash. Update uses an exact ID and state_hash from design-templates-read as expected_state_hash; supply changed fields only. area is for template parts.', 'wp-ai-bridge' ),
				'category'            => Registrar::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array_merge(
						$template_identity,
						array(
							'action'      => array(
								'type' => 'string',
								'enum' => array( 'create', 'update' ),
							),
							'content'     => array( 'type' => 'string' ),
							'title'       => array( 'type' => 'string' ),
							'description' => array( 'type' => 'string' ),
							'area'        => array( 'type' => 'string' ),
						)
					),
					'required'             => array( 'kind', 'id', 'action' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => array( $this, 'can_write_template' ),
				'execute_callback'    => array( $this, 'template_upsert' ),
				'meta'                => $this->meta( false ),
			)
		);

		$registered[] = wp_register_ability(
			'wp-ai-bridge/design-templates-delete',
			array(
				'label'               => __( 'Reset or Remove Native Templates', 'wp-ai-bridge' ),
				'description'         => __( 'Reset a customized template/part to its native fallback, or trash/delete a custom-only record; never deletes theme files. Get exact ID and current state_hash from design-templates-read, pass it as expected_state_hash. Shared template changes can affect many pages.', 'wp-ai-bridge' ),
				'category'            => Registrar::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array_merge(
						$template_identity,
						array(
							'action' => array(
								'type' => 'string',
								'enum' => array( 'reset', 'trash', 'delete' ),
							),
						)
					),
					'required'             => array( 'kind', 'id', 'action', 'expected_state_hash' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => array( $this, 'can_delete_template' ),
				'execute_callback'    => array( $this, 'template_delete' ),
				'meta'                => $this->meta( false, true ),
			)
		);

		$registered[] = wp_register_ability(
			'wp-ai-bridge/global-styles-update',
			array(
				'label'               => __( 'Update Native Global Styles', 'wp-ai-bridge' ),
				'description'         => __( 'Update active-theme user Global Styles, not Additional CSS. Read all stored JSON via global-styles-read (view=stored); pass stylesheet and state_hash as expected_state_hash. Each supplied styles/settings section is replaced in full, not deep-merged; omitted sections stay unchanged. Reset both by omitting sections.', 'wp-ai-bridge' ),
				'category'            => Registrar::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'stylesheet'          => array( 'type' => 'string' ),
						'action'              => array(
							'type' => 'string',
							'enum' => array( 'update', 'reset' ),
						),
						'styles'              => array( 'type' => 'object' ),
						'settings'            => array( 'type' => 'object' ),
						'expected_state_hash' => array(
							'type'    => 'string',
							'pattern' => '^[0-9a-f]{64}$',
						),
					),
					'required'             => array( 'stylesheet', 'action', 'expected_state_hash' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => array( $this, 'can_write_styles' ),
				'execute_callback'    => array( $this, 'styles_update' ),
				'meta'                => $this->meta( false ),
			)
		);
		return array_values( array_filter( $registered, 'is_object' ) );
	}

	/** @return bool */
	public function can_read() {
		return $this->permissions->allowed( Settings::GROUP_SITE_READ, 'read' );
	}

	/** @param array $input Validated request. @return array|WP_Error */
	public function templates_read( $input ) {
		return $this->read_in_context(
			function () use ( $input ) {
				$type       = 'template_part' === $input['kind'] ? 'wp_template_part' : 'wp_template';
				$controller = new \WP_REST_Templates_Controller( $type );
				$request    = new \WP_REST_Request( 'GET' );
				$permission = 'list' === $input['action'] ? $controller->get_items_permissions_check( $request ) : $controller->get_item_permissions_check( $request );
				if ( true !== $permission ) {
						return is_wp_error( $permission ) ? $permission : $this->denied();
				}
				if ( 'list' === $input['action'] ) {
					$items = array();
					foreach ( get_block_templates( array(), $type ) as $template ) {
						$items[] = $this->template_summary( $template );
					}
					return $this->page(
						$items,
						$input,
						array(
							'kind'       => $input['kind'],
							'stylesheet' => get_stylesheet(),
						)
					);
				}
				$id       = $input['id'] ?? '';
				$view     = $input['view'] ?? 'native';
				$template = 'fallback' === $view ? get_block_file_template( $id, $type ) : get_block_template( $id, $type );
				if ( ! $template || $template->id !== $id || $type !== $template->type ) {
					return $this->not_found();
				}
				$snapshot = $this->template_snapshot( $template );
				if ( is_wp_error( $snapshot ) ) {
					return $snapshot;
				}
				if ( 'stored' === $view && ! isset( $snapshot['stored'] ) ) {
					return $this->not_found();
				}
				return $this->window( 'stored' === $view ? $snapshot['stored'] : $snapshot['native'], array_merge( $snapshot['identity'], array( 'view' => $view ) ), $input );
			}
		);
	}

	/** @param object $template Exact Core template. @return array|WP_Error */
	private function template_snapshot( $template ) {
		$summary                        = $this->template_summary( $template );
		$native                         = (string) $template->content;
		$summary['stored_sha256']       = '';
		$summary['stored_modified_gmt'] = '';
		$stored                         = null;
		if ( 'custom' === $template->source ) {
			$post = get_post( (int) $template->wp_id );
			if ( ! $post || $template->type !== $post->post_type || ! current_user_can( 'edit_post', $post->ID ) ) {
				return $this->denied();
			}
			$stored                         = (string) $post->post_content;
			$summary['stored_sha256']       = hash( 'sha256', $stored );
			$summary['stored_modified_gmt'] = (string) $post->post_modified_gmt;
		}
		$summary['native_sha256'] = hash( 'sha256', $native );
		$summary['state_hash']    = hash( 'sha256', wp_json_encode( $summary ) );
		return array(
			'identity' => $summary,
			'stored'   => $stored,
			'native'   => $native,
		);
	}

	/** @param object $template Core WP_Block_Template. @return array */
	private function template_summary( $template ) {
		return array(
			'id'             => (string) $template->id,
			'theme'          => (string) $template->theme,
			'slug'           => (string) $template->slug,
			'type'           => (string) $template->type,
			'source'         => (string) $template->source,
			'origin'         => (string) ( $template->origin ?? '' ),
			'status'         => (string) $template->status,
			'title'          => (string) $template->title,
			'description'    => (string) $template->description,
			'area'           => (string) ( $template->area ?? '' ),
			'wp_id'          => (int) $template->wp_id,
			'has_theme_file' => (bool) $template->has_theme_file,
			'modified'       => (string) ( $template->modified ?? '' ),
		);
	}

	/** @param array $input Validated request. @return array|WP_Error */
	public function styles_read( $input ) {
		return $this->read_in_context(
			function () use ( $input ) {
				$stylesheet = $input['stylesheet'] ?? get_stylesheet();
				if ( get_stylesheet() !== $stylesheet ) {
						return $this->not_found();
				}
				$controller = new \WP_REST_Global_Styles_Controller();
				$request    = new \WP_REST_Request( 'GET' );
				$request->set_param( 'stylesheet', $stylesheet );
				$permission = $controller->get_theme_item_permissions_check( $request );
				if ( true !== $permission ) {
					return is_wp_error( $permission ) ? $permission : $this->denied();
				}
				$view = $input['view'];
				$base = array(
					'stylesheet' => $stylesheet,
					'view'       => $view,
				);
				if ( 'stored' === $view ) {
					$stored = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), false );
					$id     = (int) ( $stored['ID'] ?? 0 );
					if ( $id ) {
						$request->set_param( 'id', $id );
						$request->set_param( 'context', 'edit' );
						$permission = $controller->get_item_permissions_check( $request );
						if ( true !== $permission ) {
							return is_wp_error( $permission ) ? $permission : $this->denied();
						}
					} elseif ( ! current_user_can( 'edit_theme_options' ) ) {
						return $this->denied();
					}
					$snapshot = $this->styles_snapshot( $stylesheet, $stored );
					return $this->window( $snapshot['content'], array_merge( $base, $snapshot['identity'] ), $input );
				}
				if ( 'variations' === $view || 'variation' === $view ) {
						$variations = \WP_Theme_JSON_Resolver::get_style_variations();
						$items      = array();
					foreach ( $variations as $index => $variation ) {
						$json = wp_json_encode( $variation );
						if ( ! is_string( $json ) ) {
								return $this->unavailable();
						}
						$id = hash( 'sha256', $json ) . ':' . $index;
						if ( 'variation' === $view && ( $input['variation_id'] ?? '' ) === $id ) {
							return $this->window( $json, array_merge( $base, array( 'variation_id' => $id ) ), $input );
						}
						$items[] = array(
							'id'          => $id,
							'title'       => (string) ( $variation['title'] ?? '' ),
							'total_bytes' => strlen( $json ),
						);
					}
					return 'variations' === $view ? $this->page( array_values( $items ), $input, $base ) : $this->not_found();
				}
				$origin = 'theme' === $view ? 'theme' : 'custom';
				$data   = \WP_Theme_JSON_Resolver::get_merged_data( $origin )->get_raw_data();
				$json   = wp_json_encode( $data );
				return is_string( $json ) ? $this->window( $json, $base, $input ) : $this->unavailable();
			}
		);
	}

	/** @param string $stylesheet Active stylesheet. @param array $stored Native user record. @return array */
	private function styles_snapshot( $stylesheet, $stored ) {
		$id       = (int) ( $stored['ID'] ?? 0 );
		$content  = $id ? (string) $stored['post_content'] : '';
		$modified = (string) ( $stored['post_modified_gmt'] ?? '' );
		return array(
			'identity' => array(
				'stylesheet'     => $stylesheet,
				'wp_id'          => $id,
				'exists'         => $id > 0,
				'modified_gmt'   => $modified,
				'state_hash'     => hash( 'sha256', wp_json_encode( array( $stylesheet, $id, $modified, $content ) ) ),
				'content_sha256' => hash( 'sha256', $content ),
			),
			'content'  => $content,
		);
	}

	/** @return bool */
	public function can_write_template() {
		return $this->permissions->allowed_all( array( array( Settings::GROUP_BUILDER_WRITE, 'edit_theme_options' ), array( Settings::GROUP_LIVE_CONTENT, 'edit_theme_options' ) ) );
	}

	/** @return bool */
	public function can_delete_template() {
		return $this->can_write_template() && $this->permissions->allowed( Settings::GROUP_USERS_DESTRUCTIVE, 'edit_theme_options' );
	}

	/** @return bool */
	public function can_write_styles() {
		return $this->permissions->allowed( Settings::GROUP_SITE_CONFIG, 'edit_theme_options' );
	}

	/** @param array $input Validated request. @return array|WP_Error */
	public function template_upsert( $input ) {
		return $this->mutate_template( $input, false );
	}

	/** @param array $input Validated request. @return array|WP_Error */
	public function template_delete( $input ) {
		return $this->mutate_template( $input, true );
	}

	/** @param array $input Exact native mutation. @param bool $remove Removal operation. @return array|WP_Error */
	private function mutate_template( $input, $remove ) {
		$gate    = array( $this, $remove ? 'can_delete_template' : 'can_write_template' );
		$ability = $remove ? 'wp-ai-bridge/design-templates-delete' : 'wp-ai-bridge/design-templates-upsert';
		return $this->mutate_in_context(
			$gate,
			$ability,
			function ( $ready ) use ( $input, $remove, $ability ) {
				$type  = 'template_part' === $input['kind'] ? 'wp_template_part' : 'wp_template';
				$route = 'wp_template_part' === $type ? '/wp/v2/template-parts' : '/wp/v2/templates';
				$id    = $input['id'];
				$parts = explode( '//', $id, 2 );
				if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] || sanitize_title( $parts[1] ) !== $parts[1] ) {
					return $this->invalid();
				}
				$action   = $input['action'];
				$create   = 'create' === $action;
				$template = get_block_template( $id, $type );
				if ( $create ) {
					if ( $template || isset( $input['expected_state_hash'] ) || get_stylesheet() !== $parts[0] || ! isset( $input['content'] ) ) {
						return $this->conflict();
					}
				} else {
					if ( ! $template || $id !== $template->id || $type !== $template->type ) {
						return $this->not_found();
					}
					$before = $this->template_snapshot( $template );
					if ( is_wp_error( $before ) ) {
						return $before;
					}
					if ( ( $input['expected_state_hash'] ?? '' ) !== $before['identity']['state_hash'] ) {
						return $this->conflict();
					}
				}
				$params = array();
				$method = 'POST';
				if ( $remove ) {
					if ( 'custom' !== $template->source || ! current_user_can( 'delete_post', (int) $template->wp_id ) ) {
						return $this->denied();
					}
					$fallback = get_block_file_template( $id, $type );
					if ( ( 'reset' === $action ) !== ( $fallback && $id === $fallback->id ) ) {
						return $this->invalid();
					}
					$method          = 'DELETE';
					$params['force'] = 'trash' !== $action;
				} else {
					$params = array_intersect_key( $input, array_flip( array( 'content', 'title', 'description', 'area' ) ) );
					if ( ! $params || ( isset( $params['area'] ) && 'wp_template_part' !== $type ) ) {
						return $this->invalid();
					}
					if ( $create ) {
						$params['slug']  = $parts[1];
						$params['theme'] = $parts[0];
					}
				}
				if ( ! $create ) {
					$route .= '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $parts[0] ) ) ) . '//' . $parts[1];
				}
				if ( ! $ready() ) {
					return $this->denied();
				}
				$old_id = $template ? (int) $template->wp_id : 0;
				$result = $this->dispatch( $method, $route, $params, $remove ? 'id,wp_id,status,source,deleted' : 'id,wp_id,status,source' );
				if ( is_wp_error( $result ) ) {
					$this->log->record( $ability, $type, $old_id, false, $result->get_error_code() );
					return $result;
				}
				$after = get_block_template( $id, $type );
				if ( ! $ready() ) {
					return $this->unknown();
				}
				if ( $remove ) {
					$confirmed = 'reset' === $action ? $after && $id === $after->id && 'custom' !== $after->source && ! get_post( $old_id ) :
					( 'trash' === $action ? 'trash' === get_post_status( $old_id ) || ! get_post( $old_id ) : ! get_post( $old_id ) );
					$identity  = array(
						'id'             => $id,
						'previous_wp_id' => $old_id,
						'exists'         => (bool) $after,
						'source'         => $after ? $after->source : '',
						'status'         => $after ? $after->status : '',
					);
				} else {
					if ( ! $after || $id !== $after->id || 'custom' !== $after->source || (int) ( $result['wp_id'] ?? 0 ) !== (int) $after->wp_id ) {
						return $this->unknown();
					}
					$snapshot = $this->template_snapshot( $after );
					if ( is_wp_error( $snapshot ) ) {
						return $this->unknown();
					}
					$identity = $snapshot['identity'];
					$matches  = array();
					foreach ( array( 'content', 'title', 'description', 'area' ) as $field ) {
						if ( array_key_exists( $field, $input ) ) {
							$actual = 'content' === $field ? $snapshot['stored'] : $identity[ $field ];
							// Report normalization as a different readback, not a
							// confirmed exact request. Core owns the native area.
							$matches[ $field ] = $input[ $field ] === $actual;
						}
					}
					$confirmed                          = ! in_array( false, $matches, true );
					$identity['fields_match_requested'] = $matches;
					if ( isset( $matches['content'] ) ) {
						$identity['content_matches_requested'] = $matches['content'];
					}
				}
				$this->log->record( $ability, $type, (int) ( $identity['wp_id'] ?? $old_id ), $confirmed, $confirmed ? '' : 'site_design_readback_differs' );
				$identity['outcome']      = $confirmed ? 'native_readback' : 'native_readback_differs';
				$identity['precondition'] = 'observed_not_atomic_against_external_writers';
				return $identity;
			}
		);
	}

	/** @param array $input Exact Global Styles mutation. @return array|WP_Error */
	public function styles_update( $input ) {
		$ability = 'wp-ai-bridge/global-styles-update';
		return $this->mutate_in_context(
			array( $this, 'can_write_styles' ),
			$ability,
			function ( $ready ) use ( $input, $ability ) {
				$stylesheet = $input['stylesheet'];
				if ( get_stylesheet() !== $stylesheet || ! wp_theme_has_theme_json() ) {
					return $this->not_found();
				}
				$stored = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), false );
				$before = $this->styles_snapshot( $stylesheet, $stored );
				if ( $input['expected_state_hash'] !== $before['identity']['state_hash'] ) {
					return $this->conflict();
				}
				$reset  = 'reset' === $input['action'];
				$params = array_intersect_key( $input, array_flip( array( 'styles', 'settings' ) ) );
				if ( ( $reset && $params ) || ( ! $reset && ! $params ) ) {
					return $this->invalid();
				}
				if ( $reset ) {
					$params = array(
						'styles'   => array(),
						'settings' => array(),
					);
				}
				// Validate the Core public section schemas before creating a user
				// record; the native REST controller still owns final validation.
				$schema = ( new \WP_REST_Global_Styles_Controller() )->get_item_schema();
				foreach ( $params as $field => $value ) {
					$validation = rest_validate_value_from_schema( $value, $schema['properties'][ $field ], $field );
					if ( is_wp_error( $validation ) ) {
						return $validation;
					}
				}
				$old = json_decode( $before['content'], true );
				$old = is_array( $old ) ? $old : array();
				// Core owns global-styles sanitization. Validate the public CSS
				// boundary before a missing-record creation can have an effect.
				if ( isset( $params['styles'] ) ) {
					$styles = json_decode( wp_json_encode( $params['styles'] ), true );
					$css    = $styles['css'] ?? null;
					if ( null !== $css && ( ! is_string( $css ) || preg_match( '#</?\w+#', $css ) ) ) {
						return new WP_Error( 'rest_custom_css_illegal_markup', __( 'Markup or invalid UTF-8 is not allowed in CSS.', 'wp-ai-bridge' ) );
					}
					if ( ( $old['styles']['css'] ?? null ) !== $css && ! current_user_can( 'edit_css' ) ) {
						return $this->denied();
					}
				}
				if ( ! $ready() ) {
					return $this->denied();
				}
				$id           = $before['identity']['wp_id'];
				$created_here = ! $id;
				if ( ! $id ) {
					if ( $reset ) {
						return array_merge( $before['identity'], array( 'outcome' => 'already_default' ) );
					}
					$created = \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), true );
					$id      = (int) ( $created['ID'] ?? 0 );
					if ( ! $id || ! $ready() ) {
						return $this->unknown();
					}
				}
				try {
					$result = $this->dispatch( 'POST', '/wp/v2/global-styles/' . $id, $params, 'id' );
				} catch ( \Throwable $error ) {
					$result = $this->unknown();
				}
				if ( is_wp_error( $result ) ) {
					$this->log->record( $ability, 'wp_global_styles', $id, false, $result->get_error_code() );
					if ( ! $created_here ) {
						return $result;
					}
					// Native resolver creation is already a persisted effect.
					// Do not report the subsequent rejection as no effect, or
					// delete a native record that another writer may now use.
					if ( ! $ready() ) {
						return $this->unknown();
					}
					$observed = $this->styles_snapshot( $stylesheet, \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), false ) );
					if ( ! $ready() || $id !== $observed['identity']['wp_id'] ) {
						return $this->unknown();
					}
					return new WP_Error(
						'site_design_partial_effect',
						__( 'The native Global Styles record was created, but its update was not confirmed. Inspect the current stored record before retrying.', 'wp-ai-bridge' ),
						array_merge(
							$observed['identity'],
							array(
								'outcome'           => 'partial_or_unknown',
								'native_error_code' => $result->get_error_code(),
							)
						)
					);
				}
				$after = $this->styles_snapshot( $stylesheet, \WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), false ) );
				if ( ! $ready() || $id !== $after['identity']['wp_id'] || (int) ( $result['id'] ?? 0 ) !== $id ) {
					return $this->unknown();
				}
				$actual    = json_decode( $after['content'], true );
				$confirmed = is_array( $actual ) && ! empty( $actual['isGlobalStylesUserThemeJSON'] );
				foreach ( array( 'styles', 'settings' ) as $field ) {
					$expected  = array_key_exists( $field, $params ) ? json_decode( wp_json_encode( $params[ $field ] ), true ) : ( $old[ $field ] ?? array() );
					$confirmed = $confirmed && ( $actual[ $field ] ?? array() ) === $expected;
				}
				$this->log->record( $ability, 'wp_global_styles', $id, $confirmed, $confirmed ? '' : 'site_design_readback_differs' );
				return array_merge(
					$after['identity'],
					array(
						'outcome'                  => $confirmed ? 'native_readback' : 'native_readback_differs',
						'sections_match_requested' => $confirmed,
						'precondition'             => 'observed_not_atomic_against_external_writers',
					)
				);
			}
		);
	}

	/** @param string $method Fixed native method. @param string $route Fixed native route. @param array $params Exact fields. @param string $fields Bounded response fields. @return array|WP_Error */
	private function dispatch( $method, $route, $params, $fields ) {
		$request = new \WP_REST_Request( $method, $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$request->set_param( '_fields', $fields );
		$response = rest_do_request( $request );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( $response->is_error() ) {
			return $response->as_error();
		}
		$data = $response->get_data();
		return is_array( $data ) ? $data : $this->unknown();
	}

	/** @param callable $gate Current authority. @param string $ability Audit label. @param callable $operation Scoped native mutation. @return array|WP_Error */
	private function mutate_in_context( $gate, $ability, $operation ) {
		$origin = $this->access->context();
		$theme  = get_stylesheet();
		if ( ! call_user_func( $gate ) ) {
			return $this->denied();
		}
		$lock = Admission_Lock::acquire( 'design' );
		if ( ! $lock ) {
			return new WP_Error( 'site_design_busy', __( 'Native design mutation is busy or its admission lock is unavailable; no write was attempted.', 'wp-ai-bridge' ) );
		}
		try {
			$ready = function () use ( $gate, $origin, $theme, $lock ) {
				return $this->access->same_context( $origin ) && get_stylesheet() === $theme && call_user_func( $gate ) && $lock->is_owned() && $this->access->same_context( $origin );
			};
			if ( ! $ready() ) {
				return $this->denied();
			}
			return Hook_Dispatch_Recovery::run(
				function () use ( $ready, $operation ) {
					return $operation( $ready );
				}
			);
		} catch ( \Throwable $error ) {
			$this->log->record( $ability, 'site_design', 0, false, 'site_design_outcome_unknown' );
			return $this->unknown();
		} finally {
			$lock->release();
		}
	}

	/** @return WP_Error */
	private function conflict() {
		return new WP_Error( 'site_design_conflict', __( 'The native design state changed or does not match the requested creation; inspect it again.', 'wp-ai-bridge' ) );
	}
	/** @return WP_Error */
	private function invalid() {
		return new WP_Error( 'site_design_invalid', __( 'The native design operation does not match the selected identity or supported lifecycle.', 'wp-ai-bridge' ) );
	}
	/** @return WP_Error */
	private function unknown() {
		return new WP_Error( 'site_design_outcome_unknown', __( 'Native design changes may have occurred. Inspect the exact record before repeating.', 'wp-ai-bridge' ) );
	}

	/** @param callable $operation Native read. @return array|WP_Error */
	private function read_in_context( $operation ) {
		$origin = $this->access->context();
		$theme  = get_stylesheet();
		try {
			if ( ! $this->can_read() || ! $this->access->same_context( $origin ) ) {
				return $this->denied();
			}
			$result = Hook_Dispatch_Recovery::run( $operation );
			return $this->can_read() && $this->access->same_context( $origin ) && get_stylesheet() === $theme ? $result : $this->denied();
		} catch ( \Throwable $error ) {
			return $this->unavailable();
		}
	}

	/** @param array $items Compact records. @param array $input Request. @param array $base Response identity. @return array|WP_Error */
	private function page( $items, $input, $base ) {
		usort(
			$items,
			static function ( $a, $b ) {
				return strcmp( $a['id'], $b['id'] );
			}
		);
		$after = $input['after_id'] ?? '';
		$limit = $input['limit'] ?? 20;
		$page  = array_merge(
			$base,
			array(
				'total'      => count( $items ),
				'items'      => array(),
				'next_after' => $after,
				'complete'   => true,
			)
		);
		foreach ( $items as $item ) {
			if ( strcmp( $item['id'], $after ) <= 0 ) {
				continue;
			}
			$next               = $page;
			$next['items'][]    = $item;
			$next['next_after'] = $item['id'];
			$next['complete']   = false;
			if ( count( $page['items'] ) >= $limit || ! Bounded_Payload::fits( $next ) ) {
				if ( ! $page['items'] ) {
					return $this->oversized();
				}
				$page['complete'] = false;
				return $page;
			}
			$page = $next;
		}
		$page['complete'] = true;
		return $page;
	}

	/** @param string $content Exact native text. @param array $base Identity. @param array $input Request. @return array|WP_Error */
	private function window( $content, $base, $input ) {
		$offset = $input['offset'] ?? 0;
		$sha    = hash( 'sha256', $content );
		if ( ( $offset > 0 && ! isset( $input['expected_sha256'] ) ) || ( isset( $input['expected_sha256'] ) && $sha !== $input['expected_sha256'] ) ) {
			return new WP_Error( 'site_design_changed', __( 'The native design content changed or the continuation identity is missing.', 'wp-ai-bridge' ) );
		}
		$base['content_sha256'] = $sha;
		for ( $size = Bounded_Payload::window_limit(); $size >= 4; $size = intdiv( $size, 2 ) ) {
			$window = Bounded_Payload::text_window( $content, $offset, $size );
			if ( is_wp_error( $window ) ) {
				return $window;
			}
			$result = array_merge( $base, $window );
			if ( Bounded_Payload::fits( $result ) ) {
				return $result;
			}
		}
		return $this->oversized();
	}

	/** @return WP_Error */
	private function denied() {
		return new WP_Error( 'site_design_denied', __( 'Current Bridge read access and native Site Editor permissions are required.', 'wp-ai-bridge' ) );
	}
	/** @return WP_Error */
	private function not_found() {
		return new WP_Error( 'site_design_not_found', __( 'The exact native design record or selected origin is not available.', 'wp-ai-bridge' ) );
	}
	/** @return WP_Error */
	private function unavailable() {
		return new WP_Error( 'site_design_unavailable', __( 'The native design read could not be completed.', 'wp-ai-bridge' ) );
	}
	/** @return WP_Error */
	private function oversized() {
		return new WP_Error( 'site_design_response_too_large', __( 'The selected design metadata exceeds the configured response budget.', 'wp-ai-bridge' ) );
	}
	/** @return array */
	private function meta( $is_read = true, $destructive = false ) {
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
