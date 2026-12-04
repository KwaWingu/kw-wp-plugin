<?php
/**
 * Render function for kwawingu/signup (shared by the block and the [kwawingu_signup] shortcode).
 *
 * @package KwaWingu\Tours
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! function_exists( 'kwawingu_tours_render_signup' ) ) {
	/**
	 * Render callback for kwawingu/signup.
	 *
	 * @param array<string,mixed> $attributes Block attributes (heading, showName).
	 * @param string              $content    Block inner content (unused).
	 * @return string Escaped HTML.
	 */
	function kwawingu_tours_render_signup( array $attributes, string $content = '' ): string {
		unset( $content );
		return \KwaWingu\Tours\Signup_Form::render( $attributes );
	}
}
