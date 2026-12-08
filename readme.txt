=== Brightfix – AI Site Agent ===
Contributors: brightfix
Donate link: https://liberapay.com/BrightFix/donate
Tags: ai, seo, site audit, performance, ai assistant
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 2.7.9
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

An AI agent in your admin that audits, debugs and improves your site with Claude or Gemini. Nothing changes until you say OK.

== Description ==

Brightfix is an AI agent that works inside your WordPress admin. Ask in plain words ("Why is my site slow?", "Fix missing meta descriptions") and it reads your site, explains what it finds and prepares the fixes. **Every change is a proposal: nothing is applied until you approve it**, and most changes can be undone.

You bring your own API key for Claude (Anthropic) or Gemini (Google). There are no credits to buy from us.

= What it can do =

* **Audit** (runs on your server, no AI, no tokens): indexing blockers, robots.txt, sitemap, homepage tags, duplicate titles, thin content, page cache and CDN, render-blocking scripts, CLS/LCP hints, PHP/plugin updates, autoload size, database bloat, basic security. Click Fix, Later or Fix all.
* **Content SEO**: SEO titles, meta descriptions and image alt text, written into Yoast SEO, All in One SEO, Rank Math, SEOPress or The SEO Framework, and the page cache is purged (LiteSpeed, WP Rocket, W3 Total Cache, WP Super Cache). With no SEO plugin, Brightfix outputs them itself.
* **Debug**: reads the debug log (emails, IPs, paths and secrets masked) and explains errors.
* **Clean-up**: expired transients, old revisions, auto-drafts, old trash, spam, orphaned meta, and spam posts left by themes (moved to the Trash, with Undo).
* **Suggestions**: what needs a person (for example a PHP memory limit) is saved with step-by-step instructions.
* **Chats**: saved per administrator, searchable, deleted after the retention period you choose.

= You stay in control =

* Admin-only (manage_options; super admins on multisite).
* Approve or reject each change, or several at once. Each one is re-checked against the site before it is applied; if the item was edited meanwhile, you are asked first.
* Undo for reversible changes. Changes that can't be undone (database clean-ups) are clearly marked.
* A history of who proposed, approved, rejected or undid each change, and when.
* It never changes page slugs, and never edits theme or WordPress core files.
* Page fetching stays on your own site. Site content is treated as untrusted data (prompt-injection hardening).
* A daily token budget caps spend.

== Installation ==

1. Plugins → Add New → search for "Brightfix" (or upload the zip), then Activate.
2. Brightfix → Settings: choose Claude or Gemini and paste your API key. Safer: put it in wp-config.php, e.g. `define( 'BRIGHTFIX_API_KEY', 'sk-ant-...' );`
   Using a proxy or gateway? Choose "Proxy", enter its URL and token (Bearer, x-api-key or a custom header), or define `BRIGHTFIX_PROXY_URL` / `BRIGHTFIX_PROXY_TOKEN`. Internal-network gateways need "My proxy is on an internal network".
3. Click Test connection, then open the Agreement card and accept the provider's terms and the Brightfix Terms of Use.
4. Open Brightfix and start with "Full SEO + performance audit".

== Frequently Asked Questions ==

= Will it change my site without asking? =

No. The AI can only propose. An administrator must approve every change, and each change is checked again just before it is applied.

= What does it cost? =

