=== qTrad ===
Contributors: rafaelminuesa
Tags: multilingual, bilingual, language, translation, i18n
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.14.10
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Multilingual content that keeps your qTranslate and qTranslate-X translations, with accessible editing and multilingual SEO.

== Description ==

qTrad is an independent continuation of qTranslate and qTranslate-X. Existing translations keep working as they are, and you gain modern editing, accessible language controls and multilingual SEO.

= Why qTrad =

I liked the way qTranslate worked. Every translation of a post lives in that same post, so there are no duplicate posts to keep in sync, and switching languages in the editor is one click. When qTranslate and later qTranslate-X were closed, I wanted that approach to stay available, so qTrad carries it on and reads the same data.

qTrad keeps all translations of a post title, content and excerpt together in the same field. It reads the qTranslate comment markers, the qTranslate-X bracket markers and the swirly markers.

* `<!--:en-->Hello<!--:--><!--:de-->Hallo<!--:-->`
* `[:en]Hello[:de]Hallo[:]`
* `{:en}Hello{:de}Hallo{:}`

The classic and block editors show one language at a time. Saving preserves the other translations, including those of disabled languages. Public custom post types with a REST endpoint are supported. Raw mode shows the complete multilingual field for direct editing.

Language controls use full names, keyboard-operable buttons, announced selection changes, visible focus, generous targets and right-to-left editing. Public switchers offer links, flags with accessible names, language codes, or a labeled dropdown with an explicit Go button. Dropdowns fall back to ordinary links without JavaScript.

The qtranslate_* language, locale, flag, URL, term and fallback settings are reused as they are. Existing qTranslate and qTranslate-X widgets keep their place in the sidebar. Imported custom languages remain available in Settings → Languages, where you can edit their names and locales and add new two- or three-letter language codes.

qTrad offers content compatibility and a documented subset of the qtrans_* and qtranxf_* public functions. It does not include every feature of its predecessors or their third-party integration modules.

= Read and write compatibility =

The "Keep" format preserves whichever marker style each field already uses, and new translated post fields use comment markers. Choose comments if a site may need to return to the original qTranslate, which cannot read qTranslate-X closing brackets or swirly markers. The site title and tagline always use brackets because WordPress strips comments from those settings, so returning those two to the original qTranslate needs a deliberate conversion. Activation never rewrites posts.

= LearnDash LMS =

Courses, lessons, topics and quizzes are posts and follow the language like any other post. Quiz questions, answers, correct and incorrect messages, hints, result texts and category names, which LearnDash keeps in its own tables, are shown in the student's language, and the quiz is graded against the text the student saw: a free text or fill-in-the-blank answer is checked against the accepted answers of the current language. The answers LearnDash checks in the background, quiz statistics, pagers and the course grid follow the language of the page. Course section headings, the materials of courses, lessons, topics, quizzes and groups, custom labels, registration field labels, [courseinfo], [groupinfo] and [quizinfo] follow it as well. Legacy and block-based certificates are produced in the language of the page they are opened from, and certificates from the new certificate builder keep the course or quiz title in the learner's language. LearnDash emails go out in each recipient's language. Enrollment, progress, quiz attempts and certificates are shared by all languages: one course and one record per student.

On the question and quiz screens, answers, messages, hints, result texts and quiz materials follow the editor's language buttons, and the Quiz Builder shows its questions in the editing language; saving keeps every other language. Custom labels, registration labels and email subjects get one input per language on LearnDash's settings screens. Quiz questions are translated only with LearnDash's Quiz Builder enabled and its question data upgrade done, which is the default on current installations; otherwise a notice says so. Text typed into a template of the new certificate builder is printed as written.

= Date and time formats =

Each language can have its own date and time format under "Language names and locales" in Settings → Languages, in the syntax of Settings → General. Where a theme or plugin shows a date in the site's format, the public site and emails use the format of the visitor's language, with month and day names from that language's WordPress translation. Formats stored by qTranslate-X or qTranslate-XT are used as they are, including their strftime style. wp-admin keeps the site formats.

= What still needs translating =

The post lists have a "Missing in …" filter that shows the items without text in a language, and the dashboard has a Translations box with the number of missing items per content type and language, each linked to the filtered list.

