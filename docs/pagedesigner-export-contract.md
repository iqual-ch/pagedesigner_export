# Pagedesigner Export Module Contract

## Purpose

The `pagedesigner_export` module should stay focused on the legacy Drupal source project. It should export enough structured data for the migration runner without depending on ICMS, blökkli, Paragraphs, AI tooling, or the target importer.

## Package Boundary

`pagedesigner_export` owns reading pagedesigner roots, exporting element trees, discovering source nodes/pages, exporting source metadata, and producing stable JSON artifacts.

It must not own ICMS Paragraph mapping, blökkli target decisions, AI-assisted mapping, Drupal Migrate API target import, or target content creation.

## Required Export Artifacts

```text
manifest.json
pages/
  node-123-root-456.json
media.json         optional, later
links.json         optional, later
references.json    optional, later
```

## Manifest Schema

Current schema version: `0.21.0` (every version additive; consumers check the major only).

The manifest must contain `schema_version`, `source`, and `pages`. Each page should include source entity metadata, language metadata, title/path maps, `pagedesigner_root_id`, `pagedesigner_field`, and `export_file`.

Schema `0.2.0` adds per page (all additive, omitted when empty):

- `created` / `changed` — per-langcode unix timestamps
- `authors` — per-langcode `{uid, name}`
- `taxonomies` — `[{field, terms: [{tid, uuid, name, labels, vocabulary}]}]`
- `menu_links` — `[{menu_name, title, parent, weight, enabled}]`
- `redirects` — `[{source, langcode, status_code}]` (requires the `redirect` module)
- `content_hash` — sha1 of the page tree export, so re-exports can skip unchanged pages

## Schema `0.21.0` — scoping the export

Additive; the package files do not change. The paged manifest walks every
entity of the site to tell pages from plain entities. On a site that also
keeps a product catalogue or user-generated records as nodes, that is tens of
thousands of entities exported to reach a few hundred pages. A consumer can
now look first and read only what it means to migrate.

`get_content_inventory` counts and loads nothing:

```json
{
  "entity_type": "node",
  "total": 52400,
  "published": 48100,
  "bundles": [
    {"bundle": "page", "label": "Page", "total": 340, "published": 310,
     "pagedesigner_fields": ["field_pagedesigner_content"],
     "pagedesigner_roots": 310, "domain_field": true}
  ],
  "domains": [
    {"id": "example_ch", "host": "www.example.ch", "default": true,
     "active": true, "published": 900, "bundles": {"page": 280}}
  ]
}
```

- A bundle without entities and the `pagedesigner*` bundles are not listed.
- `published` counts entities with at least one published translation.
- `pagedesigner_roots` counts the published entities that have a pagedesigner
  root. A root can be empty; the manifest's `pagedesigner_content_count`
  tells (schema `0.16.0`).
- `domains` is present on a site with the Domain Source module only. `host`
  is the domain's host on the exporting environment, `active` the domain the
  export request was served by. A domain's `bundles` counts the published
  entities assigned to it.

`get_migration_manifest` takes two more arguments, paged or not:

| Argument | Effect |
| --- | --- |
| `bundles` | Only entities of these bundles are walked and listed. |
| `domain` | A domain id. Entities assigned to another domain are left out; an entity without an assignment stays. |

`paging.total` and `scanned` count the scoped entities. The paged manifest
no longer loads entities without a published translation (unless
`include_unpublished`): they never produced a page or a plain entity.

A source on an older export does not advertise `get_content_inventory` and
ignores the two arguments.

## Schema `0.20.0` — a media entity's terms

Additive. A referenced media entity (`referenced_entity`) gains `terms`: the
taxonomy terms it is tagged with, one entry per referenced term in field order.

```jsonc
"referenced_entity": {
  "entity_type": "media", "id": 6467, "bundle": "image",
  "terms": [{ "field": "field_media_category", "vocabulary": "media_category", "tid": 12, "uuid": "…", "name": "Logo" }]
}
```

`name` is in the media's language when the term is translated; `uuid` is the
term's, which an import of the vocabulary can keep. Media libraries
are filtered by such categories; a consumer that recreates the media can tag it
the same way. An untagged media has `terms: []`.

## Schema `0.19.0` — what a site shows of an author

Additive. Each account in `users` (and in a `get_users` page) may carry:

