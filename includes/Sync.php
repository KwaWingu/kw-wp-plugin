<?php
/**
 * Imports the operator's KwaWingu catalog into kwawingu_tour posts.
 *
 * @package KwaWingu\Tours
 */

namespace KwaWingu\Tours;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Imports the operator's KwaWingu catalog into kwawingu_tour posts.
 *
 * Upserts by the kwawingu_tours_id meta. Structured meta is always refreshed; title/body
 * are written only for new posts or posts the operator has not locked by
 * editing. Tours that vanish from the API are drafted (never hard-deleted).
 */
class Sync {

	const META_ID   = 'kwawingu_tours_id';
	const META_LOCK = 'kwawingu_tours_content_locked';

	/** Set to '1' on content synced with test keys (from the KwaWingu sandbox). */
	const META_SANDBOX = 'kwawingu_tours_sandbox';

	/**
	 * API client instance.
	 *
	 * @var Api_Client
	 */
	private $api;

	/**
	 * Media handler instance.
	 *
	 * @var Media|null
	 */
	private $media;

	/**
	 * Whether this run reads the KwaWingu sandbox (test keys).
	 *
	 * @var bool
	 */
	private $sandbox;

	/**
	 * Initialises the sync service with an API client and optional media handler.
	 *
	 * @param Api_Client    $api      API client to fetch tour data.
	 * @param Media|null    $media    Optional media handler for cover images.
	 * @param Settings|null $settings Settings, to know whether test keys are configured.
	 */
	public function __construct( Api_Client $api, ?Media $media = null, ?Settings $settings = null ) {
		$this->api     = $api;
		$this->media   = $media;
		$this->sandbox = null !== $settings && $settings->is_test_mode();
	}

	/**
	 * Runs a full sync of all tours from the KwaWingu API.
	 *
	 * @return array{created:int,updated:int,unpublished:int,errors:array<int,string>}
	 */
	public function run(): array {
		$result = array(
			'created'      => 0,
			'updated'      => 0,
			'unpublished'  => 0,
			'destinations' => array(
				'created'     => 0,
				'updated'     => 0,
				'unpublished' => 0,
			),
			'errors'       => array(),
		);

		$complete = true;
		try {
			$site  = $this->api->get_site();
			$tours = isset( $site['tours'] ) && is_array( $site['tours'] ) ? $site['tours'] : array();
			// /site carries at most 200 tours and says so with toursTruncated. Read the rest
			// from the paged /tours listing, else the sweep below would draft every tour past
			// the 200th as "gone".
			if ( ! empty( $site['toursTruncated'] ) ) {
				$beyond   = $this->tours_beyond_bundle( $tours );
				$tours    = array_merge( $tours, $beyond['tours'] );
				$complete = $beyond['complete'];
			}
		} catch ( Api_Exception $e ) {
			// The owner reads this on the settings page: name the fix, not the status.
			Api_Status::record_failure( $e );
			$result['errors'][] = Api_Status::owner_message( $e );
			return $result;
		}
		Api_Status::record_success();
		self::remember_hosted_booking( isset( $site['profile'] ) && is_array( $site['profile'] ) ? $site['profile'] : array() );

		$seen_ids = array();

		foreach ( $tours as $tour ) {
			if ( ! is_array( $tour ) ) {
				continue;
			}
			$kwawingu_tours_id = (string) ( $tour['id'] ?? '' );
			if ( '' === $kwawingu_tours_id ) {
				$result['errors'][] = 'Skipped a tour with no id.';
				continue;
			}
			$seen_ids[] = $kwawingu_tours_id;

			$existing = $this->find_post_by_kwawingu_tours_id( $kwawingu_tours_id );
			if ( 0 === $existing ) {
				$new_id = $this->insert_tour( $tour, $kwawingu_tours_id );
				if ( $new_id > 0 ) {
					++$result['created'];
				} else {
					$result['errors'][] = "Failed to create tour {$kwawingu_tours_id}.";
				}
			} else {
				$this->update_tour( $existing, $tour );
				++$result['updated'];
			}
		}

		// Guard: never soft-unpublish the whole catalog on a blank/partial upstream
		// response. Only sweep when this run actually saw tours, and all of them.
		if ( ! $complete ) {
			$result['errors'][] = 'KwaWingu returned only part of a large catalog; skipped unpublish to protect the catalog.';
		} elseif ( $result['created'] + $result['updated'] > 0 ) {
			$result['unpublished'] = $this->unpublish_missing( $seen_ids );
		} else {
			// Nothing created or updated (empty or all-parse-failed response) — skip the
			// sweep so a blank/partial upstream response can't draft the whole catalog.
			$result['errors'][] = 'Sync returned no usable tours; skipped unpublish to protect the catalog.';
		}

		$destinations           = isset( $site['destinations'] ) && is_array( $site['destinations'] ) ? $site['destinations'] : array();
		$result['destinations'] = $this->sync_destinations( $destinations );

		return $result;
	}

