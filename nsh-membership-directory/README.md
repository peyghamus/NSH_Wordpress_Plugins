# NSH Membership Directory

An administrator-only WordPress plugin that stores each member once and keeps payment history in a separate table. Members with the same valid email address are consolidated. Membership year is calculated from the payment date: payments made on or after October 1 renew the following membership year (for example, October 10, 2026 renews 2027); payments before October 1 renew that calendar year. A frontend directory shortcode is available to logged-in Administrators and Hike Planners.

## Install

1. Copy `nsh-membership-directory.php` into a folder named `nsh-membership-directory` under `wp-content/plugins/`.
2. Make sure the web server's PHP has the **ZIP** and **SimpleXML** extensions enabled. The **IMAP** extension is additionally required for PayPal email review.
3. Activate **NSH Membership Directory** in WordPress.
4. Open the **NSH Members** admin page, select the downloaded `.xlsx` workbook, and click **Import workbook**.

## Prepare and import the workbook

1. Open the Google Sheet.
2. Select **File → Download → Microsoft Excel (.xlsx)**.
3. In WordPress, go to **NSH Members** and upload the downloaded `.xlsx` file.

The workbook must contain one or more paid-member tabs named with a year, such as `2026PAID MEMBERS` or `2027PAID MEMBERS`, with column headers in row 1. An `Email Address`, `Email`, or similar email column is used to combine the same person across tabs; email addresses are also detected in row values if the header differs. Rows without a valid email are stored separately. All imported column names and values are retained and searchable. Rows with a valid PayPal/payment date are assigned to a membership year using the October 1 rule above; rows without a valid date keep the year of their source tab. PayPal Date, PayPal #, and Address are also shown as directory columns when those fields are present.

Imports are additive/updating: new members are added, matching members are updated, and records not included in an upload are left unchanged. Re-importing the same workbook is safe. On upgrade, the plugin creates the new member and payment tables and migrates existing records without deleting the original `nsh_members` table. Duplicate records with the same email are consolidated into one member, while their source rows and payment history are retained. The upload is limited to 20 MB, and the workbook's uncompressed contents are limited to 50 MB.

## Import PayPal statement CSV

Administrators can upload a PayPal statement from **NSH Members → Import PayPal CSV**. The importer reads the statement's `Date` as `DD/MM/YYYY`, matches members by the normalized `From Email Address`, and stores completed, positive transactions whose `Item Title` contains “membership”. Withdrawals, refunds, and other items are skipped. The CSV must include `Date`, `Name`, `Status`, `Gross`, `From Email Address`, `Transaction ID`, and `Item Title`.

The payer name and email and the structured shipping address fields are added to the member profile. The payment date determines the membership year using the October 1 rule. All CSV columns are retained with the payment for reference. Transaction IDs are checked against existing payment records, including transactions imported from PayPal email, so re-importing a statement does not create duplicate payments or members.

## Import eTransfer payments

Administrators can upload an eTransfer statement from **NSH Members → Import eTransfer CSV**. The CSV must include `date of eTransfer`, `member`, and `Amount` columns; `comment on eTransfer` is retained when present. The importer validates payment dates and positive amounts, then suggests existing members by name. If the suggested matches are wrong, edit the search name and click **Find suggestions**. Select the correct existing member for each row before importing.

This importer does not create members or change member profiles or email addresses. Each payment is attached only to the selected existing member. Membership year is calculated from the payment date using the October 1 rule, and the original CSV fields are retained with the payment. Re-importing the same CSV skips duplicate rows; identical repeated rows within one CSV remain distinct payments. Invalid rows are reported and skipped.

## Member management

Administrators can use **NSH Members → Manage Members** to add and edit members, including the email address and any imported/custom profile fields. Members can be deactivated and reactivated; deactivated members and their payment history remain in the database and admin tools, but are hidden from the public directory. Workbook imports and PayPal payment application do not reactivate them automatically.

The management page can add and edit membership payment records. A supplied payment date determines the membership year using the October 1 rule; when the date is unknown, enter the year explicitly. The PayPal scan/review queue remains separate on **PayPal Payments**.

To merge records, select two or more members on the same results page and choose one selected member as primary. The primary's non-empty profile values take precedence, blank fields are filled from other selected members, and all membership payments are moved to the primary. Source member rows are retained as merged links for traceability and are excluded from the public directory. Future imports and PayPal payments that match a merged member's former email are routed to the primary.

## Membership reports and confirmations

Administrators can use **NSH Members → Reports** to filter member and payment records by any stored member or payment field, including membership year, status, email, transaction details, and imported/custom CSV fields. The report table shows the first 50 matching rows; CSV export includes every matching row. Choose the CSV columns using the field checkboxes before exporting. A report row represents one member/payment pair; members with no payment have one row with blank payment columns. Merged member aliases are excluded, while deactivated members remain available in reports.