```jsonc
"first_name": "Jane", "last_name": "Doe",     // from the user fields whose names end in first_name / last_name
"picture": { "url": "https://…/pictures/jane.jpg", "filename": "jane.jpg", "mime_type": "image/jpeg", "alt": "" }
```

Keys are left out when the account has no value. A page that shows its author
shows a name and a portrait; `name` is the login, often an e-mail address.

## Schema `0.18.0` — placed blocks resolved

Additive. A `block` element carried only the id of the block it places
(`views_block__news_teaser_block_1`), and a consumer had to guess from the
spelling what the block lists and how. Every block element now carries
`block`, next to `fields`:

```jsonc
"block": {
  "id": "views_block__news_teaser_block_1",   // the block config entity id
  "plugin": "views_block:news_teaser-block_1",
  "provider": "views",
  "status": true,
  "label": "", "label_display": false,
  "settings": { "views_label": "", "items_per_page": "none" },   // the plugin's scalar settings
  "view": {                                   // views blocks only (and derivatives such as adaptable_views_block)
    "id": "news_teaser", "label": "News teaser", "status": true,
    "display": "block_1", "display_title": "Latest news", "block_description": "",
    "base_table": "node_field_data", "base_entity_type": "node",
    "search_api_index": null,                 // the index id when the view is built on a Search API index
    "bundles": ["news"],                      // from the display's bundle filter
    "arguments": [                            // contextual filters, resolved through the display's `defaults`
      { "id": "field_topic_target_id", "field": "field_topic_target_id", "table": "node__field_topic",
        "plugin_id": "entity_target_id", "default_action": "default",
        "default_argument_type": "node",      // `node` = the page the block is placed on
        "default_argument_options": {}, "validate": "none" }
    ],
    "filters": [                              // minus status, language and bundle
      { "id": "field_category_target_id", "field": "field_category_target_id", "table": "node__field_category",
        "plugin_id": "taxonomy_index_tid", "operator": "or",
        "exposed": true, "label": "Category", "identifier": "category",
        "values": ["12", "15"],               // preset or fixed values, as strings
        "vocabulary": "category",
        "terms": [{ "tid": 12, "uuid": "…", "name": "Events", "vocabulary": "category" }] }
    ],
    "sorts": [{ "id": "created", "field": "created", "order": "DESC", "exposed": false }],
    "pager": "some", "items_per_page": 3, "offset": 0   // the placement's items_per_page overrides the display's
  }
}
```

A block whose config no longer exists exports `{id, missing: true}`; a view
that no longer exists exports `view: {id, display, missing: true}`. Other
block plugins (a webform block, a menu block) carry their plugin id and
scalar settings (`webform_id`) and no `view`. Nothing here decides what the
target shows: a consumer reads a contextual argument of type `node` as
"listing related to this page", an exposed filter as a visitor's choice, a
fixed term filter as a preselection, and a small `items_per_page` with no
filter as "the latest N".

## Schema `0.17.0` — media linked by route

Additive. A document is as often linked from a text
(`<a href="/de/media/12">`) or a link field (`internal:/media/12`,
`entity:media/12`) as placed in a media field. The route names the media
only, and a consumer has no way to turn `/media/12` into the file. Every
exported element now lists the media its field values link by route, in
`linked_media`, next to `fields`:

```jsonc
"linked_media": [
  {
    "href": "/de/media/12",            // the target as found (markup href or link uri)
    "media_id": 12,
    "referenced_entity": { /* the same metadata a placed media carries */ },
    "filename": "anmeldung.pdf",      // the payload file, as on a placed media
    "url": "https://www.example.com/sites/default/files/anmeldung.pdf",
    "sourceUrl": "https://www.example.com/sites/default/files/anmeldung.pdf",
    "mime_type": "application/pdf"
  }
]
```

Relative routes and routes under one of the site's own hosts (`source.hosts`,
`base_url`) count, with or without a language prefix; a route on another site
is another site's media and is left alone. A route whose media no longer
exists is omitted. Absent when the element links no media. A consumer
rewrites the link to the file it creates from `referenced_entity`, exactly as
it does for a placed document.

## Schema `0.16.0` — paged MCP export

