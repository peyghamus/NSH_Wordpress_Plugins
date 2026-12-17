# NSH WordPress Membership Plugins

This repository contains WordPress plugins for NSH membership management and membership verification demos.

## Plugins

### NSH Membership Verification Demo

Folder: [`nsh-membership-verification/`](./nsh-membership-verification/)

An event-based demo with an organizer event dashboard, tokenized participant links, simulated payment/trial selection, event verification codes, and per-event participant lists.

### NSH Membership Simple Verification

Folder: [`nsh_membership_simple_verification/`](./nsh_membership_simple_verification/)

An email-first flow with paid/trial/unpaid status handling, sign-up and payment-demo steps, trial limits, and an organizer code-validation page. This plugin creates the pages it needs when activated.

### NSH Membership Directory

Folder: [`nsh-membership-directory/`](./nsh-membership-directory/)

A production membership directory and admin system with deduplicated member profiles, separate payment history, member management and merging, PayPal and eTransfer imports, discount-request review, searchable reports, configurable CSV exports, and year-based membership confirmation emails. Membership years follow the October 1 renewal rule. Requires WordPress 6.0+ and PHP 7.4+; optional mailbox scanning requires PHP IMAP. See the plugin folder's README for setup and operational details.

## Install

For a plugin, zip its folder and upload the ZIP under **WordPress Admin → Plugins → Add New Plugin → Upload Plugin**, then activate it. Each plugin folder contains its own README with setup details.

The payment options in the two verification demo plugins are demonstrations only. The Membership Directory manages membership and payment records and imports payment reports; it does not process payments.
