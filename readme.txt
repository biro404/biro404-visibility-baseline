=== BIRO 404 Visibility Baseline ===
Contributors: nenadddd1
Tags: noindex, robots, indexing, launch, handover
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.1.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Record what your site sends to search engines for your key pages on handover day. Get told only when that changes.

== Description ==

Most launch checklists look at one setting on one day. Real visibility problems usually arrive later and somewhere else:

* an SEO plugin update starts printing `noindex` on a group of pages,
* a staging push carries `noindex` over to the live site,
* a server or CDN rule sends `X-Robots-Tag: noindex`,
* a canonical tag still points at the staging domain,
* a key page quietly drops out of the sitemap, starts redirecting, or goes behind a password.

BIRO 404 Visibility Baseline checks the pages that bring you business the way an anonymous visitor gets them, and records the evidence: HTTP status and redirects, the `X-Robots-Tag` header, the robots meta tag, the canonical address, the matching robots.txt rule and sitemap presence. Optionally it asks once more with a Googlebot user agent, to spot servers that answer bots differently (off by default, because some firewalls block a non-Google address that uses that user agent).

On launch or handover day you approve the result as your **baseline**: "this is how it should be". After that, a daily check compares against it and only speaks up when something changes for the worse. A page you keep out of Google on purpose, such as a thank-you page, stays quiet, because it was already like that when you approved it.

= What you get =

* A clear verdict per page: can be indexed, hidden, or could not be checked.
* For every finding: what was found, why it matters, and what to do next, in plain language.
* The likely source of a `noindex`: the WordPress reading setting, your SEO plugin, the server header, or the theme.
* "Since baseline" column with before → after for every changed signal.
* A printable HTML report you can hand to a client, and the raw evidence as JSON.
* An admin notice when a key page gets worse, and an optional e-mail to the site administrator (off by default), once per problem.

= What it never does =

* It never changes a setting, file, robots.txt or meta tag. It only reads and reports.
* It never contacts any server except your own site. No account, no API key, no tracking, no paid upgrade.
* It never adds anything to the public side of your site.

= Fewer false alarms by design =

* Changes are compared as meaningful signals (noindex yes/no, status, canonical, robots decision, sitemap), not as raw text, so harmless SEO plugin output changes do not trigger alerts.
* A page that fails to load once is not reported. Two failed checks at least an hour apart are.
* Rate limiting (HTTP 429) and timeouts are treated as "could not be checked", like Google does, not as "hidden".
* A sitemap that could not be read completely shows sitemap presence as "unknown" instead of "missing".
* Directives aimed at other crawlers (for example `otherbot: noindex`) are not counted as a Google block.

== Installation ==

1. Install and activate the plugin.
2. Go to **Tools > BIRO 404 Visibility Baseline**.
3. Tick your key pages (services, prices, contact...) and save. The home page is always included.
4. Press **Check now** and read the results.
5. When the site is live and correct, press **Approve as baseline**.

== Frequently Asked Questions ==

= Is this what Google sees? =

It is what your server sends to an anonymous visitor (and, if you switch it on, to a request with Googlebot's user agent). It does not come from Google's network, so a firewall that recognises Google's IP addresses can still behave differently. For the final word, use URL Inspection in Google Search Console.

= Will it fix problems for me? =

No, on purpose. Every finding tells you where to make the change. The plugin never touches your settings.

= My host blocks requests a site makes to itself. =

Then pages show as "Could not be checked" instead of being reported as hidden. WordPress Site Health shows the same loopback problem; your host can enable it.

= Does it work with Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework? =

Yes. It reads their output on the page and names them as the likely source of a `noindex`. It does not change their settings.

= Does it send data anywhere? =

No. The optional e-mail alert is sent by your own WordPress to your own administrator address.

== Privacy ==

BIRO 404 Visibility Baseline makes HTTP requests only to the site's own address (home page, selected pages, robots.txt and the sitemap). It stores its settings, the latest check and the approved baseline in four options in your database, and removes them when the plugin is deleted. It does not use cookies, does not track visitors and does not send data to the plugin author or any third party.

== Screenshots ==

1. Key pages with verdicts, findings and next steps.
2. A change since the approved baseline, with before → after.
3. The printable client report.

== Changelog ==

= 0.1.4 =
* Renamed to BIRO 404 Visibility Baseline (plugin folder and text domain: biro404-visibility-baseline).
* The admin screen and the downloadable report now load their styles through the WordPress style API instead of inline style tags. No change in behaviour or stored data.

= 0.1.3 =
* Wording: the plugin description and the screen intro now say "what your site sends to search engines". The checks run from your own server, not from Google's network; use URL Inspection in Google Search Console for what Google itself sees. No change in behaviour or stored data.

= 0.1.2 =
* Packaging: removed the "Domain Path" header that pointed to a folder the plugin does not ship. Translations come from WordPress.org language packs. No change in behaviour or stored data.

= 0.1.1 =
* Fix: on hosts that allow it, a check now gets up to 45 seconds, so all ten key pages are checked on slower servers instead of the last ones being skipped.
* Fix: a guessed sitemap address that answers with an ordinary HTML page now counts as "no sitemap here", so a switched-off sitemap is reported instead of shown as unknown.
* Fix: a request cut short by the check's own time limit is shown as "not checked", never as "unreachable".
* Fix: once a baseline is approved, the summary on the screen and in the report counts only pages that got worse. A page hidden on purpose no longer turns the summary red, and a site-wide change (for example a sitemap that was switched off) is named as such.

= 0.1.0 =
* First version.
