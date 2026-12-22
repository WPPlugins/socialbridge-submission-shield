=== SocialBridge Submission Shield ===
Contributors: socialbridge
Tags: spam, blocked words, turnstile, registration, cpt
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.0.11
License: GPL v2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Rule-based spam protection with blocked words, optional Cloudflare Turnstile, and supported board integrations.

== Description ==

SocialBridge Submission Shield provides configurable, rule-based content and submission protection. It does not use an AI model or a paid AI service.

* Check WordPress post titles, content, and excerpts before publication. Posts containing a blocked word are saved as drafts instead of being published.
* Manage, search, sort, and import blocked words from XLSX, CSV, and TXT files (up to 5 MB).
* Optional Cloudflare Turnstile for selected WordPress login, registration, comment, and supported form or board submissions.
* Optional submission rate limits and duplicate content checks on supported forms.
* Automatic detection and shared blocked word protection for active KBoard, MangBoard, Elementor Pro Forms (text and textarea fields), and SB CPT Frontend Editor. Existing manual settings take priority. Turnstile remains opt-in.
* Keep up to 200 recent protection events. The log does not store post content, passwords, verification tokens, or raw IP addresses.

The board integrations were originally developed against KBoard 6.8.2 and MangBoard 2.5.1. Custom skins and alternative submission routes may require additional compatibility testing. Direct database writes, arbitrary third-party APIs, and custom fields are not comprehensively protected. Rate limits use transients and are not strictly atomic across simultaneous requests. The settings and visitor-facing messages are internationalized. Language packs are provided through the WordPress.org translation system as translations become available. WordPress controls the display language. Custom messages and word lists are not translated automatically.

== Installation ==

1. Install and activate SocialBridge Submission Shield. PHP mbstring is required. XLSX import additionally needs ZipArchive and SimpleXML.
2. Open SocialBridge Submission Shield in the WordPress admin menu.
3. Configure the blocked word list and optional protections. Use Integration settings to view detection, stop new automatic activations, or manage individual integrations. Automatic decisions are stored separately from manual board settings; inactive plugins wait until reactivated. Test each integration with your actual versions.
4. If using Turnstile, create a Turnstile widget in your own Cloudflare account, authorize your hostnames, enter the site and secret keys, save, and run the connection test before enabling desired targets. Test login protection in a separate browser session first.

= Upgrading from SB Spam Guard 2.0.x =

Back up your database and plugin files. Deactivate SB Spam Guard before installing and activating SocialBridge Submission Shield. On multisite, deactivate the former version on all sites and at network level first. Both versions share database option keys, so settings are retained without an import. Do not activate both together. Do not use the WordPress Delete action for the former plugin: its uninstaller deletes shared settings. After verifying the new version, remove the inactive old plugin directory using your hosting file manager or SFTP instead. Do not use the old version's uninstall process.

= Upgrading from privately distributed SB AI Spam Guard =

Back up the database first. Deactivate the old plugin, but do not delete it. Install and activate SocialBridge Submission Shield under its new directory. Open its admin page and use Import legacy settings if it is offered. Confirm the settings belong to the old SB AI Spam Guard installation; its legacy blocked-word option was shared with Spam Word Blocker. Existing nonempty new word lists and existing new settings are not overwritten. Verify the imported settings and each integration before removing the previous plugin. Do not activate both versions together. Existing transient counters and tickets are not transferred.

== Source code ==

The distributed plugin contains the complete human-readable PHP, JavaScript and CSS source files. No compilation, minification or separate build tools are required. The original upstream credit and GPL license are included in ORIGINAL-AUTHOR.txt and LICENSE.txt. Cloudflare Turnstile is an optional hosted service, not bundled code.

== External services ==

= Cloudflare Turnstile =

This optional feature sends requests to Cloudflare when the administrator enables Turnstile and configures the required keys, or explicitly runs the administrator connection test with saved keys (even if protection is disabled). On an eligible form, the visitor's browser loads the Turnstile script from https://challenges.cloudflare.com/turnstile/v0/api.js and communicates with Cloudflare. Cloudflare can receive IP addresses, browser/device information and challenge interaction data. On submission, this plugin sends the secret key and response token to https://challenges.cloudflare.com/turnstile/v0/siteverify to verify the challenge, and checks the returned hostname and action. The plugin does not explicitly send a remoteip parameter to Siteverify. The optional fail-open policy may make an additional Siteverify request with a deliberately invalid probe token to independently check server availability; no visitor content is sent. No AI service is used.

* Service: https://www.cloudflare.com/products/turnstile/
* Terms: https://www.cloudflare.com/website-terms/
* Turnstile privacy addendum: https://www.cloudflare.com/turnstile-privacy-policy/
* Privacy policy: https://www.cloudflare.com/privacypolicy/

= Local data =

Protection settings, blocked words, and any configured Turnstile keys are stored in the WordPress database. The administrator key test stores the result code, time and a keyed fingerprint of the keys and hostnames, not the raw challenge token. A brief availability cache and optional one-minute outage tickets use expiring transients. The protection log retains up to 200 entries containing timestamp, protection type, target, reason, and whether the visitor was logged in. Account identification is off by default. If explicitly enabled, the log also stores the authenticated WordPress user ID locally; usernames and display names are resolved at view time. Administrators may choose a display format, disable identification to remove stored account associations, or use the standard WordPress personal data export and erasure tools. Deleted WordPress accounts are disassociated from the local log. Failed login names and independent board account IDs are not collected. Existing anonymous events cannot be attributed retroactively. Optional rate limits and entry tickets use expiring transients; guest identification uses a keyed hash of IP and user agent, not a stored raw IP. Duplicate checks use a keyed content hash. Import previews expire after 15 minutes. Administrators can clear protection logs. Some supported editors receive the blocked word list in browser JavaScript to provide immediate feedback. Consider this when choosing confidential terms.

