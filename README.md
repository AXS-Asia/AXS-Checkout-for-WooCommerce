# AXS Checkout for WooCommerce

#Simplified Online Payments for Merchants

Easily accept secure online payments with the AXS Checkout plugin for WooCommerce. Whether you're selling products or services, AXS Checkout lets you get paid via payment links or a customizable checkout page.

## Key Features

- All sensitive data is encrypted using JWE (JSON Web Encryption)
- Test mode available for development and testing
- Seamless integration with no coding required

## Requirements

- PHP 8.2 or higher (tested on 8.2, 8.3 and 8.4)
- WordPress 6.5 or higher
- WooCommerce 8.2 or higher (tested up to 11.0)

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

## Refunds & Voids

Refunds are issued from the WooCommerce order screen (**Order → Refund → Refund via AXS Checkout**). The plugin automatically picks the correct AXS operation and shows which one applies in a notice in the refund panel, just below the **Refund amount** and **Reason for refund** fields:

- **Same day as payment (Singapore time):** a **full** refund is processed as an AXS **Void**. Partial refunds are not possible on the payment day — they become available from the next day.
- **After the payment day:** processed as an AXS **Refund**. Full and partial refunds are supported, up to 30 days after payment. Multiple partial refunds are allowed up to the original amount.
- **QR payments (PayNow, Alipay, WeChat Pay):** AXS does not support void/refund for QR payments, so the "Refund via AXS Checkout" option is not offered for these orders. Use WooCommerce's **Refund manually** to record the refund and reimburse the customer outside AXS. Developers can adjust which payment schemes are treated as QR via the `axs_checkout_qr_schemes` filter.

The payment scheme reported by AXS (e.g. `VISA`, `MASTERCARD`, `PAYNOW`) is stored on the order in the `_axs_payment_scheme` meta field.

## Logging

The plugin logs through WooCommerce's logger. View entries under **WooCommerce → Status → Logs**, choosing the log source `axs-checkout`. Files are stored in `wp-content/uploads/wc-logs/`, which WooCommerce protects from public access.

### Upgrading from 1.2.4 or earlier — remove the old log directory

Versions up to 1.2.4 wrote logs to `wp-content/axs-logs/`. That directory has no access protection, so on many servers its files could be downloaded by anyone who knew or guessed the URL. Version 1.2.5 no longer writes there.

**After updating, delete the `wp-content/axs-logs/` directory** (via SFTP or your host's file manager). The plugin does not delete it automatically, so that you can review the contents first. If any log files were readable on your server, treat the values inside them as exposed.

## Terms & Conditions

By downloading and using this plugin, you agree to the [AXS Checkout WooCommerce Terms & Conditions](https://axs.com.sg/checkout-woocommerce-tnc).