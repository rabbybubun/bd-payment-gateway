<?php
/**
 * Plugin Name:       BD Payment Gateway – bKash, Nagad, Rocket for WooCommerce
 * Plugin URI:        https://smrabby.com
 * Description:       Accept bKash, Nagad and Rocket payments in WooCommerce with Bangla instructions, QR code, TrxID verification, partial (advance + COD) payments and gateway fees.
 * Version:           1.0.0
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

define( 'BDPG_VERSION', '1.0.0' );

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

add_filter( 'woocommerce_payment_gateways', function ( $gateways ) {
	$gateways[] = 'BDPG_Gateway_Bkash';
	$gateways[] = 'BDPG_Gateway_Nagad';
	$gateways[] = 'BDPG_Gateway_Rocket';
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
} );

/* Gateway fee */
add_action( 'woocommerce_cart_calculate_fees', function () {
	if ( is_admin() && ! wp_doing_ajax() ) {
		return;
	}
	$chosen = WC()->session ? WC()->session->get( 'chosen_payment_method' ) : '';
	if ( ! in_array( $chosen, array( 'bdpg_bkash', 'bdpg_nagad', 'bdpg_rocket' ), true ) ) {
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
	foreach ( array( 'bdpg_bkash', 'bdpg_nagad', 'bdpg_rocket' ) as $gid ) {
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
