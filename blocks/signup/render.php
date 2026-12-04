<?php
/**
 * WP block template for kwawingu/signup.
 *
 * @package KwaWingu\Tours
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/render-fn.php';
$kwawingu_tours_attrs = isset( $attributes ) && is_array( $attributes ) ? $attributes : array();
echo kwawingu_tours_render_signup( $kwawingu_tours_attrs ); // phpcs:ignore WordPress.Security.EscapeOutput -- Signup_Form::markup() escapes every value.
