# Upgrade

## 1.5.7 to 1.5.8

### Rebuild the search index once

Since 1.5.4 `cmsig:seal:reindex` left out the archives: they only reached the search when they were
saved or published. 1.5.8 registers both search providers again. After updating, rebuild the index
once:

```bash
bin/console cmsig:seal:reindex --drop
```

`--drop` also removes old admin documents with the id `archive-<id>-<locale>-draft`, written by a
reindex before 1.5.4. They appeared as duplicate hits and stayed after deleting the archive.

Archives without content in a locale are skipped: never published ones in the website index, and
archives without title or without any content rows (for example incomplete migrated data) in both.

## 1.5.6 to 1.5.7

### Permissions are checked in the admin API

Since the migration to Sulu 3 the admin API of the archives (`/admin/api/archives…`) did not check
any permission: every admin user could read, create, change, publish and delete archives. 1.5.7 checks
the "Archives" permission again, like the Sulu core does for articles.

Before updating, go to Settings → User Roles and check every role that works with archives:

| Action | Needed permission |
|---|---|
| List, open, archive selection in pages | View |
| Create | Add |
| Save, copy locale, restore a version | Edit |
| Delete | Delete |
| Publish, unpublish, remove draft (also "Save and publish") | Live |

Roles without these permissions get HTTP 403. Permissions are checked per locale.

### Never published archives answer with 404

An archive that was never published used to be delivered with its draft content under its URL. It
now answers with 404, like pages and articles. Publish the archives that should be online. The admin
preview is not affected.

### `sulu_archive.routing.route_schema` is deprecated

The option never had an effect. It is still accepted, triggers a deprecation and will be removed in
the next major version. Remove it from `config/packages/sulu_archive.yaml`; the URL schema is set on
the `url` property of the archive template.

### Changed constructors

If you extend or create these services yourself:

- `Controller\Admin\ArchiveController` takes a `SecurityCheckerInterface` as last argument.
- `Preview\ArchiveObjectProvider` extends the Sulu core `ContentObjectProvider` and takes its
  arguments.

### Translations and `default_locale`

The bundle no longer sets `framework.default_locale` to `en`. If your project relied on that, set
`framework.default_locale` in your own configuration.
