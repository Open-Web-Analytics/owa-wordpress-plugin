=== Open Web Analytics for WordPress ===

Contributors: padams
Donate link: http://paypal.me/openwebanalytics
Tags: web analytics, open web analytics, owa, traffic analysis, multisite
License: GPLv2
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 2.5.1

Adds Open Web Analytics tracking to WordPress sites and multisite networks.

== Description ==

Adds the Open Web Analytics (OWA) tracking tag to your site's public pages. Requires an OWA server, 1.14 or later. The plugin does not install one.

= OWA 1.x and 2.x =

The plugin detects which version the OWA server at the OWA Server Endpoint runs and shows only the settings for that version.

* **1.x** authenticates with an OWA user's API key and the server's Secret Auth Key. Tracker options are set in WordPress.
* **2.x (beta)** authenticates with an OWA application password and loads the Observation Profile's tracking bundle. Click tracking and Domstreams are set on the OWA server; the settings page links to them.

To set up, enter the OWA Server Endpoint and click Check. That version's settings appear, and Save Changes appears once its credentials are entered. The version is checked again when the endpoint is saved, once a day when an administrator opens an admin page, and with Check again. When a 1.x server is upgraded to 2.x, the dashboard, Plugins screen and settings page ask for an application password. Tracking continues meanwhile.

= What is tracked =

* Public pages, with their title and page type.
* The user name of logged-in users, if Track Named Users is on.
* WordPress admin pages, if Track WP Admin Pages is on (1.x only).

Previews, the Customizer and logged-in users are not tracked. For a logged-in user the tracker still loads, paused, so OWA's heatmap and Domstream player open on the site. Turn off Don't Track Logged-in Users (on by default) to track logged-in users.

= Multisite =

With OWA 2.x, Network Admin > OWA sets one OWA server and application password for every site in the network. Then either:

* each site chooses its Observation Profile from those that share its domain, or
* the network sets each site's Observation Profile and turns tracking on or off per site.

= Page caches =

A cached page keeps the tracking tag it was rendered with. When a site's tag changes (tracking turned on or off, another Observation Profile or OWA server), the plugin fires `owa_wp_tag_changed` with the blog ID, in that site's context. Proxy Cache Purge purges the whole site on it. Other page caches can hook the same action.

== Installation ==

