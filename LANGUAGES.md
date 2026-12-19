# Interface languages

CommunityEx 0.3.15 includes English, German, Spanish, French, Italian, Dutch, Portuguese, Polish, Turkish, Japanese and Brazilian Portuguese. The default installation enables all eleven and starts in English. Browser language detection starts off.

## Choose a language

Use the globe icon beside the language code in the page header to reach the footer picker. Choose a language and select **Apply**. Choose **Automatic** to clear a saved preference. Save any unfinished work first. The page reloads and some filters or form fields can reset.

The choice belongs to this browser and installation. Signing into the same account on a second device leaves that device’s language unchanged. On a shared computer, select **Automatic** after using the site if you want to clear your choice.

## Configure the site

Open **Administration → Configuration → Languages**. Select **Default language**, check the **Available languages** you want to offer and choose **Save changes**. Keep the default enabled. Select only one language to hide the picker.

Enable **Use the browser language when available** to match the browser’s preferred languages. CommunityEx applies these rules in order.

1. Use a saved choice if the site still offers it.
2. When browser matching is on, use the highest-priority enabled language in the browser’s `Accept-Language` header. A regional preference such as `es-MX` matches Spanish.
3. Use the site default.

**Português (Brasil)** has its own preference, `pt-BR`. With both Portuguese options enabled, a browser that requests `pt-BR` gets Brazilian Portuguese. A request for `pt` or `pt-PT` selects **Português**. When only the original Portuguese option is available, Brazilian browsers can still use it.

An upgrade preserves a previously saved list of languages. To offer the new choices on those sites, check **Polski**, **Türkçe**, **日本語** or **Português (Brasil)** and save.

The picker submits a CSRF-protected POST request. A manual choice sets a cookie containing the language code for up to 180 days. The cookie uses the installation path, `HttpOnly`, `SameSite=Lax` and `Secure` on HTTPS. Include this preference in your [privacy notice](PRIVACY.md).

## Translation coverage

The interface uses translated labels where available. Missing entries fall back to English, even when the site default is another language. Some administration screens, detailed instructions, validation messages and tools still use English. Review your main workflows before offering a language to members. Chat controls can use the interface catalog. Package names, option labels and instructions come from each package and may use English.

Posts, inbox messages, [chat](CHAT.md) messages, room names, signatures, [add-on](ADDONS.md) settings, homepage titles, custom menus, HTML blocks, product descriptions, campaign text, imported records and other site content keep their original text. Changing language leaves search terms, permissions, currency and event time zones unchanged. The site uses the same [public URLs](URLS.md) for all interface languages.

## Contribute translations

The PHP catalogs are `LanguageForum.php`, `LanguageAdmin.php`, `LanguageAccount.php` and `LanguageContent.php`. Each English key maps to ten plain-text strings in the order German, Spanish, French, Italian, Dutch, Portuguese, Polish, Turkish, Japanese and Brazilian Portuguese. The first catalog containing a key takes precedence. Reuse existing keys and keep placeholders such as `{count}` intact.

A native [add-on](ADDONS.md) can define `phrases` in `addon.json`. Include every key in `en` and use supported language codes for translations. `$ctx->text()` checks the exact language, then its base language, then English. Preserve placeholders and escape the result when rendering HTML.

Use `cxHtml()` for text or quoted attributes in HTML. Use `cxText()` when another function will escape the result. Pass variable values as named placeholders. Keep saved content, identifiers, form values and permission checks independent of translations.

Check a translated page signed out and signed in. Switch back to **Automatic**, disable a previously selected language, and check the default in a fresh browser profile. Verify long labels on a small screen and confirm a custom page title stays unchanged. Check the [sign-in label](SECURITY.md#sign-in-identifiers) with each enabled sign-in method. The same display name or email should select the same account in every language.
