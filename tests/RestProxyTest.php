<?php
namespace KwaWingu\Tours\Tests {

    use Brain\Monkey;
    use Brain\Monkey\Functions;
    use KwaWingu\Tours\Api_Client;
    use KwaWingu\Tours\Rest_Proxy;
    use Mockery;
    use PHPUnit\Framework\TestCase;

    class RestProxyTest extends TestCase {
        protected function setUp(): void {
            parent::setUp();
            Monkey\setUp();
            Functions\when( 'wp_specialchars_decode' )->alias( static function ( $t ) { return html_entity_decode( (string) $t, ENT_QUOTES ); } );
            Functions\when( 'rest_ensure_response' )->returnArg();
            Functions\when( 'get_option' )->justReturn( false );
            Functions\when( 'update_option' )->justReturn( true );
            Functions\when( 'delete_option' )->justReturn( true );
            Functions\when( '__' )->returnArg();
            Functions\when( 'current_user_can' )->justReturn( false );
        }
        protected function tearDown(): void { Monkey\tearDown(); Mockery::close(); parent::tearDown(); }

        public function test_register_hooks_rest_api_init(): void {
            ( new Rest_Proxy( Mockery::mock( Api_Client::class ) ) )->register();
            $this->assertNotFalse( has_action( 'rest_api_init' ) );
        }

        public function test_search_reshapes_the_api_tours_section_into_data_with_local_urls(): void {
            // The API's SearchResults schema is { tours: [...] } with no url per tour. The
            // block reads data[].url, so the proxy resolves each slug to the synced post.
            $api = Mockery::mock( Api_Client::class );
            $api->shouldReceive( 'get' )->once()->with( '/search', array( 'q' => 'safari' ) )
                ->andReturn(
                    array(
                        'tours'        => array(
                            array( 'title' => 'Safari', 'slug' => 'safari', 'basePriceAdult' => 450000.0, 'currency' => 'TZS' ),
                        ),
                        'destinations' => array( array( 'name' => 'Serengeti' ) ),
                        'total'        => 1,
                    )
                );
            Functions\when( 'get_posts' )->justReturn( array( 7 ) );
            Functions\when( 'get_permalink' )->justReturn( 'https://example.test/tours/safari/' );

            $req = Mockery::mock();
            $req->shouldReceive( 'get_param' )->with( 'q' )->andReturn( 'safari' );

            $out = ( new Rest_Proxy( $api ) )->handle_search( $req );
            $this->assertSame(
                array(
                    array(
                        'title'    => 'Safari',
                        'slug'     => 'safari',
                        'url'      => 'https://example.test/tours/safari/',
                        'price'    => 450000,
                        'currency' => 'TZS',
                    ),
                ),
                $out['data']
            );
            $this->assertSame( 1, $out['total'] );
        }

        public function test_search_falls_back_to_the_hosted_booking_page_for_an_unsynced_tour(): void {
            Functions\when( 'get_posts' )->justReturn( array() );
            Functions\when( 'get_option' )->justReturn( array( 'slug' => 'acme' ) );

            $out = Rest_Proxy::search_results( array( 'tours' => array( array( 'title' => 'New', 'slug' => 'new-tour' ) ) ) );

            $this->assertSame( 'https://tours.kwawingu.com/acme/tours/new-tour', $out['data'][0]['url'] );
        }

        public function test_search_drops_rows_it_cannot_link_and_accepts_a_data_envelope(): void {
            Functions\when( 'get_posts' )->justReturn( array() );
            // No operator slug configured and no slug on the row: nothing to link to.
            $out = Rest_Proxy::search_results( array( 'data' => array( array( 'title' => 'Orphan' ), array( 'title' => 'Linked', 'url' => 'https://x.test/t' ) ) ) );

            $this->assertCount( 1, $out['data'] );
            $this->assertSame( 'Linked', $out['data'][0]['title'] );
        }

