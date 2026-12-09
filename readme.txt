=== Beltoft Licenses for WooCommerce ===
Contributors: beltoft
Tags: license keys, software licensing, woocommerce, subscriptions, plugin updates
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.8.13
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell software licenses with WooCommerce and WooCommerce Subscriptions: license keys, site activations, a license API and update downloads.

== Description ==

Beltoft Licenses turns WooCommerce products into licensed software.

* License keys in a format you choose, with an optional prefix.
* A License tab on products: software slug, sites per license (variations can set their own, for site tiers; 0 is unlimited), current version and a free-plan option.
* One license per unit when an order is paid; a full refund revokes it. A free plan is claimed once per customer.
* Works with WooCommerce Subscriptions without taking over any of its work: billing, renewals, retries, switching and its emails stay with Subscriptions. Licenses follow the subscription: active while it is, a grace period while it is on hold (3 days by default), to the end of the paid period when cancelled, and the new site limit after a switch.
* A daily job (or hourly, by setting) marks licenses past their expiry as expired.
* A license API for your plugins and themes: validate, activate, deactivate and download, with short-lived signed download links.
* Products → Releases: upload a version with its changelog, choose which version is current (to roll back), delete old ones. A zip must contain one folder named after the software.
* GitHub releases: a published release of a listed repository becomes a release, from its attached zip or its source zip (repackaged to the right folder name). Private repositories work with an access token.
* My Account → Licenses (the slug and label are settings): each license with its key and a copy button, sites in use, validity, the latest version, "Free this site" for each active site, a download of the current version, and a link to its subscription. A small layout stylesheet is included, and themes can override the template or turn the stylesheet off.
* License keys on the order received page, the customer's order view and customer order emails (once paid).
* A history of each license (created, status and expiry changes, activations), shared with plugins built on top.
* Hooks for plugins built on top: `beltoft_licenses_account_license` adds a panel to each license on the account page; `beltoft_licenses_license_created`, `_license_updated`, `_status_changed`, `_expiry_changed`, `_activated` and `_deactivated` follow every change. `_activated` and `_deactivated` fire for sites and for resources of other kinds alike, with the site or resource identifier as the second argument and the activation row (with its `kind`) as the third. Filters: `beltoft_licenses_api_license` keeps a license out of the API; `beltoft_licenses_resource_label`, `beltoft_licenses_account_show_key` and `beltoft_licenses_account_show_usage` change what the account page shows.
* Release files served from a protected folder, by PHP or by the web server (nginx X-Accel-Redirect, Apache X-Sendfile).
* Extra API paths and an optional required header, so plugins already built against another license server can keep their URLs.
* A "Medusa compatible" response format for stores moving from a Medusa license backend.

Everything is configured under Settings → Licenses. Nothing is tied to one site.

= License API =

Base: `/wp-json/beltoft-licenses/v1/`

* `POST validate` — `license_key`, optional `domain`, `plugin_slug`, `version`
* `POST activate` — `license_key`, `domain`, optional `plugin_slug`
* `POST deactivate` — `license_key`, `domain`
* `POST download` — `license_key`, `domain`, optional `plugin_slug`; returns a download link
* `GET download-file?token=` — the zip of the current version
* `GET versions?slug=` — the current version of a product

= For integrators =

* Match on the `code` field of an error, never on `message`. Messages are English and may change.
* Error answers (standard profile) are `{success:false, code, message}`. Every code and its HTTP status:

| code | HTTP | meaning |
|---|---|---|
| `missing_license_key` | 400 | license_key missing |
| `missing_key_domain` | 400 | license_key or domain missing |
| `not_found` | 404 | No such licence |
| `plugin_mismatch` | 403 | The licence is for other software than plugin_slug |
| `license_not_active` | 400 | Licence status is not active |
| `license_expired` | 400 | Licence has expired |
| `activation_limit` | 400 | Every activation of the licence is in use |
| `invalid_domain` | 400 | domain is longer than can be stored |
| `error` | 503 | The activation could not be stored; retry |
| `not_activated` | 400 | The domain has no active activation (deactivate) |
| `download_not_active` | 403 | Licence is not active (download) |
| `download_expired` | 403 | Licence has expired (download) |
| `domain_not_activated` | 403 | The licence is not activated on this domain (download) |
| `no_software` | 404 | The licence has no software |
| `software_not_found` | 404 | The software has no entry |
| `no_release` | 404 | The software has no downloadable release |
| `file_missing` | 404 | The release file is not on the server |
| `token_required` | 400 | token missing |
| `token_invalid` | 401 | Download address invalid or expired |
| `rate_limited` | 429 | Too many requests; see Retry-After |
| `auth_missing` | 400 | Extra path requires a header that is missing |
| `auth_invalid` | 400 | Extra path header value not accepted |
| `slug_required` | 400 | slug missing |
| `slug_not_found` | 404 | No such software |
| `temporarily_unavailable` | 503 | The licence database could not be read; retry (Retry-After 60) |
| `internal_error` | 500 | Unexpected error |

