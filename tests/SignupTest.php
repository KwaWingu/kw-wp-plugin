<?php
namespace KwaWingu\Tours\Tests {

    use Brain\Monkey;
    use Brain\Monkey\Functions;
    use KwaWingu\Tours\Api_Client;
    use KwaWingu\Tours\Api_Exception;
    use KwaWingu\Tours\Rest_Proxy;
    use KwaWingu\Tours\Signup_Form;
    use Mockery;
    use PHPUnit\Framework\TestCase;

    /** A JSON-body request double for the sign-up route. */
    class Signup_Request {
        private $params;
        public function __construct( array $params ) { $this->params = $params; }
        public function get_json_params() { return $this->params; }
        public function get_header( $name ) { return ''; }
    }

    /**
     * 1.16 newsletter sign-up: every word escaped, nothing for visitors when the form is off, words
     * cached in a transient, and the relay: honeypot, consent, email, private key, visitor address.
     */
    class SignupTest extends TestCase {

        /** @var array<string,mixed> */
        private $transients = array();

        protected function setUp(): void {
            parent::setUp();
            Monkey\setUp();
            $this->transients = array();
            $_SERVER['REMOTE_ADDR'] = '41.59.1.20';
            Functions\when( '__' )->returnArg();
            Functions\when( 'esc_html__' )->returnArg();
            Functions\when( 'esc_html' )->alias( static function ( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); } );
            Functions\when( 'esc_attr' )->alias( static function ( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); } );
            Functions\when( 'wp_unique_id' )->alias( static function ( $p ) { return $p . '1'; } );
            Functions\when( 'get_locale' )->justReturn( 'en_US' );
            Functions\when( 'determine_locale' )->justReturn( 'en_US' );
            Functions\when( 'get_transient' )->alias( function ( $k ) { return $this->transients[ $k ] ?? false; } );
            Functions\when( 'set_transient' )->alias( function ( $k, $v ) { $this->transients[ $k ] = $v; return true; } );
            Functions\when( 'sanitize_email' )->alias( static function ( $v ) { return trim( (string) $v ); } );
            Functions\when( 'is_email' )->alias( static function ( $v ) { return false !== filter_var( $v, FILTER_VALIDATE_EMAIL ); } );
            Functions\when( 'sanitize_text_field' )->alias( static function ( $v ) { return trim( strip_tags( (string) $v ) ); } );
            Functions\when( 'is_wp_error' )->alias( static function ( $v ) { return $v instanceof \WP_Error; } );
            Functions\when( 'wp_unslash' )->returnArg();
            Functions\when( 'apply_filters' )->alias( static function ( $tag, $value ) { return $value; } );
            Functions\when( 'current_user_can' )->justReturn( false );
            Functions\when( 'get_option' )->justReturn( array() );
            Functions\when( 'update_option' )->justReturn( true );
            Functions\when( 'delete_option' )->justReturn( true );
        }

        protected function tearDown(): void {
            unset( $_SERVER['REMOTE_ADDR'] );
            Monkey\tearDown();
            Mockery::close();
            parent::tearDown();
        }

        private function words(): array {
            return array(
                'headline'   => array( 'en' => 'Get our <script>alert(1)</script> letter', 'sw' => 'Pata barua yetu' ),
                'body'       => array( 'en' => 'Once a month.', 'sw' => 'Mara moja kwa mwezi.' ),
                'button'     => array( 'en' => 'Sign me up', 'sw' => 'Niandikishe' ),
                'consent'    => array( 'en' => 'We email you a link to confirm first.', 'sw' => 'Kwanza tunakutumia kiungo.' ),
                'guideTitle' => array( 'en' => 'Safari planning guide', 'sw' => 'Mwongozo' ),
            );
        }

        public function test_markup_escapes_every_word_and_needs_consent(): void {
            $html = Signup_Form::markup( $this->words(), array(), '6f1c2a9e-0b6d-4c3e-9a51-0000000000b6', false );
            $this->assertStringNotContainsString( '<script>', $html );
            $this->assertStringContainsString( '&lt;script&gt;', $html );
            $this->assertStringContainsString( 'name="consent" value="1" required', $html );
            $this->assertStringContainsString( 'Also send me the free guide: Safari planning guide', $html );
            $this->assertStringContainsString( 'data-post="6f1c2a9e-0b6d-4c3e-9a51-0000000000b6"', $html );
            $this->assertStringContainsString( 'name="kwawingu_tours_hp"', $html );
            $this->assertStringContainsString( 'for="kwt-signup-1-email"', $html );
        }

        public function test_markup_drops_a_post_id_that_is_not_a_kwawingu_id(): void {
            $html = Signup_Form::markup( $this->words(), array(), '"><img src=x onerror=alert(1)>', false );
            $this->assertStringContainsString( 'data-post=""', $html );
        }

        public function test_swahili_site_gets_swahili_words(): void {
            Functions\when( 'determine_locale' )->justReturn( 'sw_TZ' );
            $html = Signup_Form::markup( $this->words(), array(), '', false );
            $this->assertStringContainsString( 'Pata barua yetu', $html );
            $this->assertStringContainsString( 'data-lang="sw"', $html );
        }

        public function test_form_off_shows_nothing_to_visitors_and_a_note_to_editors(): void {
            $this->assertSame( '', Signup_Form::markup( null, array(), '', false ) );
            $this->assertStringContainsString( 'kwt-signup-off', Signup_Form::markup( null, array(), '', true ) );
        }

        public function test_words_are_cached_and_an_off_form_is_remembered(): void {
            $api = Mockery::mock( Api_Client::class );
            $api->shouldReceive( 'get' )->once()->with( '/signup-form', array(), 5 )->andReturn( $this->words() );
            $form = new Signup_Form( $api );
            $this->assertSame( 'Sign me up', $form->words()['button']['en'] );
            $this->assertSame( 'Sign me up', $form->words()['button']['en'] );

            $this->transients = array();
            $off              = Mockery::mock( Api_Client::class );
            $off->shouldReceive( 'get' )->once()->andThrow( new Api_Exception( 'off', 404, 'form_off' ) );
            $form = new Signup_Form( $off );
            $this->assertNull( $form->words() );
            $this->assertNull( $form->words() );
        }

        public function test_relay_honeypot_answers_done_and_sends_nothing(): void {
            $api = Mockery::mock( Api_Client::class );
            $api->shouldNotReceive( 'post' );
            $out = ( new Rest_Proxy( $api ) )->handle_signup( new Signup_Request( array( 'email' => 'a@b.co', 'consent' => true, 'kwawingu_tours_hp' => 'x' ) ) );
            $this->assertSame( 'check_email', $out['status'] );
        }

        public function test_relay_refuses_without_consent_or_a_valid_email(): void {
            $api = Mockery::mock( Api_Client::class );
            $api->shouldNotReceive( 'post' );
            Functions\when( 'get_transient' )->justReturn( 0 );
            Functions\when( 'set_transient' )->justReturn( true );
            $proxy = new Rest_Proxy( $api );
            $out   = $proxy->handle_signup( new Signup_Request( array( 'email' => 'a@b.co', 'consent' => false ) ) );
            $this->assertSame( 'consent_required', $out->code );
            $this->assertSame( 400, $out->data['status'] );
            $out = $proxy->handle_signup( new Signup_Request( array( 'email' => 'nope', 'consent' => true ) ) );
            $this->assertSame( 'invalid_email', $out->code );
        }

        public function test_relay_sends_the_signup_with_the_private_key_and_the_visitor_address(): void {
            Functions\when( 'get_transient' )->justReturn( 0 );
            Functions\when( 'set_transient' )->justReturn( true );
            $api = Mockery::mock( Api_Client::class );
            $api->shouldReceive( 'post' )->once()->with(
                '/signup',
                array(
                    'email'     => 'amina@mail.test',
                    'consent'   => true,
                    'guide'     => true,
                    'language'  => 'sw',
                    'name'      => 'Amina',
                    'postId'    => '6f1c2a9e-0b6d-4c3e-9a51-0000000000b6',
                    'visitorIp' => '41.59.1.20',
                ),
                true
            )->andReturn( array( 'status' => 'check_email' ) );
            $out = ( new Rest_Proxy( $api ) )->handle_signup(
                new Signup_Request(
                    array(
                        'email'    => 'amina@mail.test',
                        'consent'  => true,
                        'guide'    => true,
                        'language' => 'sw',
                        'name'     => 'Amina',
                        'postId'   => '6F1C2A9E-0B6D-4C3E-9A51-0000000000B6',
                    )
                )
            );
            $this->assertIsArray( $out, is_object( $out ) ? (string) $out->code . ': ' . (string) $out->message : '' );
            $this->assertSame( 'check_email', $out['status'] );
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