        public function test_payment_intent_verifies_booking_ownership_then_creates_the_intent(): void {
            // Rate limiting runs when get_transient exists; another test file may have
            // defined it already, so stub it here rather than depend on test order.
            Functions\when( 'get_transient' )->justReturn( 0 );
            Functions\when( 'set_transient' )->justReturn( true );

            $api = Mockery::mock( Api_Client::class );
            // The API's payment-intent call authenticates the operator, not the guest,
            // so the proxy first proves ownership: a token-validated lookup of the ref.
            $api->shouldReceive( 'get' )->once()
                ->with( '/bookings/KWG-1', array(), 15, array( 'X-Portal-Token' => 'tok-1' ) )
                ->andReturn( array( 'ref' => 'KWG-1' ) );
            $api->shouldReceive( 'post' )->once()
                ->with( '/bookings/KWG-1/payment-intent', array( 'phone' => '255700' ), true )
                ->andReturn( array( 'reference' => 'r', 'paymentUrl' => '' ) );

            $req = Mockery::mock();
            $req->shouldReceive( 'get_param' )->with( 'ref' )->andReturn( 'KWG-1' );
            $req->shouldReceive( 'get_param' )->with( 'phone' )->andReturn( '255700' );
            $req->shouldReceive( 'get_header' )->with( 'X-Portal-Token' )->andReturn( 'tok-1' );

            $out = ( new Rest_Proxy( $api ) )->handle_payment_intent( $req );
            $this->assertSame( 'r', $out['reference'] );
        }

        public function test_payment_intent_creates_nothing_when_the_token_does_not_own_the_ref(): void {
            Functions\when( 'get_transient' )->justReturn( 0 );
            Functions\when( 'set_transient' )->justReturn( true );

            $api = Mockery::mock( Api_Client::class );
            $api->shouldReceive( 'get' )->once()
                ->with( '/bookings/KWG-1', array(), 15, array( 'X-Portal-Token' => 'wrong' ) )
                ->andThrow( new \KwaWingu\Tours\Api_Exception( 'Booking not found.', 404, 'not_found' ) );
            $api->shouldNotReceive( 'post' );

            $req = Mockery::mock();
            $req->shouldReceive( 'get_param' )->with( 'ref' )->andReturn( 'KWG-1' );
            $req->shouldReceive( 'get_param' )->with( 'phone' )->andReturn( '255700' );
            $req->shouldReceive( 'get_header' )->with( 'X-Portal-Token' )->andReturn( 'wrong' );

            $out = ( new Rest_Proxy( $api ) )->handle_payment_intent( $req );
            $this->assertInstanceOf( \WP_Error::class, $out );
            $this->assertSame( 404, $out->data['status'] );
        }

        public function test_booking_access_is_refused_without_a_portal_token(): void {
            Functions\when( 'wp_verify_nonce' )->justReturn( true );
            $req = Mockery::mock();
            $req->shouldReceive( 'get_header' )->with( 'X-WP-Nonce' )->andReturn( 'good' );
            $req->shouldReceive( 'get_header' )->with( 'X-Portal-Token' )->andReturn( '' );

            $out = ( new Rest_Proxy( Mockery::mock( Api_Client::class ) ) )->check_booking_access( $req );

            $this->assertInstanceOf( \WP_Error::class, $out );
            $this->assertSame( 403, $out->data['status'] );
            $this->assertStringContainsString( 'confirmation email', $out->message );
        }

        public function test_booking_access_keeps_the_nonce_as_csrf_protection(): void {
            Functions\when( 'wp_verify_nonce' )->justReturn( false );
            $req = Mockery::mock();
            $req->shouldReceive( 'get_header' )->with( 'X-WP-Nonce' )->andReturn( 'bad' );
            $req->shouldReceive( 'get_header' )->with( 'X-Portal-Token' )->andReturn( 'tok-1' );

            $this->assertFalse( ( new Rest_Proxy( Mockery::mock( Api_Client::class ) ) )->check_booking_access( $req ) );
        }

        public function test_booking_access_passes_with_nonce_and_token(): void {
            Functions\when( 'wp_verify_nonce' )->justReturn( true );
            $req = Mockery::mock();
            $req->shouldReceive( 'get_header' )->with( 'X-WP-Nonce' )->andReturn( 'good' );
            $req->shouldReceive( 'get_header' )->with( 'X-Portal-Token' )->andReturn( ' tok-1 ' );

            $this->assertTrue( ( new Rest_Proxy( Mockery::mock( Api_Client::class ) ) )->check_booking_access( $req ) );
        }

        public function test_booking_lookup_forwards_the_portal_token_as_a_header_not_a_query_param(): void {
            $api = Mockery::mock( Api_Client::class );
            $api->shouldReceive( 'get' )->once()
                ->with( '/bookings/KWG-1', array(), 15, array( 'X-Portal-Token' => 'tok-1' ) )
                ->andReturn( array( 'status' => 'paid' ) );

            $req = Mockery::mock();
            $req->shouldReceive( 'get_param' )->with( 'ref' )->andReturn( 'KWG-1' );
            // Even if a stale client sends an email too, it is never read or forwarded.
            $req->shouldReceive( 'get_header' )->with( 'X-Portal-Token' )->andReturn( ' tok-1 ' );

            $out = ( new Rest_Proxy( $api ) )->handle_booking_lookup( $req );
            $this->assertSame( 'paid', $out['status'] );
        }