== Frequently Asked Questions ==

= Does the plugin use AI? =

No. Its protection is based on configured words, verification, and submission rules.

= Can I recover access if Turnstile blocks my login? =

Temporarily add `define('SBSPAMGUARD_DISABLE_TURNSTILE', true);` to wp-config.php, then review the keys and settings. Remove the constant after resolving the problem. The legacy `SBSG_DISABLE_TURNSTILE` constant is also recognized.

= Does it require Cloudflare proxying my website? =

No. Turnstile is an optional service with its own keys and configuration.

== Screenshots ==

1. Manage the shared blocked-word list, including search and sorting.
2. WordPress publication protection and supported content types.
3. Automatic detection and protection settings for compatible plugins.
4. KBoard protection scope and board selection.
5. MangBoard protection scope and board selection.
6. Optional Cloudflare Turnstile settings, key setup and connection testing (site key redacted).
7. Turnstile outage policy and selected protection targets.
8. Submission rate limits, duplicate checks, and protection targets.
9. Protection event log and optional authenticated user identification.

== Changelog ==

= 2.0.11 =

* Rename SB Spam Guard to SocialBridge Submission Shield and align the directory, main file, text domain and settings menu slug.
* Register and enqueue the plugin-row JavaScript on the plugins screen only; use the native WordPress error response for blocked non-AJAX KBoard requests.
* Limit automatic integration notices to the plugin's own settings page; preserve existing protection settings and internal identifiers.
* Prepare translations for WordPress.org language packs and document migration and source availability.

= 2.0.10 =

* Add optional authenticated account ID recording and five display formats, including login username.
* Add permission-checked user edit links, account disassociation on opt-out, and WordPress privacy export and erasure integration.
* Preserve anonymous historical events, existing 200-event limit, and protection settings.

= 2.0.9 =

* Separate plugin status, blocked word protection status and protection mode in the integration overview.
* Show pending, disabled and unconfigured word-list states explicitly; no protection settings are changed.

= 2.0.8 =

* Automatically detect supported active plugins on activation and admin initialization, with no frontend filesystem scan.
* Preserve saved board settings, including explicit opt-outs and imported settings.
* Add an integration overview, new-activation switch, and individual Elementor and SB CPT Frontend Editor word protection settings.
* Add Elementor Pro text and textarea field validation. Existing Turnstile and submission limit settings are unchanged.

= 2.0.7 =

* Escape the two official Cloudflare navigation URLs and document the narrowly scoped Plugin Check false positives for these links. Preserve link spacing and all verification behavior.

= 2.0.6 =

* Improve spacing between the Cloudflare dashboard button and official setup guide link, with wrapping on narrow screens.

= 2.0.5 =

* Add localized Cloudflare setup guide, dashboard and documentation links.
* Add administrator-only live widget and Siteverify test for saved credentials, with historical status and safe error diagnostics.
* Keep the Secret Key out of rendered HTML, JavaScript and diagnostic output; blank input retains the saved key.
* Add fail-closed (default) and optional server-confirmed fail-open policy, with short-lived actor/target-bound outage tickets and no bypass for ordinary verification failures. Other enabled protections remain in effect.

= 2.0.4 =

* Use WordPress core automatic translation loading via the plugin headers, including bundled translations.
* Set the minimum WordPress version to 6.8 to support automatic loading for direct ZIP installations.
* Preserve existing translations, protection features and stored settings.

= 2.0.3 =

* Internationalized the administration interface and visitor-facing JavaScript messages using the former sb-spam-guard text domain.
* Added bundled Korean translations and a translation template.
* Preserved stored settings and custom messages; localize previously shipped default messages at display time.
* Retained the WordPress 7.2 review environment header; full functional testing is still pending.

= 2.0.2 =

* Simplified sanitization of protection target and role arrays, retaining strict allowlists and administrator nonce checks.
* Added the compatibility header for the WordPress 7.2 review environment; full functional verification is pending.

= 2.0.1 =

* Replaced CSV temporary stream writes with in-memory record parsing.
* Validated uploaded files and tightened request sanitization.
* Retained Cloudflare Siteverify as a documented optional external service.
* Improved transient cleanup through WordPress APIs.

= 2.0.0 =
* Renamed SB AI Spam Guard to SB Spam Guard.
* Separated PHP, JavaScript and database identifiers from the upstream Spam Word Blocker and the private SB version.
* Added administrator-confirmed migration without deleting legacy settings.
* Added GPL license text, external service and local data disclosures.
* Hardened XLSX archive and XML handling; explicitly configured CSV escape behavior.
* Retained the existing protection features and settings layout.

== Credits ==

Developed and modified by SocialBridge Development Team (소셜브릿지 개발팀), https://socialbridge.co.kr.
Based on Spam Word Blocker 1.1.0 by Harshit Kumar (https://kumarharshit.in), GPL v2 or later: https://wordpress.org/plugins/spam-word-blocker/.
