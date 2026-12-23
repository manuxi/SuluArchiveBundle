# Changelog

All notable changes to this bundle are documented in this file, starting with 1.5.7.
Older releases are listed on the [GitHub tags page](https://github.com/manuxi/SuluArchiveBundle/tags).

## 1.5.9 (2026-12-24)

> **Rebuild the website search index after updating:**
> `bin/console cmsig:seal:reindex --index=website`. Published archives then appear in the website
> search of their main webspace. See [UPGRADE.md](UPGRADE.md).

### Security

- Copying an archive into another locale (`POST /admin/api/archives/{id}?action=copy_locale&src=…&dest=…`) needs
  the permission "edit" in every target locale, as in the Sulu 2 version, and "view" in the source locale (an
  additional check, like `TemplateGroupPermissionChecker::checkSource` in Sulu 3.1). Before, only the locale of the
  request was checked, so a role with edit rights in one locale could overwrite the content of a locale it may not
  edit.

### Fixed

- `copy_locale`: as in the Sulu 2 version, `dest` is required and may list several locales, comma separated; every
  target locale gets its own copy. Before, a list such as `en,fr` was stored as one locale "en,fr", and a missing
  `dest` copied into an empty locale; now it gives 400 (Sulu's `MissingParameterException`). Without `src` the locale
  of the request is the source, as in the Sulu 2 version and as Sulu 3.1 does for pages and articles; if `locale` is
  empty as well, the answer is 400. The response contains the archive in the locale of the request.
- `copy_locale` no longer fails with 500 "Expected a route value for the mandatory property url" when the source
  locale has no URL. As in Sulu's own copy of a page or article locale the URL is copied; an empty URL, or one that
  cannot be resolved (e.g. a page tree route without parent page), is left out, as in Sulu's copy of a whole page.
  The target locale then keeps its own URL, a new locale is a draft that needs a URL before it can be published.
- `copy_locale` keeps the webspace of the target locale (`mainWebspace`) instead of taking over the webspace of the
  source locale, which may not have the target locale; as in Sulu's copy of an article locale. A new locale gets
  Sulu's default webspace.
- Restoring a version (`action=restore`) no longer fails with 500. Versions are stored without URL, so the URL is
  left out and the locale keeps its current one, as when Sulu restores an article version.
- Website search: published archives are found. Their documents had no webspaces, and the website search of Sulu
  only returns documents of the current webspace. As Sulu's articles, an archive belongs to its main webspace
  (Settings tab) now; old data without main webspace belongs to every webspace that has its locale.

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
