<?php
/**
 * Plugin Name:       BD Payment Gateway – bKash, Nagad, Rocket for WooCommerce
 * Plugin URI:        https://bdplugins.smrabby.com
 * Description:       Accept bKash, Nagad and Rocket payments in WooCommerce with Bangla instructions, QR code, TrxID verification, partial (advance + COD) payments and gateway fees.
 * Version:           1.3.3
 * Author:            Md. Rabby Islam
 * Author URI:        https://smrabby.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       bd-payment-gateway
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'BDPG_VERSION', '1.3.3' );

function bdpg_trxid_used( $trxid, $exclude_order_id = 0 ) {
	$trxid = sanitize_text_field( $trxid );
	if ( '' === $trxid ) {
		return false;
	}
	$orders = wc_get_orders( array( 'limit' => 5, 'meta_key' => '_bdpg_trxid', 'meta_value' => $trxid ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
	foreach ( $orders as $o ) {
		if ( (int) $o->get_id() !== (int) $exclude_order_id ) {
			return true;
		}
	}
	return false;
}

function bdpg_custom_gateways() {
	$list = get_option( 'bdpg_custom_gateways', array() );
	return is_array( $list ) ? $list : array();
}

add_filter( 'woocommerce_payment_gateways', function ( $gateways ) {
	$gateways[] = 'BDPG_Gateway_Bkash';
	$gateways[] = 'BDPG_Gateway_Nagad';
	$gateways[] = 'BDPG_Gateway_Rocket';
	if ( class_exists( 'BDPG_Gateway_Custom' ) ) {
		foreach ( bdpg_custom_gateways() as $cfg ) {
			if ( ! empty( $cfg['id'] ) && ! empty( $cfg['name'] ) ) {
				$gateways[] = new BDPG_Gateway_Custom( $cfg );
			}
		}
	}
	return $gateways;
} );

add_action( 'plugins_loaded', function () {
	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		return;
	}

	abstract class BDPG_Gateway_Base extends WC_Payment_Gateway {
		protected $brand_color = '#122e5e';
		protected $brand_name  = '';

		public function __construct() {
			$this->has_fields         = true;
			$this->method_title       = $this->brand_name;
			/* translators: %s: payment brand name */
			$this->method_description = sprintf( __( '%s দিয়ে পেমেন্ট নিন (Send Money + TrxID যাচাই)।', 'bd-payment-gateway' ), $this->brand_name );
			$this->init_form_fields();
			$this->init_settings();
			$this->title       = $this->get_option( 'title' );
			$this->description = $this->get_option( 'description' );
			$this->enabled     = $this->get_option( 'enabled' );
			add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
			add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_instructions' ) );
		}

		public function init_form_fields() {
			$this->form_fields = array(
				'enabled'     => array(
					'title'   => __( 'চালু/বন্ধ', 'bd-payment-gateway' ),
					'type'    => 'checkbox',
					'label'   => __( 'এই গেটওয়ে চালু করুন', 'bd-payment-gateway' ),
					'default' => 'no',
				),
				'title'       => array(
					'title'   => __( 'শিরোনাম', 'bd-payment-gateway' ),
					'type'    => 'text',
					'default' => $this->brand_name,
				),
				'description' => array(
					'title'   => __( 'বিবরণ', 'bd-payment-gateway' ),
					'type'    => 'textarea',
					'default' => '',
				),
				'number'      => array(
					'title'   => __( 'পেমেন্ট নম্বর', 'bd-payment-gateway' ),
					'type'    => 'text',
					'default' => '',
				),
				'account_type'=> array(
					'title'   => __( 'অ্যাকাউন্ট ধরন', 'bd-payment-gateway' ),
					'type'    => 'select',
					'options' => array(
						'personal' => __( 'পার্সোনাল (Send Money)', 'bd-payment-gateway' ),
						'merchant' => __( 'মার্চেন্ট (Payment)', 'bd-payment-gateway' ),
					),
					'default' => 'personal',
				),
				'partial'     => array(
					'title'   => __( 'আংশিক পেমেন্ট', 'bd-payment-gateway' ),
					'type'    => 'checkbox',
					'label'   => __( 'শুধু ডেলিভারি চার্জ অগ্রিম, বাকি COD', 'bd-payment-gateway' ),
					'default' => 'no',
				),
				'fee_percent' => array(
					'title'   => __( 'গেটওয়ে ফি (%)', 'bd-payment-gateway' ),
					'type'    => 'number',
					'default' => '0',
					'custom_attributes' => array( 'step' => '0.1', 'min' => '0' ),
				),
				'fee_fixed'   => array(
					'title'   => __( 'গেটওয়ে ফি (নির্দিষ্ট ৳)', 'bd-payment-gateway' ),
					'type'    => 'number',
					'default' => '0',
				),
			);
		}

		protected function payable_amount() {
			$total = WC()->cart ? (float) WC()->cart->get_total( 'edit' ) : 0;
			if ( 'yes' === $this->get_option( 'partial' ) && WC()->cart ) {
				$ship = (float) WC()->cart->get_shipping_total();
				if ( $ship > 0 ) {
					return $ship;
				}
			}
			return $total;
		}

		public function payment_fields() {
			$number  = $this->get_option( 'number' );
			$amount  = $this->payable_amount();
			$partial = 'yes' === $this->get_option( 'partial' );
			wp_enqueue_script( 'bdpg-qrcode', plugins_url( 'assets/qrcode.min.js', __FILE__ ), array(), '1.0.0', true );
			wp_enqueue_script( 'bdpg-checkout', plugins_url( 'assets/checkout.js', __FILE__ ), array( 'bdpg-qrcode' ), BDPG_VERSION, true );
			?>
			<div class="bdpg-box" style="border:1px solid <?php echo esc_attr( $this->brand_color ); ?>;border-radius:8px;padding:12px;margin:8px 0;">
				<p style="margin:0 0 8px;">
					<strong><?php echo esc_html( $this->brand_name ); ?></strong> —
					<?php
					if ( $partial ) {
						/* translators: %s: amount */
						printf( esc_html__( 'ডেলিভারি চার্জ %s অগ্রিম পাঠান, বাকি টাকা পণ্য হাতে পেয়ে দিন।', 'bd-payment-gateway' ), esc_html( wc_price( $amount ) ) );
					} else {
						/* translators: %s: amount */
						printf( esc_html__( 'মোট %s পাঠান।', 'bd-payment-gateway' ), esc_html( wc_price( $amount ) ) );
					}
					?>
				</p>
				<p style="margin:0 0 8px;">
					<?php esc_html_e( 'নম্বর:', 'bd-payment-gateway' ); ?>
					<strong class="bdpg-number"><?php echo esc_html( $number ); ?></strong>
					<button type="button" class="button bdpg-copy" data-number="<?php echo esc_attr( $number ); ?>"><?php esc_html_e( 'কপি করুন', 'bd-payment-gateway' ); ?></button>
					(<?php echo 'merchant' === $this->get_option( 'account_type' ) ? esc_html__( 'মার্চেন্ট', 'bd-payment-gateway' ) : esc_html__( 'পার্সোনাল', 'bd-payment-gateway' ); ?>)
				</p>
				<div class="bdpg-qr" data-number="<?php echo esc_attr( $number ); ?>" style="margin:8px 0;"></div>
				<p style="margin:0 0 8px;"><?php esc_html_e( 'পেমেন্টের পর TrxID (Transaction ID) নিচে দিন:', 'bd-payment-gateway' ); ?></p>
				<p class="form-row form-row-wide">
					<input type="text" name="bdpg_trxid_<?php echo esc_attr( $this->id ); ?>" placeholder="TrxID" style="width:100%;">
				</p>
				<p class="form-row form-row-wide">
					<input type="text" name="bdpg_sender_<?php echo esc_attr( $this->id ); ?>" placeholder="<?php esc_attr_e( 'যে নম্বর থেকে পাঠিয়েছেন', 'bd-payment-gateway' ); ?>" style="width:100%;">
				</p>
			</div>
			<?php
		}

		public function validate_fields() {
			$key   = 'bdpg_trxid_' . $this->id;
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce checkout nonce already verified.
			$trxid = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
			// phpcs:enable
			if ( '' === $trxid ) {
				wc_add_notice( __( 'TrxID দিন — পেমেন্টের পর পাওয়া Transaction ID।', 'bd-payment-gateway' ), 'error' );
				return false;
			}
			if ( bdpg_trxid_used( $trxid ) ) {
				wc_add_notice( __( 'এই TrxID ইতিমধ্যে ব্যবহার করা হয়েছে।', 'bd-payment-gateway' ), 'error' );
				return false;
			}
			return true;
		}

		public function process_payment( $order_id ) {
			$order = wc_get_order( $order_id );
			$key   = 'bdpg_trxid_' . $this->id;
			$skey  = 'bdpg_sender_' . $this->id;
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce checkout nonce already verified.
			$trxid  = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
			$sender = isset( $_POST[ $skey ] ) ? sanitize_text_field( wp_unslash( $_POST[ $skey ] ) ) : '';
			// phpcs:enable

			$partial = 'yes' === $this->get_option( 'partial' );
			$paid    = $partial ? (float) $order->get_shipping_total() : (float) $order->get_total();
			$due     = max( 0, (float) $order->get_total() - $paid );

			$order->update_meta_data( '_bdpg_trxid', $trxid );
			$order->update_meta_data( '_bdpg_sender', $sender );
			$order->update_meta_data( '_bdpg_paid_amount', $paid );
			$order->update_meta_data( '_bdpg_due_amount', $due );
			$order->update_status( 'on-hold', sprintf(
				/* translators: 1: brand, 2: TrxID */
				__( '%1$s পেমেন্ট যাচাই বাকি। TrxID: %2$s', 'bd-payment-gateway' ),
				$this->brand_name,
				$trxid
			) );
			WC()->cart->empty_cart();
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		public function thankyou_instructions( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return;
			}
			$trxid = $order->get_meta( '_bdpg_trxid' );
			$due   = (float) $order->get_meta( '_bdpg_due_amount' );
			echo '<div class="bdpg-thankyou" style="border:1px solid ' . esc_attr( $this->brand_color ) . ';border-radius:8px;padding:12px;margin:12px 0;">';
			echo '<p><strong>' . esc_html( $this->brand_name ) . '</strong> — ' . esc_html__( 'আপনার পেমেন্ট যাচাই করা হচ্ছে।', 'bd-payment-gateway' ) . '</p>';
			if ( $trxid ) {
				echo '<p>' . esc_html__( 'TrxID:', 'bd-payment-gateway' ) . ' <strong>' . esc_html( $trxid ) . '</strong></p>';
			}
			if ( $due > 0 ) {
				/* translators: %s: due amount */
				echo '<p>' . sprintf( esc_html__( 'বাকি %s পণ্য হাতে পেয়ে পরিশোধ করুন।', 'bd-payment-gateway' ), esc_html( wc_price( $due ) ) ) . '</p>';
			}
			echo '</div>';
		}
	}

	class BDPG_Gateway_Bkash extends BDPG_Gateway_Base {
		public function __construct() {
			$this->id          = 'bdpg_bkash';
			$this->brand_name  = 'bKash';
			$this->brand_color = '#e2136e';
			parent::__construct();
		}
	}
	class BDPG_Gateway_Nagad extends BDPG_Gateway_Base {
		public function __construct() {
			$this->id          = 'bdpg_nagad';
			$this->brand_name  = 'Nagad';
			$this->brand_color = '#f97316';
			parent::__construct();
		}
	}
	class BDPG_Gateway_Rocket extends BDPG_Gateway_Base {
		public function __construct() {
			$this->id          = 'bdpg_rocket';
			$this->brand_name  = 'Rocket';
			$this->brand_color = '#7c3aed';
			parent::__construct();
		}
	}
	class BDPG_Gateway_Custom extends BDPG_Gateway_Base {
		public function __construct( $cfg = array() ) {
			$this->id          = isset( $cfg['id'] ) ? $cfg['id'] : 'bdpg_custom';
			$this->brand_name  = isset( $cfg['name'] ) ? $cfg['name'] : 'Custom';
			$this->brand_color = isset( $cfg['color'] ) && $cfg['color'] ? $cfg['color'] : '#122e5e';
			parent::__construct();
		}
	}
} );

