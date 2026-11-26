<?php
/**
 * Plugin Name:       Assurio Social Publisher
 * Plugin URI:        https://assurio.be/social-publisher/
 * Description:       Share the posts you choose to your Facebook Page and Instagram, with your own text, image and timing per post. Polylang and WPML aware.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Assurio BV
 * Author URI:        https://assurio.be
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       assurio-social-publisher
 * Domain Path:       /languages
 *
 * @package Assurio\SocialPublisher
 *
 * Copyright (C) 2026 Assurio BV
 *
 * This program is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License as published by the Free Software Foundation; either version 2 of the
 * License, or (at your option) any later version. This program is distributed in the hope that it
 * will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for more details.
 */

defined( 'ABSPATH' ) || exit;

define( 'ASSURIO_SP_VERSION', '1.0.0' );
define( 'ASSURIO_SP_FILE', __FILE__ );
define( 'ASSURIO_SP_DIR', plugin_dir_path( __FILE__ ) );
define( 'ASSURIO_SP_URL', plugin_dir_url( __FILE__ ) );

/*
 * Small PSR-4 style autoloader: Assurio\SocialPublisher\Meta_Client -> includes/class-meta-client.php
 */
spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'Assurio\\SocialPublisher\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$name = strtolower( str_replace( '_', '-', substr( $class_name, strlen( $prefix ) ) ) );
		$file = ASSURIO_SP_DIR . 'includes/class-' . $name . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'Assurio\\SocialPublisher\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Assurio\\SocialPublisher\\Plugin', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		\Assurio\SocialPublisher\Plugin::instance()->boot();
	}
);
