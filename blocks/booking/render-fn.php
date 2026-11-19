<?php
/**
 * Render function for kwawingu/booking (on-site booking form shell).
 *
 * @package KwaWingu\Tours
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! function_exists( 'kwawingu_tours_render_booking_form' ) ) {
	/**
	 * Render callback for kwawingu/booking.
	 *
	 * The form adapts to how the tour is sold (synced `supportedBookingModels`):
	 * JOINING picks a scheduled departure, PRIVATE and GROUP pick a start date, and a
	 * tour with an accommodation-level rate card (`accommodationTiers`) offers a level.
	 * A tour sold only on request (CUSTOM) gets no form: it is priced by the operator.
	 *
	 * @param array<string,mixed> $attributes Block attributes.
	 * @param string              $content    Block inner content (unused).
	 */
	function kwawingu_tours_render_booking_form( array $attributes, string $content = '' ): string {
		if ( function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( 'kwawingu-tours-proxy' );
		}
		$id         = (int) get_the_ID();
		$own_slug   = (string) get_post_meta( $id, 'kwawingu_tours_slug', true );
		$tour_slug  = ! empty( $attributes['tourSlug'] ) ? (string) $attributes['tourSlug'] : $own_slug;
		$is_current = '' !== $tour_slug && $tour_slug === $own_slug;
		if ( ! $is_current && '' !== $tour_slug && function_exists( 'get_posts' ) ) {
			// A form for another tour (shortcode id/slug, or the block's tourSlug): read that
			// tour's synced post. One exact lookup on a plugin-owned key.
			$found = get_posts(
				array(
					'post_type'      => 'kwawingu_tour',
					'post_status'    => 'publish',
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'meta_key'       => 'kwawingu_tours_slug', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'     => $tour_slug, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
			if ( ! empty( $found ) ) {
				$id         = (int) $found[0];
				$is_current = true;
			}
		}

		// What the sync stored about this tour; unknown (another tour's slug, or a site
		// synced before 1.15.0) falls back to the departure picker alone.
		$models = array();
		$levels = array();
		$model  = '';
		if ( $is_current ) {
			$models = array_values( array_intersect( array( 'JOINING', 'PRIVATE', 'GROUP', 'CUSTOM' ), array_map( 'strval', (array) get_post_meta( $id, 'kwawingu_tours_booking_models', true ) ) ) );
			$levels = array_values( array_filter( array_map( 'strval', (array) get_post_meta( $id, 'kwawingu_tours_levels', true ) ) ) );
			$model  = (string) get_post_meta( $id, 'kwawingu_tours_default_model', true );
		}
		$any_date  = (bool) array_intersect( array( 'PRIVATE', 'GROUP' ), $models );
		$departure = empty( $models ) || in_array( 'JOINING', $models, true );
		$test_mode = class_exists( '\KwaWingu\Tours\Settings' ) && ( new \KwaWingu\Tours\Settings() )->is_test_mode();

		if ( ! empty( $models ) && ! $any_date && ! $departure ) {
			return '<p class="kwt-booking kwt-booking--on-request">'
				. esc_html__( 'This trip is planned around you and priced on request. Send us an enquiry and we will reply with a quote.', 'kwawingu-tours' )
				. '</p>';
		}

		$l_first  = esc_html__( 'First name', 'kwawingu-tours' );
		$l_last   = esc_html__( 'Last name', 'kwawingu-tours' );
		$l_email  = esc_html__( 'Email', 'kwawingu-tours' );
		$l_phone  = esc_html__( 'Mobile number for payment', 'kwawingu-tours' );
		$l_dep    = esc_html__( 'Departure', 'kwawingu-tours' );
		$l_dep_ph = esc_html__( 'Select a departure…', 'kwawingu-tours' );
		$l_date   = $departure ? esc_html__( 'Or choose your own start date', 'kwawingu-tours' ) : esc_html__( 'Start date', 'kwawingu-tours' );
		$l_level  = esc_html__( 'Accommodation level', 'kwawingu-tours' );
		$l_adults = esc_html__( 'Adults', 'kwawingu-tours' );
		$l_child  = esc_html__( 'Children', 'kwawingu-tours' );
		$l_infant = esc_html__( 'Infants', 'kwawingu-tours' );
		$l_book   = esc_html__( 'Book & pay', 'kwawingu-tours' );

		$html = '<form id="kwawingu-tours-book" class="kwt-booking" data-tour="' . esc_attr( $tour_slug ) . '"'
			. ' data-models="' . esc_attr( implode( ' ', $models ) ) . '"'
			. ' data-default-model="' . esc_attr( $model ) . '"'
			. ( $test_mode ? ' data-test-mode="1"' : '' ) . '>';

		if ( $test_mode ) {
			$html .= '<p class="kwt-booking__test" role="note">'
				. esc_html__( 'Test mode: this form books in the KwaWingu sandbox. Nothing is charged. Pay with +255700000001 (paid), +255700000002 (fails) or +255700000003 (pending).', 'kwawingu-tours' )
				. '</p>';
		}
		if ( $departure ) {
			$html .= '<label>' . $l_dep . ' <select name="departure" class="kwt-booking__departure"' . ( $any_date ? '' : ' required' ) . '>'
				. '<option value="">' . $l_dep_ph . '</option></select></label>';
		}
		if ( $any_date ) {
			$html .= '<label>' . $l_date . ' <input type="date" name="date" class="kwt-booking__date"' . ( $departure ? '' : ' required' ) . ' /></label>';
		}
		if ( ! empty( $levels ) ) {
			$html .= '<label>' . $l_level . ' <select name="level" class="kwt-booking__level">';
			foreach ( $levels as $level ) {
				$html .= '<option value="' . esc_attr( $level ) . '">' . esc_html( $level ) . '</option>';
			}
			$html .= '</select></label>';
		}

		return $html
			. '<label>' . $l_first . ' <input type="text" name="firstName" required /></label>'
			. '<label>' . $l_last . ' <input type="text" name="lastName" required /></label>'
			. '<label>' . $l_email . ' <input type="email" name="email" required /></label>'
			. '<label>' . $l_phone . ' <input type="tel" name="phone" required placeholder="2557…" /></label>'
			. '<label>' . $l_adults . ' <input type="number" name="adults" min="1" value="2" /></label>'
			. '<label>' . $l_child . ' <input type="number" name="children" min="0" value="0" /></label>'
			. '<label>' . $l_infant . ' <input type="number" name="infants" min="0" value="0" /></label>'
			. '<p class="kwt-booking__price" aria-live="polite"></p>'
			. '<button type="submit" class="kwt-btn">' . $l_book . '</button>'
			. '<p class="kwt-booking__status" aria-live="polite"></p>'
			. '</form>';
	}
}