Additive; the package files do not change. A web request runs under PHP's
memory and time limits, and on a site with tens of thousands of nodes the
unpaged MCP calls exhaust them (each loaded every entity at once). The MCP
tools therefore take optional paging arguments; without them they answer as
before.

| Tool | Arguments | Cursor in the result |
| --- | --- | --- |
| `get_migration_manifest` | `batch_size`, `after_id` | `paging: {after_id, next_after_id, scanned, total}` |
| `get_entities` | `entity_keys` (loads only those) | — |
| `get_users` | `limit`, `after_uid` | `paging: {after_uid, next_after_uid, total}` |
| `get_webforms` | `webform_id`, `limit`, `after_sid` | `paging: {webform_id, after_sid, next_after_sid}` |

A paged manifest slice covers the next `batch_size` entities by id after
`after_id`, classified exactly as the unpaged manifest does: an entity with a
pagedesigner root is a page (`pages`), any other entity outside the
`pagedesigner*` bundles is plain (`content.entities`). Every slice carries
`source` and `theme`; `limit` does not apply, and the step-3 counts
(`vocabulary_count`, `user_count`, …) are left out. A cursor is `null` on the
last page. `get_webforms` sets `next_after_sid` only when `webform_id` is
given; list the forms first with `include_submissions: false`.

A consumer reads a large site like this:

```text
get_migration_manifest {batch_size: 200, after_id: 0}      → repeat with next_after_id until null
get_entities {entity_keys: [50 keys from content.entities]} → repeat per slice
get_users {limit: 1000, after_uid: 0}                       → repeat with next_after_uid until null
get_webforms {include_submissions: false, limit: 1}         → the forms with submissionCount
get_webforms {webform_id, include_submissions: true, limit: 500, after_sid: 0} → per form, until null
```

A source on an older export ignores the arguments and answers unpaged; a
consumer tells the two apart by the presence of `paging`. The drush package
export also loads entities in chunks now and resets the entity cache after
each, so its memory no longer grows with the site.

## Schema `0.15.0` — elements referenced outside the children tree

Additive. A page's tree export now also holds every element an exported
element references through a `pagedesigner_element` reference field other
than `children` / `container` / `parent` (before: only `field_styles`).

The case that needed it is the gallery. A `gallery` element's images do not
sit in its `children`: `field_gallery` references a `gallery_gallery` element
whose `children` are `gallery_item` elements, each with `field_media` (the
image, enriched with `referenced_entity` like any media reference) and
`field_content` (the alt text):

```jsonc
"64520": { "de": { "type": "gallery", "fields": { "field_gallery": [{ "target_id": "64521" }] } } },
"64521": { "de": { "type": "gallery_gallery", "children": [{ "target_id": "64522" }, …] } },
"64522": { "de": { "type": "gallery_item", "parent": "64521",
                   "fields": { "field_media": [{ "target_id": "812", "referenced_entity": { … } }],
                               "field_content": [{ "value": "Alt text" }] } } }
```

Exports before `0.15.0` list `field_gallery` with a target that is not in
`elements`: such a gallery has lost its images, and a consumer should say so
rather than migrate an empty gallery.

## Schema `0.14.0` — the site's hosts, non-file media values

Additive. The manifest's `source` block gains `hosts`: every host the site is
known to answer to, request host first — the export request's host, the
literal entries of `trusted_host_patterns` (a pattern with regex syntax is
skipped, never guessed) and the base URL a sitemap module (`simple_sitemap`,
`xmlsitemap`) is configured to publish:

```jsonc
"source": {
  "base_url": "https://preview.example.com",
  "hosts": ["preview.example.com", "www.example.com"]
}
```

An export taken on a preview environment carries the preview host in
`base_url`, while editors link the live domain; a consumer treats every listed
host as the same site. The list can still miss a host the site never
configures, so a consumer may add hosts it infers from content.

A referenced media entity (`referenced_entity`) gains `source_value` when its
source field is not a file: an oEmbed video's URL, a remote embed's code.
`null` for file-backed media. Such a media's only file is Drupal's generated
`thumbnail`; the value is what the media is.

## Schema `0.13.0` — the configured front page, served paths

Additive. The manifest's `source` block gains `front_page`: the node the site
serves at `/` (`system.site page.front`), resolved to the entity it routes to:

```jsonc
"source": {
  "front_page": { "path": "/node/1", "entity_type": "node", "entity_id": 1 }
}
```

