=== PayPlug for WooCommerce (Official) ===
Contributors: PayPlug
Tags: payplug, woocommerce, gateway, payment, credit card, carte de crédit, carte bancaire, paiement, one click, paiement en ligne, AmEx, Apple Pay, Bancontact, Satispay, MyBank, iDEAL, Wero, Bizum, Oney, Scalapay
Requires at least: 5.0
Tested up to: 6.9.4
Requires PHP: 7.4
Stable tag: 3.3.0
VueJs Payplug UI lib tag: 3.3.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

PayPlug is a French payment solution allowing small and medium e-commerce companies to accept online payments from Visa, MasterCard and CB cards.

== Description ==

**What PayPlug does for merchants**

PayPlug primary goal is to give you the tools you need to sell to your clients, wherever they are.

* Simple set up and management

* Safety

* Optimized conversion

* Support


**Our main features**

= Accept payments =

* Fastest set up on the market, with no technical skills required

* Plugin developed by PayPlug, configurable with just a few clicks

* Reception of online credit card payments from CB, Visa, Mastercard, without needing an extra merchant account


= Boost your sales =

* Customizable payment page, optimized for mobile devices, integrated or redirected

* One-click payment with secure card information storage

* Installment payments with Oney. Main benefits: immediately receive the complete amount of the order to enjoy a serene cash flow; Potential frauds and unpaid transactions will be managed by Oney


= Monitor your performances =

* Transaction history and accounting records with one click, using the management interface

* Personalized support, in your preferred language

Do you want to know more about our features? Visit <https://www.payplug.com/online-payment>



**PayPlug in general**

PayPlug is a French omnichannel payment solution dedicated to merchants. It allows you to accept credit card payments both online and in-store.

* 10 000 merchants trust PayPlug for their payments

* 800 partners recommend us daily

PayPlug offers several plans to suit your needs and business requirements. **No set-up fees and no commitment;** you can change your offer whenever you want. More details: <https://www.payplug.com/pricing>


== Installation ==

1. Sign up for free on PayPlug: <https://portal.payplug.com/signup>
2. Install the plugin on WordPress
3. Activate the plugin in Plugins > Installed Plugins
4. In Plugins > Installed Plugins > PayPlug for WooCommerce (Official) settings, log in with your PayPlug credentials
5. In Settings, check that  PayPlug is enabled, chose your payment settings and save changes

== Screenshots ==

1. Settings
2. Display on a WordPress website

== Changelog ==
= 3.3.0 =
* Feat: Serve the Apple Pay domain verification file from the plugin when the PayPlug account has Apple Pay, for sites at the root of their domain, with nothing to upload, plus a status block with a Resync button in the Apple Pay settings and the wp payplug apple-pay resync command
* Feat: Remove the Apple Pay domain verification file published by the plugin, and its synchronisation status, when Apple Pay is disabled in the settings; while Apple Pay stays disabled, the Resync button and the wp payplug apple-pay resync command no longer download it; the file is downloaded again on the next back-office visit once Apple Pay is enabled again
* Feat: Show the Scalapay installment widget (v5) on the product, cart and checkout pages, with the merchant token taken from the PayPlug account and an on/off setting per page (not shown on the order payment page)
* Fix: Hide cards saved in euro at checkout when the shop currency is not EUR, as they can only be charged in EUR
* Fix: Remove debug console logs from the integrated payment form and show an error message when the payment cannot be created
* Fix: Show the payment failure reason instead of a generic error and clear the card fields when an integrated payment fails on the checkout block
* Fix: The "Payment methods" tab is now always shown in My Account, whatever the cart total (empty, below the minimum or above the maximum of the card payment)
* Fix: After paying with UHF and 3D Secure with "Save my credit card" ticked, the card is now saved and offered in My account > Payment methods and at the next checkout
* Fix: Load the Blocks checkout scripts of the PayPlug payment methods with their WordPress dependencies and a version that changes with each build, so that browsers and caches pick up updated scripts
* Fix: Allow the shopper to switch the brand of a co-badged card (for example from CB to Visa) in the integrated payment form
* Feat: Bancontact, iDEAL, MyBank, Satispay, Wero, Bizum and Scalapay are only displayed when the cart amount and the billing country are allowed by the PayPlug account, on the classic and the blocks checkout
* Feat: merchants can narrow the cart amount range and the billing countries of each of these payment methods in the PayPlug settings
* Change: these payment methods are hidden when no billing country is known, when the cart is not in EUR, and until their limits have been fetched from the PayPlug account (login, opening or saving the PayPlug settings, plugin update); Scalapay no longer uses built-in amount limits
* Fix: Send the customer's phone number with the payment when the billing address is in a French overseas territory and the number is a metropolitan one or belongs to another overseas territory
* Change: Oney and Bizum only accept a phone number from the billing country, or a metropolitan number for a French overseas address: Oney refuses the payment with any other mobile number, Bizum sends the payment without it