/* Gateway fee */
add_action( 'woocommerce_cart_calculate_fees', function () {
	if ( is_admin() && ! wp_doing_ajax() ) {
		return;
	}
	$chosen = WC()->session ? WC()->session->get( 'chosen_payment_method' ) : '';
	if ( 0 !== strpos( (string) $chosen, 'bdpg_' ) ) {
		return;
	}
	$gateways = WC()->payment_gateways()->payment_gateways();
	if ( ! isset( $gateways[ $chosen ] ) ) {
		return;
	}
	$gw      = $gateways[ $chosen ];
	$percent = (float) $gw->get_option( 'fee_percent' );
	$fixed   = (float) $gw->get_option( 'fee_fixed' );
	$fee     = $fixed + ( (float) WC()->cart->get_subtotal() * $percent / 100 );
	if ( $fee > 0 ) {
		WC()->cart->add_fee( __( 'গেটওয়ে ফি', 'bd-payment-gateway' ), $fee );
	}
} );

/* Admin: verify payment */
add_action( 'woocommerce_admin_order_data_after_billing_address', function ( $order ) {
	$trxid = $order->get_meta( '_bdpg_trxid' );
	if ( ! $trxid ) {
		return;
	}
	$sender = $order->get_meta( '_bdpg_sender' );
	$paid   = $order->get_meta( '_bdpg_paid_amount' );
	$due    = $order->get_meta( '_bdpg_due_amount' );
	echo '<p><strong>' . esc_html__( 'পেমেন্ট TrxID:', 'bd-payment-gateway' ) . '</strong> ' . esc_html( $trxid );
	if ( $sender ) {
		echo '<br><strong>' . esc_html__( 'প্রেরক নম্বর:', 'bd-payment-gateway' ) . '</strong> ' . esc_html( $sender );
	}
	echo '<br><strong>' . esc_html__( 'পরিশোধিত:', 'bd-payment-gateway' ) . '</strong> ' . esc_html( wc_price( (float) $paid ) );
	if ( (float) $due > 0 ) {
		echo '<br><strong>' . esc_html__( 'বাকি (COD):', 'bd-payment-gateway' ) . '</strong> ' . esc_html( wc_price( (float) $due ) );
	}
	echo '</p>';
} );

