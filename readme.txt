=== Concierge Chat ===
Contributors: jefsrl
Tags: chatbot, ai, chat, knowledge base
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds a chatbot that answers visitors using the content of your site.

== Description ==

Choose which post types, taxonomies and custom fields the chatbot can use. The plugin sends that content to Aidapt whenever you publish or update it, and the `[concierge_chat]` shortcode shows the chat where you want it.

A license from Aidapt is required.

== External services ==

This plugin connects to the Aidapt service, which stores the selected content and generates the chat answers.

* After you enter a license key, the plugin sends the site address, the license key, the prompts and the content you selected (title, address, dates, rendered text, taxonomies and custom fields).
* On pages with the shortcode, the visitor's browser loads a script from Aidapt and sends it the questions typed in the chat.

The plugin also asks GitHub whether a new version is available. It sends no site content.

Terms of service and privacy policy: to be added before publication.

== Changelog ==

= 0.2.0 =
* Test a sample of each content type, see its quality and estimated size, then confirm before anything is sent.
* A prompt for each content type, and separate buttons to send new, changed or all content.
* Structured taxonomies, readable tables and names instead of IDs in linked ACF fields.
* The chat is a web component loaded from the service, so it updates without a new plugin version.
* Plan limits and translated error messages in the panel, in English and Italian.
* New versions appear among the WordPress updates.

= 0.1.0 =
* First draft.
