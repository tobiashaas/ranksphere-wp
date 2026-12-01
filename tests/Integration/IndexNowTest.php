<?php
/**
 * IndexNow.
 *
 * @package RankSphere
 */

declare(strict_types=1);

namespace RankSphere\Tests\Integration;

use RankSphere\IndexNow\IndexNow;
use RankSphere\Support\Options;
use WP_UnitTestCase;

/**
 * Off by default; once on, changes to public posts are queued and sent in one request, temporary
 * failures are retried, and another IndexNow plugin keeps this one quiet.
 */
final class IndexNowTest extends WP_UnitTestCase {

	/**
	 * Requests sent to IndexNow.
	 *
	 * @var list<array{url: string, body: array<mixed>}>
	 */
	private array $sent = array();

	/**
	 * The status code IndexNow answers with.
	 *
	 * @var int
	 */
	private int $answer = 202;

	public function set_up(): void {
		parent::set_up();

		foreach ( array( Options::INDEXNOW, Options::INDEXNOW_QUEUE, Options::INDEXNOW_LAST ) as $option ) {
			delete_option( $option );
		}
		wp_clear_scheduled_hook( IndexNow::CRON_HOOK );
		delete_option( 'rank_math_modules' );

		add_filter(
			'pre_http_request',
			/**
			 * Captures the request to IndexNow.
			 *
			 * @param mixed                $pre  Short-circuit value.
			 * @param array<string, mixed> $args Request arguments.
			 * @param string               $url  Address.
			 * @return mixed
			 */
			function ( $pre, array $args, string $url ) {
				if ( IndexNow::ENDPOINT !== $url ) {
					return $pre;
				}

				$body = json_decode( is_string( $args['body'] ?? null ) ? $args['body'] : '', true );
				self::assertIsArray( $body );
				$this->sent[] = array(
					'url'  => $url,
					'body' => $body,
				);

				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array(
						'code'    => $this->answer,
						'message' => '',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		// WordPress' rewrite rules live in a global the rollback does not reset.
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	public function test_nothing_is_queued_while_off(): void {
		self::factory()->post->create( array( 'post_status' => 'publish' ) );

		self::assertSame( array(), IndexNow::queued()['urls'] );
		self::assertFalse( wp_next_scheduled( IndexNow::CRON_HOOK ) );
		self::assertSame( '', IndexNow::settings()['key'] );
	}

	public function test_turning_on_creates_a_key_that_stays(): void {
		IndexNow::set_enabled( true );
		$key = IndexNow::settings()['key'];

		self::assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $key );

		IndexNow::set_enabled( false );
		IndexNow::set_enabled( true );

		self::assertSame( $key, IndexNow::settings()['key'] );
		self::assertSame( home_url( '/' . $key . '.txt' ), IndexNow::key_url() );
	}

	public function test_publishing_and_updating_queue_the_address_and_one_request_sends_it(): void {
		$this->set_permalink_structure( '/%postname%/' );
		IndexNow::set_enabled( true );

		$post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_name'   => 'alt',
			)
		);
		self::assertIsInt( $post_id );
		$old = get_permalink( $post_id );

		wp_update_post(
			array(
				'ID'        => $post_id,
				'post_name' => 'neu',
			)
		);
		$new = get_permalink( $post_id );

		self::assertIsString( $old );
		self::assertIsString( $new );
		self::assertSame( array( $old, $new ), IndexNow::queued()['urls'] );
		self::assertIsInt( wp_next_scheduled( IndexNow::CRON_HOOK ) );

		do_action( 'ranksphere_indexnow_submit' );

		self::assertCount( 1, $this->sent );
		$body = $this->sent[0]['body'];
		self::assertSame( wp_parse_url( home_url(), PHP_URL_HOST ), $body['host'] );
		self::assertSame( IndexNow::settings()['key'], $body['key'] );
		self::assertSame( IndexNow::key_url(), $body['keyLocation'] );
		self::assertSame( array( $old, $new ), $body['urlList'] );
		self::assertSame( array(), IndexNow::queued()['urls'] );

		$status = IndexNow::status();
		self::assertNotNull( $status['last'] );
		self::assertTrue( $status['last']['ok'] );
		self::assertSame( 2, $status['last']['urls'] );
		self::assertSame( 202, $status['last']['status'] );
	}

	public function test_drafts_private_and_password_protected_posts_are_not_reported(): void {
		IndexNow::set_enabled( true );

		self::factory()->post->create( array( 'post_status' => 'draft' ) );
		self::factory()->post->create( array( 'post_status' => 'private' ) );
		self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_password' => 'geheim',
			)
		);

