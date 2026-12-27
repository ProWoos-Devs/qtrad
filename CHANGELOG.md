# Changelog

All notable changes to **qTrad** are documented in this file. From 1.3.0 on, the same entries appear in the Changelog section of `qtrad/readme.txt`. Versions 1.0.0 to 1.2.1 are the builds made before this repository existed.

## [1.14.10] - 2026-12-27

- Sites with the language in the query (?lang=de), which includes sites with plain permalinks: links to pages, to numbered pages of posts, lists and comments, to feeds and to authors are built correctly. Before, WordPress's additions ended up behind the language, as in /category/news/?lang=de/page/2/. Some of these links only worked through a redirect, others led to the home page or to page 1. Addresses published in the old form are redirected to the right page.
- Sites with the language in the query: links use the translated base of a category, tag or post type directly instead of through a redirect (not with /index.php/ permalinks).
- Sites with the language in the query: page 2 and later of a category, tag or author no longer name page 1 as their canonical address and translations.
- Sites in a subdirectory with the language in the path, as in /blog/de/: the links to page 2 and later of lists no longer lead to a page that does not exist.
- Sites on a port of their own, such as development servers, with translated slugs: page 2 of a list no longer redirects to an address without the port.

## [1.14.9] - 2026-12-27

- Complianz: the cookie banner, the text on blocked content, the cookie policy with its checkboxes and content that waits for consent are shown in the visitor's language instead of with raw language markers. The banner's policy links lead to the page in that language.
- Complianz: a choice made in one language counts for all languages of the site. On sites with the language in the path, a denial made while browsing under a language path is kept for the whole site, and visitors who only gave their consent there are asked once more.
- Thanks to @leslierad for reporting the Complianz problem.

## [1.14.8] - 2026-12-25

- Undo and redo no longer mix languages. In the block editor, undoing past a change of language takes you back to that language with its own text; before, the text of one language could end up in, and be saved as, another. In the classic visual editor, undo stays within the language on screen.
- Block editor: Save and Publish stay available while a language without texts is on screen, as long as another language has some. The last text of a language can be removed and saved there too.
- Classic editor: a "more" tag added or removed at the very end of a text is saved when it is the only change.
- Block editor: after a save, texts somebody else changed in the meantime are up to date in every field and language, so editing them no longer asks which version to keep.

## [1.14.7] - 2026-12-24

- Classic editor: an autosave of a draft keeps the translations. Before, it left only the language on screen in the title, content and excerpt.
- Media: saving on the media edit screen keeps the other languages of the title, and the language buttons also switch the description and the caption.
- The editors save only the texts you changed. A translation somebody else, or a translation tool, saved while your editor was open is no longer overwritten. If you both changed the same text, the block editor asks which version to keep; the classic editor keeps the stored one and shows you yours. Both tell you when an autosave of a draft finds such a change.
- Edits in a language that is not on screen are always saved: in the block editor also when you switch back before saving, in the classic editor also when the language on screen is still empty, and in previews. A title that equals the title in another language is saved too.
- Classic visual editor: looking at a text written without paragraph tags no longer joins its paragraphs, and text typed in the Text tab is kept when you open the Visual tab for the first time.
- HTML entities, such as those that show a tag in a text about HTML, stay as written in the languages you are not editing.
- `wp_update_post()` with `qtrad_language` changes that language or nothing: capitals are accepted, a language that is not enabled no longer replaces the text (the action `qtrad_language_rejected` reports it), and raw editor mode makes no difference. It also works for media, and for their captions and descriptions in the REST API. The new function `qtrad_update_post_translation()` returns an error instead.
- The REST API answers 400 when a title, content or excerpt is sent for a language that is not enabled. Before, it changed another language.
- Translated slugs: the first ones of a site written straight to the database are found within a day, or at once with `do_action( 'qtrad_refresh_slugs' )` after the import.

## [1.14.6] - 2026-12-24

- Faster pages under translated slugs on large sites: qTrad finds the post or term of a translated address in a small index table instead of searching post meta. It builds the table in the background and keeps it up to date; until it is complete, everything works as before.
- A translated slug written straight to the database, by an import for example, is added to the index the first time somebody asks for its address, on sites that already had translated slugs.
- Uninstalling removes the index table. It holds nothing that is not in the post and term meta.

## [1.14.5] - 2026-12-23

- Faster language filters on large sites: listings that hide untranslated posts, archive languages, sitemaps, the Missing in filter and the dashboard's Translations box read a small index table of missing translations instead of searching post meta. qTrad builds it in the background and keeps it up to date; until it is complete, everything works as before.
- Uninstalling removes the index table. It holds nothing that is not in the posts.

## [1.14.4] - 2026-12-02

