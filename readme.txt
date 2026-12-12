=== ReadRankAI Connect ===
Contributors: readrankai
Tags: seo, schema, publishing, content, ai
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects your site to ReadRankAI Rank Agents: publish and schedule posts, fill SEO fields, add images and schema, apply fixes you approve.

== Description ==

ReadRankAI Rank Agents write articles for your website and find fixes for the pages you have. This plugin lets an agent work with your site through one connection key instead of a WordPress application password.

**This plugin needs a ReadRankAI account.** It does nothing on its own: it is the connection between your site and the Rank Agents in your ReadRankAI account at https://readrankai.com. The connection key comes from a Rank Agent, and Rank Agents are part of the paid Pro, Business and Agency plans. The free ReadRankAI plan has no Rank Agents, so it cannot connect this plugin. See "Is it free?" below.

With the plugin, an agent can:

* Create, update and schedule posts with an author, categories and tags.
* Fill in the title, meta description and focus keyword of Rank Math or Yoast SEO.
* Upload the featured image to your media library with alt text.
* Add Article and FAQ schema (JSON-LD) to the posts it writes. When Rank Math or Yoast is active they already print Article schema, so the plugin adds only the FAQ schema.
* Read your existing posts, to suggest internal links and to refresh older articles.
* Update an existing post you chose to refresh, keeping the version before it so one click in ReadRankAI puts it back.
* Publish articles from the ReadRankAI Article Writer, and update a published post from the SEO Optimizer or GEO Optimizer, through the same connection.
* Learn within a minute when a post is published, scheduled, moved to the trash, deleted or edited.
* Apply the fixes you approve in the ReadRankAI Fix Center to a published post or page: the Rank Math or Yoast SEO title and description, image alt text, Article and FAQ schema, and the canonical address. Your site keeps a copy of every value a fix replaced, and one click in ReadRankAI puts it back. Alt text inside the content is saved as a new revision. On Elementor pages the fixes are made in Elementor's page data (alt text and heading levels).

= The ReadRankAI Agent user =