* A 429 carries a `Retry-After` header (seconds until the rate-limit window ends). A 503 `temporarily_unavailable` carries `Retry-After: 60`.
* A 5xx answer, or a network error, means: keep the last known state and retry later. Do not treat it as an invalid licence.
* `validate` answers `valid: true` for every licence that is not revoked or suspended, an expired one included. Use `license_active` to know whether the licence is in force.
* A download address from `download` is valid for the setting "Download link lifetime" (300 seconds by default) and its `expires_at` field says when it ends.
* Answers of the API are sent with `Cache-Control: no-store`.

== Installation ==

1. Install and activate WooCommerce, then this plugin.
2. Go to Settings → Licenses and review the defaults.
3. On a product, open the License tab, tick "Licensed product" and enter its software slug (the plugin or theme folder name).

== Frequently Asked Questions ==

= Where are release files stored? =

By default in a protected folder inside uploads. On nginx, deny direct access to `wp-content/uploads/beltoft-licenses-private/`, or choose a folder outside the web root in the settings.

= How do I connect GitHub? =

Under Settings → Licenses → GitHub releases, list each repository as `owner/repository => software-slug` and set a secret. On GitHub, add a webhook to the repository (or organisation) with the URL shown there, content type `application/json`, the same secret, and the "Releases" event. Attach a built `.zip` to the release, or the source zip is used.

= How do I import licenses from another system? =

Write a JSON file and run `wp beltoft-licenses import <file.json> --dry-run`, then again without `--dry-run`. The whole file is checked first: if anything is wrong, nothing is written. Licenses are matched by `external_id`, then by key, so running a newer export again applies only what changed.

The file is `{"licenses": [...], "releases": [...]}`; both lists are optional. Each license has:

* `license_key` (required, kept as it is), `product_slug` (required, the software slug of a product) and `email` (required; a user with that email sees the license in their account);
* `external_id`: its ID in the old system, unique;
* `status`: active, expired, revoked or suspended (default active);
* `max_activations`: 0 for unlimited (default 1);
* `expires_at`, `created_at`: ISO 8601 dates, or null;
* `subscription_id`, `order_id`: an existing subscription or order;
* `activations`: a list of `{"domain", "activated_at", "deactivated_at"}`. A site without `deactivated_at` is live. Sites the file does not list are left as they are.

Each release has `product_slug`, `version`, `file` (a zip, relative to the JSON file), `changelog`, and `current` (true to serve it to licensed sites).

Imported sites are not checked against the site limit. Plugins built on this one can call `BeltoftLicenses\Import::is_running()` to skip their own side effects while an import writes.

= Does deleting the plugin delete licenses? =

Only if "Delete all licenses, releases and settings when the plugin is deleted" is ticked under Settings → Licenses → Advanced.

== Changelog ==

= 0.8.13 =
* API: a database failure answers 503 temporarily_unavailable with Retry-After (not "not found"); the rate limit counts per route and per IPv6 /64 and its 429 carries Retry-After; every answer carries Cache-Control: no-store; an unknown error code answers 500; array parameters count as missing. The readme lists every error code for integrators.

= 0.8.12 =
* Admin license list: hooks for extra columns (beltoft_licenses_list_columns, beltoft_licenses_list_page_rows, beltoft_licenses_list_column_{name}).

= 0.8.11 =
* My Account: a child licence that a tab claims is listed on that tab again (the email domain of a hosting account was missing from the email tab, and its page said it was not found). A child licence is still never a licence of its own on the licenses tab.

= 0.8.10 =
* A release zip that unpacks far past the size limit is refused before it is repackaged.
* Removing the plugin with its data removes every option and transient of the plugin and the default release folder.
* Plain text emails keep the characters & and ' as they are.
* New: `Licenses::resources_for()` reads the live resources of many licences in one query; the account list of a customer is read once per request.
* Removed two extension points nothing used: the filter `beltoft_licenses_validate_response` and the action `beltoft_licenses_release_published`.

= 0.8.9 =
* Fixes from the November review, each with a test.
* Two sites activating the same licence at the same moment can no longer go over the activation limit; a busy licence answers with an error and the site tries again.
* A licence that belongs to an email address only (no account) is not shown to an account whose email the customer changed themselves, until the new address is verified (filter `beltoft_licenses_email_verified`).
* Refunding every licensed unit of a subscription line cancels the subscription; the new filter `beltoft_licenses_cancel_subscription_on_refund` lets another plugin keep a subscription that a refund would cancel.
* A failed database upgrade is tried again after an hour, not on every request.
* A domain longer than 190 characters is refused, a failed activation is reported as an error, the once-only mail marker is found however many events a licence has, and a release download stops at the size limit.