add_filter( 'woocommerce_order_actions', function ( $actions ) {
	$actions['bdpg_verify_payment'] = __( 'পেমেন্ট যাচাই হয়েছে — Processing করুন', 'bd-payment-gateway' );
	return $actions;
} );

add_action( 'woocommerce_order_action_bdpg_verify_payment', function ( $order ) {
	$order->update_status( 'processing', __( 'পেমেন্ট যাচাই সম্পন্ন (BD Payment Gateway)।', 'bd-payment-gateway' ) );
} );

/* Block checkout support */
add_action( 'woocommerce_blocks_loaded', function () {
	if ( ! class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
		return;
	}
	$bdpg_block_ids = array( 'bdpg_bkash', 'bdpg_nagad', 'bdpg_rocket' );
	foreach ( bdpg_custom_gateways() as $bdpg_cg ) {
		$bdpg_block_ids[] = $bdpg_cg['id'];
	}
	foreach ( $bdpg_block_ids as $gid ) {
		add_action( 'woocommerce_blocks_payment_method_type_registration', function ( $registry ) use ( $gid ) {
			$registry->register( new class( $gid ) extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {
				public function __construct( $name ) {
					$this->name = $name;
				}
				public function initialize() {
					$this->settings = get_option( 'woocommerce_' . $this->name . '_settings', array() );
				}
				public function is_active() {
					return ! empty( $this->settings['enabled'] ) && 'yes' === $this->settings['enabled'];
				}
				public function get_payment_method_script_handles() {
					wp_register_script( 'bdpg-blocks', plugins_url( 'assets/blocks.js', __FILE__ ), array( 'wp-element', 'wp-i18n', 'wc-blocks-registry', 'wc-settings' ), BDPG_VERSION, true );
					$ids = array( 'bdpg_bkash', 'bdpg_nagad', 'bdpg_rocket' );
					foreach ( bdpg_custom_gateways() as $cg ) {
						$ids[] = $cg['id'];
					}
					wp_localize_script( 'bdpg-blocks', 'bdpgBlockIds', $ids );
					return array( 'bdpg-blocks' );
				}
				public function get_payment_method_data() {
					return array(
						'title'       => $this->settings['title'] ?? $this->name,
						'description' => $this->settings['description'] ?? '',
						'number'      => $this->settings['number'] ?? '',
						'supports'    => $this->get_supported_features(),
					);
				}
			} );
		} );
	}
} );