	/** Option: whether the operator's hosted KwaWingu booking pages take bookings ('on' / 'off'). */
	const OPTION_HOSTED_BOOKING = 'kwawingu_tours_hosted_booking';

	/**
	 * Remembers OperatorProfile.bookingEngineEnabled. Redirect and Widget booking send
	 * guests to the hosted pages, which do not take bookings while it is off (many
	 * operators sell only through the API); the settings page warns about that pairing.
	 *
	 * @param array<string,mixed> $profile The /site bundle's profile section.
	 * @return void
	 */
	private static function remember_hosted_booking( array $profile ): void {
		if ( ! array_key_exists( 'bookingEngineEnabled', $profile ) || ! function_exists( 'update_option' ) ) {
			return;
		}
		update_option( self::OPTION_HOSTED_BOOKING, false === $profile['bookingEngineEnabled'] ? 'off' : 'on', false );
	}

	/** Most /tours pages read when the /site bundle was truncated (1,000 tours). */
	const MAX_EXTRA_PAGES = 10;

	/**
	 * Tours the /site bundle left out (it stops at 200), read from /tours + /tours/{slug}.
	 *
	 * @param array<int,mixed> $bundle Tours the bundle did carry.
	 * @return array{tours:array<int,array<string,mixed>>,complete:bool}
	 */
	private function tours_beyond_bundle( array $bundle ): array {
		$have = array();
		foreach ( $bundle as $tour ) {
			if ( is_array( $tour ) && isset( $tour['slug'] ) ) {
				$have[ (string) $tour['slug'] ] = true;
			}
		}
		$extra = array();
		try {
			for ( $page = 0; $page < self::MAX_EXTRA_PAGES; $page++ ) {
				$list = $this->api->get(
					'/tours',
					array(
						'page' => $page,
						'size' => Live_Catalog::PAGE_SIZE,
					)
				);
				$rows = isset( $list['data'] ) && is_array( $list['data'] ) ? $list['data'] : array();
				foreach ( $rows as $row ) {
					$slug = is_array( $row ) ? (string) ( $row['slug'] ?? '' ) : '';
					if ( '' === $slug || isset( $have[ $slug ] ) ) {
						continue;
					}
					$have[ $slug ] = true;
					$detail        = $this->api->get( '/tours/' . rawurlencode( $slug ) );
					$extra[]       = $detail;
				}
				if ( empty( $list['hasMore'] ) || empty( $rows ) ) {
					return array(
						'tours'    => $extra,
						'complete' => true,
					);
				}
			}
		} catch ( Api_Exception $e ) {
			return array(
				'tours'    => $extra,
				'complete' => false,
			);
		}
		return array(
			'tours'    => $extra,
			'complete' => false,
		);
	}