= Custom fields, user profiles and options =

List custom fields under "Custom fields" on the Advanced tab of Settings → Languages to show them in the visitor's language and to merge edits into the language you are editing. A checkbox below that list also shows every other custom field and user profile field that holds language markers in the visitor's language. Under "Options" you can do the same for options, such as theme and widget settings, either all of them or a list of names. "Text filters" takes filter hooks of your theme or other plugins whose text should be shown in the current language. These three work on the public site only: wp-admin, the REST API and WP-CLI keep reading what is stored. If code on the public site writes a value back after reading it translated, qTrad keeps the stored translations of everything that did not change.

= Advanced Custom Fields =

With ACF or ACF PRO active, the field types "Text (per language)", "Text area (per language)", "URL (per language)", "WYSIWYG editor (per language)", "Image (per language)", "File (per language)" and "Post object (per language)" show one input per language. They are the qtranslate_* field types of qTranslate-XT's ACF module, stored in the same way, so existing field groups keep working. A standard text, text area, URL or WYSIWYG field can do the same with its "Translate" setting, and a standard field whose value already carries language markers is edited per language as well. get_field() returns the visitor's language; a missing translation falls back to the default language without a prefix. A required field needs the default language, and ACF's own checks, such as a valid URL or a character limit, apply to each language.

= WooCommerce =

Product names, short descriptions, purchase notes, attribute names and values, payment gateway titles and descriptions, shipping rate labels and email texts with language markers are shown in the visitor's language: on shop and product pages, in the cart and checkout (also the cart and checkout blocks), in mini-cart fragments and in structured data. Attribute values keep their stored form, so variations match in every language. Each order records the customer's language in _user_language, the field qTranslate-XT used; its items are stored in that language, the thank-you page opens in it and customer emails are sent in it, including WooCommerce's own texts when its translation is installed. Emails to the shop use the site's default language. Product fields are edited with language buttons like any post. Email subjects, headings and texts, payment method titles and descriptions on WooCommerce settings screens that use the classic forms, purchase notes and attribute labels get one input per language. The integration filter qtrad_admin_field_rules adds other screens.

Translations of disabled languages are kept until you replace a complete field in raw mode or through a full programmatic update. Ordinary wp_update_post() calls replace the fields they supply. Pass qtrad_language, the code of an enabled language, to change one language only; with any other value the texts stay as they are. `qtrad_update_post_translation( $post_id, 'de', array( 'post_title' => 'Hallo' ) )` does the same and returns an error when nothing was saved. REST saves merge plain values into the language given by qtrad_language or lang, otherwise into the request language, and are refused if that language is not enabled. In raw mode, REST saves without qtrad_language replace the fields they supply. Complete marker strings replace complete fields.

= Complianz =

The texts of the Complianz cookie banner, the text on blocked content, the organization's details in the cookie policy and content that waits for consent are shown in the visitor's language. Type them on Complianz's settings screens with language markers, for example `[:en]Accept[:de]Akzeptieren[:es]Aceptar[:]`. The links to the policy pages lead to the page in the visitor's language, and a choice made in one language counts for all languages of the site. With a separate domain per language, visitors choose once per domain.

= URLs =

The URL modes are the same as in qTranslate-X:

1. Query parameter
2. Language path
3. Subdomain
4. One domain per language

Sites with plain permalinks or /index.php/ permalinks use query URLs, since those work without server rewriting. Subdomains and separate domains need the matching DNS, certificates and server configuration.

An explicit language URL always wins. Cookies and browser negotiation apply only to the bare homepage, and other bare URLs serve the default language when its prefix is hidden. REST endpoints, assets, admin URLs, feeds and XML sitemaps never receive language prefixes.

Each language can have its own slug for a post, page, custom post type entry, category, tag or other term. Edit them in the "Translated slugs" box of the editor and on the term screens; an empty field uses the WordPress slug. Post types and taxonomies can also have a translated base, such as "kategorie" instead of "category", on the URLs tab of Settings → Languages. Links, the language switcher, canonical and hreflang tags and sitemaps use the translated address, and the WordPress address under another language redirects to it. The WordPress admin and the REST API keep working with the WordPress slug.

