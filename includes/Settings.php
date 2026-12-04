<?php
/**
 * Plugin settings: a single serialized option array with typed getters and a sanitizer.
 *
 * @package KwaWingu\Tours
 */

namespace KwaWingu\Tours;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Plugin settings: a single serialized option array + typed getters + sanitizer.
 */
class Settings {

	const OPTION = 'kwawingu_tours_settings';

	const SYNC_INTERVALS = array( 'hourly', 'twicedaily', 'daily' );
	const MEDIA_MODES    = array( 'sideload', 'hotlink' );
	const BOOKING_MODES  = array( 'redirect', 'widget', 'onsite' );

	/** Languages KwaWingu blog posts can be written in (its blog v2). */
	const BLOG_LANGUAGES = array( 'en', 'sw', 'fr', 'de', 'es', 'it' );

	/**
	 * Returns all stored settings as an associative array.
	 *
	 * @return array<string,mixed>
	 */
	private function all(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Returns the operator slug.
	 *
	 * @return string
	 */
	public function get_slug(): string {
		return (string) ( $this->all()['slug'] ?? '' );
	}

	/**
	 * Returns the public API key.
	 *
	 * @return string
	 */
	public function get_public_key(): string {
		return (string) ( $this->all()['public_key'] ?? '' );
	}

	/**
	 * Returns the private API key.
	 *
	 * @return string
	 */
	public function get_private_key(): string {
		return (string) ( $this->all()['private_key'] ?? '' );
	}

	/**
	 * Returns the sync interval, falling back to 'hourly' if invalid.
	 *
	 * @return string
	 */
	public function get_sync_interval(): string {
		$v = (string) ( $this->all()['sync_interval'] ?? 'hourly' );
		return in_array( $v, self::SYNC_INTERVALS, true ) ? $v : 'hourly';
	}

	/**
	 * Returns the media mode, falling back to 'sideload' if invalid.
	 *
	 * @return string
	 */
	public function get_media_mode(): string {
		$v = (string) ( $this->all()['media_mode'] ?? 'sideload' );
		return in_array( $v, self::MEDIA_MODES, true ) ? $v : 'sideload';
	}

	/**
	 * Returns the booking mode, falling back to 'redirect' if invalid.
	 *
	 * @return string
	 */
	public function get_booking_mode(): string {
		$v = (string) ( $this->all()['booking_mode'] ?? 'redirect' );
		return in_array( $v, self::BOOKING_MODES, true ) ? $v : 'redirect';
	}

	/**
	 * Whether to email the operator on a new on-site booking.
	 *
	 * @return bool
	 */
	public function notifications_enabled(): bool {
		return '1' === (string) ( $this->all()['notify_enabled'] ?? '' );
	}

	/**
	 * Operator notification recipient (empty → caller falls back to admin_email).
	 *
	 * @return string
	 */
	public function notification_recipient(): string {
		return (string) ( $this->all()['notify_email'] ?? '' );
	}

	/**
	 * Whether to store on-site booking guest details as leads.
	 *
	 * @return bool
	 */
	public function lead_capture_enabled(): bool {
		return '1' === (string) ( $this->all()['capture_leads'] ?? '' );
	}

	/**
	 * Whether KwaWingu blog posts are copied into this site as normal WordPress posts (1.16).
	 *
	 * @return bool
	 */
	public function blog_sync_enabled(): bool {
		return '1' === (string) ( $this->all()['blog_sync'] ?? '' );
	}

	/**
	 * The WordPress user synced posts are published as (0: the first administrator).
	 *
	 * @return int
	 */
	public function blog_author(): int {
		return max( 0, (int) ( $this->all()['blog_author'] ?? 0 ) );
	}

	/**
	 * The post languages this site shows. Default English only.
	 *
	 * @return array<int,string>
	 */
	public function blog_languages(): array {
		$v = $this->all()['blog_languages'] ?? array( 'en' );
		$v = is_array( $v ) ? array_values( array_intersect( self::BLOG_LANGUAGES, array_map( 'strval', $v ) ) ) : array();
		return empty( $v ) ? array( 'en' ) : $v;
	}

	/**
	 * Shared secret used to sign push (resync) requests from KwaWingu.
	 *
	 * Never rendered into the front end and never accepted from the settings form —
	 * it is generated on activation and only replaced by an explicit regenerate action.
	 *
	 * @return string
	 */
	public function get_push_secret(): string {
		return (string) ( $this->all()['push_secret'] ?? '' );
	}

	/**
	 * Generates the push secret if it is missing, and returns the current one.
	 *
	 * @return string
	 */
	public function ensure_push_secret(): string {
		$secret = $this->get_push_secret();
		if ( '' !== $secret ) {
			return $secret;
		}
		return $this->regenerate_push_secret();
	}

	/**
	 * Generates and stores a fresh push secret, invalidating the previous one.
	 *
	 * @return string The new secret.
	 */
	public function regenerate_push_secret(): string {
		$secret             = $this->new_secret();
		$all                = $this->all();
		$all['push_secret'] = $secret;
		update_option( self::OPTION, $all );
		return $secret;
	}

	/**
	 * Builds a new random secret using WordPress' CSPRNG-backed generator.
	 *
	 * @return string
	 */
	private function new_secret(): string {
		if ( function_exists( 'wp_generate_password' ) ) {
			return wp_generate_password( 64, false, false );
		}
		return bin2hex( random_bytes( 32 ) );
	}

	/** Keys from the operator's live account (kw_pk_live_ / kw_sk_live_, or an older key). */
	const MODE_LIVE = 'live';

	/** Test keys (kw_pk_test_ / kw_sk_test_): every call reaches the account's private sandbox. */
	const MODE_TEST = 'test';

	/** One live key and one test key: reads and writes would reach two different catalogues. */
	const MODE_MIXED = 'mixed';

	/**
	 * Mode of one key, from its prefix. The API decides the mode server-side; the prefix
	 * is how KwaWingu prints it (kw_pk_test_..., kw_sk_test_...), so it is safe to show.
	 *
	 * @param string $key API key.
	 * @return string MODE_TEST, MODE_LIVE, or '' for an empty key.
	 */
	public static function key_mode_of( string $key ): string {
		if ( '' === $key ) {
			return '';
		}
		return 1 === preg_match( '/^kw_(pk|sk)_test_/', $key ) ? self::MODE_TEST : self::MODE_LIVE;
	}

	/**
	 * Mode of the configured key pair.
	 *
	 * @return string MODE_LIVE, MODE_TEST or MODE_MIXED ('' when no key is set).
	 */
	public function key_mode(): string {
		$modes = array_values( array_unique( array_filter( array( self::key_mode_of( $this->get_public_key() ), self::key_mode_of( $this->get_private_key() ) ) ) ) );
		if ( count( $modes ) > 1 ) {
			return self::MODE_MIXED;
		}
		return $modes[0] ?? '';
	}

	/**
	 * Whether this site talks to the KwaWingu sandbox (test keys only).
	 *
	 * @return bool
	 */
	public function is_test_mode(): bool {
		return self::MODE_TEST === $this->key_mode();
	}

	/**
	 * Sanitize callback for register_setting.
	 *
	 * @param array<string,mixed> $input Raw input values from the settings form.
	 * @return array<string,mixed>
	 */
	public function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();

		$slug           = sanitize_key( strtolower( trim( (string) ( $input['slug'] ?? '' ) ) ) );
		$public_key     = sanitize_text_field( trim( (string) ( $input['public_key'] ?? '' ) ) );
		$private_key    = sanitize_text_field( trim( (string) ( $input['private_key'] ?? '' ) ) );
		$sync_interval  = (string) ( $input['sync_interval'] ?? 'hourly' );
		$media_mode     = (string) ( $input['media_mode'] ?? 'sideload' );
		$booking_mode   = (string) ( $input['booking_mode'] ?? 'redirect' );
		$notify_enabled = ! empty( $input['notify_enabled'] ) ? '1' : '';
		$notify_email   = sanitize_email( trim( (string) ( $input['notify_email'] ?? '' ) ) );
		$capture_leads  = ! empty( $input['capture_leads'] ) ? '1' : '';
		$blog_sync      = ! empty( $input['blog_sync'] ) ? '1' : '';
		$blog_author    = max( 0, (int) ( $input['blog_author'] ?? 0 ) );
		$blog_languages = isset( $input['blog_languages'] ) && is_array( $input['blog_languages'] )
			? array_values( array_intersect( self::BLOG_LANGUAGES, array_map( 'sanitize_key', array_map( 'strval', $input['blog_languages'] ) ) ) )
			: array();
		if ( empty( $blog_languages ) ) {
			$blog_languages = array( 'en' );
		}

		// A live key beside a test key would read one catalogue and book into another.
		// Saved anyway (the owner may be mid-way through swapping keys), but said plainly.
		if ( '' !== $public_key && '' !== $private_key && self::key_mode_of( $public_key ) !== self::key_mode_of( $private_key ) && function_exists( 'add_settings_error' ) ) {
			add_settings_error(
				self::OPTION,
				'kwawingu_tours_mixed_keys',
				__( 'One API key is a test key and the other a live key. Use two test keys to try the plugin against your KwaWingu sandbox, or two live keys for real bookings.', 'kwawingu-tours' ),
				'warning'
			);
		}

		// The push secret is never posted by the settings form. Carry the stored value
		// through so saving settings can never silently break the push endpoint.
		$push_secret = $this->get_push_secret();

		return array(
			'push_secret'    => $push_secret,
			'slug'           => $slug,
			'public_key'     => $public_key,
			'private_key'    => $private_key,
			'sync_interval'  => in_array( $sync_interval, self::SYNC_INTERVALS, true ) ? $sync_interval : 'hourly',
			'media_mode'     => in_array( $media_mode, self::MEDIA_MODES, true ) ? $media_mode : 'sideload',
			'booking_mode'   => in_array( $booking_mode, self::BOOKING_MODES, true ) ? $booking_mode : 'redirect',
			'notify_enabled' => $notify_enabled,
			'notify_email'   => $notify_email,
			'capture_leads'  => $capture_leads,
			'blog_sync'      => $blog_sync,
			'blog_author'    => $blog_author,
			'blog_languages' => $blog_languages,
		);
	}

	/**
	 * Registers the plugin setting via WordPress admin_init.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action(
			'admin_init',
			function () {
				register_setting(
					'kwawingu_tours_settings_group',
					self::OPTION,
					array(
						'type'              => 'array',
						'sanitize_callback' => array( $this, 'sanitize' ),
						'default'           => array(),
					)
				);
			}
		);
	}
}
