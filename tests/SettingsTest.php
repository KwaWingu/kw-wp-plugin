<?php
namespace KwaWingu\Tours\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use KwaWingu\Tours\Settings;
use PHPUnit\Framework\TestCase;

class SettingsTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        // WP sanitizers used by Settings::sanitize().
        Functions\when( 'sanitize_text_field' )->returnArg();
        Functions\when( 'sanitize_key' )->alias( static function ( $k ) {
            return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $k ) );
        } );
        Functions\when( 'sanitize_email' )->returnArg();
        Functions\when( 'esc_url_raw' )->returnArg();
        // sanitize() reads the stored option to carry the push secret through.
        Functions\when( 'get_option' )->justReturn( array() );
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_key_mode_reads_the_kwawingu_key_prefix(): void {
        $this->assertSame( 'test', Settings::key_mode_of( 'kw_pk_test_abc' ) );
        $this->assertSame( 'test', Settings::key_mode_of( 'kw_sk_test_abc' ) );
        $this->assertSame( 'live', Settings::key_mode_of( 'kw_pk_live_abc' ) );
        $this->assertSame( 'live', Settings::key_mode_of( 'legacy-public-key' ) );
        $this->assertSame( '', Settings::key_mode_of( '' ) );
    }

    public function test_key_pair_mode(): void {
        Functions\when( 'get_option' )->justReturn( array( 'public_key' => 'kw_pk_test_a', 'private_key' => 'kw_sk_test_b' ) );
        $this->assertSame( 'test', ( new Settings() )->key_mode() );
        $this->assertTrue( ( new Settings() )->is_test_mode() );

        Functions\when( 'get_option' )->justReturn( array( 'public_key' => 'kw_pk_test_a' ) );
        $this->assertTrue( ( new Settings() )->is_test_mode() );

        Functions\when( 'get_option' )->justReturn( array( 'public_key' => 'kw_pk_live_a', 'private_key' => 'kw_sk_test_b' ) );
        $this->assertSame( 'mixed', ( new Settings() )->key_mode() );
        $this->assertFalse( ( new Settings() )->is_test_mode() );

        Functions\when( 'get_option' )->justReturn( array( 'public_key' => 'kw_pk_live_a', 'private_key' => 'kw_sk_live_b' ) );
        $this->assertSame( 'live', ( new Settings() )->key_mode() );
    }

    public function test_sanitize_warns_about_a_live_and_a_test_key(): void {
        Functions\when( '__' )->returnArg();
        $warned = array();
        Functions\when( 'add_settings_error' )->alias( static function ( $setting, $code ) use ( &$warned ) { $warned[] = $code; } );
        $out = ( new Settings() )->sanitize( array( 'slug' => 'acme', 'public_key' => 'kw_pk_live_a', 'private_key' => 'kw_sk_test_b' ) );
        $this->assertSame( array( 'kwawingu_tours_mixed_keys' ), $warned );
        $this->assertSame( 'kw_sk_test_b', $out['private_key'] );
    }

    public function test_sanitize_trims_and_defaults(): void {
        $settings = new Settings();
        $out = $settings->sanitize( array(
            'slug'          => '  Serengeti-Tours  ',
            'public_key'    => ' kw_live_abc ',
            'private_key'   => ' kw_live_secret ',
            'sync_interval' => 'weekly',        // invalid -> falls back
            'media_mode'    => 'bogus',         // invalid -> falls back
            'booking_mode'  => 'onsite',
        ) );

        $this->assertSame( 'serengeti-tours', $out['slug'] );      // slugified
        $this->assertSame( 'kw_live_abc', $out['public_key'] );    // trimmed
        $this->assertSame( 'kw_live_secret', $out['private_key'] );
        $this->assertSame( 'hourly', $out['sync_interval'] );      // invalid -> default
        $this->assertSame( 'sideload', $out['media_mode'] );       // invalid -> default
        $this->assertSame( 'onsite', $out['booking_mode'] );
    }

    public function test_getters_read_option_with_defaults(): void {
        Functions\when( 'get_option' )->justReturn( array( 'slug' => 'acme' ) );
        $settings = new Settings();
        $this->assertSame( 'acme', $settings->get_slug() );
        $this->assertSame( '', $settings->get_public_key() );      // missing -> ''
        $this->assertSame( 'redirect', $settings->get_booking_mode() ); // missing -> default
    }

    public function test_notification_and_lead_getters(): void {
        Functions\when( 'get_option' )->justReturn( array(
            'notify_enabled' => '1',
            'notify_email'   => 'ops@example.com',
            'capture_leads'  => '1',
        ) );
        $s = new Settings();
        $this->assertTrue( $s->notifications_enabled() );
        $this->assertSame( 'ops@example.com', $s->notification_recipient() );
        $this->assertTrue( $s->lead_capture_enabled() );

        Functions\when( 'get_option' )->justReturn( array() );
        $s2 = new Settings();
        $this->assertFalse( $s2->notifications_enabled() );
        $this->assertSame( '', $s2->notification_recipient() );
        $this->assertFalse( $s2->lead_capture_enabled() );
    }

    public function test_saving_settings_never_wipes_the_push_secret(): void {
        Functions\when( 'get_option' )->justReturn( array( 'push_secret' => 'keep-me' ) );

        // The form does not post the secret; sanitize must carry the stored one through
        // or every settings save would silently break the push endpoint.
        $out = ( new Settings() )->sanitize( array( 'slug' => 'acme' ) );

        $this->assertSame( 'keep-me', $out['push_secret'] );
    }

    public function test_ensure_push_secret_generates_once_and_is_stable(): void {
        $stored = array();
        Functions\when( 'get_option' )->alias( static function () use ( &$stored ) {
            return $stored;
        } );
        Functions\when( 'update_option' )->alias( static function ( $key, $value ) use ( &$stored ) {
            $stored = $value;
            return true;
        } );
        Functions\when( 'wp_generate_password' )->alias( static function () {
            return bin2hex( random_bytes( 16 ) );
        } );

        $settings = new Settings();
        $first    = $settings->ensure_push_secret();

        $this->assertNotSame( '', $first );
        $this->assertSame( $first, $settings->ensure_push_secret() );
        $this->assertNotSame( $first, $settings->regenerate_push_secret() );
    }

    public function test_sanitize_notification_fields(): void {
        $out = ( new Settings() )->sanitize( array(
            'notify_enabled' => 'on',
            'notify_email'   => ' ops@example.com ',
            'capture_leads'  => '',
        ) );
        $this->assertSame( '1', $out['notify_enabled'] );
        $this->assertSame( 'ops@example.com', $out['notify_email'] );
        $this->assertSame( '', $out['capture_leads'] );
    }
}