`null` when nothing is configured. A consumer that marks the front page by URL
shape (`/` or `/<lang>`) never found an aliased front page and mistook any
alias-less node for it; the configuration is the fact.

Page `paths` are now the URL each language is **served** under — language
prefix included on a prefixed site (`/en/homepage`), exactly what the site's
own links carry. Before, a prefixed site exported bare aliases that never
matched its own `href`s. Consumers that strip a language prefix keep working;
the bare alias is still emitted when the URL generator is unavailable.

## Schema `0.12.0` — the design's files

Additive. `theme.json` (and `get_theme_settings`) gains `assets` and `customCss`; the
manifest's `theme` summary gains `hasLogo`, `hasFavicon`, `iconCount`, `fontFaceCount`,
`customCssBytes`. The settings said what the design *is*; these are the files it is
made of — what a migration needs to rebuild the identity on the target (self-hosted
faces, the icon set, the logo the site config takes, the favicon set) and what the
theme's own stylesheet overrides beyond the settings (chrome, hover, shadows).

```jsonc
{
  "assets": {
    "logo":    { "url": "https://old.site/themes/custom/iq_custom/logo.svg", "path": "", "useDefault": true },
    "favicon": { "url": "https://old.site/sites/default/files/favicon.ico", "path": "public://favicon.ico", "useDefault": false },
    "icons":   [ { "name": "close", "path": "themes/custom/iq_custom/resources/img/close.svg",
                   "url": "https://old.site/themes/custom/iq_custom/resources/img/close.svg", "bytes": 412 }, … ],
    "fonts":   [ { "family": "Faro", "weight": "700", "style": "normal", "source": "self-hosted",
                   "src": ["https://old.site/themes/custom/iq_custom/resources/fonts/FaroWeb-Bold.woff2", …] },
                 { "family": "Open Sans", "weight": null, "style": null, "source": "google",
                   "src": ["https://fonts.googleapis.com/css2?family=Open+Sans:wght@400;700"] } ]
  },
  "customCss": [ { "library": "iq_custom/global-styling", "path": "themes/custom/iq_custom/resources/css/custom.css",
                   "url": "https://old.site/themes/custom/iq_custom/resources/css/custom.css", "bytes": 48213,
                   "content": "body{…}" } ]
}
```

- `logo` / `favicon` resolve the default theme's settings the way the theme does
  (`theme_get_setting`): `useDefault: true` means the theme's own file.
- `icons` are the SVGs under the default theme's `resources/img/` (also `images/`,
  `img/`) and `patterns/`, at most 200.
- `fonts` are the `@font-face` rules of the default theme's own stylesheets
  (`source: "self-hosted"`, `src` absolute) plus the Google / Adobe font stylesheets
  its libraries link (`source: "google" | "adobe-fonts"`, weight/style `null`).
- `customCss` lists the default theme's own `css` library files; `content` is inlined
  up to 256 KiB. Base themes are not included — their look is in the settings.
- Empty lists / `null` when the theme has nothing, never an error.

## Schema `0.11.0` — the source's search setup

`source.search` says what serves search on the source, so a consumer can tell a
search results block from a content listing by configuration and a target plan
can name the backend to provide:

```json
"search": {
  "installed": true,
  "backend_modules": ["search_api_solr"],
  "servers": [{"id": "solr", "label": "Solr", "backend": "search_api_solr", "status": true}],
  "indexes": [{"id": "content", "label": "Content", "server": "solr", "status": true,
               "datasources": {"node": ["iq_blog_post", "page"]}}],
  "views": [{"id": "search_api", "label": "Suche", "index": "content", "status": true,
             "displays": ["default", "block_3", "block_4", "page_1"]}]
}
```

`installed: false` with empty lists when Search API is absent. A placed block
`views_block__<view id>_<display>` whose view id appears in `views[]` is a
search results block whatever the view is called.

## Schema `0.10.0` — vocabulary descriptions

Additive. Each entry of `taxonomies.json` (and `get_taxonomies`) gains `machine_name`
(same as `vid`, explicit) and `description` — the vocabulary's editor-facing help text,
stripped of markup, `""` when unset.

## Schema `0.9.0` — webforms

