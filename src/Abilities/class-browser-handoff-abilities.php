<?php
/**
 * Browser file handoff using existing private transfer leases.
 *
 * @package WP_AI_Bridge
 */

namespace WP_AI_Bridge\Abilities;

use WP_AI_Bridge\Support\Browser_Handoff;
use WP_AI_Bridge\Support\Permissions;
use WP_Error;

/** Separate stable effect classification for issue, inspect and revoke. */
final class Browser_Handoff_Abilities {
	/** @var Browser_Handoff */
	private $handoff;

	/** @param Permissions $permissions Existing Bridge grants. */
	public function __construct( Permissions $permissions ) {
		$this->handoff = new Browser_Handoff( $permissions );
	}

	/** @return array<int,object> Direct native registration results. */
	public function register() {
		$registered   = array();
		$id           = array(
			'type'    => 'string',
			'pattern' => '^[a-f0-9]{64}$',
		);
		$registered[] = wp_register_ability(
			'wp-ai-bridge/file-handoff-create',
			array(
				'label'               => __( 'Create Temporary Browser File Link', 'wp-ai-bridge' ),
				'description'         => __( 'Issue a one-use browser file link for the same signed-in WordPress user to confirm. Upload requires purpose, optionally expected_bytes/expected_sha256; private staging only. Download requires a verified transfer_id, optionally filename. Do not mix direction-specific fields. Share returned url, retain handoff_id, then inspect file-handoff-status. No OAuth credentials in the link.', 'wp-ai-bridge' ),
				'category'            => Registrar::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'direction'       => array(
							'type' => 'string',
							'enum' => array( 'upload', 'download' ),
						),
						'purpose'         => array(
							'type' => 'string',
							'enum' => array( 'media', 'text', 'wxr', 'source_plugin', 'source_theme' ),
						),
						'transfer_id'     => $id,
						'filename'        => array( 'type' => 'string' ),
						'ttl_seconds'     => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'expected_bytes'  => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'expected_sha256' => $id,
					),
					'required'             => array( 'direction' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => array( $this->handoff, 'can_mcp' ),
				'execute_callback'    => array( $this->handoff, 'issue' ),
				'meta'                => $this->meta( false ),
			)
		);
		$schema       = array(
			'type'                 => 'object',
			'properties'           => array( 'handoff_id' => $id ),
			'required'             => array( 'handoff_id' ),
			'additionalProperties' => false,
		);
		$registered[] = wp_register_ability(
			'wp-ai-bridge/file-handoff-status',
			array(
				'label'               => __( 'Read Browser File Handoff Status', 'wp-ai-bridge' ),
				'description'         => __( 'Inspect a browser handoff by handoff_id with the same issuing principal/client, including pending or recovered effects. For verified upload, use transfer_id with the matching purpose operation; staging is not publication or execution. Inspect before retrying; download_dispatched does not confirm browser receipt.', 'wp-ai-bridge' ),
				'category'            => Registrar::CATEGORY,
				'input_schema'        => $schema,
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => array( $this->handoff, 'can_mcp' ),
				'execute_callback'    => array( $this, 'status' ),
				'meta'                => $this->meta( true ),
			)
		);
		$registered[] = wp_register_ability(
			'wp-ai-bridge/file-handoff-cancel',
			array(
				'label'               => __( 'Revoke Browser File Handoff', 'wp-ai-bridge' ),
				'description'         => __( 'Revoke the browser link by handoff_id, not the underlying private transfer. Preserves verified upload receipts and already dispatched download effects; inspect file-handoff-status for outcome.', 'wp-ai-bridge' ),
				'category'            => Registrar::CATEGORY,
				'input_schema'        => $schema,
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => array( $this->handoff, 'can_mcp' ),
				'execute_callback'    => array( $this, 'cancel' ),
				'meta'                => $this->meta( false ),
			)
		);
		return array_values( array_filter( $registered, 'is_object' ) );
	}

	/** @param array $input Validated request. @return array|WP_Error */
	public function status( $input ) {
		return $this->handoff->status( $input['handoff_id'] );
	}

	/** @param array $input Validated request. @return array|WP_Error */
	public function cancel( $input ) {
		return $this->handoff->cancel( $input['handoff_id'] );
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