/* ---------- BD Plugins shared admin menu ---------- */
if ( ! function_exists( 'bdplugins_register_parent_menu' ) ) {
	function bdplugins_register_parent_menu() {
		if ( isset( $GLOBALS['admin_page_hooks']['bd-payment-gateway'] ) ) {
			return;
		}
		add_menu_page(
			__( 'BD Plugins', 'bd-payment-gateway' ),
			__( 'BD Plugins', 'bd-payment-gateway' ),
			'manage_woocommerce',
			'bd-payment-gateway',
			'bdplugins_overview_page',
			'dashicons-store',
			56
		);
		add_submenu_page(
			'bd-payment-gateway',
			__( 'Overview', 'bd-payment-gateway' ),
			__( 'Overview', 'bd-payment-gateway' ),
			'manage_woocommerce',
			'bd-payment-gateway',
			'bdplugins_overview_page'
		);
	}
	function bdplugins_overview_page() {
		$plugins = array(
			array( 'slug' => 'bd-cod-suite', 'file' => 'bd-cod-suite/bd-cod-suite.php', 'name' => 'BD COD Suite', 'desc' => __( 'COD অর্ডার সুরক্ষা, জেলাভিত্তিক ডেলিভারি চার্জ, ফেক অর্ডার ব্লক।', 'bd-payment-gateway' ), 'url' => admin_url( 'admin.php?page=bd-cod-suite' ) ),
			array( 'slug' => 'bd-payment-gateway', 'file' => 'bd-payment-gateway/bd-payment-gateway.php', 'name' => 'BD Payment Gateway', 'desc' => __( 'bKash ও Nagad Send Money পেমেন্ট, TrxID যাচাই।', 'bd-payment-gateway' ), 'url' => admin_url( 'admin.php?page=bd-payment-gateway' ) ),
			array( 'slug' => 'bd-bangla-invoice', 'file' => 'bd-bangla-invoice/bd-bangla-invoice.php', 'name' => 'BD Bangla Invoice', 'desc' => __( 'বাংলা PDF ইনভয়েস, পেমেন্ট মেথড ও স্বাক্ষর।', 'bd-payment-gateway' ), 'url' => admin_url( 'admin.php?page=bd-bangla-invoice' ) ),
		);
		echo '<div class="wrap"><h1>' . esc_html__( 'BD Plugins', 'bd-payment-gateway' ) . '</h1>';
		echo '<p>' . esc_html__( 'বাংলাদেশি WooCommerce স্টোরের জন্য তৈরি প্লাগিন স্যুট — Md. Rabby Islam', 'bd-payment-gateway' ) . '</p>';
		$bdp_lang = get_option( 'bdplugins_lang', 'bn' );
		$bdp_nonce = wp_create_nonce( 'bdplugins_lang' );
		echo '<p style="margin:10px 0 2px;">' . esc_html__( 'ভাষা / Language:', 'bd-payment-gateway' ) . ' ';
		foreach ( array( 'bn' => 'বাংলা', 'en' => 'English' ) as $lc => $ll ) {
			$style = ( $bdp_lang === $lc ) ? 'background:#122e5e;color:#fff;border-color:#122e5e;' : '';
			echo '<a class="button button-small" style="' . esc_attr( $style ) . '" href="' . esc_url( admin_url( 'admin-post.php?action=bdplugins_set_lang&lang=' . $lc . '&_wpnonce=' . $bdp_nonce ) ) . '">' . esc_html( $ll ) . '</a> ';
		}
		echo '</p>';
		if ( function_exists( 'bdcs_settings' ) && function_exists( 'wc_get_orders' ) ) {
			$today = current_time( 'Y-m-d' );
			$orders_today = wc_get_orders( array( 'limit' => -1, 'date_created' => $today, 'status' => array( 'pending', 'processing', 'on-hold', 'completed' ), 'return' => 'ids' ) );
			$cod_today = 0; $advance_today = 0.0;
			foreach ( $orders_today as $oid ) {
				$o = wc_get_order( $oid );
				if ( $o && 'cod' === $o->get_payment_method() ) { $cod_today++; }
				if ( $o ) { $advance_today += (float) $o->get_meta( '_bdcs_advance_amount' ); }
			}
			$blocked_total = count( (array) get_option( 'bdcs_block_log', array() ) );
			$stats = array(
				array( __( 'আজকের অর্ডার', 'bd-payment-gateway' ), count( $orders_today ) ),
				array( __( 'আজকের COD অর্ডার', 'bd-payment-gateway' ), $cod_today ),
				array( __( 'আজকের অগ্রিম সংগ্রহ', 'bd-payment-gateway' ), '৳' . number_format_i18n( $advance_today ) ),
				array( __( 'ব্লক হওয়া অর্ডার (মোট)', 'bd-payment-gateway' ), $blocked_total ),
			);
			echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;max-width:1000px;margin-top:14px;">';
			foreach ( $stats as $st ) {
				echo '<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:14px 16px;box-shadow:0 4px 16px rgba(15,23,42,.06);"><div style="font-size:24px;font-weight:800;color:#122e5e;">' . esc_html( $st[1] ) . '</div><div style="color:#64748b;font-size:13px;margin-top:2px;">' . esc_html( $st[0] ) . '</div></div>';
			}
			echo '</div>';
		}
		echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px;max-width:1000px;margin-top:16px;">';
		$bdp_logos = array(
			'bd-cod-suite' => '<svg width="44" height="44" viewBox="0 0 48 48"><rect width="48" height="48" rx="11" fill="#16a34a"/><path d="M24 8l12 4v10c0 8-5 14-12 18C17 36 12 30 12 22V12z" fill="#fff" opacity=".22"/><path d="M18 24l4.5 4.5L31 19" stroke="#fff" stroke-width="3.4" fill="none" stroke-linecap="round" stroke-linejoin="round"/></svg>',
			'bd-payment-gateway' => '<svg width="44" height="44" viewBox="0 0 48 48"><rect width="48" height="48" rx="11" fill="#122e5e"/><rect x="9" y="14" width="30" height="21" rx="4" fill="#fff" opacity=".22"/><rect x="9" y="18" width="30" height="5" fill="#fff"/><circle cx="15" cy="29" r="2.4" fill="#fff"/><rect x="20" y="27.4" width="10" height="3.2" rx="1.6" fill="#fff"/></svg>',
			'bd-bangla-invoice' => '<svg width="44" height="44" viewBox="0 0 48 48"><rect width="48" height="48" rx="11" fill="#ea580c"/><path d="M15 8h13l7 7v25H15z" fill="#fff" opacity=".22"/><path d="M28 8v7h7" fill="#fff" opacity=".5"/><text x="24" y="33" font-size="16" font-weight="700" fill="#fff" text-anchor="middle">৳</text></svg>',
		);
		foreach ( $plugins as $p ) {
			$active  = is_plugin_active( $p['file'] );
			$installed = file_exists( WP_PLUGIN_DIR . '/' . $p['file'] );
			$data    = $installed ? get_plugin_data( WP_PLUGIN_DIR . '/' . $p['file'] ) : array( 'Version' => '' );
			echo '<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:18px;box-shadow:0 4px 16px rgba(15,23,42,.06);">';
			echo '<div style="display:flex;align-items:center;gap:12px;margin-bottom:8px;">' . ( isset( $bdp_logos[ $p['slug'] ] ) ? wp_kses_post( $bdp_logos[ $p['slug'] ] ) : '' ) . '<h2 style="margin:0;">' . esc_html( $p['name'] ) . '</h2></div>';
			echo '<p style="color:#475569;">' . esc_html( $p['desc'] ) . '</p>';
			echo '<p>' . ( $active ? '<span style="color:#16a34a;font-weight:600;">● ' . esc_html__( 'Active', 'bd-payment-gateway' ) . '</span> · v' . esc_html( $data['Version'] ) : ( $installed ? '<span style="color:#d97706;font-weight:600;">● ' . esc_html__( 'Installed, Inactive', 'bd-payment-gateway' ) . '</span> · v' . esc_html( $data['Version'] ) : '<span style="color:#94a3b8;">○ ' . esc_html__( 'Not installed', 'bd-payment-gateway' ) . '</span>' ) ) . '</p>';
			if ( $active ) {
				echo '<a class="button button-primary" href="' . esc_url( $p['url'] ) . '">' . esc_html__( 'সেটিংস', 'bd-payment-gateway' ) . '</a>';
			} elseif ( $installed ) {
				$activate_url = wp_nonce_url( admin_url( 'plugins.php?action=activate&plugin=' . $p['file'] ), 'activate-plugin_' . $p['file'] );
				echo '<a class="button button-primary" href="' . esc_url( $activate_url ) . '">' . esc_html__( 'Activate করুন', 'bd-payment-gateway' ) . '</a>';
			} else {
				$install_url = admin_url( 'plugin-install.php?s=' . $p['slug'] . '&tab=search&type=term' );
				echo '<a class="button button-primary" href="' . esc_url( $install_url ) . '">' . esc_html__( 'Install করুন', 'bd-payment-gateway' ) . '</a> ';
				echo '<a class="button" target="_blank" rel="noopener" href="https://smrabby.com">' . esc_html__( 'ডাউনলোড', 'bd-payment-gateway' ) . '</a>';
			}
			echo '</div>';
		}
		echo '</div>';
		$blocked = count( get_option( 'bdcs_block_log', array() ) );
		echo '<style>.bdp-card{border-radius:14px;padding:22px;box-shadow:0 4px 18px rgba(15,23,42,.07);height:100%;box-sizing:border-box}.bdp-card h2{margin:0 0 10px;font-size:19px;display:flex;align-items:center;gap:8px}.bdp-chip{display:inline-block;background:#eff6ff;color:#122e5e;border:1px solid #dbeafe;border-radius:999px;padding:4px 12px;font-size:12.5px;font-weight:600;margin:0 6px 6px 0}.bdp-check{list-style:none;padding:0;margin:10px 0}.bdp-check li{padding:5px 0 5px 26px;position:relative;color:#334155}.bdp-check li:before{content:"✓";position:absolute;left:0;color:#16a34a;font-weight:700}.bdp-stat{text-align:center;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 4px}.bdp-stat b{display:block;font-size:20px;color:#122e5e}.bdp-stat span{font-size:11.5px;color:#64748b}</style>';
		echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:16px;max-width:1000px;margin-top:16px;align-items:stretch;">';
		// Support card
		echo '<div class="bdp-card" style="background:linear-gradient(135deg,#122e5e,#1d4ed8);color:#fff;">';
		echo '<h2 style="color:#fff;"><span class="dashicons dashicons-format-chat" style="font-size:22px;width:22px;height:22px;"></span>' . esc_html__( 'সাপোর্ট দরকার?', 'bd-payment-gateway' ) . '</h2>';
		echo '<p style="color:#dbeafe;line-height:1.6;">' . esc_html__( 'সেটআপ, কাস্টমাইজেশন বা কোনো সমস্যায় সরাসরি যোগাযোগ করুন — বাংলায় সাপোর্ট পাবেন।', 'bd-payment-gateway' ) . '</p>';
		echo '<p><a class="button" style="background:#25d366;border-color:#25d366;color:#fff;font-weight:700;padding:6px 18px;border-radius:8px;" target="_blank" rel="noopener" href="https://wa.me/8801306968286?text=' . rawurlencode( 'আসসালামু আলাইকুম, BD Plugins নিয়ে সাপোর্ট দরকার।' ) . '">💬 ' . esc_html__( 'WhatsApp-এ মেসেজ করুন', 'bd-payment-gateway' ) . '</a></p>';
		echo '<p style="color:#dbeafe;margin:0;">✉ ' . esc_html__( 'ইমেইল:', 'bd-payment-gateway' ) . ' <a style="color:#fff;font-weight:600;" href="mailto:rabbyislam.tech@gmail.com">rabbyislam.tech@gmail.com</a></p>';
		echo '<p style="color:#bfdbfe;font-size:12.5px;margin-top:12px;">' . esc_html__( 'সাধারণত একই দিনে উত্তর পাবেন (সকাল ৯টা – রাত ১০টা)।', 'bd-payment-gateway' ) . '</p>';
		echo '</div>';
		// Services card
		echo '<div class="bdp-card" style="background:#fff;border:1px solid #e2e8f0;">';
		echo '<h2 style="color:#122e5e;"><span class="dashicons dashicons-admin-site" style="font-size:22px;width:22px;height:22px;color:#16a34a;"></span>' . esc_html__( 'আমাদের সার্ভিস', 'bd-payment-gateway' ) . '</h2>';
		echo '<p style="color:#475569;line-height:1.6;">' . esc_html__( 'Faridpur Web Host — ওয়েবসাইট ডিজাইন ও ডেভেলপমেন্ট, WooCommerce স্টোর, হোস্টিং ও মাসিক মেইনটেন্যান্স।', 'bd-payment-gateway' ) . '</p>';
		echo '<ul class="bdp-check">';
		echo '<li>' . esc_html__( 'ব্যবসায়িক ওয়েবসাইট ও অনলাইন শপ তৈরি', 'bd-payment-gateway' ) . '</li>';
		echo '<li>' . esc_html__( 'হোস্টিং: ৳১,৫৯৯/বছর থেকে (ফ্রি SSL ও মাইগ্রেশন)', 'bd-payment-gateway' ) . '</li>';
		echo '<li>' . esc_html__( 'মেইনটেন্যান্স ও স্পিড অপ্টিমাইজেশন', 'bd-payment-gateway' ) . '</li>';
		echo '</ul>';
		echo '<p style="margin:12px 0 0;"><a class="button button-primary" style="border-radius:8px;padding:4px 16px;" target="_blank" rel="noopener" href="https://smrabby.com/services/">' . esc_html__( 'সার্ভিস ও প্রাইস দেখুন', 'bd-payment-gateway' ) . '</a> <a class="button" style="border-radius:8px;padding:4px 16px;" target="_blank" rel="noopener" href="https://faridpurwebhost.com">Faridpur Web Host</a></p>';
		echo '</div>';
		// About / stats card
		echo '<div class="bdp-card" style="background:#fff;border:1px solid #e2e8f0;">';
		echo '<div style="display:flex;align-items:center;gap:12px;margin-bottom:8px;"><div style="width:52px;height:52px;border-radius:50%;background:linear-gradient(135deg,#122e5e,#16a34a);color:#fff;display:flex;align-items:center;justify-content:center;font-weight:800;font-size:19px;">RI</div><div><h2 style="color:#122e5e;margin:0;">Md. Rabby Islam</h2><span style="color:#64748b;font-size:12.5px;">' . esc_html__( 'ওয়েব ডেভেলপার ও উদ্যোক্তা, ফরিদপুর', 'bd-payment-gateway' ) . '</span></div></div>';
		echo '<p style="color:#475569;line-height:1.6;">' . esc_html__( 'বাংলাদেশি ছোট ব্যবসা ও অনলাইন শপের জন্য ব্যবহারিক টুল তৈরি করেন।', 'bd-payment-gateway' ) . '</p>';
		echo '<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:8px;margin:12px 0;">';
		echo '<div class="bdp-stat"><b>৭+</b><span>' . esc_html__( 'বছরের অভিজ্ঞতা', 'bd-payment-gateway' ) . '</span></div>';
		echo '<div class="bdp-stat"><b>২৫০+</b><span>' . esc_html__( 'প্রজেক্ট', 'bd-payment-gateway' ) . '</span></div>';
		echo '<div class="bdp-stat"><b>১২০+</b><span>' . esc_html__( 'ক্লায়েন্ট', 'bd-payment-gateway' ) . '</span></div>';
		echo '</div>';
		echo '<p><span class="bdp-chip">🛡 ' . esc_html__( 'ব্লক হওয়া অর্ডার:', 'bd-payment-gateway' ) . ' ' . esc_html( $blocked ) . '</span></p>';
		echo '<p style="margin:6px 0 0;"><a class="button" style="border-radius:8px;padding:4px 16px;" target="_blank" rel="noopener" href="https://smrabby.com">' . esc_html__( 'smrabby.com দেখুন', 'bd-payment-gateway' ) . '</a></p>';
		echo '</div>';
		echo '</div>';
		echo '<p style="color:#94a3b8;margin-top:18px;">BD Plugins © ' . esc_html( gmdate( 'Y' ) ) . ' Md. Rabby Islam · <a href="https://smrabby.com" target="_blank" rel="noopener">smrabby.com</a></p>';
		echo '</div>';
	}
}

