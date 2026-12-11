=== BD Payment Gateway – bKash, Nagad, Rocket for WooCommerce ===
Contributors: smrabby
Tags: woocommerce, bkash, nagad, rocket, payment gateway
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.5
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept bKash, Nagad and Rocket payments in WooCommerce with Bangla instructions, QR code, TrxID verification and partial (advance + COD) payments.

== Description ==

BD Payment Gateway adds bKash, Nagad and Rocket as WooCommerce payment methods, designed for Bangladeshi shops that take mobile-banking payments without a merchant API.

**Features**
* Three separate gateways: bKash, Nagad, Rocket (personal or merchant numbers)
* Bangla payment instructions with a one-tap copy button for the number
* QR code for the payment number
* TrxID + sender-number collection at checkout
* Duplicate-TrxID blocking
* Partial payment mode: customer pays only the delivery charge in advance, the rest on delivery (COD)
* Optional gateway fee (percentage and/or fixed)
* Orders go On-Hold until you verify; one-click "payment verified" order action
* Payment instructions repeated on the thank-you page
* Block checkout support

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` or install via the Plugins screen.
2. Activate BD Payment Gateway (WooCommerce must be active).
3. Go to WooCommerce → Settings → Payments and configure each gateway with your number.

== Frequently Asked Questions ==

= Do I need a merchant account? =
No. Personal numbers work with Send Money; merchant numbers work with Payment.

= How do I verify payments? =
Each order shows the TrxID and sender number. Check your mobile-banking statement, then use the "payment verified" order action to move it to Processing.

= What is partial payment? =
The customer pays only the delivery charge in advance by mobile banking and pays the rest in cash on delivery. The due amount is shown on the order and thank-you page.

== Screenshots ==

1. Checkout with bKash instructions and QR code
2. Gateway settings
3. Order page with TrxID verification

== Changelog ==

= 1.3.5 =
* Admin menu order polish (COD, Gateway, Invoice).

= 1.3.4 =
* Fixed shared BD Plugins admin menu so all submenus appear when multiple BD plugins are active.

= 1.3.3 =
* Distinct Plugin URI for WordPress.org submission.

= 1.3.2 =
* WordPress.org submission polish: text domain and output escaping fixes.

= 1.3.1 =
* English translations completed for the settings export/import box.

= 1.3.0 =
* Settings export/import (JSON); EN/BN language toggle; Overview analytics and language switcher.

= 1.2.5 =
* Block checkout script now registers every gateway (built-in and custom) from the live gateway list.

= 1.2.4 =
* Custom gateways now register for block checkout like the built-in ones.

= 1.2.3 =
* Overview plugin cards now show each plugin's own logo.

= 1.2.2 =
* Overview: inactive suite plugins can be activated, and missing ones installed/downloaded, directly from the Overview cards. Overview works with any single suite plugin active.

= 1.2.1 =
* Overview cards redesigned (gradient support card, service checklist, developer stats).

= 1.2.0 =
* Add unlimited custom gateways (Upay, bank, any brand) from the BD Plugins → Payment Gateway page: each becomes a real WooCommerce gateway with the Send Money + TrxID flow, editable name/colour, deletable. Rocket card now listed too.

= 1.1.1 =
* Overview page now includes support, services and developer cards.

= 1.1.0 =
* Added under the new shared "BD Plugins" admin menu with a gateway settings hub page.

= 1.0.0 =
* Initial release
