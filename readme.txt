=== Pingrid Connect ===
Contributors: themesic
Tags: community, boards, masonry, social, feed
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 2.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

The community engine behind Pingrid: boards, saves, follows, comments, a home feed and media tools. Pairs with the Pingrid theme or any theme.

== Description ==

Pingrid Connect turns your WordPress posts into a pinning community. Pins are ordinary posts, so the plugin never registers a custom post type - it relabels the built-in post as a "Pin", attaches board and topic taxonomies to it, and adds the community layer on top:

* **Boards and saving** - organise pins into boards and save any pin with one tap.
* **Follows and profiles** - follow people and topics; every member gets a profile with their pins and boards.
* **Comments** - a threaded, AJAX comment experience on every pin.
* **A home feed** - pins in date order, with a trending view alongside.
* **Media tools** - video pins, multi-image carousels, and a link-scraper that pulls the image and title from any URL.
* **Search** - search across pins, boards and people, with topic and board facets.

Designed to run with the Pingrid theme, but the engine is theme-agnostic: any theme that lists posts benefits from the boards, saves and feed it adds.

The free build covers the whole community experience. Advanced features such as a feed ranked on recency and engagement, visual search, AI tagging, watermarking, CDN offload, monetisation and moderation are available in a separate version at pingrid.themesic.com.

== Installation ==

1. Upload the `pingrid-connect` folder to `/wp-content/plugins/`, or install it from **Plugins > Add New**.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. For the full experience, install and activate the **Pingrid** theme. Any theme works, but Pingrid is built for it.
4. Visit **Pins** in the admin to add your first pin, or let members create pins from the front end.

== Frequently Asked Questions ==

= Do I have to use the Pingrid theme? =

No. The engine works with any theme that displays posts. The Pingrid theme is purpose-built for it and gives you the full Pinterest-style layout.

= Are pins a custom post type? =

No. Pins are ordinary WordPress posts. The plugin relabels the built-in post type as "Pins" and attaches the board and topic taxonomies to it, so your content stays portable and standard.

= What happens if I deactivate the plugin? =

Your posts remain. The community features (boards, saving, the feed) switch off, and a Pingrid theme falls back to a plain post feed.

== External Services ==

The only time this plugin contacts an external server is when a logged-in
member creates a pin from a web address ("save from a URL"). To offer images to
choose from, the plugin fetches that address from your server and reads its
page for images and a title. This happens only when a member pastes a URL and
asks for it. There is no background, bulk or automatic fetching, and no
analytics or "phone home" of any kind.

= The web page a member is pinning =

What is sent: an HTTP request to the exact web address the member entered, with
a Pingrid user-agent. No member name, email, IP address or site data is placed
in the request.

When: only at the moment a logged-in member who can create pins submits a URL
to pin from. Requests are rate-limited per member, and private, loopback and
reserved addresses are refused.

Service: whichever third-party website the member chose to pin from. That
site's own terms and privacy policy apply to it.

Everything else this plugin does is local to your own site.

The separate paid version at pingrid.themesic.com adds optional features -
a ranked feed and shared spam network (Pingrid Cloud), visual search (Google
Cloud Vision) and AI tagging (an AI provider of your choice) - that contact
further services. Each is off until you switch it on, needs credentials you
supply, and is disclosed in that version. None of their code ships in this
build.

== Changelog ==

= 2.0.1 =
* The Analytics, Leaderboard and Messages pages are no longer created by the free plugin; the Pingrid theme does not include those screens.
* Updated for WordPress 7.2.

= 2.0.0 =
* Split from the Pingrid theme into a standalone engine plugin.
* Pins are now the built-in post type; boards and topics are taxonomies on posts.
* Works with any theme, not just Pingrid.
* Added uninstall cleanup, and the plugin no longer rides on theme switching.

== Copyright ==

Pingrid Connect, Copyright (C) 2026 Themesic.
Pingrid Connect is distributed under the terms of the GNU GPL v2 or later.

Bundled resources:

* Starter images - core/data/starter-assets/pins/ - 30 sample photographs
  used by the starter content generator. Every one is released under CC0 1.0
  Universal (https://creativecommons.org/publicdomain/zero/1.0/), a
  public-domain dedication the Free Software Foundation lists as
  GPL-compatible. All were found through Openverse
  (https://openverse.org). Each file is listed with its source in
  core/data/starter-assets/CREDITS.txt.

All other code, markup and assets are original to this plugin and licensed
under the GNU GPL v2 or later.
