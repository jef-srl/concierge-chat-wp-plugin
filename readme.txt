=== Concierge Chat ===
Contributors: jefsrl
Tags: chatbot, ai, chat, knowledge base
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.6.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Adds a chatbot that answers visitors using the content of your site.

== Description ==

Choose which post types, taxonomies and custom fields the chatbot can use. The plugin sends that content to Aidapt whenever you publish or update it, and the `[concierge_chat]` shortcode shows the chat where you want it.

A license from Aidapt is required.

== External services ==

This plugin connects to the Aidapt service, which stores the selected content and generates the chat answers.

* After you enter a license key, the plugin sends the site address, the license key, the prompts and the content you selected (title, address, dates, rendered HTML, taxonomies and custom fields).
* On pages that show the chat (with the shortcode, or all pages if you enable the floating button), the visitor's browser loads a script from Aidapt and sends it the questions typed in the chat. The conversation is kept in the browser's session storage, so it continues on other pages, until the visitor starts a new one or closes the tab.
* The answers are written by an AI model that Aidapt assigns to your license.

The plugin also asks GitHub whether a new version is available. It sends no site content.

Terms of service and privacy policy: to be added before publication.

== Changelog ==

= 0.6.1 =
* The service assigns the AI model to each license: the Answers tab no longer asks for it.

= 0.6.0 =
* New Try it tab: ask the chat questions from the dashboard, as a visitor would, and reset the conversation with a button.
* The plugin turns on its own automatic updates, once. You can turn them off in the Plugins page.

= 0.5.0 =
* The plugin connects to the production service by default. Define CONCIERGE_CHAT_API_URL in wp-config.php to use another address.
* Requests carry the headers that the production service requires.

= 0.4.0 =
* Choose the AI model that writes the answers, in the Answers tab, when the service offers more than one. The panel tells you when a model may process data outside the European Union.

= 0.3.1 =
* On sites with WPML or Polylang, counts, tests, field examples and content always use the main language, whatever language is selected in the dashboard.
* Sending all content again no longer calls the service for every translation.

= 0.3.0 =
* New Appearance tab: a floating chat button on every page, its position, and the title, welcome message and main color of the chat.
* Content is sent as WordPress renders it. The service extracts the text, so headings, lists and tables keep their meaning.

= 0.2.0 =
* Test a sample of each content type, see its quality and estimated size, then confirm before anything is sent.
* A prompt for each content type, and separate buttons to send new, changed or all content.
* Structured taxonomies, readable tables and names instead of IDs in linked ACF fields.
* The chat is a web component loaded from the service, so it updates without a new plugin version.
* Plan limits and translated error messages in the panel, in English and Italian.
* New versions appear among the WordPress updates.

= 0.1.0 =
* First draft.
