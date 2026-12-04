<?php
/**
 * Registers the shared proxy JS and config object for interactive blocks.
 *
 * @package KwaWingu\Tours
 */

namespace KwaWingu\Tours;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Registers the shared proxy JS + config for interactive blocks.
 */
class Assets {

	const HANDLE       = 'kwawingu-tours-proxy';
	const STYLE_HANDLE = 'kwawingu-tours-blocks';

	/**
	 * Registers the wp_enqueue_scripts action hook.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Registers and localizes the proxy script for front-end blocks.
	 *
	 * @return void
	 */
	public function enqueue(): void {
		wp_register_script(
			self::HANDLE,
			plugins_url( 'assets/js/kwawingu-tours-proxy.js', KWAWINGU_TOURS_PLUGIN_FILE ),
			array(),
			KWAWINGU_TOURS_VERSION,
			true
		);
		wp_register_script(
			'kwawingu-tours-grid',
			plugins_url( 'blocks/availability-calendar/grid.js', KWAWINGU_TOURS_PLUGIN_FILE ),
			array(),
			KWAWINGU_TOURS_VERSION,
			true
		);
		$settings = new Settings();
		wp_localize_script(
			self::HANDLE,
			'kwawinguToursProxy',
			array(
				'root'  => rest_url( Rest_Proxy::NS ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
				'slug'  => $settings->get_slug(),
				'i18n'  => array(
					'loading'           => __( 'Loading…', 'kwawingu-tours' ),
					'error'             => __( 'Something went wrong. Please try again.', 'kwawingu-tours' ),
					'noResults'         => __( 'No results.', 'kwawingu-tours' ),
					'checkPhone'        => __( 'Check your phone to approve the payment.', 'kwawingu-tours' ),
					'paymentReceived'   => __( 'Payment received — you are booked!', 'kwawingu-tours' ),
					'priceFrom'         => __( 'From', 'kwawingu-tours' ),
					'manageBooking'     => __( 'Manage your booking', 'kwawingu-tours' ),
					'soldOut'           => __( 'Sold out', 'kwawingu-tours' ),
					'total'             => __( 'Total', 'kwawingu-tours' ),
					'chooseDate'        => __( 'Choose a departure or a start date first.', 'kwawingu-tours' ),
					'continueToPayment' => __( 'Continue to payment', 'kwawingu-tours' ),
					'signupDone'        => __( 'Almost done. Check your email and press the confirm button.', 'kwawingu-tours' ),
					'signupConsent'     => __( 'Please tick the box to agree to the emails.', 'kwawingu-tours' ),
					'signupEmail'       => __( 'Please enter a valid email address.', 'kwawingu-tours' ),
					'months'            => array(
						__( 'January', 'kwawingu-tours' ),
						__( 'February', 'kwawingu-tours' ),
						__( 'March', 'kwawingu-tours' ),
						__( 'April', 'kwawingu-tours' ),
						__( 'May', 'kwawingu-tours' ),
						__( 'June', 'kwawingu-tours' ),
						__( 'July', 'kwawingu-tours' ),
						__( 'August', 'kwawingu-tours' ),
						__( 'September', 'kwawingu-tours' ),
						__( 'October', 'kwawingu-tours' ),
						__( 'November', 'kwawingu-tours' ),
						__( 'December', 'kwawingu-tours' ),
					),
					'dow'               => array(
						__( 'Sun', 'kwawingu-tours' ),
						__( 'Mon', 'kwawingu-tours' ),
						__( 'Tue', 'kwawingu-tours' ),
						__( 'Wed', 'kwawingu-tours' ),
						__( 'Thu', 'kwawingu-tours' ),
						__( 'Fri', 'kwawingu-tours' ),
						__( 'Sat', 'kwawingu-tours' ),
					),
				),
			)
		);

		wp_register_style(
			self::STYLE_HANDLE,
			plugins_url( 'assets/css/kwawingu-tours-blocks.css', KWAWINGU_TOURS_PLUGIN_FILE ),
			array(),
			KWAWINGU_TOURS_VERSION
		);
		wp_enqueue_style( self::STYLE_HANDLE );
	}
}
