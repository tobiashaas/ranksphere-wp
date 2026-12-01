<?php
/**
 * Plugins that already send IndexNow.
 *
 * @package RankSphere
 */

declare(strict_types=1);

namespace RankSphere\IndexNow;

/**
 * Finds a plugin on the site that already tells search engines about changed pages via IndexNow,
 * so the same change is not reported twice with two different keys. Read from each plugin's own
 * switch (source of the free versions, December 2026), not from whether it is merely installed:
 *
 * - Rank Math: module `instant-indexing` in the option `rank_math_modules`.
 * - SEOPress: feature toggle `toggle-instant-indexing` plus "automate submission".
 * - Yoast SEO: only Premium sends; its switch `enable_index_now` (on by default) in `wpseo`.
 * - All in One SEO: the add-on "IndexNow" (`aioseo-index-now`).
 * - IndexNow by Microsoft (`indexnow`).
 */
final class OtherPlugins {

	/**
	 * The name of the plugin that already sends IndexNow, or null.
	 */
	public static function sending(): ?string {
		if ( defined( 'RANK_MATH_VERSION' ) && in_array( 'instant-indexing', (array) get_option( 'rank_math_modules', array() ), true ) ) {
			return 'Rank Math';
		}

		if ( defined( 'SEOPRESS_VERSION' ) ) {
			$toggle  = get_option( 'seopress_toggle' );
			$options = get_option( 'seopress_instant_indexing_option_name' );

			if ( is_array( $toggle ) && '1' === ( $toggle['toggle-instant-indexing'] ?? null ) && is_array( $options ) && isset( $options['seopress_instant_indexing_automate_submission'] ) ) {
				return 'SEOPress';
			}
		}

		if ( defined( 'WPSEO_PREMIUM_VERSION' ) ) {
			$wpseo = get_option( 'wpseo' );

			if ( ! is_array( $wpseo ) || ! array_key_exists( 'enable_index_now', $wpseo ) || true === (bool) $wpseo['enable_index_now'] ) {
				return 'Yoast SEO Premium';
			}
		}

		if ( class_exists( 'AIOSEO\\Plugin\\Addon\\IndexNow\\IndexNow' ) ) {
			return 'All in One SEO (IndexNow)';
		}

		if ( defined( 'BWT_INDEXNOW_PLUGIN_VERSION' ) ) {
			return 'IndexNow';
		}

		return null;
	}
}
