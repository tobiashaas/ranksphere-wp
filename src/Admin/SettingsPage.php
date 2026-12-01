<?php
/**
 * The RankSphere admin page.
 *
 * @package RankSphere
 */

declare(strict_types=1);

namespace RankSphere\Admin;

use RankSphere\Connection\Connection;
use RankSphere\Connection\ConnectionStore;
use RankSphere\Connection\Disconnector;
use RankSphere\IndexNow\IndexNow;
use RankSphere\Seo\SeoPlugins;
use RankSphere\Support\App;
use RankSphere\Updates\Channel;
use RankSphere\Updates\Updater;

/**
 * RankSphere → Settings (administrators): connect, see the connection, disconnect, IndexNow, update channel.
 * The overview for everyone who writes is OverviewPage.
 */
final class SettingsPage {

	public const SLUG = 'ranksphere-settings';

	/** Only administrators connect the site or see its data. */
	public const CAPABILITY = 'manage_options';

	/** The admin-post action (and nonce action) that disconnects. */
	public const DISCONNECT_ACTION = 'ranksphere_disconnect';

	/** The admin-post action (and nonce action) that changes the update channel. */
	public const CHANNEL_ACTION = 'ranksphere_update_channel';

	/** The admin-post action (and nonce action) that turns IndexNow on or off. */
	public const INDEXNOW_ACTION = 'ranksphere_indexnow';

	/**
	 * Takes the connection store.
	 *
	 * @param ConnectionStore $store Where the connection lives.
	 */
	public function __construct( private readonly ConnectionStore $store = new ConnectionStore() ) {}

