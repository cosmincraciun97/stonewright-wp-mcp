<?php
/**
 * Test fixture: an adapter release older than the oldest one Stonewright accepts.
 *
 * @package Stonewright\WpMcp
 */

namespace WP\MCP\Core;

final class McpAdapter {
	public const VERSION = '0.4.0';

	public static function instance(): self {
		static $instance = null;

		return $instance ??= new self();
	}
}
