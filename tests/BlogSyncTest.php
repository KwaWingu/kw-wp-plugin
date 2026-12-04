<?php
namespace KwaWingu\Tours\Tests {

    use Brain\Monkey;
    use Brain\Monkey\Functions;
    use KwaWingu\Tours\Api_Client;
    use KwaWingu\Tours\Api_Exception;
    use KwaWingu\Tours\Blog_Sync;
    use KwaWingu\Tours\Push_Endpoint;
    use KwaWingu\Tours\Settings;
    use KwaWingu\Tours\Sync_Controller;
    use Mockery;
    use PHPUnit\Framework\TestCase;

    /** A raw-body request double (the endpoint gates on method_exists). */
    class Blog_Push_Request {
        private $body;
        public function __construct( string $body ) { $this->body = $body; }
        public function get_header( $name ) { return ''; }
        public function get_body() { return $this->body; }
        public function get_json_params() { $d = json_decode( $this->body, true ); return is_array( $d ) ? $d : array(); }
    }

    /**
     * 1.16 blog sync: the push answers with the permalink, text is sanitised before it is stored, a
     * slug that now belongs to another post is never overwritten, unpublish/delete take the copy down,
     * the cron pull drafts posts no longer listed, and the one-canonical rule.
     */
    class BlogSyncTest extends TestCase {

        const KW_ID = '6f1c2a9e-0b6d-4c3e-9a51-0000000000b6';

        /** @var array<string,mixed> */
        private $meta = array();
        /** @var array<int,array<string,mixed>> */
        private $inserted = array();
        /** @var array<int,array<string,mixed>> */
        private $updated = array();
        /** @var array<int,int> */
        private $trashed = array();
        /** @var array<int,int> */
        private $found = array();

