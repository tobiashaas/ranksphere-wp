<?php
/**
 * Categories, tags and other taxonomies for texts from RankSphere.
 *
 * @package RankSphere
 */

declare(strict_types=1);

namespace RankSphere\Content;

use WP_Taxonomy;
use WP_Term;

/**
 * Which existing terms a text may be filed under. RankSphere only picks from what the status route
 * lists (reported()); what comes back with a draft is checked again for the current user, and
 * anything unknown is left out – a term is never created, and a wrong one never stops a draft.
 */
final class Taxonomies {

	/** Taxonomies in the status. */
	public const MAX = 10;

	/** Terms per taxonomy in the status, the most used first. */
	public const MAX_TERMS = 200;

	/** Terms per taxonomy accepted for one draft. */
	public const MAX_ASSIGNED = 20;

	/**
	 * Taxonomies with terms the current user may assign, for the status route. Category-like ones
	 * first, so a site with many taxonomies still reports them; one without terms is left out.
	 *
	 * @param array<int, string> $post_types Post types a text can become.
	 *
	 * @return list<array{name: string, label: string, hierarchical: bool, post_types: list<string>, terms: list<array{id: int, name: string, parent: int}>}>
	 */
	public static function reported( array $post_types ): array {
		$found = array();

		foreach ( $post_types as $post_type ) {
			foreach ( self::assignable( $post_type ) as $name => $taxonomy ) {
				$found[ $name ] ??= array(
					'taxonomy'   => $taxonomy,
					'post_types' => array(),
				);

				$found[ $name ]['post_types'][] = $post_type;
			}
		}

		// Stable: within each group WordPress' own order stays.
		uasort( $found, static fn ( array $a, array $b ): int => $b['taxonomy']->hierarchical <=> $a['taxonomy']->hierarchical );

		$list = array();

		foreach ( $found as $entry ) {
			$terms = self::terms( $entry['taxonomy']->name );

			if ( array() === $terms ) {
				continue;
			}

			$label  = $entry['taxonomy']->labels->singular_name ?? null;
			$list[] = array(
				'name'         => $entry['taxonomy']->name,
				'label'        => is_string( $label ) && '' !== $label ? $label : $entry['taxonomy']->name,
				'hierarchical' => $entry['taxonomy']->hierarchical,
				'post_types'   => $entry['post_types'],
				'terms'        => $terms,
			);

			if ( count( $list ) >= self::MAX ) {
				break;
			}
		}

		return $list;
	}

	/**
	 * The term ids of a draft payload, typed: `{ "category": [3] }`. Anything else is left out.
	 *
	 * @param mixed $input Decoded JSON.
	 *
	 * @return array<string, list<int>>
	 */
	public static function ids( mixed $input ): array {
		$terms = array();

		foreach ( is_array( $input ) ? $input : array() as $taxonomy => $values ) {
			if ( ! is_string( $taxonomy ) || ! is_array( $values ) ) {
				continue;
			}

			$ids = array();

			foreach ( $values as $value ) {
				$id = is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ? (int) $value : 0;

				if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
					$ids[] = $id;
				}
			}

			if ( array() !== $ids ) {
				$terms[ $taxonomy ] = array_slice( $ids, 0, self::MAX_ASSIGNED );
			}
		}

		return $terms;
	}

	/**
	 * The terms that exist, belong to the post type and may be assigned by the current user.
	 *
	 * @param string                   $post_type Post type of the draft.
	 * @param array<string, list<int>> $terms     Taxonomy => term ids.
	 *
	 * @return array<string, non-empty-list<int>>
	 */
	public static function valid( string $post_type, array $terms ): array {
		$valid = array();

		foreach ( array_intersect_key( $terms, self::assignable( $post_type ) ) as $taxonomy => $ids ) {
			$existing = array_values( array_filter( $ids, static fn ( int $id ): bool => get_term( $id, $taxonomy ) instanceof WP_Term ) );

			if ( array() !== $existing ) {
				$valid[ $taxonomy ] = $existing;
			}
		}

		return $valid;
	}

	/**
	 * Public taxonomies of a post type with an admin screen whose terms the current user may
	 * assign; post formats are a theme's layout choice, no filing.
	 *
	 * @param string $post_type The post type.
	 *
	 * @return array<string, WP_Taxonomy> By name.
	 */
	private static function assignable( string $post_type ): array {
		return array_filter(
			get_object_taxonomies( $post_type, 'objects' ),
			static fn ( WP_Taxonomy $taxonomy ): bool => 'post_format' !== $taxonomy->name
				&& $taxonomy->public
				&& $taxonomy->show_ui
				&& is_string( $taxonomy->cap->assign_terms ?? null )
				&& current_user_can( $taxonomy->cap->assign_terms )
		);
	}

	/**
	 * The terms of a taxonomy, the most used first.
	 *
	 * @param string $taxonomy The taxonomy.
	 *
	 * @return list<array{id: int, name: string, parent: int}>
	 */
	private static function terms( string $taxonomy ): array {
		$found = get_terms(
			array(
				'taxonomy'               => $taxonomy,
				'hide_empty'             => false,
				'hierarchical'           => false,
				'orderby'                => 'count',
				'order'                  => 'DESC',
				'number'                 => self::MAX_TERMS,
				'update_term_meta_cache' => false,
			)
		);
		$terms = array();

		foreach ( is_array( $found ) ? $found : array() as $term ) {
			if ( $term instanceof WP_Term ) {
				$terms[] = array(
					'id'     => $term->term_id,
					// WordPress stores names escaped ("SEO &amp; GEO").
					'name'   => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
					'parent' => $term->parent,
				);
			}
		}

		return $terms;
	}
}
