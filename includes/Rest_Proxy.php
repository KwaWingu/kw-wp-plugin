<?php
/**
 * Same-origin REST proxy for the KwaWingu operator API.
 *
 * @package KwaWingu\Tours
 */

namespace KwaWingu\Tours;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Same-origin REST proxy so the browser can use the operator's API without ever
 * seeing the keys. Reads use the public key; writes use the private key — both
 * only ever on the server, inside these handlers.
 */
class Rest_Proxy {

	const NS = 'kwawingu/v1';

	/** Header carrying the guest's per-booking portal token (BookingResult.portalToken). */
	const PORTAL_TOKEN_HEADER = 'X-Portal-Token';

	/**
	 * API client instance.
	 *
	 * @var Api_Client
	 */
	private $api;

	/**
	 * Optional operator notifier.
	 *
	 * @var Notifications|null
	 */
	private $notifications;

	/**
	 * Stores the API client dependency.
	 *
	 * @param Api_Client         $api           API client instance.
	 * @param Notifications|null $notifications Optional operator notifier.
	 */
	public function __construct( Api_Client $api, ?Notifications $notifications = null ) {
		$this->api           = $api;
		$this->notifications = $notifications;
	}

	/**
	 * Hooks the route registration into the REST API init action.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Registers all proxy REST routes under the kwawingu/v1 namespace.
	 */
	public function routes(): void {
		$auth = array( $this, 'check_nonce' );

		// Public: mint a fresh wp_rest nonce so interactive blocks recover on
		// full-page-cached sites where the page-baked nonce has expired.
		register_rest_route(
			self::NS,
			'/nonce',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_nonce' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_search' ),
				'permission_callback' => $auth,
				'args'                => array( 'q' => array( 'sanitize_callback' => 'sanitize_text_field' ) ),
			)
		);
		register_rest_route(
			self::NS,
			'/availability',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_availability' ),
				'permission_callback' => $auth,
				'args'                => array( 'tourSlug' => array( 'sanitize_callback' => array( __CLASS__, 'sanitize_slug' ) ) ),
			)
		);
		register_rest_route(
			self::NS,
			'/calculator/estimate',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_calculator' ),
				'permission_callback' => $auth,
			)
		);
		register_rest_route(
			self::NS,
			'/bookings',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_create_booking' ),
				'permission_callback' => $auth,
			)
		);
		// Guest-scoped routes: the nonce is CSRF protection only, so these two also
		// demand the per-booking portal token — the secret our API issued when the
		// booking was created and validates server-side on every call.
		register_rest_route(
			self::NS,
			'/payment-intent',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_payment_intent' ),
				'permission_callback' => array( $this, 'check_booking_access' ),
			)
		);
		register_rest_route(
			self::NS,
			'/booking',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_booking_lookup' ),
				'permission_callback' => array( $this, 'check_booking_access' ),
			)
		);
		register_rest_route(
			self::NS,
			'/departures',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_departures' ),
				'permission_callback' => $auth,
				'args'                => array( 'tourSlug' => array( 'sanitize_callback' => array( __CLASS__, 'sanitize_slug' ) ) ),
			)
		);
		register_rest_route(
			self::NS,
			'/quote',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_quote' ),
				'permission_callback' => $auth,
			)
		);
		register_rest_route(
			self::NS,
			'/inquiry',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_inquiry' ),
				'permission_callback' => $auth,
			)
		);
		// 1.16: the newsletter sign-up block. Same-origin nonce like the inquiry form; the
		// relay uses the private key server-side and KwaWingu sends the confirmation (double opt-in).
		register_rest_route(
			self::NS,
			'/signup',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_signup' ),
				'permission_callback' => $auth,
			)
		);
	}

	/**
	 * Sanitizes a tour slug REST argument.
	 *
	 * Not `sanitize_title` directly: REST calls a sanitize_callback as
	 * `( $value, $request, $param )`, and sanitize_title's second parameter is a
	 * *fallback title* returned whenever the value is empty — so `?tourSlug=` handed
	 * the handler the WP_REST_Request object, which blew up as "could not be
	 * converted to string" and turned every all-tours departures lookup into a 502.
	 *
	 * @param mixed $value Raw argument.
	 * @return string
	 */
	public static function sanitize_slug( $value ): string {
		return sanitize_title( is_scalar( $value ) ? (string) $value : '' );
	}

	/**
	 * Same-origin (CSRF) check for routes that serve PUBLIC data.
	 *
	 * These routes are deliberately available to any site visitor — they proxy the
	 * operator's public catalogue (search, availability, departures), public pricing
	 * (quote, calculator estimate) and the public booking/inquiry submission forms.
	 * The wp_rest nonce is NOT authentication here: it only proves the call came
	 * from a page this site served (CSRF protection), and write routes are further
	 * rate-limited per visitor. Routes that expose one guest's booking data use
	 * {@see check_booking_access()} instead.
	 *
	 * @param mixed $request The REST request object.
	 * @return bool
	 */
	public function check_nonce( $request ): bool {
		$nonce = is_object( $request ) && method_exists( $request, 'get_header' ) ? (string) $request->get_header( 'X-WP-Nonce' ) : '';
		return (bool) wp_verify_nonce( $nonce, 'wp_rest' );
	}

	/**
	 * Permission for guest-scoped booking routes: nonce (CSRF) + portal token (authz).
	 *
	 * The portal token is the per-booking secret our API returns exactly once, when
	 * the booking is created; the API validates it against the booking on every
	 * forwarded call, so ownership is proven server-side, never by the nonce. A
	 * request without a token is refused outright — there is no ref+email fallback.
	 *
	 * @param mixed $request The REST request object.
	 * @return true|\WP_Error
	 */
	public function check_booking_access( $request ) {
		if ( ! $this->check_nonce( $request ) ) {
			return false;
		}
		$token = is_object( $request ) && is_callable( array( $request, 'get_header' ) ) ? trim( (string) $request->get_header( self::PORTAL_TOKEN_HEADER ) ) : '';
		if ( '' === $token ) {
			return new \WP_Error(
				'portal_token_required',
				__( 'This request needs your booking token. Use the "Manage your booking" link from your confirmation email or booking page.', 'kwawingu-tours' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Returns a fresh wp_rest nonce (public — for cached-page recovery).
	 *
	 * @param \WP_REST_Request $request The REST request object.
	 * @return array<string,string>
	 */
	public function handle_nonce( $request ) {
		unset( $request );
		return array( 'nonce' => wp_create_nonce( 'wp_rest' ) );
	}

	/**
	 * Proxies a tour search request to the KwaWingu API.
	 *
	 * @param \WP_REST_Request $request The REST request object.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function handle_search( $request ) {
		return $this->guard(
			function () use ( $request ) {
				$raw = $this->api->get( '/search', array( 'q' => (string) $request->get_param( 'q' ) ) );
				return self::search_results( $raw );
			}
		);
	}

	/**
	 * Shapes the API's search response for the search block.
	 *
	 * The API answers `{ tours: [...], destinations: [...], ... }` — its `SearchResults`
	 * schema has never had a `data` key — and a tour row carries a slug but no URL,
	 * because the API does not know where this site publishes its tours. The block
	 * reads `data[].url` / `data[].title`, so this resolves each hit to the synced
	 * kwawingu_tour permalink (falling back to the hosted booking page for a tour that has
	 * not been synced yet) and drops hits that resolve to nothing.
	 *
	 * @param array<string,mixed> $raw Decoded API response.
	 * @return array<string,mixed> `{ data: [ { title, slug, url, price, currency } ], total }`.
	 */
	public static function search_results( array $raw ): array {
		$rows = array();
		if ( isset( $raw['tours'] ) && is_array( $raw['tours'] ) ) {
			$rows = $raw['tours'];
		} elseif ( isset( $raw['data'] ) && is_array( $raw['data'] ) ) {
			$rows = $raw['data'];
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$slug = (string) ( $row['slug'] ?? '' );
			$url  = (string) ( $row['url'] ?? '' );
			if ( '' === $url && '' !== $slug ) {
				$url = self::tour_url_for_slug( $slug );
			}
			if ( '' === $url ) {
				continue;
			}
			$price = $row['basePriceAdult'] ?? ( $row['price'] ?? null );
			$out[] = array(
				'title'    => (string) ( $row['title'] ?? $slug ),
				'slug'     => $slug,
				'url'      => $url,
				'price'    => null !== $price ? (int) round( (float) $price ) : null,
				'currency' => (string) ( $row['currency'] ?? '' ),
			);
		}
		return array(
			'data'  => $out,
			'total' => count( $out ),
		);
	}

	/**
	 * The local permalink of the synced tour with this slug, else the hosted booking
	 * page, else empty.
	 *
	 * @param string $slug KwaWingu tour slug.
	 * @return string
	 */
	private static function tour_url_for_slug( string $slug ): string {
		if ( function_exists( 'get_posts' ) ) {
			$ids = get_posts(
				array(
					'post_type'      => Cpt::TOUR,
					'post_status'    => 'publish',
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'meta_key'       => 'kwawingu_tours_slug', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'     => $slug, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
			if ( ! empty( $ids ) && function_exists( 'get_permalink' ) ) {
				$link = get_permalink( (int) $ids[0] );
				if ( is_string( $link ) && '' !== $link ) {
					return $link;
				}
			}
		}
		$operator = ( new Settings() )->get_slug();
		if ( '' === $operator ) {
			return '';
		}
		return Booking::hosted_base() . '/' . rawurlencode( $operator ) . '/tours/' . rawurlencode( $slug );
	}

	/**
	 * Proxies a tour availability request to the KwaWingu API.
	 *
	 * @param \WP_REST_Request $request The REST request object.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function handle_availability( $request ) {
		return $this->guard(
			function () use ( $request ) {
				$slug = (string) $request->get_param( 'tourSlug' );
				return $this->api->get( '/tours/' . rawurlencode( $slug ) . '/availability', self::availability_query( $request ) );
			}
		);
	}

	/**
	 * The query GET /tours/{slug}/availability understands: `month` (YYYY-MM), `date`
	 * (YYYY-MM-DD) and `pax`. Up to 1.14 the proxy forwarded `from` / `to`, which the
	 * API never read, so every call returned the default window; a `from` is still
	 * accepted and read as the month it falls in.
	 *
	 * @param mixed $request The REST request object.
	 * @return array<string,string|int>
	 */
	public static function availability_query( $request ): array {
		$args  = array();
		$month = (string) $request->get_param( 'month' );
		if ( '' === $month ) {
			$month = substr( (string) $request->get_param( 'from' ), 0, 7 );
		}
		if ( 1 === preg_match( '/^\d{4}-\d{2}$/', substr( $month, 0, 7 ) ) ) {
			$args['month'] = substr( $month, 0, 7 );
		}
		$date = (string) $request->get_param( 'date' );
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			$args['date'] = $date;
		}
		$pax = (int) $request->get_param( 'pax' );
		if ( $pax > 0 ) {
			$args['pax'] = min( $pax, 99 );
		}
		return $args;
	}

	/**
	 * Proxies a trip calculator estimate request to the KwaWingu API.
	 *
	 * @param \WP_REST_Request $request The REST request object.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function handle_calculator( $request ) {
		return $this->guard(
			function () use ( $request ) {
				$body = is_array( $request->get_json_params() ) ? $request->get_json_params() : array();
				return $this->api->post( '/calculator/estimate', $body, false );
			}
		);
	}

	/**
	 * Proxies a booking creation request to the KwaWingu API.
	 *
	 * @param \WP_REST_Request $request The REST request object.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function handle_create_booking( $request ) {
		if ( ! $this->rate_ok( 'book' ) ) {
			return new \WP_Error( 'rate_limited', __( 'Too many requests. Please wait a moment.', 'kwawingu-tours' ), array( 'status' => 429 ) );
		}
		$params  = is_array( $request->get_json_params() ) ? $request->get_json_params() : array();
		$body    = self::booking_body( $params );
		$headers = array();
		$key     = self::idempotency_key( $request, $params );
		if ( '' !== $key ) {
			// The API's documented idempotency channel; the body field is the legacy one.
			$headers['Idempotency-Key'] = $key;
		}
		$result = $this->guard(
			function () use ( $body, $headers ) {
				return $this->api->post( '/bookings', $body, true, $headers );
			}
		);
		if ( ! is_wp_error( $result ) && null !== $this->notifications ) {
			$this->notifications->on_booking_created( $body, is_array( $result ) ? $result : array() );
		}
		return $result;
	}

	/** Fields POST /quote accepts (QuoteRequest). */
	const QUOTE_FIELDS = array( 'tourSlug', 'departureId', 'date', 'adults', 'children', 'infants', 'bookingModel', 'accommodationTier', 'promoCode' );

	/** Guest and checkout fields POST /bookings accepts on top of the quote fields (BookingRequest). */
	const BOOKING_FIELDS = array( 'quoteId', 'guestFirstName', 'guestLastName', 'guestEmail', 'guestPhone', 'guestWhatsapp', 'guestNationality', 'specialRequests' );

	/**
	 * Keeps only the QuoteRequest fields, typed the way the API reads them.
	 *
	 * The API casts `adults` straight to an integer, so a string "2" from a form
	 * field must not reach it; unknown keys are dropped rather than forwarded.
	 *
	 * @param array<string,mixed> $params Browser JSON.
	 * @return array<string,mixed>
	 */
	public static function quote_body( array $params ): array {
		$out = array();
		foreach ( self::QUOTE_FIELDS as $field ) {
			if ( ! isset( $params[ $field ] ) || '' === $params[ $field ] || is_array( $params[ $field ] ) ) {
				continue;
			}
			switch ( $field ) {
				case 'adults':
					$out[ $field ] = max( 1, min( 99, (int) $params[ $field ] ) );
					break;
				case 'children':
				case 'infants':
					$out[ $field ] = max( 0, min( 99, (int) $params[ $field ] ) );
					break;
				case 'date':
					$date = (string) $params[ $field ];
					if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
						$out[ $field ] = $date;
					}
					break;
				case 'bookingModel':
					$model = strtoupper( (string) $params[ $field ] );
					if ( in_array( $model, array( 'JOINING', 'PRIVATE', 'GROUP' ), true ) ) {
						$out[ $field ] = $model;
					}
					break;
				default:
					$out[ $field ] = sanitize_text_field( (string) $params[ $field ] );
			}
		}
		return $out;
	}

	/**
	 * QuoteRequest fields plus the guest/checkout fields of a BookingRequest.
	 *
	 * @param array<string,mixed> $params Browser JSON.
	 * @return array<string,mixed>
	 */
	public static function booking_body( array $params ): array {
		$out = self::quote_body( $params );
		foreach ( self::BOOKING_FIELDS as $field ) {
			if ( ! isset( $params[ $field ] ) || is_array( $params[ $field ] ) ) {
				continue;
			}
			$value = 'guestEmail' === $field ? sanitize_email( (string) $params[ $field ] ) : sanitize_text_field( (string) $params[ $field ] );
			if ( '' !== $value ) {
				$out[ $field ] = $value;
			}
		}
		return $out;
	}

	/**
	 * The per-attempt idempotency key: the browser's `Idempotency-Key` header, else the
	 * legacy `idempotencyKey` body field. Letters, digits, `-` and `_`, at most 64.
	 *
	 * @param mixed               $request The REST request object.
	 * @param array<string,mixed> $params  Browser JSON.
	 * @return string Empty when none or malformed.
	 */
	public static function idempotency_key( $request, array $params ): string {
		$key = is_object( $request ) && is_callable( array( $request, 'get_header' ) ) ? (string) $request->get_header( 'Idempotency-Key' ) : '';
		if ( '' === $key && isset( $params['idempotencyKey'] ) && is_scalar( $params['idempotencyKey'] ) ) {
			$key = (string) $params['idempotencyKey'];
		}
		$key = trim( $key );
		return 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $key ) ? $key : '';
	}

	/**
	 * Proxies a payment intent creation request to the KwaWingu API.
	 *
	 * @param \WP_REST_Request $request The REST request object.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function handle_payment_intent( $request ) {
		if ( ! $this->rate_ok( 'pay' ) ) {
			return new \WP_Error( 'rate_limited', __( 'Too many requests. Please wait a moment.', 'kwawingu-tours' ), array( 'status' => 429 ) );
		}
		return $this->guard(
			function () use ( $request ) {
				$ref   = (string) $request->get_param( 'ref' );
				$phone = (string) $request->get_param( 'phone' );
				$token = trim( (string) $request->get_header( self::PORTAL_TOKEN_HEADER ) );
				// The API's payment-intent call authenticates the operator (API key),
				// not the guest — so before creating an intent, prove this caller owns
				// this exact booking: a token-validated lookup of the same ref. A wrong
				// or revoked token makes the lookup throw, and guard() surfaces the
				// API's own refusal; no intent is ever created for a ref the caller
				// could not read.
				$this->api->get( '/bookings/' . rawurlencode( $ref ), array(), 15, array( self::PORTAL_TOKEN_HEADER => $token ) );
				return $this->api->post( '/bookings/' . rawurlencode( $ref ) . '/payment-intent', array( 'phone' => $phone ), true );
			}
		);
	}

	/**
	 * Proxies a booking lookup request to the KwaWingu API.
	 *
	 * The guest is identified by the `X-Portal-Token` header — the per-booking
	 * secret returned as `portalToken` when the booking was created — which the
	 * API validates against the booking. It is forwarded as a header, never as a
	 * query parameter, so it stays out of access logs, CDN logs and Referer
	 * headers. There is no ref+email fallback: {@see check_booking_access()}
	 * refuses tokenless callers before this handler runs.
	 *
	 * @param \WP_REST_Request $request The REST request object.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function handle_booking_lookup( $request ) {
		return $this->guard(
			function () use ( $request ) {
				$ref   = (string) $request->get_param( 'ref' );
				$token = trim( (string) $request->get_header( self::PORTAL_TOKEN_HEADER ) );
				return $this->api->get( '/bookings/' . rawurlencode( $ref ), array(), 15, array( self::PORTAL_TOKEN_HEADER => $token ) );
			}
		);
	}

	/**
	 * List upcoming departures (optionally for one tour).
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function handle_departures( $request ) {
		return $this->guard(
			function () use ( $request ) {
				$slug = (string) $request->get_param( 'tourSlug' );
				if ( '' !== $slug ) {
					return $this->api->get( '/tours/' . rawurlencode( $slug ) . '/departures', array() );
				}
				return $this->api->get( '/departures', array() );
			}
		);
	}

	/**
	 * Price a trip (no booking created).
	 *
	 * POST /quote needs the `quotes:write` scope, which only a secret key can carry —
	 * the API answers `publishable_key_read_only` to the public key, so the on-site
	 * form's live price never appeared. The quote is only ever requested by the
	 * on-site booking form, which already requires the private key.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function handle_quote( $request ) {
		return $this->guard(
			function () use ( $request ) {
				$body = self::quote_body( is_array( $request->get_json_params() ) ? $request->get_json_params() : array() );
				return $this->api->post( '/quote', $body, true );
			}
		);
	}

	/**
	 * Submit a website inquiry to the KwaWingu API.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function handle_inquiry( $request ) {
		if ( ! $this->rate_ok( 'inquiry' ) ) {
			return new \WP_Error( 'rate_limited', __( 'Too many requests. Please wait a moment.', 'kwawingu-tours' ), array( 'status' => 429 ) );
		}
		$params = is_array( $request->get_json_params() ) ? $request->get_json_params() : array();

		$body = array(
			'name'   => sanitize_text_field( (string) ( $params['name'] ?? '' ) ),
			'email'  => sanitize_email( (string) ( $params['email'] ?? '' ) ),
			'adults' => max( 1, (int) ( $params['adults'] ?? 2 ) ),
		);

		$children = (int) ( $params['children'] ?? 0 );
		if ( $children > 0 ) {
			$body['children'] = $children;
		}

		foreach ( array( 'phone', 'message', 'tourSlug' ) as $field ) {
			if ( ! empty( $params[ $field ] ) ) {
				$body[ $field ] = sanitize_text_field( (string) $params[ $field ] );
			}
		}
		// The form field is `date`; the API's InquiryRequest names it `preferredDate` and
		// silently defaults an unknown key to today — so the guest's date was being lost.
		$date = sanitize_text_field( (string) ( $params['preferredDate'] ?? ( $params['date'] ?? '' ) ) );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			$body['preferredDate'] = $date;
		}

		$result = $this->guard(
			function () use ( $body ) {
				return $this->api->post( '/inquiries', $body, true );
			}
		);

		if ( ! is_wp_error( $result ) && null !== $this->notifications ) {
			$this->notifications->on_inquiry_created( $body );
		}

		return $result;
	}

	/**
	 * Relays a newsletter sign-up to KwaWingu (POST /signup, private key).
	 *
	 * Consent must be ticked (refused here before anything leaves the site); a filled honeypot is
	 * answered as a success and nothing is sent. The visitor's connection address goes along only
	 * for KwaWingu's per-visitor limit. The answer is the same whatever KwaWingu did with the address.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function handle_signup( $request ) {
		$params = is_array( $request->get_json_params() ) ? $request->get_json_params() : array();
		$done   = array(
			'status'  => 'check_email',
			'message' => __( 'Almost done. Check your email and press the confirm button.', 'kwawingu-tours' ),
		);
		if ( '' !== trim( (string) ( $params['kwawingu_tours_hp'] ?? '' ) ) ) {
			return $done;
		}
		if ( ! $this->rate_ok( 'signup' ) ) {
			return new \WP_Error( 'rate_limited', __( 'Too many requests. Please wait a moment.', 'kwawingu-tours' ), array( 'status' => 429 ) );
		}
		$email = sanitize_email( (string) ( $params['email'] ?? '' ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return new \WP_Error( 'invalid_email', __( 'Please enter a valid email address.', 'kwawingu-tours' ), array( 'status' => 400 ) );
		}
		if ( true !== ( $params['consent'] ?? false ) && '1' !== (string) ( $params['consent'] ?? '' ) ) {
			return new \WP_Error( 'consent_required', __( 'Please tick the box to agree to the emails.', 'kwawingu-tours' ), array( 'status' => 400 ) );
		}
		$body = array(
			'email'    => $email,
			'consent'  => true,
			'guide'    => ! empty( $params['guide'] ),
			'language' => 'sw' === ( $params['language'] ?? '' ) ? 'sw' : 'en',
		);
		$name = sanitize_text_field( (string) ( $params['name'] ?? '' ) );
		if ( '' !== $name ) {
			$body['name'] = substr( $name, 0, 120 );
		}
		$post_id = Blog_Sync::clean_id( (string) ( $params['postId'] ?? '' ) );
		if ( '' !== $post_id ) {
			$body['postId'] = $post_id;
		}
		$ip = $this->client_ip();
		if ( 'anon' !== $ip ) {
			$body['visitorIp'] = $ip;
		}
		$result = $this->guard(
			function () use ( $body ) {
				return $this->api->post( '/signup', $body, true );
			}
		);
		return is_wp_error( $result ) ? $result : $done;
	}

	/**
	 * Run an API call, mapping Api_Exception to a WP_Error with the API code/status.
	 * Also catches any other \Throwable to prevent raw 500s leaking internals.
	 *
	 * @param callable $callback The API call to execute.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function guard( callable $callback ) {
		try {
			$out = $callback();
			Api_Status::record_success();
			return $out;
		} catch ( Api_Exception $e ) {
			Api_Status::record_failure( $e );
			$status = $e->get_status() >= 400 ? $e->get_status() : 502;
			$code   = '' !== $e->get_code_string() ? $e->get_code_string() : 'api_error';
			// The body reaches the visitor's browser: it carries the visitor-safe
			// sentence. The owner's sentence (plan, key, slug) is added only when the
			// caller is an administrator, so a logged-in owner testing the site
			// sees the fix rather than a generic "unavailable".
			$data = array( 'status' => $status );
			// 409 price_changed carries the re-priced quote: hand the browser the new
			// total and quoteId so the guest can accept it without starting again.
			$details = $e->get_details();
			if ( 'price_changed' === $e->get_code_string() && isset( $details['quote'] ) && is_array( $details['quote'] ) ) {
				$data['quote'] = array_intersect_key(
					$details['quote'],
					array_flip( array( 'quoteId', 'quotedAmount', 'totalAmount', 'totalAmountMinor', 'quotedAmountMinor', 'currency' ) )
				);
			}
			if ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) ) {
				$data['owner_message'] = Api_Status::owner_message( $e );
			}
			return new \WP_Error( $code, Api_Status::visitor_message( $e ), $data );
		} catch ( \Throwable $e ) {
			// Do NOT surface $e->getMessage() — avoids leaking internals. It goes to the
			// debug log instead, so a site owner with WP_DEBUG_LOG can see what failed.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'KwaWingu Tours proxy: ' . get_class( $e ) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			return new \WP_Error( 'proxy_error', __( 'The request could not be completed.', 'kwawingu-tours' ), array( 'status' => 502 ) );
		}
	}

	/**
	 * Simple per-visitor rate limit for write routes: 20 per 10 minutes.
	 *
	 * @param string $bucket Rate-limit bucket name.
	 * @return bool
	 */
	private function rate_ok( string $bucket ): bool {
		if ( ! function_exists( 'get_transient' ) ) {
			return true;
		}
		$ip  = $this->client_ip();
		$key = 'kwawingu_tours_rl_' . $bucket . '_' . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= 20 ) {
			return false;
		}
		set_transient( $key, $n + 1, 10 * MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * Client IP for rate-limiting.
	 *
	 * Only REMOTE_ADDR is used: it is the address of the connection itself and
	 * cannot be set by the visitor. Forwarding headers (X-Forwarded-For,
	 * CF-Connecting-IP and the like) are never read here, because any client can
	 * send them and rotate the value to step around the limit.
	 *
	 * A site that sits behind a reverse proxy or CDN it controls sees the proxy's
	 * address in REMOTE_ADDR. Such a site should restore the real address at the
	 * server level (nginx real_ip, Apache mod_remoteip), or return it from the
	 * `kwawingu_tours_client_ip` filter after checking that the request came from
	 * its own proxy.
	 *
	 * @return string
	 */
	private function client_ip(): string {
		$ip = '';
		if ( isset( $_SERVER['REMOTE_ADDR'] ) ) {
			$ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
		}

		/**
		 * Filters the visitor IP used for the booking, payment and inquiry rate limit.
		 *
		 * Only return an address taken from a forwarding header when the request
		 * reached WordPress through a proxy you trust.
		 *
		 * @param string $ip The connection address (REMOTE_ADDR).
		 */
		$ip = (string) apply_filters( 'kwawingu_tours_client_ip', $ip );

		if ( false === filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return 'anon';
		}
		return $ip;
	}
}