        public function test_booking_lookup_surfaces_the_api_refusal_for_a_wrong_token(): void {
            $api = Mockery::mock( Api_Client::class );
            $api->shouldReceive( 'get' )->once()
                ->with( '/bookings/KWG-1', array(), 15, array( 'X-Portal-Token' => 'wrong' ) )
                ->andThrow( new \KwaWingu\Tours\Api_Exception( 'Booking not found.', 404, 'not_found' ) );

            $req = Mockery::mock();
            $req->shouldReceive( 'get_param' )->with( 'ref' )->andReturn( 'KWG-1' );
            $req->shouldReceive( 'get_header' )->with( 'X-Portal-Token' )->andReturn( 'wrong' );

            $out = ( new Rest_Proxy( $api ) )->handle_booking_lookup( $req );
            $this->assertInstanceOf( \WP_Error::class, $out );
            $this->assertSame( 404, $out->data['status'] );
        }

        public function test_handler_returns_wp_error_on_api_exception(): void {
            $api = Mockery::mock( Api_Client::class );
            $api->shouldReceive( 'get' )->andThrow( new \KwaWingu\Tours\Api_Exception( 'nope', 403, 'api_access_required' ) );
            $captured = null;
            Functions\when( 'is_wp_error' )->justReturn( false );
            // WP_Error is stubbed globally below; capture its construction args.
            $req = Mockery::mock();
            $req->shouldReceive( 'get_param' )->andReturn( 'x' );
            $out = ( new Rest_Proxy( $api ) )->handle_search( $req );
            $this->assertInstanceOf( \WP_Error::class, $out );
        }

        public function test_entitlement_refusal_is_hidden_from_visitors(): void {
            $api = Mockery::mock( Api_Client::class );
            $api->shouldReceive( 'get' )->andThrow( new \KwaWingu\Tours\Api_Exception( 'Enable API access in your dashboard to use the API.', 403, 'api_access_required' ) );
            $req = Mockery::mock();
            $req->shouldReceive( 'get_param' )->andReturn( 'x' );

            $out = ( new Rest_Proxy( $api ) )->handle_search( $req );

            $this->assertSame( 'api_access_required', $out->code );
            $this->assertSame( 403, $out->data['status'] );
            $this->assertStringNotContainsString( 'API', $out->message );
            $this->assertStringContainsString( 'not available at the moment', $out->message );
            $this->assertArrayNotHasKey( 'owner_message', $out->data );
        }

        public function test_entitlement_refusal_tells_a_logged_in_admin_the_fix(): void {
            Functions\when( 'current_user_can' )->justReturn( true );
            $recorded = null;
            Functions\when( 'update_option' )->alias( static function ( $k, $v ) use ( &$recorded ) { $recorded = $v; return true; } );
            $api = Mockery::mock( Api_Client::class );
            $api->shouldReceive( 'get' )->andThrow( new \KwaWingu\Tours\Api_Exception( 'nope', 403, 'api_access_required' ) );
            $req = Mockery::mock();
            $req->shouldReceive( 'get_param' )->andReturn( 'x' );

            $out = ( new Rest_Proxy( $api ) )->handle_search( $req );

            $this->assertStringContainsString( 'API access is not active', $out->data['owner_message'] );
            $this->assertSame( 'entitlement', $recorded['kind'] );
        }

        public function test_rate_limit_asks_the_visitor_to_retry_and_keeps_429(): void {
            $api = Mockery::mock( Api_Client::class );
            $api->shouldReceive( 'get' )->andThrow( new \KwaWingu\Tours\Api_Exception( 'Too many requests', 429, 'rate_limited' ) );
            $req = Mockery::mock();
            $req->shouldReceive( 'get_param' )->andReturn( 'x' );

            $out = ( new Rest_Proxy( $api ) )->handle_search( $req );

            $this->assertSame( 429, $out->data['status'] );
            $this->assertStringContainsString( 'try again in a moment', $out->message );
        }

