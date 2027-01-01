<?php
/**
 * Drafts from RankSphere.
 *
 * @package RankSphere
 */

declare(strict_types=1);

namespace RankSphere\Tests\Integration;

use RankSphere\Content\Drafts;
use RankSphere\Content\PlaceholderLock;
use RankSphere\Seo\SeoPlugins;
use WP_REST_Request;

/**
 * Always a draft, updated in place while it is one, never touched once published; open
 * placeholders keep it from being published at all.
 */
final class DraftsTest extends RankSphereTestCase {

	private const CONTENT = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Unsere Leistungen</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>Wir beraten Sie vor Ort.</p>\n<!-- /wp:paragraph -->";

	public function set_up(): void {
		parent::set_up();
		$this->connect();
	}

	public function test_a_text_arrives_as_draft_with_its_seo_fields(): void {
		$response = $this->send( array( 'status' => 'publish' ) );

		self::assertSame( 201, $response->get_status() );
		$post_id = self::value( $response, 'post_id' );
		self::assertIsInt( $post_id );

		$post = get_post( $post_id );
		self::assertInstanceOf( \WP_Post::class, $post );
		self::assertSame( 'draft', $post->post_status, 'never published, whatever is sent' );
		self::assertSame( 'page', $post->post_type );
		self::assertSame( 'Leistungen', $post->post_title );
		self::assertStringContainsString( '<!-- wp:heading -->', $post->post_content );
		self::assertSame( $this->admin, (int) $post->post_author );
		self::assertSame( 'Leistungen | Muster', SeoPlugins::adapter()->read( $post_id )['title'] );
		self::assertStringContainsString( 'post=' . $post_id, self::text( $response, 'edit_url' ) );
	}

	public function test_the_same_text_updates_its_draft(): void {
		$first  = self::value( $this->send(), 'post_id' );
		$second = $this->send( array( 'title' => 'Leistungen 2' ) );

		self::assertSame( 200, $second->get_status() );
		self::assertSame( $first, self::value( $second, 'post_id' ) );
		self::assertFalse( self::value( $second, 'created' ) );
		self::assertIsInt( $first );
		self::assertSame( 'Leistungen 2', get_the_title( $first ) );
	}

	public function test_a_published_text_is_left_alone(): void {
		$post_id = self::value( $this->send( array( 'content' => '<p>Fertig.</p>' ) ), 'post_id' );
		self::assertIsInt( $post_id );
		wp_publish_post( $post_id );

		$response = $this->send( array( 'title' => 'Überschrieben?' ) );

		self::assertSame( 409, $response->get_status() );
		self::assertSame( 'Leistungen', get_the_title( $post_id ) );
	}

	public function test_scripts_are_filtered_out(): void {
		$post_id = self::value( $this->send( array( 'content' => '<p>Hallo</p><script>alert(1)</script>' ) ), 'post_id' );
		self::assertIsInt( $post_id );

		self::assertStringNotContainsString( '<script', (string) get_post_field( 'post_content', $post_id ) );
	}