add_action( 'admin_menu', function () {
	bdplugins_register_parent_menu();
	add_submenu_page(
		'bd-payment-gateway',
		__( 'BD Payment Gateway', 'bd-payment-gateway' ),
		__( 'Payment Gateway', 'bd-payment-gateway' ),
		'manage_woocommerce',
		'bd-payment-gateway',
		'bdpg_menu_page'
	);
} );

function bdpg_menu_page() {
	if ( isset( $_POST['bdpg_add_gateway'] ) && check_admin_referer( 'bdpg_gateways' ) ) {
		$name  = sanitize_text_field( wp_unslash( $_POST['bdpg_gw_name'] ?? '' ) );
		$color = sanitize_hex_color( wp_unslash( $_POST['bdpg_gw_color'] ?? '' ) );
		if ( '' !== $name ) {
			$list = bdpg_custom_gateways();
			$slug = 'bdpg_' . sanitize_title( $name );
			$ids  = wp_list_pluck( $list, 'id' );
			if ( ! in_array( $slug, $ids, true ) && ! in_array( $slug, array( 'bdpg_bkash', 'bdpg_nagad', 'bdpg_rocket' ), true ) ) {
				$list[] = array( 'id' => $slug, 'name' => $name, 'color' => $color ? $color : '#122e5e' );
				update_option( 'bdpg_custom_gateways', $list );
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'গেটওয়ে যোগ হয়েছে। এখন সেটিংসে নম্বর বসিয়ে চালু করুন।', 'bd-payment-gateway' ) . '</p></div>';
			} else {
				echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'এই নামে গেটওয়ে ইতিমধ্যে আছে।', 'bd-payment-gateway' ) . '</p></div>';
			}
		}
	}
	if ( isset( $_POST['bdpg_delete_gateway'] ) && check_admin_referer( 'bdpg_gateways' ) ) {
		$id   = sanitize_text_field( wp_unslash( $_POST['bdpg_delete_gateway'] ) );
		$list = array_values( array_filter( bdpg_custom_gateways(), function ( $g ) use ( $id ) { return $g['id'] !== $id; } ) );
		update_option( 'bdpg_custom_gateways', $list );
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'গেটওয়ে মুছে ফেলা হয়েছে।', 'bd-payment-gateway' ) . '</p></div>';
	}
	if ( isset( $_POST['bdpg_edit_gateway'] ) && check_admin_referer( 'bdpg_gateways' ) ) {
		$id    = sanitize_text_field( wp_unslash( $_POST['bdpg_edit_gateway'] ) );
		$name  = sanitize_text_field( wp_unslash( $_POST['bdpg_gw_name_edit'] ?? '' ) );
		$color = sanitize_hex_color( wp_unslash( $_POST['bdpg_gw_color_edit'] ?? '' ) );
		$list  = bdpg_custom_gateways();
		foreach ( $list as &$g ) {
			if ( $g['id'] === $id ) {
				if ( '' !== $name ) {
					$g['name'] = $name;
				}
				$g['color'] = $color ? $color : $g['color'];
			}
		}
		update_option( 'bdpg_custom_gateways', $list );
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'গেটওয়ে আপডেট হয়েছে।', 'bd-payment-gateway' ) . '</p></div>';
	}
	$builtins = array( 'bdpg_bkash' => array( 'bKash', '#e2136e' ), 'bdpg_nagad' => array( 'Nagad', '#f97316' ), 'bdpg_rocket' => array( 'Rocket', '#7c3aed' ) );
	echo '<div class="wrap"><h1>' . esc_html__( 'BD Payment Gateway', 'bd-payment-gateway' ) . '</h1>';
	echo '<p>' . esc_html__( 'প্রতিটি গেটওয়ের নম্বর ও সেটিংস WooCommerce পেমেন্ট সেটিংসে রয়েছে। নিচে নতুন গেটওয়ে (Upay, ব্যাংক, অন্য যেকোনো) যোগ করতে পারবেন — যোগ করলেই চেকআউটে Send Money + TrxID ফ্লোসহ দেখাবে।', 'bd-payment-gateway' ) . '</p>';
	echo '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px;max-width:1000px;margin-top:16px;">';
	foreach ( $builtins as $id => $info ) {
		$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . $id );
		echo '<div style="background:#fff;border:1px solid #e2e8f0;border-top:4px solid ' . esc_attr( $info[1] ) . ';border-radius:10px;padding:18px;">';
		echo '<h2 style="margin:0 0 6px;">' . esc_html( $info[0] ) . '</h2>';
		echo '<p style="color:#475569;">' . esc_html__( 'Send Money নম্বর, নির্দেশনা ও TrxID যাচাই সেট করুন।', 'bd-payment-gateway' ) . '</p>';
		echo '<a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html__( 'সেটিংস খুলুন', 'bd-payment-gateway' ) . '</a>';
		echo '</div>';
	}
	foreach ( bdpg_custom_gateways() as $g ) {
		$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . $g['id'] );
		echo '<div style="background:#fff;border:1px solid #e2e8f0;border-top:4px solid ' . esc_attr( $g['color'] ) . ';border-radius:10px;padding:18px;">';
		echo '<h2 style="margin:0 0 6px;">' . esc_html( $g['name'] ) . ' <span style="font-size:11px;color:#94a3b8;">(' . esc_html__( 'কাস্টম', 'bd-payment-gateway' ) . ')</span></h2>';
		echo '<p style="color:#475569;">' . esc_html__( 'Send Money নম্বর, নির্দেশনা ও TrxID যাচাই সেট করুন।', 'bd-payment-gateway' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html__( 'সেটিংস খুলুন', 'bd-payment-gateway' ) . '</a></p>';
		echo '<form method="post" style="margin-top:10px;border-top:1px dashed #e2e8f0;padding-top:10px;">';
		wp_nonce_field( 'bdpg_gateways' );
		echo '<p><label>' . esc_html__( 'নাম', 'bd-payment-gateway' ) . ' <input type="text" name="bdpg_gw_name_edit" value="' . esc_attr( $g['name'] ) . '"></label> ';
		echo '<label>' . esc_html__( 'রং', 'bd-payment-gateway' ) . ' <input type="color" name="bdpg_gw_color_edit" value="' . esc_attr( $g['color'] ) . '"></label></p>';
		echo '<button type="submit" name="bdpg_edit_gateway" value="' . esc_attr( $g['id'] ) . '" class="button button-small">' . esc_html__( 'Edit সেভ করুন', 'bd-payment-gateway' ) . '</button> ';
		echo '<button type="submit" name="bdpg_delete_gateway" value="' . esc_attr( $g['id'] ) . '" class="button button-small" onclick="return confirm(\'' . esc_js( __( 'এই গেটওয়ে মুছে ফেলবেন?', 'bd-payment-gateway' ) ) . '\');">' . esc_html__( 'Delete', 'bd-payment-gateway' ) . '</button>';
		echo '</form></div>';
	}
	echo '</div>';
	echo '<div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:20px;max-width:640px;margin-top:20px;">';
	echo '<h2 style="margin:0 0 10px;">' . esc_html__( 'নতুন গেটওয়ে যোগ করুন', 'bd-payment-gateway' ) . '</h2>';
	echo '<form method="post">';
	wp_nonce_field( 'bdpg_gateways' );
	echo '<p><label>' . esc_html__( 'গেটওয়ের নাম', 'bd-payment-gateway' ) . '<br><input type="text" name="bdpg_gw_name" class="regular-text" placeholder="Upay / Bank / CellFin" required></label></p>';
	echo '<p><label>' . esc_html__( 'ব্র্যান্ড রং', 'bd-payment-gateway' ) . '<br><input type="color" name="bdpg_gw_color" value="#122e5e"></label></p>';
	echo '<p><button type="submit" name="bdpg_add_gateway" value="1" class="button button-primary">+ ' . esc_html__( 'গেটওয়ে যোগ করুন', 'bd-payment-gateway' ) . '</button></p>';
	echo '<p class="description">' . esc_html__( 'যোগ করার পর কার্ডের "সেটিংস খুলুন"-এ গিয়ে নম্বর বসান ও চালু করুন — তাহলেই চেকআউটে দেখাবে।', 'bd-payment-gateway' ) . '</p>';
	echo '</form></div>';
	echo '</div>';

	bdpg_export_import_box();
}