= 3.2.0 =
* Fix: integrated payment on the classic checkout now shows the error and keeps the customer on the checkout when 3D Secure is declined, instead of redirecting to the order confirmation page
* Fix: integrated payment on the classic checkout now always shows an error message when the payment cannot be confirmed, instead of an empty notice
* Fix: when an integrated card payment fails on the checkout, the order note now gives the Payplug payment ID and the failure reason (for example 3D Secure declined) instead of "Order cancelled by customer."
* Feat: Add Unified Hosted Fields (UHF) card payment, with back-office configuration, on classic and Blocks checkout
* Feat: Allow customers to save and reuse their card with UHF
* Feat: Support 3D Secure confirmation by webhook for UHF payments
* Feat: Support refunds for UHF orders
* Refactor: Connect the plugin to Unified Plugin Core (UPC) for authentication, payment creation and amount/phone conversion
* Fix: Send amounts in the minor units of the order currency, so zero-decimal currencies such as JPY are no longer multiplied by 100
* Fix: Hide Apple Pay on non-EUR shops and reject non-EUR orders on EUR-only payment methods
* Fix: Refuse the CB (Carte Bancaire) brand for UHF card payments on non-EUR carts
* Fix: On non-EUR shops, only offer the OAuth2 login in the back office and invite merchants connected with the classic login to reconnect with OAuth2
* Fix: Do not require the UHF identifier when the merchant is not connected with OAuth2 for the current mode, and only offer UHF card payment at checkout once OAuth2 and the UHF identifier are both set up
* Fix: Log the merchant out instead of crashing the site when no PayPlug token can be found or refreshed for the current mode
* Fix: Show the PayPlug payment details of UHF orders on the order page, in the order currency, with the status following refunds
* Fix: Back-office card payment options: the "Advanced (beta) Hosted Fields" label no longer overflows its box or overlaps the selection check mark
* Fix: Hide the Oney badge on the product and cart pages on non-EUR shops
* Fix: Do not show a PHP warning on the Blocks checkout to logged-in customers who saved a card with UHF
* Fix: Paying again with UHF after a declined 3D Secure now succeeds and confirms the order as soon as the customer is back from 3D Secure, and a long or encoded checkout or order-pay URL no longer makes a UHF card payment fail
* Fix: Scalapay is now shown at checkout as "Pay with Scalapay" ("Payez avec Scalapay" in French), without any mention of 3x/4x instalments
* Fix: After paying with UHF and 3D Secure, for example paying again after a declined 3D Secure, the order confirmation page now shows the order as received on the first display, instead of "Order failed" with a button to pay again

= 3.1.1 =
* Fix: remove PHP warnings in the back office when Scalapay is activated
* Fix: fix order lookup in check_payment for integrated payment
* Fix: secure the OAuth setup callback and the PayPlug REST routes (capability check, nonce, POST only)
* Change: PayPlug settings now require the WooCommerce manage_woocommerce capability (editors lose access, shop managers gain it, GET on payplug_api routes is removed)
* Fix: Apple Pay and integrated/popup card AJAX endpoints now check that the order belongs to the current customer
* Fix: order-pay Apple Pay and card payment creation refuse orders that no longer need payment
* Fix: Apple Pay payment update charges the order total instead of the amount sent by the browser, and cancelling the Apple Pay sheet only deletes orders created by the Apple Pay cart button

= 3.1.0 =
* Feat: Replace internal Oney simulator with the official Oney widget on product page, cart and checkout
* Fix Oney Availability in BO Payments section
* Feat: allow merchant to overload min/Max scalapay values

= 3.0.0 =
* UPGRADE: Upgrading module with minimal PHP 7.4 version
* Fix: Fix order not available on admin order page
* Fix: Fix display of all PPRO payment methods on reorder page
* Fix: Fix multiple calls on same request using Apple Pay
* Feat: Display clear message when attempting to log in legacy with a multi-company account
* Fix: Disappearance of the Apple Pay payment method from the cart page
* Fix: Fix product duplication at the time of payment during a WC Subscription renewal
* Fix: Fix payment method CB remains active on the checkout even after disabling the PayPlug module
* Fix: Fix repay an order with Apple Pay is KO
* Adding MCP tool to create a paymentLink

