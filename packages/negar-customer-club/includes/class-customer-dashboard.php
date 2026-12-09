<?php
/**
 * WooCommerce My Account VIP Customer Dashboard for Negar Customer Club.
 *
 * Implements the customer-facing VIP portal in WooCommerce My Account (/my-account/ and /my-account/customer-club/),
 * displaying real active membership status, deposit balances, permitted purchase ceilings,
 * available capacities, and customer VIP plan upgrade requests.
 *
 * @package NegarCustomerClub
 * @version 1.4.0
 */

defined( 'ABSPATH' ) || exit;

class Negar_Club_Customer_Dashboard {

	/**
	 * Endpoint slug.
	 */
	const ENDPOINT = 'customer-club';

	/**
	 * Plan tier order for upgrade eligibility comparisons.
	 *
	 * @var array<string, int>
	 */
	private static $plan_ranks = array(
		'negar_aghaz' => 1,
		'negar_plus'  => 2,
		'negar_vizhe' => 3,
	);

	/**
	 * Initialize endpoint and dashboard hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'add_endpoints' ) );
		add_filter( 'query_vars', array( __CLASS__, 'add_query_vars' ), 0 );
		add_filter( 'woocommerce_get_query_vars', array( __CLASS__, 'add_wc_query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( __CLASS__, 'add_menu_item' ), 40 );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( __CLASS__, 'render_dashboard_endpoint' ) );
		add_action( 'woocommerce_account_dashboard', array( __CLASS__, 'render_account_dashboard_summary' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle_customer_actions' ) );
	}

	/**
	 * Register custom rewrite endpoint.
	 *
	 * Scoped strictly to EP_PAGES to avoid colliding with the public /customer-club/ root page.
	 */
	public static function add_endpoints() {
		add_rewrite_endpoint( self::ENDPOINT, EP_PAGES );
	}

	/**
	 * Add endpoint to WooCommerce query variables.
	 *
	 * @param array $vars WooCommerce query vars.
	 * @return array
	 */
	public static function add_wc_query_vars( $vars ) {
		$vars[ self::ENDPOINT ] = self::ENDPOINT;
		return $vars;
	}

	/**
	 * Add endpoint to query variables.
	 *
	 * @param array $vars Query vars.
	 * @return array
	 */
	public static function add_query_vars( $vars ) {
		$vars[] = self::ENDPOINT;
		return $vars;
	}

	/**
	 * Add «باشگاه مشتریان (VIP)» to WooCommerce My Account menu.
	 *
	 * @param array $items Existing account menu items.
	 * @return array Modified menu items.
	 */
	public static function add_menu_item( $items ) {
		$new_items = array();

		foreach ( $items as $key => $label ) {
			if ( 'customer-logout' === $key ) {
				$new_items[ self::ENDPOINT ] = __( 'باشگاه مشتریان (VIP)', 'negar-club' );
			}
			$new_items[ $key ] = $label;
		}

		if ( ! isset( $new_items[ self::ENDPOINT ] ) ) {
			$new_items[ self::ENDPOINT ] = __( 'باشگاه مشتریان (VIP)', 'negar-club' );
		}

		return $new_items;
	}

	/**
	 * Resolve human-readable Persian plan title.
	 *
	 * @param string $plan_id Plan identifier.
	 * @return string
	 */
	public static function get_plan_title( $plan_id ) {
		$titles = array(
			'negar_aghaz' => 'نگار آغاز',
			'negar_plus'  => 'نگار پلاس',
			'negar_vizhe' => 'نگار ویژه',
		);

		$plan_id = sanitize_key( (string) $plan_id );
		if ( isset( $titles[ $plan_id ] ) ) {
			return $titles[ $plan_id ];
		}

		if ( function_exists( 'negar_theme_club_setting' ) ) {
			$plans = (array) negar_theme_club_setting( 'plans', null, array() );
			if ( ! empty( $plans[ $plan_id ]['title'] ) ) {
				return (string) $plans[ $plan_id ]['title'];
			}
		}

		return $plan_id;
	}

	/**
	 * Resolve Persian label and colors for a membership status.
	 *
	 * @param string $status Membership status slug.
	 * @return array{label:string,bg:string,color:string}
	 */
	public static function get_status_meta( $status ) {
		$map = array(
			'active'                          => array( 'label' => 'فعال', 'bg' => '#10b981', 'color' => '#ffffff' ),
			'suspended'                       => array( 'label' => 'معلق', 'bg' => '#f59e0b', 'color' => '#ffffff' ),
			'expired'                         => array( 'label' => 'منقضی', 'bg' => '#64748b', 'color' => '#ffffff' ),
			'pending_operator_review'         => array( 'label' => 'در انتظار تایید کارشناس', 'bg' => '#2563eb', 'color' => '#ffffff' ),
			'refunded_pending_reconciliation' => array( 'label' => 'استرداد / تعلیق مالی', 'bg' => '#dc2626', 'color' => '#ffffff' ),
		);

		return $map[ $status ] ?? array( 'label' => (string) $status, 'bg' => '#64748b', 'color' => '#ffffff' );
	}