		self::assertSame( array(), IndexNow::queued()['urls'] );
	}

	public function test_trashing_reports_the_address_it_had(): void {
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		self::assertIsInt( $post_id );
		$url = get_permalink( $post_id );
		IndexNow::set_enabled( true );

		wp_trash_post( $post_id );

		self::assertSame( array( $url ), IndexNow::queued()['urls'] );
	}

	public function test_addresses_on_other_hosts_are_dropped(): void {
		IndexNow::set_enabled( true );

		IndexNow::queue( array( 'https://example.net/fremd/', home_url( '/eigen/' ) ) );

		self::assertSame( array( home_url( '/eigen/' ) ), IndexNow::queued()['urls'] );
	}

	public function test_a_busy_endpoint_gets_the_queue_again_and_a_rejected_key_does_not(): void {
		IndexNow::set_enabled( true );
		IndexNow::queue( array( home_url( '/a/' ) ) );

		$this->answer = 429;
		do_action( 'ranksphere_indexnow_submit' );

		self::assertSame( array( home_url( '/a/' ) ), IndexNow::queued()['urls'] );
		self::assertSame( 1, IndexNow::queued()['attempts'] );
		self::assertIsInt( wp_next_scheduled( IndexNow::CRON_HOOK ) );
		self::assertFalse( IndexNow::status()['last']['ok'] ?? true );

		$this->answer = 403;
		do_action( 'ranksphere_indexnow_submit' );

		self::assertSame( array(), IndexNow::queued()['urls'] );
		self::assertSame( 403, IndexNow::status()['last']['status'] ?? null );
	}

	public function test_turning_off_drops_the_queue(): void {
		IndexNow::set_enabled( true );
		IndexNow::queue( array( home_url( '/a/' ) ) );

		IndexNow::set_enabled( false );

		self::assertSame( array(), IndexNow::queued()['urls'] );
		self::assertFalse( wp_next_scheduled( IndexNow::CRON_HOOK ) );
	}

	public function test_another_plugin_sending_indexnow_keeps_this_one_quiet(): void {
		if ( ! defined( 'RANK_MATH_VERSION' ) ) {
			define( 'RANK_MATH_VERSION', '1.0.0' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Rank Math's constant.
		}
		update_option( 'rank_math_modules', array( 'sitemap', 'instant-indexing' ) );
		IndexNow::set_enabled( true );

		self::factory()->post->create( array( 'post_status' => 'publish' ) );

		self::assertSame( 'Rank Math', IndexNow::status()['handled_by'] );
		self::assertFalse( IndexNow::active() );
		self::assertSame( array(), IndexNow::queued()['urls'] );

		update_option( 'rank_math_modules', array( 'sitemap' ) );

		self::assertNull( IndexNow::status()['handled_by'] );
	}

	public function test_the_key_file_is_recognised_with_and_without_pretty_permalinks(): void {
		$wp = new \WP();

		$wp->request = 'abc.txt';
		self::assertTrue( IndexNow::asks_for( 'abc.txt', $wp ) );

		$wp->request            = '';
		$_SERVER['REQUEST_URI'] = '/abc.txt';
		self::assertTrue( IndexNow::asks_for( 'abc.txt', $wp ) );

		$_SERVER['REQUEST_URI'] = '/sub/abc.txt';
		self::assertFalse( IndexNow::asks_for( 'abc.txt', $wp ) );

		$_SERVER['REQUEST_URI'] = '/abc.txt.php';
		self::assertFalse( IndexNow::asks_for( 'abc.txt', $wp ) );
	}

	public function test_the_status_carries_indexnow(): void {
		self::assertSame(
			array(
				'enabled'    => false,
				'handled_by' => null,
				'last'       => null,
			),
			IndexNow::status()
		);
	}
}
