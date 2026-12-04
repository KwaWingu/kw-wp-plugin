<?php
/**
 * Blog sync (1.16): KwaWingu blog posts become normal WordPress posts, with one canonical address.
 *
 * @package KwaWingu\Tours
 */

namespace KwaWingu\Tours;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Copies the operator's published KwaWingu blog posts into WordPress `post`s, keyed by the
 * `_kwawingu_post_id` meta, and keeps them current.
 *
 * How a post arrives:
 * - Push: KwaWingu signs a `blog.published` / `blog.updated` / `blog.unpublished` / `blog.deleted`
 *   push to the existing resync route with the post's id, slug and language only. This class reads the
 *   post itself through the read-only blog API (the site's own key) and answers with the permalink,
 *   which KwaWingu checks before it treats this site as the post's home.
 * - Pull: the catalog sync's cron run also lists the blog (one call per page per language) as a
 *   fallback when a push was missed. Nothing is fetched on a visitor's page view.
 *
 * One canonical: when the operator's blog lives on this WordPress site (`home` WordPress), the copy
 * here is the original and WordPress's own canonical (its permalink) stands; KwaWingu's booking site
 * page then points here. Otherwise this copy points its canonical to the original (the booking site
 * page, or the operator's own override), so the two never compete in search.
 *
 * Text is passed through wp_kses_post() and sanitize_*() before it is stored; images are copied into
 * the media library by a background event, never on the push request.
 */
class Blog_Sync {

	const META_ID        = '_kwawingu_post_id';
	const META_LANGUAGE  = '_kwawingu_language';
	const META_UPDATED   = '_kwawingu_updated_at';
	const META_HOME      = '_kwawingu_home';
	const META_BOOKING   = '_kwawingu_booking_url';
	const META_CANONICAL = '_kwawingu_canonical_url';
	const META_COVER     = '_kwawingu_cover_url';
	const META_IMAGES    = '_kwawingu_image_map';
	const IMAGES_HOOK    = 'kwawingu_tours_blog_images';

	/** The API's `home` value for "the blog lives on WordPress" (an API enum, not the brand name). */
	const HOME_WP = 'WORDPRESS'; // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- API enum value.

	/** At most this many inline images are copied per post. */
	const MAX_INLINE_IMAGES = 10;

	/** Page size and page cap for the cron pull (the API's 50 a page, 1,000 posts a language). */
	const PULL_PAGE  = 50;
	const PULL_PAGES = 20;

	/**
	 * API client.
	 *
	 * @var Api_Client
	 */
	private $api;

	/**
	 * Plugin settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Media importer.
	 *
	 * @var Media|null
	 */
	private $media;

	/**
	 * Stores the dependencies.
	 *
	 * @param Api_Client $api      API client.
	 * @param Settings   $settings Plugin settings.
	 * @param Media|null $media    Media importer.
	 */
	public function __construct( Api_Client $api, Settings $settings, ?Media $media = null ) {
		$this->api      = $api;
		$this->settings = $settings;
		$this->media    = $media;
	}

	/**
	 * Hooks the canonical filters and the background image import.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::IMAGES_HOOK, array( $this, 'import_images' ) );
		add_filter( 'get_canonical_url', array( $this, 'filter_canonical' ), 10, 2 );
		// SEO plugins print their own canonical tag instead of WordPress's.
		add_filter( 'wpseo_canonical', array( $this, 'filter_seo_canonical' ) );
		add_filter( 'rank_math/frontend/canonical', array( $this, 'filter_seo_canonical' ) );
	}

	// ── push ────────────────────────────────────────────────────────────────────────

	/**
	 * Handles a signed blog push. Returns the body the endpoint answers with.
	 *
	 * @param string              $reason blog.published, blog.updated, blog.unpublished or blog.deleted.
	 * @param array<string,mixed> $post   The push's post: id, slug, language.
	 * @return array<string,mixed> { status: synced|removed|skipped|blog_sync_off|error, permalink? }
	 */
	public function handle_push( string $reason, array $post ): array {
		if ( ! $this->settings->blog_sync_enabled() ) {
			return array( 'status' => 'blog_sync_off' );
		}
		$kw_id    = self::clean_id( (string) ( $post['id'] ?? '' ) );
		$slug     = sanitize_title( (string) ( $post['slug'] ?? '' ) );
		$language = sanitize_key( (string) ( $post['language'] ?? 'en' ) );
		if ( '' === $kw_id ) {
			return array( 'status' => 'error' );
		}
		if ( 'blog.deleted' === $reason ) {
			$this->remove( $kw_id, true );
			return array( 'status' => 'removed' );
		}
		if ( 'blog.unpublished' === $reason ) {
			$this->remove( $kw_id, false );
			return array( 'status' => 'removed' );
		}
		if ( ! in_array( $language, $this->settings->blog_languages(), true ) ) {
			// A language this site does not show: its copy (if any) goes back to draft.
			$this->remove( $kw_id, false );
			return array( 'status' => 'skipped' );
		}
		if ( '' === $slug ) {
			return array( 'status' => 'error' );
		}
		try {
			$data = $this->api->get( '/blog/' . rawurlencode( $slug ), array(), 15 );
		} catch ( Api_Exception $e ) {
			if ( 404 === $e->get_status() ) {
				$this->remove( $kw_id, false );
				return array( 'status' => 'removed' );
			}
			Api_Status::record_failure( $e );
			return array( 'status' => 'error' );
		}
		if ( self::clean_id( (string) ( $data['id'] ?? '' ) ) !== $kw_id ) {
			// The slug now belongs to another post: never write one post's words over another's.
			return array( 'status' => 'error' );
		}
		$wp_id = $this->upsert( $data, true );
		if ( $wp_id <= 0 ) {
			return array( 'status' => 'error' );
		}
		return array(
			'status'    => 'synced',
			'permalink' => (string) get_permalink( $wp_id ),
		);
	}

	// ── pull (cron fallback) ────────────────────────────────────────────────────────

	/**
	 * Lists every published post in the site's languages and brings the copies in line. A copy whose
	 * post is no longer listed goes back to draft, but only after a complete listing.
	 *
	 * @return array{created:int,updated:int,unpublished:int,errors:array<int,string>}
	 */
	public function pull(): array {
		$out = array(
			'created'     => 0,
			'updated'     => 0,
			'unpublished' => 0,
			'errors'      => array(),
		);
		if ( ! $this->settings->blog_sync_enabled() ) {
			return $out;
		}
		$seen     = array();
		$complete = true;
		foreach ( $this->settings->blog_languages() as $lang ) {
			for ( $page = 0; $page < self::PULL_PAGES; $page++ ) {
				try {
					$res = $this->api->get(
						'/blog',
						array(
							'lang' => $lang,
							'page' => $page,
							'size' => self::PULL_PAGE,
						),
						30
					);
				} catch ( Api_Exception $e ) {
					$complete        = false;
					$out['errors'][] = Api_Status::owner_message( $e );
					break 2;
				}
				$items = isset( $res['data'] ) && is_array( $res['data'] ) ? $res['data'] : array();
				foreach ( $items as $item ) {
					if ( ! is_array( $item ) ) {
						continue;
					}
					$kw_id = self::clean_id( (string) ( $item['id'] ?? '' ) );
					if ( '' === $kw_id || ( isset( $item['language'] ) && (string) $item['language'] !== $lang ) ) {
						continue;
					}
					$seen[ $kw_id ] = true;
					$existing       = $this->find( $kw_id );
					$wp_id          = $this->upsert( $item, false );
					if ( $wp_id > 0 && 0 === $existing ) {
						++$out['created'];
					} elseif ( $wp_id > 0 && $wp_id === $existing && ! empty( $this->last_changed ) ) {
						++$out['updated'];
					}
				}
				if ( empty( $res['hasMore'] ) ) {
					break;
				}
				if ( self::PULL_PAGES - 1 === $page ) {
					$complete = false;
				}
			}
		}
		if ( $complete ) {
			foreach ( $this->synced_ids() as $wp_id => $kw_id ) {
				if ( ! isset( $seen[ $kw_id ] ) && 'publish' === get_post_status( $wp_id ) ) {
					wp_update_post(
						array(
							'ID'          => $wp_id,
							'post_status' => 'draft',
						)
					);
					++$out['unpublished'];
				}
			}
		}
		return $out;
	}

	// ── writing a post ──────────────────────────────────────────────────────────────

	/**
	 * Whether the last upsert() changed anything.
	 *
	 * @var bool
	 */
	private $last_changed = false;

	/**
	 * Creates or updates the WordPress copy of one API post. Unchanged posts are left alone unless
	 * $force (a push) asks for the canonical metadata to be refreshed.
	 *
	 * @param array<string,mixed> $p     API post (GET /blog or GET /blog/{slug}).
	 * @param bool                $force Re-write even when updatedAt is unchanged.
	 * @return int WordPress post ID, or 0 on failure.
	 */
	public function upsert( array $p, bool $force ): int {
		$this->last_changed = false;
		$kw_id              = self::clean_id( (string) ( $p['id'] ?? '' ) );
		$title              = sanitize_text_field( (string) ( $p['title'] ?? '' ) );
		if ( '' === $kw_id || '' === $title ) {
			return 0;
		}
		$existing = $this->find( $kw_id );
		$updated  = sanitize_text_field( (string) ( $p['updatedAt'] ?? ( $p['publishedAt'] ?? '' ) ) );
		$meta     = array(
			self::META_ID        => $kw_id,
			self::META_LANGUAGE  => sanitize_key( (string) ( $p['language'] ?? 'en' ) ),
			self::META_UPDATED   => $updated,
			self::META_HOME      => self::clean_home( (string) ( $p['home'] ?? '' ) ),
			self::META_BOOKING   => esc_url_raw( (string) ( $p['bookingUrl'] ?? '' ) ),
			self::META_CANONICAL => esc_url_raw( (string) ( $p['canonicalUrl'] ?? '' ) ),
		);
		if ( $existing > 0 && ! $force && 'publish' === get_post_status( $existing )
			&& (string) get_post_meta( $existing, self::META_UPDATED, true ) === $updated ) {
			return $existing;
		}

		$data      = array(
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => $title,
			'post_content' => wp_kses_post( (string) ( $p['contentHtml'] ?? '' ) ),
			'post_excerpt' => sanitize_textarea_field( (string) ( $p['excerpt'] ?? '' ) ),
			'post_name'    => sanitize_title( (string) ( $p['slug'] ?? $title ) ),
			'post_author'  => $this->author(),
			'meta_input'   => $meta,
		);
		$published = strtotime( (string) ( $p['publishedAt'] ?? '' ) );
		if ( false !== $published && $published > 0 ) {
			$data['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', $published );
			$data['post_date']     = get_date_from_gmt( $data['post_date_gmt'] );
		}
		if ( $existing > 0 ) {
			$data['ID'] = $existing;
			// A copy edited in WordPress is overwritten: KwaWingu is where the post is written.
			$wp_id = wp_update_post( $data, true );
		} else {
			$wp_id = wp_insert_post( $data, true );
		}
		if ( is_wp_error( $wp_id ) || ! is_int( $wp_id ) || $wp_id <= 0 ) {
			return 0;
		}
		$this->last_changed = true;

		$categories = array();
		foreach ( self::strings( $p['categories'] ?? ( isset( $p['category'] ) ? array( $p['category'] ) : array() ) ) as $name ) {
			$term = term_exists( $name, 'category' );
			if ( ! $term ) {
				$term = wp_insert_term( $name, 'category' );
			}
			if ( is_array( $term ) && isset( $term['term_id'] ) ) {
				$categories[] = (int) $term['term_id'];
			}
		}
		if ( ! empty( $categories ) ) {
			wp_set_post_categories( $wp_id, $categories, false );
		}
		wp_set_post_tags( $wp_id, self::strings( $p['tags'] ?? array() ), false );

		$cover = esc_url_raw( (string) ( $p['coverImageUrl'] ?? '' ) );
		update_post_meta( $wp_id, self::META_COVER, $cover );
		if ( 'sideload' === $this->settings->get_media_mode() && ! wp_next_scheduled( self::IMAGES_HOOK, array( $wp_id ) ) ) {
			wp_schedule_single_event( time(), self::IMAGES_HOOK, array( $wp_id ) );
		}
		return $wp_id;
	}

	/**
	 * Background event: copies the cover and up to MAX_INLINE_IMAGES inline images into the media
	 * library and points the post at the local copies. Each source is downloaded once (kept in a map).
	 *
	 * @param int $wp_id WordPress post ID.
	 * @return void
	 */
	public function import_images( $wp_id ): void {
		$wp_id = (int) $wp_id;
		if ( $wp_id <= 0 || null === $this->media || '' === (string) get_post_meta( $wp_id, self::META_ID, true ) ) {
			return;
		}
		$cover = (string) get_post_meta( $wp_id, self::META_COVER, true );
		if ( '' !== $cover ) {
			$this->media->ingest_cover( $wp_id, $cover );
		}
		$post = get_post( $wp_id );
		if ( ! $post ) {
			return;
		}
		$content = (string) $post->post_content;
		$map     = get_post_meta( $wp_id, self::META_IMAGES, true );
		$map     = is_array( $map ) ? $map : array();
		$changed = false;
		$count   = 0;
		foreach ( self::inline_images( $content ) as $src ) {
			if ( $count >= self::MAX_INLINE_IMAGES ) {
				break;
			}
			++$count;
			if ( empty( $map[ $src ] ) ) {
				$attachment = $this->media->sideload( $src, $wp_id );
				if ( $attachment <= 0 ) {
					continue;
				}
				$map[ $src ] = (int) $attachment;
			}
			$local = wp_get_attachment_url( (int) $map[ $src ] );
			if ( is_string( $local ) && '' !== $local ) {
				$content = str_replace( $src, $local, $content );
				$changed = true;
			}
		}
		update_post_meta( $wp_id, self::META_IMAGES, $map );
		if ( $changed ) {
			wp_update_post(
				array(
					'ID'           => $wp_id,
					'post_content' => wp_kses_post( $content ),
				)
			);
		}
	}

	/**
	 * The https image addresses in a post body, in order, once each.
	 *
	 * @param string $html Post body.
	 * @return array<int,string>
	 */
	public static function inline_images( string $html ): array {
		if ( ! preg_match_all( '/<img\b[^>]*\bsrc\s*=\s*["\'](https:\/\/[^"\']+)["\']/i', $html, $m ) ) {
			return array();
		}
		return array_values( array_unique( array_map( 'html_entity_decode', $m[1] ) ) );
	}

	/**
	 * Takes a copy down: back to draft (unpublished, or a language the site no longer shows), or to
	 * the bin (deleted in KwaWingu; WordPress empties the bin after 30 days).
	 *
	 * @param string $kw_id KwaWingu post id.
	 * @param bool   $trash Move to the bin instead of drafting.
	 * @return bool Whether a copy existed.
	 */
	public function remove( string $kw_id, bool $trash ): bool {
		$wp_id = $this->find( $kw_id );
		if ( $wp_id <= 0 ) {
			return false;
		}
		if ( $trash ) {
			wp_trash_post( $wp_id );
		} elseif ( 'publish' === get_post_status( $wp_id ) ) {
			wp_update_post(
				array(
					'ID'          => $wp_id,
					'post_status' => 'draft',
				)
			);
		}
		return true;
	}

	// ── canonical ───────────────────────────────────────────────────────────────────

	/**
	 * The one canonical address for a synced post, or '' to keep WordPress's own (its permalink).
	 *
	 * - The operator's own canonical (a syndicated original) when it is on another site.
	 * - This copy is the home (the operator's blog lives on WordPress): its own permalink.
	 * - Otherwise the booking site page, the original.
	 *
	 * @param int $wp_id WordPress post ID.
	 * @return string
	 */
	public function canonical_for( int $wp_id ): string {
		if ( $wp_id <= 0 || '' === (string) get_post_meta( $wp_id, self::META_ID, true ) ) {
			return '';
		}
		$own_host  = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$canonical = (string) get_post_meta( $wp_id, self::META_CANONICAL, true );
		if ( '' !== $canonical ) {
			$host = (string) wp_parse_url( $canonical, PHP_URL_HOST );
			if ( '' !== $host && self::bare( $host ) !== self::bare( $own_host ) ) {
				return $canonical;
			}
		}
		if ( self::HOME_WP === (string) get_post_meta( $wp_id, self::META_HOME, true ) ) {
			return '';
		}
		return (string) get_post_meta( $wp_id, self::META_BOOKING, true );
	}

	/**
	 * Filter for get_canonical_url (WordPress's own rel=canonical).
	 *
	 * @param string $url  Canonical URL.
	 * @param mixed  $post Post object.
	 * @return string
	 */
	public function filter_canonical( $url, $post = null ) {
		$id = is_object( $post ) && isset( $post->ID ) ? (int) $post->ID : 0;
		$c  = $this->canonical_for( $id );
		return '' !== $c ? $c : $url;
	}

	/**
	 * Filter for SEO plugins' canonical (Yoast SEO, Rank Math) on a single synced post.
	 *
	 * @param mixed $url Canonical URL.
	 * @return mixed
	 */
	public function filter_seo_canonical( $url ) {
		if ( ! function_exists( 'is_singular' ) || ! is_singular( 'post' ) ) {
			return $url;
		}
		$c = $this->canonical_for( (int) get_queried_object_id() );
		return '' !== $c ? $c : $url;
	}

	// ── lookups ─────────────────────────────────────────────────────────────────────

	/**
	 * The WordPress copy of a KwaWingu post, any status but the bin's own purge.
	 *
	 * @param string $kw_id KwaWingu post id.
	 * @return int WordPress post ID or 0.
	 */
	public function find( string $kw_id ): int {
		if ( '' === $kw_id ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'        => 'post',
				'post_status'      => 'any',
				'meta_key'         => self::META_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one indexed key lookup per synced post.
				'meta_value'       => $kw_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
				'fields'           => 'ids',
				'posts_per_page'   => 1,
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
		return empty( $ids ) ? 0 : (int) $ids[0];
	}

	/**
	 * Every synced copy: WordPress ID => KwaWingu id.
	 *
	 * @return array<int,string>
	 */
	private function synced_ids(): array {
		$ids = get_posts(
			array(
				'post_type'        => 'post',
				'post_status'      => 'publish',
				'meta_key'         => self::META_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- cron only.
				'fields'           => 'ids',
				'posts_per_page'   => 1000,
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
		$out = array();
		foreach ( (array) $ids as $id ) {
			$out[ (int) $id ] = (string) get_post_meta( (int) $id, self::META_ID, true );
		}
		return $out;
	}

	/**
	 * The author for synced posts: the chosen user when they can publish, else the first administrator.
	 *
	 * @return int
	 */
	private function author(): int {
		$id = $this->settings->blog_author();
		if ( $id > 0 && user_can( $id, 'publish_posts' ) ) {
			return $id;
		}
		$admins = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'fields'  => 'ID',
			)
		);
		return empty( $admins ) ? 0 : (int) $admins[0];
	}

	/**
	 * A KwaWingu post id (a UUID), or '' when the value is not one.
	 *
	 * @param string $id Raw id.
	 * @return string
	 */
	public static function clean_id( string $id ): string {
		$id = strtolower( trim( $id ) );
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id ) ? $id : '';
	}

	/**
	 * One of the three homes, BOOKING_SITE when unknown.
	 *
	 * @param string $home Raw value.
	 * @return string
	 */
	public static function clean_home( string $home ): string {
		return in_array( $home, array( 'BOOKING_SITE', self::HOME_WP, 'OWN_SITE' ), true ) ? $home : 'BOOKING_SITE';
	}

	/**
	 * Clean, non-empty, unique strings (categories, tags), at most 20.
	 *
	 * @param mixed $values Raw list.
	 * @return array<int,string>
	 */
	private static function strings( $values ): array {
		$out = array();
		foreach ( is_array( $values ) ? $values : array() as $v ) {
			$v = sanitize_text_field( (string) $v );
			if ( '' !== $v ) {
				$out[] = $v;
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 20 );
	}

	/**
	 * A host without its www.
	 *
	 * @param string $host Host name.
	 * @return string
	 */
	private static function bare( string $host ): string {
		$host = strtolower( $host );
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}
}
