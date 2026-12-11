<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
delete_option( 'woocommerce_bdpg_bkash_settings' );
delete_option( 'woocommerce_bdpg_nagad_settings' );
delete_option( 'woocommerce_bdpg_rocket_settings' );