	/**
	 * Upserts the operator's destinations into kwawingu_destination posts.
	 *
	 * The Destinations Grid block has always queried kwawingu_destination, but nothing ever
	 * wrote one, so the grid rendered "No destinations yet." on every site. The /site
	 * bundle carries the destinations; this mirrors them the same way tours are.
	 *
	 * @param array<int,mixed> $rows Destination rows from the /site bundle.
	 * @return array{created:int,updated:int,unpublished:int}
	 */
	private function sync_destinations( array $rows ): array {
		$out  = array(
			'created'     => 0,
			'updated'     => 0,
			'unpublished' => 0,
		);
		$seen = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$kwawingu_tours_id = (string) ( $row['id'] ?? '' );
			$name              = (string) ( $row['name'] ?? '' );
			if ( '' === $kwawingu_tours_id || '' === $name ) {
				continue;
			}
			$seen[]   = $kwawingu_tours_id;
			$existing = $this->find_post_by_kwawingu_tours_id( $kwawingu_tours_id, Cpt::DESTINATION );
			$content  = wp_strip_all_tags( (string) ( $row['description'] ?? '' ) );
			if ( 0 === $existing ) {
				$id = wp_insert_post(
					array(
						'post_type'    => Cpt::DESTINATION,
						'post_status'  => 'publish',
						'post_title'   => sanitize_text_field( $name ),
						'post_content' => $content,
					)
				);
				if ( ! is_int( $id ) || $id <= 0 ) {
					continue;
				}
				++$out['created'];
			} else {
				$id      = $existing;
				$payload = array( 'ID' => $id );
				if ( '1' !== (string) get_post_meta( $id, self::META_LOCK, true ) ) {
					$payload['post_title']   = sanitize_text_field( $name );
					$payload['post_content'] = $content;
				}
				wp_update_post( $payload );
				++$out['updated'];
			}
			update_post_meta( $id, self::META_ID, $kwawingu_tours_id );
			update_post_meta( $id, self::META_SANDBOX, $this->sandbox ? '1' : '' );
			// The API's slug is what the hosted destination page is addressed by
			// ({hostedBase}/{operator}/destinations/{slug}); the grid links there.
			update_post_meta( $id, 'kwawingu_tours_slug', sanitize_title( (string) ( $row['slug'] ?? '' ) ) );
			update_post_meta( $id, 'kwawingu_tours_region', sanitize_text_field( (string) ( $row['region'] ?? '' ) ) );
			update_post_meta( $id, 'kwawingu_tours_country', sanitize_text_field( (string) ( $row['country'] ?? '' ) ) );
			update_post_meta( $id, 'kwawingu_tours_destination_type', sanitize_text_field( (string) ( $row['destinationType'] ?? '' ) ) );
			$cover = $this->esc_url_raw_or_empty( $row['coverImageUrl'] ?? '' );
			update_post_meta( $id, 'kwawingu_tours_cover_url', $cover );
			update_post_meta( $id, 'kwawingu_tours_synced_at', time() );
			if ( null !== $this->media && '' !== $cover ) {
				$this->media->ingest_cover( $id, $cover );
			}
		}
		if ( $out['created'] + $out['updated'] > 0 ) {
			$out['unpublished'] = $this->unpublish_missing( $seen, Cpt::DESTINATION );
		}
		return $out;
	}

	/**
	 * Returns the WordPress post ID for the given KwaWingu tour ID, or 0 if not found.
	 *
	 * @param string $kwawingu_tours_id    KwaWingu tour ID.
	 * @param string $post_type Post type to search (tours by default).
	 * @return int
	 */
	private function find_post_by_kwawingu_tours_id( string $kwawingu_tours_id, string $post_type = Cpt::TOUR ): int {
		$ids = get_posts(
			array(
				'post_type'      => $post_type,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- exact-match lookup on one plugin meta key over this site's own tour posts (a few hundred rows at most), not a user-driven search.
					array(
						'key'   => self::META_ID,
						'value' => $kwawingu_tours_id,
					),
				),
			)
		);
		return ! empty( $ids ) ? (int) $ids[0] : 0;
	}

	/**
	 * Inserts a new tour post and writes its meta.
	 *
	 * @param array<string,mixed> $tour   Tour data from the API.
	 * @param string              $kwawingu_tours_id KwaWingu tour ID.
	 * @return int New post ID on success, 0 on failure.
	 */
	private function insert_tour( array $tour, string $kwawingu_tours_id ): int {
		$id = wp_insert_post(
			array(
				'post_type'    => Cpt::TOUR,
				'post_status'  => 'publish',
				'post_title'   => sanitize_text_field( (string) ( $tour['title'] ?? '' ) ),
				'post_excerpt' => sanitize_text_field( (string) ( $tour['descriptionShort'] ?? '' ) ),
				'post_content' => wp_strip_all_tags( (string) ( $tour['description'] ?? $tour['descriptionFull'] ?? $tour['descriptionShort'] ?? '' ) ),
			)
		);
		if ( is_int( $id ) && $id > 0 ) {
			$this->write_meta( $id, $tour, $kwawingu_tours_id );
			return $id;
		}
		return 0;
	}

	/**
	 * Updates an existing tour post from the API data.
	 *
	 * @param int                 $post_id WordPress post ID.
	 * @param array<string,mixed> $tour    Tour data from the API.
	 */
	private function update_tour( int $post_id, array $tour ): void {
		$locked = '1' === (string) get_post_meta( $post_id, self::META_LOCK, true );

		$payload = array( 'ID' => $post_id );
		if ( ! $locked ) {
			$payload['post_title']   = sanitize_text_field( (string) ( $tour['title'] ?? '' ) );
			$payload['post_excerpt'] = sanitize_text_field( (string) ( $tour['descriptionShort'] ?? '' ) );
			$payload['post_content'] = wp_strip_all_tags( (string) ( $tour['description'] ?? $tour['descriptionFull'] ?? $tour['descriptionShort'] ?? '' ) );
		}
		wp_update_post( $payload );
		$existing_kwawingu_tours_id = (string) get_post_meta( $post_id, self::META_ID, true );
		$this->write_meta( $post_id, $tour, ! empty( $existing_kwawingu_tours_id ) ? $existing_kwawingu_tours_id : (string) ( $tour['id'] ?? '' ) );
	}

	/**
	 * Writes all structured meta fields to the post.
	 *
	 * @param int                 $post_id WordPress post ID.
	 * @param array<string,mixed> $tour    Tour data from the API.
	 * @param string              $kwawingu_tours_id  KwaWingu tour ID.
	 */
	private function write_meta( int $post_id, array $tour, string $kwawingu_tours_id ): void {
		update_post_meta( $post_id, self::META_ID, $kwawingu_tours_id );
		update_post_meta( $post_id, self::META_SANDBOX, $this->sandbox ? '1' : '' );
		update_post_meta( $post_id, 'kwawingu_tours_slug', sanitize_title( (string) ( $tour['slug'] ?? '' ) ) );
		// The API's public "from" price is basePriceAdult; 'price' is kept as a fallback
		// so an older/summary payload shape still populates the meta.
		update_post_meta( $post_id, 'kwawingu_tours_price', (int) round( (float) ( $tour['basePriceAdult'] ?? $tour['price'] ?? 0 ) ) );
		update_post_meta( $post_id, 'kwawingu_tours_currency', sanitize_text_field( (string) ( $tour['currency'] ?? '' ) ) );
		update_post_meta( $post_id, 'kwawingu_tours_duration_days', (int) ( $tour['durationDays'] ?? 0 ) );
		update_post_meta( $post_id, 'kwawingu_tours_difficulty', sanitize_text_field( (string) ( $tour['difficulty'] ?? '' ) ) );
		update_post_meta( $post_id, 'kwawingu_tours_type', sanitize_text_field( (string) ( $tour['type'] ?? $tour['productType'] ?? $tour['category'] ?? '' ) ) );
		update_post_meta( $post_id, 'kwawingu_tours_cover_url', $this->esc_url_raw_or_empty( $tour['coverImageUrl'] ?? '' ) );
		update_post_meta( $post_id, 'kwawingu_tours_rating', (float) ( $tour['rating'] ?? $tour['averageRating'] ?? 0 ) );
		update_post_meta( $post_id, 'kwawingu_tours_review_count', (int) ( $tour['reviewCount'] ?? 0 ) );
		// How the tour is sold: JOINING books a scheduled departure; PRIVATE and GROUP book a
		// date the guest picks; CUSTOM is quote-only. The on-site form needs the model to send.
		$models = array();
		foreach ( (array) ( $tour['supportedBookingModels'] ?? array() ) as $model ) {
			$model = strtoupper( sanitize_key( (string) $model ) );
			if ( in_array( $model, array( 'JOINING', 'PRIVATE', 'GROUP', 'CUSTOM' ), true ) ) {
				$models[] = $model;
			}
		}
		update_post_meta( $post_id, 'kwawingu_tours_booking_models', $models );
		$default_model = strtoupper( sanitize_key( (string) ( $tour['defaultBookingModel'] ?? '' ) ) );
		update_post_meta( $post_id, 'kwawingu_tours_default_model', in_array( $default_model, $models, true ) ? $default_model : '' );
		// Accommodation levels of a seasonal tiered rate card (e.g. Budget, Mid-range, Luxury).
		// POST /quote and /bookings take the chosen one as accommodationTier.
		$levels = array();
		foreach ( (array) ( $tour['accommodationTiers'] ?? array() ) as $level ) {
			$level = is_array( $level ) ? (string) ( $level['value'] ?? $level['label'] ?? '' ) : (string) $level;
			$level = sanitize_text_field( $level );
			if ( '' !== $level ) {
				$levels[] = $level;
			}
		}
		update_post_meta( $post_id, 'kwawingu_tours_levels', $levels );
		$gallery     = array();
		$gallery_src = $tour['gallery'] ?? ( $tour['galleryImageUrls'] ?? null );
		if ( is_array( $gallery_src ) ) {
			foreach ( $gallery_src as $url ) {
				$clean = $this->esc_url_raw_or_empty( $url );
				if ( '' !== $clean ) {
					$gallery[] = $clean;
				}
			}
		}
		update_post_meta( $post_id, 'kwawingu_tours_gallery', $gallery );
		update_post_meta( $post_id, 'kwawingu_tours_synced_at', time() );

		if ( null !== $this->media ) {
			$cover = (string) ( $tour['coverImageUrl'] ?? '' );
			if ( '' !== $cover ) {
				$this->media->ingest_cover( $post_id, $cover );
			}
			$gallery = get_post_meta( $post_id, 'kwawingu_tours_gallery', true );
			if ( is_array( $gallery ) && ! empty( $gallery ) ) {
				$this->media->ingest_gallery( $post_id, $gallery );
			}
		}
	}

	/**
	 * Sanitizes a URL value, returning an empty string for non-string or empty input.
	 *
	 * @param mixed $url URL value to sanitize.
	 * @return string
	 */
	private function esc_url_raw_or_empty( $url ): string {
		$url = is_string( $url ) ? $url : '';
		return '' === $url ? '' : ( function_exists( 'esc_url_raw' ) ? esc_url_raw( $url ) : $url );
	}

	/**
	 * Drafts any published tours whose KWT IDs were not seen in the latest sync.
	 *
	 * @param array<int,string> $seen_ids  KWT IDs seen during the current sync run.
	 * @param string            $post_type Post type to sweep (tours by default).
	 * @return int Number of posts drafted.
	 */
	private function unpublish_missing( array $seen_ids, string $post_type = Cpt::TOUR ): int {
		$all = get_posts(
			array(
				'post_type'      => $post_type,
				'post_status'    => array( 'publish' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);

		$count = 0;
		foreach ( (array) $all as $post_id ) {
			$kwawingu_tours_id = (string) get_post_meta( (int) $post_id, self::META_ID, true );
			$from_sandbox      = '1' === (string) get_post_meta( (int) $post_id, self::META_SANDBOX, true );
			// A test-key sync never drafts live content: trying the sandbox on a live site
			// must not take the real catalogue down. A live sync drafts sandbox content it
			// no longer sees, so sample tours do not linger after going live.
			if ( $this->sandbox && ! $from_sandbox ) {
				continue;
			}
			if ( '' !== $kwawingu_tours_id && ! in_array( $kwawingu_tours_id, $seen_ids, true ) ) {
				wp_update_post(
					array(
						'ID'          => (int) $post_id,
						'post_status' => 'draft',
					)
				);
				++$count;
			}
		}
		return $count;
	}
}