Choose a membership year on the Reports page to list members with at least one payment recorded for that year. **Send [year] confirmations** sends the membership confirmation to those members who have not already received that year's message. The email is sent from and replies to `membership@northshorehikers.org`; WordPress outgoing mail must be configured for that mailbox. Members with no valid email and previously sent members are skipped. After WordPress accepts a message, the profile receives year-specific `Membership Confirmation Email Sent [year]: Yes` and `Membership Confirmation Email Sent At [year]` fields, so a later run skips that member for that year. Send failures are reported and not tagged; if the email was accepted but the database could not save its tag, verify delivery before rerunning to avoid a duplicate.

The confirmation message says the payment was received and membership is confirmed for the selected year. The report only sends confirmations for payments already recorded in the membership database; sending email does not add payments or change membership years.

## PayPal payment email review

The **NSH Members → PayPal Payments** page can scan the INBOX or the configured archive folder for messages from `service@intl.paypal.com` whose subject starts with `Payment received from` or `Notification of payment received`. The **Scan From Archive** button scans 40 matching messages per click and maintains a separate cursor from the INBOX scan. Continue clicking it to reach older archived messages. It connects to `mail.a.hostedemail.com` over IMAP/SSL on port 993, in read-only mode; it does not mark messages as read or retain their bodies.

Configure the mailbox password on the web server in `wp-config.php`; do not enter it in WordPress settings or commit it to the plugin:

```php
$imap_password = getenv('NSH_MEMBERSHIP_IMAP_PASSWORD');
if ($imap_password !== false && $imap_password !== '') {
    define('NSH_MEMBERSHIP_IMAP_PASSWORD', $imap_password);
}
```

The username and host default to `paypaladmin@northshorehikers.org` and `mail.a.hostedemail.com`. They can be overridden with `NSH_MEMBERSHIP_IMAP_USERNAME` and `NSH_MEMBERSHIP_IMAP_HOST` constants. The archive folder defaults to `Archive`; set `NSH_MEMBERSHIP_IMAP_ARCHIVE_MAILBOX` in `wp-config.php` to the exact IMAP folder name if it differs (for example, `[Gmail]/All Mail`). If the configured folder is unavailable, the scan error lists the IMAP folders visible to the account. The server must have PHP's IMAP extension enabled.

Extracted transactions from either folder appear in the same administrator-only review queue; scanning only queues them and does not change memberships until applied. The two supported subject prefixes are `Payment received from` and `Notification of payment received`. You can apply transactions individually or use **Apply all ready transactions** to apply every pending transaction in the queue, including records beyond the 100 displayed. Bulk apply shows a confirmation prompt and processes each record with the same checks as individual apply; if a record fails, processing stops and the notice reports the completed work and failed transaction. Applying a transaction matches the member by normalized email, reuses that member instead of creating another record, and calculates the membership year from the transaction date using the October 1 rule. A new member is created only when the email is not already present. A welcome email is sent to the buyer only when a new member is created, using WordPress `wp_mail()`; existing members are not emailed. If `wp_mail()` reports a failure, the membership update remains applied and the admin notice reports the email failure. Configure reliable outgoing mail for WordPress before using this feature. Transaction IDs are deduplicated across both folders. Messages missing the buyer name, buyer email, or transaction ID are listed separately and are not applied. The parser extracts name and email from the Buyer information section or the Buyer section, date from Transaction date, and address from Shipping information or Shipping address (including confirmed-address notices). It also recognizes labeled Buyer Name/Buyer Full Name, Buyer Email/Buyer Email Address, and Transaction ID/PayPal Transaction ID/Txn ID fields. Transaction name is not required or recorded. Changing the parser version resets both mailbox scan cursors so older messages are rechecked; previously incomplete messages are retried and already processed transactions remain protected by message and transaction-ID deduplication.

The message's visible sender address is not proof of authenticity. Verify each payment in PayPal before applying it.

## Discount membership requests

Administrators can use **NSH Members → Discount Requests** to scan the `membership@northshorehikers.org` inbox. Configure its password separately in `wp-config.php`; do not enter credentials in WordPress settings or commit them to the plugin:

```php
$discount_imap_password = getenv('NSH_MEMBERSHIP_DISCOUNT_IMAP_PASSWORD');
if ($discount_imap_password !== false && $discount_imap_password !== '') {
    define('NSH_MEMBERSHIP_DISCOUNT_IMAP_PASSWORD', $discount_imap_password);
}
```