Slugs and bases are stored the way qTranslate-XT stores them, so a site that used its Slugs module keeps its addresses, and slugs left by the older qTranslate Slug plugin are read as well.

= SEO =

Alternate language links and multilingual sitemap entries use canonical URLs and only list languages a post is actually translated into. Category, tag, author and post type archives list a language only when at least one of their posts is translated into it. Adapters for WordPress core, Yoast SEO and Rank Math cover metadata, social sharing and schema output. Pages missing a translation keep the configured visitor fallback and receive noindex. The SEO translations panel takes optional per-language titles and descriptions.

Full-page caches should bypass the personalized bare homepage or vary it by the language cookie and Accept-Language. Browser negotiation can be turned off for a stable homepage.

= Switchers =

Use the Language switcher block (in block themes, for example in the header), the shortcode [qtrad_switcher style="both"] or the qTrad Language Chooser widget. Styles are text, image, both, short and dropdown. Prefer text or both so visitors can identify languages without interpreting flags. The qtrans_* and qtranxf_* chooser functions used in older themes keep working.

Language menu items created with qTranslate-X or qTranslate-XT (custom links to #qtransLangSw) keep working in classic navigation menus, with their type, title, flags, names, colon and current options. To add one, create a custom link with the URL #qtransLangSw for a "Language" item with all languages below it, or #qtransLangSw?type=AL for a direct link to the other language. Custom links that point into the site follow the visitor's language; add setlang=no to a link's query string to keep it as written.

== Installation ==

1. Back up the site and try the switch on a staging copy first.
2. Deactivate qTranslate, qTranslate-X or qTranslate-XT. qTrad will not start while one of them is active.
3. Install and activate qTrad, then open Settings → Languages.
4. Check representative content, editor saves, language URLs and any site-specific integrations.

Your posts and qtranslate_* settings need no conversion. Uninstalling qTrad keeps translations and settings in place.

== Frequently Asked Questions ==

= Is this a drop-in replacement for every extension? =

No. qTrad covers stored content, the shared settings and the commonly used public functions of qTranslate and qTranslate-X. Other integration modules, menu-language management and third-party custom editor controls need to be checked on your site.

= What if JavaScript is unavailable? =

Public switchers remain plain links. In the classic editor the full marker strings stay visible and the language buttons stay disabled, so edit complete fields carefully. The WordPress block editor itself requires JavaScript.

= I am moving from qTranslate-XT. What should I check? =

Posts, pages, titles, excerpts, term names, the site title and tagline, widgets with markers, language menu items and the shared qtranslate_* settings work as they are, including two- and three-letter language codes. Translated slugs and translated URL bases keep their addresses and can be edited in qTrad. Custom fields, user profile fields and options with language markers are shown in the visitor's language: on the first visit to wp-admin qTrad looks for such data, turns the matching settings on and lists what it found. ACF fields, including qTranslate-XT's own field types, and WooCommerce shops keep working. Per-language date formats and the commonly used qtranxf_* functions, the QTX_Translator object and its translate_* filters work as well. qTrad does not include XT's other integration modules (Gravity Forms, Events Made Easy and others) and lists those. No content is changed or deleted, so reactivating qTranslate-XT shows that data again.

= Does qTrad add anything to the database? =

Up to two tables with derived data. On sites with two or more languages, {prefix}qtrad_missing_translations lists the languages each post has no text in, so that listings by language stay fast on large sites. On sites with translated slugs, {prefix}qtrad_slugs lists those slugs, so that their pages are found quickly. qTrad fills both in the background and keeps them up to date. Posts added or changed while qTrad was not running are picked up within a day. After an import that writes translated slugs straight to the database, `do_action( 'qtrad_refresh_slugs' )` makes qTrad look for them at once. After copying post tables from another site, deactivate and activate qTrad to build them again. Uninstalling removes both tables.

= How do I include a literal marker in content? =

Language markers are reserved syntax. To show an example such as `[:en]` in a post, encode its brackets as HTML entities, as in `&#91;:en&#93;`.

== Privacy ==

qTrad sends no data anywhere and loads nothing from other sites. It stores the language a visitor chose in the cookie qtrans_front_language, and the language an administrator edits in, in the cookie qtrans_admin_language, under the names qTranslate used, so a site that switches plugins keeps them. For a logged-in user it keeps the language they last read the site in, in the user field qtrad_language, so emails sent to them later use that language.

== Credits ==

qTrad continues the work of qTranslate by Qian Qin and qTranslate-X by the qTranslate Team, both licensed GPLv2 or later. It is an independent project and is not endorsed by the original authors.

The bundled flag images are unchanged SVGs from flag-icons 7.3.2 by Panayiotis Lipiridis, licensed MIT. The full notice is in flags/license-flag-icons.txt and the source of each file is recorded in flags/manifest.json.

== Screenshots ==

1. The block editor shows one language at a time. Language buttons switch between translations, and saving keeps every other translation.
2. Settings → Languages, the Languages tab with the language list.
3. The accessible language chooser on the front end, with full language names.
4. After a switch from qTranslate-XT, administrators see what qTrad found and which settings it turned on.
5. The URLs tab with the qTranslate URL modes and the translated URL bases.
6. Native name, locale, and date and time formats of each language.
7. The Advanced tab: custom fields, options and text filters.

== Changelog ==

= 1.14.10 =

* Sites with the language in the query (?lang=de), which includes sites with plain permalinks: links to pages, to numbered pages of posts, lists and comments, to feeds and to authors are built correctly. Before, WordPress's additions ended up behind the language, as in /category/news/?lang=de/page/2/. Some of these links only worked through a redirect, others led to the home page or to page 1. Addresses published in the old form are redirected to the right page.
* Sites with the language in the query: links use the translated base of a category, tag or post type directly instead of through a redirect (not with /index.php/ permalinks).
* Sites with the language in the query: page 2 and later of a category, tag or author no longer name page 1 as their canonical address and translations.
* Sites in a subdirectory with the language in the path, as in /blog/de/: the links to page 2 and later of lists no longer lead to a page that does not exist.
* Sites on a port of their own, such as development servers, with translated slugs: page 2 of a list no longer redirects to an address without the port.

= 1.14.9 =

* Complianz: the cookie banner, the text on blocked content, the cookie policy with its checkboxes and content that waits for consent are shown in the visitor's language instead of with raw language markers. The banner's policy links lead to the page in that language.
* Complianz: a choice made in one language counts for all languages of the site. On sites with the language in the path, a denial made while browsing under a language path is kept for the whole site, and visitors who only gave their consent there are asked once more.
* Thanks to @leslierad for reporting the Complianz problem.

= 1.14.8 =

* Undo and redo no longer mix languages. In the block editor, undoing past a change of language takes you back to that language with its own text; before, the text of one language could end up in, and be saved as, another. In the classic visual editor, undo stays within the language on screen.
* Block editor: Save and Publish stay available while a language without texts is on screen, as long as another language has some. The last text of a language can be removed and saved there too.
* Classic editor: a "more" tag added or removed at the very end of a text is saved when it is the only change.
* Block editor: after a save, texts somebody else changed in the meantime are up to date in every field and language, so editing them no longer asks which version to keep.

= 1.14.7 =

* Classic editor: an autosave of a draft keeps the translations. Before, it left only the language on screen in the title, content and excerpt.
* Media: saving on the media edit screen keeps the other languages of the title, and the language buttons also switch the description and the caption.
* The editors save only the texts you changed. A translation somebody else, or a translation tool, saved while your editor was open is no longer overwritten. If you both changed the same text, the block editor asks which version to keep; the classic editor keeps the stored one and shows you yours. Both tell you when an autosave of a draft finds such a change.
* Edits in a language that is not on screen are always saved: in the block editor also when you switch back before saving, in the classic editor also when the language on screen is still empty, and in previews. A title that equals the title in another language is saved too.
* Classic visual editor: looking at a text written without paragraph tags no longer joins its paragraphs, and text typed in the Text tab is kept when you open the Visual tab for the first time.
* HTML entities, such as those that show a tag in a text about HTML, stay as written in the languages you are not editing.
* `wp_update_post()` with `qtrad_language` changes that language or nothing: capitals are accepted, a language that is not enabled no longer replaces the text (the action `qtrad_language_rejected` reports it), and raw editor mode makes no difference. It also works for media, and for their captions and descriptions in the REST API. The new function `qtrad_update_post_translation()` returns an error instead.
* The REST API answers 400 when a title, content or excerpt is sent for a language that is not enabled. Before, it changed another language.
* Translated slugs: the first ones of a site written straight to the database are found within a day, or at once with `do_action( 'qtrad_refresh_slugs' )` after the import.

= 1.14.6 =

* Faster pages under translated slugs on large sites: qTrad finds the post or term of a translated address in a small index table instead of searching post meta. It builds the table in the background and keeps it up to date; until it is complete, everything works as before.
* A translated slug written straight to the database, by an import for example, is added to the index the first time somebody asks for its address, on sites that already had translated slugs.
* Uninstalling removes the index table. It holds nothing that is not in the post and term meta.

= 1.14.5 =

* Faster language filters on large sites: listings that hide untranslated posts, archive languages, sitemaps, the Missing in filter and the dashboard's Translations box read a small index table of missing translations instead of searching post meta. qTrad builds it in the background and keeps it up to date; until it is complete, everything works as before.
* Uninstalling removes the index table. It holds nothing that is not in the posts.

= 1.14.4 =

* Tested with WordPress 7.2 and PHP 8.6.
* PHP 8.6: WooCommerce emails no longer use spl_object_hash(), which PHP 8.6 deprecates.

= 1.14.3 =

* A PHP script that loads WordPress outside a web request, such as a command-line script or WordPress Playground, is no longer sent to a language address, which ended it before it finished.

= 1.14.2 =

* LearnDash LMS: a quiz email whose category name contains the quiz name names both correctly.
* Pages also tell their language to background requests sent as request objects or to relative addresses below a base element.

= 1.14.1 =

* LearnDash LMS: quizzes are checked in the language of the page they are taken on, also when the browser sends no referrer and the student last visited the site in another language or has it open in another tab. Pages tell the background requests of integrations their language.
* LearnDash LMS: the quiz emails name the quiz and its categories once, in the recipient's language, when the email template has language markers of its own.
* LearnDash LMS: an image, audio or video added to an answer with its "add media" button goes into the language being edited and is kept on save.
* LearnDash LMS: the Quiz Builder's list of existing questions and its search show them in the editing language, like the questions already in the quiz.

= 1.14.0 =

* LearnDash LMS: quiz questions, answers, messages, hints and result texts in the student's language, with grading against the text the student saw; quiz checks, statistics, pagers and the course grid in the language of the page; section headings, materials, custom labels, certificates and LearnDash emails in the student's language.
* LearnDash LMS: answers, messages, hints and result texts are edited one language at a time on the question and quiz screens and in the Quiz Builder.
* Emails that still carry language markers are sent in the recipient's language.
* Integrations can let their visitor-facing AJAX requests take the language of the page that sent them (qtrad_front_ajax_actions, and qtrad_front_ajax_shared_actions for actions wp-admin sends too), keep options with their language markers when read (qtrad_option_is_raw), and add post types to the editor's language buttons (qtrad_editor_post_types).

= 1.13.3 =

* Advanced Custom Fields values shown in the default language because a translation is missing keep their other translations when code writes them back with a previous value, or saves an array in which something else changed.
* Readme: the marker examples are visible on WordPress.org.

= 1.13.2 =

* First public release on WordPress.org.
* The dashboard Translations box and the archive language checks read the "last changed" stamp of the posts and terms cache groups through a plugin helper.
* The Advanced Custom Fields integration files are named acf-integration.php and acf-integration-fields.php.

= 1.13.1 =

* The license files are named license.txt and flags/license-flag-icons.txt.

= 1.13.0 =

* Settings → Languages is split into four tabs (Languages, URLs, Content, Advanced). One Save button still saves everything, a validation error opens the tab that holds the field, and without JavaScript all sections stay visible.

= 1.12.7 =

* Custom fields listed under "Custom fields" are read as stored in wp-admin, AJAX, REST, cron and WP-CLI, like every other translated value; only the public site reads them in the visitor's language.

= 1.12.6 =

* Options that hold credentials (API keys, secrets, tokens, passwords, the WordPress connector settings) are never translated, whatever the Options setting lists.

= 1.12.5 =

* Sites with /index.php/ permalinks get query URLs for languages, since path URLs there need server rewriting.
* Core paths are computed once per request without recursion when a URL filter calls home_url(), use the local path of directories served from another host (a CDN), and follow a REST prefix changed after the plugins load when links are built.
* Settings → Languages says when Path mode uses query URLs because of the permalink settings.

= 1.12.4 =

* The notice shown while another qTranslate plugin is active appears only on the dashboard and the plugins screen.
* With WordPress in a subdirectory, the admin path and the login page typed at the home root stay language neutral.

= 1.12.3 =

* Admin, content, plugin, includes and REST paths are taken from WordPress (admin_url(), content_url(), plugins_url(), includes_url(), rest_get_url_prefix() under the home URL), so moved directories and WordPress in a subdirectory stay language neutral.

= 1.12.2 =

* Posted settings, editor fields and ACF values are sanitized where they are read; ACF values are joined only after ACF's own nonce checks out.
* The migration notice shows on the dashboard, the plugins screen and Settings → Languages.
* Readme: privacy section.

= 1.12.1 =

* The migration notice names the qTranslate plugin the site used.

= 1.12.0 =

* Translation overview: a "Missing in …" filter on the post lists and a Translations box on the dashboard.
* WooCommerce email texts, payment method titles, purchase notes and attribute labels get one input per language.

= 1.11.0 =

* Language switcher block for block themes and any block area.

= 1.10.2 =

* Archives list an alternate language, and appear in that language's sitemap entries, only when one of their posts is translated into it; otherwise they are noindex in that language.

= 1.10.1 =

* Password-protected posts no longer expose their text in SEO descriptions.
* Advanced Custom Fields: saving keeps translations of languages that are not enabled, fields detected by their language markers are stored as text, and other validators are no longer overridden.
* Options that are not autoloaded are translated as well.

= 1.10.0 =

* Date and time formats per language, including the ones stored by qTranslate-X and qTranslate-XT.
* qTranslate-XT's helper functions qtranxf_use_language, qtranxf_translate_deep, qtranxf_translate_post, qtranxf_get_url_for_language and others, its QTX_Translator object and the translate_text, translate_term and translate_url filters.

= 1.9.0 =

* WooCommerce: product, attribute, gateway, shipping and email texts in the visitor's language, also in the cart and checkout blocks and the mini-cart.
* WooCommerce orders keep the customer's language: the thank-you page and customer emails use it.
* Excerpts shown by block themes are translated.

= 1.8.0 =

* Advanced Custom Fields: qTranslate-XT's qtranslate_* field types work, with one input per language, and standard text, text area, URL and WYSIWYG fields can be translated with a "Translate" setting.
* get_field() returns the visitor's language; validation runs per language.

= 1.7.0 =

* Custom fields and user profile fields that contain language markers can be shown in the visitor's language without listing each one.
* Options that contain language markers, such as theme and widget settings, can be translated on the public site, all of them or a list of names.
* Text filters: filter hooks of a theme or another plugin whose text is shown in the current language.
* Code on the public site that writes back a value it read translated keeps the other languages.
* After a switch from qTranslate-X or qTranslate-XT, these settings are turned on where such data is found.

= 1.6.0 =

* Translated slugs can be edited: a "Translated slugs" box in the editor and fields on the term screens, one slug per language.
* Post types and taxonomies can have a translated URL base per language, under Settings → Languages. Bases stored by qTranslate-XT are used as they are.
* Addresses from before a base was translated redirect to the new address.

= 1.5.0 =

* Translated slugs stored by qTranslate-XT or the qTranslate Slug plugin are served: posts, pages, custom post types and terms open under the slug of each language.
* Links, the language switcher, canonical and hreflang tags and sitemaps use the translated slug, and the stored slug under another language redirects to it.
* The migration notice reports translated URL bases, which are not used yet.

= 1.4.0 =

* Language menu items created with qTranslate-X or qTranslate-XT (custom links to #qtransLangSw) work in classic navigation menus.
* Custom menu links that point into the site follow the visitor's language.
* The Plugins screen links to the settings page as "Settings".

= 1.3.0 =

* Prepared for WordPress.org: qtrad_ prefix for qTrad's own names, two- and three-letter language codes, translated multi-page posts, the migration notice for sites coming from qTranslate-XT.