	/**
	 * Resolve Persian label and colors for an upgrade request status.
	 *
	 * @param string $status Upgrade request status slug.
	 * @return array{label:string,bg:string,color:string}
	 */
	public static function get_upgrade_status_meta( $status ) {
		$map = array(
			'pending'   => array( 'label' => 'در انتظار بررسی کارشناس', 'bg' => '#fef3c7', 'color' => '#92400e' ),
			'approved'  => array( 'label' => 'تایید و ارتقا یافته', 'bg' => '#dcfce7', 'color' => '#166534' ),
			'rejected'  => array( 'label' => 'رد شده', 'bg' => '#fee2e2', 'color' => '#991b1b' ),
			'cancelled' => array( 'label' => 'لغو شده توسط شما', 'bg' => '#f1f5f9', 'color' => '#475569' ),
		);

		return $map[ $status ] ?? array( 'label' => (string) $status, 'bg' => '#f1f5f9', 'color' => '#475569' );
	}

	/**
	 * Return eligible higher VIP plans for upgrading an existing membership.
	 *
	 * @param string $current_plan_id Current membership plan ID.
	 * @param int    $current_ceiling Current purchase ceiling.
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_upgrade_targets( $current_plan_id, $current_ceiling = 0 ) {
		$configs      = Negar_Club_VIP_Products::get_plan_configs();
		$theme_plans  = function_exists( 'negar_theme_club_setting' ) ? (array) negar_theme_club_setting( 'plans', null, array() ) : array();
		$current_rank = self::$plan_ranks[ $current_plan_id ] ?? 0;
		$targets      = array();

		foreach ( $configs as $plan_id => $conf ) {
			if ( isset( $theme_plans[ $plan_id ] ) && empty( $theme_plans[ $plan_id ]['is_enabled'] ) ) {
				continue;
			}
			if ( $plan_id === $current_plan_id ) {
				continue;
			}

			$target_rank    = self::$plan_ranks[ $plan_id ] ?? 0;
			$target_ceiling = isset( $conf['ceiling'] ) ? (int) $conf['ceiling'] : 0;

			if ( $target_rank > $current_rank || $target_ceiling > (int) $current_ceiling ) {
				$targets[ $plan_id ] = $conf;
			}
		}

		return $targets;
	}

	/**
	 * Handle customer POST actions (submit or cancel upgrade request) with PRG redirect.
	 */
	public static function handle_customer_actions() {
		if ( ! isset( $_POST['negar_club_upgrade_action'] ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			return;
		}

		if ( ! isset( $_POST['negar_club_upgrade_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['negar_club_upgrade_nonce'] ) ), 'negar_club_customer_upgrade' ) ) {
			return;
		}

		$customer_id  = get_current_user_id();
		$action       = sanitize_key( (string) wp_unslash( $_POST['negar_club_upgrade_action'] ) );
		$redirect_url = function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( self::ENDPOINT ) : home_url( '/my-account/customer-club/' );

		if ( 'submit_upgrade' === $action ) {
			$active_mem = Negar_Club_Database::get_active_membership_by_customer( $customer_id );
			if ( ! $active_mem ) {
				wp_safe_redirect( add_query_arg( 'upgrade_notice', 'error_inactive', $redirect_url ) . '#vip-upgrade-section' );
				exit;
			}

			$existing_pending = Negar_Club_Database::get_pending_upgrade_request_by_customer( $customer_id );
			if ( $existing_pending ) {
				wp_safe_redirect( add_query_arg( 'upgrade_notice', 'error_duplicate', $redirect_url ) . '#vip-upgrade-section' );
				exit;
			}

			$target_plan_id = sanitize_key( (string) wp_unslash( $_POST['target_plan_id'] ?? '' ) );
			$targets        = self::get_upgrade_targets( $active_mem->plan_id, (int) $active_mem->purchase_ceiling );
			if ( empty( $targets[ $target_plan_id ] ) ) {
				wp_safe_redirect( add_query_arg( 'upgrade_notice', 'error_invalid', $redirect_url ) . '#vip-upgrade-section' );
				exit;
			}

			$target_conf           = $targets[ $target_plan_id ];
			$target_ceiling        = (int) ( $target_conf['ceiling'] ?? 0 );
			$target_prepayment     = (int) ( $target_conf['prepayment'] ?? 0 );
			$prepayment_difference = max( 0, $target_prepayment - (int) $active_mem->prepayment_amount );
			$customer_note         = sanitize_textarea_field( (string) wp_unslash( $_POST['customer_note'] ?? '' ) );

			$request_id = Negar_Club_Database::create_upgrade_request(
				array(
					'membership_id'         => (int) $active_mem->id,
					'customer_id'           => $customer_id,
					'current_plan_id'       => $active_mem->plan_id,
					'target_plan_id'        => $target_plan_id,
					'current_ceiling'       => (int) $active_mem->purchase_ceiling,
					'target_ceiling'        => $target_ceiling,
					'prepayment_difference' => $prepayment_difference,
					'customer_note'         => $customer_note,
					'status'                => 'pending',
				)
			);

			if ( $request_id ) {
				Negar_Club_Database::log_audit(
					'club_membership',
					(int) $active_mem->id,
					'membership:upgrade_requested',
					array( 'plan_id' => $active_mem->plan_id, 'ceiling' => (int) $active_mem->purchase_ceiling ),
					array( 'request_id' => $request_id, 'target_plan_id' => $target_plan_id, 'target_ceiling' => $target_ceiling ),
					$customer_id,
					$customer_note ?: 'درخواست ارتقای اشتراک VIP توسط مشتری ثبت شد.'
				);
				wp_safe_redirect( add_query_arg( 'upgrade_notice', 'submitted', $redirect_url ) . '#vip-upgrade-section' );
				exit;
			}

			wp_safe_redirect( add_query_arg( 'upgrade_notice', 'error_invalid', $redirect_url ) . '#vip-upgrade-section' );
			exit;
		}

		if ( 'cancel_upgrade' === $action ) {
			$request_id = isset( $_POST['upgrade_request_id'] ) ? (int) $_POST['upgrade_request_id'] : 0;
			$req        = $request_id > 0 ? Negar_Club_Database::get_upgrade_request( $request_id ) : null;

			if ( $req && (int) $req->customer_id === $customer_id && 'pending' === $req->status ) {
				Negar_Club_Database::update_upgrade_request(
					$request_id,
					array( 'status' => 'cancelled' )
				);
				Negar_Club_Database::log_audit(
					'club_membership',
					(int) $req->membership_id,
					'membership:upgrade_cancelled',
					array( 'request_id' => $request_id, 'status' => 'pending' ),
					array( 'request_id' => $request_id, 'status' => 'cancelled' ),
					$customer_id,
					'لغو درخواست ارتقای اشتراک توسط مشتری'
				);
				wp_safe_redirect( add_query_arg( 'upgrade_notice', 'cancelled', $redirect_url ) . '#vip-upgrade-section' );
				exit;
			}
		}
	}

	/**
	 * Render VIP subscription status summary card on main WooCommerce My Account Dashboard (/my-account/).
	 *
	 * Enforces Anti-IDOR: reads strictly for get_current_user_id().
	 */
	public static function render_account_dashboard_summary() {
		if ( ! is_user_logged_in() ) {
			return;
		}

		$customer_id  = get_current_user_id();
		$active_mem   = Negar_Club_Database::get_active_membership_by_customer( $customer_id );
		$all_mems     = $active_mem ? array( $active_mem ) : Negar_Club_Database::get_memberships_by_customer( $customer_id );
		$display_mem  = $active_mem ?: ( ! empty( $all_mems ) ? $all_mems[0] : null );
		$club_tab_url = function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( self::ENDPOINT ) : home_url( '/my-account/customer-club/' );

		if ( $display_mem ) :
			$plan_title      = self::get_plan_title( $display_mem->plan_id );
			$status_meta     = self::get_status_meta( $display_mem->status );
			$pending_upgrade = Negar_Club_Database::get_pending_upgrade_request_by_customer( $customer_id );
			$upgrade_targets = ( 'active' === $display_mem->status ) ? self::get_upgrade_targets( $display_mem->plan_id, (int) $display_mem->purchase_ceiling ) : array();
			?>
			<div class="negar-vip-dashboard-summary" dir="rtl" style="background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%); color: #ffffff; border-radius: 16px; padding: 22px 24px; margin-bottom: 28px; box-shadow: 0 8px 24px rgba(15, 23, 42, 0.14); border: 1px solid rgba(255,255,255,0.08);">
				<div style="display: flex; align-items: flex-start; justify-content: space-between; flex-wrap: wrap; gap: 14px; margin-bottom: 18px;">
					<div>
						<div style="display: inline-flex; align-items: center; gap: 6px; background: #e90544; color: #ffffff; padding: 4px 12px; border-radius: 999px; font-size: 11px; font-weight: 800; margin-bottom: 8px;">
							<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M2 4l3 12h14l3-12-6 7-4-7-4 7-6-7z"/><path d="M5 20h14"/></svg>
							<span>اشتراک VIP باشگاه مشتریان</span>
						</div>
						<h3 style="margin: 0; color: #ffffff; font-size: 1.25rem; font-weight: 800;">
							طرح <?php echo esc_html( $plan_title ); ?>
						</h3>
						<p style="margin: 4px 0 0; color: #cbd5e1; font-size: 12px;">
							شماره سفارش فعال‌سازی: #<?php echo esc_html( $display_mem->order_id ); ?>
							| مدت بازپرداخت: <?php echo esc_html( number_format_i18n( (int) $display_mem->term_months ) ); ?> ماه
						</p>
					</div>

					<span style="background: <?php echo esc_attr( $status_meta['bg'] ); ?>; color: <?php echo esc_attr( $status_meta['color'] ); ?>; padding: 6px 14px; border-radius: 10px; font-size: 12px; font-weight: 800;">
						وضعیت: <?php echo esc_html( $status_meta['label'] ); ?>
					</span>
				</div>

				<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin-bottom: 18px;">
					<div style="background: rgba(255,255,255,0.07); border: 1px solid rgba(255,255,255,0.1); border-radius: 12px; padding: 12px 14px;">
						<div style="color: #94a3b8; font-size: 11px; margin-bottom: 4px;">سقف مجاز خرید</div>
						<div style="font-size: 1rem; font-weight: 800; color: #ffffff;"><?php echo esc_html( number_format_i18n( (int) $display_mem->purchase_ceiling ) ); ?> <span style="font-size: 11px; font-weight: normal; color: #cbd5e1;">تومان</span></div>
					</div>
					<div style="background: rgba(255,255,255,0.07); border: 1px solid rgba(255,255,255,0.1); border-radius: 12px; padding: 12px 14px;">
						<div style="color: #94a3b8; font-size: 11px; margin-bottom: 4px;">ظرفیت باقیمانده خرید</div>
						<div style="font-size: 1rem; font-weight: 800; color: #4ade80;"><?php echo esc_html( number_format_i18n( (int) $display_mem->available_purchase_capacity ) ); ?> <span style="font-size: 11px; font-weight: normal; color: #cbd5e1;">تومان</span></div>
					</div>
					<div style="background: rgba(255,255,255,0.07); border: 1px solid rgba(255,255,255,0.1); border-radius: 12px; padding: 12px 14px;">
						<div style="color: #94a3b8; font-size: 11px; margin-bottom: 4px;">پیش‌پرداخت / مانده بیعانه</div>
						<div style="font-size: 1rem; font-weight: 800; color: #38bdf8;"><?php echo esc_html( number_format_i18n( (int) $display_mem->unused_deposit ) ); ?> <span style="font-size: 11px; font-weight: normal; color: #cbd5e1;">تومان</span></div>
					</div>
					<div style="background: rgba(255,255,255,0.07); border: 1px solid rgba(255,255,255,0.1); border-radius: 12px; padding: 12px 14px;">
						<div style="color: #94a3b8; font-size: 11px; margin-bottom: 4px;">بدهی اقساط حضوری</div>
						<div style="font-size: 1rem; font-weight: 800; color: #fb7185;"><?php echo esc_html( number_format_i18n( (int) $display_mem->offline_debt_amount ) ); ?> <span style="font-size: 11px; font-weight: normal; color: #cbd5e1;">تومان</span></div>
					</div>
				</div>

				<div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;">
					<div style="font-size: 12px; color: #e2e8f0;">
						<?php if ( $pending_upgrade ) : ?>
							<span style="display: inline-block; background: rgba(245, 158, 11, 0.2); border: 1px solid rgba(251, 191, 36, 0.45); color: #fde68a; padding: 6px 12px; border-radius: 8px; font-weight: 700;">
								درخواست ارتقا به طرح «<?php echo esc_html( self::get_plan_title( $pending_upgrade->target_plan_id ) ); ?>» در انتظار بررسی کارشناس است.
							</span>
						<?php elseif ( 'active' === $display_mem->status && empty( $upgrade_targets ) ) : ?>
							<span style="color: #86efac; font-weight: 700;">شما در بالاترین سطح اشتراک VIP قرار دارید.</span>
						<?php endif; ?>
					</div>

					<div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
						<?php if ( 'active' === $display_mem->status && ! $pending_upgrade && ! empty( $upgrade_targets ) ) : ?>
							<a href="<?php echo esc_url( $club_tab_url . '#vip-upgrade-section' ); ?>" style="background: #e90544; color: #ffffff; padding: 9px 18px; border-radius: 10px; font-size: 12px; font-weight: 800; text-decoration: none; display: inline-flex; align-items: center; gap: 6px;">
								<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="m18 15-6-6-6 6"/></svg>
								<span>درخواست ارتقای اشتراک</span>
							</a>
						<?php endif; ?>
						<a href="<?php echo esc_url( $club_tab_url ); ?>" style="background: rgba(255,255,255,0.12); border: 1px solid rgba(255,255,255,0.22); color: #ffffff; padding: 9px 16px; border-radius: 10px; font-size: 12px; font-weight: 700; text-decoration: none; display: inline-flex; align-items: center; gap: 6px;">
							<span>مشاهده جزئیات اشتراک VIP</span>
						</a>
					</div>
				</div>
			</div>
			<?php
		else :
			$plans_page_url = function_exists( 'negar_theme_club_page_url' ) ? negar_theme_club_page_url() : home_url( '/customer-club/' );
			?>
			<div class="negar-vip-dashboard-invite" dir="rtl" style="background: #fff7f9; border: 1px solid #fecdd3; border-radius: 16px; padding: 18px 22px; margin-bottom: 28px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 14px;">
				<div>
					<h4 style="margin: 0 0 4px; color: #881337; font-size: 1rem; font-weight: 800;">اشتراک VIP و خرید اقساطی</h4>
					<p style="margin: 0; color: #64748b; font-size: 12px;">شما در حال حاضر اشتراک VIP فعال ندارید. برای بهره‌مندی از سقف اعتبار خرید اقساطی، پلن‌های عضویت را مشاهده فرمایید.</p>
				</div>
				<a href="<?php echo esc_url( $plans_page_url ); ?>" style="background: #e90544; color: #ffffff; padding: 9px 18px; border-radius: 10px; font-size: 12px; font-weight: 800; text-decoration: none; white-space: nowrap;">
					مشاهده پلن‌های اشتراک VIP
				</a>
			</div>
			<?php
		endif;
	}

	/**
	 * Render customer dashboard endpoint view (/my-account/customer-club/).
	 *
	 * Enforces Anti-IDOR: only accesses data belonging to get_current_user_id().
	 */
	public static function render_dashboard_endpoint() {
		if ( ! is_user_logged_in() ) {
			echo '<p>' . esc_html__( 'لطفاً برای مشاهده وضعیت عضویت ابتدا وارد شوید.', 'negar-club' ) . '</p>';
			return;
		}

		$customer_id = get_current_user_id();
		$memberships = Negar_Club_Database::get_memberships_by_customer( $customer_id );
		$active_mem  = Negar_Club_Database::get_active_membership_by_customer( $customer_id );
		$display_mem = $active_mem ?: ( ! empty( $memberships ) ? $memberships[0] : null );

		?>
		<div class="negar-vip-account-dashboard" dir="rtl" style="font-family: inherit;">

			<?php if ( $display_mem ) :
				$plan_title      = self::get_plan_title( $display_mem->plan_id );
				$status_meta     = self::get_status_meta( $display_mem->status );
				$pending_upgrade = Negar_Club_Database::get_pending_upgrade_request_by_customer( $customer_id );
				$upgrade_history = Negar_Club_Database::get_upgrade_requests_by_customer( $customer_id, 10 );
				$upgrade_targets = ( 'active' === $display_mem->status ) ? self::get_upgrade_targets( $display_mem->plan_id, (int) $display_mem->purchase_ceiling ) : array();
				$notice_code     = isset( $_GET['upgrade_notice'] ) ? sanitize_key( (string) wp_unslash( $_GET['upgrade_notice'] ) ) : '';
			?>
				<!-- Active VIP Member Card -->
				<div class="vip-header-card" style="background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%); color: #fff; padding: 25px; border-radius: 16px; margin-bottom: 25px; box-shadow: 0 4px 20px rgba(0,0,0,0.1); position: relative; overflow: hidden;">
					<div style="position: absolute; left: -20px; top: -20px; width: 120px; height: 120px; background: rgba(222, 31, 56, 0.15); border-radius: 50%; filter: blur(30px);"></div>
					<div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 15px;">
						<div>
							<div style="display: inline-block; background: #de1f38; color: #fff; padding: 4px 12px; border-radius: 20px; font-size: 12px; font-weight: bold; margin-bottom: 8px;">
								عضو VIP باشگاه نگار
							</div>
							<h2 style="margin: 0; color: #fff; font-size: 1.4em;">طرح <?php echo esc_html( $plan_title ); ?></h2>
							<p style="margin: 5px 0 0; color: #94a3b8; font-size: 13px;">
								شماره سفارش فعال‌سازی: #<?php echo esc_html( $display_mem->order_id ); ?> | تاریخ عضویت: <?php echo esc_html( substr( $display_mem->created_at, 0, 10 ) ); ?>
							</p>
						</div>
						<div style="text-align: left;">
							<span style="background: <?php echo esc_attr( $status_meta['bg'] ); ?>; color: <?php echo esc_attr( $status_meta['color'] ); ?>; padding: 6px 14px; border-radius: 8px; font-weight: bold; font-size: 13px;">
								<?php echo esc_html( $status_meta['label'] ); ?>
							</span>
						</div>
					</div>
				</div>

				<!-- Financial Metrics Grid -->
				<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 18px; margin-bottom: 25px;">

					<!-- Card 1: Prepayment Deposit -->
					<div style="background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
						<div style="color: #64748b; font-size: 13px; margin-bottom: 6px;">پیش‌پرداخت نقدی پرداختی</div>
						<div style="font-size: 1.3em; font-weight: bold; color: #0f172a;">
							<?php echo esc_html( number_format( (int) $display_mem->prepayment_amount ) ); ?> <span style="font-size: 13px; font-weight: normal; color: #64748b;">تومان</span>
						</div>
						<hr style="border: 0; border-top: 1px dashed #e2e8f0; margin: 12px 0;">
						<div style="display: flex; justify-content: space-between; font-size: 12px; color: #64748b;">
							<span>بیعانه مصرف‌شده:</span>
							<strong><?php echo esc_html( number_format( (int) $display_mem->applied_deposit ) ); ?> تومان</strong>
						</div>
						<div style="display: flex; justify-content: space-between; font-size: 12px; color: #0284c7; margin-top: 6px; font-weight: bold;">
							<span>مانده بیعانه آزاد:</span>
							<span><?php echo esc_html( number_format( (int) $display_mem->unused_deposit ) ); ?> تومان</span>
						</div>
					</div>

					<!-- Card 2: Purchase Capacity -->
					<div style="background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
						<div style="color: #64748b; font-size: 13px; margin-bottom: 6px;">سقف مجاز خرید کالا</div>
						<div style="font-size: 1.3em; font-weight: bold; color: #0f172a;">
							<?php echo esc_html( number_format( (int) $display_mem->purchase_ceiling ) ); ?> <span style="font-size: 13px; font-weight: normal; color: #64748b;">تومان</span>
						</div>
						<hr style="border: 0; border-top: 1px dashed #e2e8f0; margin: 12px 0;">
						<div style="display: flex; justify-content: space-between; font-size: 12px; color: #64748b;">
							<span>خرید ثبت‌شده:</span>
							<strong><?php echo esc_html( number_format( (int) $display_mem->used_purchase_amount ) ); ?> تومان</strong>
						</div>
						<div style="display: flex; justify-content: space-between; font-size: 12px; color: #16a34a; margin-top: 6px; font-weight: bold;">
							<span>ظرفیت باقیمانده خرید:</span>
							<span><?php echo esc_html( number_format( (int) $display_mem->available_purchase_capacity ) ); ?> تومان</span>
						</div>
					</div>

					<!-- Card 3: Offline Debt & Term -->
					<div style="background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
						<div style="color: #64748b; font-size: 13px; margin-bottom: 6px;">مانده بدهی اقساط حضوری</div>
						<div style="font-size: 1.3em; font-weight: bold; color: #de1f38;">
							<?php echo esc_html( number_format( (int) $display_mem->offline_debt_amount ) ); ?> <span style="font-size: 13px; font-weight: normal; color: #64748b;">تومان</span>
						</div>
						<hr style="border: 0; border-top: 1px dashed #e2e8f0; margin: 12px 0;">
						<div style="display: flex; justify-content: space-between; font-size: 12px; color: #64748b;">
							<span>مدت بازپرداخت:</span>
							<strong><?php echo esc_html( $display_mem->term_months ); ?> ماه</strong>
						</div>
						<div style="display: flex; justify-content: space-between; font-size: 12px; color: #64748b; margin-top: 6px;">
							<span>مهلت اعتبار:</span>
							<span><?php echo esc_html( $display_mem->valid_until ? substr( $display_mem->valid_until, 0, 10 ) : 'نامحدود' ); ?></span>
						</div>
					</div>

				</div>

				<!-- VIP Plan Upgrade Section -->
				<div id="vip-upgrade-section" style="scroll-margin-top: 110px; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 22px; margin-bottom: 25px; box-shadow: 0 1px 4px rgba(0,0,0,0.04);">
					<div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px;">
						<h3 style="margin: 0; font-size: 1.1rem; font-weight: 800; color: #0f172a; display: flex; align-items: center; gap: 8px;">
							<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#e90544" stroke-width="2" aria-hidden="true"><path d="M2 4l3 12h14l3-12-6 7-4-7-4 7-6-7z"/><path d="M5 20h14"/></svg>
							<span>ارتقای اشتراک VIP و افزایش سقف اعتبار</span>
						</h3>
						<span style="font-size: 12px; color: #64748b;">طرح فعلی شما: <strong><?php echo esc_html( $plan_title ); ?></strong> (سقف <?php echo esc_html( number_format( (int) $display_mem->purchase_ceiling ) ); ?> تومان)</span>
					</div>

					<?php if ( 'submitted' === $notice_code ) : ?>
						<div style="background: #dcfce7; border: 1px solid #86efac; color: #166534; padding: 12px 15px; border-radius: 10px; font-size: 13px; margin-bottom: 15px; font-weight: 600;">
							درخواست ارتقای اشتراک شما با موفقیت ثبت شد و برای بررسی و هماهنگی به کارشناسان فروشگاه ارسال گردید.
						</div>
					<?php elseif ( 'cancelled' === $notice_code ) : ?>
						<div style="background: #f1f5f9; border: 1px solid #cbd5e1; color: #334155; padding: 12px 15px; border-radius: 10px; font-size: 13px; margin-bottom: 15px;">
							درخواست ارتقای شما لغو گردید. در صورت تمایل می‌توانید درخواست جدیدی ثبت نمایید.
						</div>
					<?php elseif ( in_array( $notice_code, array( 'error_duplicate', 'error_invalid', 'error_inactive' ), true ) ) : ?>
						<div style="background: #fee2e2; border: 1px solid #fca5a5; color: #991b1b; padding: 12px 15px; border-radius: 10px; font-size: 13px; margin-bottom: 15px;">
							<?php
							if ( 'error_duplicate' === $notice_code ) {
								echo 'شما در حال حاضر یک درخواست ارتقای در انتظار بررسی دارید.';
							} elseif ( 'error_inactive' === $notice_code ) {
								echo 'ثبت درخواست ارتقا فقط برای اشتراک‌های VIP فعال امکان‌پذیر است.';
							} else {
								echo 'طرح انتخاب‌شده برای ارتقا معتبر نیست. لطفاً مجدداً تلاش کنید.';
							}
							?>
						</div>
					<?php endif; ?>

					<?php if ( 'active' !== $display_mem->status ) : ?>
						<p style="margin: 0; color: #64748b; font-size: 13px;">
							درخواست ارتقا فقط زمانی که وضعیت اشتراک VIP شما «فعال» باشد امکان‌پذیر است.
						</p>
					<?php elseif ( $pending_upgrade ) : ?>
						<div style="background: #fffbeb; border: 1px solid #fde68a; border-radius: 12px; padding: 16px;">
							<div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 10px;">
								<strong style="color: #92400e; font-size: 14px;">
									درخواست ارتقا به طرح «<?php echo esc_html( self::get_plan_title( $pending_upgrade->target_plan_id ) ); ?>»
								</strong>
								<span style="background: #fef3c7; color: #92400e; padding: 4px 10px; border-radius: 999px; font-size: 11px; font-weight: 700;">
									در انتظار بررسی کارشناس
								</span>
							</div>
							<p style="margin: 0 0 10px; color: #78350f; font-size: 13px; line-height: 1.7;">
								افزایش سقف خرید از <strong><?php echo esc_html( number_format( (int) $pending_upgrade->current_ceiling ) ); ?></strong> به
								<strong><?php echo esc_html( number_format( (int) $pending_upgrade->target_ceiling ) ); ?> تومان</strong>
								| مابه‌التفاوت برآوردی پیش‌پرداخت: <strong><?php echo esc_html( number_format( (int) $pending_upgrade->prepayment_difference ) ); ?> تومان</strong>
								<br>
								تاریخ ثبت: <?php echo esc_html( substr( $pending_upgrade->created_at, 0, 10 ) ); ?>
								<?php if ( ! empty( $pending_upgrade->customer_note ) ) : ?>
									<br>توضیحات شما: <?php echo esc_html( $pending_upgrade->customer_note ); ?>
								<?php endif; ?>
							</p>
							<form method="post" action="">
								<?php wp_nonce_field( 'negar_club_customer_upgrade', 'negar_club_upgrade_nonce' ); ?>
								<input type="hidden" name="negar_club_upgrade_action" value="cancel_upgrade">
								<input type="hidden" name="upgrade_request_id" value="<?php echo esc_attr( (int) $pending_upgrade->id ); ?>">
								<button type="submit" class="button" style="background: #ffffff; border: 1px solid #d97706; color: #92400e; padding: 7px 14px; border-radius: 8px; font-size: 12px; font-weight: 700; cursor: pointer;">
									لغو درخواست ارتقا
								</button>
							</form>
						</div>
					<?php elseif ( empty( $upgrade_targets ) ) : ?>
						<div style="background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; border-radius: 12px; padding: 14px 16px; font-size: 13px; font-weight: 600;">
							شما هم‌اکنون در بالاترین طرح VIP باشگاه مشتریان (<?php echo esc_html( $plan_title ); ?>) قرار دارید.
						</div>
					<?php else : ?>
						<p style="margin: 0 0 15px; color: #475569; font-size: 13px;">
							برای افزایش سقف خرید اقساطی خود، یکی از طرح‌های بالاتر زیر را انتخاب کرده و درخواست ارتقا را ثبت نمایید. پس از بررسی توسط کارشناسان فروشگاه و هماهنگی مابه‌التفاوت پیش‌پرداخت، اشتراک شما ارتقا می‌یابد.
						</p>
						<form method="post" action="">
							<?php wp_nonce_field( 'negar_club_customer_upgrade', 'negar_club_upgrade_nonce' ); ?>
							<input type="hidden" name="negar_club_upgrade_action" value="submit_upgrade">

							<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 14px; margin-bottom: 16px;">
								<?php
								$first_target = true;
								foreach ( $upgrade_targets as $t_id => $t_conf ) :
									$t_title = self::get_plan_title( $t_id );
									$t_ceil  = (int) ( $t_conf['ceiling'] ?? 0 );
									$t_pre   = (int) ( $t_conf['prepayment'] ?? 0 );
									$t_dur   = (int) ( $t_conf['duration_months'] ?? 6 );
									$diff    = max( 0, $t_pre - (int) $display_mem->prepayment_amount );
								?>
									<label style="display: block; border: 2px solid #e2e8f0; border-radius: 12px; padding: 14px 16px; cursor: pointer; background: #f8fafc;">
										<div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px;">
											<span style="display: inline-flex; align-items: center; gap: 8px; font-weight: 800; color: #0f172a; font-size: 14px;">
												<input type="radio" name="target_plan_id" value="<?php echo esc_attr( $t_id ); ?>" <?php checked( $first_target ); ?> required>
												<span>طرح <?php echo esc_html( $t_title ); ?></span>
											</span>
											<span style="background: #ffe4e6; color: #be123c; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 700;">
												<?php echo esc_html( $t_dur ); ?> ماهه
											</span>
										</div>
										<div style="font-size: 12px; color: #334155; line-height: 1.7;">
											<div>سقف جدید خرید: <strong style="color: #16a34a;"><?php echo esc_html( number_format( $t_ceil ) ); ?> تومان</strong></div>
											<div>مابه‌التفاوت پیش‌پرداخت: <strong><?php echo esc_html( number_format( $diff ) ); ?> تومان</strong></div>
										</div>
									</label>
								<?php
									$first_target = false;
								endforeach;
								?>
							</div>

							<div style="margin-bottom: 14px;">
								<label for="negar-upgrade-note" style="display: block; font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 6px;">
									توضیحات یا شماره تماس هماهنگی (اختیاری):
								</label>
								<textarea id="negar-upgrade-note" name="customer_note" rows="2" placeholder="در صورت نیاز یادداشتی برای کارشناس بنویسید..." style="width: 100%; border: 1px solid #cbd5e1; border-radius: 10px; padding: 10px 12px; font-size: 13px; box-sizing: border-box;"></textarea>
							</div>

							<button type="submit" class="button button-primary" style="background: #e90544; border-color: #e90544; color: #ffffff; padding: 10px 22px; border-radius: 10px; font-size: 13px; font-weight: 800; cursor: pointer;">
								ثبت درخواست ارتقای اشتراک
							</button>
						</form>
					<?php endif; ?>

					<?php if ( ! empty( $upgrade_history ) ) : ?>
						<div style="margin-top: 20px; border-top: 1px dashed #e2e8f0; padding-top: 16px;">
							<h4 style="margin: 0 0 10px; font-size: 13px; font-weight: 800; color: #334155;">سوابق درخواست‌های ارتقای شما</h4>
							<div style="overflow-x: auto;">
								<table class="shop_table shop_table_responsive" style="width: 100%; font-size: 12px; border-collapse: collapse;">
									<thead>
										<tr style="border-bottom: 1px solid #e2e8f0; color: #64748b; text-align: right;">
											<th style="padding: 8px 6px;">طرح درخواستی</th>
											<th style="padding: 8px 6px;">سقف هدف</th>
											<th style="padding: 8px 6px;">وضعیت</th>
											<th style="padding: 8px 6px;">پاسخ کارشناس</th>
											<th style="padding: 8px 6px;">تاریخ</th>
										</tr>
									</thead>
									<tbody>
										<?php foreach ( $upgrade_history as $hist ) :
											$u_meta = self::get_upgrade_status_meta( $hist->status );
										?>
											<tr style="border-bottom: 1px solid #f1f5f9;">
												<td style="padding: 8px 6px; font-weight: 700;"><?php echo esc_html( self::get_plan_title( $hist->target_plan_id ) ); ?></td>
												<td style="padding: 8px 6px;"><?php echo esc_html( number_format( (int) $hist->target_ceiling ) ); ?> تومان</td>
												<td style="padding: 8px 6px;">
													<span style="background: <?php echo esc_attr( $u_meta['bg'] ); ?>; color: <?php echo esc_attr( $u_meta['color'] ); ?>; padding: 2px 8px; border-radius: 6px; font-weight: 700;">
														<?php echo esc_html( $u_meta['label'] ); ?>
													</span>
												</td>
												<td style="padding: 8px 6px; color: #475569;"><?php echo esc_html( $hist->operator_note ?: '—' ); ?></td>
												<td style="padding: 8px 6px; color: #64748b;"><?php echo esc_html( substr( $hist->created_at, 0, 10 ) ); ?></td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
							</div>
						</div>
					<?php endif; ?>
				</div>

				<!-- Customer In-Store Purchasing Notice -->
				<div style="background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 12px; padding: 20px; margin-bottom: 25px;">
					<h3 style="margin-top: 0; font-size: 1.05em; color: #1e293b; display: flex; align-items: center; gap: 8px;">
						<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#de1f38" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
						راهنمای استفاده از اشتراک و خرید اقساطی لوازم خانگی
					</h3>
					<ul style="margin: 0; padding-right: 20px; color: #475569; font-size: 13px; line-height: 1.8;">
						<li><strong>سقف خرید:</strong> سقف خرید مجاز به منزله کیف پول نقدی یا اعتبار هدیه نبوده و حداکثر ارزش کالاهایی است که می‌توانید با مراجعه حضوری به فروشگاه نگار انتخاب و خریداری فرمایید.</li>
						<li><strong>پیش‌پرداخت واریزی:</strong> مبلغ پیش‌پرداختی که آنلاین پرداخت نموده‌اید به عنوان سپرده و بیعانه خرید کالا نزد فروشگاه محفوظ بوده و هنگام خرید حضوری از فاکتور کالای انتخابی شما کسر می‌گردد.</li>
						<li><strong>تسویه اقساط:</strong> کلیه تسویه‌حساب‌ها و پرداخت اقساط باقیمانده به صورت حضوری در محل فروشگاه و با هماهنگی کارشناسان انجام می‌پذیرد.</li>
					</ul>
				</div>

				<?php if ( count( $memberships ) > 1 ) : ?>
					<!-- Past Memberships History -->
					<h3>تاریخچه عضویت‌های پیشین</h3>
					<table class="woocommerce-orders-table woocommerce-MyAccount-orders shop_table shop_table_responsive my_account_orders account-orders-table">
						<thead>
							<tr>
								<th>شناسه</th>
								<th>طرح</th>
								<th>پیش‌پرداخت</th>
								<th>سقف خرید</th>
								<th>وضعیت</th>
								<th>تاریخ</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $memberships as $m ) :
								$m_status = self::get_status_meta( $m->status );
							?>
								<tr>
									<td>#<?php echo esc_html( $m->id ); ?></td>
									<td><?php echo esc_html( self::get_plan_title( $m->plan_id ) ); ?></td>
									<td><?php echo esc_html( number_format( (int) $m->prepayment_amount ) ); ?> تومان</td>
									<td><?php echo esc_html( number_format( (int) $m->purchase_ceiling ) ); ?> تومان</td>
									<td><?php echo esc_html( $m_status['label'] ); ?></td>
									<td><?php echo esc_html( substr( $m->created_at, 0, 10 ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>

			<?php else : ?>

				<!-- Empty State / Invitation Card -->
				<div style="background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 35px 25px; text-align: center; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
					<div style="width: 60px; height: 60px; background: rgba(222, 31, 56, 0.1); border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 15px;">
						<svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="#de1f38" stroke-width="2"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
					</div>
					<h2 style="font-size: 1.3em; color: #0f172a; margin-bottom: 8px;">شما هنوز عضو باشگاه مشتریان VIP نیستید</h2>
					<p style="color: #64748b; max-width: 500px; margin: 0 auto 20px; font-size: 14px; line-height: 1.7;">
						با پرداخت آنلاین پیش‌پرداخت طرح‌های VIP باشگاه نگار، از سقف مجاز خرید اقساطی لوازم خانگی بهره‌مند شده و مبلغ پیش‌پرداخت خود را هنگام خرید حضوری در فروشگاه کسر فرمایید.
					</p>
					<a href="<?php echo esc_url( function_exists( 'negar_theme_club_page_url' ) ? negar_theme_club_page_url() : home_url( '/customer-club/' ) ); ?>" class="button button-primary" style="background: #de1f38; border-color: #de1f38; color: #fff; padding: 10px 24px; border-radius: 8px; font-weight: bold; text-decoration: none; display: inline-block;">
						مشاهده و خرید طرح‌های VIP
					</a>
				</div>

			<?php endif; ?>

		</div>
		<?php
	}
}
