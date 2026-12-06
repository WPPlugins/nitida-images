=== Nitida Images - WebP and AVIF Converter, No Cloud, Originals Untouched ===
Contributors: canberky
Tags: webp, avif, image optimization, images, performance
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Converts your JPEG and PNG images to WebP and AVIF, in your browser or on your server. No cloud, no credits. Your original files are never changed.

== Description ==

Nitida Images makes a smaller copy of every JPEG and PNG in your Media Library and serves it to browsers that support it. The copy sits next to the original: `photo.jpg` gets `photo.jpg.webp` and `photo.jpg.avif`. Your original files are never changed, moved or deleted, and you can remove every copy again with one click.

Nothing is sent to a cloud service. There are no credits, no accounts and no monthly limits.

= Two ways to convert =

* **Browser engine.** Your browser does the work, using the image encoder that ships with WordPress 7.1 and later. It needs WordPress 7.1+ and an HTTPS site (or localhost). It works on any host, even when the server has no WebP or AVIF support. Keep the Nitida Images screen open while it runs.
* **Server engine.** WordPress converts the images with the image library on your server (Imagick or GD). New uploads are converted in the background. For a bulk run on existing images, keep the Nitida Images screen open.

The default setting picks the browser engine when it is available and falls back to the server engine on its own.

= Your originals stay as they are =

* Only the `.webp` and `.avif` copies are written. The original file is never opened for writing.
* Copies are kept only when they are smaller than the original.
* Animated PNG files are skipped, so they keep their animation.
* Copies are checked before they are saved (file type, size and dimensions).

= Delivery =

* **Rewrite rules (Apache and LiteSpeed).** Nitida Images adds a marked block to the `.htaccess` file at your site root, above the WordPress block, and a small block with the content types to `uploads/.htaccess`. Browsers that accept AVIF or WebP get the smaller file at the same URL, and only while the original file exists. Rules of security plugins (for example "no PHP in uploads") keep working. A self-test checks that it works. If the test fails, the blocks are removed again and the plugin switches to the picture tag.
* **Picture tag.** Images in your content are wrapped in a `<picture>` element with AVIF and WebP sources. The original `<img>` stays exactly as it was, so browsers without support show it unchanged. This works on any server, behind any CDN, and when there is no `.htaccess`.
* **Nginx.** Nginx does not read `.htaccess`. The screen shows a short snippet you can add to your server configuration, or you can use the picture tag.

= Restore =

* Restore one image from the Media Library, or all images from the Nitida Images screen.
* Restoring deletes only the copies Nitida Images made, and the plugin's records. A `.webp` or `.avif` file from another plugin is never deleted. After "Restore all" the uploads folder is as it was before, and the `.htaccess` blocks are removed.
* Deleting an image in WordPress also deletes its copies.

= Settings =

* Formats: AVIF and WebP, or only one.
* Quality: balanced, high or small file size.
* Optional maximum size for new uploads. WordPress keeps the original.
* Remove EXIF and other metadata from the copies.
* Convert new uploads automatically.

= WP-CLI =

* `wp nitida-images optimize [--id=<id>] [--limit=<n>]` converts images with the server engine.
* `wp nitida-images status` shows the totals and the savings.
* `wp nitida-images restore [--id=<id>] [--all] [--yes]` removes the copies.

= Need more? Nitida Images Pro =

Nitida Images Pro adds smart quality, unattended background bulk, folders, CDN rewriting and WooCommerce priority. Details are on [getnitida.com](https://getnitida.com/images/).

= Privacy =

Nitida Images does not track visitors, does not set cookies and makes no external requests. The only request is a loopback self-test to your own site's uploads URL, when rewrite delivery is set up. Nothing leaves your site.

== Installation ==

1. Install and activate the plugin.
2. Go to **Media > Nitida Images** and choose **Start**. New uploads are converted on their own.
3. Open a page in a private window and check the Network tab: images now load as AVIF or WebP.

== Frequently Asked Questions ==

= Does it change my original images? =

No. Only `.webp` and `.avif` files are added next to them. Your JPEG and PNG files are never changed.

= Which engine should I use? =

Leave it on automatic. The browser engine needs WordPress 7.1 or later and HTTPS, and runs while the Nitida Images screen is open. The server engine needs WebP or AVIF support in the server's image library, and it also converts new uploads in the background.

= Why does the bulk run stop when I close the tab? =

In the free plugin the bulk run works while the Nitida Images screen is open. New uploads are converted in the background. Nitida Images Pro runs the bulk in the background.

= Does it work on Nginx? =

Yes. Use the picture tag (the default when `.htaccess` is not read), or add the snippet shown on the Nitida Images screen to your Nginx configuration.

= Does it work with a CDN? =

Yes, with the picture tag, which needs no server rules. A CDN that caches by URL only, without looking at the Accept header, can serve the wrong format with rewrite rules, so the plugin uses the picture tag when it sees Cloudflare. CDN rewriting is part of Nitida Images Pro.

= How do I get rid of the copies? =

Use **Restore all** on the Nitida Images screen, or `wp nitida-images restore --all`. Your originals are not touched. To remove everything when you delete the plugin, turn on "Delete all data when the plugin is deleted" first.

= What happens if I deactivate or delete the plugin? =

Deactivating removes the `.htaccess` blocks, so the site serves the original files again. The copies and settings stay. Deleting the plugin removes the settings and the `.htaccess` blocks, and the copies only if you turned on the delete option.

= Why was a copy skipped? =

The most common reason: the WebP or AVIF file was not smaller than the original. Animated PNG files, and images the server cannot read, are skipped too. The Media Library column shows the reason.

== Screenshots ==

1. Converting the media library in the browser with four parallel workers. The images never leave the site.
2. After the run: every image has its WebP and AVIF copies, and delivery through rewrite rules is tested and on.
3. The Nitida column in the media library: the saving per image and a one-click restore.
4. Settings: formats, quality, camera data, new uploads, the engine and the delivery mode.

== Changelog ==

= 0.1.2 =
* Security: deleting an image also deletes the .webp and .avif copies another plugin left next to its files, so they do not stay public. An upload of its own is never touched.
* Delivery set up from WP-CLI or a system cron no longer falls back to picture mode only because the server name is unknown there: the self-test decides.
* The move from another plugin also finds its rules in the site root .htaccess when WordPress is in a subfolder.
* Core files are no longer loaded where WordPress has already loaded them.

= 0.1.1 =
* Security: the rewrite rules moved from `uploads/.htaccess` to the site root `.htaccess`. A rewrite block in uploads switched off the root's own rewrite rules there, such as a security plugin's "no PHP in uploads". Sites set up by 0.1.0 are moved over right after the update, also an automatic one.
* Security: a copy is only served while its original exists, and deleting an image also deletes the copies that were taken over from another plugin. After an edit in the image editor, the copies of the old file are removed.
* Security: an upload can no longer take a copy's name (photo.jpg.webp becomes photo-jpg.webp), so it cannot be served in place of another user's image. The screen warns about older uploads with such a name.
* Security: users who may upload but not manage the plugin queue a conversion for the background run instead of running it at once; one server conversion at a time.
* Error messages in the media list no longer show server paths. A Cloudflare header only counts on requests of a user who manages the plugin.

= 0.1.0 =
* First release.
