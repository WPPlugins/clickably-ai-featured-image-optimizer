=== Clickably – AI Featured Image & Cover Optimizer ===
Contributors: clickably
Donate link: https://clickably.org/
Tags: featured image, thumbnail, cover image, product image, ai image
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Rank and optimize featured images, post thumbnails & cover photos inside the Block Editor to pick your strongest visual before publishing.

== Description ==

**Clickably – AI Featured Image & Cover Optimizer** helps WordPress blogs, publishers, and WooCommerce stores pick the featured image that gets the most clicks — right inside the Block Editor.

### What It Does

1. **Pick Your Best Image:** Select 2–10 image options in the Featured Image panel. Clickably narrows them down to your top 2 covers automatically.
2. **Optimized for Your Audience:** On homepage cards, archive grids, and related-post thumbnails, real visitor engagement determines your winning cover.
3. **Fast & Lightweight:** Runs locally on your site with no external scripts or CDN bloat.
4. **SEO Safe:** Search engine crawlers always receive your main featured image, and your winning cover locks in automatically.

### Compatibility

* **All Standard WordPress Content Types:** Works with posts, pages, and custom post types (blogs, news, recipes, directories, listings, and WooCommerce product cards) that use standard WordPress featured images and post thumbnails in the Block Editor.
* **Themes & Builders:** Works with Block Themes, classic themes, Gutenberg Query Loops, and Elementor post grids.
* **Page Caching:** Automatically clears post and homepage caches on winner lock for WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, WP Fastest Cache, and SiteGround Optimizer.

== External services ==

This plugin connects to the external [Clickably](https://clickably.org/) service (`https://api.clickably.org`) to rank your featured images and track anonymous cover performance.

* **No personal data collected:** Clickably does not collect visitor IP addresses, cookies, or personal identifiers. A temporary non-personal `localStorage` entry (`clb_slot_*`, 7-day expiry) keeps the displayed cover consistent during a visit.
* **Opt-in connection:** Disabled by default. Nothing is sent until an administrator checks the consent box and clicks **One-Click Connect & Start** in settings. You can disconnect at any time.
* **What data is sent and when:**
  * **Site setup & cleanup:** Your site domain is sent when you connect, and removed automatically when you disconnect or uninstall the plugin.
  * **Image ranking:** Only the images you select in the Featured Image panel are sent when you click **Run** to pick your top covers.
  * **Cover optimization:** While active on a published post, the plugin syncs your cover status and collects anonymous view and click counts (using standard browser headers only for bot filtering).
  * **Optional Pro billing:** If an administrator clicks **Upgrade to Pro** or **Manage Subscription**, they are directed to [Polar.sh](https://polar.sh/), our payment provider ([Terms](https://polar.sh/legal/terms), [Privacy](https://polar.sh/legal/privacy)).
* **Usage limits:** Includes a free monthly usage allowance; active cover optimizations always run to completion.

This service is provided by Clickably: [Terms of Use](https://clickably.org/terms), [Privacy Policy](https://clickably.org/privacy).

== Installation ==

1. Upload the `clickably-ai-featured-image-optimizer` folder to `/wp-content/plugins/`, or install it directly from the WordPress Plugin Directory.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Go to **Clickably** in your WordPress admin menu and click **Connect**.
4. Open any post or page in the Block Editor and select your image options in the **Featured Image** panel.

== Frequently Asked Questions ==

= How do I set up and start using Clickably? =
Install and activate the plugin, go to **Clickably** in your WordPress admin menu, check the consent box, and click **One-Click Connect & Start**. No email, password, or manual API key is required. Then open any post in the Block Editor (Gutenberg) and use **Clickably • Cover Engine** inside the **Featured Image** panel.

= Does Clickably work with all WordPress themes? =
Yes. Clickably works with any standard WordPress theme, including Astra, Kadence, Blocksy, GeneratePress, Hello Elementor, and default block themes. It attaches cleanly to WordPress post thumbnails, Featured Image blocks, Query Loops, and archive/related-post cards.

= Is Clickably compatible with Gutenberg and Elementor? =
Yes. You rank and select your candidate covers directly inside the Gutenberg (Block Editor) Featured Image panel, and the selected covers work across Gutenberg Query Loops, Elementor Post Grids, WooCommerce product cards, and classic theme archives.

= Will Clickably slow down my website? =
No. Clickably is built to stay lightweight and fast. All scripts run locally from your site without loading heavy external files, cover images below the screen only load when needed, and once a winning cover is chosen, no extra tracking runs on that post.

= Does it work with caching plugins like WP Rocket and LiteSpeed Cache? =
Yes. Clickably works smoothly alongside page caching plugins like WP Rocket, LiteSpeed Cache, W3 Total Cache, SiteGround Optimizer, and Cloudflare without breaking your cache. When a winning cover is picked, it automatically refreshes the cache for that post and your homepage.

= Where is it used on my site? Does it change images inside the post body? =
No. It never touches images inside your post content. It only applies to preview thumbnails and cover cards on your homepage, archive grids, WooCommerce listings, and related-post cards shown below an article.

= Does this hurt SEO or Googlebot crawling? =
No. Search engine crawlers and bots always receive your canonical featured image, and your WordPress post thumbnail is automatically updated to the winning cover.

= Does Clickably collect visitor IP addresses, cookies, or personal data? =
No. Clickably is built with a strict zero-PII architecture: no visitor IP addresses, cookies, or personal identifiers are ever collected or stored.

= What happens when I uninstall the plugin? =
All plugin options (`clickably_site_id`, `clickably_api_token`, `clickably_cards_only`), post meta keys (`_clickably_mab_slot`, `_clickably_v1_id`, `_clickably_v2_id`, `_clickably_locked_winner`), transients, and scheduled cron hooks are removed cleanly via `uninstall.php`, and the connected site registration is deleted from the API.

== Screenshots ==

1. Select 2 to 10 image options inside the Block Editor to pick your best covers.
2. Review your top 2 covers side by side and click Apply.

== Changelog ==

= 2.2.0 =
* Added one-click **Upgrade to Pro** and **Manage Subscription** actions in Connection & Quota settings (zero-friction, no manual license keys).
* Simplified Monthly Usage display to a clean percentage bar and updated External Services disclosure for Polar.sh billing.

= 2.1.1 =
* Added WordPress.org `readme.txt`, `Text Domain` (`clickably-ai-featured-image-optimizer`), and `Requires at least` / `Requires PHP` plugin headers.
* Bundled local scripts with clean uninstall support.

For earlier version history, see `changelog.txt`.