Connecting lets ReadRankAI create and edit posts, pages and media as the ReadRankAI Agent user, which the plugin adds to your site when you click Connect. ReadRankAI never acts as an administrator. The user has its own role, ReadRankAI Agent, with content rights only: write and publish posts, edit posts, pages and media (also those of other authors, so fixes can reach your existing pages and images), upload files and read private posts (so a post you made private shows as private in ReadRankAI, not as deleted; of another author's private post it sees only the status, and it cannot edit it). It cannot change plugins, themes, users or settings, cannot delete anything, cannot create categories, cannot save scripts, iframes or other unfiltered HTML, and cannot log in (no password login, no application passwords, no password reset). Even if someone gives this user more rights, the plugin lets it use only the ones above. Disconnect takes its role away immediately, and deleting the plugin deletes the user.

New posts are saved with the administrator who clicked Connect as their author, unless the agent is set to publish as another author.

Because the ReadRankAI Agent user cannot save unfiltered HTML, WordPress checks everything it saves (kses). When a post you already have holds HTML this user cannot save, such as an embedded iframe or a script, ReadRankAI does not change its title, content or excerpt, so nothing in it is stripped; it says so, and changes only the SEO fields, schema or image alt text. Password-protected posts are never read or changed.

What the key can reach: posts (the "post" type), media uploads, categories, tags, the list of authors (id and display name) and the SEO fields above. For the weekly site check it can also read, never change, your published posts and pages with their SEO title, description, canonical and robots settings, image alt texts and headings. It changes a page only for a fix you approved in the Fix Center (the fields listed above). No answer of the plugin carries the full text of a post or page or a post password (see External services for exactly what is read).

Every request between your site and ReadRankAI is signed with the key (HMAC-SHA256 with a timestamp), and each signed request can be used only once. Requests older than five minutes are refused.

The plugin adds no ads, no notices outside its own settings page, and nothing visible on your site apart from the schema in the page head.

== External services ==

This plugin connects to ReadRankAI (https://readrankai.com), the service whose Rank Agents write the articles and find the fixes. Without it the plugin does nothing. Nothing is sent before an administrator pastes a connection key and clicks Connect.

The plugin sends these messages to https://readrankai.com/wp-connect.php, each signed with the connection key:

* Connect, and a daily health report. When: you click Connect or Check connection, the plugin is activated again on a site that was connected, and once a day while connected. What: the plugin version, the WordPress and PHP versions, which SEO plugin is active and its version, the site address, name and time zone, whether pretty permalinks are on, the user id and display name of the administrator who connected (the default author), the id and display name of the ReadRankAI Agent user and what it may do (publish, upload, edit others' posts, create tags), and which schema the plugin prints. Why: so ReadRankAI knows the site is connected, shows its state in Agent settings, and publishes with the right author and SEO plugin.
* Post status changes. When: a post is published, scheduled, moved to the trash, deleted or edited on your site (not for changes ReadRankAI made itself). What: the post id, its status, its address (when published), its publish and modified dates, and the ReadRankAI reference stored on posts it created. Not its title or content. Why: so the agent's calendar and article list match your site, and it never works on a post you removed.
* Deactivate and Disconnect. When: the plugin is deactivated, or you click Disconnect. What: only a message saying so. Why: so the agent stops using the plugin and goes back to the application password, if it has one.

After Connect, ReadRankAI also reads and writes posts and pages through this plugin's REST routes (under /wp-json/readrankai/v1/), with requests signed with the key. Before Connect the routes answer nothing.

* What it reads, only for what the agent asks: the titles, excerpts, addresses, dates, word counts, authors (id and display name), categories, tags, featured images and SEO fields of posts and pages; from the content of published posts and pages, the text of every heading and every image with its address, alt text and caption; the names of the categories and tags; the id and display name of each user who can publish posts; and which pages are the front page and the posts page. The answers never carry the full text of a post or page or a post password, and nothing from the content or excerpt of a password-protected post.
* What it writes: the posts it creates (title, content, excerpt, SEO fields, featured image and schema), the posts you chose to refresh, and the fixes you approve. Your site keeps a copy of each value it replaces, so one click in ReadRankAI puts it back.
* Why: to write and publish the articles, suggest internal links, refresh older posts and find and apply fixes.

ReadRankAI's terms of service: https://readrankai.com/terms-of-service/
ReadRankAI's privacy policy: https://readrankai.com/privacy-policy/

== Installation ==

1. In WordPress open Plugins, Add New Plugin, search for "ReadRankAI Connect", click Install Now, then Activate.
2. In ReadRankAI open Rank Agents, the agent for this site, Agent settings, and copy the connection key.
3. In WordPress open Settings, ReadRankAI Connect, paste the key and click Connect.

If the plugin is deactivated or removed, the agent goes back to the application password it was connected with (if any) and says so in Agent settings.

== Frequently Asked Questions ==

= Do I need an account? =

Yes. The plugin connects your site to a Rank Agent in your ReadRankAI account (https://readrankai.com), and does nothing without one. The connection key you paste comes from that agent's Agent settings.

= Is it free? =

The plugin is free. The ReadRankAI service it connects to has a free plan and paid plans. Rank Agents, which this plugin works with, are part of the paid Pro, Business and Agency plans. The free plan has no Rank Agents, so it cannot connect this plugin.

What each plan includes, with its current limits and prices: https://readrankai.com/pricing/

= Which user are posts saved as? =

The author of a new post is the administrator who clicked Connect, unless the agent is set to publish as another author. The work itself is done by the ReadRankAI Agent user, which has content rights only (see "The ReadRankAI Agent user" above).

= Can ReadRankAI change my plugins, users or settings? =

No. It works only as the ReadRankAI Agent user, whose role holds content rights only, and the plugin has no route for anything else. It cannot log in to your site either.

= Does it work without Rank Math or Yoast? =

Yes. Posts get Article and FAQ schema from this plugin, and the SEO title and description fields are skipped.

= How do I stop it? =

Click Disconnect in Settings, ReadRankAI Connect, or deactivate the plugin: from that moment signed requests are refused and the ReadRankAI Agent user has no role. When you rotate the key in ReadRankAI, the old key stops working there at once, and your site drops it the next time it hears from ReadRankAI that the key is gone (the next status message or daily health report, or when you click Check connection). Paste the new key to connect again. A temporary problem on ReadRankAI's side never removes the key.

= What happens to my data when I delete the plugin? =

Deactivating keeps the settings, so activating again reconnects. Deleting the plugin removes everything it stored: the key and its settings, its scheduled events, its table of used request ids, the ReadRankAI reference on posts, the Article and FAQ schema it printed, the saved copies used for rollbacks, and the ReadRankAI Agent user with its role (the images it uploaded go to the administrator who connected). Your posts, images and the fields of your SEO plugin stay.

== Screenshots ==

1. Settings, ReadRankAI Connect before connecting: paste the connection key from Agent settings in ReadRankAI.
2. Connected: the agent's name, the ReadRankAI Agent user it works as, the default author of new posts, and your SEO plugin.
3. When ReadRankAI refuses the connection, the settings page says why in plain words, with the details for support.
4. In ReadRankAI, the agent's Plugin settings show the site as connected, with the plugin version and the last contact.

== Changelog ==

= 1.3.3 =
* Tested with WordPress 7.2.
* Readme: screenshot 4 shows the agent's Plugin settings in ReadRankAI as they look now. Nothing else changes.

= 1.3.2 =
* The site drops its key only when ReadRankAI says the key was revoked (rotated, disconnected or its agent deleted). When ReadRankAI has a temporary problem of its own, the key stays and the settings page says to check again in a few minutes.
* Readme: the plan details now point to the ReadRankAI pricing page instead of listing limits that change.
* Readme: says the Article Writer and the SEO and GEO Optimizers publish through the same connection.

= 1.3.1 =
* ReadRankAI now works as its own ReadRankAI Agent user with content rights only, never as the administrator who connected. The user cannot change plugins, themes, users or settings, cannot delete anything, cannot save unfiltered HTML and cannot log in. Disconnect takes its role away at once; deleting the plugin deletes it. The administrator who connected stays the default author of new posts.
* Every route checks the right it needs, and every change checks the exact post, page or image: image alt text is changed only on images the user may edit.
* No answer carries the full text of a post or a post password any more, and password-protected posts are never read or changed. The unused route posts/get is gone.
* When a post holds HTML the ReadRankAI Agent user cannot save (an iframe or a script), its title, content and excerpt are left as they are instead of being stripped, and ReadRankAI is told why; SEO fields, schema and alt text are still changed.
* Tags and categories are checked as in WordPress core: each existing one with assign_term, a new tag with assign_terms. A category that does not exist is never created and is named in the reply.
* A search finds a password-protected post only by its title, never by its content, and private posts the ReadRankAI Agent user cannot edit are never listed or counted.
* Suggested text for your privacy policy (Settings, Privacy) says what the plugin sends to ReadRankAI and what ReadRankAI reads and writes through it.
* Failed status messages are retried with a single cron event five minutes later, scheduled only while messages wait, instead of a recurring five minute schedule.
* Replies to ReadRankAI are WordPress REST responses, signed as before.
* An uploaded image is saved only if WordPress reads it as a real JPEG, PNG, WebP or GIF image of the type sent; the file name and extension are set by the plugin, and only these four types can be saved while it uploads.
* When ReadRankAI says it no longer knows the key (rotated or removed there), the site drops it at once.

= 1.3.0 =
* Fix Center rollbacks: your site keeps its own copy of every value a fix replaced, and a rollback puts back that copy. For fixes applied by an earlier version, only the values the fix could have changed are put back, cleaned first.
* The scheduled retry and health events run only while the site is connected, and stop on Disconnect.
* Deleting the plugin now removes everything it stored, on every site of a network.
* The message after Connect, Check connection or Disconnect shows once and can be dismissed.
* Ready for the WordPress.org plugin directory.

= 1.2.0 =
* Update an existing post: when ReadRankAI finds that your site already has an article on a topic and you choose "Update that post", the plugin keeps the post as it is now (a WordPress revision, plus the excerpt, featured image, SEO fields and schema a revision does not keep), then updates its title, content, excerpt, featured image and SEO fields. The slug, status, date, author, categories and tags stay. One click rolls it all back. Posts built with Elementor are not updated (their page is Elementor data), and nothing is changed on them.

= 1.1.1 =
* Elementor pages: the site check reads the images and headings Elementor shows, and Fix Center fixes set alt text (the media library's alt, or the widget's own for images inserted from a URL) and heading levels in Elementor's page data, each with a one-click rollback.

= 1.1.0 =
* Fix Center: applies the fixes you approve (SEO title and description, image alt text, Article and FAQ schema, canonical) to published posts and pages, each with what it replaced, and rolls them back on request. FAQ schema is now printed on pages too.

= 1.0.4 =
* Read only: the weekly site check reads your published posts and pages (SEO title, description, canonical, robots, image alt texts, headings) to find fixes. Nothing is changed.

= 1.0.3 =
* Comments can be switched on or off for the posts ReadRankAI sends (Publishing settings in ReadRankAI).

= 1.0.2 =
* Works on hosts that remove custom HTTP headers: the signature now travels inside the request (in its body, or in the address as a fallback), in both directions. Requests signed with headers are still accepted.

= 1.0.1 =
* When ReadRankAI refuses the connection, the settings page shows why: a different key, a request changed or emptied on the way, removed headers, or a clock difference.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.3.3 =
Tested with WordPress 7.2. Nothing changes in how the plugin works; your connection and settings stay.

= 1.3.2 =
A temporary problem on ReadRankAI's side no longer removes your connection key. Your connection and settings stay.

= 1.3.1 =
ReadRankAI now works as a ReadRankAI Agent user with content rights only, never as an administrator. Your connection stays; new posts keep the same default author.

= 1.3.0 =
Safer Fix Center rollbacks, scheduled events only while connected, and a full clean-up when the plugin is deleted. Your connection and settings stay.
