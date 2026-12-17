=== Fattora e-Invoice for WooCommerce ===
Contributors: hazemahmed
Tags: woocommerce, egypt, eta, e-invoice, e-receipt
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Creates Egyptian Tax Authority e-invoices and e-receipts from WooCommerce orders and submits them to ETA with your own credentials.

== Description ==

Egypt requires businesses to report invoices and receipts to the Egyptian Tax Authority (ETA) through its eInvoicing and eReceipt APIs. This plugin builds those documents from ordinary WooCommerce orders.

What it does:

* Adds an **ETA e-invoice** panel to every order with buttons to generate an e-invoice, generate an e-receipt, and submit to ETA.
* Builds the document exactly as the ETA schema expects: issuer, receiver, invoice lines, tax totals, and the receipt header with its UUID chain.
* Keeps a **document log** of everything generated, with the ETA document ID, submission ID and the full ETA response.
* Can submit automatically when an order reaches a chosen status, and retries when ETA answers 429 or 503.
* Adds an optional tax registration number field at checkout so business buyers get a B2B invoice.
* Stores the ETA client secret and certificate passphrase encrypted.
* Ships in English and Arabic.

== What you need before it works ==

The plugin does not register your business with the tax authority. You need:

1. A tax registration number (9 digits) and an ETA eInvoicing account.
2. A client ID and client secret, created in the ETA portal for your ERP/system.
3. For invoices at document version 1.0: a signing certificate (PKCS#12) and its passphrase. Version 0.9 uses the same structure but ETA does not check its signature.
4. For receipts: a POS device registered on pos.eta.gov.eg, and its device serial number.
5. An EGS or GS1 item code for each product. ETA validates the codes, so a made-up code is rejected.

Documents are submitted to the environment you choose in the settings. The pre-production environment is for testing and its documents are not real invoices.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` or install the zip from Plugins > Add New.
2. Activate it. WooCommerce must be active.
3. Open WooCommerce > ETA e-Invoice and fill in the connection, seller, document and signing tabs.
4. Press **Test the connection** to confirm ETA accepts the client ID and secret.
5. Open any order and press **Generate e-invoice**, then **Submit invoice to ETA**.

== External services ==

This plugin connects to the Egyptian Tax Authority (ETA) eInvoicing and eReceipt APIs. That is what the plugin is for: invoices in Egypt have to be reported to ETA, and the plugin reports them with your own ETA account.

What is sent, and when:

* Nothing is sent until you press **Submit invoice to ETA** (or **Submit receipt to ETA**) on a document, or until an order reaches the status you picked in the settings, if you turned automatic submission on.
* When a document is submitted, the plugin sends the document itself: your seller details (tax registration number, name, address), the buyer details stored on the order, the invoice lines with their item codes, quantities, prices and tax totals, and the document signature when you have uploaded a signing certificate.
* Your ETA client ID and client secret are sent with every request so ETA can identify your account. They travel over HTTPS and are stored encrypted in your WordPress database.
* Nothing is sent to the developer of this plugin. There is no telemetry, no analytics and no other third party.

Where it goes: the environment you choose in the settings, either ETA's pre-production API at `https://api.preprod.invoicing.eta.gov.eg` or its production API at `https://api.invoicing.eta.gov.eg`. Both are run by the Egyptian Tax Authority.

Service: Egyptian Tax Authority eInvoicing, https://invoicing.eta.gov.eg/
Terms of use: https://eservice.incometax.gov.eg/ETax/Home/TermsOfUse
Privacy policy: https://portal-complaint.eta.gov.eg/privacy

== Frequently Asked Questions ==

= Does this plugin create a legally valid invoice by itself? =

No. A valid Egyptian e-invoice is one that ETA has accepted for your tax registration number. The plugin builds, signs and submits the document, but the registration, the credentials and the certificate are yours.

= Can it sign with the USB token my accountant gave me? =

Not directly. Tokens keep the private key on the device, so a WordPress site cannot use them. Upload a PKCS#12 export if your certificate authority allows one, or use document version 0.9 while you test.

= What happens to my data if I delete the plugin? =

Nothing is deleted by default. The document log and settings are only removed if you tick that box in the settings. Orders, order notes and product data are never touched.

= Does it work with HPOS (custom order tables)? =

Yes, compatibility is declared.


== Changelog ==

= 0.1.1 =
* Moved certificate storage out of the public uploads directory.

= 0.1.0 =
* First release: invoice and receipt generation, submission, document log, Arabic and English.
