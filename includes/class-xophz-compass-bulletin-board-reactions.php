<?php

/**
 * Bulletin Board Reactions
 *
 * One-tap emoji reactions on forum topics and their replies. Each reaction is one meta row
 * (`_xophz_reaction` = "<user id>:<key>") on the topic post or the reply comment, so a toggle is a single
 * add or delete and two members reacting at once never overwrite each other. The Global Pulse counts a
 * topic's upvotes from these rows (see `total_for_topic()`), so there is no stored total to drift.
 *
 * REST:
 *   - `reactions` field on `cafeteria_topic` posts and on their comments: `{ counts: {key: n}, mine: [key] }`
 *   - `POST /xophz-bulletin-board/v1/reactions` `{ target: "topic"|"reply", id, reaction }` toggles the
 *     current member's reaction and answers with the new `{ counts, mine }`.
 *
 * @package    Xophz_Compass_Bulletin_Board
 * @subpackage Xophz_Compass_Bulletin_Board/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Xophz_Compass_Bulletin_Board_Reactions {

	const POST_TYPE = 'cafeteria_topic';
	const META_KEY  = '_xophz_reaction';

	/** The reactions members can pick, in display order. Keep in step with REACTIONS in packages/forum. */
	const DEFAULT_KEYS = array( 'like', 'love', 'haha', 'wow', 'fire', 'cheer' );

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest' ) );
	}

	/**
	 * The allowed reaction keys.
	 *
	 * @return string[]
	 */
	public static function allowed_keys() {
		$keys = apply_filters( 'xophz_bb_reaction_keys', self::DEFAULT_KEYS );
		return array_values( array_filter( array_map( 'sanitize_key', (array) $keys ) ) );
	}

	public static function register_rest() {
		register_rest_field( self::POST_TYPE, 'reactions', array(
			'get_callback' => array( __CLASS__, 'topic_field' ),
			'schema'       => null,
		) );

		register_rest_field( 'comment', 'reactions', array(
			'get_callback' => array( __CLASS__, 'comment_field' ),
			'schema'       => null,
		) );

		register_rest_route( 'xophz-bulletin-board/v1', '/reactions', array(
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'toggle' ),
				'permission_callback' => function () {
					return is_user_logged_in();
				},
				'args'                => array(
					'target'   => array(
						'required' => true,
						'type'     => 'string',
						'enum'     => array( 'topic', 'reply' ),
					),
					'id'       => array(
						'required' => true,
						'type'     => 'integer',
						'minimum'  => 1,
					),
					'reaction' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			),
		) );
	}

	public static function topic_field( $post ) {
		$post_id = is_array( $post ) ? (int) $post['id'] : (int) $post->ID;
		return self::summarize( get_post_meta( $post_id, self::META_KEY ) );
	}

	public static function comment_field( $comment ) {
		$comment_id = is_array( $comment ) ? (int) $comment['id'] : (int) $comment->comment_ID;
		$post_id    = is_array( $comment ) ? (int) $comment['post'] : (int) $comment->comment_post_ID;
		$is_forum   = self::POST_TYPE === get_post_type( $post_id );
		if ( ! $is_forum ) {
			return null;
		}
		return self::summarize( get_comment_meta( $comment_id, self::META_KEY ) );
	}

	/**
	 * Turns stored "<user id>:<key>" rows into counts and the current member's picks.
	 *
	 * @param array $rows Meta values.
	 * @return array{counts: object, mine: string[]}
	 */
	public static function summarize( $rows ) {
		$allowed = self::allowed_keys();
		$user_id = get_current_user_id();
		$counts  = array();
		$mine    = array();

		// A member double-firing the same toggle from two tabs can leave a duplicate row; count it once.
		foreach ( array_unique( array_map( 'strval', (array) $rows ) ) as $row ) {
			$parts = explode( ':', (string) $row, 2 );
			if ( 2 !== count( $parts ) ) {
				continue;
			}
			$owner = (int) $parts[0];
			$key   = $parts[1];
			if ( ! in_array( $key, $allowed, true ) ) {
				continue;
			}
			$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
			$is_mine        = $user_id > 0 && $owner === $user_id;
			if ( $is_mine ) {
				$mine[] = $key;
			}
		}

		return array(
			// An object so an empty set encodes as {} rather than [].
			'counts' => (object) $counts,
			'mine'   => array_values( array_unique( $mine ) ),
		);
	}

	public static function toggle( WP_REST_Request $request ) {
		$target   = $request->get_param( 'target' );
		$id       = (int) $request->get_param( 'id' );
		$reaction = (string) $request->get_param( 'reaction' );
		$user_id  = get_current_user_id();

		if ( ! in_array( $reaction, self::allowed_keys(), true ) ) {
			return new WP_Error( 'invalid_reaction', 'That reaction is not available.', array( 'status' => 400 ) );
		}

		$topic_id = 'reply' === $target ? self::reply_topic_id( $id ) : $id;
		if ( ! self::is_open_topic( $topic_id ) ) {
			return new WP_Error( 'not_found', 'That post could not be found.', array( 'status' => 404 ) );
		}

		$value   = $user_id . ':' . $reaction;
		$is_post = 'topic' === $target;
		$rows    = $is_post ? get_post_meta( $id, self::META_KEY ) : get_comment_meta( $id, self::META_KEY );
		$had     = in_array( $value, (array) $rows, true );

		// Removing deletes every matching row, which also clears any duplicate left by a concurrent add.
		if ( $had ) {
			$written = $is_post ? delete_post_meta( $id, self::META_KEY, $value ) : delete_comment_meta( $id, self::META_KEY, $value );
		} else {
			$written = $is_post ? add_post_meta( $id, self::META_KEY, $value ) : add_comment_meta( $id, self::META_KEY, $value );
		}

		$rows = $is_post ? get_post_meta( $id, self::META_KEY ) : get_comment_meta( $id, self::META_KEY );
		// A meta filter can short-circuit the write and still report success, so check what was stored.
		$has_now = in_array( $value, (array) $rows, true );
		if ( false === $written || $has_now === $had ) {
			return new WP_Error( 'reaction_not_saved', 'Your reaction could not be saved. Try again.', array( 'status' => 500 ) );
		}

		$summary = self::summarize( $rows );

		/**
		 * Fires after a member adds or removes a reaction.
		 *
		 * @param string $target   "topic" or "reply".
		 * @param int    $id       Topic post id or reply comment id.
		 * @param string $reaction Reaction key.
		 * @param bool   $added    True when added, false when removed.
		 * @param int    $user_id  The member.
		 */
		do_action( 'xophz_bb_reaction_toggled', $target, $id, $reaction, ! $had, $user_id );

		return rest_ensure_response( $summary );
	}

	/** How many reactions a topic has in all, counted from its rows. The Global Pulse reports it as upvotes. */
	public static function total_for_topic( $post_id ) {
		$summary = self::summarize( get_post_meta( (int) $post_id, self::META_KEY ) );
		return (int) array_sum( (array) $summary['counts'] );
	}

	/** The topic a reply belongs to, or 0 when the reply is missing or not approved. */
	private static function reply_topic_id( $comment_id ) {
		$comment = get_comment( $comment_id );
		$is_live = $comment && '1' === (string) $comment->comment_approved;
		return $is_live ? (int) $comment->comment_post_ID : 0;
	}

	private static function is_open_topic( $post_id ) {
		$post = $post_id ? get_post( $post_id ) : null;
		return $post && self::POST_TYPE === $post->post_type && 'publish' === $post->post_status;
	}
}
