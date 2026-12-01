<?php
/**
 * IndexNow: tell search engines about changed pages.
 *
 * @package RankSphere
 */

declare(strict_types=1);

namespace RankSphere\IndexNow;

use RankSphere\Support\Options;
use WP;
use WP_Post;

/**
 * IndexNow (https://www.indexnow.org) lets a site tell participating search engines – Bing,
 * Yandex, Seznam, Naver, Yep and others share every submission – which pages were added,
 * changed or removed, so they look at them sooner. Google does not take part. Bing's index also
 * feeds Microsoft Copilot and parts of ChatGPT's web search.
 *
 * Off until an administrator turns it on (nothing is sent without that consent). Then:
 * - a random key is created once and served at `/{key}.txt` – that file proves the site owns the key;
 * - publishing, updating, unpublishing, trashing or deleting a public post queues its address
 *   (the old one too when the address changed);
 * - a single WP-Cron event a minute later sends the queue in one request to api.indexnow.org.
 * When another plugin already sends IndexNow (`OtherPlugins`), this one stays quiet.
 */
final class IndexNow {

	/** Where submissions go: the shared endpoint passes them on to every participating engine. */
	public const ENDPOINT = 'https://api.indexnow.org/indexnow';

	/** The WP-Cron event that sends the queue. */
	public const CRON_HOOK = 'ranksphere_indexnow_submit';

	/** Seconds the queue waits for further changes before it is sent. */
	public const DELAY = 60;

	/** Addresses kept in the queue at most; IndexNow takes up to 10,000 per request. */
	public const MAX_QUEUE = 1000;

	/** Sends of the same queue after a busy or failing endpoint before it is dropped. */
	public const MAX_ATTEMPTS = 3;