	public function test_open_placeholders_keep_it_a_draft(): void {
		$post_id = self::value( $this->send( array( 'content' => '<p>Geöffnet [[Angabe fehlt: Öffnungszeiten]].</p>' ) ), 'post_id' );
		self::assertIsInt( $post_id );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		self::assertSame( 'draft', get_post_status( $post_id ) );

		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => '<p>Geöffnet Mo–Fr 8–17 Uhr.</p>',
				'post_status'  => 'publish',
			)
		);
		self::assertSame( 'publish', get_post_status( $post_id ), 'filled in: publishing works' );
	}

	public function test_placeholders_in_other_posts_are_none_of_our_business(): void {
		$post_id = self::factory()->post->create( array( 'post_content' => '[[wiki-link]]' ) );
		self::assertIsInt( $post_id );

		self::assertSame( 'publish', get_post_status( $post_id ) );
		self::assertTrue( PlaceholderLock::has_placeholders( '[[Angabe fehlt: Preis]]' ) );
	}

	public function test_only_post_types_the_user_may_create(): void {
		self::assertSame( 400, $this->send( array( 'post_type' => 'attachment' ) )->get_status() );
		self::assertSame( 400, $this->send( array( 'post_type' => 'gibt-es-nicht' ) )->get_status() );
		self::assertNull( ( new Drafts() )->find( 'text-42' ) );
	}

	public function test_a_text_arrives_filed_with_its_slug_and_excerpt(): void {
		$guide = $this->term( 'Ratgeber' );
		$tag   = $this->term( 'Wartung', 'post_tag' );

		$post_id = $this->send_post(
			array(
				'terms' => array(
					'category' => array( $guide ),
					'post_tag' => array( $tag ),
				),
			)
		);

		$post = get_post( $post_id );
		self::assertNotNull( $post );
		self::assertSame( 'draft', $post->post_status );
		self::assertSame( 'leistungen-neu', $post->post_name, 'a draft keeps the slug it came with' );
		self::assertSame( 'Kurz gesagt.', $post->post_excerpt );
		self::assertSame( array( $guide ), $this->terms_of( $post_id ), 'instead of the default category' );
		self::assertSame( array( $tag ), $this->terms_of( $post_id, 'post_tag' ) );
	}

	public function test_a_taken_slug_becomes_unique_when_the_post_is_published(): void {
		self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_name'   => 'leistungen-neu',
			)
		);
		$post_id = $this->send_post();
		self::assertSame( 'leistungen-neu', get_post_field( 'post_name', $post_id ) );

		// What the editors do on "Publish".
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);

		self::assertSame( 'leistungen-neu-2', get_post_field( 'post_name', $post_id ) );
	}

	public function test_sending_again_keeps_what_was_changed_in_wordpress(): void {
		$guide   = $this->term( 'Ratgeber' );
		$news    = $this->term( 'Aktuelles' );
		$filed   = array( 'terms' => array( 'category' => array( $guide ) ) );
		$post_id = $this->send_post( $filed );
		$author  = self::factory()->user->create( array( 'role' => 'author' ) );
		self::assertIsInt( $author );
		wp_update_post(
			array(
				'ID'            => $post_id,
				'post_name'     => 'eigene-adresse',
				'post_excerpt'  => 'Selbst geschrieben.',
				'post_author'   => $author,
				'menu_order'    => 4,
				'post_category' => array( $news ),
			)
		);

		self::assertSame( $post_id, $this->send_post( array( 'title' => 'Leistungen 2' ) + $filed ) );

		$post = get_post( $post_id );
		self::assertNotNull( $post );
		self::assertSame( 'Leistungen 2', $post->post_title );
		self::assertSame( 'eigene-adresse', $post->post_name );
		self::assertSame( 'Selbst geschrieben.', $post->post_excerpt );
		self::assertSame( $author, (int) $post->post_author );
		self::assertSame( 4, $post->menu_order );
		self::assertSame( array( $news ), $this->terms_of( $post_id ) );
	}

	public function test_unknown_or_foreign_terms_are_left_out_and_none_is_created(): void {
		register_taxonomy( 'rs_hidden', 'post', array( 'public' => false ) );
		register_taxonomy( 'rs_locked', 'post', array( 'capabilities' => array( 'assign_terms' => 'do_not_allow' ) ) );
		register_taxonomy( 'rs_pages', 'page' );
		$hidden = $this->term( 'Versteckt', 'rs_hidden' );
		$locked = $this->term( 'Gesperrt', 'rs_locked' );
		$pages  = $this->term( 'Nur Seiten', 'rs_pages' );
		$tag    = $this->term( 'Wartung', 'post_tag' );
		$before = wp_count_terms( array( 'taxonomy' => 'category' ) );

		$post_id = $this->send_post(
			array(
				'terms' => array(
					'category'      => array( 999999, 'Neu', $tag ),
					'rs_hidden'     => array( $hidden ),
					'rs_locked'     => array( $locked ),
					'rs_pages'      => array( $pages ),
					'gibt_es_nicht' => array( 1 ),
				),
			)
		);

		$default = get_option( 'default_category' );
		self::assertIsNumeric( $default );
		self::assertSame( array( (int) $default ), $this->terms_of( $post_id ), 'WordPress\' default category' );
		self::assertSame( array(), $this->terms_of( $post_id, 'rs_hidden' ) );
		self::assertSame( array(), $this->terms_of( $post_id, 'rs_locked' ) );
		self::assertSame( array(), $this->terms_of( $post_id, 'rs_pages' ) );
		self::assertSame( $before, wp_count_terms( array( 'taxonomy' => 'category' ) ) );

		array_map( 'unregister_taxonomy', array( 'rs_hidden', 'rs_locked', 'rs_pages' ) );
	}

	public function test_a_text_for_an_existing_post_changes_neither_slug_nor_categories(): void {
		$guide = $this->term( 'Ratgeber' );
		$news  = $this->term( 'Aktuelles' );

		foreach ( array( 'draft', 'publish' ) as $status ) {
			$original = self::factory()->post->create(
				array(
					'post_status'   => $status,
					'post_name'     => 'wartung-' . $status,
					'post_category' => array( $news ),
				)
			);
			self::assertIsInt( $original );

			$post_id = $this->send_post(
				array(
					'ranksphere_id' => 'text-' . $original,
					'revises'       => $original,
					'terms'         => array( 'category' => array( $guide ) ),
				)
			);

			self::assertSame( 'wartung-' . $status, get_post_field( 'post_name', $original ) );
			self::assertSame( array( $news ), $this->terms_of( $original ) );
			self::assertNotContains( $guide, $this->terms_of( $post_id ) );
			self::assertNotSame( 'leistungen-neu', get_post_field( 'post_name', $post_id ) );
		}
	}

	public function test_an_empty_list_or_null_is_no_error(): void {
		self::assertSame( 201, $this->send( array( 'terms' => array() ) )->get_status() );
		self::assertSame( 200, $this->send( array( 'terms' => null ) )->get_status() );
		self::assertSame( 200, $this->send( array( 'terms' => new \stdClass() ) )->get_status() );
	}

	/**
	 * A new term's id.
	 *
	 * @param string $name     Its name.
	 * @param string $taxonomy Its taxonomy.
	 */
	private function term( string $name, string $taxonomy = 'category' ): int {
		$id = self::factory()->term->create(
			array(
				'name'     => $name,
				'taxonomy' => $taxonomy,
			)
		);
		self::assertIsInt( $id );

		return $id;
	}

	/**
	 * The term ids of a post.
	 *
	 * @param int    $post_id  The post.
	 * @param string $taxonomy The taxonomy.
	 *
	 * @return array<mixed>
	 */
	private function terms_of( int $post_id, string $taxonomy = 'category' ): array {
		$ids = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
		self::assertIsArray( $ids );

		return $ids;
	}

	/**
	 * Sends the text as a post and returns the draft's id.
	 *
	 * @param array<string, mixed> $overrides Changed fields.
	 */
	private function send_post( array $overrides = array() ): int {
		$post_id = self::value( $this->send( $overrides + array( 'post_type' => 'post' ) ), 'post_id' );
		self::assertIsInt( $post_id );

		return $post_id;
	}

	/**
	 * POST /drafts, signed.
	 *
	 * @param array<string, mixed> $overrides Changed fields.
	 */
	private function send( array $overrides = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/ranksphere/v1/drafts' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				$overrides + array(
					'ranksphere_id' => 'text-42',
					'post_type'     => 'page',
					'title'         => 'Leistungen',
					'slug'          => 'leistungen-neu',
					'content'       => self::CONTENT,
					'excerpt'       => 'Kurz gesagt.',
					'seo'           => array(
						'title'       => 'Leistungen | Muster',
						'description' => 'Was wir tun.',
					),
				)
			)
		);

		return $this->dispatch( $this->sign( $request ) );
	}
}
