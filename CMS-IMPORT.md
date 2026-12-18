# Custom content databases

Use this optional CLI import after the main forum migration. It converts approved article text from custom Invision content databases into **administrator-only draft pages**. It leaves existing pages, menu links and publication settings untouched.

Back up the destination first. Use a private rehearsal installation and a local SQL or gzip backup outside the public directory.

```sh
php console.php cms-import 4 /private/backup.sql.gz
php console.php cms-import 4 /private/backup.sql.gz --apply
```

Use `5` for a version 5 source. Specify a table prefix after the filename if needed, before `--apply`. The first command previews and rolls back. Check the record, draft, extra field, omitted value and skipped counts. The destination accepts one custom database transfer. To retry with another source, restore the previous database copy.

## What is carried over

* The importer associates each `cms_custom_database_N` table with `cms_databases` and its matching `cms_database_fields` entries. Only supported Text and Editor fields contribute prose.
* The title and main body use the configured field IDs or keys. Additional user-editable fields become sections using available `content_field_N` labels. Duplicate slugs receive numeric suffixes. Long articles split into separate drafts to fit the page editor.
* The source record and category numbers, dates, field labels, page references and recognized CMS tags are retained as private migration metadata. Tags must have an unambiguous CMS database and record reference. They are excluded from published prose.
* The importer omits explicit hidden, scheduled, expired and unapproved records, unknown field types, sensitive field labels, dynamic template blocks, executable markup and source author identities. It creates no scripts, menus, forms, permissions, file copies or external requests.

The SQL reader processes the backup twice so record tables can appear before their field definitions. Allow working space for temporary SQLite staging. Keep the original backup for unsupported fields and files.

Open **Administration → Pages** to review each draft and its initial revision. Check old links, text, confidential details and category restrictions. Choose the intended audience before publishing, then add menu links as needed. The source site's templates, widgets and access rules are outside this import.

Run `php CmsImportTests.php` for synthetic tests of both source versions, private access, Unicode continuation pages, field selection and rollback.