/* ---------- EN/BN language toggle ---------- */
function bdpg_en_map() {
	return array(
		'Activate করুন' => 'Activate',
		'Active' => 'Active',
		'BD Plugins' => 'BD Plugins',
		'Delete' => 'Delete',
		'Edit' => 'Edit',
		'Faridpur Web Host — ওয়েবসাইট ডিজাইন ও ডেভেলপমেন্ট, WooCommerce স্টোর, হোস্টিং ও মাসিক মেইনটেন্যান্স।' => 'Faridpur Web Host — website design & development, WooCommerce stores, hosting and monthly maintenance.',
		'Install করুন' => 'Install',
		'Installed, Inactive' => 'Installed, Inactive',
		'Not installed' => 'Not installed',
		'Overview' => 'Overview',
		'WhatsApp-এ মেসেজ করুন' => 'Message on WhatsApp',
		'smrabby.com দেখুন' => 'Visit smrabby.com',
		'অনুমতি নেই।' => 'Permission denied.',
		'আমাদের সার্ভিস' => 'Our services',
		'ইমেইল:' => 'Email:',
		'ওয়েব ডেভেলপার ও উদ্যোক্তা, ফরিদপুর' => 'Web developer & entrepreneur, Faridpur',
		'ক্লায়েন্ট' => 'Clients',
		'ডাউনলোড' => 'Download',
		'প্রজেক্ট' => 'Projects',
		'বছরের অভিজ্ঞতা' => 'Years of experience',
		'বাংলাদেশি WooCommerce স্টোরের জন্য তৈরি প্লাগিন স্যুট — Md. Rabby Islam' => 'Plugin suite for Bangladeshi WooCommerce stores — Md. Rabby Islam',
		'বাংলাদেশি ছোট ব্যবসা ও অনলাইন শপের জন্য ব্যবহারিক টুল তৈরি করেন।' => 'Builds practical tools for Bangladeshi small businesses and online shops.',
		'ব্যবসায়িক ওয়েবসাইট ও অনলাইন শপ তৈরি' => 'Business websites & online shops',
		'ব্লক হওয়া অর্ডার:' => 'Blocked orders:',
		'মেইনটেন্যান্স ও স্পিড অপ্টিমাইজেশন' => 'Maintenance & speed optimization',
		'সাধারণত একই দিনে উত্তর পাবেন (সকাল ৯টা – রাত ১০টা)।' => 'Usually replies the same day (9 AM – 10 PM).',
		'সাপোর্ট দরকার?' => 'Need support?',
		'সার্ভিস ও প্রাইস দেখুন' => 'See services & prices',
		'সেটআপ, কাস্টমাইজেশন বা কোনো সমস্যায় সরাসরি যোগাযোগ করুন — বাংলায় সাপোর্ট পাবেন।' => 'Contact directly for setup, customization or any issue — support in Bangla.',
		'সেটিংস' => 'Settings',
		'হোস্টিং: ৳১,৫৯৯/বছর থেকে (ফ্রি SSL ও মাইগ্রেশন)' => 'Hosting from ৳1,599/year (free SSL & migration)',
		'ভাষা / Language:' => 'Language:',
		'সেটিংস এক্সপোর্ট / ইমপোর্ট' => 'Settings export / import',
		'এক সাইটের সেটিংস অন্য সাইটে নিতে JSON ফাইল ডাউনলোড করে সেখানে ইমপোর্ট করুন।' => 'Download the JSON file to move settings to another site, then import it there.',
		'সেটিংস ডাউনলোড (JSON)' => 'Download settings (JSON)',
		'ইমপোর্ট করুন' => 'Import',
		'আজকের অর্ডার' => 'Orders today',
		'আজকের COD অর্ডার' => 'COD orders today',
		'আজকের অগ্রিম সংগ্রহ' => 'Advance collected today',
		'ব্লক হওয়া অর্ডার (মোট)' => 'Blocked orders (total)',
		'COD অর্ডার সুরক্ষা, জেলাভিত্তিক ডেলিভারি চার্জ, ফেক অর্ডার ব্লক।' => 'COD order protection, district delivery charges, fake-order blocking.',
		'bKash ও Nagad Send Money পেমেন্ট, TrxID যাচাই।' => 'bKash & Nagad Send Money payments with TrxID verification.',
		'বাংলা PDF ইনভয়েস, পেমেন্ট মেথড ও স্বাক্ষর।' => 'Bangla PDF invoices, payment methods and signature.',
		'%1$s পেমেন্ট যাচাই বাকি। TrxID: %2$s' => '%1$s payment verification pending. TrxID: %2$s',
		'%s দিয়ে পেমেন্ট নিন (Send Money + TrxID যাচাই)।' => 'Accept payments with %s (Send Money + TrxID verification).',
		'BD Payment Gateway' => 'BD Payment Gateway',
		'Edit সেভ করুন' => 'Save edit',
		'Payment Gateway' => 'Payment Gateway',
		'Send Money নম্বর, নির্দেশনা ও TrxID যাচাই সেট করুন।' => 'Set the Send Money number, instructions and TrxID verification.',
		'TrxID দিন — পেমেন্টের পর পাওয়া Transaction ID।' => 'Enter the TrxID — the Transaction ID received after payment.',
		'TrxID:' => 'TrxID:',
		'অ্যাকাউন্ট ধরন' => 'Account type',
		'আংশিক পেমেন্ট' => 'Partial payment',
		'আপনার পেমেন্ট যাচাই করা হচ্ছে।' => 'Your payment is being verified.',
		'এই TrxID ইতিমধ্যে ব্যবহার করা হয়েছে।' => 'This TrxID has already been used.',
		'এই গেটওয়ে চালু করুন' => 'Enable this gateway',
		'এই গেটওয়ে মুছে ফেলবেন?' => 'Delete this gateway?',
		'এই নামে গেটওয়ে ইতিমধ্যে আছে।' => 'A gateway with this name already exists.',
		'কপি করুন' => 'Copy',
		'কাস্টম' => 'Custom',
		'গেটওয়ে আপডেট হয়েছে।' => 'Gateway updated.',
		'গেটওয়ে ফি' => 'Gateway fee',
		'গেটওয়ে ফি (%)' => 'Gateway fee (%)',
		'গেটওয়ে ফি (নির্দিষ্ট ৳)' => 'Gateway fee (fixed ৳)',
		'গেটওয়ে মুছে ফেলা হয়েছে।' => 'Gateway deleted.',
		'গেটওয়ে যোগ করুন' => 'Add gateway',
		'গেটওয়ে যোগ হয়েছে। এখন সেটিংসে নম্বর বসিয়ে চালু করুন।' => 'Gateway added. Now set its number in settings and enable it.',
		'গেটওয়ের নাম' => 'Gateway name',
		'চালু/বন্ধ' => 'Enabled',
		'ডেলিভারি চার্জ %s অগ্রিম পাঠান, বাকি টাকা পণ্য হাতে পেয়ে দিন।' => 'Send the delivery charge %s in advance, pay the rest when you receive the product.',
		'নতুন গেটওয়ে যোগ করুন' => 'Add a new gateway',
		'নম্বর:' => 'Number:',
		'নাম' => 'Name',
		'পরিশোধিত:' => 'Paid:',
		'পার্সোনাল' => 'Personal',
		'পার্সোনাল (Send Money)' => 'Personal (Send Money)',
		'পেমেন্ট TrxID:' => 'Payment TrxID:',
		'পেমেন্ট নম্বর' => 'Payment number',
		'পেমেন্ট যাচাই সম্পন্ন (BD Payment Gateway)।' => 'Payment verified (BD Payment Gateway).',
		'পেমেন্ট যাচাই হয়েছে — Processing করুন' => 'Payment verified — mark Processing',
		'পেমেন্টের পর TrxID (Transaction ID) নিচে দিন:' => 'After paying, enter the TrxID (Transaction ID) below:',
		'প্রতিটি গেটওয়ের নম্বর ও সেটিংস WooCommerce পেমেন্ট সেটিংসে রয়েছে। নিচে নতুন গেটওয়ে (Upay, ব্যাংক, অন্য যেকোনো) যোগ করতে পারবেন — যোগ করলেই চেকআউটে Send Money + TrxID ফ্লোসহ দেখাবে।' => 'Each gateway\'s number and settings live in WooCommerce payment settings. Add new gateways below (Upay, bank, anything) — they appear at checkout with the Send Money + TrxID flow.',
		'প্রেরক নম্বর:' => 'Sender number:',
		'বাকি %s পণ্য হাতে পেয়ে পরিশোধ করুন।' => 'Pay the remaining %s when you receive the product.',
		'বাকি (COD):' => 'Due (COD):',
		'বিবরণ' => 'Description',
		'ব্র্যান্ড রং' => 'Brand colour',
		'মার্চেন্ট' => 'Merchant',
		'মার্চেন্ট (Payment)' => 'Merchant (Payment)',
		'মোট %s পাঠান।' => 'Send a total of %s.',
		'যে নম্বর থেকে পাঠিয়েছেন' => 'Number you sent from',
		'যোগ করার পর কার্ডের "সেটিংস খুলুন"-এ গিয়ে নম্বর বসান ও চালু করুন — তাহলেই চেকআউটে দেখাবে।' => 'After adding, open the card\'s settings, set the number and enable it — then it shows at checkout.',
		'রং' => 'Colour',
		'শিরোনাম' => 'Title',
		'শুধু ডেলিভারি চার্জ অগ্রিম, বাকি COD' => 'Only delivery charge in advance, rest COD',
		'সেটিংস খুলুন' => 'Open settings',
	);
}
add_filter( 'gettext', function ( $translation, $text, $domain ) {
	if ( in_array( $domain, array( 'bd-payment-gateway', 'bd-payment-gateway' ), true ) && 'en' === get_option( 'bdplugins_lang', 'bn' ) ) {
		$map = bdpg_en_map();
		if ( isset( $map[ $text ] ) ) { return $map[ $text ]; }
	}
	return $translation;
}, 10, 3 );