        public function test_business_refusal_reaches_the_visitor_verbatim(): void {
            $api = Mockery::mock( Api_Client::class );
            $api->shouldReceive( 'get' )->andThrow( new \KwaWingu\Tours\Api_Exception( 'That departure is sold out.', 409, 'hold_unavailable' ) );
            $req = Mockery::mock();
            $req->shouldReceive( 'get_param' )->andReturn( 'x' );

            $out = ( new Rest_Proxy( $api ) )->handle_search( $req );

            $this->assertSame( 'hold_unavailable', $out->code );
            $this->assertSame( 'That departure is sold out.', $out->message );
        }

	public function test_departures_forwards_to_tour_departures(): void {
		$api = \Mockery::mock( \KwaWingu\Tours\Api_Client::class );
		$api->shouldReceive( 'get' )->once()->with( '/tours/safari/departures', array() )
			->andReturn( array( 'data' => array( array( 'id' => 'D1' ) ) ) );
		$req = \Mockery::mock();
		$req->shouldReceive( 'get_param' )->with( 'tourSlug' )->andReturn( 'safari' );
		$out = ( new \KwaWingu\Tours\Rest_Proxy( $api ) )->handle_departures( $req );
		$this->assertSame( 'D1', $out['data'][0]['id'] );
	}

	public function test_availability_forwards_month_date_and_pax_not_from_to(): void {
		// GET /tours/{slug}/availability reads month (YYYY-MM), date and pax. The old
		// from/to pair was silently ignored by the API.
		$api = \Mockery::mock( \KwaWingu\Tours\Api_Client::class );
		$api->shouldReceive( 'get' )->once()
			->with( '/tours/safari/availability', array( 'month' => '2026-12', 'pax' => 3 ) )
			->andReturn( array( 'dates' => array() ) );
		$req = \Mockery::mock();
		$req->shouldReceive( 'get_param' )->andReturnUsing( static function ( $k ) {
			$p = array( 'tourSlug' => 'safari', 'month' => '', 'from' => '2026-12-01', 'date' => '', 'pax' => '3' );
			return $p[ $k ] ?? null;
		} );
		$out = ( new \KwaWingu\Tours\Rest_Proxy( $api ) )->handle_availability( $req );
		$this->assertSame( array(), $out['dates'] );
	}

	public function test_booking_body_keeps_only_api_fields_with_api_types(): void {
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_email' )->returnArg();
		$body = Rest_Proxy::booking_body(
			array(
				'tourSlug'          => 'kili',
				'date'              => '2027-01-10',
				'bookingModel'      => 'private',
				'accommodationTier' => 'Luxury',
				'adults'            => '2',
				'children'          => '1',
				'quoteId'           => 'q-1',
				'guestFirstName'    => 'Asha',
				'guestEmail'        => 'asha@example.test',
				'apiAuthenticated'  => true,
				'operatorSlug'      => 'someone-else',
				'departureId'       => '',
			)
		);
		$this->assertSame(
			array(
				'tourSlug'          => 'kili',
				'date'              => '2027-01-10',
				'adults'            => 2,
				'children'          => 1,
				'bookingModel'      => 'PRIVATE',
				'accommodationTier' => 'Luxury',
				'quoteId'           => 'q-1',
				'guestFirstName'    => 'Asha',
				'guestEmail'        => 'asha@example.test',
			),
			$body
		);
	}

	public function test_create_booking_sends_the_idempotency_key_as_a_header(): void {
		Functions\when( 'get_transient' )->justReturn( 0 );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'is_wp_error' )->justReturn( false );
		$api = \Mockery::mock( \KwaWingu\Tours\Api_Client::class );
		$api->shouldReceive( 'post' )->once()
			->with( '/bookings', array( 'departureId' => 'D1', 'adults' => 2, 'quoteId' => 'q-1' ), true, array( 'Idempotency-Key' => 'wp-abc_123' ) )
			->andReturn( array( 'booking' => array( 'ref' => 'KWG-1' ), 'portalToken' => 't' ) );
		$req = \Mockery::mock();
		$req->shouldReceive( 'get_json_params' )->andReturn( array( 'departureId' => 'D1', 'adults' => 2, 'quoteId' => 'q-1', 'idempotencyKey' => 'ignored-when-header' ) );
		$req->shouldReceive( 'get_header' )->with( 'Idempotency-Key' )->andReturn( 'wp-abc_123' );
		$out = ( new Rest_Proxy( $api ) )->handle_create_booking( $req );
		$this->assertSame( 'KWG-1', $out['booking']['ref'] );
	}

