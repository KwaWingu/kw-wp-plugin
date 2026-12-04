<?php
/**
 * Settings → KwaWingu Tours admin screen.
 *
 * @package KwaWingu\Tours
 */

namespace KwaWingu\Tours;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Settings → KwaWingu Tours admin screen.
 */
class Admin_Page {

	const REGEN_ACTION = 'kwawingu_tours_regen_push_secret';

	/**
	 * Plugin settings instance.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Sync controller instance.
	 *
	 * @var Sync_Controller
	 */
	private $controller;

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings   Plugin settings instance.
	 * @param Sync_Controller $controller Sync controller instance.
	 */
	public function __construct( Settings $settings, Sync_Controller $controller ) {
		$this->settings   = $settings;
		$this->controller = $controller;
	}

	/**
	 * Registers admin menu hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_' . self::REGEN_ACTION, array( $this, 'handle_regenerate_secret' ) );
	}

	/**
	 * Handles the "Regenerate secret" admin POST action.
	 *
	 * @return void
	 */
	public function handle_regenerate_secret(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'kwawingu-tours' ) );
		}
		check_admin_referer( self::REGEN_ACTION );
		$this->settings->regenerate_push_secret();
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'                      => 'kwawingu-tours',
					'kwawingu_tours_new_secret' => '1',
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Adds the plugin options page under the Settings menu.
	 *
	 * @return void
	 */
	public function add_menu(): void {
		add_options_page(
			__( 'KwaWingu Tours', 'kwawingu-tours' ),
			__( 'KwaWingu Tours', 'kwawingu-tours' ),
			'manage_options',
			'kwawingu-tours',
			array( $this, 'render' )
		);
	}

	/**
	 * Renders the admin settings page HTML.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$slug         = $this->settings->get_slug();
		$public_key   = $this->settings->get_public_key();
		$booking_mode = $this->settings->get_booking_mode();
		$opt          = Settings::OPTION;
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'KwaWingu Tours', 'kwawingu-tours' ); ?></h1>
			<p><?php echo esc_html__( 'Connect your KwaWingu Tours account with the operator slug and API keys from your KwaWingu dashboard (Settings, API keys). Live keys need API access on your KwaWingu account, a paid part of the KwaWingu service.', 'kwawingu-tours' ); ?></p>
			<p><?php echo esc_html__( 'Test keys (kw_pk_test_ and kw_sk_test_) connect this site to the private sandbox of your KwaWingu account instead: sample tours, and bookings and payments that are never real. Use them to try every block and the on-site booking form before you go live.', 'kwawingu-tours' ); ?></p>
			<?php $this->render_mode_notice(); ?>
			<form method="post" action="options.php">
				<?php settings_fields( 'kwawingu_tours_settings_group' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="kwawingu_tours_slug"><?php echo esc_html__( 'Operator slug', 'kwawingu-tours' ); ?></label></th>
						<td><input name="<?php echo esc_attr( $opt ); ?>[slug]" id="kwawingu_tours_slug" type="text" class="regular-text" value="<?php echo esc_attr( $slug ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="kwawingu_tours_public_key"><?php echo esc_html__( 'Public API key', 'kwawingu-tours' ); ?></label></th>
						<td><input name="<?php echo esc_attr( $opt ); ?>[public_key]" id="kwawingu_tours_public_key" type="text" class="regular-text" value="<?php echo esc_attr( $public_key ); ?>" autocomplete="off" />
							<p class="description"><?php echo esc_html__( 'A publishable key (kw_pk_) with the read permissions: whole-site bundle, company details, tours, availability, departures, trip calculator and read bookings.', 'kwawingu-tours' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="kwawingu_tours_booking_mode"><?php echo esc_html__( 'Booking mode', 'kwawingu-tours' ); ?></label></th>
						<td>
							<select name="<?php echo esc_attr( $opt ); ?>[booking_mode]" id="kwawingu_tours_booking_mode">
								<?php foreach ( array( 'redirect', 'widget', 'onsite' ) as $mode ) : ?>
									<option value="<?php echo esc_attr( $mode ); ?>" <?php selected( $booking_mode, $mode ); ?>><?php echo esc_html( $mode ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="kwawingu_tours_private_key"><?php echo esc_html__( 'Private API key (on-site booking only)', 'kwawingu-tours' ); ?></label></th>
						<td>
							<input name="<?php echo esc_attr( $opt ); ?>[private_key]" id="kwawingu_tours_private_key" type="password" class="regular-text" value="<?php echo esc_attr( $this->settings->get_private_key() ); ?>" autocomplete="off" />
							<p class="description"><?php echo esc_html__( 'A secret key (kw_sk_) with the price quotes, create bookings, take payments and inquiries permissions. Needed for on-site booking and the Inquiry Form. Stored server-side, never shown on your website.', 'kwawingu-tours' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Email me on new on-site bookings', 'kwawingu-tours' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[notify_enabled]" value="1" <?php checked( $this->settings->notifications_enabled() ); ?> />
								<?php echo esc_html__( 'Send me a notification', 'kwawingu-tours' ); ?>
							</label>
							<p class="description"><?php echo esc_html__( 'Guest booking confirmations are sent by KwaWingu; this only notifies you.', 'kwawingu-tours' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="kwawingu_tours_notify_email"><?php echo esc_html__( 'Notification email', 'kwawingu-tours' ); ?></label></th>
						<td><input type="email" id="kwawingu_tours_notify_email" class="regular-text" name="<?php echo esc_attr( $opt ); ?>[notify_email]" value="<?php echo esc_attr( $this->settings->notification_recipient() ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Save booking leads', 'kwawingu-tours' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[capture_leads]" value="1" <?php checked( $this->settings->lead_capture_enabled() ); ?> />
								<?php echo esc_html__( 'Store on-site booking guest details under Leads', 'kwawingu-tours' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Blog sync', 'kwawingu-tours' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[blog_sync]" value="1" <?php checked( $this->settings->blog_sync_enabled() ); ?> />
								<?php echo esc_html__( 'Copy my KwaWingu blog posts into this site as WordPress posts', 'kwawingu-tours' ); ?>
							</label>
							<p class="description"><?php echo esc_html__( 'Posts are copied when you publish them in KwaWingu (through the instant resync connection below) and checked on every catalog sync. Edit them in KwaWingu: a change made here is replaced at the next sync. The public key needs the Blog permission.', 'kwawingu-tours' ); ?></p>
							<p class="description"><?php echo esc_html__( 'Search engines get one original of each post. To make this site the original, choose "On my WordPress site" in KwaWingu (Blog, Your own website). Until then each copy here points to your KwaWingu booking site.', 'kwawingu-tours' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="kwawingu_tours_blog_author"><?php echo esc_html__( 'Blog post author', 'kwawingu-tours' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_users(
								array(
									'name'              => $opt . '[blog_author]',
									'id'                => 'kwawingu_tours_blog_author',
									'capability'        => array( 'publish_posts' ),
									'selected'          => $this->settings->blog_author(),
									'show_option_none'  => __( 'The first administrator', 'kwawingu-tours' ),
									'option_none_value' => '0',
								)
							);
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Blog languages', 'kwawingu-tours' ); ?></th>
						<td>
							<?php
							$kwawingu_tours_langs = array(
								'en' => __( 'English', 'kwawingu-tours' ),
								'sw' => __( 'Swahili', 'kwawingu-tours' ),
								'fr' => __( 'French', 'kwawingu-tours' ),
								'de' => __( 'German', 'kwawingu-tours' ),
								'es' => __( 'Spanish', 'kwawingu-tours' ),
								'it' => __( 'Italian', 'kwawingu-tours' ),
							);
							$kwawingu_tours_on    = $this->settings->blog_languages();
							foreach ( $kwawingu_tours_langs as $kwawingu_tours_code => $kwawingu_tours_label ) :
								?>
								<label style="margin-right:12px;">
									<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[blog_languages][]" value="<?php echo esc_attr( $kwawingu_tours_code ); ?>" <?php checked( in_array( $kwawingu_tours_code, $kwawingu_tours_on, true ) ); ?> />
									<?php echo esc_html( $kwawingu_tours_label ); ?>
								</label>
							<?php endforeach; ?>
							<p class="description"><?php echo esc_html__( 'Posts in the languages you tick are copied here. Others stay on your KwaWingu booking site only.', 'kwawingu-tours' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		<?php
		$status = get_option( \KwaWingu\Tours\Sync_Controller::STATUS_OPT, array() );
		?>
		<hr />
		<h2><?php echo esc_html__( 'Catalog sync', 'kwawingu-tours' ); ?></h2>
		<?php if ( ! empty( $status['ran_at'] ) ) : ?>
			<p>
				<?php
				echo esc_html(
					sprintf(
					/* translators: 1: created, 2: updated, 3: unpublished */
						__( 'Last sync — created %1$d, updated %2$d, unpublished %3$d.', 'kwawingu-tours' ),
						(int) ( $status['created'] ?? 0 ),
						(int) ( $status['updated'] ?? 0 ),
						(int) ( $status['unpublished'] ?? 0 )
					)
				);
				?>
			</p>
			<?php if ( ! empty( $status['destinations'] ) && is_array( $status['destinations'] ) ) : ?>
				<p>
					<?php
					echo esc_html(
						sprintf(
						/* translators: 1: created, 2: updated, 3: unpublished */
							__( 'Destinations — created %1$d, updated %2$d, unpublished %3$d.', 'kwawingu-tours' ),
							(int) ( $status['destinations']['created'] ?? 0 ),
							(int) ( $status['destinations']['updated'] ?? 0 ),
							(int) ( $status['destinations']['unpublished'] ?? 0 )
						)
					);
					?>
				</p>
			<?php endif; ?>
			<?php if ( ! empty( $status['errors'] ) ) : ?>
				<div class="notice notice-warning inline"><p><?php echo esc_html( implode( ' | ', array_map( 'strval', $status['errors'] ) ) ); ?></p></div>
			<?php endif; ?>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( \KwaWingu\Tours\Sync_Controller::ACTION ); ?>" />
			<?php wp_nonce_field( \KwaWingu\Tours\Sync_Controller::ACTION ); ?>
			<?php submit_button( __( 'Sync now', 'kwawingu-tours' ), 'secondary' ); ?>
		</form>
		<?php
		$this->render_push_section();
		// The sync and push sections belong inside .wrap too: outside it they render
		// without the admin page gutter and are missed by anything reading the page.
		echo '</div>';
	}

	/**
	 * Says which KwaWingu account the configured keys reach: live, the sandbox, or both.
	 *
	 * @return void
	 */
	private function render_mode_notice(): void {
		$mode = $this->settings->key_mode();
		if ( Settings::MODE_TEST === $mode ) {
			echo '<div class="notice notice-info inline"><p><strong>' . esc_html__( 'Test mode.', 'kwawingu-tours' ) . '</strong> '
				. esc_html__( 'This site reads and books in your KwaWingu sandbox. No guest is emailed and no money moves. In the on-site booking form, pay with +255700000001 (pays at once), +255700000002 (fails) or +255700000003 (stays pending). Synced tours are the sandbox tours: switch to live keys and sync again before you launch.', 'kwawingu-tours' )
				. '</p></div>';
		}
		if ( in_array( $this->settings->get_booking_mode(), array( 'redirect', 'widget' ), true ) && 'off' === get_option( Sync::OPTION_HOSTED_BOOKING, '' ) ) {
			echo '<div class="notice notice-warning inline"><p>'
				. esc_html__( 'Your KwaWingu booking site is hidden, so the Redirect and Widget booking modes send guests to pages that cannot be opened. Choose On-site booking below, or make your KwaWingu booking site public in your KwaWingu dashboard.', 'kwawingu-tours' )
				. '</p></div>';
		}
		if ( Settings::MODE_MIXED === $mode ) {
			echo '<div class="notice notice-error inline"><p>'
				. esc_html__( 'One API key is a test key and the other a live key. Use two test keys to try the plugin against your KwaWingu sandbox, or two live keys for real bookings.', 'kwawingu-tours' )
				. '</p></div>';
		}
	}

	/**
	 * Renders the instant-resync (push) section: endpoint URL, shared secret, regenerate.
	 *
	 * @return void
	 */
	private function render_push_section(): void {
		// Generated on activation; generated here too so sites upgrading from an older
		// version get a secret without having to deactivate and reactivate.
		$secret = $this->settings->ensure_push_secret();
		?>
		<hr />
		<h2><?php echo esc_html__( 'Instant resync', 'kwawingu-tours' ); ?></h2>
		<p><?php echo esc_html__( 'Paste these into your KwaWingu dashboard so edits to a tour reach this site in seconds instead of waiting for the next scheduled sync.', 'kwawingu-tours' ); ?></p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="kwawingu_tours_push_url"><?php echo esc_html__( 'Endpoint URL', 'kwawingu-tours' ); ?></label></th>
				<td>
					<input type="text" id="kwawingu_tours_push_url" class="large-text code" readonly value="<?php echo esc_attr( \KwaWingu\Tours\Push_Endpoint::endpoint_url() ); ?>" onfocus="this.select();" />
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="kwawingu_tours_push_secret"><?php echo esc_html__( 'Signing secret', 'kwawingu-tours' ); ?></label></th>
				<td>
					<input type="text" id="kwawingu_tours_push_secret" class="large-text code" readonly value="<?php echo esc_attr( $secret ); ?>" onfocus="this.select();" />
					<p class="description"><?php echo esc_html__( 'Requests must send X-KW-Timestamp (unix seconds) and X-KW-Signature — the hex HMAC-SHA256 of "{timestamp}.{body}" using this secret. Requests older than 5 minutes are rejected.', 'kwawingu-tours' ); ?></p>
				</td>
			</tr>
		</table>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::REGEN_ACTION ); ?>" />
			<?php wp_nonce_field( self::REGEN_ACTION ); ?>
			<?php submit_button( __( 'Regenerate secret', 'kwawingu-tours' ), 'secondary', 'submit', true, array( 'onclick' => 'return confirm("' . esc_attr__( 'Regenerating invalidates the old secret. Update it in KwaWingu afterwards.', 'kwawingu-tours' ) . '");' ) ); ?>
		</form>
		<?php
	}
}