The plugin is free (donations welcome: https://liberapay.com/BrightFix/donate). You pay your AI provider for what you use, on your own account. The daily token budget in Settings caps it.

= What is sent to the AI provider? =

Only when an administrator uses the AI: their messages and the site information needed to answer (see External services). Nothing goes to the plugin's developer. Visitors never trigger a request.

= Is it GDPR-compliant? Who is responsible for the data? =

You (the site owner) decide what is sent and are the controller. Brightfix sends nothing to its developer. Anthropic, and Google on the paid Gemini tier, process requests for you under their data processing terms. On Google's free tier Google may use the data and reviewers may read it, so don't send personal data there; in the EU/EEA, Switzerland and the UK Google allows only the paid tier. Chats can be exported or erased with WordPress's privacy tools.

= Does it work on multilingual sites? =

Yes. Brightfix talks to you in your language (Settings → Language), and writes changes in each page's own language. A change in a language you don't read also shows what it means.

* WPML, Polylang (one page per language): each page is changed in its own language.
* WP Multilang, qTranslate-XT (all languages in one field): Brightfix doesn't change those fields yet, so no translation is lost.
* TranslatePress, Weglot: only the original language is changed; translations stay in those plugins.

= Can it edit my theme or WordPress core files? =

No. It can point out problems the theme causes and tell you how to fix them.

= Can I undo a change? =

Yes for SEO fields, alt text, titles, site title/tagline and moves to the Trash (Approvals tab → Applied → Undo). Database clean-ups can't be undone, so back up first.

= Does it add anything to my public site? =

Only the SEO tags you approve, and only when no SEO plugin is active. Disable with `add_filter( 'brightfix_output_seo_tags', '__return_false' );`

= Test connection fails. What now? =

Each step shows a fix. Common ones: "private/internal network" → tick the internal-network box. 401/403 → check the token or "Send token as". 404 → wrong URL path (usually …/v1/messages) or model. Timeouts or DNS → the server can't reach the endpoint. "REST route not found" → re-save Permalinks and allow /wp-json/brightfix/v1/ in your security plugin.

= What does it store, and what does uninstall remove? =

A table {prefix}brightfix_proposals, options brightfix_* (keys encrypted with your salts, not autoloaded) and short-lived transients. Deleting the plugin removes them; approved SEO texts stay as your content.

= How do I report a security issue? =

Privately, by e-mail to brightfix@proton.me with "Security" in the subject (details in SECURITY.md). Please don't post it in the support forum.

== External services ==

The plugin connects to one external service: the AI provider you choose. Nothing is sent before an administrator accepts that provider's agreement in Settings (checked on the server for every request), and nothing is sent anywhere else.

= Anthropic API (Claude) =

* What: https://api.anthropic.com, or the proxy/gateway URL you enter.
* When: when an administrator sends a chat message or runs a step, clicks Test connection, or loads the model list.
* Data sent: the administrator's messages; the site information the assistant reads (settings summary, post/page titles and text, SEO fields, audit results, visitor comments and masked debug-log lines if you allow them; commenters' emails, IPs and links are masked); your API key or proxy token.
* Terms: https://www.anthropic.com/legal/commercial-terms — Usage Policy: https://www.anthropic.com/legal/aup — Privacy: https://www.anthropic.com/legal/privacy

= Google Gemini API =

* What: https://generativelanguage.googleapis.com. When and data sent: as above, with your Gemini API key.
* Terms: https://developers.google.com/terms and https://ai.google.dev/gemini-api/terms — Prohibited Use Policy: https://policies.google.com/terms/generative-ai/use-policy — Privacy: https://policies.google.com/privacy
* Free tier: Google uses prompts and responses to improve its products and human reviewers may read them; don't send personal or confidential data. Google allows only Paid Services for users in the EEA, Switzerland or the UK; Settings warns when the site looks like it is run from there.

You use your own account with these providers and must follow their terms (18+, business or professional use).

== Privacy ==

* Suggested privacy-policy text is added to Settings → Privacy → Policy Guide.
* Saved chats can be exported or erased with Tools → Export / Erase Personal Data.
* No cookies, no tracking, no data sent to the developer.

== Terms of Use ==

Using the AI features requires accepting the Brightfix Terms of Use (linked from Brightfix → Settings → Agreement and from the Plugins screen; also in legal/terms.html). One acceptance covers the free plugin, future versions and any add-on.

== Trademarks ==

Claude is a trademark of Anthropic, PBC. Gemini and Google are trademarks of Google LLC. WordPress is a trademark of the WordPress Foundation. Other product names belong to their owners and are mentioned only to say what this plugin works with. Brightfix is independent and not affiliated with or endorsed by any of them.

== Screenshots ==

1. Ask in plain words: the agent audits your site in the chat, explains what it found and prepares changes for your approval.
2. Every change is a proposal. Applied changes show what changed, and reversible ones have Undo.
3. The Audit tab: SEO, speed, database and security checks run on your own server, with Fix or Later for each finding.
4. Approvals: changes waiting for your OK, each re-checked before it is applied, with Approve all and Reject all.
5. Suggestions: things the agent noticed that need a decision or a manual fix, with step-by-step help.
6. Settings: choose Claude or Gemini, test the connection and accept the agreement before anything is sent.
7. Danger zone: choose exactly what to clear; your settings and API keys stay.

== Changelog ==

= 2.7.9 =

* "Make a rule from these" on cards that mark comments as spam: Brightfix finds what they share and opens a pre-filled rule for you to check.

Older versions: see changelog.txt.