	public function test_malformed_idempotency_key_is_not_forwarded(): void {
		$req = \Mockery::mock();
		$req->shouldReceive( 'get_header' )->andReturn( "bad key\n" );
		$this->assertSame( '', Rest_Proxy::idempotency_key( $req, array() ) );
		$none = \Mockery::mock();
		$none->shouldReceive( 'get_header' )->andReturn( '' );
		$this->assertSame( 'legacy-1', Rest_Proxy::idempotency_key( $none, array( 'idempotencyKey' => 'legacy-1' ) ) );
	}

	public function test_price_changed_hands_the_new_quote_to_the_browser(): void {
		Functions\when( 'get_transient' )->justReturn( 0 );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_email' )->returnArg();
		$api = \Mockery::mock( \KwaWingu\Tours\Api_Client::class );
		$api->shouldReceive( 'post' )->andThrow(
			new \KwaWingu\Tours\Api_Exception(
				'The price changed since this quote was issued. Show the guest the new total and re-submit with the new quoteId.',
				409,
				'price_changed',
				array(
					'error' => array( 'code' => 'price_changed' ),
					'quote' => array( 'quoteId' => 'q-2', 'totalAmount' => 5100, 'totalAmountMinor' => 510000, 'currency' => 'USD', 'secret' => 'x' ),
				)
			)
		);
		$req = \Mockery::mock();
		$req->shouldReceive( 'get_json_params' )->andReturn( array( 'tourSlug' => 'kili', 'quoteId' => 'q-1' ) );
		$req->shouldReceive( 'get_header' )->andReturn( '' );
		$out = ( new Rest_Proxy( $api ) )->handle_create_booking( $req );

		$this->assertSame( 'price_changed', $out->code );
		$this->assertSame( 409, $out->data['status'] );
		$this->assertSame( 'q-2', $out->data['quote']['quoteId'] );
		$this->assertArrayNotHasKey( 'secret', $out->data['quote'] );
		$this->assertStringNotContainsString( 'quoteId', $out->message ); // guest wording, not the integrator's
	}

	public function test_quote_forwards_body_with_private_key(): void {
		// POST /quote needs quotes:write, a scope only a secret key can hold; the API
		// answers the public key with 403 publishable_key_read_only.
		$api = \Mockery::mock( \KwaWingu\Tours\Api_Client::class );
		$api->shouldReceive( 'post' )->once()
			->with( '/quote', array( 'tourSlug' => 'safari', 'adults' => 2 ), true )
			->andReturn( array( 'data' => array( 'total' => 900000 ) ) );
		$req = \Mockery::mock();
		$req->shouldReceive( 'get_json_params' )->andReturn( array( 'tourSlug' => 'safari', 'adults' => 2, 'operatorSlug' => 'other' ) );
		Functions\when( 'sanitize_text_field' )->returnArg();
		$out = ( new \KwaWingu\Tours\Rest_Proxy( $api ) )->handle_quote( $req );
		$this->assertSame( 900000, $out['data']['total'] );
	}

	public function test_slug_sanitizer_ignores_the_request_object_rest_passes_as_second_arg(): void {
		// REST calls sanitize callbacks as ( $value, $request, $param ). sanitize_title()
		// treats arg 2 as a fallback title for an empty value, so wiring it directly
		// returned the WP_REST_Request object for `?tourSlug=`.
		Functions\when( 'sanitize_title' )->alias( static function ( $title, $fallback = '' ) {
			return '' === $title ? $fallback : strtolower( $title );
		} );
		$request = Mockery::mock();
		$this->assertSame( '', Rest_Proxy::sanitize_slug( '' ) );
		$this->assertSame( '', call_user_func( array( Rest_Proxy::class, 'sanitize_slug' ), '', $request, 'tourSlug' ) );
		$this->assertSame( 'kili', call_user_func( array( Rest_Proxy::class, 'sanitize_slug' ), 'Kili', $request, 'tourSlug' ) );
		$this->assertSame( '', Rest_Proxy::sanitize_slug( $request ) );
	}

	public function test_nonce_endpoint_returns_fresh_nonce(): void {
		Functions\when( 'wp_create_nonce' )->justReturn( 'fresh123' );
		$out = ( new Rest_Proxy( Mockery::mock( Api_Client::class ) ) )->handle_nonce( Mockery::mock() );
		$this->assertSame( array( 'nonce' => 'fresh123' ), $out );
	}