= 2.18.0 =
* Fix: OAuth collision with other plugins
 * Fix: Apple Pay with virtual products
 * Fix: Oney infinite loop on cart recalculation
 * Fix: Apple Pay undefined HTTP_HOST warning in WP-Cron context
 * Fix : deprecated Jquery callbacks

= 2.17.3 =
* Changing translations for Scalapay

= 2.17.2 =
* Various improvements

= 2.17.1 =
* Patch: Fix for Payplug plugin upgrade disconnecting

= 2.17.0 =
* New feature: Add Scalapay payment method

= 2.16.1 =
* patch assets generation

= 2.16.0 =
* New feature: Add Wero payment method
* New feature: Add Bizum payment method
* Bug Fixes
* Tested up to WordPress 6.9.4
* Tested up to WooCommerce 10.6.1

= 2.15.1 =
* Bug Fixes
* Tested up to WordPress 6.9
* Tested up to WooCommerce 10.4.3

= 2.15.0 =
* New feature: ApplePay on product page
* Bug fix and improvements on ApplePay cart page
* Tested up to WordPress 6.8.3
* Tested up to WooCommerce 10.3.4

= 2.14.1 =
* Bug Fixes and Improvements
* Tested up to WordPress 6.8.2
* Tested up to WooCommerce 10.2.2

= 2.14.0 =
* New feature: OAuth2 login feature added
* Tested up to WordPress 6.8.1
* Tested up to WooCommerce 9.9.5

= 2.13.0 =
* New feature: Apple Pay Desktop
* Tested up to WooCommerce 9.9.3
* Tested up to WordPress 6.8.1

= 2.12.3 =
Fix: Module visibility issue after WooCommerce update
Tested up to WooCommerce 9.8.3
Tested up to WordPress 6.8.1

= 2.12.2 =
* Fix: HPOS refunds from payplug IPN
* Tested up to WooCommerce 9.7.0
* Tested up to WordPress 6.7.2

= 2.12.1 =
* New improvements & fixes
* Tested up to WooCommerce 9.7.0
* Tested up to WordPress 6.7.2

= 2.12.0 =
* New feature: Added compatibility with WooCommerce Subscriptions for recurring payments.
* Performance improvements and optimizations.
* Tested up to: WooCommerce 9.6.0
* Tested up to: WordPress 6.7.1

= 2.11.1 =
* Added Oney logo on blocks on cart.
* Improved Bedrock structure compatibility.
* Various improvements
* Tested up to: WooCommerce 9.5.2
* Tested up to: WordPress 6.7.1

= 2.11.0 =
* New feature: Apple Pay as an express payment method on cart block.
* Performance improvements and optimizations.
* Tested up to: WooCommerce 9.4.3
* Tested up to: WordPress 6.7.1

= 2.10.1 =
* Updated CB logos and images.
* Removed SOFORT as a payment option.
* Minor fixes and improvements
* Tested up to: WooCommerce 9.3.3
* Tested up to: WordPress 6.6.2

= 2.10.0 =
* OneClick Payment Support on Blocks
* Various Bug Fixes and Performance Improvements
* Tested up to: WooCommerce 9.3.3
* Tested up to: WordPress 6.6.2

= 2.9.1 =
* Hot Fix: Avoid calls to the Get Account endpoint with empty values
* Tested up to: WooCommerce 9.3.3
* Tested up to: WordPress 6.6.2

= 2.9.0 =
* New feature: Added WooCommerce Blocks compatibility on checkout page
* New fixes: General performance improvements and stability enhancements.
* Tested up to: WooCommerce 9.3.3
* Tested up to: WordPress 6.6.2

= 2.8.2 =
* New fix
* Tested up to Woocommerce 9.1.4
* Tested up to Wordpress 6.6.1

= 2.8.1 =
* New fix
* Tested up to Woocommerce 9.1.4
* Tested up to Wordpress 6.6.1

= 2.8.0 =
* New feature: ApplePay On Cart
* Tested up to Woocommerce 9.0.2
* Tested up to Wordpress 6.5.5

= 2.7.4
* Minor fixes
* Tested up to Woocommerce 8.5.1
* Tested up to Wordpress 6.5.0

= 2.7.3
* Minor fixes
* Tested up to Woocommerce 8.6.0
* Tested up to Wordpress 6.4.2

= 2.7.2 =
* Minor fixes
* Tested up to Woocommerce 8.5.1
* Tested up to Wordpress 6.4.2

= 2.7.1 =
* Minor fixes
* Tested up to Woocommerce 8.5.1
* Tested up to Wordpress 6.4.2

