<?php
/**
 * Bulletin Board Discord Credentials via WordPress Core Connectors API
 *
 * Registers and resolves the Discord bot token and channel webhook URL strictly
 * through wp_connectors_init / wp_get_connector(). Never hardcodes raw options,
 * never echoes or logs secrets, and never exposes them over REST.
 *
 * @package    Xophz_Compass_Bulletin_Board
 * @subpackage Xophz_Compass_Bulletin_Board/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Xophz_Compass_Bulletin_Board_Discord_Connectors {

	const BOT_TOKEN   = 'discord_bot_token';
	const WEBHOOK_URL = 'discord_forum_webhook_url';
	const BOT_SECRET  = 'discord_bot_secret';

	/**
	 * Hook connector registration after core and other plugins.
	 */
	public static function init() {
		add_action( 'wp_connectors_init', array( __CLASS__, 'register' ), 20 );
	}

	/**
	 * Register Discord sync connectors if not already registered.
	 *
	 * @param object $registry WP_Connector_Registry instance.
	 */
	public static function register( $registry ) {
		if ( ! is_object( $registry ) || ! method_exists( $registry, 'register' ) ) {
			return;
		}

		self::register_once(
			$registry,
			self::BOT_TOKEN,
			'Discord Forum Bot Token',
			'Bot token used by Bulletin Board to poll mapped Discord forum channels and create threads.',
			'compass_discord_bot_token',
			'DISCORD_BOT_TOKEN',
			'https://discord.com/developers/applications'
		);

		self::register_once(
			$registry,
			self::WEBHOOK_URL,
			'Discord Forum Webhook URL',
			'Channel webhook URL used by Bulletin Board to mirror site replies into Discord threads with member avatars.',
			'compass_discord_forum_webhook_url',
			'DISCORD_FORUM_WEBHOOK_URL',
			'https://support.discord.com/hc/en-us/articles/228383668-Intro-to-Webhooks'
		);

		self::register_once(
			$registry,
			self::BOT_SECRET,
			'Discord Bot Shared Secret',
			'Shared secret authenticating requests from the Hall of the Gods Cloudflare Worker Discord bot.',
			'compass_discord_bot_secret',
			'DISCORD_BOT_SECRET',
			'https://developers.cloudflare.com/workers/configuration/secrets/'
		);
	}

	/**
	 * Return the configured Discord bot token, or empty string when unset.
	 *
	 * @return string
	 */
	public static function get_bot_token() {
		return self::get_key( self::BOT_TOKEN );
	}

	/**
	 * Return the configured Discord webhook URL, or empty string when unset.
	 *
	 * @return string
	 */
	public static function get_webhook_url() {
		return self::get_key( self::WEBHOOK_URL );
	}

	/**
	 * Return the shared secret for the external Discord bot Worker.
	 * Falls back to direct env/constant/option lookup if Connectors API is unavailable.
	 *
	 * @return string
	 */
	public static function get_bot_secret() {
		$secret = self::get_key( self::BOT_SECRET );
		if ( '' !== $secret ) {
			return $secret;
		}
		$env_val = getenv( 'DISCORD_BOT_SECRET' );
		if ( is_string( $env_val ) && '' !== trim( $env_val ) ) {
			return trim( $env_val );
		}
		if ( defined( 'DISCORD_BOT_SECRET' ) && is_string( DISCORD_BOT_SECRET ) && '' !== trim( DISCORD_BOT_SECRET ) ) {
			return trim( DISCORD_BOT_SECRET );
		}
		$opt_val = get_option( 'compass_discord_bot_secret', '' );
		return is_string( $opt_val ) ? trim( $opt_val ) : '';
	}

	/**
	 * Extract the numeric webhook ID from a Discord webhook URL for loop prevention.
	 *
	 * @param string $webhook_url Discord webhook URL.
	 * @return string
	 */
	public static function extract_webhook_id( $webhook_url ) {
		if ( ! is_string( $webhook_url ) || '' === $webhook_url ) {
			return '';
		}
		if ( preg_match( '#^https://(?:canary\.|ptb\.)?discord(?:app)?\.com/api(?:/v\d+)?/webhooks/(\d+)/[^/\s]+#i', $webhook_url, $matches ) ) {
			return (string) $matches[1];
		}
		return '';
	}

	/**
	 * Resolve a connector secret following core precedence: env -> constant -> option.
	 *
	 * @param string $connector_id Connector identifier.
	 * @return string
	 */
	public static function get_key( $connector_id ) {
		$available = function_exists( 'wp_get_connector' ) && function_exists( 'wp_is_connector_registered' );
		if ( ! $available || ! wp_is_connector_registered( $connector_id ) ) {
			return '';
		}

		$connector = wp_get_connector( $connector_id );
		$auth      = is_array( $connector ) ? ( $connector['authentication'] ?? array() ) : array();

		$env_name = (string) ( $auth['env_var_name'] ?? '' );
		if ( '' !== $env_name ) {
			$env_val = getenv( $env_name );
			if ( is_string( $env_val ) && '' !== trim( $env_val ) ) {
				return trim( $env_val );
			}
		}

		$const_name = (string) ( $auth['constant_name'] ?? '' );
		if ( '' !== $const_name && defined( $const_name ) ) {
			$const_val = constant( $const_name );
			if ( is_string( $const_val ) && '' !== trim( $const_val ) ) {
				return trim( $const_val );
			}
		}

		$setting_name = (string) ( $auth['setting_name'] ?? '' );
		if ( '' !== $setting_name ) {
			$opt_val = get_option( $setting_name, '' );
			if ( is_string( $opt_val ) && '' !== trim( $opt_val ) ) {
				return trim( $opt_val );
			}
		}

		return '';
	}

	/**
	 * Register a connector once without clobbering existing registrations.
	 *
	 * @param object $registry      WP_Connector_Registry instance.
	 * @param string $id            Connector ID.
	 * @param string $name          Display label.
	 * @param string $description   Description text.
	 * @param string $setting_name  WP option name.
	 * @param string $constant_name PHP constant / env var name.
	 * @param string $docs_url      Documentation link.
	 */
	private static function register_once( $registry, $id, $name, $description, $setting_name, $constant_name, $docs_url ) {
		if ( method_exists( $registry, 'is_registered' ) && $registry->is_registered( $id ) ) {
			return;
		}
		$registry->register(
			$id,
			array(
				'name'           => $name,
				'description'    => $description,
				'type'           => 'integration',
				'authentication' => array(
					'method'          => 'api_key',
					'credentials_url' => $docs_url,
					'setting_name'    => $setting_name,
					'constant_name'   => $constant_name,
					'env_var_name'    => $constant_name,
				),
			)
		);
	}
}