        public function test_generic_throwable_maps_to_proxy_error(): void {
            Functions\when( '__' )->returnArg();

            $api = Mockery::mock( Api_Client::class );
            $api->shouldReceive( 'get' )->andThrow( new \RuntimeException( 'boom' ) );

            $req = Mockery::mock();
            $req->shouldReceive( 'get_param' )->andReturn( 'x' );

            $out = ( new Rest_Proxy( $api ) )->handle_search( $req );
            $this->assertInstanceOf( \WP_Error::class, $out );
            $this->assertSame( 'proxy_error', $out->code );
            $this->assertSame( 502, $out->data['status'] );
        }

	public function test_inquiry_forwards_to_inquiries_with_private_key(): void {
		$api = \Mockery::mock( \KwaWingu\Tours\Api_Client::class );
		$api->shouldReceive( 'post' )->once()
			->with( '/inquiries', \Mockery::on( function ( $body ) {
				// The form's `date` must reach the API as `preferredDate` (its InquiryRequest
				// field); an unknown `date` key was silently dropped and defaulted to today.
				return isset( $body['name'] ) && isset( $body['email'] )
					&& '2026-10-05' === ( $body['preferredDate'] ?? null )
					&& ! array_key_exists( 'date', $body );
			} ), true )
			->andReturn( array( 'status' => 'received' ) );

		$req = \Mockery::mock();
		$req->shouldReceive( 'get_json_params' )->andReturn( array(
			'name'    => 'Jane Doe',
			'email'   => 'jane@example.com',
			'adults'  => 2,
			'message' => 'Hello',
			'date'    => '2026-10-05',
		) );

		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'get_transient' )->justReturn( 0 );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'is_wp_error' )->justReturn( false );

		$out = ( new \KwaWingu\Tours\Rest_Proxy( $api ) )->handle_inquiry( $req );
		$this->assertSame( 'received', $out['status'] );
	}

	public function test_inquiry_rejected_when_rate_limited(): void {
		$api = \Mockery::mock( \KwaWingu\Tours\Api_Client::class );
		$api->shouldNotReceive( 'post' );

		$req = \Mockery::mock();
		$req->shouldReceive( 'get_json_params' )->andReturn( array() );

		Functions\when( 'get_transient' )->justReturn( 20 );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( '__' )->returnArg();

		$out = ( new \KwaWingu\Tours\Rest_Proxy( $api ) )->handle_inquiry( $req );
		$this->assertInstanceOf( \WP_Error::class, $out );
		$this->assertSame( 429, $out->data['status'] );
	}

	public function test_rate_limit_key_ignores_forwarding_headers(): void {
		$api = \Mockery::mock( \KwaWingu\Tours\Api_Client::class );
		$api->shouldNotReceive( 'post' );
		$req = \Mockery::mock();
		$req->shouldReceive( 'get_json_params' )->andReturn( array() );

		$keys = array();
		Functions\when( 'get_transient' )->alias(
			static function ( $key ) use ( &$keys ) {
				$keys[] = $key;
				return 20;
			}
		);
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( '__' )->returnArg();

		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		try {
			foreach ( array( '198.51.100.1', '198.51.100.2' ) as $spoofed ) {
				$_SERVER['HTTP_X_FORWARDED_FOR']  = $spoofed;
				$_SERVER['HTTP_CF_CONNECTING_IP'] = $spoofed;
				$out                              = ( new \KwaWingu\Tours\Rest_Proxy( $api ) )->handle_inquiry( $req );
				$this->assertSame( 429, $out->data['status'] );
			}
		} finally {
			unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CF_CONNECTING_IP'] );
		}

		$this->assertCount( 2, $keys );
		$this->assertSame( $keys[0], $keys[1], 'a forged header must not change the rate-limit bucket' );
		$this->assertStringEndsWith( md5( '203.0.113.9' ), $keys[0] );
	}

	public function test_inquiry_nonce_rejection_via_check_nonce(): void {
		Functions\when( 'wp_verify_nonce' )->justReturn( false );
		$req = \Mockery::mock();
		$req->shouldReceive( 'get_header' )->with( 'X-WP-Nonce' )->andReturn( 'bad' );

		$result = ( new \KwaWingu\Tours\Rest_Proxy( \Mockery::mock( \KwaWingu\Tours\Api_Client::class ) ) )->check_nonce( $req );
		$this->assertFalse( $result );
	}
    }
}

namespace {
    if ( ! class_exists( 'WP_Error' ) ) {
        class WP_Error {
            public $code; public $message; public $data;
            public function __construct( $code = '', $message = '', $data = null ) {
                $this->code = $code; $this->message = $message; $this->data = $data;
            }
        }
    }
}