	/**
	 * Hooks into WordPress.
	 */
	public function register(): void {
		add_action( 'parse_request', array( $this, 'serve_key' ), 0 );
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 10, 3 );
		add_action( 'post_updated', array( $this, 'on_update' ), 10, 3 );
		add_action( 'wp_trash_post', array( $this, 'on_remove' ) );
		add_action( 'before_delete_post', array( $this, 'on_remove' ) );
		add_action( self::CRON_HOOK, array( $this, 'submit' ) );
	}

	// ------------------------------------------------------------------ settings

	/**
	 * Settings: on or off, and the key once created.
	 *
	 * @return array{enabled: bool, key: string}
	 */
	public static function settings(): array {
		$stored = get_option( Options::INDEXNOW );
		$stored = is_array( $stored ) ? $stored : array();
		$key    = $stored['key'] ?? '';

		return array(
			'enabled' => true === ( $stored['enabled'] ?? false ),
			'key'     => is_string( $key ) && 1 === preg_match( '/^[a-f0-9]{32}$/', $key ) ? $key : '',
		);
	}

	/**
	 * Turns IndexNow on or off. The key is created on first use and kept, so turning it off and on
	 * again needs no new key file.
	 *
	 * @param bool $enabled On or off.
	 */
	public static function set_enabled( bool $enabled ): void {
		$settings = self::settings();

		if ( $enabled && '' === $settings['key'] ) {
			$settings['key'] = bin2hex( random_bytes( 16 ) );
		}

		$settings['enabled'] = $enabled;
		update_option( Options::INDEXNOW, $settings, true );

		if ( ! $enabled ) {
			delete_option( Options::INDEXNOW_QUEUE );
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	/**
	 * Whether this plugin sends: turned on, and no other plugin does it already.
	 */
	public static function active(): bool {
		return self::settings()['enabled'] && null === OtherPlugins::sending();
	}

	/**
	 * The address of the key file.
	 */
	public static function key_url(): string {
		return home_url( '/' . self::settings()['key'] . '.txt' );
	}

	/**
	 * What RankSphere and the settings page show.
	 *
	 * @return array{enabled: bool, handled_by: string|null, last: array{at: string, urls: int, ok: bool, status: int}|null}
	 */
	public static function status(): array {
		$last = get_option( Options::INDEXNOW_LAST );

		return array(
			'enabled'    => self::settings()['enabled'],
			'handled_by' => OtherPlugins::sending(),
			'last'       => is_array( $last ) && is_int( $last['at'] ?? null ) ? array(
				'at'     => gmdate( 'c', $last['at'] ),
				'urls'   => is_int( $last['urls'] ?? null ) ? $last['urls'] : 0,
				'ok'     => true === ( $last['ok'] ?? false ),
				'status' => is_int( $last['status'] ?? null ) ? $last['status'] : 0,
			) : null,
		);
	}

	// ------------------------------------------------------------------ key file

	/**
	 * Answers `/{key}.txt` with the key (plain text) – before WordPress looks for a post.
	 *
	 * @param WP $wp The request.
	 */
	public function serve_key( WP $wp ): void {
		$key = self::settings()['key'];

		if ( '' === $key || ! self::active() || ! self::asks_for( $key . '.txt', $wp ) ) {
			return;
		}

		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		echo esc_html( $key );
		exit;
	}

	/**
	 * Whether the request is for this file below the site's home. WordPress fills `$wp->request`
	 * only with pretty permalinks; otherwise (a server that sends every address to index.php)
	 * the path is read from the request itself.
	 *
	 * @param string $file The file name.
	 * @param WP     $wp   The request.
	 */
	public static function asks_for( string $file, WP $wp ): bool {
		if ( $file === $wp->request ) {
			return true;
		}

		$uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		$home = wp_parse_url( home_url( '/' ), PHP_URL_PATH );

		return is_string( $path ) && trailingslashit( is_string( $home ) ? $home : '/' ) . $file === $path;
	}

	// ------------------------------------------------------------------ changes

	/**
	 * A post became public (first publish, scheduled post going live, draft published).
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       The post.
	 */
	public function on_transition( string $new_status, string $old_status, WP_Post $post ): void {
		if ( 'publish' === $new_status && 'publish' !== $old_status ) {
			$this->queue_post( $post );
		}
	}

	/**
	 * A post was saved: its address before (it may be gone or have moved) and after.
	 *
	 * @param int     $post_id     The post ID.
	 * @param WP_Post $post_after  The post now.
	 * @param WP_Post $post_before The post before.
	 */
	public function on_update( int $post_id, WP_Post $post_after, WP_Post $post_before ): void {
		$this->queue_post( $post_before );
		$this->queue_post( $post_after );
	}

	/**
	 * A post goes to the trash or is deleted – while it still has its public address.
	 *
	 * @param int $post_id The post ID.
	 */
	public function on_remove( int $post_id ): void {
		$post = get_post( $post_id );

		if ( $post instanceof WP_Post ) {
			$this->queue_post( $post );
		}
	}

	/**
	 * Queues the public address of a post – only published posts of public types, no revisions,
	 * no password-protected ones, nothing during an import.
	 *
	 * @param WP_Post $post The post as it is (or was).
	 */
	private function queue_post( WP_Post $post ): void {
		if (
			! self::active()
			|| 'publish' !== $post->post_status
			|| '' !== $post->post_password
			|| false !== wp_is_post_revision( $post )
			|| false !== wp_is_post_autosave( $post )
			|| ! is_post_type_viewable( $post->post_type )
			|| ( defined( 'WP_IMPORTING' ) && WP_IMPORTING )
		) {
			return;
		}

		$url = get_permalink( $post );

		if ( is_string( $url ) ) {
			self::queue( array( $url ) );
		}
	}

	/**
	 * Adds addresses of this site to the queue and makes sure it is sent within a minute.
	 *
	 * @param string[] $urls Addresses.
	 */
	public static function queue( array $urls ): void {
		$host  = wp_parse_url( home_url(), PHP_URL_HOST );
		$queue = self::queued();

		foreach ( $urls as $url ) {
			// IndexNow rejects the whole request if one address is on another host.
			if ( is_string( $host ) && wp_parse_url( $url, PHP_URL_HOST ) === $host ) {
				$queue['urls'][] = esc_url_raw( $url );
			}
		}

		$queue['urls'] = array_slice( array_values( array_unique( $queue['urls'] ) ), -self::MAX_QUEUE );
		update_option( Options::INDEXNOW_QUEUE, $queue, false );

		if ( array() !== $queue['urls'] && false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + self::DELAY, self::CRON_HOOK );
		}
	}

	/**
	 * The queue.
	 *
	 * @return array{urls: list<string>, attempts: int}
	 */
	public static function queued(): array {
		$stored = get_option( Options::INDEXNOW_QUEUE );
		$urls   = is_array( $stored ) && is_array( $stored['urls'] ?? null ) ? array_values( array_filter( $stored['urls'], 'is_string' ) ) : array();

		return array(
			'urls'     => $urls,
			'attempts' => is_array( $stored ) && is_int( $stored['attempts'] ?? null ) ? $stored['attempts'] : 0,
		);
	}

	// ------------------------------------------------------------------ sending

	/**
	 * Sends the queue in one request (WP-Cron). A busy or failing endpoint gets the same queue
	 * again later; a rejected key or address is not retried.
	 */
	public function submit(): void {
		$queue = self::queued();
		delete_option( Options::INDEXNOW_QUEUE );

		if ( array() === $queue['urls'] || ! self::active() ) {
			return;
		}

		$response = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ),
				'body'    => (string) wp_json_encode(
					array(
						'host'        => wp_parse_url( home_url(), PHP_URL_HOST ),
						'key'         => self::settings()['key'],
						'keyLocation' => self::key_url(),
						'urlList'     => $queue['urls'],
					)
				),
			)
		);

		$status = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$ok     = $status >= 200 && $status < 300;

		update_option(
			Options::INDEXNOW_LAST,
			array(
				'at'     => time(),
				'urls'   => count( $queue['urls'] ),
				'ok'     => $ok,
				'status' => $status,
			),
			false
		);

		// 429 (too many), 5xx and network errors are temporary; 400/403/422 mean key or addresses are wrong.
		$temporary = 0 === $status || 429 === $status || $status >= 500;

		if ( ! $ok && $temporary && $queue['attempts'] + 1 < self::MAX_ATTEMPTS ) {
			$later = self::queued();
			update_option(
				Options::INDEXNOW_QUEUE,
				array(
					'urls'     => array_slice( array_values( array_unique( array_merge( $queue['urls'], $later['urls'] ) ) ), -self::MAX_QUEUE ),
					'attempts' => $queue['attempts'] + 1,
				),
				false
			);
			wp_schedule_single_event( time() + self::DELAY * 10, self::CRON_HOOK );
		}
	}
}
