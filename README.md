# AXS Checkout for WooCommerce

#Simplified Online Payments for Merchants

Easily accept secure online payments with the AXS Checkout plugin for WooCommerce. Whether you're selling products or services, AXS Checkout lets you get paid via payment links or a customizable checkout page.

## Key Features

- All sensitive data is encrypted using JWE (JSON Web Encryption)
- Test mode available for development and testing
- Seamless integration with no coding required

## Requirements

- PHP 8.2 or higher (tested on 8.2, 8.3, 8.4 and 8.5)
- WordPress 6.5 or higher
- WooCommerce 8.2 or higher (tested up to 11.4)

The plugin is compatible with WooCommerce High-Performance Order Storage (HPOS), and works with
either the legacy or the high-performance order tables.


## Prerequisites

Before installing the plugin, you’ll need your AXS Checkout credentials.

1. **Log in** to the [AXS Merchant Portal](https://merchant.axsasia.com).

![pre-img](https://axs.com.sg/wp-content/uploads/2025/10/woo_plugin_1.webp "pre-1")

2. Go to the **Developer** section.

3. If you haven't created credentials yet, click **Create Application Credential** and enter your Application Name for your reference.

![pre-img](https://axs.com.sg/wp-content/uploads/2025/10/woo_plugin_2.webp "pre-2")

4. Save your:
    - **Client ID**
    - **Secret Key**

![pre-img](https://axs.com.sg/wp-content/uploads/2025/10/woo_plugin_3.webp "pre-3")

5. Navigate to **AXS Checkout → Manage Payment Link** and copy the **Payment Link**.

![pre-img](https://axs.com.sg/wp-content/uploads/2025/10/woo_plugin_4.jpg "pre-4")

You will need these details when configuring the plugin.

## Installation

1. **Download** the latest plugin version from [GitHub Releases](https://github.com/AXS-Asia/AXS-Checkout-for-WooCommerce/releases).

2. Log in to your **WordPress admin dashboard**.

![pre-img](https://axs.com.sg/wp-content/uploads/2025/10/woo_plugin_9.webp "pre-9")

3. Go to **Plugins > Add New**.

![pre-img](https://axs.com.sg/wp-content/uploads/2025/10/woo_plugin_10.webp "pre-10")

4. Click **Upload Plugin**, select the file you just downloaded, and click **Install Now**.

![pre-img](https://axs.com.sg/wp-content/uploads/2025/10/woo_plugin_5.webp "pre-5")

5. Once installation is complete, click **Activate**.

![pre-img](https://axs.com.sg/wp-content/uploads/2025/10/woo_plugin_6.webp "pre-6")

## Configuration

1. Go to **WooCommerce > Settings > Payments**.

![pre-img](https://axs.com.sg/wp-content/uploads/2025/10/woo_plugin_7.webp "pre-7")

Once configured, customers will be able to pay using AXS Checkout during the checkout process that supports various payment methods.

![pre-img](https://axs.com.sg/wp-content/uploads/2025/10/woo_plugin_8.webp "pre-8")

4. Choose your mode:
    - **Live Mode:** Check this box *only* if you’re using real production credentials.
    - **Test Mode:** Leave this box unchecked if you’re using sandbox/test credentials.

5. Click **Save Changes**.


## 🎉 You’re All Set!

Your WooCommerce store is now ready to accept payments using AXS Checkout. Whether you're testing or going live, we’ve got you covered.

## How payments are confirmed

When a customer pays, AXS sends a payment notification to your site at `/wc-api/axs_checkout`, and the order is marked paid straight away. This is the normal route.

Since version 1.3.0 the plugin also has a backup: if the notification has not arrived, it asks AXS directly whether the order was paid (AXS's Transaction Query API). It does this:

- when the customer returns to your site after paying (the order-received page),
- just before WooCommerce cancels an unpaid order at the end of its stock-hold time limit,
- 15 minutes, 2 hours and 24 hours after checkout, for orders still unpaid,
- when you choose **Check payment with AXS** from the **Order actions** list on the order screen.

The backup check only ever marks an order paid, or places it **On hold** for you to review (for example if the amount AXS reports does not match the order). It never fails or cancels an order. Orders confirmed this way carry an order note saying so. An order that WooCommerce cancelled at its time limit is restored if the customer pays afterwards; an order you cancelled yourself is not changed.

No setup is needed: the check uses the same Payment Link, Client ID and Secret as checkout.

## Troubleshooting: paid at AXS, but pending or cancelled in WooCommerce

This means AXS's payment notifications are not reaching your site. The most common cause is a firewall or security module on the web server (for example Mod_Security) rejecting AXS's requests, often with an HTTP **406** or **403** error.

- If it keeps happening, the plugin shows a warning in your WordPress admin: *"AXS's payment notifications aren't reaching this site."*
- Ask your web host to allow requests to `/wc-api/axs_checkout` through their firewall. Excluding that one address from the blocking rule is enough; the rest of the site can stay protected.
- To fix an affected order, open it and choose **Check payment with AXS** from **Order actions**. Do this soon after the payment: AXS may no longer return payments that are more than about a day old. For an older order, check the AXS merchant portal instead.
- Logs are under **WooCommerce → Status → Logs** (source `axs-checkout`).

## Refunds & Voids

Refunds are issued from the WooCommerce order screen (**Order → Refund → Refund via AXS Checkout**). The plugin automatically picks the correct AXS operation and shows which one applies in a notice in the refund panel, just below the **Refund amount** and **Reason for refund** fields:

- **Same day as payment (Singapore time):** a **full** refund is processed as an AXS **Void**. Partial refunds are not possible on the payment day — they become available from the next day.
- **After the payment day:** processed as an AXS **Refund**. Full and partial refunds are supported, up to 180 days after payment. Multiple partial refunds are allowed up to the original amount.
- **QR payments (PayNow, Alipay, WeChat Pay):** AXS does not support void/refund for QR payments, so the "Refund via AXS Checkout" option is not offered for these orders. Use WooCommerce's **Refund manually** to record the refund and reimburse the customer outside AXS. Developers can adjust which payment schemes are treated as QR via the `axs_checkout_qr_schemes` filter.

The payment scheme reported by AXS (e.g. `VISA`, `MASTERCARD`, `PAYNOW`) is stored on the order in the `_axs_payment_scheme` meta field.

## Logging

The plugin logs through WooCommerce's logger. View entries under **WooCommerce → Status → Logs**, choosing the log source `axs-checkout`. Files are stored in `wp-content/uploads/wc-logs/`, which WooCommerce protects from public access.

### Upgrading from 1.2.4 or earlier — remove the old log directory

Versions up to 1.2.4 wrote logs to `wp-content/axs-logs/`. That directory has no access protection, so on many servers its files could be downloaded by anyone who knew or guessed the URL. Version 1.2.5 no longer writes there.

**After updating, delete the `wp-content/axs-logs/` directory** (via SFTP or your host's file manager). The plugin does not delete it automatically, so that you can review the contents first. If any log files were readable on your server, treat the values inside them as exposed.

## Terms & Conditions

By downloading and using this plugin, you agree to the [AXS Checkout WooCommerce Terms & Conditions](https://axs.com.sg/checkout-woocommerce-tnc).