The scanner uses IMAP/SSL on port 993 and reads the inbox only; it does not mark messages as read or retain message bodies. The username defaults to `membership@northshorehikers.org`, and the host defaults to `mail.a.hostedemail.com`. Optional `NSH_MEMBERSHIP_DISCOUNT_IMAP_USERNAME` and `NSH_MEMBERSHIP_DISCOUNT_IMAP_HOST` constants can override them.

Emails with subjects containing any of these phrases are queued: “membership renewal”, “membership renewing”, “membership confirmation”, “North Shore Hikers Society - 2027 Membership Renewal”, “Membership Renewal Adjustment”, “associate memberhip”, “member of another club”, “renewing my NSH membership”, and “proof of membership”. The administrator list shows each message's date, subject, sender email, and matching member record. For unmatched sender addresses, the page suggests existing members based on their names and displays each suggested member's stored email. Administrators can select a suggestion or enter another email address already stored in the member database to link the request. Linking preserves the sender address and does not change eligibility. A matching existing member can then be marked eligible; this adds `Discount Membership Eligible: Yes` to the member profile and does not create members or alter payments. Unmatched requests remain pending.

Administrators can use **Add a missed request manually** on the same page to record a request that was not found by the mailbox scan. Sender name, valid sender email, and subject are required; received date and email body are optional. The entry is added as a pending request and can be matched and approved through the normal workflow. **Reject** changes a pending request to rejected and removes it from the on-screen request list. Rejected requests are retained for audit and remain in the scanned-email CSV export; rescanning the original mailbox message does not restore it to the pending list.

If a pending request has no suggested member, its matching dropdown offers **Add as new member** when the request includes a valid sender name and email. Selecting it creates an active member record from the request's sender name and email and links the request in one transaction. If that email already belongs to a member, creation is refused; link the request to that existing member instead. The new member still needs to be marked eligible separately, and no payment is created.

The same **Discount Requests** page has an **Eligible members** list showing each current member profile marked eligible, with the member's email and account status. This list is based on member eligibility, not just approved emails, so it also includes eligible members whose original request is no longer in the scanned request list. Use **Send payment link** beside a member to email the approved associate-fee template and PayPal link. After `wp_mail()` accepts the message, the member profile is tagged with `Associate Membership Payment Link Sent: Yes` and the send time; the list shows that status and offers **Send again** when needed. A failed send is not tagged.

The message is sent as `membership@northshorehikers.org` with replies directed to that mailbox. Configure WordPress's outgoing mail transport (including authenticated SMTP for the membership mailbox, if required by the host); the IMAP password above is only for reading incoming requests and does not configure outgoing mail. Sending a link does not create a payment or renew the membership: renewal is recorded only after the payment is received and imported.

The email uses this approved template:

> **Subject:** Associate Membership Fee Payment
>
> Hi {First Name},
>
> You are eligible for the associate membership fee. To make your payment, please use this PayPal link:
>
> https://www.paypal.com/ncp/payment/RSF3RRY3YWYEE
>
> Your membership will be renewed after we receive your payment.
>
> If you have any questions, please reply to this email.
>
> Best,
> North Shore Hikers Society Membership Team

The scanner stores the email body as one-line text plus attachment presence and filenames for reporting. **Export all scanned emails as CSV** downloads sender email, matched member (including the member's database email), subject, body, attachment indicator, and attachment names. Installing the update adds these fields to the discount request table and resets the scanner cursor so previously scanned emails still present in the inbox are reprocessed to populate their report data. Older queued records whose emails are no longer in the inbox are still exported with an explicit unavailable-body/attachment marker. The scan cursor and queued messages are kept separately from PayPal payment email review.

## Member directory page

The plugin automatically creates a published **Member Directory** page the first time an Administrator opens the WordPress dashboard after installing/updating the plugin. The page URL is shown on the **NSH Members** admin page. It uses this shortcode:

```text
[nsh_members_public_directory]
```

The page content is shown only to logged-in users with the **Administrator** or **Hike Planner** role. Other visitors see a sign-in or permission message. The directory displays one row per member with first name, last name, and all paid years; email addresses are not displayed. Search looks through member and payment fields; a paid-year filter is also available.

## Privacy and operation

- The member directory, import form, and member/payment management pages are visible only to WordPress users with the `manage_options` capability.
- The frontend shortcode directory is separately available to logged-in users with the Administrator or Hike Planner role and displays only first name, last name, and paid years. Member email addresses are not displayed there.
- Search matches member and payment fields. The directory can also be filtered by paid year.
- Workbook data is validated and imported on the server; files are not retained by the plugin after the request.
- Discount-request email body text and attachment filenames are retained in the discount request table for CSV reporting; attachment contents are not downloaded or stored.
- PHP ZIP and SimpleXML extensions are required.