- Tested with WordPress 7.2 and PHP 8.6.
- PHP 8.6: WooCommerce emails no longer use spl_object_hash(), which PHP 8.6 deprecates.

## [1.14.3] - 2026-12-02

- A PHP script that loads WordPress outside a web request, such as a command-line script or WordPress Playground, is no longer sent to a language address, which ended it before it finished.

## [1.14.2] - 2026-12-01

- LearnDash LMS: a quiz email whose category name contains the quiz name names both correctly.
- Pages also tell their language to background requests sent as request objects or to relative addresses below a base element.

## [1.14.1] - 2026-12-01

- LearnDash LMS: quizzes are checked in the language of the page they are taken on, also when the browser sends no referrer and the student last visited the site in another language or has it open in another tab. Pages tell the background requests of integrations their language.
- LearnDash LMS: the quiz emails name the quiz and its categories once, in the recipient's language, when the email template has language markers of its own.
- LearnDash LMS: an image, audio or video added to an answer with its "add media" button goes into the language being edited and is kept on save.
- LearnDash LMS: the Quiz Builder's list of existing questions and its search show them in the editing language, like the questions already in the quiz.

## [1.14.0] - 2026-12-01

- LearnDash LMS: quiz questions, answers, messages, hints and result texts in the student's language, with grading against the text the student saw; quiz checks, statistics, pagers and the course grid in the language of the page; section headings, materials, custom labels, certificates and LearnDash emails in the student's language.
- LearnDash LMS: answers, messages, hints and result texts are edited one language at a time on the question and quiz screens and in the Quiz Builder.
- Emails that still carry language markers are sent in the recipient's language.
- Integrations can let their visitor-facing AJAX requests take the language of the page that sent them (qtrad_front_ajax_actions, and qtrad_front_ajax_shared_actions for actions wp-admin sends too), keep options with their language markers when read (qtrad_option_is_raw), and add post types to the editor's language buttons (qtrad_editor_post_types).

## [1.13.3] - 2026-11-14

- Advanced Custom Fields values shown in the default language because a translation is missing keep their other translations when code writes them back with a previous value, or saves an array in which something else changed.
- Readme: the marker examples are visible on WordPress.org.

## [1.13.2] - 2026-10-27

- First public release on WordPress.org.
- The dashboard Translations box and the archive language checks read the "last changed" stamp of the posts and terms cache groups through a plugin helper.
- The Advanced Custom Fields integration files are named acf-integration.php and acf-integration-fields.php.

## [1.13.1] - 2026-10-23

- The license files are named license.txt and flags/license-flag-icons.txt.

## [1.13.0] - 2026-10-18

- Settings → Languages is split into four tabs (Languages, URLs, Content, Advanced). One Save button still saves everything, a validation error opens the tab that holds the field, and without JavaScript all sections stay visible.

## [1.12.7] - 2026-10-18

- Custom fields listed under "Custom fields" are read as stored in wp-admin, AJAX, REST, cron and WP-CLI, like every other translated value; only the public site reads them in the visitor's language.

## [1.12.6] - 2026-10-18

- Options that hold credentials (API keys, secrets, tokens, passwords, the WordPress connector settings) are never translated, whatever the Options setting lists.

## [1.12.5] - 2026-10-15

- Sites with /index.php/ permalinks get query URLs for languages, since path URLs there need server rewriting.
- Core paths are computed once per request without recursion when a URL filter calls home_url(), use the local path of directories served from another host (a CDN), and follow a REST prefix changed after the plugins load when links are built.
- Settings → Languages says when Path mode uses query URLs because of the permalink settings.

## [1.12.4] - 2026-10-15

- The notice shown while another qTranslate plugin is active appears only on the dashboard and the plugins screen.
- With WordPress in a subdirectory, the admin path and the login page typed at the home root stay language neutral.

## [1.12.3] - 2026-10-15

- Admin, content, plugin, includes and REST paths are taken from WordPress (admin_url(), content_url(), plugins_url(), includes_url(), rest_get_url_prefix() under the home URL), so moved directories and WordPress in a subdirectory stay language neutral.

## [1.12.2] - 2026-10-09

- Posted settings, editor fields and ACF values are sanitized where they are read; ACF values are joined only after ACF's own nonce checks out.
- The migration notice shows on the dashboard, the plugins screen and Settings → Languages.
- Readme: privacy section.

## [1.12.1] - 2026-10-08

- The migration notice names the qTranslate plugin the site used.

## [1.12.0] - 2026-10-07

- Translation overview: a "Missing in …" filter on the post lists and a Translations box on the dashboard.
- WooCommerce email texts, payment method titles, purchase notes and attribute labels get one input per language.

## [1.11.0] - 2026-10-07

