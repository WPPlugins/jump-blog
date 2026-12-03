=== Jump Blog ===
Contributors: paolivalter
Tags: seo, blog, ai, content, autopilot
Requires at least: 5.3
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects your site to the Jump Blog service, which writes SEO articles and publishes them as real WordPress posts, automatically.

== Description ==

Jump Blog writes SEO articles about your business and publishes them on your blog as real WordPress posts, with cover image, categories and SEO title and description. Regular, well-structured articles help your whole site rank better on Google and appear in the answers of AI assistants such as ChatGPT and Gemini.

This plugin is the connector between your WordPress site and the Jump Blog service at [jumpblog.com.br](https://jumpblog.com.br). The articles are written by the Jump Blog service, not by the plugin: you need a Jump Blog account. The service is a paid subscription with a free trial; the plugin itself is free.

What the plugin does on your site:

* Gives you a private connection key (Settings > Jump Blog).
* When you open Settings > Jump Blog, creates a dedicated "Jump Blog" user with a limited, content-only role. All the work of the service runs as this user, never as an administrator: it can write, publish and update posts, add a post category when no existing one fits, upload images and, for Jump SEO, edit WooCommerce products. It cannot log in, delete content, or manage plugins, themes, users, settings or files, and post content is filtered like for any non-administrator author.
* Receives the articles from Jump Blog and saves them as normal posts, with images in the Media Library, in the post category that best fits each article (a new category is added only when none fits; categories are never edited or deleted).
* Saves the SEO title, meta description and focus keyword in Rank Math, Yoast SEO or All in One SEO, when one of them is active.
* If no SEO plugin is active, prints the SEO title and meta description for the posts and WooCommerce products updated by Jump Blog.
* Only when you click the button in Settings > Jump Blog: creates a "Blog" page and adds it to the main menu, if your site does not already show the posts somewhere. Existing pages with content are never changed.
* Optional (Jump SEO): improves the titles, descriptions and image alt text of your WooCommerce products, only if you enable it in your Jump Blog account. Every change can be undone from Jump Blog.

No application passwords are needed, and it works even when a security plugin blocks the public REST API.

= How to connect =

1. Install and activate the plugin.
2. Open Settings > Jump Blog (this creates the limited "Jump Blog" user) and copy your key.
3. In Jump Blog open Connect site > WordPress, enter your site address and paste the key.

== External services ==

This plugin connects your site to Jump Blog, an external service run by the plugin author at https://jumpblog.com.br. It is needed to receive the articles written by the service.

* The plugin itself does not send data on its own. The Jump Blog servers contact your site at `https://your-site/?jumpblog_api=1`, only with the private key you copied, to publish articles, upload their cover images, read your pages, categories, tags and products (for internal links), add a post category when none fits, update your WooCommerce products only if you use Jump SEO, and save SEO data. Every other request is refused by the plugin.
* In those requests your site returns to Jump Blog: the site name, tagline, address and WordPress version, the IDs and links of the posts and images it created, your post categories and tags, and, only for Jump SEO, the name, description, images and SEO fields of your published and private products (hidden products are never changed).
* The "Open Jump Blog" button in the settings page simply opens jumpblog.com.br in your browser.

The service can only make the requests listed above, as the limited "Jump Blog" user. It cannot perform administrative actions on your site.

You can stop the connection at any time by creating a new key or by deactivating the plugin.

Jump Blog terms of service: https://jumpblog.com.br/?r=termos
Jump Blog privacy policy: https://jumpblog.com.br/?r=privacidade

== Frequently Asked Questions ==

= Is Jump Blog free? =

The plugin is free. The Jump Blog service that writes the articles is a monthly subscription with a 15-day free trial.

= Does it work with my SEO plugin? =

Yes: Rank Math, Yoast SEO and All in One SEO are filled in automatically. Without an SEO plugin, Jump Blog prints the SEO title and description itself.

= Can I edit or delete the articles? =

Yes. They are normal WordPress posts: you can edit or delete them like any other post. Deleting the plugin removes only its settings, never your posts.

= Who can use the connection key? =

Only who has the key. Keep it private; if you think someone else has it, click "Create a new key" in Settings > Jump Blog. Even with the key, only content requests are possible, and they run as the limited "Jump Blog" user.

= Why is there a "Jump Blog" user on my site? =

The connection runs as this user, which has a content-only role and cannot log in. The articles are signed by the site administrator, so readers do not see the technical user. When you delete the plugin the user is removed and anything it still owns, such as the cover images, is assigned to an administrator.

== Changelog ==

= 1.3.1 =
* The connection now runs as a dedicated "Jump Blog" user with a content-only role, never as an administrator.
* Activation no longer changes the site: it only creates the connection key. The limited user is created when you open Settings > Jump Blog, and the Blog page only when you click its button; existing pages with content are never used.
* All data received from the service is sanitized before use.
* New articles are signed by the site administrator, not by the technical user.
* Each new article is filed in the post category that fits it best.

= 1.3.0 =
* The connection key accepts only the requests Jump Blog needs (posts, cover images, reading pages, categories and products, WooCommerce products for Jump SEO); everything else is refused.
* New service address jumpblog.com.br.
* Settings removed when the plugin is deleted.
* Security and code quality improvements.

= 1.2.0 =
* SEO title and meta description for posts and WooCommerce products even without an SEO plugin.

= 1.1.0 =
* Creates the Blog page and adds it to the main menu automatically.

= 1.0.0 =
* First release.