        protected function setUp(): void {
            parent::setUp();
            Monkey\setUp();
            $this->meta     = array();
            $this->inserted = array();
            $this->updated  = array();
            $this->trashed  = array();
            $this->found    = array();
            Functions\when( '__' )->returnArg();
            Functions\when( 'sanitize_text_field' )->alias( static function ( $v ) { return trim( strip_tags( (string) $v ) ); } );
            Functions\when( 'sanitize_textarea_field' )->alias( static function ( $v ) { return trim( strip_tags( (string) $v ) ); } );
            Functions\when( 'sanitize_title' )->alias( static function ( $v ) { return strtolower( preg_replace( '/[^a-z0-9-]+/i', '-', (string) $v ) ); } );
            Functions\when( 'sanitize_key' )->alias( static function ( $v ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $v ) ); } );
            Functions\when( 'wp_kses_post' )->alias( static function ( $v ) { return preg_replace( '#<script\b[^>]*>.*?</script>#is', '', (string) $v ); } );
            Functions\when( 'esc_url_raw' )->alias( static function ( $v ) { return 1 === preg_match( '#^https?://#', (string) $v ) ? (string) $v : ''; } );
            Functions\when( 'get_date_from_gmt' )->returnArg();
            Functions\when( 'is_wp_error' )->justReturn( false );
            Functions\when( 'user_can' )->justReturn( true );
            Functions\when( 'get_users' )->justReturn( array( 1 ) );
            Functions\when( 'term_exists' )->justReturn( array( 'term_id' => 7 ) );
            Functions\when( 'wp_set_post_categories' )->justReturn( true );
            Functions\when( 'wp_set_post_tags' )->justReturn( true );
            Functions\when( 'wp_next_scheduled' )->justReturn( false );
            Functions\when( 'wp_schedule_single_event' )->justReturn( true );
            Functions\when( 'get_permalink' )->alias( static function ( $id ) { return 'https://pwani.example/2026/12/dhow-evenings/'; } );
            Functions\when( 'home_url' )->justReturn( 'https://www.pwani.example/' );
            Functions\when( 'wp_parse_url' )->alias( static function ( $url, $part = -1 ) { return parse_url( (string) $url, $part ); } );
            Functions\when( 'get_post_status' )->justReturn( 'publish' );
            Functions\when( 'get_posts' )->alias( function ( $args ) { return $this->found; } );
            Functions\when( 'get_post_meta' )->alias( function ( $id, $key = '', $single = false ) { return $this->meta[ $id ][ $key ] ?? ''; } );
            Functions\when( 'update_post_meta' )->alias( function ( $id, $key, $value ) { $this->meta[ $id ][ $key ] = $value; return true; } );
            Functions\when( 'wp_insert_post' )->alias( function ( $data ) { $this->inserted[] = $data; $this->meta[42] = $data['meta_input']; return 42; } );
            Functions\when( 'wp_update_post' )->alias( function ( $data ) { $this->updated[] = $data; return (int) $data['ID']; } );
            Functions\when( 'wp_trash_post' )->alias( function ( $id ) { $this->trashed[] = $id; return true; } );
        }

        protected function tearDown(): void {
            Monkey\tearDown();
            Mockery::close();
            parent::tearDown();
        }

        private function settings( bool $on = true, array $langs = array( 'en' ) ): Settings {
            $s = Mockery::mock( Settings::class );
            $s->shouldReceive( 'blog_sync_enabled' )->andReturn( $on );
            $s->shouldReceive( 'blog_languages' )->andReturn( $langs );
            $s->shouldReceive( 'blog_author' )->andReturn( 0 );
            $s->shouldReceive( 'get_media_mode' )->andReturn( 'sideload' );
            return $s;
        }

        private function post( array $over = array() ): array {
            return array_merge(
                array(
                    'id'            => self::KW_ID,
                    'slug'          => 'dhow-evenings',
                    'title'         => 'Dhow <b>evenings</b>',
                    'excerpt'       => 'Sails at six.',
                    'contentHtml'   => '<p>Sails at six.</p><script>alert(1)</script><img src="https://imagedelivery.net/h/a/public">',
                    'coverImageUrl' => 'https://imagedelivery.net/h/cover/public',
                    'categories'    => array( 'Zanzibar' ),
                    'tags'          => array( 'dhow', 'sunset' ),
                    'publishedAt'   => '2026-12-01T09:00:00Z',
                    'updatedAt'     => '2026-12-02T09:00:00Z',
                    'language'      => 'en',
                    'home'          => 'WORDPRESS',
                    'bookingUrl'    => 'https://tours.kwawingu.com/pwani/blog/dhow-evenings',
                    'canonicalUrl'  => null,
                ),
                $over
            );
        }

        private function push_body( string $reason, string $lang = 'en' ): array {
            return array(
                'id'       => self::KW_ID,
                'slug'     => 'dhow-evenings',
                'language' => $lang,
            );
        }

        public function test_off_answers_blog_sync_off_and_reads_nothing(): void {
            $api = Mockery::mock( Api_Client::class );
            $api->shouldNotReceive( 'get' );
            $out = ( new Blog_Sync( $api, $this->settings( false ) ) )->handle_push( 'blog.published', $this->push_body( 'blog.published' ) );
            $this->assertSame( array( 'status' => 'blog_sync_off' ), $out );
        }

        public function test_published_post_is_written_sanitised_and_answers_with_its_permalink(): void {
            $api = Mockery::mock( Api_Client::class );
            $api->shouldReceive( 'get' )->once()->with( '/blog/dhow-evenings', array(), 15 )->andReturn( $this->post() );
            $out = ( new Blog_Sync( $api, $this->settings() ) )->handle_push( 'blog.published', $this->push_body( 'blog.published' ) );

            $this->assertSame( 'synced', $out['status'] );
            $this->assertSame( 'https://pwani.example/2026/12/dhow-evenings/', $out['permalink'] );
            $this->assertCount( 1, $this->inserted );
            $data = $this->inserted[0];
            $this->assertSame( 'post', $data['post_type'] );
            $this->assertSame( 'publish', $data['post_status'] );
            $this->assertSame( 'Dhow evenings', $data['post_title'] );
            $this->assertStringNotContainsString( '<script', $data['post_content'] );
            $this->assertSame( '2026-12-01 09:00:00', $data['post_date_gmt'] );
            $this->assertSame( self::KW_ID, $data['meta_input'][ Blog_Sync::META_ID ] );
            $this->assertSame( 'WORDPRESS', $data['meta_input'][ Blog_Sync::META_HOME ] );
            $this->assertSame( 1, $data['post_author'] );
        }

        public function test_a_slug_that_now_belongs_to_another_post_is_never_written(): void {
            $api = Mockery::mock( Api_Client::class );
            $api->shouldReceive( 'get' )->andReturn( $this->post( array( 'id' => '11111111-2222-3333-4444-555555555555' ) ) );
            $out = ( new Blog_Sync( $api, $this->settings() ) )->handle_push( 'blog.updated', $this->push_body( 'blog.updated' ) );
            $this->assertSame( 'error', $out['status'] );
            $this->assertCount( 0, $this->inserted );
        }

        public function test_a_language_the_site_does_not_show_is_skipped(): void {
            $api = Mockery::mock( Api_Client::class );
            $api->shouldNotReceive( 'get' );
            $out = ( new Blog_Sync( $api, $this->settings() ) )->handle_push( 'blog.published', $this->push_body( 'blog.published', 'sw' ) );
            $this->assertSame( 'skipped', $out['status'] );
        }

        public function test_unpublished_drafts_the_copy_and_deleted_bins_it(): void {
            $this->found = array( 42 );
            $api         = Mockery::mock( Api_Client::class );
            $sync        = new Blog_Sync( $api, $this->settings() );
            $this->assertSame( 'removed', $sync->handle_push( 'blog.unpublished', $this->push_body( 'blog.unpublished' ) )['status'] );
            $this->assertSame( array( 'ID' => 42, 'post_status' => 'draft' ), $this->updated[0] );
            $this->assertSame( 'removed', $sync->handle_push( 'blog.deleted', $this->push_body( 'blog.deleted' ) )['status'] );
            $this->assertSame( array( 42 ), $this->trashed );
        }

        public function test_a_post_gone_from_the_api_is_drafted(): void {
            $this->found = array( 42 );
            $api         = Mockery::mock( Api_Client::class );
            $api->shouldReceive( 'get' )->andThrow( new Api_Exception( 'Blog post not found', 404, 'not_found' ) );
            $out = ( new Blog_Sync( $api, $this->settings() ) )->handle_push( 'blog.updated', $this->push_body( 'blog.updated' ) );
            $this->assertSame( 'removed', $out['status'] );
            $this->assertSame( 'draft', $this->updated[0]['post_status'] );
        }

        public function test_canonical_follows_the_home(): void {
            $sync              = new Blog_Sync( Mockery::mock( Api_Client::class ), $this->settings() );
            $this->meta[42]    = array(
                Blog_Sync::META_ID        => self::KW_ID,
                Blog_Sync::META_HOME      => 'WORDPRESS',
                Blog_Sync::META_BOOKING   => 'https://tours.kwawingu.com/pwani/blog/dhow-evenings',
                Blog_Sync::META_CANONICAL => 'https://pwani.example/2026/12/dhow-evenings/',
            );
            // The blog lives here: WordPress keeps its own canonical (the canonical meta is this site).
            $this->assertSame( '', $sync->canonical_for( 42 ) );
            $this->assertSame( 'https://own/x', $sync->filter_canonical( 'https://own/x', (object) array( 'ID' => 42 ) ) );
            // The booking site is the home: the copy points there.
            $this->meta[42][ Blog_Sync::META_HOME ]      = 'BOOKING_SITE';
            $this->meta[42][ Blog_Sync::META_CANONICAL ] = '';
            $this->assertSame( 'https://tours.kwawingu.com/pwani/blog/dhow-evenings', $sync->canonical_for( 42 ) );
            // A syndicated original elsewhere wins.
            $this->meta[42][ Blog_Sync::META_CANONICAL ] = 'https://magazine.example/original';
            $this->assertSame( 'https://magazine.example/original', $sync->canonical_for( 42 ) );
            // Not a synced post: untouched.
            $this->assertSame( '', $sync->canonical_for( 7 ) );
        }

        public function test_pull_creates_new_posts_and_drafts_ones_no_longer_listed(): void {
            $api = Mockery::mock( Api_Client::class );
            $api->shouldReceive( 'get' )->once()->with( '/blog', array( 'lang' => 'en', 'page' => 0, 'size' => 50 ), 30 )
                ->andReturn( array( 'data' => array( $this->post() ), 'hasMore' => false ) );
            // find() for the listed post: none; synced_ids(): one old copy (99) whose post is gone.
            $calls = 0;
            Functions\when( 'get_posts' )->alias(
                function ( $args ) use ( &$calls ) {
                    ++$calls;
                    return 'any' === $args['post_status'] ? array() : array( 99 );
                }
            );
            $this->meta[99] = array( Blog_Sync::META_ID => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee' );
            $out            = ( new Blog_Sync( $api, $this->settings() ) )->pull();
            $this->assertSame( 1, $out['created'] );
            $this->assertSame( 1, $out['unpublished'] );
            $this->assertSame( array( 'ID' => 99, 'post_status' => 'draft' ), end( $this->updated ) );
        }

        public function test_pull_after_an_api_error_drafts_nothing(): void {
            $api = Mockery::mock( Api_Client::class );
            $api->shouldReceive( 'get' )->andThrow( new Api_Exception( 'down', 503, 'unavailable' ) );
            Functions\when( 'get_option' )->justReturn( array() );
            Functions\when( 'update_option' )->justReturn( true );
            $out = ( new Blog_Sync( $api, $this->settings() ) )->pull();
            $this->assertNotEmpty( $out['errors'] );
            $this->assertSame( 0, $out['unpublished'] );
            $this->assertCount( 0, $this->updated );
        }

        public function test_inline_images_are_https_only_and_unique(): void {
            $html = '<img src="https://a.example/1.jpg"><img alt="" src=\'https://a.example/1.jpg\'><img src="http://plain.example/2.jpg"><img src="https://b.example/3.png">';
            $this->assertSame( array( 'https://a.example/1.jpg', 'https://b.example/3.png' ), Blog_Sync::inline_images( $html ) );
        }

        public function test_clean_id_accepts_uuids_only(): void {
            $this->assertSame( self::KW_ID, Blog_Sync::clean_id( strtoupper( self::KW_ID ) ) );
            $this->assertSame( '', Blog_Sync::clean_id( "1 OR 1=1" ) );
        }

        public function test_push_endpoint_routes_a_blog_push_to_the_sync_and_answers_200(): void {
            $settings = Mockery::mock( Settings::class );
            $settings->shouldReceive( 'get_slug' )->andReturn( 'pwani' );
            $controller = Mockery::mock( Sync_Controller::class );
            $controller->shouldNotReceive( 'schedule_immediate' );
            $blog = Mockery::mock( Blog_Sync::class );
            $blog->shouldReceive( 'handle_push' )->once()->with( 'blog.published', Mockery::type( 'array' ) )
                ->andReturn( array( 'status' => 'synced', 'permalink' => 'https://pwani.example/x/' ) );
            $req = new Blog_Push_Request( '{"operatorSlug":"pwani","reason":"blog.published","post":{"id":"' . self::KW_ID . '","slug":"x","language":"en"}}' );
            $out = ( new Push_Endpoint( $settings, $controller, $blog ) )->handle_resync( $req );
            $this->assertSame( 200, $out->status );
            $this->assertSame( 'https://pwani.example/x/', $out->data['permalink'] );

            $blog2 = Mockery::mock( Blog_Sync::class );
            $blog2->shouldReceive( 'handle_push' )->andReturn( array( 'status' => 'error' ) );
            $this->assertSame( 502, ( new Push_Endpoint( $settings, $controller, $blog2 ) )->handle_resync( $req )->status );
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
    if ( ! class_exists( 'WP_REST_Response' ) ) {
        class WP_REST_Response {
            public $data; public $status;
            public function __construct( $data = null, $status = 200 ) {
                $this->data = $data; $this->status = $status;
            }
        }
    }
}
