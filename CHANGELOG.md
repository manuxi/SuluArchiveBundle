# Changelog

All notable changes to this bundle are documented in this file, starting with 1.5.7.
Older releases are listed on the [GitHub tags page](https://github.com/manuxi/SuluArchiveBundle/tags).

## 1.5.8 (2026-12-22)

> **Rebuild the search index after updating:** `bin/console cmsig:seal:reindex --drop`.
> See [UPGRADE.md](UPGRADE.md).

### Fixed

- `cmsig:seal:reindex` includes the archives again (admin and website index); the providers were no
  longer registered since 1.5.4.
- The reindex no longer aborts at a never published archive or at incomplete data (no content rows,
  no title, locale without translation); such archives are skipped.
- Admin search: reindex and saving use the same document id, no more duplicate hits and no hits for
  deleted archives after a reindex.
- Partial reindex with `--identifiers` only reindexes the given archive documents.

## 1.5.7 (2026-12-22)

> **Check your roles before updating.** The admin API of the archives checks permissions again.
> Roles without the "Archives" permission get **403** after the update (also in the archive selection
> of pages), and publishing, unpublishing and removing the draft need the permission **Live**.
> Archives that were **never published** answer with **404** under their URL instead of showing the
> draft. See [UPGRADE.md](UPGRADE.md).

### Security

- Admin API: the archive controller implements `SecuredControllerInterface` again (lost with the
  Sulu 3 migration). View, add, edit and delete are checked against the "Archives" permission, per
  locale.
- Admin API: `publish`, `unpublish` and `remove_draft` (as trigger and as `?action=publish` on
  create/save) require the permission Live, like the Sulu core does for pages and articles.
- Website: never published archives are no longer delivered as draft under their URL; the route
  and the website controller answer with 404. The admin preview still shows the draft.

### Fixed

- `sulu_resolve_archive` returns `null` for a never published archive instead of an error (HTTP 500).
- `sulu_get_archives`: the limit counts archives instead of joined content rows, unpublished archives
  are skipped, no more errors or missing entries.
- Link provider: published archives are marked as published (Sulu 3 leaves `workflowPlace` empty on
  live rows); never published archives are skipped instead of causing an error.
- Restoring an archive from the trash keeps its id, so links and selections work again.
- "Create and publish" in one step: the published event is collected before flushing, so the archive
  appears in the website search and the activity log.
- Live preview shows unsaved changes and template switches (uses the Sulu core preview provider).
- Unpublishing one locale removes only this locale from the website search.
- The settings tab shows "Display on the website" (show date, show author) again; the form was never
  registered as content settings form.
- Missing admin translation `sulu_archive.select_archives` (title of the archive selection overlay).
- Standard template: the image gallery renders the selected images.
- The bundle no longer overrides `framework.default_locale` of the project; its translations are
  added with `prependExtensionConfig`.
- Smart content: live rows count as published without `workflowPlace`; tag filter uses tag ids.

### Deprecated

- Option `sulu_archive.routing.route_schema`: it never had an effect and is ignored. The URL schema
  comes from the `url` property of the archive template.

### Changed

- `composer.json`: `extra.branch-alias` (`dev-3.x` → `1.5.x-dev`) and `support` links.