= 0.8.8 =
* My Account: a child licence (made by a service for one of its parts) is on no tab; it belongs to its parent service.

= 0.8.7 =
* Faster account pages: a setting is read without building the settings form, and the defaults are kept for the request (the form translated every label on each menu address).

= 0.8.6 =
* Security: a license is reused for a new order (a free plan claimed again) and its key shown on order pages and in order emails only for the customer it belongs to. An email typed at checkout no longer picks up a license linked to another account.

= 0.8.5 =
* Plugins can read several resources by ID in one query. The expiry schedule is checked once per six hours on visitor requests, not on every request.

= 0.8.4 =
* Plugins can find resources by any of several exact meta values in one query, and the query narrows on the value as well as the key. Plugins can list who holds a license of a product (user and email) in one query.

= 0.8.3 =
* A license's source can be updated. Plugins can list live resource IDs (by kind, with paging), find resources by an exact meta value or by a meta key being set, and list the resources of licenses with a given source.

= 0.8.2 =
* Resource meta updates are a compare and swap: when another request writes the same row between the read and the write, the meta is read and merged again, so two writers of different keys never undo each other.

= 0.8.1 =
* Filter `beltoft_licenses_account_title`: a plugin can replace the heading of a license on the My Account pages, for example with a domain name instead of the product name.

= 0.8.0 =
* Extra My Account tabs: the filter `beltoft_licenses_account_groups` lets a plugin add a tab (slug, label, a match rule, optional empty text) that holds the licenses it claims. A license shows on one tab only, a tab with nothing in it is hidden, and the licenses tab stays when it is the only one. License and subscription emails link to the tab the license lives on.

= 0.7.3 =
* License keys on the order page, the order view and order emails now follow the `beltoft_licenses_account_show_key` filter, as the account page already did. A plugin that provides a service can keep its internal keys off customer orders.

= 0.7.2 =
* Customer email "New version available": when a newer release becomes the current version, every customer with an active license for that software gets one email with the new version, a short changelog and a link to My Account → Licenses to download it. Sent in the background in batches through Action Scheduler, once per release, never for revoked, suspended or expired licenses, never for a rollback and never during an import. Editable under WooCommerce → Settings → Emails, where you can also switch it off. Pre-releases (a version with a suffix such as 2.5.0-beta) are not announced.
* Action `beltoft_licenses_version_current` and filter `beltoft_licenses_send_update_email`.

= 0.7.1 =
* The first order email now has the license keys of subscription products: licenses are issued when the order is paid, before WooCommerce sends its processing email.
* A full refund cancels the subscriptions linked to the order (setting, on by default). Refunding order lines revokes that many licenses of each line.
* A resubscribe takes back the customer's expired key and its sites instead of issuing a new key (setting, on by default).
* Reactivating a license in the admin clears an expiry that has already passed. Saving the license screen without an expiry field no longer clears the expiry.
* Customer emails "License revoked" and "License expired" (WooCommerce → Settings → Emails, overridable templates), sent once per license, never during an import.
* A revoked or expired license shows its status beside the key in order pages and emails. Revoked and suspended licenses no longer show "Until <date>".
* Filters `beltoft_licenses_send_status_email`, `beltoft_licenses_order_subscriptions`, `beltoft_licenses_resubscribed_subscription` and `beltoft_licenses_is_subscription_product`.

= 0.7.0 =
* Activation kinds and a resource API for plugins built on top: `add_resource`, `close_resource`, `update_resource_meta`, `resources` and `activation`. Site activations keep kind `site`; other kinds match `[a-z0-9_-]{1,20}`. `beltoft_licenses_activated` and `_deactivated` also fire for resources (identifier second, activation row third).
* Action `beltoft_licenses_license_updated` after any license change.
* Filter `beltoft_licenses_api_license` to keep licenses out of the API.
* Display filters: `beltoft_licenses_resource_label` and `beltoft_licenses_account_show_key`.
* Setting: check expiry every hour instead of daily.

= 0.6.0 =
* `wp beltoft-licenses import`: licenses, activations and releases from a JSON file, with a dry run and delta imports.
* WooCommerce Subscriptions' renewal and expiry notices list the subscription's license keys and sites.

= 0.5.0 =
* WooCommerce → Licenses: search, filters, bulk revoke, suspend and reactivate, CSV export, a screen per license (status, expiry, site limit, sites, history) and manual issue.
* A Licenses box on order and subscription screens.

= 0.4.0 =
* My Account → Licenses, keys on order pages and emails, license history.

= 0.3.0 =
* Releases: upload screen, current version and rollback, GitHub release webhook.

= 0.2.0 =
* License tab on products, licenses from paid orders, refunds, free plans.
* WooCommerce Subscriptions: licenses follow the subscription, with a grace period after a failed payment.
* Daily expiry job.

= 0.1.0 =
* First version: license storage, settings, and the license API.
