<?php
/**
 * Term ids from RankSphere.
 *
 * @package RankSphere
 */

declare(strict_types=1);

namespace RankSphere\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RankSphere\Content\Taxonomies;

/**
 * Whatever arrives becomes taxonomy => list of ids, or is left out.
 */
final class TaxonomiesTest extends TestCase {

	public function test_ids_are_read_per_taxonomy(): void {
		self::assertSame(
			array(
				'category' => array( 3, 12 ),
				'post_tag' => array( 7 ),
			),
			Taxonomies::ids(
				array(
					'category' => array( 3, '12', 3 ),
					'post_tag' => array( 7 ),
				)
			)
		);
	}

	public function test_anything_else_is_left_out(): void {
		self::assertSame( array(), Taxonomies::ids( null ) );
		self::assertSame( array(), Taxonomies::ids( 'category' ) );
		self::assertSame( array(), Taxonomies::ids( array() ) );
		self::assertSame( array(), Taxonomies::ids( array( array( 3 ) ) ), 'no taxonomy name' );
		self::assertSame( array(), Taxonomies::ids( array( 'category' => 3 ) ), 'no list' );
		self::assertSame(
			array( 'category' => array( 5 ) ),
			Taxonomies::ids( array( 'category' => array( 'Ratgeber', 0, -3, 1.5, true, null, array( 4 ), '-2', 5 ) ) ),
			'names never become new categories'
		);
	}

	public function test_a_draft_gets_a_limited_number_of_terms(): void {
		self::assertCount( Taxonomies::MAX_ASSIGNED, Taxonomies::ids( array( 'post_tag' => range( 1, 500 ) ) )['post_tag'] );
	}
}
