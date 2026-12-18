<?php
/**
 * Bulletin Board Discord Bot REST Bridge & Account Link Handler
 *
 * Exposes shared-secret authenticated REST endpoints for the external
 * Cloudflare Worker Discord bot (on-demand sync, board listing, topic
 * creation, and one-time Discord-to-WordPress account linking).
 *
 * @package    Xophz_Compass_Bulletin_Board
 * @subpackage Xophz_Compass_Bulletin_Board/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Xophz_Compass_Bulletin_Board_Discord_REST {

	const NAMESPACE      = 'xophz-bulletin-board/v1';
	const LINK_QUERY_VAR = 'hog_discord_link';
	const LINK_TTL       = 900;

	/**
	 * Register REST routes and front-end account-linking redirect handler.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle_link_redirect' ) );
	}

	/**
	 * Register bot-authenticated Discord bridge routes.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NAMESPACE,
			'/discord/sync',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_sync' ),
				'permission_callback' => array( __CLASS__, 'verify_bot_secret' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/discord/boards',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle_list_boards' ),
				'permission_callback' => array( __CLASS__, 'verify_bot_secret' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/discord/topic',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_create_topic' ),
				'permission_callback' => array( __CLASS__, 'verify_bot_secret' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/discord/link-token',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_create_link_token' ),
				'permission_callback' => array( __CLASS__, 'verify_bot_secret' ),
			)
		);
	}

	/**
	 * Verify shared secret via X-HOG-Bot-Secret header using constant-time comparison.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return true|WP_Error
	 */
	public static function verify_bot_secret( WP_REST_Request $request ) {
		$expected = Xophz_Compass_Bulletin_Board_Discord_Connectors::get_bot_secret();
		if ( '' === $expected ) {
			return new WP_Error(
				'hog_discord_unconfigured',
				'Discord bot shared secret is not configured.',
				array( 'status' => 503 )
			);
		}

		$provided = (string) $request->get_header( 'x-hog-bot-secret' );
		if ( '' === $provided || ! hash_equals( $expected, $provided ) ) {
			return new WP_Error(
				'hog_discord_unauthorized',
				'Invalid Discord bot secret.',
				array( 'status' => 401 )
			);
		}

		return true;
	}

	/**
	 * Trigger an immediate bidirectional Discord forum poll.
	 *
	 * @return WP_REST_Response
	 */
	public static function handle_sync() {
		Xophz_Compass_Bulletin_Board_Discord_Sync::poll_all_boards();

		return rest_ensure_response(
			array(
				'ok'        => true,
				'synced_at' => gmdate( 'c' ),
			)
		);
	}

	/**
	 * Return available Bulletin Board boards for Discord command discovery.
	 *
	 * @return WP_REST_Response
	 */
	public static function handle_list_boards() {
		$terms = get_terms(
			array(
				'taxonomy'   => Xophz_Compass_Bulletin_Board_REST::TAXONOMY,
				'hide_empty' => false,
			)
		);

		if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
			return rest_ensure_response( array( 'boards' => array() ) );
		}

		$boards = array();
		foreach ( $terms as $term ) {
			$boards[] = array(
				'id'                 => (int) $term->term_id,
				'slug'               => (string) $term->slug,
				'name'               => (string) $term->name,
				'count'              => (int) $term->count,
				'discord_channel_id' => (string) get_term_meta(
					$term->term_id,
					Xophz_Compass_Bulletin_Board_Discord_Sync::CHANNEL_META,
					true
				),
			);
		}

		return rest_ensure_response( array( 'boards' => $boards ) );
	}

	/**
	 * Create a Bulletin Board topic authored from Discord.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_create_topic( WP_REST_Request $request ) {
		$title   = sanitize_text_field( (string) $request->get_param( 'title' ) );
		$content = wp_kses_post( (string) $request->get_param( 'content' ) );

		if ( '' === $title || '' === trim( wp_strip_all_tags( $content ) ) ) {
			return new WP_Error(
				'hog_discord_invalid_topic',
				'Both title and content are required.',
				array( 'status' => 400 )
			);
		}

		$discord_user_id  = Xophz_Compass_Bulletin_Board_Discord_Sync::sanitize_snowflake(
			(string) $request->get_param( 'discord_user_id' )
		);
		$discord_username = sanitize_text_field( (string) $request->get_param( 'discord_username' ) );
		$board_slug       = sanitize_title( (string) $request->get_param( 'board' ) );

		$wp_user_id = '' !== $discord_user_id
			? Xophz_Compass_Bulletin_Board_Discord_Sync::find_wp_user_by_discord_id( $discord_user_id )
			: 0;

		$post_id = wp_insert_post(
			array(
				'post_type'    => Xophz_Compass_Bulletin_Board_REST::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => $content,
				'post_author'  => $wp_user_id,
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		if ( 0 === $wp_user_id && '' !== $discord_username ) {
			update_post_meta(
				$post_id,
				Xophz_Compass_Bulletin_Board_Discord_Sync::GUEST_AUTHOR_META,
				$discord_username
			);
		}

		$assigned_board = self::assign_topic_board( $post_id, $board_slug );

		return rest_ensure_response(
			array(
				'ok'     => true,
				'id'     => (int) $post_id,
				'title'  => $title,
				'url'    => (string) get_permalink( $post_id ),
				'board'  => $assigned_board,
				'linked' => $wp_user_id > 0,
			)
		);
	}

	/**
	 * Issue a one-time URL that links a Discord snowflake to the signed-in WP user.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_create_link_token( WP_REST_Request $request ) {
		$discord_user_id = Xophz_Compass_Bulletin_Board_Discord_Sync::sanitize_snowflake(
			(string) $request->get_param( 'discord_user_id' )
		);

		if ( '' === $discord_user_id ) {
			return new WP_Error(
				'hog_discord_invalid_user',
				'A valid Discord user ID is required.',
				array( 'status' => 400 )
			);
		}

		$token = bin2hex( random_bytes( 24 ) );
		$key   = self::transient_key( $token );

		set_transient(
			$key,
			array(
				'discord_user_id'  => $discord_user_id,
				'discord_username' => sanitize_text_field( (string) $request->get_param( 'discord_username' ) ),
			),
			self::LINK_TTL
		);

		$link_url = add_query_arg( self::LINK_QUERY_VAR, $token, home_url( '/' ) );

		return rest_ensure_response(
			array(
				'ok'         => true,
				'url'        => $link_url,
				'expires_in' => self::LINK_TTL,
			)
		);
	}

	/**
	 * Complete Discord account linking when a user visits their one-time link URL.
	 */
	public static function handle_link_redirect() {
		if ( ! isset( $_GET[ self::LINK_QUERY_VAR ] ) ) {
			return;
		}

		$raw_token = sanitize_text_field( wp_unslash( $_GET[ self::LINK_QUERY_VAR ] ) );
		if ( ! preg_match( '/^[a-f0-9]{48}$/', $raw_token ) ) {
			wp_die( 'Invalid or malformed Discord link token.', 'Hall of the Gods', array( 'response' => 400 ) );
		}

		if ( ! is_user_logged_in() ) {
			$return_url = add_query_arg( self::LINK_QUERY_VAR, $raw_token, home_url( '/' ) );
			wp_safe_redirect( wp_login_url( $return_url ) );
			exit;
		}

		$key     = self::transient_key( $raw_token );
		$payload = get_transient( $key );
		if ( ! is_array( $payload ) || empty( $payload['discord_user_id'] ) ) {
			wp_die( 'This Discord link token has expired or was already used. Run /link again in Discord.', 'Hall of the Gods', array( 'response' => 410 ) );
		}

		delete_transient( $key );

		$user_id = get_current_user_id();
		update_user_meta(
			$user_id,
			Xophz_Compass_Bulletin_Board_Discord_Sync::DISCORD_USER_META,
			(string) $payload['discord_user_id']
		);

		wp_safe_redirect( add_query_arg( 'hog_discord_linked', '1', home_url( '/' ) ) );
		exit;
	}

	/**
	 * Resolve and assign a board taxonomy term to a newly created topic.
	 *
	 * @param int    $post_id    Topic post ID.
	 * @param string $board_slug Optional requested board slug.
	 * @return string Assigned board name or empty string.
	 */
	private static function assign_topic_board( $post_id, $board_slug ) {
		$taxonomy = Xophz_Compass_Bulletin_Board_REST::TAXONOMY;
		$term     = '' !== $board_slug ? get_term_by( 'slug', $board_slug, $taxonomy ) : false;

		if ( ! $term ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'number'     => 1,
				)
			);
			$term  = ( ! is_wp_error( $terms ) && ! empty( $terms ) ) ? $terms[0] : false;
		}

		if ( $term && ! is_wp_error( $term ) ) {
			wp_set_object_terms( $post_id, array( (int) $term->term_id ), $taxonomy );
			return (string) $term->name;
		}

		return '';
	}

	/**
	 * Build a hashed transient key for a link token.
	 *
	 * @param string $token Raw hex token.
	 * @return string
	 */
	private static function transient_key( $token ) {
		return 'hog_dlink_' . substr( hash( 'sha256', $token ), 0, 32 );
	}
}
