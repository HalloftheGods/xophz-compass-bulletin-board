<?php
/**
 * Forum signatures: a short line each member writes once and the forum shows under their posts.
 *
 * Stored as the `hall_signature` user meta. Members edit their own through core
 * POST wp/v2/users/me { meta: { hall_signature } }. Topics and comments carry the author's
 * signature as an `author_signature` REST field, so a thread needs no extra request per author.
 * A signature is plain text: tags are stripped, it keeps at most two lines and MAX_LENGTH
 * characters, and the app turns bare http(s) links into anchors when it renders.
 *
 * @package Xophz_Compass_Bulletin_Board
 */

class Xophz_Compass_Bulletin_Board_Signatures {

	const META_KEY   = 'hall_signature';
	const FIELD      = 'author_signature';
	const MAX_LENGTH = 200;
	const MAX_LINES  = 2;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_meta' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_fields' ) );
	}

	public static function register_meta() {
		register_meta(
			'user',
			self::META_KEY,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'show_in_rest'      => true,
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'auth_callback'     => array( __CLASS__, 'can_edit' ),
			)
		);
	}

	/** Only someone who may edit that user, which includes the member themself. */
	public static function can_edit( $allowed, $meta_key, $user_id ) {
		return current_user_can( 'edit_user', (int) $user_id );
	}

	/** Plain text, at most two non-empty lines and MAX_LENGTH characters. */
	public static function sanitize( $value ): string {
		$text  = wp_strip_all_tags( (string) $value );
		$lines = preg_split( '/\R/u', $text );
		$lines = array_values( array_filter( array_map( 'trim', is_array( $lines ) ? $lines : array() ), 'strlen' ) );
		$lines = array_map(
			static function ( $line ) {
				return preg_replace( '/[ \t]+/u', ' ', $line );
			},
			array_slice( $lines, 0, self::MAX_LINES )
		);
		return mb_substr( implode( "\n", $lines ), 0, self::MAX_LENGTH );
	}

	public static function for_user( int $user_id ): string {
		return $user_id > 0 ? (string) get_user_meta( $user_id, self::META_KEY, true ) : '';
	}

	public static function register_rest_fields() {
		$schema = array(
			'description' => 'The author\'s forum signature, plain text.',
			'type'        => 'string',
			'context'     => array( 'view', 'edit', 'embed' ),
			'readonly'    => true,
		);
		register_rest_field(
			'comment',
			self::FIELD,
			array(
				'get_callback' => static function ( $comment ) {
					return self::for_user( (int) ( $comment['author'] ?? 0 ) );
				},
				'schema'       => $schema,
			)
		);
		register_rest_field(
			Xophz_Compass_Bulletin_Board_CPT::POST_TYPE,
			self::FIELD,
			array(
				'get_callback' => static function ( $post ) {
					return self::for_user( (int) ( $post['author'] ?? 0 ) );
				},
				'schema'       => $schema,
			)
		);
	}
}
