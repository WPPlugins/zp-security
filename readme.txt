=== ZP Security ===
Contributors: zpdock
Tags: security, login security, brute force, activity log, hardening
Requires at least: 6.6
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Hardening, login protection, security headers and an activity log for WordPress.

== Description ==

ZP Security is a modular security plugin. Each module has its own switch on the
Overview tab, and a module that is off adds nothing to your site.

* **Hardening** — six tweaks you can turn on and off one by one: switch off the
  plugin and theme file editors, block XML-RPC, hide the WordPress version, stop
  guests from listing user names, block PHP from running in the uploads folder, and
  (off by default) switch off Application Passwords.
* **Security headers** — `X-Content-Type-Options`, `X-Frame-Options`,
  `Referrer-Policy` and `Permissions-Policy` on the front end and the login screen,
  plus an optional HSTS header that is only sent over HTTPS.
* **Limit login attempts** — failed logins are counted per IP address and per user
  name. Too many failures in a short time lock the login, with longer lockouts for
  repeat offenders. A locked-out user can unlock their account from a one-time link
  sent by email, and an administrator can release any lockout from the Login tab.
* **Custom login URL** — move the login form from `wp-login.php` to a private
  address. The new address only takes effect after you confirm it from an emailed
  link, so a typo cannot lock you out.
* **Activity log** — logins, failed logins, lockouts, user, role and password
  changes, plugin, theme and core changes, REST API writes made with credentials
  such as an application password, and changes to this plugin's own settings, in a
  searchable log with filters on the Activity tab. You choose how long it keeps
  events, from 14 to 90 days (90 by default).

= ZP Security Pro =

ZP Security Pro is a separate plugin, sold at https://zpdock.com/security. It adds two
features that this plugin does not have: an IP allow / deny list (always let in or
always turn away an IPv4 or IPv6 address or range, with an optional expiry) and a CSV
export of the filtered activity log. Everything described above is complete in this
plugin and has no time limit.

== Installation ==

1. Install and activate the plugin.
2. Open **ZP Dock → ZP Security**.
3. Turn modules on or off on the Overview tab. Hardening, security headers, limit
   login attempts and the activity log are on after activation; the custom login
   URL is off until you set it up.

== Frequently Asked Questions ==

= I locked myself out. How do I get back in? =

Add `define('ZPDOCK_SECURITY_DISABLE', true);` to `wp-config.php`. It turns off the
login lockout and the custom login URL, so you can log in and fix the setting; remove
the line afterwards. The older `ZP_SECURITY_DISABLE` still works.

= Does it delete files from my WordPress install? =

No. ZP Security never deletes WordPress's own files. The only files it writes are its
rules in the uploads folder (see the next answer), and it removes those again when you
turn the tweak off.

= Does it write to my .htaccess? =

Only inside `wp-content/uploads/`, while the "Block PHP in uploads" tweak is on: it
writes a block marked `# BEGIN ZP Security` … `# END ZP Security` into
`wp-content/uploads/.htaccess` (and a `web.config` for IIS when the site has none), and
removes that block again when you turn the tweak off. The `.htaccess` in your site root
is never touched.

== External services ==

ZP Security connects to no external service. It sends no analytics, registers no account
and phones no home: the only HTTP requests it makes are to your own site. The unlock link
for a locked-out account and the confirmation link for a new login URL are sent by email
through your site's own mail setup. Nothing about your site or your visitors leaves your
server.

== Source code ==

The plugin ships the readable source of both of its compiled admin scripts:

* The ZP Security settings screens are built from `admin-ui/src/` (React and TypeScript,
  bundled with Vite) into `assets/admin-ui/`.
* The ZP Dock screen is built from `lib/zp-framework/admin-ui/src/` into
  `lib/zp-framework/assets/admin-ui/`.

To rebuild either one, run `npm ci && npm run build` in that directory (`admin-ui/` or
`lib/zp-framework/admin-ui/`). React itself is not bundled: it comes from WordPress
(`wp-element`). Every other dependency is listed in that directory's `package.json`.

== Changelog ==

= 1.0.3 =
* The activity log keeps as many days as you choose, from 14 to 90 (90 by default).
  There is no shorter limit for the free plugin.
* The "Remove readme.html" tweak is gone: ZP Security no longer deletes any WordPress
  core file. A value saved by an earlier version is ignored.
* The suggested nginx rule for blocking PHP in uploads uses the uploads address, so it
  is right on a site installed in a subdirectory.
* The plugin records its database version only after both of its tables exist, so a
  failed table creation is retried on the next admin page load.
* Request values used for the REST nonce and authorization checks, the unlock-link
  notice and the custom login address are unslashed and sanitized when read. A custom
  login address with non-Latin letters is not armed, because it could not be reached;
  use Latin letters, digits and dashes.
* Ready for wordpress.org: this plugin contains no Pro code (no IP list, no CSV
  export).
* The loading spinner's style is attached through WordPress's style queue instead of an
  inline style tag.
* Request values (redirect target, unlock and confirm tokens, client address headers)
  are unslashed and sanitized before use; wp-login.php actions are checked as
  WordPress itself resolved them, so an altered action cannot reach the hidden form.
* The uploads `.htaccess` block is written with WordPress's own `insert_with_markers()`,
  under the same `ZP Security` marker.
* Files are removed with `wp_delete_file()`, URLs parsed with `wp_parse_url()`, and the
  activity log's occasional clean-up is picked with `random_int()`; the two lockout and
  login-URL email subjects carry translator notes.
* The settings screen loads WordPress's own React instead of bundling a copy, so it is
  smaller and follows WordPress's React updates. ZP Security now requires WordPress 6.6.
* The plugin's stored names now start with `zpdock_`. Settings, IP rules, lockouts and
  the activity log move over by themselves on the first page load after the update;
  going back to an older version afterwards starts from defaults, so back up first.
  The rescue switch is documented as `ZPDOCK_SECURITY_DISABLE`; `ZP_SECURITY_DISABLE`
  keeps working.

= 1.0.1 =
* Maintenance release of the shared ZP Dock admin screen (Framework 0.5.0).

= 1.0.0 =
* First release.
* Hardening: switchable tweaks — file editors off, XML-RPC blocked, WordPress
  version hidden, user enumeration stopped for guests, PHP blocked in the uploads
  folder, Application Passwords off (optional).
* The uploads PHP block is written on activation too, including an activation from
  WP-CLI.
* Security headers: a fixed safe set on the front end and the login screen, and an
  optional HSTS header sent only over HTTPS.
* Limit login attempts per IP address and per user name, with escalating lockouts,
  a one-time unlock link by email, and lockout release from the Login tab. The login
  screen says whether an unlock link worked.
* Login error messages do not reveal whether a user name or email address
  exists, on the login form and on the lost-password form.
* Behind a proxy or CDN: the visitor's address is read from `X-Forwarded-For` only
  through the proxies you trust, with a Cloudflare preset, so a visitor cannot pick
  the address they are counted under.
* Custom login URL, armed only after you confirm it from an emailed link.
* Activity log of security events with filters.
