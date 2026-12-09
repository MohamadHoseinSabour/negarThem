<?php
/**
 * Plugin Name: Negar Customer Club & Installment Purchase
 * Plugin URI: https://github.com/MohamadHoseinSabour/negarThem
 * Description: Foundation for customer club quotation previews, installment calculation, application underwriting, and credit evaluation.
 * Version: 1.3.0
 * Author: Negar Themed Team
 * Text Domain: negar-club
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * WC requires at least: 8.0
 * WC tested up to: 10.5.2
 *
 * @package NegarCustomerClub
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'NEGAR_CLUB_VERSION' ) ) {
	define( 'NEGAR_CLUB_VERSION', '1.3.0' );
}
if ( ! defined( 'NEGAR_CLUB_DB_VERSION' ) ) {
	define( 'NEGAR_CLUB_DB_VERSION', '1.3.0' );
}
if ( ! defined( 'NEGAR_CLUB_DIR' ) ) {
	define( 'NEGAR_CLUB_DIR', __DIR__ );
}

// Core components (guarded to prevent class redeclaration when theme loads shared files first)
$negar_club_class_files = array(
	'Negar_Club_Quote_Calculator'    => '/includes/class-quote-calculator.php',
	'Negar_Club_Validator'           => '/includes/class-validator.php',
	'Negar_Club_Database'            => '/includes/class-database.php',
	'Negar_Club_Roles'               => '/includes/class-roles.php',
	'Negar_Club_VIP_Products'        => '/includes/class-vip-products.php',
	'Negar_Club_Membership_Manager'  => '/includes/class-membership-manager.php',
	'Negar_Club_Customer_Dashboard'  => '/includes/class-customer-dashboard.php',
	'Negar_Club_Application_Manager' => '/includes/class-application-manager.php',
	'Negar_Club_Admin_Applications'  => '/includes/admin/class-admin-applications.php',
	'Negar_Club_Admin_Memberships'   => '/includes/admin/class-admin-memberships.php',
);
foreach ( $negar_club_class_files as $negar_club_class => $negar_club_rel_path ) {
	if ( ! class_exists( $negar_club_class ) ) {
		require_once NEGAR_CLUB_DIR . $negar_club_rel_path;
	}
}

// Plugin lifecycle activation hooks
register_activation_hook( __FILE__, array( 'Negar_Club_Database', 'create_tables' ) );
register_activation_hook( __FILE__, array( 'Negar_Club_Roles', 'register_capabilities' ) );

// Auto-run schema migration if db_version is outdated or missing
add_action(
	'plugins_loaded',
	function() {
		Negar_Club_Roles::register_capabilities();
		Negar_Club_VIP_Products::init();
		Negar_Club_Membership_Manager::init();
		Negar_Club_Customer_Dashboard::init();
		if ( get_option( 'negar_club_db_version' ) !== Negar_Club_Database::DB_VERSION ) {
			Negar_Club_Database::create_tables();
		}
	}
);

// Register REST API routes
add_action( 'rest_api_init', array( 'Negar_Club_Quote_Calculator', 'register_rest_routes' ) );
add_action( 'rest_api_init', array( 'Negar_Club_Application_Manager', 'register_rest_routes' ) );

// Admin management UI
if ( is_admin() ) {
	add_action( 'admin_menu', array( 'Negar_Club_Admin_Applications', 'register_admin_menu' ) );
	add_action( 'admin_init', array( 'Negar_Club_Admin_Applications', 'handle_admin_actions' ) );
	add_action( 'admin_menu', array( 'Negar_Club_Admin_Memberships', 'register_admin_menu' ) );
	add_action( 'admin_init', array( 'Negar_Club_Admin_Memberships', 'handle_admin_actions' ) );
}

// Declare HPOS compatibility (High-Performance Order Storage)
add_action(
	'before_woocommerce_init',
	function() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);
