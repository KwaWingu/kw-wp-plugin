<?php
namespace KwaWingu\Tours\Tests\Blocks;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

class BookingFormRenderTest extends TestCase {

    /** @var array<string,mixed> */
    private $meta = array();

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        require_once dirname( __DIR__, 2 ) . '/blocks/booking/render-fn.php';
        foreach ( array( 'esc_attr', 'esc_attr__', 'esc_html__', 'esc_html' ) as $f ) { Functions\when( $f )->returnArg(); }
        Functions\when( 'wp_enqueue_script' )->justReturn( null );
        Functions\when( 'get_the_ID' )->justReturn( 7 );
        Functions\when( 'get_option' )->justReturn( array( 'slug' => 'acme', 'public_key' => 'kw_pk_live_a' ) );
        Functions\when( 'get_posts' )->justReturn( array() );
        $this->meta = array( 'kwawingu_tours_slug' => 'safari' );
        $meta       = &$this->meta;
        Functions\when( 'get_post_meta' )->alias( static function ( $id, $key ) use ( &$meta ) {
            return $meta[ $key ] ?? '';
        } );
    }
    protected function tearDown(): void { Monkey\tearDown(); parent::tearDown(); }

    public function test_renders_booking_form_with_fields(): void {
        $html = kwawingu_tours_render_booking_form( array(), '' );
        $this->assertStringContainsString( 'id="kwawingu-tours-book"', $html );
        $this->assertStringContainsString( 'name="firstName"', $html );
        $this->assertStringContainsString( 'name="lastName"', $html );
        $this->assertStringContainsString( 'name="email"', $html );
        $this->assertStringContainsString( 'name="phone"', $html );
        $this->assertStringContainsString( 'name="adults"', $html );
        $this->assertStringContainsString( 'kwt-booking__departure', $html );
        $this->assertStringContainsString( 'kwt-booking__price', $html );
        $this->assertStringContainsString( 'kwt-booking__status', $html );
        $this->assertStringNotContainsString( 'data-test-mode', $html );
    }

    public function test_private_tour_with_levels_offers_a_start_date_and_a_level(): void {
        $this->meta['kwawingu_tours_booking_models'] = array( 'PRIVATE', 'CUSTOM' );
        $this->meta['kwawingu_tours_default_model']  = 'PRIVATE';
        $this->meta['kwawingu_tours_levels']         = array( 'Budget', 'Mid-range', 'Luxury' );

        $html = kwawingu_tours_render_booking_form( array(), '' );

        $this->assertStringContainsString( 'data-models="PRIVATE CUSTOM"', $html );
        $this->assertStringContainsString( 'data-default-model="PRIVATE"', $html );
        $this->assertStringContainsString( 'type="date" name="date" class="kwt-booking__date" required', $html );
        $this->assertStringNotContainsString( 'kwt-booking__departure', $html );
        $this->assertStringContainsString( '<option value="Mid-range">Mid-range</option>', $html );
    }

    public function test_joining_and_private_offers_both_and_requires_neither_alone(): void {
        $this->meta['kwawingu_tours_booking_models'] = array( 'JOINING', 'PRIVATE' );
        $html = kwawingu_tours_render_booking_form( array(), '' );
        $this->assertStringContainsString( '<select name="departure" class="kwt-booking__departure">', $html );
        $this->assertStringContainsString( 'type="date" name="date" class="kwt-booking__date" />', $html );
    }

    public function test_a_form_for_another_tour_reads_that_tours_synced_post(): void {
        Functions\when( 'get_posts' )->justReturn( array( 12 ) );
        Functions\when( 'get_post_meta' )->alias( static function ( $id, $key ) {
            if ( 12 === $id && 'kwawingu_tours_booking_models' === $key ) { return array( 'GROUP' ); }
            return 'kwawingu_tours_slug' === $key ? ( 12 === $id ? 'mara' : 'safari' ) : '';
        } );
        $html = kwawingu_tours_render_booking_form( array( 'tourSlug' => 'mara' ), '' );
        $this->assertStringContainsString( 'data-tour="mara"', $html );
        $this->assertStringContainsString( 'data-models="GROUP"', $html );
    }

    public function test_custom_only_tour_gets_no_booking_form(): void {
        $this->meta['kwawingu_tours_booking_models'] = array( 'CUSTOM' );
        $html = kwawingu_tours_render_booking_form( array(), '' );
        $this->assertStringNotContainsString( '<form', $html );
        $this->assertStringContainsString( 'priced on request', $html );
    }

    public function test_test_keys_mark_the_form_and_tell_the_visitor(): void {
        Functions\when( 'get_option' )->justReturn( array( 'slug' => 'acme', 'public_key' => 'kw_pk_test_a', 'private_key' => 'kw_sk_test_b' ) );
        $html = kwawingu_tours_render_booking_form( array(), '' );
        $this->assertStringContainsString( 'data-test-mode="1"', $html );
        $this->assertStringContainsString( '+255700000001', $html );
    }
}
