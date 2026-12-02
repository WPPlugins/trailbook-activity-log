=== TrailBook - Activity Log ===
Contributors: lossmanndev
Tags: activity log, audit log, user activity, history, changes
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A calm, readable activity log: who changed which page, which plugins were updated or removed, and what changed in your settings.

== Description ==

**TrailBook answers everyday questions about a WordPress site: "Who changed this page?", "When was that plugin updated?", "Who deleted that?"**

TrailBook records the changes people make to a site, in plain sentences, and folds repeats together so the log stays short and easy to scan.

* **Readable.** "Anna updated the page About us", "WordPress updated the plugin WooCommerce from 9.1 to 9.2". No event codes, no severity levels.
* **No clutter.** Fourteen saves of the same page in an hour become one line: "14 saves since 13:10". Emptying the trash is one line, not fifty.
* **See what changed.** Edits link straight to WordPress's own revision compare screen, so you see the exact text that changed.
* **Private by default.** No passwords, no form data, no IP addresses (unless you turn them on). Old entries are deleted automatically after 30 days, 90 days or a year, unless you choose to keep them forever.
* **Quiet.** No emails, no dashboard widgets, no site-wide admin notices, no upsell pop-ups. It lives under Quiet Plugins > TrailBook in the admin menu, or on its own, under Settings or under Tools if you prefer, with your own name for it if you like ("Activity log").
* **Export to CSV.** Download exactly what the log screen shows (with your filters) for Excel, Numbers or Google Sheets.
* **Multilingual sites.** With Polylang or WPML, the log says which language a page is in: "updated the page Om oss (Svenska)".
* **Light.** One small database table of its own. It writes a row only when something changes.

= What gets logged =

* **Content:** pages, posts and custom post types created, edited, published, scheduled, unpublished, trashed, restored and deleted. Also templates, template parts, patterns and navigation from the site editor.
* **Media:** files uploaded and deleted.
* **Menus:** created, updated and deleted.
* **Plugins and themes:** installed, updated (with the old and new version), activated, deactivated, switched and deleted. Automatic updates are shown as done by WordPress.
* **WordPress itself:** core updates.
* **Users:** added, deleted, role changes, and email or password changes (that they changed, never the values).
* **Settings:** the core settings people care about, like the site title, homepage, permalinks, search engine visibility and who can register. You see the old and the new value.
* **Logins:** optional, off by default.
* **Custom order:** with PeckOrder - Post & Category Order, a line each time someone changes the order of a list ("changed the order of the pages"), and a "Restore the order from before this" link to put an earlier order back.
* **Link fixes:** with LinkHound - Broken Link Checker, one clear line per fix ("fixed a broken link on Pricing") with the old and new address and a link to the changes. And when a link to your own site breaks, LinkHound shows who trashed, unpublished or moved that page, and when, straight from the log (only to people who may see the log).

== External services ==

TrailBook does not use any external service and sends no data anywhere: no account, no API, no tracking, no update or license checks. The log stays in your own database.

Its screens contain a few ordinary links to quietplugins.com (the help page, the contact page and the Pro add-on page). They open only when you click them and are sent without a referrer.

== Installation ==

1. Install and activate the plugin.
2. Go to **Quiet Plugins > TrailBook**. Changes show up from the moment TrailBook is activated.
3. Optional: under the **Settings** tab, choose how long to keep history (30 days, 90 days, 1 year or forever) and which roles may see the log.

== Frequently Asked Questions ==

= Does it send data anywhere? =

No. Everything stays in your own database. TrailBook has no tracking, no account and no external requests.

= Will it slow down my site? =

It shouldn't. It only writes a row when something is changed, and it uses its own small table. Old entries are cleaned up once a day by a WordPress scheduled task.

= Who can see the log? =

Administrators. You can also allow other roles (custom roles too) under Quiet Plugins > TrailBook > Settings. Only administrators can change the settings.

= Does it log what was changed in a page? =

It logs that the page changed and which parts (title, content, excerpt, slug, parent). The "See what changed" link opens WordPress's own revision compare screen, so the actual text is never copied into the log.

= Why is there no "failed login" log? =

TrailBook is about changes to your site. Failed logins belong in a security plugin.

= Is there a Pro version? =

TrailBook Pro is a separate add-on from quietplugins.com. It adds instant alerts, scheduled client reports and a private log. Everything described on this page is in the free plugin and works without it.

= What personal data does it store? =

TrailBook stores the name and role of the person who made a change, and nothing else about them unless you turn on IP addresses (or the login log). Entries are deleted automatically after the period you choose (30 days, 90 days or 1 year), or kept if you choose "Forever".

It works with WordPress's own privacy tools: Tools > Export Personal Data includes the log lines a person appears in, and Tools > Erase Personal Data removes their name and IP address from the log (the lines stay, as "A deleted user"). When a user account is deleted, their past lines keep their name, because the log is a record of what happened to the site. It also adds a suggested paragraph to your privacy policy guide. Whether your site as a whole meets the privacy rules that apply to it depends on more than one plugin.

== Screenshots ==

1. The activity log: who changed what, grouped by day. Repeats are folded into one line.
2. Filter by kind of change, person and date. Here: plugins, themes and WordPress updates.
3. Settings: how long to keep history, who can see the log, and the optional extras.

== Changelog ==

= 0.1.2 =
* A link to leave a review on WordPress.org at the bottom of TrailBook's screen.

= 0.1.1 =
* "Forever" is a choice under "Keep history for".

= 0.1.0 =
* First release.