- Language switcher block for block themes and any block area.

## [1.10.2] - 2026-10-07

- Archives list an alternate language, and appear in that language's sitemap entries, only when one of their posts is translated into it; otherwise they are noindex in that language.

## [1.10.1] - 2026-10-07

- Password-protected posts no longer expose their text in SEO descriptions.
- Advanced Custom Fields: saving keeps translations of languages that are not enabled, fields detected by their language markers are stored as text, and other validators are no longer overridden.
- Options that are not autoloaded are translated as well.

## [1.10.0] - 2026-10-07

- Date and time formats per language, including the ones stored by qTranslate-X and qTranslate-XT.
- qTranslate-XT's helper functions qtranxf_use_language, qtranxf_translate_deep, qtranxf_translate_post, qtranxf_get_url_for_language and others, its QTX_Translator object and the translate_text, translate_term and translate_url filters.

## [1.9.0] - 2026-10-07

- WooCommerce: product, attribute, gateway, shipping and email texts in the visitor's language, also in the cart and checkout blocks and the mini-cart.
- WooCommerce orders keep the customer's language: the thank-you page and customer emails use it.
- Excerpts shown by block themes are translated.

## [1.8.0] - 2026-10-06

- Advanced Custom Fields: qTranslate-XT's qtranslate_* field types work, with one input per language, and standard text, text area, URL and WYSIWYG fields can be translated with a "Translate" setting.
- get_field() returns the visitor's language; validation runs per language.

## [1.7.0] - 2026-10-06

- Custom fields and user profile fields that contain language markers can be shown in the visitor's language without listing each one.
- Options that contain language markers, such as theme and widget settings, can be translated on the public site, all of them or a list of names.
- Text filters: filter hooks of a theme or another plugin whose text is shown in the current language.
- Code on the public site that writes back a value it read translated keeps the other languages.
- After a switch from qTranslate-X or qTranslate-XT, these settings are turned on where such data is found.

## [1.6.0] - 2026-10-06

- Translated slugs can be edited: a "Translated slugs" box in the editor and fields on the term screens, one slug per language.
- Post types and taxonomies can have a translated URL base per language, under Settings → Languages. Bases stored by qTranslate-XT are used as they are.
- Addresses from before a base was translated redirect to the new address.

## [1.5.0] - 2026-10-06

- Translated slugs stored by qTranslate-XT or the qTranslate Slug plugin are served: posts, pages, custom post types and terms open under the slug of each language.
- Links, the language switcher, canonical and hreflang tags and sitemaps use the translated slug, and the stored slug under another language redirects to it.
- The migration notice reports translated URL bases, which are not used yet.

## [1.4.0] - 2026-10-06

- Language menu items created with qTranslate-X or qTranslate-XT (custom links to #qtransLangSw) work in classic navigation menus.
- Custom menu links that point into the site follow the visitor's language.
- The Plugins screen links to the settings page as "Settings".

## [1.3.0] - 2026-10-01

- Prepared for WordPress.org: qtrad_ prefix for qTrad's own names, two- and three-letter language codes, translated multi-page posts, the migration notice for sites coming from qTranslate-XT.

## [1.2.1] - 2026-10-01

- Rename the plugin to qTrad, using qtrad/qtrad.php and the qtrad text domain.
- Keep earlier bootstrap filenames, settings, widget classes and shortcodes for compatibility; add [qtrad_switcher].
- Document the exact upstream GPLv2-or-later source-tree grant and retain MIT flag notices.

## [1.2.0] - 2026-10-01

- Add a reproducible WordPress/PHP/MySQL/MariaDB test matrix and CI workflow.
- Add multilingual core, Yoast and Rank Math metadata/sitemap integration.
- Add accessible language-specific SEO title/description fields and missing-translation noindex behavior.
- Replace inherited flag PNGs with pinned MIT-licensed SVGs and preserve saved filename aliases.
- Preserve per-site language context through multisite switches/restores.
- Preload the selected editor language and preserve matching block identities when switching.

## [1.1.0] - 2026-10-01

- Fix recursive editor save handling and scope packing to the current post's REST endpoint.
- Preserve disabled languages, whitespace, backslashes, metadata rows and conditional updates.
- Support custom post REST saves/autosaves, raw replacements and term translation renames.
- Correct URL origin checks, query preservation, REST handling, browser preferences and canonical alternates.
- Retain imported/custom languages and legacy fallback/marker policies.
- Add accessible language controls, progressive dropdown enhancement, RTL canvas support and regression tests.
- Complete qTrad branding and document licensing, compatibility and verified accessibility coverage.

## [1.0.0] - 2026-09-30

- Initial implementation, previously called qTranslate Unified.