	/**
	 * Hooks the menu entry and the disconnect handler.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_' . self::DISCONNECT_ACTION, array( $this, 'handle_disconnect' ) );
		add_action( 'admin_post_' . self::CHANNEL_ACTION, array( $this, 'handle_channel' ) );
		add_action( 'admin_post_' . self::INDEXNOW_ACTION, array( $this, 'handle_indexnow' ) );
	}

	/**
	 * Adds the entry below "RankSphere".
	 */
	public function add_menu(): void {
		add_submenu_page(
			OverviewPage::SLUG,
			__( 'RankSphere settings', 'ranksphere' ),
			__( 'Settings', 'ranksphere' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * "Disconnect" (admin-post.php): nonce and capability, then back to the page.
	 */
	public function handle_disconnect(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage RankSphere.', 'ranksphere' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::DISCONNECT_ACTION );

		( new Disconnector( $this->store ) )->disconnect( ConnectionStore::REASON_ADMIN, true, true );

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * "Update channel" (admin-post.php): nonce and capability, then back to the page.
	 */
	public function handle_channel(): void {
		if ( ! current_user_can( 'update_plugins' ) || ! is_readable( dirname( __DIR__ ) . '/Updates/Updater.php' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage RankSphere.', 'ranksphere' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::CHANNEL_ACTION );

		$channel = isset( $_POST['channel'] ) && is_string( $_POST['channel'] ) ? sanitize_key( wp_unslash( $_POST['channel'] ) ) : '';
		Updater::set_channel( $channel );

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * "IndexNow" (admin-post.php): nonce and capability, then back to the page.
	 */
	public function handle_indexnow(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage RankSphere.', 'ranksphere' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::INDEXNOW_ACTION );

		IndexNow::set_enabled( isset( $_POST['indexnow'] ) && '1' === $_POST['indexnow'] );

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Renders the page.
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage RankSphere.', 'ranksphere' ) );
		}

		$connection = $this->store->get();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'RankSphere settings', 'ranksphere' ); ?></h1>
			<?php
			if ( null === $connection ) {
				$this->render_not_connected();
			} else {
				$this->render_connected( $connection );
			}

			$this->render_indexnow();

			if ( is_readable( dirname( __DIR__ ) . '/Updates/Updater.php' ) && current_user_can( 'update_plugins' ) ) {
				$this->render_updates();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Explains what connecting does and starts it in RankSphere.
	 */
	private function render_not_connected(): void {
		$note = $this->store->last_disconnect();

		if ( null !== $note ) {
			printf( '<div class="notice notice-info inline"><p>%s</p></div>', esc_html( $this->disconnect_message( $note['reason'] ) ) );
		}
		?>
		<p><?php esc_html_e( 'This site is not connected to RankSphere yet.', 'ranksphere' ); ?></p>
		<p><?php esc_html_e( 'Once connected, texts written in RankSphere arrive here as drafts and SEO titles and descriptions can be applied with one click. Nothing is sent to RankSphere before you connect.', 'ranksphere' ); ?></p>
		<p><?php esc_html_e( 'RankSphere asks WordPress for an application password. You approve it on the next page and can revoke it at any time under Users → Profile.', 'ranksphere' ); ?></p>
		<p>
			<a class="button button-primary" href="<?php echo esc_url( App::connect_url() ); ?>">
				<?php esc_html_e( 'Connect to RankSphere', 'ranksphere' ); ?>
			</a>
		</p>
		<?php
	}

	/**
	 * Shows the connection and offers to end it.
	 *
	 * @param Connection $connection The connection.
	 */
	private function render_connected( Connection $connection ): void {
		$user        = get_userdata( $connection->user_id );
		$seo_plugin  = SeoPlugins::active();
		$date_format = get_option( 'date_format' );
		?>
		<p><?php esc_html_e( 'This site is connected to RankSphere.', 'ranksphere' ); ?></p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Project', 'ranksphere' ); ?></th>
				<td><a href="<?php echo esc_url( $connection->project_url ); ?>"><?php echo esc_html( $connection->project_name ); ?></a></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Connected since', 'ranksphere' ); ?></th>
				<td><?php echo esc_html( (string) wp_date( is_string( $date_format ) && '' !== $date_format ? $date_format : 'Y-m-d', $connection->connected_at ) ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Approved by', 'ranksphere' ); ?></th>
				<td><?php echo esc_html( false !== $user ? $user->display_name : '–' ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'SEO plugin', 'ranksphere' ); ?></th>
				<td>
					<?php
					echo esc_html(
						null !== $seo_plugin
							? trim( $seo_plugin['name'] . ' ' . $seo_plugin['version'] )
							: __( 'None detected', 'ranksphere' )
					);
					?>
				</td>
			</tr>
		</table>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::DISCONNECT_ACTION ); ?>">
			<?php wp_nonce_field( self::DISCONNECT_ACTION ); ?>
			<p><?php esc_html_e( 'Disconnecting removes the application password RankSphere uses. Drafts and changes already made stay as they are.', 'ranksphere' ); ?></p>
			<?php submit_button( __( 'Disconnect', 'ranksphere' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * IndexNow: off until turned on here; says when another plugin does it already and how the
	 * last submission went.
	 */
	private function render_indexnow(): void {
		$status = IndexNow::status();
		$last   = $status['last'];
		?>
		<h2><?php esc_html_e( 'Report changed pages (IndexNow)', 'ranksphere' ); ?></h2>
		<p><?php esc_html_e( 'When you publish, update or delete a page, the site tells Bing and other search engines that support IndexNow, so they look at it within hours instead of weeks. Bing also feeds Microsoft Copilot and the web search of ChatGPT. Google does not take part.', 'ranksphere' ); ?></p>
		<p><?php esc_html_e( 'Only the addresses of changed public pages are sent to api.indexnow.org – no content and nothing about visitors.', 'ranksphere' ); ?></p>
		<?php if ( null !== $status['handled_by'] ) : ?>
			<div class="notice notice-info inline"><p>
				<?php
				/* translators: %s: name of another plugin, e.g. "Rank Math". */
				echo esc_html( sprintf( __( '%s already reports changed pages via IndexNow. RankSphere does not send them a second time.', 'ranksphere' ), $status['handled_by'] ) );
				?>
			</p></div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::INDEXNOW_ACTION ); ?>">
			<?php wp_nonce_field( self::INDEXNOW_ACTION ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'IndexNow', 'ranksphere' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="indexnow" value="1" <?php checked( $status['enabled'] ); ?>>
							<?php esc_html_e( 'Report changed pages to search engines', 'ranksphere' ); ?>
						</label>
						<?php if ( $status['enabled'] && null === $status['handled_by'] ) : ?>
							<p class="description">
								<?php
								if ( null === $last ) {
									esc_html_e( 'Nothing sent yet – the next change to a public page is reported within a few minutes.', 'ranksphere' );
								} elseif ( $last['ok'] ) {
									/* translators: 1: number of addresses, 2: date and time. */
									echo esc_html( sprintf( _n( 'Last report: %1$d address on %2$s.', 'Last report: %1$d addresses on %2$s.', $last['urls'], 'ranksphere' ), $last['urls'], $this->date_time( $last['at'] ) ) );
								} else {
									/* translators: 1: date and time, 2: HTTP status code (0 = no answer). */
									echo esc_html( sprintf( __( 'The last report on %1$s failed (answer %2$d). The site tries again with the next change.', 'ranksphere' ), $this->date_time( $last['at'] ), $last['status'] ) );
								}
								?>
							</p>
							<p class="description">
								<?php esc_html_e( 'Key file (proves the site is yours):', 'ranksphere' ); ?>
								<a href="<?php echo esc_url( IndexNow::key_url() ); ?>"><?php echo esc_html( IndexNow::key_url() ); ?></a>
							</p>
						<?php endif; ?>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save', 'ranksphere' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * A point in time (ISO 8601) in the site's date and time format.
	 *
	 * @param string $iso The time.
	 */
	private function date_time( string $iso ): string {
		$date = get_option( 'date_format' );
		$time = get_option( 'time_format' );
		$at   = strtotime( $iso );

		return (string) wp_date(
			( is_string( $date ) && '' !== $date ? $date : 'Y-m-d' ) . ' ' . ( is_string( $time ) && '' !== $time ? $time : 'H:i' ),
			false !== $at ? $at : null
		);
	}

	/**
	 * The release channel (builds from RankSphere only).
	 */
	private function render_updates(): void {
		$labels  = array(
			Channel::STABLE => __( 'Stable releases only', 'ranksphere' ),
			Channel::RC     => __( 'Release candidates and stable releases', 'ranksphere' ),
			Channel::BETA   => __( 'Beta versions and newer', 'ranksphere' ),
			Channel::ALPHA  => __( 'Alpha versions and newer (earliest tests, may break things)', 'ranksphere' ),
		);
		$current = Updater::channel();
		?>
		<h2><?php esc_html_e( 'Updates', 'ranksphere' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::CHANNEL_ACTION ); ?>">
			<?php wp_nonce_field( self::CHANNEL_ACTION ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="ranksphere-channel"><?php esc_html_e( 'Update channel', 'ranksphere' ); ?></label></th>
					<td>
						<select id="ranksphere-channel" name="channel">
							<?php foreach ( $labels as $channel => $label ) : ?>
								<option value="<?php echo esc_attr( $channel ); ?>" <?php selected( $current, $channel ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">
							<?php
							/* translators: %s: installed plugin version. */
							echo esc_html( sprintf( __( 'Installed: %s. New versions appear under Plugins like any other update.', 'ranksphere' ), \RankSphere\VERSION ) );
							?>
						</p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save', 'ranksphere' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * Why the last connection ended, in words.
	 *
	 * @param string $reason One of the ConnectionStore::REASON_* constants.
	 */
	private function disconnect_message( string $reason ): string {
		return match ( $reason ) {
			ConnectionStore::REASON_REVOKED      => __( 'The connection ended because the application password for RankSphere was revoked.', 'ranksphere' ),
			ConnectionStore::REASON_USER_DELETED => __( 'The connection ended because the user who approved it was deleted.', 'ranksphere' ),
			ConnectionStore::REASON_RANKSPHERE   => __( 'RankSphere disconnected this site.', 'ranksphere' ),
			default                              => __( 'This site was disconnected from RankSphere.', 'ranksphere' ),
		};
	}
}
