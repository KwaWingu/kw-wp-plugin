<?php
/**
 * Newsletter sign-up form (1.16): the words from KwaWingu, cached, and the markup the block and
 * shortcode share.
 *
 * @package KwaWingu\Tours
 */

namespace KwaWingu\Tours;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * The operator's own-website sign-up form (KwaWingu: Social, Email, Sign-up forms, Embed).
 *
 * The words (headline, text, button, consent line, free guide title; English and Swahili) are read
 * from GET /signup-form and kept in a transient for 10 minutes (a switched-off form for 5), so a page
 * view never waits on KwaWingu. The visitor's sign-up goes to this site's own REST route
 * (kwawingu/v1/signup, see Rest_Proxy), which relays it server to server; the visitor's browser
 * talks to this site only. KwaWingu sends the confirmation email (double opt-in): nobody is on the
 * list until they press its link.
 */
class Signup_Form {

	const TRANSIENT = 'kwawingu_tours_signup_form';
	const TTL       = 600;
	const TTL_OFF   = 300;

	/**
	 * Shared instance for the render functions.
	 *
	 * @var Signup_Form|null
	 */
	private static $instance = null;

	/**
	 * API client.
	 *
	 * @var Api_Client
	 */
	private $api;

	/**
	 * Stores the API client.
	 *
	 * @param Api_Client $api API client.
	 */
	public function __construct( Api_Client $api ) {
		$this->api = $api;
	}

	/**
	 * Sets the shared instance.
	 *
	 * @param Signup_Form|null $instance Instance.
	 * @return void
	 */
	public static function set_instance( ?Signup_Form $instance ): void {
		self::$instance = $instance;
	}

	/**
	 * The shared instance, if the plugin booted.
	 *
	 * @return Signup_Form|null
	 */
	public static function instance(): ?Signup_Form {
		return self::$instance;
	}