= 2.7.0 =
* Minor fixes
* Compatibility with HPOS
* Tested up to Woocommerce 8.4.0
* Tested up to Wordpress 6.4.2

= 2.6.8 =
* Minor fix
* Tested up to Woocommerce 8.3.1
* Tested up to Wordpress 6.4.2

= 2.6.7 =
* Minor fix
* Tested up to Woocommerce 8.3.1
* Tested up to Wordpress 6.4.1

= 2.6.6 =
* Minor fixes
* Tested up to Woocommerce 8.2.2
* Tested up to Wordpress 6.4.1

= 2.6.5 =
* Minor fixes
* Tested up to Woocommerce 8.2.1
* Tested up to Wordpress 6.3.1

= 2.6.4 =
* Minor fixes and UI improvements
* Tested up to Woocommerce 8.2.1
* Tested up to Wordpress 6.3.1

= 2.6.3 =
* Minor fixes and improvements
* Tested up to Woocommerce 8.1.1
* Tested up to Wordpress 6.3.1

= 2.6.2 =
* Minor fixes and improvements
* Tested up to Woocommerce 8.0.3
* Tested up to Wordpress 6.3.1

= 2.6.1 =
* Minor fixes and improvements
* Tested up to Woocommerce 7.9.0
* Tested up to Wordpress 6.2.2

= 2.6.0 =
* New local payment methods: Giropay, Satispay, MyBank, iDEAL, SOFORT
* Minor fixes & improvements
* Tested up to Woocommerce 7.8
* Tested up to Wordpress 6.2.2

= 2.5.3 =
* Minor bug fixes to avoid double IPNs
* Tested up to WooCommerce 7.7.0
* Tested up to Wordpress 6.2.2

= 2.5.2 =
* Minor bug fix
* Tested up to Woocommerce 7.7.0
* Tested up to Wordpress 6.2

= 2.5.1 =
* Minor bug fix
* Tested up to Woocommerce 7.7.0
* Tested up to Wordpress 6.2

= 2.5.0 =
* New feature: Amex with Pop up mode
* Bug fixes: double IPN
* Tested up to Woocommerce 7.7.0
* Tested up to Wordpress 6.2

= 2.4.1 =
* Integrated Payment Live feature
* Tested up to Woocommerce 7.7.0
* Tested up to Wordpress 6.2.0

= 2.4.0 =
* New feature: Integrated Payment within the checkout
* Minor fixes and graphic improvements
* Tested up to Woocommerce 7.5.1
* Tested up to Wordpress 6.1.1

= 2.3.0 =
* Minor bug fixes
* Tested up to Woocommerce 7.5.1
* Tested up to Wordpress 6.1.1

= 2.2.1 =
* Minor fixes
* Tested up to Woocommerce 7.3.0
* Tested up to Wordpress 6.1.1

= 2.2.0 =
* Payplug rebranding on the back-office
* Minor fixes and improvements
* Tested up to Woocommerce 7.3.0
* Tested up to Wordpress 6.1.1

= 2.1.2 =
* Minor fixes
* Tested up to Woocommerce 7.3.0
* Tested up to Wordpress 6.1.1

= 2.1.1 =
* Minor fixes and graphic improvements
* Tested up to Woocommerce 7.1.0
* Tested up to Wordpress 6.1.1

= 2.1.0 =
* Minor improvement and bug fixes
* Tested up to Woocommerce 7.1.0
* Tested up to Wordpress 6.1.1

= 2.0.1 =
* WooCommerce Save button minor fix

= 2.0.0 =
* BO redesign
* Version 1.0.0 of the Payplug VueJS library
* Tested up to Woocommerce 7.1.0
* Tested up to Wordpress 6.1.0

= 1.10.1 =
* Order notes and logs duplication fix

= 1.10.0 =
* American Express
* Tested up to Woocommerce 7.0.0
* Tested up to Wordpress 6.0.2

= 1.9.4 =
* Fix for the Apple Pay payment method activation
* Minor fixes
* Tested up to Woocommerce 7.0.0
* Tested up to Wordpress 6.0.2

= 1.9.3 =
* Minor fixes for full support php7
* Tested up to Woocommerce 6.8.0
* Tested up to Wordpress 6.0.1

= 1.9.2 =
* WP version updates
* Tested up to Woocommerce 6.8.0
* Tested up to Wordpress 6.0.1

= 1.9.1 =
* IPN minor fix
* Tested up to Woocommerce 6.8.0
* Tested up to Wordpress 6.0.1

