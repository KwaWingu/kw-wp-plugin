<?php
namespace KwaWingu\Tours\Tests;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use KwaWingu\Tours\Admin_Page;
use KwaWingu\Tours\Settings;
use Mockery;
use PHPUnit\Framework\TestCase;

class AdminPageTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        Mockery::close();
        parent::tearDown();
    }

    public function test_register_hooks_admin_menu(): void {
        $settings   = new Settings();
        $controller = \Mockery::mock( \KwaWingu\Tours\Sync_Controller::class );
        $page       = new Admin_Page( $settings, $controller );
        $page->register();
        $this->assertNotFalse( has_action( 'admin_menu' ) );
    }

    private function mode_notice( array $options ): string {
        Functions\when( 'get_option' )->alias( static function ( $key, $default = false ) use ( $options ) {
            return array_key_exists( $key, $options ) ? $options[ $key ] : $default;
        } );
        Functions\when( 'esc_html__' )->returnArg();
        $page = new Admin_Page( new Settings(), \Mockery::mock( \KwaWingu\Tours\Sync_Controller::class ) );
        $m    = new \ReflectionMethod( $page, 'render_mode_notice' );
        $m->setAccessible( true );
        ob_start();
        $m->invoke( $page );
        return (string) ob_get_clean();
    }

    public function test_test_keys_show_test_mode_with_the_sandbox_payment_numbers(): void {
        $html = $this->mode_notice( array( 'kwawingu_tours_settings' => array( 'public_key' => 'kw_pk_test_a', 'private_key' => 'kw_sk_test_b' ) ) );
        $this->assertStringContainsString( 'Test mode.', $html );
        $this->assertStringContainsString( '+255700000001', $html );
    }

    public function test_live_keys_show_no_mode_notice(): void {
        $this->assertSame( '', $this->mode_notice( array( 'kwawingu_tours_settings' => array( 'public_key' => 'kw_pk_live_a', 'booking_mode' => 'onsite' ) ) ) );
    }

    public function test_mixed_keys_are_an_error(): void {
        $html = $this->mode_notice( array( 'kwawingu_tours_settings' => array( 'public_key' => 'kw_pk_live_a', 'private_key' => 'kw_sk_test_b' ) ) );
        $this->assertStringContainsString( 'notice-error', $html );
    }

    public function test_redirect_mode_warns_when_the_hosted_booking_pages_are_off(): void {
        $html = $this->mode_notice(
            array(
                'kwawingu_tours_settings'       => array( 'public_key' => 'kw_pk_live_a', 'booking_mode' => 'redirect' ),
                'kwawingu_tours_hosted_booking' => 'off',
            )
        );
        $this->assertStringContainsString( 'booking site is hidden', $html );
        $this->assertSame( '', $this->mode_notice(
            array(
                'kwawingu_tours_settings'       => array( 'public_key' => 'kw_pk_live_a', 'booking_mode' => 'onsite' ),
                'kwawingu_tours_hosted_booking' => 'off',
            )
        ) );
    }
}