1. Install and activate the plugin.
2. Go to OWA > Settings.
3. Enter your OWA server's URL as the OWA Server Endpoint and click Check. Check finds OWA there, uses the URL it answers at (after any redirect), and detects the OWA version. Without `https://` or `http://`, https is tried first, then http.
4. Enter the credentials the page now asks for:
   * 1.x: the API Key (OWA: Settings > Users > Edit) and the Secret Auth Key (`OWA_AUTH_KEY` in the server's `owa-config.php`).
   * 2.x: an Application Password (OWA: My Preferences > Application Passwords). A read-only password is enough.
5. Save. Once OWA accepts the credentials, the Observation Profile list appears: select the one to track and save again. The plugin stores its site ID; in 1.x the field is labeled Website ID.

On a multisite network, set up OWA 2.x once under Network Admin > OWA. A 1.x server is refused there.

== Frequently Asked Questions ==

= The settings page shows only the OWA Server Endpoint =

The URL has not been checked yet, or the OWA server did not answer. The page shows why. The plugin requests `api/index.php` under the OWA Server Endpoint, so OWA's REST API has to answer there.

= No tracking tag appears =

The tag is added once Enable OWA is on and the OWA Server Endpoint and Observation Profile are saved. Your theme must call `wp_head()`.

= The Observation Profiles do not load over http =

Application passwords are sent only over https. To use an http OWA server, turn off Application Passwords Need HTTPS on the OWA server, and set `allow_insecure_app_password` through the plugin's `owa_wp_sdk_config` filter:

`add_filter( 'owa_wp_sdk_config', fn( $config ) => [ 'allow_insecure_app_password' => true ] + $config );`

== Screenshots ==

1. Setup starts with the OWA server's URL and Check.
2. Settings for OWA 2.x.
3. Network Admin > OWA: each site's Observation Profile and tracking switch.
4. A site whose Observation Profile the network sets.
5. A site choosing from the Observation Profiles that share its domain.

== Changelog ==

= Unreleased =

* Requires WordPress 6.9 or later (was 5.2, which was never tested). Tested up to WordPress 7.2.

= 2.5.1 =

* The OWA PHP SDK is no longer bundled. The plugin lists the Observation Profiles or Website IDs from OWA itself, through the WordPress HTTP API, so the site's proxy settings, CA certificates and `http_request_args` filters apply to those requests. The `owa_wp_sdk_config` filter still sets `allow_insecure_app_password`.
* The Observation Profile and Website ID lists are requested as `api/index.php?owa_rest_params=base/v1/sites`, the form the version check already uses, so they load on OWA servers without the `api/` rewrite rule (nginx, or Apache without `.htaccess`).

= 2.5.0 =

* The OWA Server Version setting is gone. The plugin detects the version at the OWA Server Endpoint and shows only that version's settings; until a version is detected, only the OWA Server Endpoint and Check. It checks with Check, when the endpoint is saved, and once a day on admin page loads. If the server does not answer, the version found there before is kept and the page says so.
* After updating, the first admin page load checks the server and replaces the version chosen before. If the server does not answer, the version chosen before is kept.
* A 1.x server upgraded to 2.x: the dashboard, Plugins screen and settings page ask for an application password (dismissible). The 1.x keys stay stored, and tracking continues with the 2.x tag.
* The Application Password field links to OWA's documentation.
* Network Admin > OWA refuses an OWA Server Endpoint that identifies as 1.x.

= 2.4.1 =

* Don't Track Logged-in Users: a logged-in user now gets the tracker paused instead of no tracker, so OWA's heatmap and Domstream player open on the site. Nothing is sent to OWA for them, but their browser still loads the tracker from the OWA server. Admin pages still get no tracker.

= 2.4.0 =

* Don't Track Logged-in Users is on by default. A site that never saved this setting (last saved before 2.3.0) stops tracking logged-in users; turn the setting off to track them again.
* The OWA Endpoint is checked with OWA when it changes: the plugin stores the URL OWA's tracker loads from, after any redirect, with a trailing slash. Without `https://` or `http://`, https is tried first, then http. If OWA does not answer, nothing is saved.
* The Observation Profile list shows once OWA accepts the credentials. If OWA refuses them, the settings page shows OWA's error instead.
* Network Admin > OWA: the Sites table shows once OWA has listed the Observation Profiles for the network's endpoint and application password. Saving a new endpoint or password fetches them again.

= 2.3.1 =

* Settings link on the Plugins screen. When the plugin is network-activated, the Network Admin > Plugins link goes to the network settings.
* Observation Profiles are listed as "site ID – domain (name)" on the network page and in each site's picker, with the name left off when the Profile has none.

= 2.3.0 =

* OWA 2.x support (beta), chosen with the new OWA Server Version setting. 1.x stays the default.
  * Authenticates with an OWA application password.
  * Loads the Observation Profile's tracking bundle. Tracker options are set on the OWA server; the settings page links to them.
  * Tags public pages only.
* Multisite network mode (2.x): one OWA server and application password for the network. Each site chooses an Observation Profile that shares its domain, or the network sets each site's Observation Profile and tracking switch.
* Fires `owa_wp_tag_changed` when a site's tag changes. Proxy Cache Purge purges the site on it.
* New setting: Don't Track Logged-in Users.
* Settings pages rebuilt with WordPress components. Keys and passwords are never sent back to the browser. An invalid entry is reported under its field and nothing is saved.

= 2.2.3 =

* No tracking tag until the OWA Endpoint and Website ID are both set. Before, activating the plugin added a tag with an empty endpoint to every page, so each page view also requested a tracker URL that resolved against the page itself and returned a 404.

= 2.2.2 =

* Requires OWA PHP SDK 1.1.1, which no longer installs its tests and development files.

= 2.2.1 =

* The plugin package no longer includes the OWA SDK's development files (its tests, test fixtures and CI configuration). 2.2.0 shipped them under vendor/open-web-analytics/owa-php-sdk/, including a test server script that echoes requests back.

= 2.2.0 =

* Requires PHP 8.2 and OWA 1.14 or later.
* Updated the OWA PHP SDK to 1.1.0, which no longer bundles Guzzle. Fixes conflicts with other plugins that ship their own copy, and the fatal error when OWA cannot be reached.
* The tracking tag loads the tracker from OWA 1.14's path (public/base/dist/owa.tracker.js) instead of relying on a redirect.
* The Website ID list reads the site list OWA has returned since 1.10.1. When the list cannot be loaded, the reason is shown under the field and the saved Website ID is kept.
* Removed tracking of WordPress admin actions (logins, posts, comments, etc.) and feed tracking (feed requests and tracking parameters on feed links), with their settings.
* Tracking commands are JSON encoded; page titles are sent as plain text, and an empty title no longer overwrites the page's own.
* User names are sent only for logged-in users.
* Fixed the endpoint URL scheme check, a fatal error on an invalid On/Off value, and PHP 8 deprecation notices.

== Development ==

Developed on [GitHub](https://github.com/open-web-analytics/owa-wordpress-plugin). File bugs and feature requests there.

== Donate ==

Open Web Analytics is free. If you need support or find the plugin useful, please [donate](http://paypal.me/openwebanalytics).