/* ---------- Settings export / import ---------- */
add_action( 'admin_post_bdpg_export_settings', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'bdpg_export' ) ) {
		wp_die( esc_html__( 'অনুমতি নেই।', 'bd-payment-gateway' ) );
	}
	$data = array( 'plugin' => 'bd-payment-gateway', 'exported' => current_time( 'mysql' ), 'options' => array() );
	$data['options']['bdpg_custom_gateways'] = get_option( 'bdpg_custom_gateways' );
	$ids = array( 'bdpg_bkash', 'bdpg_nagad', 'bdpg_rocket' );
	foreach ( bdpg_custom_gateways() as $cg ) { $ids[] = $cg['id']; }
	foreach ( $ids as $gid ) {
		$data['options'][ 'woocommerce_' . $gid . '_settings' ] = get_option( 'woocommerce_' . $gid . '_settings' );
	}
	header( 'Content-Type: application/json' );
	header( 'Content-Disposition: attachment; filename="bd-payment-gateway-settings.json"' );
	echo wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
	exit;
} );

add_action( 'admin_post_bdpg_import_settings', function () {
	if ( ! current_user_can( 'manage_woocommerce' ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'bdpg_import' ) ) {
		wp_die( esc_html__( 'অনুমতি নেই।', 'bd-payment-gateway' ) );
	}
	$back = wp_get_referer() ? wp_get_referer() : admin_url();
	// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- uploaded JSON settings file, validated below.
	if ( empty( $_FILES['bdpg_import_file']['tmp_name'] ) ) {
		wp_safe_redirect( add_query_arg( 'bdpg_import', 'nofile', $back ) );
		exit;
	}
	$raw = file_get_contents( sanitize_text_field( wp_unslash( $_FILES['bdpg_import_file']['tmp_name'] ) ) );
	// phpcs:enable
	$data = json_decode( $raw, true );
	if ( ! is_array( $data ) || empty( $data['options'] ) || ( $data['plugin'] ?? '' ) !== 'bd-payment-gateway' ) {
		wp_safe_redirect( add_query_arg( 'bdpg_import', 'invalid', $back ) );
		exit;
	}
	foreach ( $data['options'] as $key => $value ) {
		update_option( sanitize_key( $key ), $value );
	}
	wp_safe_redirect( add_query_arg( 'bdpg_import', 'done', $back ) );
	exit;
} );

function bdpg_export_import_box() {
	?>
	<div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:18px;margin-top:22px;max-width:820px;">
		<h2 style="margin-top:0;"><?php esc_html_e( 'সেটিংস এক্সপোর্ট / ইমপোর্ট', 'bd-payment-gateway' ); ?></h2>
		<p><?php esc_html_e( 'এক সাইটের সেটিংস অন্য সাইটে নিতে JSON ফাইল ডাউনলোড করে সেখানে ইমপোর্ট করুন।', 'bd-payment-gateway' ); ?></p>
		<p><a class="button" href="<?php echo esc_url( admin_url( 'admin-post.php?action=bdpg_export_settings&_wpnonce=' . wp_create_nonce( 'bdpg_export' ) ) ); ?>"><?php esc_html_e( 'সেটিংস ডাউনলোড (JSON)', 'bd-payment-gateway' ); ?></a></p>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="bdpg_import_settings">
			<?php wp_nonce_field( 'bdpg_import' ); ?>
			<input type="file" name="bdpg_import_file" accept=".json,application/json" required>
			<button type="submit" class="button button-primary"><?php esc_html_e( 'ইমপোর্ট করুন', 'bd-payment-gateway' ); ?></button>
		</form>
	</div>
	<?php
}
