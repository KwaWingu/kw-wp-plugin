<?php
/**
 * Thin HTTP client for the KwaWingu per-operator developer API.
 *
 * @package KwaWingu\Tours
 */

namespace KwaWingu\Tours;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Thin client for the KwaWingu per-operator developer API (server-side only).
 */
class Api_Client {

	/**
	 * Plugin settings instance.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Stores the settings dependency.
	 *
	 * @param Settings $settings Plugin settings instance.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * GET a path under /api/v1/{slug}. Returns the decoded JSON body.
	 *
	 * @param string               $path    API path relative to the slug root.
	 * @param array<string,mixed>  $query   Optional query parameters.
	 * @param int                  $timeout Request timeout in seconds. Front-end reads pass
	 *                                      a short one so a slow API cannot stall a page.
	 * @param array<string,string> $headers Extra request headers — e.g. the guest's
	 *                                      `X-Portal-Token`, which identifies a booking
	 *                                      without putting a secret in the query string.
	 * @return array<string,mixed>
	 * @throws Api_Exception When the API request fails or returns a non-2xx status.
	 */
	public function get( string $path, array $query = array(), int $timeout = 15, array $headers = array() ): array {
		$slug = $this->settings->get_slug();
		$key  = $this->settings->get_public_key();
		if ( '' === $slug || '' === $key ) {
			throw new Api_Exception( 'KwaWingu Tours is not configured (slug or public key missing).', 0 );
		}

		$url = KWAWINGU_TOURS_API_BASE . '/' . rawurlencode( $slug ) . '/' . ltrim( $path, '/' );
		if ( ! empty( $query ) ) {
			$url = add_query_arg( $query, $url );
		}

		$response = wp_remote_get(
			esc_url_raw( $url ),
			array(
				'timeout' => max( 1, $timeout ),
				'headers' => array_merge(
					$headers,
					array(
						'X-API-Key' => $key,
						'Accept'    => 'application/json',
					)
				),
			)
		);

		return $this->handle_response( $response );
	}

	/**
	 * POST JSON to a path under /api/v1/{slug}. Uses the private key by default.
	 *
	 * @param string               $path            API path relative to the slug root.
	 * @param array<string,mixed>  $body            JSON request body.
	 * @param bool                 $use_private_key Whether to authenticate with the private key.
	 * @param array<string,string> $headers         Extra request headers, e.g. `Idempotency-Key`.
	 *                                              They never replace the key or content type.
	 * @return array<string,mixed>
	 * @throws Api_Exception When the API request fails or returns a non-2xx status.
	 */
	public function post( string $path, array $body, bool $use_private_key = true, array $headers = array() ): array {
		$slug = $this->settings->get_slug();
		$key  = $use_private_key ? $this->settings->get_private_key() : $this->settings->get_public_key();
		if ( '' === $slug || '' === $key ) {
			throw new Api_Exception( 'KwaWingu Tours is not configured (slug or API key missing).', 0 );
		}
		$url = KWAWINGU_TOURS_API_BASE . '/' . rawurlencode( $slug ) . '/' . ltrim( $path, '/' );

		$response = wp_remote_post(
			esc_url_raw( $url ),
			array(
				'timeout' => 20,
				'headers' => array_merge(
					$headers,
					array(
						'X-API-Key'    => $key,
						'Content-Type' => 'application/json',
						'Accept'       => 'application/json',
					)
				),
				'body'    => wp_json_encode( $body ),
			)
		);
		return $this->handle_response( $response );
	}

	/**
	 * Parses a wp_remote_* response and returns the decoded JSON body.
	 *
	 * @param mixed $response WP_Error or the wp_remote_* response array.
	 * @return array<string,mixed>
	 * @throws Api_Exception When the request errored or returned a non-2xx status.
	 */
	private function handle_response( $response ): array {
		if ( is_wp_error( $response ) ) {
			$reason = method_exists( $response, 'get_error_message' ) ? $response->get_error_message() : '';
			throw new Api_Exception( esc_html( 'Request to KwaWingu API failed' . ( '' !== $reason ? ': ' . $reason : '.' ) ), 0 );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = (string) wp_remote_retrieve_body( $response );
		$json   = json_decode( $body, true );

		if ( $status < 200 || $status >= 300 ) {
			$code_string = '';
			$message     = 'KwaWingu API returned status ' . $status . '.';
			if ( is_array( $json ) && isset( $json['error'] ) && is_array( $json['error'] ) ) {
				// The Developer API's documented envelope: { "error": { "code", "message" } }.
				$code_string = (string) ( $json['error']['code'] ?? '' );
				$message     = (string) ( $json['error']['message'] ?? $message );
			} elseif ( is_array( $json ) && isset( $json['error'] ) && is_string( $json['error'] ) ) {
				// The platform-wide refusal for an account with no plan in force answers
				// { "error": "PLAN_REQUIRED", "message": "..." } (a string, not the envelope).
				$code_string = strtolower( $json['error'] );
				$message     = (string) ( $json['message'] ?? $message );
			}
			// The decoded body rides along as data (never printed): 409 price_changed carries
			// the re-priced quote there. The printable parts stay escaped.
			$error = new Api_Exception( esc_html( $message ), (int) $status, esc_html( $code_string ), is_array( $json ) ? $json : array() );
			throw $error;
		}

		if ( ! is_array( $json ) ) {
			throw new Api_Exception( 'KwaWingu API returned an invalid JSON body.', (int) $status );
		}

		return $json;
	}

	/**
	 * Fetches the /site bundle (tours with full detail, destinations) for the configured slug.
	 *
	 * @return array<string,mixed>
	 */
	public function get_site(): array {
		// Only the sections the sync reads: the full bundle also carries the gallery,
		// team, reviews and legal pages, which is megabytes for a large operator.
		return $this->get( '/site', array( 'include' => 'profile,tours,destinations' ), 30 );
	}
}