Additive. The package gains `webforms.json` (`content.webforms_file`, with
`content.webform_count` / `content.webform_submission_count`); the MCP module exposes
the same document as `get_webforms` (`include_submissions`, default true).

```jsonc
{
  "webforms": [
    {
      "id": "kontakt", "uuid": "…", "label": "Kontaktformular", "status": true, "langcode": "de",
      "config": { "id": "kontakt", "title": "Kontaktformular", "elements": "name:\n  '#type': textfield\n…",
                  "settings": { … }, "handlers": { "email": { … } }, "access": { … }, … },
      "configTranslations": { "fr": { "title": "Formulaire de contact", "elements": "…" } },
      "submissionCount": 312,
      "submissions": [
        { "sid": 17, "uuid": "…", "created": 1700000000, "completed": 1700000010, "changed": 1700000010,
          "in_draft": false, "langcode": "de", "remote_addr": "203.0.113.7",
          "uid": 5, "mail": "j.doe@example.org", "entity_type": "node", "entity_id": "123",
          "sticky": false, "locked": false, "notes": "", "data": { "name": "Jane", "message": "…" } }
      ]
    }
  ]
}
```

- `config` is the `webform.webform.<id>` config object **verbatim** (minus `_core`): the target
  recreates the form from it as-is, handlers and recipients included. `configTranslations`
  holds the `language.<lc>.webform.webform.<id>` overrides per non-default language.
- A submission's `uid` is a source uid; `mail` is that account's e-mail, which is what the
  target re-links the submitter by (anonymous when empty or unknown). `entity_type` /
  `entity_id` name the source entity the form was submitted on — for the record only.
- `example_*` and `template_*` forms are skipped. A site without the webform module answers
  `{"webforms": []}`, never an error.
- Pagedesigner places a form with a `webform` element: `type: "webform"`,
  `fields.field_webform[0].target_id = "<id>"`.

## Schema `0.8.0` — the design as data

Additive. The package gains `theme.json` (`content.theme_file`) and the manifest a
`theme` summary (`{name, baseTheme, palette}`); the MCP module exposes the same
document as `get_theme_settings`.

```jsonc
{
  "theme":    { "name": "iq_custom", "baseTheme": "iq_barrio", "chain": ["iq_custom", "iq_barrio", "bootstrap_barrio"],
                "settingsConfig": "iq_barrio.settings" },
  "settings": { "color_primary": "#e12722", "h1_font_family": "Lato", "button_border_radius": "5", … },
  "palette":  { "primary": "#e12722", "secondary": "#db5a42", "tertiary": "#15151f", "quaternary": "#a57f60",
                "grey1": "#475e61", …, "grey5": "#eeeeee", "black": "#000000", "white": "#ffffff" },
  "patterns": {
    "rowoneone": {
      "type": "row", "styles": true,
      "classes":        { "fullwidth": { "label": "Full width", "description": "…", "responsive": true }, … },
      "stylingOptions": { "background_color": { "label": "Background color",
                                                "options": { "background-color-primary": "Primary color", … } }, … }
    }, …
  }
}
```

- `settings` is `iq_barrio.settings` verbatim (scalars only). Every `*_color*` key
  other than the palette holds a palette NAME; `palette` is how a consumer turns
  `h1_color: tertiary` into `#15151f`.
- `patterns` mirrors the `classes` / `styling_options` blocks of each Pagedesigner
  `*.ui_patterns.yml`. `responsive: true` means the editor stores the class as
  `<key>-<large|medium|small>`. This is what tells a consumer that `inverted` is a
  variant, `fullwidth-small` a breakpoint flag and `background-color-grey5` a colour pick.
- A site without iq_barrio or UI Patterns answers with empty layers, never an error.

## Existing Tree Export Compatibility

Each `export_file` should keep the existing `pagedesigner_export` tree shape: `root_id`, `default_langcode`, `exported_at`, and `elements`.

## Suggested New Drush Commands in `pagedesigner_export`

- `pd:migration-manifest`
- `pd:migration-export`

## Minimum MVP Changes Needed in `pagedesigner_export`

1. Discover source nodes containing pagedesigner root references.
2. Export a manifest with page metadata and export file paths.
3. Export one pagedesigner tree JSON per page/root.
4. Include multilingual title/path/status metadata in the manifest.
5. Keep the tree export target-independent.
