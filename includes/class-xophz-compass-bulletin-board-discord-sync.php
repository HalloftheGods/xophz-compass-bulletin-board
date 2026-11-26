<?php
/**
 * Two-Way Discord Forum Sync for Xophz Bulletin Board
 *
 * Maps cafeteria_board terms (term meta `discord_channel_id`) to Discord forum
 * channels. Polls active + recently archived threads every minute via WP-Cron
 * (inbound) and mirrors new site topics/replies to Discord via Bot API and
 * channel webhooks (outbound) with strict loop prevention.
 *
 * @package    Xophz_Compass_Bulletin_Board
 * @subpackage Xophz_Compass_Bulletin_Board/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Xophz_Compass_Bulletin_Board_Discord_Sync {

	const CRON_HOOK          = 'xophz_bb_discord_sync_cron';
	const CRON_SCHEDULE      = 'xophz_bb_every_minute';
	const CHANNEL_META       = 'discord_channel_id';
	const THREAD_ID_META     = '_discord_thread_id';
	const MESSAGE_ID_META    = '_discord_message_id';
	const LAST_MSG_META      = '_discord_last_message_id';
	const GUEST_AUTHOR_META  = '_discord_author_name';
	const DISCORD_API_BASE   = 'https://discord.com/api/v10';
	const DISCORD_USER_META  = 'discord_oauth_id';

	/**
	 * Optional injected HTTP callback for deterministic testing.
	 * Signature: fn(string $url, array $args): array|WP_Error
	 *
	 * @var callable|null
	 */
	public static $http_transport = null;

	/**
	 * Register cron, admin, and outbound sync hooks.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'register_cron_schedule' ) );
		add_action( 'init', array( __CLASS__, 'ensure_cron_scheduled' ), 25 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'poll_all_boards' ) );

		add_action( 'transition_post_status', array( __CLASS__, 'on_topic_transition' ), 20, 3 );
		add_action( 'rest_after_insert_' . Xophz_Compass_Bulletin_Board_CPT::POST_TYPE, array( __CLASS__, 'on_rest_topic_insert' ), 20, 1 );
		add_action( 'set_object_terms', array( __CLASS__, 'on_topic_terms_set' ), 20, 4 );
		add_action( 'wp_insert_comment', array( __CLASS__, 'on_comment_insert' ), 20, 2 );

		add_action( 'cafeteria_board_add_form_fields', array( __CLASS__, 'render_add_channel_field' ) );
		add_action( 'cafeteria_board_edit_form_fields', array( __CLASS__, 'render_edit_channel_field' ) );
		add_action( 'created_cafeteria_board', array( __CLASS__, 'save_channel_field' ) );
		add_action( 'edited_cafeteria_board', array( __CLASS__, 'save_channel_field' ) );
	}

	/**
	 * Add a 1-minute WP-Cron interval.
	 *
	 * @param array<string, array<string, mixed>> $schedules Existing schedules.
	 * @return array<string, array<string, mixed>>
	 */
	public static function register_cron_schedule( $schedules ) {
		if ( ! isset( $schedules[ self::CRON_SCHEDULE ] ) ) {
			$schedules[ self::CRON_SCHEDULE ] = array(
				'interval' => 60,
				'display'  => __( 'Every Minute (Bulletin Board Discord Sync)', 'xophz-compass-bulletin-board' ),
			);
		}
		return $schedules;
	}

	/**
	 * Schedule the 1-minute sync event when a Discord bot token is configured.
	 */
	public static function ensure_cron_scheduled() {
		$token = Xophz_Compass_Bulletin_Board_Discord_Connectors::get_bot_token();
		if ( '' === $token ) {
			self::unschedule_cron();
			return;
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	/**
	 * Clear scheduled cron events (called on plugin deactivation/uninstall).
	 */
	public static function unschedule_cron() {
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
		}
	}

	/**
	 * Poll all mapped boards for new Discord forum threads and messages.
	 */
	public static function poll_all_boards() {
		$token = Xophz_Compass_Bulletin_Board_Discord_Connectors::get_bot_token();
		if ( '' === $token ) {
			return;
		}

		$terms = get_terms(
			array(
				'taxonomy'   => Xophz_Compass_Bulletin_Board_CPT::TAXONOMY,
				'hide_empty' => false,
				'meta_query' => array(
					array(
						'key'     => self::CHANNEL_META,
						'value'   => '',
						'compare' => '!=',
					),
				),
			)
		);

		if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
			return;
		}

		$own_webhook_id = Xophz_Compass_Bulletin_Board_Discord_Connectors::extract_webhook_id(
			Xophz_Compass_Bulletin_Board_Discord_Connectors::get_webhook_url()
		);

		foreach ( $terms as $term ) {
			$channel_id = self::sanitize_snowflake( (string) get_term_meta( $term->term_id, self::CHANNEL_META, true ) );
			if ( '' === $channel_id ) {
				continue;
			}
			self::sync_board_channel( (int) $term->term_id, $channel_id, $token, $own_webhook_id );
		}
	}

	/**
	 * Sync active and recently archived threads for one mapped Discord forum channel.
	 *
	 * @param int    $board_id       WordPress cafeteria_board term ID.
	 * @param string $channel_id     Discord forum channel snowflake ID.
	 * @param string $token          Discord bot token.
	 * @param string $own_webhook_id Our own webhook ID for loop filtering.
	 */
	public static function sync_board_channel( $board_id, $channel_id, $token, $own_webhook_id = '' ) {
		$threads = self::fetch_channel_threads( $channel_id, $token );
		foreach ( $threads as $thread ) {
			$thread_id = self::sanitize_snowflake( (string) ( $thread['id'] ?? '' ) );
			if ( '' === $thread_id ) {
				continue;
			}

			$topic_id = self::find_topic_by_thread_id( $thread_id );
			if ( 0 === $topic_id ) {
				$topic_id = self::import_discord_thread( $board_id, $thread, $token, $own_webhook_id );
			}
			if ( $topic_id > 0 ) {
				self::sync_thread_messages( $topic_id, $thread_id, $token, $own_webhook_id );
			}
		}
	}

	/**
	 * Fetch active (via channel guild) and recently archived public threads for a forum channel.
	 *
	 * @param string $channel_id Discord forum channel ID.
	 * @param string $token      Discord bot token.
	 * @return array<int, array<string, mixed>>
	 */
	private static function fetch_channel_threads( $channel_id, $token ) {
		$by_id = array();

		$channel = self::discord_get( '/channels/' . $channel_id, $token );
		$guild_id = is_array( $channel ) ? self::sanitize_snowflake( (string) ( $channel['guild_id'] ?? '' ) ) : '';

		if ( '' !== $guild_id ) {
			$active = self::discord_get( '/guilds/' . $guild_id . '/threads/active', $token );
			if ( is_array( $active ) && ! empty( $active['threads'] ) && is_array( $active['threads'] ) ) {
				foreach ( $active['threads'] as $thread ) {
					if ( is_array( $thread ) && (string) ( $thread['parent_id'] ?? '' ) === $channel_id ) {
						$by_id[ (string) ( $thread['id'] ?? '' ) ] = $thread;
					}
				}
			}
		}

		$archived = self::discord_get( '/channels/' . $channel_id . '/threads/archived/public?limit=25', $token );
		if ( is_array( $archived ) && ! empty( $archived['threads'] ) && is_array( $archived['threads'] ) ) {
			foreach ( $archived['threads'] as $thread ) {
				if ( is_array( $thread ) && ! empty( $thread['id'] ) ) {
					$by_id[ (string) $thread['id'] ] = $thread;
				}
			}
		}

		return array_values( $by_id );
	}

	/**
	 * Create a cafeteria_topic post for a newly discovered Discord forum thread.
	 *
	 * @param int                  $board_id       Board term ID.
	 * @param array<string, mixed> $thread         Discord thread object.
	 * @param string               $token          Discord bot token.
	 * @param string               $own_webhook_id Our own webhook ID.
	 * @return int Inserted topic post ID, or 0 on skip/failure.
	 */
	private static function import_discord_thread( $board_id, array $thread, $token, $own_webhook_id ) {
		$thread_id = self::sanitize_snowflake( (string) ( $thread['id'] ?? '' ) );
		$title     = sanitize_text_field( (string) ( $thread['name'] ?? 'Untitled Thread' ) );

		// Starter message in Discord forum threads shares the thread ID.
		$starter = self::discord_get( '/channels/' . $thread_id . '/messages/' . $thread_id, $token );
		if ( ! is_array( $starter ) ) {
			// Retry on next cron tick rather than importing an empty stub permanently.
			return 0;
		}
		if ( '' !== $own_webhook_id && (string) ( $starter['webhook_id'] ?? '' ) === $own_webhook_id ) {
			return 0;
		}

		$content     = (string) ( $starter['content'] ?? '' );
		$author_data = isset( $starter['author'] ) && is_array( $starter['author'] ) ? $starter['author'] : array();
		$discord_uid = (string) ( $author_data['id'] ?? ( $thread['owner_id'] ?? '' ) );
		$guest_name  = sanitize_text_field( (string) ( $author_data['global_name'] ?? $author_data['username'] ?? 'Discord Member' ) );
		$wp_user_id  = self::find_wp_user_by_discord_id( $discord_uid );

		$post_id = wp_insert_post(
			array(
				'post_type'      => Xophz_Compass_Bulletin_Board_CPT::POST_TYPE,
				'post_status'    => 'publish',
				'comment_status' => 'open',
				'post_title'     => $title,
				'post_content'   => wp_kses_post( $content ),
				'post_author'    => $wp_user_id,
				'meta_input'   => array(
					self::THREAD_ID_META    => $thread_id,
					self::MESSAGE_ID_META   => $thread_id,
					self::LAST_MSG_META     => $thread_id,
					self::GUEST_AUTHOR_META => 0 === $wp_user_id ? $guest_name : '',
				),
			),
			true
		);

		if ( is_wp_error( $post_id ) || ! $post_id ) {
			return 0;
		}

		wp_set_object_terms( (int) $post_id, array( $board_id ), Xophz_Compass_Bulletin_Board_CPT::TAXONOMY );
		return (int) $post_id;
	}

	/**
	 * Poll new messages in a Discord thread and import them as WordPress comments.
	 *
	 * @param int    $topic_id       WordPress topic post ID.
	 * @param string $thread_id      Discord thread ID.
	 * @param string $token          Discord bot token.
	 * @param string $own_webhook_id Our own webhook ID for loop prevention.
	 */
	private static function sync_thread_messages( $topic_id, $thread_id, $token, $own_webhook_id ) {
		$last_id  = self::sanitize_snowflake( (string) get_post_meta( $topic_id, self::LAST_MSG_META, true ) );
		$endpoint = '/channels/' . $thread_id . '/messages?limit=50';
		if ( '' !== $last_id ) {
			$endpoint .= '&after=' . $last_id;
		}

		$messages = self::discord_get( $endpoint, $token );
		if ( ! is_array( $messages ) || empty( $messages ) ) {
			return;
		}

		// Discord returns newest first; process oldest first so comment order matches.
		$messages   = array_reverse( $messages );
		$starter_id = (string) get_post_meta( $topic_id, self::MESSAGE_ID_META, true );
		$newest_id  = $last_id;

		foreach ( $messages as $message ) {
			if ( ! is_array( $message ) ) {
				continue;
			}
			$msg_id = self::sanitize_snowflake( (string) ( $message['id'] ?? '' ) );
			if ( '' === $msg_id ) {
				continue;
			}
			$newest_id = $msg_id;

			if ( $msg_id === $starter_id || $msg_id === $thread_id ) {
				continue;
			}
			if ( '' !== $own_webhook_id && (string) ( $message['webhook_id'] ?? '' ) === $own_webhook_id ) {
				continue;
			}
			if ( self::comment_exists_for_message( $msg_id ) ) {
				continue;
			}

			$body = trim( (string) ( $message['content'] ?? '' ) );
			if ( '' === $body ) {
				continue;
			}

			$author     = isset( $message['author'] ) && is_array( $message['author'] ) ? $message['author'] : array();
			$wp_user_id = self::find_wp_user_by_discord_id( (string) ( $author['id'] ?? '' ) );
			$guest_name = sanitize_text_field( (string) ( $author['global_name'] ?? $author['username'] ?? 'Discord Member' ) );

			$comment_data = array(
				'comment_post_ID'  => $topic_id,
				'comment_content'  => wp_kses_post( $body ),
				'comment_approved' => 1,
				'user_id'          => $wp_user_id,
				'comment_author'   => $wp_user_id > 0 ? self::get_wp_display_name( $wp_user_id ) : $guest_name,
				'comment_meta'     => array(
					self::MESSAGE_ID_META => $msg_id,
				),
			);

			wp_insert_comment( $comment_data );
		}

		if ( '' !== $newest_id && $newest_id !== $last_id ) {
			update_post_meta( $topic_id, self::LAST_MSG_META, $newest_id );
		}
	}

	/**
	 * Outbound: create a Discord forum thread when a site topic is published.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Previous post status.
	 * @param WP_Post $post       Post object.
	 */
	public static function on_topic_transition( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}
		if ( $post instanceof WP_Post ) {
			self::maybe_publish_topic_to_discord( $post );
		}
	}

	/**
	 * Outbound: fires after REST inserts/updates a topic and attaches its board terms.
	 *
	 * @param WP_Post $post Inserted or updated post object.
	 */
	public static function on_rest_topic_insert( $post ) {
		if ( $post instanceof WP_Post && 'publish' === $post->post_status ) {
			self::maybe_publish_topic_to_discord( $post );
		}
	}

	/**
	 * Outbound: fires when board terms are attached to an already-published topic.
	 *
	 * @param int    $object_id Object ID.
	 * @param array  $terms     Term list.
	 * @param array  $tt_ids    Term taxonomy IDs.
	 * @param string $taxonomy  Taxonomy slug.
	 */
	public static function on_topic_terms_set( $object_id, $terms, $tt_ids, $taxonomy ) {
		if ( Xophz_Compass_Bulletin_Board_CPT::TAXONOMY !== $taxonomy ) {
			return;
		}
		$post = get_post( (int) $object_id );
		if ( $post instanceof WP_Post && 'publish' === $post->post_status ) {
			self::maybe_publish_topic_to_discord( $post );
		}
	}

	/**
	 * Create a Discord forum thread for a published topic if not already linked.
	 *
	 * @param WP_Post $post Topic post object.
	 */
	private static function maybe_publish_topic_to_discord( WP_Post $post ) {
		if ( Xophz_Compass_Bulletin_Board_CPT::POST_TYPE !== $post->post_type ) {
			return;
		}
		// Loop guard: skip topics already linked to a Discord thread.
		if ( '' !== (string) get_post_meta( $post->ID, self::THREAD_ID_META, true ) ) {
			return;
		}

		$token = Xophz_Compass_Bulletin_Board_Discord_Connectors::get_bot_token();
		if ( '' === $token ) {
			return;
		}

		$channel_id = self::find_mapped_channel_for_topic( $post->ID );
		if ( '' === $channel_id ) {
			return;
		}

		$body    = trim( wp_strip_all_tags( $post->post_content ) );
		$payload = array(
			'name'    => mb_substr( wp_strip_all_tags( $post->post_title ), 0, 100 ),
			'message' => array(
				'content' => '' !== $body ? mb_substr( $body, 0, 2000 ) : wp_strip_all_tags( $post->post_title ),
			),
		);

		$created = self::discord_post( '/channels/' . $channel_id . '/threads', $payload, $token );
		if ( is_array( $created ) && ! empty( $created['id'] ) ) {
			$thread_id = self::sanitize_snowflake( (string) $created['id'] );
			if ( '' !== $thread_id ) {
				update_post_meta( $post->ID, self::THREAD_ID_META, $thread_id );
				update_post_meta( $post->ID, self::MESSAGE_ID_META, $thread_id );
				update_post_meta( $post->ID, self::LAST_MSG_META, $thread_id );
			}
		}
	}

	/**
	 * Outbound: mirror a site reply into the linked Discord thread via channel webhook.
	 *
	 * @param int        $comment_id Inserted comment ID.
	 * @param WP_Comment $comment    Comment object.
	 */
	public static function on_comment_insert( $comment_id, $comment ) {
		if ( ! $comment instanceof WP_Comment || 1 !== (int) $comment->comment_approved ) {
			return;
		}
		// Loop guard: skip comments imported from Discord.
		if ( '' !== (string) get_comment_meta( $comment_id, self::MESSAGE_ID_META, true ) ) {
			return;
		}

		$post = get_post( (int) $comment->comment_post_ID );
		if ( ! $post || Xophz_Compass_Bulletin_Board_CPT::POST_TYPE !== $post->post_type ) {
			return;
		}

		$thread_id = self::sanitize_snowflake( (string) get_post_meta( $post->ID, self::THREAD_ID_META, true ) );
		if ( '' === $thread_id ) {
			return;
		}

		$webhook_url = Xophz_Compass_Bulletin_Board_Discord_Connectors::get_webhook_url();
		if ( '' === Xophz_Compass_Bulletin_Board_Discord_Connectors::extract_webhook_id( $webhook_url ) ) {
			return;
		}

		$content = trim( wp_strip_all_tags( $comment->comment_content ) );
		if ( '' === $content ) {
			return;
		}

		$username   = $comment->user_id > 0 ? self::get_wp_display_name( (int) $comment->user_id ) : (string) $comment->comment_author;
		$avatar_url = $comment->user_id > 0 ? (string) get_avatar_url( (int) $comment->user_id ) : '';
		$target_url = add_query_arg(
			array(
				'thread_id' => $thread_id,
				'wait'      => 'true',
			),
			$webhook_url
		);

		$payload = array(
			'content'  => mb_substr( $content, 0, 2000 ),
			'username' => mb_substr( $username ?: 'Hall Member', 0, 80 ),
		);
		if ( '' !== $avatar_url ) {
			$payload['avatar_url'] = $avatar_url;
		}

		$res = self::http_request(
			$target_url,
			array(
				'method'  => 'POST',
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( $payload ),
				'timeout' => 10,
			)
		);

		if ( is_array( $res ) && ! empty( $res['id'] ) ) {
			$msg_id = self::sanitize_snowflake( (string) $res['id'] );
			if ( '' !== $msg_id ) {
				update_comment_meta( $comment_id, self::MESSAGE_ID_META, $msg_id );
			}
		}
	}

	/**
	 * Map a Discord user ID to a WordPress user via Event Horizon's discord_oauth_id meta.
	 *
	 * @param string $discord_user_id Discord user snowflake ID.
	 * @return int WordPress user ID, or 0 for unlinked guest.
	 */
	public static function find_wp_user_by_discord_id( $discord_user_id ) {
		$id = self::sanitize_snowflake( $discord_user_id );
		if ( '' === $id ) {
			return 0;
		}
		$meta_key = class_exists( 'Xophz_Compass_Event_Horizon_Discord' ) ? Xophz_Compass_Event_Horizon_Discord::ID_META : self::DISCORD_USER_META;
		$users    = get_users(
			array(
				'meta_key'   => $meta_key,
				'meta_value' => $id,
				'number'     => 1,
				'fields'     => 'ID',
			)
		);
		return ! empty( $users ) ? (int) $users[0] : 0;
	}

	/**
	 * Sanitize a Discord snowflake ID to digits only.
	 *
	 * @param string $value Raw ID string.
	 * @return string
	 */
	public static function sanitize_snowflake( $value ) {
		$clean = preg_replace( '/[^0-9]/', '', (string) $value );
		return is_string( $clean ) ? $clean : '';
	}

	/**
	 * Render the Discord Channel ID field on the Add Board form.
	 */
	public static function render_add_channel_field() {
		wp_nonce_field( 'xophz_bb_save_discord_channel', 'xophz_bb_discord_channel_nonce' );
		?>
		<div class="form-field">
			<label for="discord_channel_id"><?php esc_html_e( 'Discord Forum Channel ID', 'xophz-compass-bulletin-board' ); ?></label>
			<input type="text" name="discord_channel_id" id="discord_channel_id" value="" pattern="[0-9]*" />
			<p class="description"><?php esc_html_e( 'Optional Discord forum channel ID for two-way sync.', 'xophz-compass-bulletin-board' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Render the Discord Channel ID field on the Edit Board form.
	 *
	 * @param WP_Term $term Board term object.
	 */
	public static function render_edit_channel_field( $term ) {
		$channel_id = (string) get_term_meta( $term->term_id, self::CHANNEL_META, true );
		?>
		<tr class="form-field">
			<th scope="row"><label for="discord_channel_id"><?php esc_html_e( 'Discord Forum Channel ID', 'xophz-compass-bulletin-board' ); ?></label></th>
			<td>
				<?php wp_nonce_field( 'xophz_bb_save_discord_channel', 'xophz_bb_discord_channel_nonce' ); ?>
				<input type="text" name="discord_channel_id" id="discord_channel_id" value="<?php echo esc_attr( $channel_id ); ?>" pattern="[0-9]*" />
				<p class="description"><?php esc_html_e( 'Optional Discord forum channel ID for two-way sync.', 'xophz-compass-bulletin-board' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Save the Discord Channel ID term meta from the board admin form.
	 *
	 * @param int $term_id Board term ID.
	 */
	public static function save_channel_field( $term_id ) {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['discord_channel_id'] ) ) {
			return;
		}
		$nonce = isset( $_POST['xophz_bb_discord_channel_nonce'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['xophz_bb_discord_channel_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'xophz_bb_save_discord_channel' ) ) {
			return;
		}
		$clean = self::sanitize_snowflake( (string) wp_unslash( $_POST['discord_channel_id'] ) );
		update_term_meta( $term_id, self::CHANNEL_META, $clean );
	}

	private static function find_topic_by_thread_id( $thread_id ) {
		$posts = get_posts(
			array(
				'post_type'      => Xophz_Compass_Bulletin_Board_CPT::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => self::THREAD_ID_META,
				'meta_value'     => $thread_id,
			)
		);
		return ! empty( $posts ) ? (int) $posts[0] : 0;
	}

	private static function comment_exists_for_message( $message_id ) {
		$comments = get_comments(
			array(
				'meta_key'   => self::MESSAGE_ID_META,
				'meta_value' => $message_id,
				'number'     => 1,
				'fields'     => 'ids',
			)
		);
		return ! empty( $comments );
	}

	private static function find_mapped_channel_for_topic( $topic_id ) {
		$terms = wp_get_object_terms( $topic_id, Xophz_Compass_Bulletin_Board_CPT::TAXONOMY );
		if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
			return '';
		}
		foreach ( $terms as $term ) {
			$channel = self::sanitize_snowflake( (string) get_term_meta( $term->term_id, self::CHANNEL_META, true ) );
			if ( '' !== $channel ) {
				return $channel;
			}
		}
		return '';
	}

	private static function get_wp_display_name( $user_id ) {
		$user = get_userdata( $user_id );
		return $user ? (string) $user->display_name : 'Hall Member';
	}

	private static function discord_get( $path, $token ) {
		return self::http_request(
			self::DISCORD_API_BASE . $path,
			array(
				'method'  => 'GET',
				'headers' => array(
					'Authorization' => 'Bot ' . $token,
					'Accept'        => 'application/json',
				),
				'timeout' => 10,
			)
		);
	}

	private static function discord_post( $path, array $payload, $token ) {
		return self::http_request(
			self::DISCORD_API_BASE . $path,
			array(
				'method'  => 'POST',
				'headers' => array(
					'Authorization' => 'Bot ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( $payload ),
				'timeout' => 10,
			)
		);
	}

	private static function http_request( $url, array $args ) {
		$response = is_callable( self::$http_transport )
			? call_user_func( self::$http_transport, $url, $args )
			: wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return null;
		}
		$body = wp_remote_retrieve_body( $response );
		$json = json_decode( (string) $body, true );
		return is_array( $json ) ? $json : null;
	}
}
