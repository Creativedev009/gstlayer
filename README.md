# GSTLayer: GST invoices for WooCommerce

Makes a WooCommerce store ready for Indian GST: tax rates, HSN codes, buyer GSTIN at checkout, and PDF tax invoices made on your own server.

[**Install it free from WordPress.org**](https://wordpress.org/plugins/gstlayer/)

## What it does

- Creates CGST, SGST/UTGST and IGST tax rates in one click
- Adds HSN and SAC codes to products, variations and categories
- Collects and checks the buyer's GSTIN, in both the block and classic checkout
- Numbers tax invoices in order for each financial year
- Creates PDF invoices and attaches them to order emails
- Exports an HSN summary as a CSV file

It makes no outside requests and has no tracking.

## Built with

PHP 7.4+, WordPress 6.5+, WooCommerce (including High-Performance Order Storage) and dompdf for the PDFs.

## Run it from this code

```sh
composer install --no-dev
```

Then copy the folder into `wp-content/plugins`, activate it, and open **WooCommerce → Settings → GST**.

## Licence

GPL-2.0-or-later. Written by [Jasmeet Saini](https://creativesolutiondev.com).

GSTLayer applies the GST rules in its documentation. Please confirm your own setup with your accountant.