= 1.9.0 =
* Apple Pay (beta)
* Tested up to Woocommerce 6.7.0
* Tested up to Wordpress 6.0.1

= 1.8.2 =
* Minor fixes (Specifications of payment gateway logs and fail safe on the return url)
* Tested up to Woocommerce 6.6.1
* Tested up to Wordpress 6

= 1.8.1 =
* Paylater Improvements
* Bancontact Improvements
* Minor fixes
* Tested up to Woocommerce 6.6.1
* Tested up to Wordpress 6

= 1.8.0 =
* Bancontact (beta)
* Translations change for Oney Italy
* Tested up to Woocommerce 6.5.1
* Tested up to Wordpress 6

= 1.7.2 =
* Minor fixes
* Tested up to Woocommerce 6.4
* Tested up to Wordpress 5.9

= 1.7.1 =
* Updating IT translation
* Tested up to Woocommerce 6.4
* Tested up to Wordpress 5.9

= 1.7.0 =
* Oney Threshold
* Minor fixes
* Tested up to Woocommerce 6.4
* Tested up to Wordpress 5.9

= 1.6.0 =
* Tested up to Woocommerce 5.9
* Tested up to Wordpress 5.9
* Minor fixes

= 1.5.0 =
* Oney without fees support
* Update npm dependencies
* Tested up to Woocommerce 5.9
* Tested up to Wordpress 5.9
* Minor fixes

= 1.4.0 =
* Update translation rules for Oney Marketing animation
* Compatibility with php 8.0
* Tested up to Woocommerce 5.9
* Tested up to Wordpress 5.9
* Minor fixes

= 1.3.0 =
* Minor fixes
* Always display explanation of each PayPlug features in BO

= 1.2.11 =
* Minor fixes
* Remove Oney legal notices validation from PayPlug configuration in Woocommerce backoffice

= 1.2.10 =
* Minor fixes

= 1.2.9 =
* Minor fixes
* Tested up to Wordpress 5.8

= 1.2.8 =
* Minor fixes
* Update npm dependencies

= 1.2.7 =
* Minor fixes
* Update npm dev-dependencies

= 1.2.6 =
* Tested up to Woocommerce 5.3.0

= 1.2.5 =
* Optimization and minor fixes

= 1.2.4 =
* Minor fixes
* Tested up to Woocommerce 5.2.2

= 1.2.3 =
* Minor fixes
* Tested up to Wordpress 5.7
* Tested up to Woocommerce 5.1.0

= 1.2.2 =
* Tested up to Wordpress 5.6

= 1.2.1 =
* Rollback to Release 1.1.0

= 1.2.0 =
* Guaranteed installment payments by Oney

= 1.1.0 =
* One click payments with 3D Secure validation to be compatible with new DSP2 requirements

= 1.0.22 =
* Update dependencies
* Tested up to WordPress 5.4
* Tested up to Woocommerce 4.0

= 1.0.21 =
* The customer's phone number is now only forwarded to the bank networks if its format complies with the E.164 standard.
* An incorrect phone number will not block the transaction

= 1.0.20 =
* PSD 2 compatibility
* Tested up to Woocommerce 3.7

= 1.0.18 =
* Fix on cancelled orders with successful payment : allow PayPlug notification responses for cancelled orders
* Fix on  miscreated orders : loading of the PayPlug form.js latest version from the plugin. With the latest version of form.js, the plugin does not have to wait for url_return redirection (5sec) to create payment within WooCommerce
* Update devDependencies

= 1.0.17 =
* Fix special characters in password for the PayPlug login
* Update screens according to the new graphic charter
* Upgrade LIVE keys retrieve when switching form TEST to LIVE mode, once PayPlug account has been activated (Password request pop-in)
* Tested up to Woocommerce 3.6

= 1.0.15 =
* Fix notification processing
* Add new settings (Payment Gateway): Title and description

= 1.0.14 =
* Fix message for Payment Method in the order confirmation email
* Fix payment scheme logo size on checkout step
* Fix lightbox access error
* Upgrade payment scheme logos on checkout step
* Specific payment scheme logos for Italian visitors (PostePay instead of CB) on checkout step

= 1.0.12 =
* Security fix in dependencies
* Fix typos in translations

= 1.0.11 =
* Fix wrong message on the payment page

= 1.0.10 =
* Fix stored credit cards display

= 1.0.7 =
* Fix translations

= 1.0.0 =
* Initial release

= 0.1.2 =
* Beta version

== Upgrade Notice ==

= 1.0.0 =
* Translation in English and Italian
* Interface improvement
* Display fix

= 0.1.2 =
* Beta version
