# Custom topic fields and render hooks

CommunityEx 0.3.18 adds optional topic metadata to the native add-on API. The bundled **Support details** package lets a writer select Windows, macOS, Linux or Other and enter a software version. A reader can search these details within forums they can access.

## Try the example

1. From the application directory, run `php console.php addon-validate support-details`. Check compatibility and review both files in `addons/support-details/`.
2. Sign in to administration, open **Add-ons**, install **Support details** and check its audience before enabling it. The default audience is everyone who can already access the topic.
3. Create a topic, choose an optional platform and enter a version. The topic shows only populated fields. Open the forum search options and choose a field to search it. Choice searches use the displayed label.
4. Edit the opening post to change or clear a value. Clearing a value removes its stored row. Replies have no topic fields. When an opening-post edit needs approval, the field controls are unavailable to prevent publishing new metadata during review.

When moderation is required, unlocked administrators can inspect pending topic fields in **Approvals**, including fields for a group they do not belong to. A changed submission requires fresh review. Unavailable definitions block approval until restored. An administrator can still decline the submission.

The audience governs both reading and filling in fields. Changing it can make **existing values** visible to more people. Do not collect secrets, email addresses or private support records here. A group restriction on an add-on cannot override a forum restriction.

## Define a package

The example consists of [addon.json](addons/support-details/addon.json) and [addon.php](addons/support-details/addon.php). A field-only package may return an empty handler array from its PHP file. It needs no callbacks, custom database tables or browser script. Declare a minimum host version of `0.3.18` or later.

```json
{
  "id": "support-details",
  "api": 1,
  "name": "Support details",
  "summary": "Include platform and version information on topics.",
  "version": "1.0.0",
  "minimum": "0.3.18",
  "topicFields": {
    "platform": {
      "type": "choice",
      "label": "Platform",
      "items": {"windows": "Windows", "mac": "macOS", "linux": "Linux", "other": "Other"}
    },
    "version": {"type": "text", "label": "Version", "max": 80}
  }
}
```

- Each package can declare up to eight fields. All are optional. No default, required, HTML, executable or remote-source options are accepted.
- Field and choice identifiers are 2–40 characters long. Begin with a lowercase ASCII letter and continue with lowercase letters, digits or hyphens. Keep identifiers stable across releases.
- Labels are single-line strings of up to 100 characters. A text field must specify an integer `max` between 1 and 200. A choice field must specify an `items` object containing 1–24 identifiers and labels.
- Values are stored as plain text or choice identifiers. The host escapes text and choice labels at display time. Do not pre-escape submitted text.
- Keep field meanings stable. Retiring a key hides its old values but does not migrate or erase them. Reusing a key can expose previous data again. Plan migrations and backups before updating.

## Host integration

`AddonFields::definitions()` returns an array keyed by package ID and then field ID. It includes only currently authorized, enabled packages whose manifests, files, dependencies and host requirements pass the catalog checks. The normal topic controller enforces board access, authorship, moderation, CSRF and session checks. Add-on code runs with application privileges and must be reviewed before installation.

- Call `AddonFields::form()` on creation or `AddonFields::form($topic)` on an eligible opening-post edit. The form includes a 64-character revision and a complete map of optional values, for example `addon_fields[support-details][platform]`. Leave a value blank to clear it.
- Call `AddonFields::save($topic)` inside the write transaction after inserting the new topic and before adding its opening post, or while updating the original opening post. The host compares the revision to the current viewer, topic, package revisions and field values. A stale or incomplete submission requires reloading the form. Validation errors roll back with the post.
- `AddonFields::display($topic)` renders valid, nonempty values on visible topics. The host stores a value under `at:<package>:<field>:<topicId>` in settings. Use the host controls to edit fields.
- Pausing or disabling hides controls, display and search while retaining values. Topic deletion and package uninstallation call `removeTopic()` or `removePackage()` in the same transaction. Package cleanup works even if the files are missing.

## Additional render hooks

Declare any required hook names in the manifest's `hooks` array and return a closure for each name from `addon.php`. These are read-only render callbacks. Return escaped HTML or an empty string. For a state change, use the action API documented in [ADDONS.md](ADDONS.md) and verify authorization again when processing the request.

| Hook | Where it runs | Callback data |
| --- | --- | --- |
| `board.top` | Board view | `board` with ID, name and kind |
| `topic.actions` | Actions for a visible discussion outside managed review | `topic` |
| `post.actions` | Actions on a visible post in a visible discussion outside managed review | `post` and `topic` |
| `profile.actions` | Listed, unblocked profile | `profile` with ID, name and role |
| `download.top` | Visible free download listing | `download` with ID, title, collection, author, updated time and hits |
| `admin.dashboard` | Unlocked administration dashboard | Empty array |
| `avatar.status` | Eligible reader avatars | Only the route name. Returns the same marker for every eligible avatar in a batch. |

A package that declares `"hooks": ["board.top"]` can use the following handler.

```php
<?php
declare(strict_types=1);
return [
    'board.top' => static function (AddonContext $ctx, array $data): string {
        return '<p class="muted">Viewing '.esc($data['board']['name']).'</p>';
    },
];
```

The add-on audience applies to display hooks. A visible topic or board may still be private. Never forward payloads to another audience or include them in a public cache.

The separate `editor.formats` callback returns a JSON object describing inline post tags. For example, `{"hint":{"type":"mark","label":"Hint","button":true}}` renders highlighted text between `[hint]` and `[/hint]`. The core accepts only the types in `AddonCatalog::editorFormats()`. A package can declare up to 24 tags. The first package in display order wins a name conflict. CommunityEx accepts 32 tags overall and up to 12 shortcuts. The audience controls shortcuts. All readers of a post receive the same formatting. Return only public definitions and keep these independent of the current user. No draft or post text goes to the callback.

## Verification

Run `php AddonFieldsTests.php` for isolated checks of schema validation, audience changes, authoritative form checks, safe rendering, transaction rollback and cleanup. Run `php AddonTests.php` for the broader add-on lifecycle suite. The tests use disposable data.
