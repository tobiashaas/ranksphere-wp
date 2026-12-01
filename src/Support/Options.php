<?php
/**
 * Option names in one place.
 *
 * @package RankSphere
 */

declare(strict_types=1);

namespace RankSphere\Support;

/**
 * Every option the plugin stores starts with `ranksphere_` – uninstall removes exactly these.
 */
final class Options {

	/** The plugin version whose upgrade routines have run. */
	public const VERSION = 'ranksphere_version';

	/** The connection to RankSphere (project, endpoint, signing secret); empty when not connected. */
	public const CONNECTION = 'ranksphere_connection';

	/** Why and when the last connection ended, for the admin page. */
	public const DISCONNECTED = 'ranksphere_disconnected';

	/** Release channel for updates from RankSphere: stable, rc, beta or alpha. */
	public const UPDATE_CHANNEL = 'ranksphere_update_channel';

	/** IndexNow: on or off and the site's key. */
	public const INDEXNOW = 'ranksphere_indexnow';

	/** IndexNow: addresses waiting to be sent. */
	public const INDEXNOW_QUEUE = 'ranksphere_indexnow_queue';

	/** IndexNow: when the last addresses were sent and how it went. */
	public const INDEXNOW_LAST = 'ranksphere_indexnow_last';

	/**
	 * All options, for uninstall.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array( self::VERSION, self::CONNECTION, self::DISCONNECTED, self::UPDATE_CHANNEL, self::INDEXNOW, self::INDEXNOW_QUEUE, self::INDEXNOW_LAST );
	}
}