	/**
	 * The form's words, or null when the form is off, the plan has no email marketing, or the site
	 * is not connected.
	 *
	 * @return array<string,mixed>|null
	 */
	public function words(): ?array {
		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) ) {
			return empty( $cached['off'] ) ? $cached : null;
		}
		try {
			$words = $this->api->get( '/signup-form', array(), 5 );
		} catch ( Api_Exception $e ) {
			set_transient( self::TRANSIENT, array( 'off' => true ), self::TTL_OFF );
			return null;
		}
		set_transient( self::TRANSIENT, $words, self::TTL );
		return $words;
	}

	/**
	 * Drops the cached words (settings saved, push received).
	 *
	 * @return void
	 */
	public static function flush(): void {
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::TRANSIENT );
		}
	}

	/**
	 * One of the {en, sw} words in the site's language, else English.
	 *
	 * @param mixed  $pair {en, sw}.
	 * @param string $lang en or sw.
	 * @return string
	 */
	public static function pick( $pair, string $lang ): string {
		if ( ! is_array( $pair ) ) {
			return '';
		}
		$v = 'sw' === $lang ? (string) ( $pair['sw'] ?? '' ) : '';
		return '' !== $v ? $v : (string) ( $pair['en'] ?? '' );
	}

	/**
	 * The site's language for the form: Swahili for a sw_* locale, else English.
	 *
	 * @return string
	 */
	public static function site_language(): string {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : ( function_exists( 'get_locale' ) ? get_locale() : 'en_US' );
		return 0 === strpos( (string) $locale, 'sw' ) ? 'sw' : 'en';
	}

	/**
	 * The form markup. Every value is escaped here.
	 *
	 * @param array<string,mixed>|null $words      Form words (null: nothing for visitors).
	 * @param array<string,mixed>      $attributes heading (override), showName (bool).
	 * @param string                   $post_id    KwaWingu id of the synced post the form sits on, or ''.
	 * @param bool                     $can_edit   The viewer can edit posts (sees why nothing shows).
	 * @return string
	 */
	public static function markup( ?array $words, array $attributes, string $post_id, bool $can_edit ): string {
		if ( null === $words ) {
			if ( ! $can_edit ) {
				return '';
			}
			return '<p class="kwt-signup-off">' . esc_html__( 'The KwaWingu sign-up form is off or not connected. Switch on the Embed form in KwaWingu (Social, Email, Sign-up forms) and check the plugin settings. Only editors see this note.', 'kwawingu-tours' ) . '</p>';
		}
		$lang     = self::site_language();
		$heading  = ! empty( $attributes['heading'] ) ? (string) $attributes['heading'] : self::pick( $words['headline'] ?? null, $lang );
		$body     = self::pick( $words['body'] ?? null, $lang );
		$button   = self::pick( $words['button'] ?? null, $lang );
		$consent  = self::pick( $words['consent'] ?? null, $lang );
		$guide    = self::pick( $words['guideTitle'] ?? null, $lang );
		$name     = ! empty( $attributes['showName'] );
		$uid      = function_exists( 'wp_unique_id' ) ? wp_unique_id( 'kwt-signup-' ) : 'kwt-signup-' . wp_rand( 1000, 999999 );
		$fallback = __( 'Sign me up', 'kwawingu-tours' );

		$html  = '<div class="kwt-signup-wrap">';
		$html .= '' !== $heading ? '<h3 class="kwt-signup__heading">' . esc_html( $heading ) . '</h3>' : '';
		$html .= '' !== $body ? '<p class="kwt-signup__body">' . esc_html( $body ) . '</p>' : '';
		$html .= '<form class="kwt-signup" data-post="' . esc_attr( Blog_Sync::clean_id( $post_id ) ) . '" data-lang="' . esc_attr( $lang ) . '" novalidate>';
		if ( $name ) {
			$html .= '<label for="' . esc_attr( $uid . '-name' ) . '">' . esc_html__( 'Your name (optional)', 'kwawingu-tours' ) . '</label>'
				. '<input id="' . esc_attr( $uid . '-name' ) . '" type="text" name="name" autocomplete="name" maxlength="120" />';
		}
		$html .= '<label for="' . esc_attr( $uid . '-email' ) . '">' . esc_html__( 'Email address', 'kwawingu-tours' ) . '</label>'
			. '<input id="' . esc_attr( $uid . '-email' ) . '" type="email" name="email" required autocomplete="email" maxlength="320" />';
		if ( '' !== $guide ) {
			/* translators: %s: the free guide's title */
			$guide_label = sprintf( __( 'Also send me the free guide: %s', 'kwawingu-tours' ), $guide );
			$html       .= '<label class="kwt-signup__check"><input type="checkbox" name="guide" value="1" checked /> ' . esc_html( $guide_label ) . '</label>';
		}
		$html .= '<label class="kwt-signup__check"><input type="checkbox" name="consent" value="1" required /> '
			. esc_html( '' !== $consent ? $consent : __( 'I agree to receive these emails. Every email has a link to stop them.', 'kwawingu-tours' ) ) . '</label>';
		$html .= '<input type="text" name="kwawingu_tours_hp" class="kwt-hp" aria-hidden="true" tabindex="-1" autocomplete="off" />';
		$html .= '<button type="submit" class="kwt-btn">' . esc_html( '' !== $button ? $button : $fallback ) . '</button>';
		$html .= '<p class="kwt-signup__status" role="status" aria-live="polite"></p>';
		$html .= '</form></div>';
		return $html;
	}

	/**
	 * Renders the form for the current request (block and shortcode).
	 *
	 * @param array<string,mixed> $attributes heading, showName.
	 * @return string
	 */
	public static function render( array $attributes ): string {
		if ( function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( 'kwawingu-tours-proxy' );
		}
		$instance = self::instance();
		$words    = null !== $instance ? $instance->words() : null;
		$post_id  = '';
		if ( function_exists( 'is_singular' ) && is_singular( 'post' ) ) {
			$post_id = (string) get_post_meta( (int) get_queried_object_id(), Blog_Sync::META_ID, true );
		}
		$can_edit = function_exists( 'current_user_can' ) && current_user_can( 'edit_posts' );
		return self::markup( $words, $attributes, $post_id, $can_edit );
	}
}
